<?php
declare(strict_types=1);

namespace app\service;

use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 渠道可见性与合规状态聚合辅助：
 * - 资源分类祖先链级联的有效小程序可见性、资源/资讯继承可见性（deny-overrides）；
 * - channel=mp 的列表 SQL 过滤与详情判定；
 * - 管理端只读 mp_visible / mp_compliance 摘要。
 */
class ContentVisibilityService
{
    public const CHANNEL_QUERY_ENUM = ['app', 'h5', 'web', 'mp'];
    public const COMPLIANCE_HIDDEN_STATUS = ['block', 'warn'];

    public static function parseChannelQuery(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (!is_string($raw)) {
            InputValidator::failField('channel', 'channel 枚举值非法', 40002);
        }
        $value = trim($raw);
        if ($value === '') {
            return null;
        }
        if (!in_array($value, self::CHANNEL_QUERY_ENUM, true)) {
            InputValidator::failField('channel', 'channel 枚举值非法', 40002);
        }

        return $value;
    }

    public static function parseBoolFilter(mixed $raw, string $field = 'mp_visible'): ?bool
    {
        if ($raw === null) {
            return null;
        }
        if (is_bool($raw)) {
            return $raw;
        }
        if ($raw === 0 || $raw === 1) {
            return $raw === 1;
        }
        if (is_string($raw)) {
            $value = strtolower(trim($raw));
            if ($value === '') {
                return null;
            }
            if ($value === 'true' || $value === '1') {
                return true;
            }
            if ($value === 'false' || $value === '0') {
                return false;
            }
        }
        InputValidator::failField($field, "{$field} 必须为布尔值");

        return null;
    }

    /**
     * 资源分类自身与祖先链级联后的可见性映射。
     *
     * @return array<int, array{mp_visible: bool, effective: bool}>
     */
    public function resourceCategoryVisibilityMap(): array
    {
        $rows = Db::table('resource_category')
            ->field('category_id,parent_id,mp_visible')
            ->select()
            ->toArray();
        $raw = [];
        foreach ($rows as $row) {
            $raw[(int) $row['category_id']] = [
                'parent_id'  => (int) $row['parent_id'],
                'mp_visible' => (int) ($row['mp_visible'] ?? 1) === 1,
            ];
        }
        $memo = [];
        $resolve = function (int $id, array $stack = []) use (&$resolve, &$memo, $raw): bool {
            if (isset($memo[$id])) {
                return $memo[$id];
            }
            if (!isset($raw[$id])) {
                return true;
            }
            if (in_array($id, $stack, true)) {
                return $raw[$id]['mp_visible'];
            }
            $stack[] = $id;
            $self = $raw[$id]['mp_visible'];
            $parentId = $raw[$id]['parent_id'];
            $effective = $self && ($parentId <= 0 || $resolve($parentId, $stack));
            $memo[$id] = $effective;

            return $effective;
        };
        $out = [];
        foreach ($raw as $id => $item) {
            $out[$id] = [
                'mp_visible' => $item['mp_visible'],
                'effective'  => $resolve($id),
            ];
        }

        return $out;
    }

    /**
     * @return int[]
     */
    public function hiddenResourceCategoryIds(): array
    {
        $hidden = [];
        foreach ($this->resourceCategoryVisibilityMap() as $id => $item) {
            if (!$item['effective']) {
                $hidden[] = $id;
            }
        }
        sort($hidden);

        return $hidden;
    }

    /**
     * @return int[]
     */
    public function hiddenResourceTagIds(): array
    {
        $ids = Db::table('resource_tag')->where('mp_visible', 0)->column('tag_id');

        return array_values(array_map('intval', $ids));
    }

    /**
     * @return int[]
     */
    public function hiddenArticleCategoryIds(): array
    {
        $ids = Db::table('article_category')->where('mp_visible', 0)->column('category_id');

        return array_values(array_map('intval', $ids));
    }

    /**
     * @return string[]
     */
    public function hiddenArticleTagNames(): array
    {
        $names = Db::table('article_tag')->where('mp_visible', 0)->column('name');

        return array_values(array_map('strval', $names));
    }

    /**
     * 管理端资源列表 mp_visible 筛选（按继承后的有效可见性）。
     */
    public function applyResourceMpVisibleFilter($query, bool $visible): void
    {
        $hiddenCats = $this->hiddenResourceCategoryIds();
        $hiddenTags = $this->hiddenResourceTagIds();
        $catSql = 'EXISTS (SELECT 1 FROM `resource_category_rel` rcr WHERE rcr.resource_id = `resource`.`resource_id` AND rcr.category_id IN (%s))';
        $tagSql = 'EXISTS (SELECT 1 FROM `resource_tag_rel` rtr WHERE rtr.resource_id = `resource`.`resource_id` AND rtr.tag_id IN (%s))';
        $clauses = [];
        $bindings = [];
        if ($hiddenCats !== []) {
            $clauses[] = sprintf($catSql, implode(',', array_fill(0, count($hiddenCats), '?')));
            $bindings = array_merge($bindings, $hiddenCats);
        }
        if ($hiddenTags !== []) {
            $clauses[] = sprintf($tagSql, implode(',', array_fill(0, count($hiddenTags), '?')));
            $bindings = array_merge($bindings, $hiddenTags);
        }
        if ($clauses === []) {
            if ($visible) {
                $query->whereRaw('1 = 1');
            } else {
                $query->whereRaw('1 = 0');
            }

            return;
        }
        $hiddenExpr = '(' . implode(' OR ', $clauses) . ')';
        if ($visible) {
            $query->whereRaw('NOT ' . $hiddenExpr, $bindings);
        } else {
            $query->whereRaw($hiddenExpr, $bindings);
        }
    }

    /**
     * 资源有效小程序可见性（批量）。
     *
     * @param int[] $resourceIds
     * @return array<int, bool>
     */
    public function resourceMpVisibleMap(array $resourceIds): array
    {
        if ($resourceIds === []) {
            return [];
        }
        $hiddenCats = array_fill_keys($this->hiddenResourceCategoryIds(), true);
        $hiddenTags = array_fill_keys($this->hiddenResourceTagIds(), true);
        $out = [];
        foreach (Db::table('resource_category_rel')
            ->whereIn('resource_id', $resourceIds)
            ->field('resource_id,category_id')
            ->select()
            ->toArray() as $rel) {
            $rid = (int) $rel['resource_id'];
            if (!isset($out[$rid])) {
                $out[$rid] = true;
            }
            if (isset($hiddenCats[(int) $rel['category_id']])) {
                $out[$rid] = false;
            }
        }
        foreach (Db::table('resource_tag_rel')
            ->whereIn('resource_id', $resourceIds)
            ->field('resource_id,tag_id')
            ->select()
            ->toArray() as $rel) {
            $rid = (int) $rel['resource_id'];
            if (!isset($out[$rid])) {
                $out[$rid] = true;
            }
            if (isset($hiddenTags[(int) $rel['tag_id']])) {
                $out[$rid] = false;
            }
        }
        foreach ($resourceIds as $id) {
            if (!isset($out[$id])) {
                $out[$id] = true;
            }
        }

        return $out;
    }

    /**
     * 资讯有效小程序可见性（批量；rows 需含 article_id/category_id/tags）。
     *
     * @return array<int, bool>
     */
    public function articleMpVisibleMap(array $rows): array
    {
        $hiddenCats = array_fill_keys($this->hiddenArticleCategoryIds(), true);
        $hiddenTags = array_fill_keys($this->hiddenArticleTagNames(), true);
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['article_id'];
            $visible = true;
            $categoryId = $row['category_id'] ?? null;
            if ($categoryId !== null && isset($hiddenCats[(int) $categoryId])) {
                $visible = false;
            }
            if ($visible) {
                $tags = $row['tags'] ?? [];
                if (is_string($tags)) {
                    $decoded = json_decode($tags, true);
                    $tags = is_array($decoded) ? $decoded : [];
                }
                if (is_array($tags)) {
                    foreach ($tags as $tag) {
                        if (is_string($tag) && isset($hiddenTags[$tag])) {
                            $visible = false;
                            break;
                        }
                    }
                }
            }
            $out[$id] = $visible;
        }

        return $out;
    }

    /**
     * 资讯列表 mp_visible 筛选（管理端）。
     */
    public function applyArticleMpVisibleFilter($query, bool $visible): void
    {
        $hiddenCats = $this->hiddenArticleCategoryIds();
        $hiddenTags = $this->hiddenArticleTagNames();
        $clauses = [];
        $bindings = [];
        if ($hiddenCats !== []) {
            $clauses[] = '`article`.`category_id` IN (' . implode(',', array_fill(0, count($hiddenCats), '?')) . ')';
            $bindings = array_merge($bindings, $hiddenCats);
        }
        if ($hiddenTags !== []) {
            foreach ($hiddenTags as $name) {
                $clauses[] = 'JSON_CONTAINS(COALESCE(`article`.`tags`, JSON_ARRAY()), JSON_QUOTE(?))';
                $bindings[] = $name;
            }
        }
        if ($clauses === []) {
            if ($visible) {
                $query->whereRaw('1 = 1');
            } else {
                $query->whereRaw('1 = 0');
            }

            return;
        }
        $hiddenExpr = '(' . implode(' OR ', $clauses) . ')';
        if ($visible) {
            $query->whereRaw('NOT ' . $hiddenExpr, $bindings);
        } else {
            $query->whereRaw($hiddenExpr, $bindings);
        }
    }

    /**
     * channel=mp 时追加资源可见性过滤（列表/详情共用）。
     */
    public function applyMpResourceVisibilityFilter($query): void
    {
        $hiddenCats = $this->hiddenResourceCategoryIds();
        $hiddenTags = $this->hiddenResourceTagIds();
        if ($hiddenCats !== []) {
            $query->whereRaw(
                'NOT EXISTS (SELECT 1 FROM `resource_category_rel` rcr WHERE rcr.resource_id = `resource`.`resource_id` AND rcr.category_id IN ('
                . implode(',', array_fill(0, count($hiddenCats), '?')) . '))',
                $hiddenCats
            );
        }
        if ($hiddenTags !== []) {
            $query->whereRaw(
                'NOT EXISTS (SELECT 1 FROM `resource_tag_rel` rtr WHERE rtr.resource_id = `resource`.`resource_id` AND rtr.tag_id IN ('
                . implode(',', array_fill(0, count($hiddenTags), '?')) . '))',
                $hiddenTags
            );
        }
    }

    /**
     * channel=mp 时追加资讯/周报可见性过滤。
     */
    public function applyMpArticleVisibilityFilter($query): void
    {
        $hiddenCats = $this->hiddenArticleCategoryIds();
        if ($hiddenCats !== []) {
            $query->whereRaw(
                '(`article`.`category_id` IS NULL OR `article`.`category_id` NOT IN ('
                . implode(',', array_fill(0, count($hiddenCats), '?')) . '))',
                $hiddenCats
            );
        }
        $hiddenTags = $this->hiddenArticleTagNames();
        foreach ($hiddenTags as $name) {
            $query->whereRaw(
                'NOT JSON_CONTAINS(COALESCE(`article`.`tags`, JSON_ARRAY()), JSON_QUOTE(?))',
                [$name]
            );
        }
    }

    /**
     * channel=mp 时追加合规状态过滤（block/warn 不可见；overridden/pass/not_scanned 可见）。
     */
    public function applyMpComplianceFilter($query, string $targetType): void
    {
        $table = $targetType === 'article' ? 'article' : 'resource';
        $pk = $targetType === 'article' ? 'article_id' : 'resource_id';
        $query->whereRaw(
            "NOT EXISTS (SELECT 1 FROM `content_compliance_state` ccs WHERE ccs.target_type = ? AND ccs.target_id = `{$table}`.`{$pk}` AND ccs.channel = 'mp' AND ccs.status IN ('block','warn'))",
            [$targetType]
        );
    }

    /**
     * @param int[] $targetIds
     * @return array<int, array<string, mixed>>
     */
    public function complianceSummaryMap(string $targetType, array $targetIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $targetIds)));
        if ($ids === []) {
            return [];
        }
        $rows = Db::table('content_compliance_state')
            ->where('target_type', $targetType)
            ->where('channel', 'mp')
            ->whereIn('target_id', $ids)
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['target_id']] = $this->formatComplianceSummary($row);
        }

        return $map;
    }

    public function defaultComplianceSummary(): array
    {
        return $this->formatComplianceSummary(null);
    }

    public function formatComplianceSummary(?array $row): array
    {
        if ($row === null) {
            return [
                'channel'          => 'mp',
                'status'           => 'not_scanned',
                'reason'           => null,
                'latest_scan_id'   => null,
                'rule_version'     => null,
                'hit_count'        => 0,
                'overridden_by'    => null,
                'override_reason'  => null,
                'overridden_at'    => null,
            ];
        }
        $reason = trim((string) ($row['reason'] ?? ''));
        $overrideReason = trim((string) ($row['override_reason'] ?? ''));
        $overriddenBy = (int) ($row['overridden_by'] ?? 0);

        return [
            'channel'          => 'mp',
            'status'           => (string) ($row['status'] ?? 'not_scanned'),
            'reason'           => $reason !== '' ? $reason : null,
            'latest_scan_id'   => isset($row['latest_scan_id']) && $row['latest_scan_id'] !== null
                ? (int) $row['latest_scan_id'] : null,
            'rule_version'     => isset($row['rule_version']) && $row['rule_version'] !== null
                ? (int) $row['rule_version'] : null,
            'hit_count'        => (int) ($row['hit_count'] ?? 0),
            'overridden_by'    => $overriddenBy > 0 ? $overriddenBy : null,
            'override_reason'  => $overrideReason !== '' ? $overrideReason : null,
            'overridden_at'    => isset($row['overridden_at']) && $row['overridden_at'] !== null
                ? TimeFormat::rfc3339((string) $row['overridden_at']) : null,
        ];
    }

    public function formatComplianceState(array $row): array
    {
        $summary = $this->formatComplianceSummary($row);

        return array_merge($summary, [
            'target_type' => (string) $row['target_type'],
            'target_id'   => (int) $row['target_id'],
            'created_at'  => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'  => TimeFormat::rfc3339((string) $row['updated_at']),
        ]);
    }
}
