<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * C 端浏览历史服务（openapi.yaml，/view-histories 2 path / 4 op）。
 * - 仅登录用户记录、仅本人数据（默认：游客/匿名不记录）；
 * - 唯一键 (user_id, content_type, content_id) 原子 upsert：首次 view_count=1，重复浏览刷新 viewed_at 并 +1；
 * - 保留期默认 90 天：列表按 viewed_at 窗口过滤过期记录；物理清理任务本次未接线；
 * - 目标内容须存在且当前端可见，否则 404/40401；列表内嵌公开内容摘要，
 *   不可见时 available=false 且 resource/article=null，以 title_snapshot 兜底；
 * - 仅存服务端 viewed_at，不接受客户端时间，不存 IP/UA/设备指纹。
 */
class ViewHistoryService
{
    public const CONTENT_TYPE_ENUM = ['resource', 'article', 'weekly'];
    public const RETENTION_DAYS = 90;
    public const TITLE_SNAPSHOT_MAX_LENGTH = 200;

    /**
     * @return array{list: array<int, array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function listForUser(
        int $userId,
        array $viewer,
        mixed $contentTypeRaw,
        int $page,
        int $pageSize
    ): array {
        $contentType = $this->parseContentTypeFilter($contentTypeRaw);
        $cutoff = date('Y-m-d H:i:s', time() - self::RETENTION_DAYS * 86400);

        $query = Db::table('view_history')
            ->where('user_id', $userId)
            ->where('viewed_at', '>=', $cutoff);
        if ($contentType !== null) {
            $query->where('content_type', $contentType);
        }
        $total = (int) $query->count();
        $rows = $query->order('viewed_at', 'desc')
            ->order('history_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->formatHistories($rows, $viewer),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * 上报/更新浏览历史：按唯一键 upsert，返回最新记录。
     *
     * @return array<string, mixed>
     */
    public function recordForUser(int $userId, array $viewer, array $data): array
    {
        $contentType = InputValidator::requireEnum($data, 'content_type', self::CONTENT_TYPE_ENUM);
        if (!array_key_exists('content_id', $data) || $data['content_id'] === null || $data['content_id'] === '') {
            InputValidator::failField('content_id', 'content_id 必填');
        }
        $contentId = InputValidator::intValue('content_id', $data['content_id'], 1);

        $target = $this->resolveVisibleTarget($contentType, $contentId, $viewer);
        $now = date('Y-m-d H:i:s');
        $titleSnapshot = $this->titleSnapshot($target['title']);

        $sql = 'INSERT INTO `view_history` '
            . '(`user_id`, `content_type`, `content_id`, `title_snapshot`, `view_count`, `viewed_at`, `created_at`, `updated_at`) '
            . 'VALUES (?, ?, ?, ?, 1, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE '
            . '`title_snapshot` = VALUES(`title_snapshot`), '
            . '`view_count` = `view_count` + 1, '
            . '`viewed_at` = VALUES(`viewed_at`), '
            . '`updated_at` = VALUES(`updated_at`)';
        Db::execute($sql, [
            $userId,
            $contentType,
            $contentId,
            $titleSnapshot,
            $now,
            $now,
            $now,
        ]);

        $row = Db::table('view_history')
            ->where('user_id', $userId)
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->find();
        if (!is_array($row)) {
            throw new \RuntimeException('upsert view history failed');
        }

        return $this->formatHistoryRow($row, $target['resource'], $target['article']);
    }

    /**
     * @return array{deleted_count: int}
     */
    public function removeForUser(int $userId, int $historyId): array
    {
        $deleted = (int) Db::table('view_history')
            ->where('history_id', $historyId)
            ->where('user_id', $userId)
            ->delete();
        if ($deleted <= 0) {
            throw new BusinessException(404, 40401, '浏览历史记录不存在');
        }

        return ['deleted_count' => $deleted];
    }

    /**
     * @return array{deleted_count: int}
     */
    public function clearForUser(int $userId): array
    {
        $deleted = (int) Db::table('view_history')->where('user_id', $userId)->delete();

        return ['deleted_count' => $deleted];
    }

    /**
     * 管理端用户浏览历史只读查询（GET /adminapi/view-histories；脱敏）。
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function adminList(array $filters, int $page, int $pageSize): array
    {
        $query = Db::table('view_history');

        $userId = $this->optionalPositiveInt($filters, 'user_id');
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $contentType = $this->parseContentTypeFilter($filters['content_type'] ?? null);
        if ($contentType !== null) {
            $query->where('content_type', $contentType);
        }

        $contentId = $this->optionalPositiveInt($filters, 'content_id');
        if ($contentId !== null) {
            if ($contentType === null) {
                InputValidator::failField('content_id', 'content_id 需与 content_type 同用');
            }
            $query->where('content_id', $contentId);
        }

        foreach (['viewed_from' => '>=', 'viewed_to' => '<='] as $field => $op) {
            $raw = $filters[$field] ?? '';
            if ($raw !== null && $raw !== '') {
                $dt = InputValidator::dateTime($field, $raw);
                if ($dt !== null) {
                    $query->where('viewed_at', $op, $dt);
                }
            }
        }

        $total = (int) $query->count();
        $rows = $query->order('viewed_at', 'desc')
            ->order('history_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->formatAdminHistories($rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    private function optionalPositiveInt(array $filters, string $field): ?int
    {
        if (!array_key_exists($field, $filters) || $filters[$field] === null || $filters[$field] === '') {
            return null;
        }
        if (is_array($filters[$field])) {
            InputValidator::failField($field, "{$field} 必须为大于等于 1 的整数");
        }

        return InputValidator::intValue($field, $filters[$field], 1);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function formatAdminHistories(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $resourceIds = [];
        $articleIds = [];
        $weeklyIds = [];
        foreach ($rows as $row) {
            $type = (string) $row['content_type'];
            $id = (int) $row['content_id'];
            if ($type === 'resource') {
                $resourceIds[] = $id;
            } elseif ($type === 'article') {
                $articleIds[] = $id;
            } elseif ($type === 'weekly') {
                $weeklyIds[] = $id;
            }
        }

        $viewer = ['platform' => 'h5', 'channel' => 'h5', 'os' => 'other', 'user_id' => null];
        $resourceMap = $resourceIds !== []
            ? (new PublicResourceService())->publicItemsByIds($resourceIds, $viewer)
            : [];
        $articleMap = $articleIds !== []
            ? (new ArticleService())->publicItemsByIds($articleIds, 'article', null)
            : [];
        $weeklyMap = $weeklyIds !== []
            ? (new ArticleService())->publicItemsByIds($weeklyIds, 'weekly', null)
            : [];

        $resourceTitles = [];
        if ($resourceIds !== []) {
            foreach (Db::table('resource')
                ->whereIn('resource_id', array_values(array_unique($resourceIds)))
                ->field('resource_id,title')
                ->select()
                ->toArray() as $target) {
                $resourceTitles[(int) $target['resource_id']] = (string) $target['title'];
            }
        }
        $articleTitles = ['article' => [], 'weekly' => []];
        if ($articleIds !== [] || $weeklyIds !== []) {
            $allArticleIds = array_values(array_unique(array_merge($articleIds, $weeklyIds)));
            foreach (Db::table('article')
                ->whereIn('article_id', $allArticleIds)
                ->field('article_id,type,title')
                ->select()
                ->toArray() as $target) {
                $type = (string) ($target['type'] ?? '');
                if (isset($articleTitles[$type])) {
                    $articleTitles[$type][(int) $target['article_id']] = (string) $target['title'];
                }
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $type = (string) $row['content_type'];
            $id = (int) $row['content_id'];
            $title = null;
            $available = false;
            if ($type === 'resource') {
                $title = $resourceTitles[$id] ?? null;
                $available = isset($resourceMap[$id]);
            } elseif ($type === 'article') {
                $title = $articleTitles['article'][$id] ?? null;
                $available = isset($articleMap[$id]);
            } elseif ($type === 'weekly') {
                $title = $articleTitles['weekly'][$id] ?? null;
                $available = isset($weeklyMap[$id]);
            }
            $out[] = [
                'history_id'     => (int) $row['history_id'],
                'user_id'        => (int) $row['user_id'],
                'content_type'   => $type,
                'content_id'     => $id,
                'title_snapshot' => (string) ($row['title_snapshot'] ?? ''),
                'content_title'  => $title,
                'view_count'     => (int) ($row['view_count'] ?? 0),
                'viewed_at'      => TimeFormat::rfc3339((string) $row['viewed_at']),
                'available'      => $available,
            ];
        }

        return $out;
    }

    private function parseContentTypeFilter(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return null;
            }
        }

        return InputValidator::enumValue('content_type', $raw, self::CONTENT_TYPE_ENUM);
    }

    /**
     * 校验目标内容存在且当前端可见；不可见/不存在统一 404/40401。
     *
     * @return array{title: string, resource: ?array<string, mixed>, article: ?array<string, mixed>}
     */
    private function resolveVisibleTarget(string $contentType, int $contentId, array $viewer): array
    {
        if ($contentType === 'resource') {
            $items = (new PublicResourceService())->publicItemsByIds([$contentId], $viewer);
            if (!isset($items[$contentId])) {
                throw new BusinessException(404, 40401, '内容不存在');
            }

            return [
                'title'    => (string) $items[$contentId]['title'],
                'resource' => $items[$contentId],
                'article'  => null,
            ];
        }

        $items = (new ArticleService())->publicItemsByIds([$contentId], $contentType, $this->mpChannel($viewer));
        if (!isset($items[$contentId])) {
            throw new BusinessException(404, 40401, '内容不存在');
        }

        return [
            'title'    => (string) $items[$contentId]['title'],
            'resource' => null,
            'article'  => $items[$contentId],
        ];
    }

    /**
     * 当前端映射：X-Client-Platform=mp-weixin 或显式 query_channel=mp 时启用过滤（同默认口径）。
     */
    private function mpChannel(array $viewer): ?string
    {
        if (($viewer['query_channel'] ?? null) === 'mp' || ($viewer['channel'] ?? '') === 'mp-weixin') {
            return 'mp';
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function formatHistories(array $rows, array $viewer): array
    {
        if ($rows === []) {
            return [];
        }
        $resourceIds = [];
        $articleIds = [];
        $weeklyIds = [];
        foreach ($rows as $row) {
            $type = (string) $row['content_type'];
            $id = (int) $row['content_id'];
            if ($type === 'resource') {
                $resourceIds[] = $id;
            } elseif ($type === 'article') {
                $articleIds[] = $id;
            } elseif ($type === 'weekly') {
                $weeklyIds[] = $id;
            }
        }

        $resourceMap = $resourceIds !== []
            ? (new PublicResourceService())->publicItemsByIds($resourceIds, $viewer)
            : [];
        $mpChannel = $this->mpChannel($viewer);
        $articleMap = $articleIds !== []
            ? (new ArticleService())->publicItemsByIds($articleIds, 'article', $mpChannel)
            : [];
        $weeklyMap = $weeklyIds !== []
            ? (new ArticleService())->publicItemsByIds($weeklyIds, 'weekly', $mpChannel)
            : [];

        $out = [];
        foreach ($rows as $row) {
            $type = (string) $row['content_type'];
            $id = (int) $row['content_id'];
            $resource = null;
            $article = null;
            if ($type === 'resource') {
                $resource = $resourceMap[$id] ?? null;
            } elseif ($type === 'article') {
                $article = $articleMap[$id] ?? null;
            } elseif ($type === 'weekly') {
                $article = $weeklyMap[$id] ?? null;
            }
            $out[] = $this->formatHistoryRow($row, $resource, $article);
        }

        return $out;
    }

    private function formatHistoryRow(array $row, ?array $resource, ?array $article): array
    {
        $contentType = (string) $row['content_type'];
        $available = $contentType === 'resource' ? $resource !== null : $article !== null;

        return [
            'history_id'     => (int) $row['history_id'],
            'content_type'   => $contentType,
            'content_id'     => (int) $row['content_id'],
            'title_snapshot' => (string) ($row['title_snapshot'] ?? ''),
            'view_count'     => (int) ($row['view_count'] ?? 0),
            'viewed_at'      => TimeFormat::rfc3339((string) $row['viewed_at']),
            'available'      => $available,
            'resource'       => $available && $contentType === 'resource' ? $resource : null,
            'article'        => $available && $contentType !== 'resource' ? $article : null,
        ];
    }

    private function titleSnapshot(string $title): string
    {
        return mb_substr(trim($title), 0, self::TITLE_SNAPSHOT_MAX_LENGTH, 'UTF-8');
    }
}
