<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

class EntitlementService
{
    public const SOURCE_TYPE_ENUM = ['membership', 'order', 'admin'];
    public const STATUS_ENUM = ['active', 'expired', 'revoked'];

    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $sortMap = [
            'entitlement_id' => 'entitlement_id',
            'granted_at'     => 'granted_at',
            'expire_at'      => 'expire_at',
            'updated_at'     => 'updated_at',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('entitlement');

        $userId = $filters['user_id'] ?? null;
        if ($userId !== null && $userId !== '') {
            $query->where('user_id', InputValidator::intValue('user_id', $userId, 1));
        }
        $resourceId = $filters['resource_id'] ?? null;
        if ($resourceId !== null && $resourceId !== '') {
            $query->where('resource_id', InputValidator::intValue('resource_id', $resourceId, 1));
        }
        $sourceType = $filters['source_type'] ?? null;
        if ($sourceType !== null && $sourceType !== '') {
            $query->where('source_type', InputValidator::enumValue('source_type', $sourceType, self::SOURCE_TYPE_ENUM));
        }
        $sourceId = $filters['source_id'] ?? null;
        if ($sourceId !== null && $sourceId !== '') {
            $query->where('source_id', InputValidator::intValue('source_id', $sourceId, 0));
        }
        $status = $filters['status'] ?? null;
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $grantedFrom = $this->optionalDate($filters, 'granted_from');
        $grantedTo = $this->optionalDate($filters, 'granted_to');
        if ($grantedFrom !== null && $grantedTo !== null && $grantedFrom > $grantedTo) {
            InputValidator::failField('granted_from', 'granted_from 不能晚于 granted_to');
        }
        if ($grantedFrom !== null) {
            $query->where('granted_at', '>=', $grantedFrom);
        }
        if ($grantedTo !== null) {
            $query->where('granted_at', '<=', $grantedTo);
        }
        $expireFrom = $this->optionalDate($filters, 'expire_from');
        $expireTo = $this->optionalDate($filters, 'expire_to');
        if ($expireFrom !== null && $expireTo !== null && $expireFrom > $expireTo) {
            InputValidator::failField('expire_from', 'expire_from 不能晚于 expire_to');
        }
        if ($expireFrom !== null) {
            $query->where('expire_at', '>=', $expireFrom);
        }
        if ($expireTo !== null) {
            $query->where('expire_at', '<=', $expireTo);
        }

        $scope = $this->scopeOf($context);
        $adminId = $this->adminIdOf($context);
        if ($scope === 'all') {
            // 全部范围
        } elseif ($scope === 'self') {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `resource_owner` ro WHERE ro.resource_id = `entitlement`.`resource_id` AND ro.created_by = ?)',
                [$adminId]
            );
        } elseif ($scope === 'category') {
            $allowedIds = $this->allowedCategoryIds($context);
            if ($allowedIds === []) {
                return ['list' => [], 'total' => 0, 'page' => $page, 'page_size' => $pageSize];
            }
            $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `resource_category_rel` rcr WHERE rcr.resource_id = `entitlement`.`resource_id` AND rcr.category_id IN (' . $placeholders . '))',
                $allowedIds
            );
        } else {
            return ['list' => [], 'total' => 0, 'page' => $page, 'page_size' => $pageSize];
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->formatRow($row);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function create(array $data, array $context): array
    {
        $userId = $this->requireIntField($data, 'user_id');
        $resourceId = $this->requireIntField($data, 'resource_id');
        $expireAt = null;
        if (array_key_exists('expire_at', $data) && $data['expire_at'] !== null && $data['expire_at'] !== '') {
            $expireAt = InputValidator::dateTime('expire_at', $data['expire_at']);
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }

        if (Db::table('user')->where('user_id', $userId)->find() === null) {
            InputValidator::failField('user_id', '用户不存在', 40002);
        }
        $resource = Db::table('resource')->where('resource_id', $resourceId)->find();
        if ($resource === null) {
            InputValidator::failField('resource_id', '资源不存在', 40002);
        }
        (new ResourceService())->assertAccess($resource, $context);

        $existing = Db::table('entitlement')
            ->where('user_id', $userId)
            ->where('resource_id', $resourceId)
            ->where('source_type', 'admin')
            ->where('source_id', 0)
            ->find();
        if ($existing !== null) {
            throw new BusinessException(409, 40901, '权益已存在，不能重复授予');
        }

        $now = date('Y-m-d H:i:s');
        $insert = [
            'user_id'     => $userId,
            'resource_id' => $resourceId,
            'source_type' => 'admin',
            'source_id'   => 0,
            'granted_at'  => $now,
            'expire_at'   => $expireAt,
            'status'      => 'active',
            'version'     => 1,
            'updated_at'  => $now,
        ];

        try {
            $newId = (int) Db::table('entitlement')->insertGetId($insert);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '权益已存在，不能重复授予');
            }
            throw $e;
        }
        if ($newId <= 0) {
            throw new \RuntimeException('create entitlement failed');
        }

        $created = $this->getById($newId);
        $auditAfter = $created;
        $auditAfter['reason'] = $reason;
        (new AuditService())->write(
            $this->adminIdOf($context),
            'entitlement.grant',
            'entitlement',
            (string) $newId,
            null,
            $auditAfter
        );

        return $created;
    }

    public function revoke(int $entitlementId, array $data, array $context): array
    {
        $row = Db::table('entitlement')->where('entitlement_id', $entitlementId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '权益不存在');
        }
        (new ResourceService())->assertAccess(['resource_id' => (int) $row['resource_id']], $context);

        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        if ((string) $row['status'] !== 'active') {
            throw new BusinessException(409, 40902, '仅 active 状态权益可撤销');
        }
        $before = $this->formatRow($row);
        $now = date('Y-m-d H:i:s');
        $newVersion = (int) $row['version'] + 1;

        $affected = Db::table('entitlement')
            ->where('entitlement_id', $entitlementId)
            ->where('status', 'active')
            ->update([
                'status'     => 'revoked',
                'version'    => $newVersion,
                'updated_at' => $now,
            ]);
        if ((int) $affected === 0) {
            throw new BusinessException(409, 40902, '仅 active 状态权益可撤销');
        }

        $after = $this->getById($entitlementId);
        $auditAfter = $after;
        $auditAfter['reason'] = $reason;
        (new AuditService())->write(
            $this->adminIdOf($context),
            'entitlement.revoke',
            'entitlement',
            (string) $entitlementId,
            $before,
            $auditAfter
        );

        return $after;
    }

    /**
     * 判断用户是否持有指定资源的有效权益：
     * - 单资源权益：resource_id=目标资源（source_type=order/membership/admin）
     * - 仅 status=active 且未过期（expire_at 为 NULL 或晚于当前时间）
     * - 会员不解锁全部付费内容；会员访问仅认 resource.access_mode in (membership,both) 的显式 membership 权益，
     *   不做 resource_id=0 全域通配，不按已履约会员订单临时现算。
     */
    public function hasValidResourceEntitlement(int $userId, int $resourceId): bool
    {
        if ($userId <= 0 || $resourceId <= 0) {
            return false;
        }

        return $this->entitledResourceIds($userId, [$resourceId]) !== [];
    }

    /**
     * 批量返回指定资源 ID 中当前用户持有有效权益的资源 ID（仅返回资源 ID，不暴露权益内部字段）。
     *
     * @param int[] $resourceIds
     * @return int[]
     */
    public function entitledResourceIds(int $userId, array $resourceIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $resourceIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($userId <= 0 || $ids === []) {
            return [];
        }

        $now = date('Y-m-d H:i:s');
        $rows = Db::table('entitlement')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereRaw('(`expire_at` IS NULL OR `expire_at` > ?)', [$now])
            ->whereIn('resource_id', $ids)
            ->field('resource_id, source_type')
            ->select()
            ->toArray();

        $membershipOnlyResourceIds = [];
        foreach ($rows as $row) {
            if ((string) ($row['source_type'] ?? '') === 'membership') {
                $rid = (int) ($row['resource_id'] ?? 0);
                if ($rid > 0) {
                    $membershipOnlyResourceIds[$rid] = true;
                }
            }
        }
        $membershipAllowed = [];
        if ($membershipOnlyResourceIds !== []) {
            $allowedIds = Db::table('resource')
                ->whereIn('resource_id', array_keys($membershipOnlyResourceIds))
                ->whereIn('access_mode', ['membership', 'both'])
                ->column('resource_id');
            foreach ($allowedIds as $allowedId) {
                $membershipAllowed[(int) $allowedId] = true;
            }
        }

        $owned = [];
        foreach ($rows as $row) {
            $rid = (int) ($row['resource_id'] ?? 0);
            if ($rid <= 0) {
                continue;
            }
            if ((string) ($row['source_type'] ?? '') === 'membership' && !isset($membershipAllowed[$rid])) {
                continue;
            }
            $owned[$rid] = true;
        }

        return array_values(array_filter($ids, static fn (int $id): bool => isset($owned[$id])));
    }

    private function optionalDate(array $filters, string $field): ?string
    {
        $value = $filters[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        return InputValidator::dateTime($field, $value);
    }

    private function requireIntField(array $data, string $field): int
    {
        if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
            InputValidator::failField($field, "{$field} 必填");
        }

        return InputValidator::intValue($field, $data[$field], 1);
    }

    private function getById(int $entitlementId): array
    {
        $row = Db::table('entitlement')->where('entitlement_id', $entitlementId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '权益不存在');
        }

        return $this->formatRow($row);
    }

    private function formatRow(array $row): array
    {
        return [
            'entitlement_id' => (int) $row['entitlement_id'],
            'user_id'        => (int) $row['user_id'],
            'resource_id'    => (int) $row['resource_id'],
            'source_type'    => (string) $row['source_type'],
            'source_id'      => (int) $row['source_id'],
            'granted_at'     => TimeFormat::rfc3339((string) $row['granted_at']),
            'expire_at'      => isset($row['expire_at']) && $row['expire_at'] !== null
                ? TimeFormat::rfc3339((string) $row['expire_at'])
                : null,
            'status'         => (string) $row['status'],
            'version'        => (int) $row['version'],
            'updated_at'     => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function scopeOf(array $context): string
    {
        $scope = $context['data_scope'] ?? ($context['admin']['data_scope'] ?? 'self');

        return is_string($scope) ? $scope : 'self';
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }

    /**
     * @return int[]
     */
    private function allowedCategoryIds(array $context): array
    {
        if (array_key_exists('category_ids', $context) && is_array($context['category_ids'])) {
            return array_values(array_unique(array_map('intval', $context['category_ids'])));
        }
        if (isset($context['admin']['category_ids']) && is_array($context['admin']['category_ids'])) {
            return array_values(array_unique(array_map('intval', $context['admin']['category_ids'])));
        }
        $roleIds = $context['active_role_ids'] ?? [];
        if (!is_array($roleIds) || $roleIds === []) {
            return [];
        }
        $ids = Db::table('role_category')
            ->whereIn('role_id', array_values(array_map('intval', $roleIds)))
            ->column('category_id');

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }
}
