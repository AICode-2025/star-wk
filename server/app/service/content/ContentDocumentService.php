<?php
declare(strict_types=1);

namespace app\service\content;

use app\exception\BusinessException;
use app\service\AuditService;
use app\service\BijiClient;
use app\storage\StorageFactory;
use app\support\InputValidator;
use think\facade\Db;

/**
 * 内容中台 · 内容文档（contracts/admin.yaml 2.1.0，G1 /content/documents*）。
 * - 列表/详情/归档（status=archived + 关联切片软清空）；
 * - 得到大脑导入（source_type=biji，幂等键 source_type+source_id）；
 * - 本地上传 PDF/Word（multipart 直传或 storage_key 触发解析）。
 */
class ContentDocumentService extends ContentBaseService
{
    public const SOURCE_TYPE_ENUM = ['biji', 'feishu', 'local_upload', 'manual'];
    public const STATUS_ENUM = ['draft', 'slicing', 'sliced', 'generating', 'generated', 'archived'];
    public const MEDIA_TYPE_ENUM = ['text', 'image', 'pdf', 'word'];
    public const IMPORT_SCOPE_ENUM = ['knowledge_base', 'directory', 'note_ids'];
    public const SORT_FIELDS = ['id', 'created_at', 'updated_at'];
    public const LIST_CONTENT_PREVIEW_CHARS = 500;
    public const UPLOAD_EXTENSION_ENUM = ['pdf', 'doc', 'docx'];

    private ?BijiClient $bijiClient;
    private ContentTextExtractor $extractor;

    public function __construct(?BijiClient $bijiClient = null, ?ContentTextExtractor $extractor = null)
    {
        $this->bijiClient = $bijiClient;
        $this->extractor = $extractor ?? new ContentTextExtractor();
    }

    /**
     * GET /content/documents
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function listDocuments(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $this->assertPermission($context, 'content.documents.view');
        $this->assertDataScope($context);
        $sortMap = ['id' => 'id', 'created_at' => 'created_at', 'updated_at' => 'updated_at'];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('content_document');
        $sourceType = $filters['source_type'] ?? '';
        if ($sourceType !== null && $sourceType !== '') {
            $query->where('source_type', InputValidator::enumValue('source_type', $sourceType, self::SOURCE_TYPE_ENUM));
        }
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $keyword = is_string($filters['keyword'] ?? null) ? trim((string) $filters['keyword']) : '';
        if ($keyword !== '') {
            $like = '%' . $this->escapeLike($keyword) . '%';
            $query->whereRaw(
                "(`title` LIKE ? ESCAPE '!' OR `summary` LIKE ? ESCAPE '!' OR `content_text` LIKE ? ESCAPE '!')",
                [$like, $like, $like]
            );
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->order('id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->formatDocument($row, true);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * GET /content/documents/{document_id}
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function detail(int $documentId, array $context): array
    {
        $this->assertPermission($context, 'content.documents.view');
        $this->assertDataScope($context);
        $row = $this->findOrFail($documentId);

        return $this->formatDocument($row, false);
    }

    /**
     * DELETE /content/documents/{document_id}：归档并软清空关联切片。
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function archive(int $documentId, array $context): array
    {
        $this->assertPermission($context, 'content.documents.manage');
        $this->assertDataScope($context);
        $row = $this->findOrFail($documentId);
        $status = (string) $row['status'];
        if (!in_array($status, ['draft', 'slicing', 'sliced'], true)) {
            throw new BusinessException(409, 40902, '当前状态不允许归档');
        }

        $now = $this->now();
        $actorId = $this->adminIdOf($context);
        Db::startTrans();
        try {
            Db::table('content_document')->where('id', $documentId)->update([
                'status'     => 'archived',
                'updated_at' => $now,
            ]);
            // 切片表无状态列：软删除采用清空 text/embedding 并更新 hash，保留行记录
            Db::table('content_slice')->where('document_id', $documentId)->update([
                'text'         => '',
                'content_hash' => hash('sha256', ''),
                'tokens_count' => 0,
                'embedding'    => null,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $after = $this->findOrFail($documentId);
        (new AuditService())->write(
            $actorId,
            'content_document.archive',
            'content_document',
            (string) $documentId,
            $this->auditPayload($row),
            $this->auditPayload($after)
        );

        return $this->formatDocument($after, false);
    }

    /**
     * POST /content/documents/import-biji：拉取得到大脑笔记落 content_document。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function importBiji(array $data, array $context): array
    {
        $this->assertPermission($context, 'content.documents.import');
        $this->assertDataScope($context);
        $validated = $this->validateImportBiji($data);

        $client = $this->bijiClient ?? new BijiClient();
        if (!$client->isRemote() && $client->mode() === 'mock') {
            throw new BusinessException(422, 42218, '业务参数未配置');
        }

        $imported = 0;
        $duplicated = 0;
        $failed = 0;
        $notes = [];
        $scope = $validated['scope'];
        $scopeRef = $validated['scope_ref'];
        $limit = $validated['limit'];

        if ($scope === 'note_ids') {
            foreach ($validated['note_ids'] as $noteId) {
                try {
                    $notes[] = $client->fetchNote($noteId);
                } catch (\Throwable $e) {
                    $failed++;
                }
            }
        } else {
            $params = [
                'mode'  => 'full',
                'limit' => $limit,
            ];
            if ($scope === 'knowledge_base') {
                $params['scope'] = 'knowledge_base';
                $params['knowledge_base_id'] = $scopeRef;
            } else {
                $params['scope'] = 'notes';
                $params['directory_id'] = $scopeRef;
            }
            $result = $client->fetchNotes($params);
            $notes = isset($result['notes']) && is_array($result['notes']) ? $result['notes'] : [];
        }

        foreach ($notes as $rawNote) {
            if (!is_array($rawNote)) {
                $failed++;
                continue;
            }
            $mapped = $this->mapBijiNote($rawNote, $scope, $scopeRef);
            if ($mapped === null) {
                $failed++;
                continue;
            }
            $existing = Db::table('content_document')
                ->where('source_type', 'biji')
                ->where('source_id', $mapped['source_id'])
                ->find();
            if ($existing !== null) {
                $duplicated++;
                continue;
            }
            $now = $this->now();
            try {
                Db::table('content_document')->insert([
                    'source_type'  => 'biji',
                    'source_id'    => $mapped['source_id'],
                    'source_url'   => $mapped['source_url'],
                    'title'        => $mapped['title'],
                    'summary'      => $mapped['summary'],
                    'content_text' => $mapped['content_text'],
                    'media_type'   => 'text',
                    'word_count'   => $mapped['word_count'],
                    'extra'        => $this->encodeJson($mapped['extra']),
                    'status'       => 'draft',
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ]);
                $imported++;
            } catch (\Throwable $e) {
                if ($this->isDuplicateKey($e)) {
                    $duplicated++;
                } else {
                    $failed++;
                }
            }
        }

        $stats = [
            'imported_count'   => $imported,
            'duplicated_count' => $duplicated,
            'failed_count'     => $failed,
            'job_id'           => null,
        ];
        (new AuditService())->write(
            $this->adminIdOf($context),
            'content_document.import_biji',
            'content_document',
            $scope . ($scopeRef !== '' ? ':' . $scopeRef : ''),
            null,
            array_merge($stats, [
                'scope'     => $scope,
                'scope_ref' => $scopeRef,
                'limit'     => $limit,
            ])
        );

        return $stats;
    }

    /**
     * POST /content/documents/upload（multipart/form-data 直传）。
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function uploadMultipart(
        string $content,
        string $filename,
        ?string $title,
        ?string $mediaType,
        array $context
    ): array {
        $this->assertPermission($context, 'content.documents.import');
        $this->assertDataScope($context);
        $filename = trim($filename);
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $this->assertUploadExtension($extension, 'file');
        $this->assertUploadSize($content, 'file');

        $sourceId = 'multipart:' . hash('sha256', $content);
        $sourceUrl = mb_substr($filename !== '' ? $filename : ('upload.' . $extension), 0, 1024);
        $extra = [
            'original_filename' => mb_substr($filename, 0, 255),
            'extension'         => $extension,
            'storage_key'       => null,
        ];

        return $this->storeUploadedDocument(
            $content,
            $extension,
            $title,
            $mediaType,
            $sourceId,
            $sourceUrl,
            $extra,
            $context,
            'file'
        );
    }

    /**
     * POST /content/documents/upload（application/json storage_key）。
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function uploadStorageKey(string $storageKey, ?string $title, array $context): array
    {
        $this->assertPermission($context, 'content.documents.import');
        $this->assertDataScope($context);
        $storageKey = trim($storageKey);
        if ($storageKey === '' || strlen($storageKey) > 255) {
            InputValidator::failField('storage_key', 'storage_key 必填且不超过 255 字符');
        }
        if (str_contains($storageKey, '..') || str_starts_with($storageKey, '/') || str_contains($storageKey, '\\')) {
            InputValidator::failField('storage_key', 'storage_key 非法', 40002);
        }
        $extension = strtolower((string) pathinfo($storageKey, PATHINFO_EXTENSION));
        $this->assertUploadExtension($extension, 'storage_key');
        try {
            $content = StorageFactory::make()->get($storageKey);
        } catch (\Throwable $e) {
            throw new BusinessException(422, 40001, '文件读取失败', [
                'fields' => ['storage_key' => ['文件读取失败']],
            ]);
        }
        $this->assertUploadSize($content, 'storage_key');
        $extra = [
            'original_filename' => mb_substr(basename($storageKey), 0, 255),
            'extension'         => $extension,
            'storage_key'       => $storageKey,
        ];

        return $this->storeUploadedDocument(
            $content,
            $extension,
            $title,
            null,
            $storageKey,
            $storageKey,
            $extra,
            $context,
            'storage_key'
        );
    }

    /**
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function storeUploadedDocument(
        string $content,
        string $extension,
        ?string $title,
        ?string $mediaTypeInput,
        string $sourceId,
        string $sourceUrl,
        array $extra,
        array $context,
        string $field
    ): array {
        $inferred = $this->extractor->mediaTypeOf($extension);
        if ($mediaTypeInput !== null && trim($mediaTypeInput) !== '') {
            $provided = InputValidator::enumValue('media_type', trim($mediaTypeInput), ['pdf', 'word']);
            if ($provided !== $inferred) {
                InputValidator::failField('media_type', 'media_type 与文件扩展名不一致', 40002);
            }
            $inferred = $provided;
        }

        $existing = Db::table('content_document')
            ->where('source_type', 'local_upload')
            ->where('source_id', $sourceId)
            ->find();
        if ($existing !== null) {
            return [
                'document_id' => (int) $existing['id'],
                'media_type'  => (string) $existing['media_type'],
                'word_count'  => (int) $existing['word_count'],
            ];
        }

        $text = $this->extractor->extract($content, $extension);
        $wordCount = mb_strlen($text);
        $docTitle = trim((string) ($title ?? ''));
        if ($docTitle === '') {
            $docTitle = trim((string) pathinfo((string) ($extra['original_filename'] ?? ''), PATHINFO_FILENAME));
        }
        if ($docTitle === '') {
            $docTitle = '本地上传文档';
        }
        $docTitle = mb_substr($docTitle, 0, 512);
        $summary = mb_substr($text, 0, 1000);
        $now = $this->now();
        $actorId = $this->adminIdOf($context);

        try {
            $documentId = (int) Db::table('content_document')->insertGetId([
                'source_type'  => 'local_upload',
                'source_id'    => $sourceId,
                'source_url'   => mb_substr($sourceUrl, 0, 1024),
                'title'        => $docTitle,
                'summary'      => $summary,
                'content_text' => $text,
                'media_type'   => $inferred,
                'word_count'   => $wordCount,
                'extra'        => $this->encodeJson($extra),
                'status'       => 'draft',
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                $existing = Db::table('content_document')
                    ->where('source_type', 'local_upload')
                    ->where('source_id', $sourceId)
                    ->find();
                if ($existing !== null) {
                    return [
                        'document_id' => (int) $existing['id'],
                        'media_type'  => (string) $existing['media_type'],
                        'word_count'  => (int) $existing['word_count'],
                    ];
                }
            }
            throw $e;
        }
        if ($documentId <= 0) {
            throw new BusinessException(500, 50000, '文档创建失败');
        }

        (new AuditService())->write(
            $actorId,
            'content_document.upload',
            'content_document',
            (string) $documentId,
            null,
            [
                'source_type' => 'local_upload',
                'source_id'   => $sourceId,
                'media_type'  => $inferred,
                'word_count'  => $wordCount,
                'title'       => $docTitle,
            ]
        );

        return [
            'document_id' => $documentId,
            'media_type'  => $inferred,
            'word_count'  => $wordCount,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{scope: string, scope_ref: string, note_ids: string[], limit: int}
     */
    private function validateImportBiji(array $data): array
    {
        $scope = InputValidator::requireEnum($data, 'scope', self::IMPORT_SCOPE_ENUM);
        $scopeRef = InputValidator::optionalString($data, 'scope_ref', 255, true, '') ?? '';
        $limit = 200;
        if (array_key_exists('limit', $data) && $data['limit'] !== null) {
            $limit = InputValidator::intValue('limit', $data['limit'], 1, 1000);
        }
        $noteIds = [];
        if ($scope === 'note_ids') {
            if (!array_key_exists('note_ids', $data) || !is_array($data['note_ids']) || !array_is_list($data['note_ids'])) {
                InputValidator::failField('note_ids', 'note_ids 必须为数组');
            }
            if (count($data['note_ids']) < 1 || count($data['note_ids']) > 500) {
                InputValidator::failField('note_ids', 'note_ids 条数须为 1-500');
            }
            foreach ($data['note_ids'] as $value) {
                if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 255) {
                    InputValidator::failField('note_ids', 'note_ids 元素必须为非空字符串且不超过 255 字符');
                }
                $noteIds[] = trim($value);
            }
        } elseif ($scopeRef === '') {
            InputValidator::failField('scope_ref', 'scope_ref 必填');
        }

        return [
            'scope'     => $scope,
            'scope_ref' => $scope === 'note_ids' ? '' : $scopeRef,
            'note_ids'  => $noteIds,
            'limit'     => $limit,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null
     */
    private function mapBijiNote(array $raw, string $scope, string $scopeRef): ?array
    {
        $noteId = $this->stringField($raw, ['note_id', 'noteId', 'id'], 255);
        if ($noteId === '') {
            return null;
        }
        $title = $this->stringField($raw, ['title', 'name'], 512);
        if ($title === '') {
            $title = '得到大脑笔记 ' . $noteId;
        }
        $summary = $this->nullableTextField($raw, ['summary', 'abstract']) ?? '';
        $summary = mb_substr($summary, 0, 1000);
        $contentKeys = $this->isReferenceNote($raw)
            ? ['ref_content', 'content_text', 'content', 'content_md', 'markdown', 'text']
            : ['content_text', 'content', 'content_md', 'markdown', 'text', 'ref_content'];
        $content = $this->nullableTextField($raw, $contentKeys) ?? '';
        $sourceUrl = $this->stringField($raw, ['source_url', 'url'], 1024);
        $extra = [
            'tags'              => $this->normalizeTags($raw['tags'] ?? null),
            'knowledge_base_id' => $this->stringField($raw, ['knowledge_base_id', 'knowledgeBaseId', 'kb_id'], 128),
            'directory_id'      => $this->stringField($raw, ['directory_id', 'directoryId', 'dir_id'], 128),
            'note_updated_at'   => $this->stringField($raw, ['note_updated_at', 'updated_at', 'updatedAt'], 64),
            'scope'             => $scope,
            'scope_ref'         => $scopeRef,
        ];

        return [
            'source_id'    => $noteId,
            'source_url'   => $sourceUrl === '' ? null : $sourceUrl,
            'title'        => $title,
            'summary'      => $summary,
            'content_text' => $content,
            'word_count'   => mb_strlen($content),
            'extra'        => $extra,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $documentId): array
    {
        $row = Db::table('content_document')->where('id', $documentId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '内容文档不存在');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatDocument(array $row, bool $truncateContent): array
    {
        $extra = $this->decodeJson($row['extra'] ?? null);
        $content = (string) ($row['content_text'] ?? '');
        if ($truncateContent) {
            $content = $this->truncate($content, self::LIST_CONTENT_PREVIEW_CHARS);
        }
        $sourceUrl = $row['source_url'] ?? null;

        return [
            'id'           => (int) $row['id'],
            'source_type'  => (string) $row['source_type'],
            'source_id'    => (string) $row['source_id'],
            'source_url'   => ($sourceUrl === null || $sourceUrl === '') ? null : (string) $sourceUrl,
            'title'        => (string) ($row['title'] ?? ''),
            'summary'      => (string) ($row['summary'] ?? ''),
            'content_text' => $content,
            'media_type'   => (string) ($row['media_type'] ?? 'text'),
            'word_count'   => (int) ($row['word_count'] ?? 0),
            'extra'        => is_array($extra) ? $extra : null,
            'status'       => (string) $row['status'],
            'created_at'   => $this->formatTime($row['created_at'] ?? null),
            'updated_at'   => $this->formatTime($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function auditPayload(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'source_type' => (string) $row['source_type'],
            'source_id'   => (string) $row['source_id'],
            'title'       => (string) ($row['title'] ?? ''),
            'status'      => (string) $row['status'],
        ];
    }

    private function assertUploadExtension(string $extension, string $field): void
    {
        if ($extension === '' || !in_array($extension, self::UPLOAD_EXTENSION_ENUM, true)) {
            throw new BusinessException(422, 40002, '文件类型不支持', [
                'fields' => [$field => ['扩展名必须在允许列表内（pdf/doc/docx）']],
            ]);
        }
    }

    private function assertUploadSize(string $content, string $field): void
    {
        $max = (int) config('content.upload_max_size_bytes', 0);
        if ($max <= 0) {
            $max = (int) config('upload.max_size_bytes', 0);
        }
        if ($max <= 0) {
            $max = 52428800;
        }
        if (strlen($content) > $max) {
            throw new BusinessException(422, 40001, '文件大小超过上限', [
                'fields' => [$field => ['文件大小超过上限']],
            ]);
        }
    }

    /**
     * @param string[] $keys
     * @param array<string, mixed> $raw
     */
    private function stringField(array $raw, array $keys, int $maxLen): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $value = $raw[$key];
            if (is_string($value)) {
                $text = trim($value);
            } elseif (is_int($value)) {
                $text = (string) $value;
            } else {
                continue;
            }
            if ($text === '') {
                continue;
            }

            return mb_substr($text, 0, $maxLen);
        }

        return '';
    }

    /**
     * @param string[] $keys
     * @param array<string, mixed> $raw
     */
    private function nullableTextField(array $raw, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $value = $raw[$key];
            if (is_string($value)) {
                if (trim($value) !== '') {
                    return $value;
                }
                continue;
            }
            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function isReferenceNote(array $raw): bool
    {
        foreach (['is_reference', 'isReference', 'is_ref', 'isRef'] as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $value = $raw[$key];
            if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
                return true;
            }
        }
        foreach (['note_type', 'noteType', 'type', 'category', 'kind', 'note_kind', 'source_type'] as $key) {
            if (!array_key_exists($key, $raw) || !is_string($raw[$key])) {
                continue;
            }
            if (in_array(strtolower(trim($raw[$key])), ['reference', 'ref', 'quote', 'quoted', 'citation', 'refer', '引用', '参考', '摘录'], true)) {
                return true;
            }
        }
        $ref = $raw['ref_content'] ?? null;
        $content = $raw['content'] ?? null;
        if (is_string($ref) && trim($ref) !== '' && ($content === null || $content === '' || $content === [])) {
            return true;
        }

        return false;
    }

    /**
     * @return string[]
     */
    private function normalizeTags(mixed $value): array
    {
        $raw = [];
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_string($item)) {
                    $raw[] = trim($item);
                } elseif (is_array($item) && isset($item['name']) && is_string($item['name'])) {
                    $raw[] = trim($item['name']);
                } elseif (is_int($item)) {
                    $raw[] = (string) $item;
                }
            }
        } elseif (is_string($value) && trim($value) !== '') {
            foreach (preg_split('/[,，、]/u', $value) ?: [] as $part) {
                $raw[] = trim($part);
            }
        }
        $tags = [];
        foreach ($raw as $tag) {
            if ($tag !== '' && !in_array($tag, $tags, true)) {
                $tags[] = mb_substr($tag, 0, 32);
            }
        }

        return array_slice($tags, 0, 20);
    }

    private function escapeLike(string $keyword): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword);
    }
}
