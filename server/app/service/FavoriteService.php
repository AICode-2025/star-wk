<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * C 端收藏服务（openapi.yaml，/favorites 2 path / 4 op）。
 * - 仅本人数据；唯一键 (user_id, content_type, content_id)，重复收藏按默认口径幂等返回 created=false；
 * - 目标内容须存在且当前端可见（资源/资讯/周报 status=published + 通道/小程序可见性），否则 404/40401；
 * - 收藏上限默认 2000（待确认），超限 422/42216（data.fields.favorites）；
 * - 列表内嵌公开内容摘要（ResourceListItem / ArticleListItem），不可见时 available=false 且内嵌对象为 null；
 * - 不返回正文、下载地址、签名 URL、外链真实 URL 或他人数据。
 */
class FavoriteService
{
    public const CONTENT_TYPE_ENUM = ['resource', 'article', 'weekly'];
    public const MAX_FAVORITES = 2000;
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

        $query = Db::table('favorite')->where('user_id', $userId);
        if ($contentType !== null) {
            $query->where('content_type', $contentType);
        }
        $total = (int) $query->count();
        $rows = $query->order('created_at', 'desc')
            ->order('favorite_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->formatFavorites($rows, $viewer),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * @return array{favorite: array<string, mixed>, created: bool}
     */
    public function addForUser(int $userId, array $viewer, array $data): array
    {
        $contentType = InputValidator::requireEnum($data, 'content_type', self::CONTENT_TYPE_ENUM);
        if (!array_key_exists('content_id', $data) || $data['content_id'] === null || $data['content_id'] === '') {
            InputValidator::failField('content_id', 'content_id 必填');
        }
        $contentId = InputValidator::intValue('content_id', $data['content_id'], 1);

        $target = $this->resolveVisibleTarget($contentType, $contentId, $viewer);

        $existing = $this->findFavorite($userId, $contentType, $contentId);
        if ($existing !== null) {
            return [
                'favorite' => $this->formatFavoriteRow($existing, $target['resource'], $target['article']),
                'created'  => false,
            ];
        }

        $count = (int) Db::table('favorite')->where('user_id', $userId)->count();
        if ($count >= self::MAX_FAVORITES) {
            throw new BusinessException(422, 42216, '收藏数量已达上限', [
                'fields' => ['favorites' => ['收藏数量已达上限']],
            ]);
        }

        $now = date('Y-m-d H:i:s');
        try {
            $favoriteId = (int) Db::table('favorite')->insertGetId([
                'user_id'        => $userId,
                'content_type'   => $contentType,
                'content_id'     => $contentId,
                'title_snapshot' => $this->titleSnapshot($target['title']),
                'created_at'     => $now,
            ]);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                $existing = $this->findFavorite($userId, $contentType, $contentId);
                if ($existing !== null) {
                    return [
                        'favorite' => $this->formatFavoriteRow($existing, $target['resource'], $target['article']),
                        'created'  => false,
                    ];
                }
            }
            throw $e;
        }

        $row = Db::table('favorite')->where('favorite_id', $favoriteId)->find();
        if ($row === null) {
            throw new \RuntimeException('create favorite failed');
        }

        return [
            'favorite' => $this->formatFavoriteRow($row, $target['resource'], $target['article']),
            'created'  => true,
        ];
    }

    /**
     * @return array{deleted_count: int}
     */
    public function removeForUser(int $userId, int $favoriteId): array
    {
        $deleted = (int) Db::table('favorite')
            ->where('favorite_id', $favoriteId)
            ->where('user_id', $userId)
            ->delete();
        if ($deleted <= 0) {
            throw new BusinessException(404, 40401, '收藏记录不存在');
        }

        return ['deleted_count' => $deleted];
    }

    /**
     * @return array{deleted_count: int}
     */
    public function clearForUser(int $userId): array
    {
        $deleted = (int) Db::table('favorite')->where('user_id', $userId)->delete();

        return ['deleted_count' => $deleted];
    }

    /**
     * 管理端用户收藏只读查询（GET /adminapi/favorites；脱敏，不返回用户敏感身份信息/正文/下载地址）。
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function adminList(array $filters, int $page, int $pageSize): array
    {
        $query = Db::table('favorite');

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

        foreach (['created_from' => '>=', 'created_to' => '<='] as $field => $op) {
            $raw = $filters[$field] ?? '';
            if ($raw !== null && $raw !== '') {
                $dt = InputValidator::dateTime($field, $raw);
                if ($dt !== null) {
                    $query->where('created_at', $op, $dt);
                }
            }
        }

        $total = (int) $query->count();
        $rows = $query->order('created_at', 'desc')
            ->order('favorite_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->formatAdminFavorites($rows),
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
    private function formatAdminFavorites(array $rows): array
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
                'favorite_id'    => (int) $row['favorite_id'],
                'user_id'        => (int) $row['user_id'],
                'content_type'   => $type,
                'content_id'     => $id,
                'title_snapshot' => (string) ($row['title_snapshot'] ?? ''),
                'content_title'  => $title,
                'available'      => $available,
                'created_at'     => TimeFormat::rfc3339((string) $row['created_at']),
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
     * @return array<string, mixed>|null
     */
    private function findFavorite(int $userId, string $contentType, int $contentId): ?array
    {
        $row = Db::table('favorite')
            ->where('user_id', $userId)
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->find();

        return is_array($row) ? $row : null;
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
     * 当前端映射：mp-weixin 或显式 query_channel=mp 时启用过滤。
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
    private function formatFavorites(array $rows, array $viewer): array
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
            $out[] = $this->formatFavoriteRow($row, $resource, $article);
        }

        return $out;
    }

    private function formatFavoriteRow(array $row, ?array $resource, ?array $article): array
    {
        $contentType = (string) $row['content_type'];
        $available = $contentType === 'resource' ? $resource !== null : $article !== null;

        return [
            'favorite_id'    => (int) $row['favorite_id'],
            'content_type'   => $contentType,
            'content_id'     => (int) $row['content_id'],
            'title_snapshot' => (string) ($row['title_snapshot'] ?? ''),
            'available'      => $available,
            'resource'       => $available && $contentType === 'resource' ? $resource : null,
            'article'        => $available && $contentType !== 'resource' ? $article : null,
            'created_at'     => TimeFormat::rfc3339((string) $row['created_at']),
        ];
    }

    private function titleSnapshot(string $title): string
    {
        return mb_substr(trim($title), 0, self::TITLE_SNAPSHOT_MAX_LENGTH, 'UTF-8');
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }
}
