<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\MarkdownRenderer;
use think\facade\Db;

/**
 * 得到大脑笔记素材转资讯草稿（contracts/admin.yaml bijiItemConvert / bijiItemConvertBatch）。
 * - 单条：knowledge_item → article 草稿（type=article、status=draft、source_type=import_biji、source_ref=<knowledge_id>）；
 * - 不写 resource、不双写、不自动发布、不生成 publish_task、不写 entitlement；
 * - 幂等：查询 + 事务行锁 + article.biji_source_key 唯一索引保证同一 knowledge_id 只建一条；
 * - 批量：逐条独立事务、失败隔离，返回逐条 success / error_code / error_message；
 * - 每条成功写审计 article.create（对象 article，after 记录 source_type/source_ref）。
 */
class BijiConvertService
{
    public const SOURCE_TYPE = 'import_biji';
    public const MAX_BATCH = 200;

    /**
     * 单条转换：返回 ['knowledge_id', 'article_id', 'status' => 'draft']。
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function convert(int $knowledgeId, array $context): array
    {
        $this->assertPermission($context, 'integration.manage');
        if ($knowledgeId <= 0) {
            InputValidator::failField('knowledge_id', 'knowledge_id 必须为正整数');
        }
        $result = $this->convertOne($knowledgeId, $context);

        return [
            'knowledge_id' => $knowledgeId,
            'article_id'   => $result['article_id'],
            'status'       => 'draft',
        ];
    }

    /**
     * 批量转换：逐条独立事务、失败隔离，结果顺序与请求 knowledge_ids 一致。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function convertBatch(array $data, array $context): array
    {
        $this->assertPermission($context, 'integration.manage');
        $knowledgeIds = $this->parseKnowledgeIds($data);

        $results = [];
        $successCount = 0;
        $failedCount = 0;
        foreach ($knowledgeIds as $knowledgeId) {
            try {
                $result = $this->convertOne($knowledgeId, $context);
                $results[] = [
                    'knowledge_id'  => $knowledgeId,
                    'success'       => true,
                    'article_id'    => $result['article_id'],
                    'status'        => 'draft',
                    'error_code'    => null,
                    'error_message' => null,
                ];
                $successCount++;
            } catch (BusinessException $e) {
                $code = $e->getBizCode() > 0 ? $e->getBizCode() : 40001;
                $results[] = [
                    'knowledge_id'  => $knowledgeId,
                    'success'       => false,
                    'article_id'    => null,
                    'status'        => null,
                    'error_code'    => $code,
                    'error_message' => $this->sanitizeMessage($e->getMessage()),
                ];
                $failedCount++;
            } catch (\Throwable $e) {
                $results[] = [
                    'knowledge_id'  => $knowledgeId,
                    'success'       => false,
                    'article_id'    => null,
                    'status'        => null,
                    'error_code'    => 50000,
                    'error_message' => '内部错误',
                ];
                $failedCount++;
            }
        }

        return [
            'total'         => count($knowledgeIds),
            'success_count' => $successCount,
            'failed_count'  => $failedCount,
            'results'       => $results,
        ];
    }

    /**
     * 单条转换核心：独立事务内锁素材行、查重、建 article 草稿；审计在提交后写入。
     *
     * @param array<string, mixed> $context
     * @return array{article_id: int, created: bool}
     */
    private function convertOne(int $knowledgeId, array $context): array
    {
        $actorId = $this->adminIdOf($context);
        $auditAfter = null;
        $articleId = 0;
        $committed = false;

        Db::startTrans();
        try {
            $item = Db::table('knowledge_item')
                ->where('knowledge_id', $knowledgeId)
                ->lock(true)
                ->find();
            if ($item === null) {
                throw new BusinessException(404, 40401, '笔记素材不存在');
            }
            if ((string) ($item['status'] ?? '') !== 'active') {
                throw new BusinessException(409, 40902, '素材状态不允许转换');
            }

            $existing = $this->findExistingArticle($knowledgeId);
            if ($existing !== null) {
                Db::commit();
                $committed = true;

                return ['article_id' => (int) $existing['article_id'], 'created' => false];
            }

            $draft = $this->buildDraft($item, $knowledgeId);
            $articleId = (int) Db::table('article')->insertGetId($draft['insert']);
            if ($articleId <= 0) {
                throw new \RuntimeException('create article draft failed');
            }
            // 转换草稿保存同样生成 content_seo（不触发 WEB 构建）
            (new SeoService())->sync('article', $articleId, [
                'seo_override_present' => false,
                'content_changed'      => true,
                'actor_id'             => $actorId,
            ]);
            $auditAfter = $draft['audit'];
            $auditAfter['article_id'] = $articleId;
            Db::commit();
            $committed = true;
        } catch (\Throwable $e) {
            if (!$committed) {
                try {
                    Db::rollback();
                } catch (\Throwable $ignored) {
                    // 无活动事务时忽略回滚异常
                }
            }
            if ($e instanceof BusinessException) {
                throw $e;
            }
            if ($this->isDuplicateKeyError($e)) {
                // 并发重复转换：article.biji_source_key 唯一索引兜底，返回既有草稿（不重复写审计）
                $existing = $this->findExistingArticle($knowledgeId);
                if ($existing !== null) {
                    return ['article_id' => (int) $existing['article_id'], 'created' => false];
                }
            }
            throw new BusinessException(500, 50000, '创建资讯草稿失败');
        }

        (new AuditService())->write(
            $actorId,
            'article.create',
            'article',
            (string) $articleId,
            null,
            $auditAfter ?? []
        );

        return ['article_id' => $articleId, 'created' => true];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findExistingArticle(int $knowledgeId): ?array
    {
        $row = Db::table('article')
            ->field('article_id,status')
            ->where('biji_source_key', self::SOURCE_TYPE . ':' . $knowledgeId)
            ->order('article_id', 'asc')
            ->find();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $item knowledge_item 行
     * @return array{insert: array<string, mixed>, audit: array<string, mixed>}
     */
    private function buildDraft(array $item, int $knowledgeId): array
    {
        $title = trim((string) ($item['title'] ?? ''));
        if ($title === '') {
            $title = '得到大脑笔记 ' . $knowledgeId;
        }
        $title = mb_substr($title, 0, 255);

        $summaryRaw = $item['summary'] ?? null;
        $summary = is_string($summaryRaw) && trim($summaryRaw) !== ''
            ? mb_substr(trim($summaryRaw), 0, 500)
            : '';

        $content = is_string($item['content_text'] ?? null) ? (string) $item['content_text'] : '';
        if (trim($content) === '') {
            $content = $summary;
        }
        if (trim($content) === '') {
            $content = $title;
        }

        $now = date('Y-m-d H:i:s');
        $insert = [
            'type'         => 'article',
            'issue_no'     => null,
            'period_start' => null,
            'period_end'   => null,
            'title'        => $title,
            'summary'      => $summary,
            'cover_key'    => '',
            'tags'         => $this->encodeTags($this->normalizeTags($item['tags'] ?? null)),
            'content_md'   => $content,
            'content_html' => MarkdownRenderer::render($content),
            'status'       => 'draft',
            'source_type'  => self::SOURCE_TYPE,
            'source_ref'   => (string) $knowledgeId,
            'published_at' => null,
            'created_at'   => $now,
            'updated_at'   => $now,
        ];

        $audit = [
            'type'         => 'article',
            'title'        => $title,
            'status'       => 'draft',
            'source_type'  => self::SOURCE_TYPE,
            'source_ref'   => (string) $knowledgeId,
            'knowledge_id' => $knowledgeId,
        ];

        return ['insert' => $insert, 'audit' => $audit];
    }

    /**
     * @return string[]
     */
    private function normalizeTags(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $tags = [];
        foreach ($raw as $tag) {
            if (!is_string($tag)) {
                continue;
            }
            $tag = trim($tag);
            if ($tag === '') {
                continue;
            }
            $tags[] = mb_substr($tag, 0, 32);
            if (count($tags) >= 20) {
                break;
            }
        }

        return array_values($tags);
    }

    /**
     * @param string[] $tags
     */
    private function encodeTags(array $tags): string
    {
        $encoded = json_encode(array_values($tags), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? '[]' : $encoded;
    }

    /**
     * @param array<string, mixed> $data
     * @return int[]
     */
    private function parseKnowledgeIds(array $data): array
    {
        if (!array_key_exists('knowledge_ids', $data) || $data['knowledge_ids'] === null) {
            InputValidator::failField('knowledge_ids', 'knowledge_ids 必填');
        }
        $raw = $data['knowledge_ids'];
        if (!is_array($raw) || !array_is_list($raw)) {
            InputValidator::failField('knowledge_ids', 'knowledge_ids 必须为数组');
        }
        if (count($raw) < 1) {
            InputValidator::failField('knowledge_ids', 'knowledge_ids 至少包含 1 个元素');
        }
        if (count($raw) > self::MAX_BATCH) {
            InputValidator::failField('knowledge_ids', 'knowledge_ids 不能超过 ' . self::MAX_BATCH . ' 个');
        }
        $ids = [];
        $seen = [];
        foreach ($raw as $value) {
            if (is_int($value)) {
                $id = $value;
            } elseif (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
                $id = (int) trim($value);
            } else {
                InputValidator::failField('knowledge_ids', 'knowledge_ids 元素必须为正整数');
            }
            if ($id <= 0) {
                InputValidator::failField('knowledge_ids', 'knowledge_ids 元素必须为正整数');
            }
            if (isset($seen[$id])) {
                InputValidator::failField('knowledge_ids', 'knowledge_ids 不能重复');
            }
            $seen[$id] = true;
            $ids[] = $id;
        }

        return $ids;
    }

    private function isDuplicateKeyError(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, 'Integrity constraint violation: 1062');
    }

    private function sanitizeMessage(string $message): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $message) ?? '');
        if ($text === '') {
            $text = '转换失败';
        }

        return mb_substr($text, 0, 255);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function assertPermission(array $context, string $permission): void
    {
        $permissions = $context['permissions'] ?? ($context['admin']['permissions'] ?? []);
        if (!is_array($permissions) || !in_array($permission, $permissions, true)) {
            throw new BusinessException(403, 40301, "缺少 {$permission} 权限");
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}
