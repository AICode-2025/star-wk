<?php
declare(strict_types=1);

namespace app\service\content;

use app\exception\BusinessException;
use app\service\AuditService;
use app\service\SeoService;
use app\support\InputValidator;
use app\support\MarkdownRenderer;
use think\facade\Db;
use think\facade\Log;

/**
 * 内容中台 · 切片（contracts/admin.yaml 2.1.0，G2 /content/slices*）。
 * - 全文检索：MySQL ngram FULLTEXT（ft_content_slice_text），失败自动回落 LIKE；一期不做向量检索；
 * - 手动切块：v1 段落级切块，幂等删除旧切片重建，状态 draft→slicing→sliced；
 * - 切片转草稿：按 chunk_seq 合成并写入 article（source_type=content_hub）。
 */
class ContentSliceService extends ContentBaseService
{
    public const MERGE_STRATEGY_ENUM = ['as_is', 'strip_duplicate_whitespace', 'paragraph_only'];
    public const SEARCH_PREVIEW_CHARS = 500;
    public const DEFAULT_TOP_N = 20;
    public const MAX_TOP_N = 100;
    public const DEFAULT_CHUNK_STRATEGY = 'v1';
    public const DEFAULT_MAX_CHARS = 1500;
    public const DEFAULT_OVERLAP_CHARS = 0;

    /**
     * GET /content/slices：全文检索（向量检索一期不做，score_vector 返回 null）。
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function search(array $filters, array $context): array
    {
        $this->assertPermission($context, 'content.slices.view');
        $this->assertDataScope($context);

        $keywordRaw = $filters['keyword'] ?? null;
        if (!is_string($keywordRaw) || trim($keywordRaw) === '') {
            InputValidator::failField('keyword', 'keyword 必填');
        }
        $keyword = trim($keywordRaw);
        $documentId = null;
        if (array_key_exists('document_id', $filters) && $filters['document_id'] !== null && $filters['document_id'] !== '') {
            $documentId = InputValidator::intValue('document_id', $filters['document_id'], 1);
        }
        $topN = self::DEFAULT_TOP_N;
        if (array_key_exists('top_n', $filters) && $filters['top_n'] !== null && $filters['top_n'] !== '') {
            $topN = InputValidator::intValue('top_n', $filters['top_n'], 1, self::MAX_TOP_N);
        }

        $rows = [];
        try {
            $rows = $this->searchFulltext($keyword, $documentId, $topN);
        } catch (\Throwable $e) {
            Log::warning('content slice fulltext search failed, fallback to LIKE: ' . get_class($e));
            $rows = $this->searchLike($keyword, $documentId, $topN);
        }

        $results = [];
        foreach ($rows as $row) {
            $fulltextScore = isset($row['score_fulltext']) && $row['score_fulltext'] !== null
                ? (float) $row['score_fulltext']
                : null;
            $results[] = [
                'slice_id'       => (int) $row['slice_id'],
                'document_id'    => (int) $row['document_id'],
                'chunk_seq'      => (int) $row['chunk_seq'],
                'text_excerpt'   => $this->truncate((string) ($row['text'] ?? ''), self::SEARCH_PREVIEW_CHARS),
                'offset_start'   => (int) ($row['offset_start'] ?? 0),
                'offset_end'     => (int) ($row['offset_end'] ?? 0),
                'score'          => $fulltextScore ?? 1.0,
                'score_fulltext' => $fulltextScore,
                'score_vector'   => null,
                'document_title' => (string) ($row['document_title'] ?? ''),
            ];
        }

        return [
            'keyword' => $keyword,
            'total'   => count($results),
            'results' => $results,
        ];
    }

    /**
     * POST /content/slices/trigger-chunk/{document_id}
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function triggerChunk(int $documentId, array $data, array $context): array
    {
        $this->assertPermission($context, 'content.slices.manage');
        $this->assertDataScope($context);
        if ($documentId <= 0) {
            InputValidator::failField('document_id', 'document_id 必须为正整数');
        }
        $document = Db::table('content_document')->where('id', $documentId)->find();
        if ($document === null) {
            throw new BusinessException(404, 40401, '内容文档不存在');
        }
        if ((string) $document['status'] === 'archived') {
            throw new BusinessException(409, 40902, '已归档文档不可切块');
        }

        $strategy = InputValidator::optionalString($data, 'chunk_strategy', 16, true, self::DEFAULT_CHUNK_STRATEGY)
            ?? self::DEFAULT_CHUNK_STRATEGY;
        if ($strategy === '') {
            $strategy = self::DEFAULT_CHUNK_STRATEGY;
        }
        $maxChars = self::DEFAULT_MAX_CHARS;
        if (array_key_exists('max_chars', $data) && $data['max_chars'] !== null) {
            $maxChars = InputValidator::intValue('max_chars', $data['max_chars'], 100, 10000);
        }
        $overlapChars = self::DEFAULT_OVERLAP_CHARS;
        if (array_key_exists('overlap_chars', $data) && $data['overlap_chars'] !== null) {
            $overlapChars = InputValidator::intValue('overlap_chars', $data['overlap_chars'], 0, 500);
        }
        if ($overlapChars >= $maxChars) {
            InputValidator::failField('overlap_chars', 'overlap_chars 必须小于 max_chars');
        }

        $contentText = (string) ($document['content_text'] ?? '');
        $chunks = $this->chunkText($contentText, $maxChars, $overlapChars);
        $now = $this->now();
        $actorId = $this->adminIdOf($context);

        Db::startTrans();
        try {
            Db::table('content_document')->where('id', $documentId)->update([
                'status'     => 'slicing',
                'updated_at' => $now,
            ]);
            Db::table('content_slice')->where('document_id', $documentId)->delete();
            foreach ($chunks as $seq => $chunk) {
                Db::table('content_slice')->insert([
                    'document_id'    => $documentId,
                    'chunk_seq'      => $seq,
                    'chunk_strategy' => $strategy,
                    'text'           => $chunk['text'],
                    'content_hash'   => hash('sha256', $chunk['text']),
                    'offset_start'   => $chunk['start'],
                    'offset_end'     => $chunk['end'],
                    'tokens_count'   => mb_strlen($chunk['text']),
                    'embedding'      => null,
                    'created_at'     => $now,
                ]);
            }
            Db::table('content_document')->where('id', $documentId)->update([
                'status'     => 'sliced',
                'updated_at' => $now,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        (new AuditService())->write(
            $actorId,
            'content_slice.trigger_chunk',
            'content_document',
            (string) $documentId,
            null,
            [
                'document_id'    => $documentId,
                'slice_count'    => count($chunks),
                'chunk_strategy' => $strategy,
                'max_chars'      => $maxChars,
                'overlap_chars'  => $overlapChars,
            ]
        );

        return [
            'document_id'    => $documentId,
            'slice_count'    => count($chunks),
            'chunk_strategy' => $strategy,
        ];
    }

    /**
     * POST /content/slices/to-draft：切片合成资讯草稿落 article。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function toDraft(array $data, array $context): array
    {
        $this->assertPermission($context, 'content.slices.manage');
        $this->assertDataScope($context);
        if (!array_key_exists('document_id', $data) || $data['document_id'] === null) {
            InputValidator::failField('document_id', 'document_id 必填');
        }
        $documentId = InputValidator::intValue('document_id', $data['document_id'], 1);
        if (!array_key_exists('slice_ids', $data) || !is_array($data['slice_ids']) || !array_is_list($data['slice_ids'])) {
            InputValidator::failField('slice_ids', 'slice_ids 必须为数组');
        }
        if (count($data['slice_ids']) < 1 || count($data['slice_ids']) > 200) {
            InputValidator::failField('slice_ids', 'slice_ids 条数须为 1-200');
        }
        $sliceIds = InputValidator::intList('slice_ids', $data['slice_ids']);
        if ($sliceIds === []) {
            InputValidator::failField('slice_ids', 'slice_ids 不能为空');
        }
        $draftTitle = InputValidator::optionalString($data, 'draft_title', 255, true, '') ?? '';
        $mergeStrategy = InputValidator::optionalEnum($data, 'merge_strategy', self::MERGE_STRATEGY_ENUM, 'as_is')
            ?? 'as_is';

        $document = Db::table('content_document')->where('id', $documentId)->find();
        if ($document === null) {
            throw new BusinessException(404, 40401, '内容文档不存在');
        }

        $slices = Db::table('content_slice')
            ->where('document_id', $documentId)
            ->whereIn('id', $sliceIds)
            ->order('chunk_seq', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();
        if (count($slices) !== count($sliceIds)) {
            InputValidator::failField('slice_ids', '切片不存在或不属于该文档', 40002);
        }

        $texts = [];
        foreach ($slices as $slice) {
            $texts[] = (string) ($slice['text'] ?? '');
        }
        $contentMd = $this->mergeSlices($texts, $mergeStrategy);
        if (trim($contentMd) === '') {
            InputValidator::failField('slice_ids', '切片正文为空');
        }

        $orderedSliceIds = array_map(static fn ($row) => (int) $row['id'], $slices);
        $title = trim($draftTitle);
        if ($title === '') {
            $baseTitle = trim((string) ($document['title'] ?? ''));
            if ($baseTitle === '') {
                $baseTitle = '内容草稿';
            }
            $seq = (int) Db::table('article')
                ->where('source_type', 'content_hub')
                ->where('source_ref', 'like', 'content_document:' . $documentId . ';%')
                ->count() + 1;
            $title = $baseTitle . ' #' . $seq;
        }
        $title = mb_substr($title, 0, 255);
        $sourceRef = mb_substr(
            'content_document:' . $documentId . ';slices:' . implode(',', $orderedSliceIds),
            0,
            512
        );
        $summary = mb_substr((string) ($document['summary'] ?? ''), 0, 500);
        $now = $this->now();
        $actorId = $this->adminIdOf($context);

        Db::startTrans();
        try {
            $articleId = (int) Db::table('article')->insertGetId([
                'type'         => 'article',
                'issue_no'     => null,
                'period_start' => null,
                'period_end'   => null,
                'title'        => $title,
                'summary'      => $summary,
                'cover_key'    => '',
                'tags'         => $this->encodeJson([]),
                'content_md'   => $contentMd,
                'content_html' => MarkdownRenderer::render($contentMd),
                'status'       => 'draft',
                'source_type'  => 'content_hub',
                'source_ref'   => $sourceRef,
                'published_at' => null,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);
            if ($articleId <= 0) {
                throw new \RuntimeException('create article draft failed');
            }
            (new SeoService())->sync('article', $articleId, [
                'seo_override_present' => false,
                'content_changed'      => true,
                'actor_id'             => $actorId,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($e instanceof BusinessException) {
                throw $e;
            }
            throw new BusinessException(500, 50000, '创建资讯草稿失败');
        }

        (new AuditService())->write(
            $actorId,
            'article.create',
            'article',
            (string) $articleId,
            null,
            [
                'article_id'  => $articleId,
                'title'       => $title,
                'status'      => 'draft',
                'source_type' => 'content_hub',
                'source_ref'  => $sourceRef,
                'document_id' => $documentId,
                'slice_ids'   => $orderedSliceIds,
            ]
        );

        return [
            'article_id'  => $articleId,
            'slice_count' => count($slices),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function searchFulltext(string $keyword, ?int $documentId, int $topN): array
    {
        $sql = 'SELECT s.id AS slice_id, s.document_id, s.chunk_seq, s.text, s.offset_start, s.offset_end, '
            . 'MATCH(s.text) AGAINST (? IN NATURAL LANGUAGE MODE) AS score_fulltext, d.title AS document_title '
            . 'FROM content_slice s LEFT JOIN content_document d ON d.id = s.document_id '
            . 'WHERE MATCH(s.text) AGAINST (? IN NATURAL LANGUAGE MODE)';
        $bindings = [$keyword, $keyword];
        if ($documentId !== null) {
            $sql .= ' AND s.document_id = ?';
            $bindings[] = $documentId;
        }
        $sql .= ' ORDER BY score_fulltext DESC, s.id ASC LIMIT ' . $topN;

        return Db::query($sql, $bindings);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function searchLike(string $keyword, ?int $documentId, int $topN): array
    {
        $sql = 'SELECT s.id AS slice_id, s.document_id, s.chunk_seq, s.text, s.offset_start, s.offset_end, '
            . 'NULL AS score_fulltext, d.title AS document_title '
            . 'FROM content_slice s LEFT JOIN content_document d ON d.id = s.document_id '
            . "WHERE (s.text LIKE ? ESCAPE '!')";
        $bindings = ['%' . $this->escapeLike($keyword) . '%'];
        if ($documentId !== null) {
            $sql .= ' AND s.document_id = ?';
            $bindings[] = $documentId;
        }
        $sql .= ' ORDER BY s.id ASC LIMIT ' . $topN;

        return Db::query($sql, $bindings);
    }

    /**
     * v1 段落级切块：保留 UTF-8 字节偏移；超长段落按 max_chars 强制断块。
     *
     * @return array<int, array{text: string, start: int, end: int}>
     */
    private function chunkText(string $text, int $maxChars, int $overlapChars): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (trim($text) === '') {
            return [];
        }
        $paragraphs = preg_split('/\n\s*\n/u', $text, -1, PREG_SPLIT_OFFSET_CAPTURE);
        if ($paragraphs === false) {
            $paragraphs = [[$text, 0]];
        }
        $pieces = [];
        foreach ($paragraphs as $para) {
            $paraText = (string) $para[0];
            $paraOffset = (int) $para[1];
            if (trim($paraText) === '') {
                continue;
            }
            $len = mb_strlen($paraText);
            if ($len <= $maxChars) {
                $pieces[] = [
                    'text'  => $paraText,
                    'start' => $paraOffset,
                    'end'   => $paraOffset + strlen($paraText),
                ];
                continue;
            }
            $charPos = 0;
            while ($charPos < $len) {
                $chunk = mb_substr($paraText, $charPos, $maxChars);
                $chunkLen = mb_strlen($chunk);
                if ($chunkLen <= 0) {
                    break;
                }
                $prefixBytes = strlen(mb_substr($paraText, 0, $charPos));
                $start = $paraOffset + $prefixBytes;
                $pieces[] = [
                    'text'  => $chunk,
                    'start' => $start,
                    'end'   => $start + strlen($chunk),
                ];
                $charPos += $chunkLen;
            }
        }
        if ($pieces === []) {
            return [];
        }

        $chunks = [];
        $currentPieces = [];
        $currentChars = 0;
        $overlapText = '';
        $overlapStart = null;

        $flush = function () use (
            &$chunks,
            &$currentPieces,
            &$currentChars,
            &$overlapText,
            &$overlapStart,
            $overlapChars
        ): void {
            if ($currentPieces === []) {
                return;
            }
            $body = implode("\n\n", array_map(static fn (array $p): string => $p['text'], $currentPieces));
            $chunkText = $overlapText !== '' ? ($overlapText . "\n\n" . $body) : $body;
            $start = ($overlapText !== '' && $overlapStart !== null)
                ? $overlapStart
                : $currentPieces[0]['start'];
            $end = $currentPieces[count($currentPieces) - 1]['end'];
            $chunks[] = ['text' => $chunkText, 'start' => $start, 'end' => $end];
            if ($overlapChars > 0 && mb_strlen($chunkText) > $overlapChars) {
                $overlapText = mb_substr($chunkText, -$overlapChars);
                $overlapStart = $end - strlen($overlapText);
                $currentChars = mb_strlen($overlapText) + 2;
            } else {
                $overlapText = '';
                $overlapStart = null;
                $currentChars = 0;
            }
            $currentPieces = [];
        };

        foreach ($pieces as $piece) {
            $pieceChars = mb_strlen($piece['text']);
            $separator = $currentPieces === [] ? 0 : 2;
            if ($currentPieces !== [] && ($currentChars + $separator + $pieceChars) > $maxChars) {
                $flush();
                $separator = $currentPieces === [] ? 0 : 2;
            }
            if ($currentPieces !== []) {
                $currentChars += 2;
            }
            $currentPieces[] = $piece;
            $currentChars += $pieceChars;
        }
        $flush();

        return $chunks;
    }

    /**
     * @param string[] $texts
     */
    private function mergeSlices(array $texts, string $strategy): string
    {
        if ($strategy === 'paragraph_only') {
            $paragraphs = [];
            foreach ($texts as $text) {
                foreach (preg_split('/\r\n|\r|\n/u', $text) ?: [] as $line) {
                    $line = trim($line);
                    if ($line !== '') {
                        $paragraphs[] = $line;
                    }
                }
            }

            return implode("\n\n", $paragraphs);
        }
        $merged = implode("\n\n", $texts);
        if ($strategy === 'strip_duplicate_whitespace') {
            $merged = preg_replace('/[ \t]+/u', ' ', $merged) ?? $merged;
            $merged = preg_replace('/\n{3,}/u', "\n\n", $merged) ?? $merged;
        }

        return trim($merged);
    }

    private function escapeLike(string $keyword): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword);
    }
}
