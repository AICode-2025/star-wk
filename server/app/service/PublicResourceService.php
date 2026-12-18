<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\storage\StorageFactory;
use app\support\InputValidator;
use app\support\PurchaseGuidance;
use app\support\TimeFormat;
use think\facade\Db;
use think\facade\Log;

/**
 * C 端公共读服务：资源列表、详情、搜索。
 * 可见性：status=published、当前端通道可见（含付费资源）；
 * mp-weixin 过滤 storage_kind=link_only；不返回 storage_key/extra/管理员等敏感字段。
 * 可选 JWT：登录用户返回 has_entitlement/requires_entitlement；详情返回 purchase。
 */
class PublicResourceService
{
    public const SORT_ENUM = [
        'created_at:desc',
        'created_at:asc',
        'updated_at:desc',
        'updated_at:asc',
    ];

    public const SEARCH_SORT_ENUM = [
        'created_at:desc',
        'created_at:asc',
        'updated_at:desc',
        'updated_at:asc',
        'relevance:desc',
        'relevance:asc',
    ];

    public const SUBTYPE_ENUM = ['info_gap', 'project_teardown', 'source_code'];
    public const KEYWORD_MAX_LENGTH = 50;
    public const FULLTEXT_INDEX = 'ft_resource_search';

    private bool $fulltextEnabled;
    private ?bool $fulltextIndexAvailable = null;

    /**
     * @param bool|null $fulltextEnabled 显式传 false 可强制走 LIKE 降级路径（测试/降级用）
     */
    public function __construct(?bool $fulltextEnabled = null)
    {
        if ($fulltextEnabled !== null) {
            $this->fulltextEnabled = $fulltextEnabled;
            return;
        }
        $raw = env('SEARCH_FULLTEXT_ENABLED', true);
        if (is_bool($raw)) {
            $this->fulltextEnabled = $raw;
            return;
        }
        $this->fulltextEnabled = !in_array(strtolower(trim((string) $raw)), ['0', 'false', 'off', 'no'], true);
    }

    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sort,
        array $viewer
    ): array {
        [$sortField, $sortDir] = $this->parseSort($sort);
        $query = $this->publicQuery($viewer);
        $this->applyFilters($query, $filters);
        if (($filters['channel'] ?? null) === 'mp') {
            $this->applyMpVisibilityFilter($query);
        }

        $total = (int) $query->count();
        $rows = $query->order($sortField, $sortDir)
            ->order('resource_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->hydrateList($rows, $viewer),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function search(
        array $filters,
        int $page,
        int $pageSize,
        string $sort,
        array $viewer
    ): array {
        $keyword = $this->normalizeKeyword($filters['keyword'] ?? null);
        [$sortField, $sortDir] = $this->parseSearchSort($sort);

        if ($this->shouldUseFulltext($keyword)) {
            try {
                return $this->runSearch($filters, $page, $pageSize, $sortField, $sortDir, $viewer, $keyword, true);
            } catch (BusinessException $e) {
                throw $e;
            } catch (\Throwable $e) {
                Log::warning('search fulltext query failed, fallback to LIKE');
            }
        }

        return $this->runSearch($filters, $page, $pageSize, $sortField, $sortDir, $viewer, $keyword, false);
    }

    private function runSearch(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $viewer,
        string $keyword,
        bool $useFulltext
    ): array {
        $query = $this->publicQuery($viewer);
        if ($useFulltext) {
            $query->whereRaw(
                'MATCH(`title`, `subtitle`, `summary`) AGAINST (? IN NATURAL LANGUAGE MODE)',
                [$keyword]
            );
        } else {
            $like = '%' . $this->escapeLike($keyword) . '%';
            $query->whereRaw(
                "(`title` LIKE ? ESCAPE '!' OR `subtitle` LIKE ? ESCAPE '!' OR `summary` LIKE ? ESCAPE '!')",
                [$like, $like, $like]
            );
        }
        $this->applyFilters($query, $filters);

        $total = (int) $query->count();

        if ($sortField === 'relevance') {
            $dir = strtolower($sortDir) === 'asc' ? 'ASC' : 'DESC';
            if ($useFulltext) {
                $query->orderRaw(
                    'MATCH(`title`, `subtitle`, `summary`) AGAINST (? IN NATURAL LANGUAGE MODE) ' . $dir,
                    [$keyword]
                );
            } else {
                $like = '%' . $this->escapeLike($keyword) . '%';
                $query->orderRaw(
                    "CASE WHEN `title` LIKE ? ESCAPE '!' THEN 3 WHEN `subtitle` LIKE ? ESCAPE '!' THEN 2 WHEN `summary` LIKE ? ESCAPE '!' THEN 1 ELSE 0 END " . $dir,
                    [$like, $like, $like]
                );
            }
            $query->order('resource_id', 'desc');
        } else {
            $query->order($sortField, $sortDir)
                ->order('resource_id', 'desc');
        }

        $rows = $query->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->hydrateList($rows, $viewer),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    private function normalizeKeyword(mixed $raw): string
    {
        if (!is_string($raw)) {
            InputValidator::failField('keyword', 'keyword 必填');
        }
        if (preg_match('//u', $raw) !== 1) {
            InputValidator::failField('keyword', 'keyword 格式无效');
        }
        $keyword = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $raw) ?? $raw;
        $keyword = preg_replace('/^[\s\x{00A0}\x{3000}]+|[\s\x{00A0}\x{3000}]+$/u', '', $keyword) ?? $keyword;
        if ($keyword === '') {
            InputValidator::failField('keyword', 'keyword 必填');
        }
        if (mb_strlen($keyword, 'UTF-8') > self::KEYWORD_MAX_LENGTH) {
            InputValidator::failField('keyword', 'keyword 长度不能超过 ' . self::KEYWORD_MAX_LENGTH);
        }

        return $keyword;
    }

    private function parseSearchSort(string $sort): array
    {
        $sort = trim($sort);
        if ($sort === '') {
            $sort = 'created_at:desc';
        }
        if (!in_array($sort, self::SEARCH_SORT_ENUM, true)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        [$field, $dir] = explode(':', $sort, 2);

        return [$field, $dir];
    }

    private function shouldUseFulltext(string $keyword): bool
    {
        if (!$this->fulltextEnabled) {
            return false;
        }
        if (mb_strlen($keyword, 'UTF-8') < 2) {
            return false;
        }

        return $this->fulltextIndexAvailable();
    }

    private function fulltextIndexAvailable(): bool
    {
        if ($this->fulltextIndexAvailable !== null) {
            return $this->fulltextIndexAvailable;
        }
        try {
            $rows = Db::query(
                'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
                ['resource', self::FULLTEXT_INDEX]
            );
            $this->fulltextIndexAvailable = $rows !== [];
        } catch (\Throwable $e) {
            $this->fulltextIndexAvailable = false;
        }

        return $this->fulltextIndexAvailable;
    }

    private function escapeLike(string $keyword): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword);
    }

    public function detail(int $resourceId, array $viewer): array
    {
        $query = $this->publicQuery($viewer);
        if (($viewer['query_channel'] ?? null) === 'mp') {
            $this->applyMpVisibilityFilter($query);
        }
        $row = $query->where('resource_id', $resourceId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '资源不存在');
        }

        $item = $this->hydrateList([$row], $viewer)[0];
        $item['categories'] = $this->detailCategories($resourceId);
        $item['tags'] = $this->detailTags($resourceId);
        $item['creator_display_name'] = $this->creatorDisplayName($resourceId);
        $item['purchase'] = $viewer['purchase'] ?? PurchaseGuidance::forContext(
            (string) ($viewer['platform'] ?? 'h5'),
            (string) ($viewer['os'] ?? 'other')
        );
        $item['size_bytes'] = (int) ($row['size_bytes'] ?? 0);
        $metadata = $this->decodeJson($row['metadata'] ?? null);
        $item['metadata'] = $metadata === [] ? null : $metadata;

        return $item;
    }

    /**
     * 批量格式化当前端可见的资源列表项（供收藏列表内嵌 ResourceListItem 与收藏目标校验复用）。
     * 可见性沿用 publicQuery（published + 通道可见 + mp-weixin 过滤 link_only）；
     * 当前端为 mp-weixin 或显式 query_channel=mp 时追加过滤。
     *
     * @param int[] $resourceIds
     * @return array<int, array<string, mixed>> resource_id => ResourceListItem
     */
    public function publicItemsByIds(array $resourceIds, array $viewer): array
    {
        $ids = array_values(array_unique(array_map('intval', $resourceIds)));
        if ($ids === []) {
            return [];
        }
        $query = $this->publicQuery($viewer);
        if (($viewer['query_channel'] ?? null) === 'mp' || ($viewer['channel'] ?? '') === 'mp-weixin') {
            $this->applyMpVisibilityFilter($query);
        }
        $rows = $query->whereIn('resource_id', $ids)->select()->toArray();
        $map = [];
        foreach ($this->hydrateList($rows, $viewer) as $item) {
            $map[(int) $item['resource_id']] = $item;
        }

        return $map;
    }

    /**
     * 签名下载用：查找 published 且当前端可见的资源行（不按免费/存储形态过滤，由调用方分别返回错误码）。
     */
    public function findVisibleRowForDownload(int $resourceId, array $viewer): ?array
    {
        $channel = (string) ($viewer['channel'] ?? 'h5');
        if (!in_array($channel, ['h5', 'mp-weixin', 'app'], true)) {
            $channel = 'h5';
        }

        $query = Db::table('resource');
        $query->where('resource_id', $resourceId);
        $query->where('status', 'published');
        $visibilitySql = "(EXISTS (SELECT 1 FROM `resource_channel` rc WHERE rc.resource_id = `resource`.`resource_id` AND rc.is_visible = 1 AND rc.channel = ?)"
            . " OR (NOT EXISTS (SELECT 1 FROM `resource_channel` rc0 WHERE rc0.resource_id = `resource`.`resource_id`)"
            . " AND (JSON_CONTAINS(COALESCE(`resource`.`extra`, JSON_OBJECT()), JSON_QUOTE(?), '$.channels')"
            . " OR (JSON_EXTRACT(`resource`.`extra`, '$.channels') IS NULL AND ? = 'h5')"
            . " OR (JSON_TYPE(JSON_EXTRACT(`resource`.`extra`, '$.channels')) = 'ARRAY' AND JSON_LENGTH(JSON_EXTRACT(`resource`.`extra`, '$.channels')) = 0 AND ? = 'h5'))))";
        $query->whereRaw($visibilitySql, [$channel, $channel, $channel, $channel]);
        $row = $query->find();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function parseSort(string $sort): array
    {
        $sort = trim($sort);
        if ($sort === '') {
            $sort = 'created_at:desc';
        }
        if (!in_array($sort, self::SORT_ENUM, true)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        [$field, $dir] = explode(':', $sort, 2);

        return [$field, $dir];
    }

    private function publicQuery(array $viewer)
    {
        $channel = (string) ($viewer['channel'] ?? 'h5');
        if (!in_array($channel, ['h5', 'mp-weixin', 'app'], true)) {
            $channel = 'h5';
        }

        $query = Db::table('resource');
        $query->where('status', 'published');
        if ($channel === 'mp-weixin') {
            $query->where('storage_kind', '<>', 'link_only');
        }

        $visibilitySql = "(EXISTS (SELECT 1 FROM `resource_channel` rc WHERE rc.resource_id = `resource`.`resource_id` AND rc.is_visible = 1 AND rc.channel = ?)"
            . " OR (NOT EXISTS (SELECT 1 FROM `resource_channel` rc0 WHERE rc0.resource_id = `resource`.`resource_id`)"
            . " AND (JSON_CONTAINS(COALESCE(`resource`.`extra`, JSON_OBJECT()), JSON_QUOTE(?), '$.channels')"
            . " OR (JSON_EXTRACT(`resource`.`extra`, '$.channels') IS NULL AND ? = 'h5')"
            . " OR (JSON_TYPE(JSON_EXTRACT(`resource`.`extra`, '$.channels')) = 'ARRAY' AND JSON_LENGTH(JSON_EXTRACT(`resource`.`extra`, '$.channels')) = 0 AND ? = 'h5'))))";
        $query->whereRaw($visibilitySql, [$channel, $channel, $channel, $channel]);

        return $query;
    }

    private function applyMpVisibilityFilter($query): void
    {
        $visibility = new ContentVisibilityService();
        $visibility->applyMpResourceVisibilityFilter($query);
        $visibility->applyMpComplianceFilter($query, 'resource');
    }

    private function applyFilters($query, array $filters): void
    {
        $type = $filters['type'] ?? null;
        if ($type !== null && $type !== '') {
            $query->where('type', InputValidator::enumValue('type', $type, ResourceService::TYPE_ENUM));
        }

        $categoryRaw = $filters['category_id'] ?? null;
        if ($categoryRaw !== null && $categoryRaw !== '') {
            $categoryId = $this->parsePositiveId('category_id', $categoryRaw);
            $categoryRow = Db::table('resource_category')->where('category_id', $categoryId)->find();
            if ($categoryRow === null) {
                InputValidator::failField('category_id', '分类不存在', 40002);
            }
            $ids = $this->categoryWithActiveDescendants($categoryId);
            if ($ids === []) {
                $query->whereRaw('1 = 0');
            } else {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $query->whereRaw(
                    'EXISTS (SELECT 1 FROM `resource_category_rel` rcr WHERE rcr.resource_id = `resource`.`resource_id` AND rcr.category_id IN (' . $placeholders . '))',
                    $ids
                );
            }
        }

        $tagRaw = $filters['tag_id'] ?? null;
        if ($tagRaw !== null && $tagRaw !== '') {
            $tagId = $this->parsePositiveId('tag_id', $tagRaw);
            $tagRow = Db::table('resource_tag')->where('tag_id', $tagId)->find();
            if ($tagRow === null) {
                InputValidator::failField('tag_id', '标签不存在', 40002);
            }
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `resource_tag_rel` rtr WHERE rtr.resource_id = `resource`.`resource_id` AND rtr.tag_id = ?)',
                [$tagId]
            );
        }

        $slug = SeoService::normalizeSlugQuery($filters['slug'] ?? null);
        if ($slug !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `content_seo` cs WHERE cs.target_type = ? AND cs.target_id = `resource`.`resource_id` AND cs.content_type = ? AND cs.slug = ?)',
                ['resource', 'resource', $slug]
            );
        }
    }

    private function parsePositiveId(string $field, mixed $raw): int
    {
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int) trim($raw);
        } else {
            InputValidator::failField($field, "{$field} 非法", 40002);
        }
        if ($id <= 0) {
            InputValidator::failField($field, "{$field} 非法", 40002);
        }

        return $id;
    }

    /**
     * 沿启用分类树收集自身及后代分类 ID（草案默认含后代）。
     *
     * @return int[]
     */
    private function categoryWithActiveDescendants(int $categoryId): array
    {
        $rows = Db::table('resource_category')
            ->where('status', 1)
            ->field('category_id,parent_id')
            ->select()
            ->toArray();
        $childrenMap = [];
        $activeIds = [];
        foreach ($rows as $row) {
            $id = (int) $row['category_id'];
            $parentId = (int) $row['parent_id'];
            $activeIds[$id] = true;
            $childrenMap[$parentId][] = $id;
        }
        if (!isset($activeIds[$categoryId])) {
            return [];
        }
        $result = [];
        $queue = [$categoryId];
        $seen = [];
        while ($queue !== []) {
            $current = array_shift($queue);
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            $result[] = $current;
            foreach ($childrenMap[$current] ?? [] as $childId) {
                $queue[] = $childId;
            }
        }
        sort($result);

        return $result;
    }

    private function hydrateList(array $rows, array $viewer = []): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map(fn ($row) => (int) $row['resource_id'], $rows)));
        $userId = (int) ($viewer['user_id'] ?? 0);
        $entitledIds = $userId > 0
            ? (new EntitlementService())->entitledResourceIds($userId, $ids)
            : [];
        $entitledSet = array_fill_keys($entitledIds, true);
        $categoryMap = [];
        foreach (Db::table('resource_category_rel')
            ->whereIn('resource_id', $ids)
            ->order('category_id', 'asc')
            ->select()
            ->toArray() as $rel) {
            $categoryMap[(int) $rel['resource_id']][] = (int) $rel['category_id'];
        }
        $tagMap = [];
        foreach (Db::table('resource_tag_rel')
            ->whereIn('resource_id', $ids)
            ->order('tag_id', 'asc')
            ->select()
            ->toArray() as $rel) {
            $tagMap[(int) $rel['resource_id']][] = (int) $rel['tag_id'];
        }

        $channel = (string) ($viewer['channel'] ?? 'h5');
        if (!in_array($channel, ['h5', 'mp-weixin', 'app'], true)) {
            $channel = 'h5';
        }
        $seoMap = (new SeoService())->publicProfileMap('resource', $ids);
        $assetCoverMap = $this->assetCoverMap($rows);
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['resource_id'];
            $previewKey = trim((string) ($row['preview_key'] ?? ''));
            $coverKey = $previewKey !== '' ? $previewKey : ($assetCoverMap[$id] ?? null);
            $out[] = $this->formatListItem(
                $row,
                $categoryMap[$id] ?? [],
                $tagMap[$id] ?? [],
                isset($entitledSet[$id]),
                $channel,
                $seoMap[$id] ?? null,
                $coverKey
            );
        }

        return $out;
    }

    /**
     * preview_key 为空时批量取首图/缩略图资产 key（仅用于签发短时 cover_url，不返回原始 key）。
     *
     * @return array<int, string>
     */
    private function assetCoverMap(array $rows): array
    {
        $needIds = [];
        foreach ($rows as $row) {
            if (trim((string) ($row['preview_key'] ?? '')) === '') {
                $needIds[] = (int) $row['resource_id'];
            }
        }
        if ($needIds === []) {
            return [];
        }
        $assets = Db::table('resource_asset')
            ->whereIn('resource_id', $needIds)
            ->where('status', 'ready')
            ->where(function ($q) {
                $q->where('role', 'preview')->whereOr('kind', 'thumb');
            })
            ->order('sort', 'asc')
            ->order('asset_id', 'asc')
            ->field('resource_id,storage_key')
            ->select()
            ->toArray();
        $map = [];
        foreach ($assets as $asset) {
            $rid = (int) $asset['resource_id'];
            $key = trim((string) ($asset['storage_key'] ?? ''));
            if ($key !== '' && !isset($map[$rid])) {
                $map[$rid] = $key;
            }
        }

        return $map;
    }

    private function formatListItem(
        array $row,
        array $categoryIds,
        array $tagIds,
        bool $hasEntitlement,
        string $channel = 'h5',
        ?array $seoProfile = null,
        ?string $coverKey = null
    ): array {
        $extra = $this->decodeJson($row['extra'] ?? null);
        $subtype = null;
        if (is_array($extra) && isset($extra['subtype']) && is_string($extra['subtype'])
            && in_array($extra['subtype'], self::SUBTYPE_ENUM, true)) {
            $subtype = $extra['subtype'];
        }
        $format = trim((string) ($row['format'] ?? ''));
        $subtitle = isset($row['subtitle']) && trim((string) $row['subtitle']) !== ''
            ? (string) $row['subtitle']
            : null;
        $summary = isset($row['summary']) && trim((string) $row['summary']) !== ''
            ? (string) $row['summary']
            : null;
        $accessMode = (string) $row['access_mode'];
        $isPaid = (int) $row['is_paid'] === 1;
        $paidAccess = $accessMode !== 'free' || $isPaid;
        $hasValidEntitlement = $hasEntitlement;
        $requiresEntitlement = $paidAccess && !$hasValidEntitlement;
        $item = [
            'resource_id'          => (int) $row['resource_id'],
            'type'                 => (string) $row['type'],
            'content_type'         => 'resource',
            'slug'                 => $seoProfile['slug'] ?? null,
            'subtype'              => $subtype,
            'title'                => (string) $row['title'],
            'subtitle'             => $subtitle,
            'summary'              => $summary,
            'cover_url'            => $this->signCoverUrl($coverKey),
            'format'               => $format !== '' ? $format : null,
            'seo'                  => $seoProfile['seo'] ?? null,
            'storage_kind'         => (string) $row['storage_kind'],
            'is_paid'              => $isPaid,
            'price_cents'          => InputValidator::centsFromDecimal((string) ($row['price'] ?? '0.00')),
            'access_mode'          => $accessMode,
            'requires_entitlement' => $requiresEntitlement,
            'has_entitlement'      => $hasValidEntitlement,
            'category_ids'         => array_values(array_map('intval', $categoryIds)),
            'tag_ids'              => array_values(array_map('intval', $tagIds)),
            'created_at'           => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'           => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
        $linkSummary = LinkRedirectService::linkSummary($row, $channel);
        if ($linkSummary !== null) {
            $item['link'] = $linkSummary;
        }

        return $item;
    }

    private function signCoverUrl(?string $coverKey): ?string
    {
        if ($coverKey === null || $coverKey === '') {
            return null;
        }
        try {
            $ttl = (int) config('download.ttl', 300);
            if ($ttl <= 0) {
                $ttl = 300;
            }

            return StorageFactory::make()->url($coverKey, $ttl);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function detailCategories(int $resourceId): array
    {
        $categoryIds = array_values(array_unique(array_map(
            'intval',
            Db::table('resource_category_rel')->where('resource_id', $resourceId)->column('category_id')
        )));
        if ($categoryIds === []) {
            return [];
        }
        $rows = Db::table('resource_category')
            ->whereIn('category_id', $categoryIds)
            ->where('status', 1)
            ->select()
            ->toArray();
        usort($rows, function (array $a, array $b): int {
            $bySort = ((int) $a['sort']) <=> ((int) $b['sort']);
            return $bySort !== 0 ? $bySort : ((int) $a['category_id'] <=> (int) $b['category_id']);
        });

        return array_map(function (array $row): array {
            $slug = isset($row['slug']) && $row['slug'] !== null && $row['slug'] !== '' ? (string) $row['slug'] : null;
            return [
                'category_id' => (int) $row['category_id'],
                'name'        => (string) $row['name'],
                'slug'        => $slug,
            ];
        }, $rows);
    }

    private function detailTags(int $resourceId): array
    {
        $tagIds = array_values(array_unique(array_map(
            'intval',
            Db::table('resource_tag_rel')->where('resource_id', $resourceId)->column('tag_id')
        )));
        if ($tagIds === []) {
            return [];
        }
        $rows = Db::table('resource_tag')
            ->whereIn('tag_id', $tagIds)
            ->where('status', 1)
            ->order('tag_id', 'asc')
            ->select()
            ->toArray();

        return array_map(function (array $row): array {
            $slug = isset($row['slug']) && $row['slug'] !== null && $row['slug'] !== '' ? (string) $row['slug'] : null;
            return [
                'tag_id' => (int) $row['tag_id'],
                'name'   => (string) $row['name'],
                'slug'   => $slug,
            ];
        }, $rows);
    }

    private function creatorDisplayName(int $resourceId): ?string
    {
        $owner = Db::table('resource_owner')->where('resource_id', $resourceId)->find();
        if ($owner === null) {
            return null;
        }
        $createdBy = (int) ($owner['created_by'] ?? 0);
        if ($createdBy <= 0) {
            return null;
        }
        $displayName = Db::table('admin_profile')->where('admin_id', $createdBy)->value('display_name');
        if (!is_string($displayName)) {
            return null;
        }
        $displayName = trim($displayName);

        return $displayName !== '' ? $displayName : null;
    }

    private function decodeJson(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
