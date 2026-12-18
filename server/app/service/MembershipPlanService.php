<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use app\support\VipPlanDuration;
use think\facade\Db;

/**
 * 会员计划（复用核心 12 表 vip_plan，API 名 MembershipPlan）。
 * 金额：接口整数分 price_cents ↔ 库表 decimal(10,2) price。
 */
class MembershipPlanService
{
    public const SORT_FIELDS = ['plan_id', 'price', 'duration_days', 'created_at', 'updated_at'];

    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir
    ): array {
        $sortMap = [
            'plan_id'       => 'plan_id',
            'price'         => 'price',
            'duration_days' => 'duration_days',
            'created_at'    => 'created_at',
            'updated_at'    => 'updated_at',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('vip_plan');
        $keyword = $filters['keyword'] ?? '';
        if (is_string($keyword) && trim($keyword) !== '') {
            $query->where('name', 'like', '%' . trim($keyword) . '%');
        }
        $onSale = $this->parseOnSaleFilter($filters['is_on_sale'] ?? null);
        if ($onSale !== null) {
            $query->where('is_on_sale', $onSale ? 1 : 0);
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->format($row);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function listOnSale(int $page, int $pageSize): array
    {
        $query = Db::table('vip_plan')->where('is_on_sale', 1);
        $total = (int) $query->count();
        $rows = $query->order('plan_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->format($row);
            unset($item['is_on_sale'], $item['created_at'], $item['updated_at']);
            $list[] = $item;
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function detail(int $planId): array
    {
        return $this->format($this->findOrFail($planId));
    }

    public function create(array $data, array $context): array
    {
        $this->assertConfirm($data);
        $name = InputValidator::requireString($data, 'name', 128);
        $level = InputValidator::optionalString($data, 'level', 32, true, '') ?? '';
        $priceCents = InputValidator::intValue('price_cents', $data['price_cents'] ?? null, 0, 9999999999);
        $duration = $this->resolveDurationForCreate($data);
        $benefits = $this->optionalBenefits($data, true);
        $isOnSale = false;
        if (array_key_exists('is_on_sale', $data) && $data['is_on_sale'] !== null) {
            $isOnSale = InputValidator::boolValue('is_on_sale', $data['is_on_sale']);
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        $now = date('Y-m-d H:i:s');
        $planId = (int) Db::table('vip_plan')->insertGetId([
            'name'          => $name,
            'level'         => $level,
            'price'          => InputValidator::decimalFromCents($priceCents),
            'duration_days'  => $duration['duration_days'],
            'duration_value' => $duration['duration_value'],
            'duration_unit'  => $duration['duration_unit'],
            'is_lifetime'    => $duration['is_lifetime'],
            'benefits'       => $benefits,
            'is_on_sale'    => $isOnSale ? 1 : 0,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $created = $this->detail($planId);
        $auditAfter = $created;
        $auditAfter['reason'] = $reason;
        (new AuditService())->write(
            $this->adminIdOf($context),
            'membership_plan.create',
            'membership_plan',
            (string) $planId,
            null,
            $auditAfter
        );

        return $created;
    }

    public function update(int $planId, array $data, array $context): array
    {
        $this->assertConfirm($data);
        $row = $this->findOrFail($planId);
        $before = $this->format($row);
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        $updates = [];
        if (array_key_exists('name', $data)) {
            $updates['name'] = InputValidator::requireString($data, 'name', 128);
        }
        if (array_key_exists('level', $data)) {
            $updates['level'] = InputValidator::optionalString($data, 'level', 32, true, '') ?? '';
        }
        if (array_key_exists('price_cents', $data)) {
            $cents = InputValidator::intValue('price_cents', $data['price_cents'], 0, 9999999999);
            $updates['price'] = InputValidator::decimalFromCents($cents);
        }
        $duration = $this->resolveDurationForUpdate($data, $row);
        if ($duration !== null) {
            $updates['duration_days'] = $duration['duration_days'];
            $updates['duration_value'] = $duration['duration_value'];
            $updates['duration_unit'] = $duration['duration_unit'];
            $updates['is_lifetime'] = $duration['is_lifetime'];
        }
        if (array_key_exists('benefits', $data)) {
            $updates['benefits'] = $this->optionalBenefits($data, false);
        }
        if (array_key_exists('is_on_sale', $data)) {
            $updates['is_on_sale'] = InputValidator::boolValue('is_on_sale', $data['is_on_sale']) ? 1 : 0;
        }
        if ($updates === []) {
            InputValidator::failField('confirm', '至少提供一个可更新字段');
        }
        $updates['updated_at'] = date('Y-m-d H:i:s');
        Db::table('vip_plan')->where('plan_id', $planId)->update($updates);

        $after = $this->detail($planId);
        $auditAfter = $after;
        $auditAfter['reason'] = $reason;
        (new AuditService())->write(
            $this->adminIdOf($context),
            'membership_plan.update',
            'membership_plan',
            (string) $planId,
            $before,
            $auditAfter
        );

        return $after;
    }

    public function delete(int $planId, array $context): void
    {
        $row = $this->findOrFail($planId);
        $orderCount = (int) Db::table('order')
            ->where('biz_type', 'vip')
            ->where('biz_id', $planId)
            ->count();
        if ($orderCount > 0) {
            throw new BusinessException(409, 40902, '会员计划已产生订单，不能删除');
        }
        $before = $this->format($row);
        Db::table('vip_plan')->where('plan_id', $planId)->delete();
        (new AuditService())->write(
            $this->adminIdOf($context),
            'membership_plan.delete',
            'membership_plan',
            (string) $planId,
            $before,
            null
        );
    }

    private function findOrFail(int $planId): array
    {
        $row = Db::table('vip_plan')->where('plan_id', $planId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '会员计划不存在');
        }

        return $row;
    }

    private function format(array $row): array
    {
        $benefits = $row['benefits'] ?? null;
        $isLifetime = VipPlanDuration::isLifetime($row);

        return [
            'plan_id'        => (int) $row['plan_id'],
            'name'           => (string) $row['name'],
            'level'          => (string) ($row['level'] ?? ''),
            'price_cents'    => InputValidator::centsFromDecimal((string) ($row['price'] ?? '0.00')),
            'duration_days'  => VipPlanDuration::legacyDaysOrNull($row),
            'duration_value' => VipPlanDuration::valueOrNull($row),
            'duration_unit'  => VipPlanDuration::unitOrNull($row),
            'is_lifetime'    => $isLifetime,
            'benefits'       => $benefits === null ? null : (string) $benefits,
            'is_on_sale'     => (int) $row['is_on_sale'] === 1,
            'created_at'     => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'     => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function optionalBenefits(array $data, bool $isCreate): ?string
    {
        if (!array_key_exists('benefits', $data) || $data['benefits'] === null) {
            return $isCreate ? null : null;
        }
        if (!is_string($data['benefits'])) {
            InputValidator::failField('benefits', 'benefits 必须为字符串');
        }

        return $data['benefits'];
    }

    private function parseOnSaleFilter(mixed $raw): ?bool
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_bool($raw)) {
            return $raw;
        }
        if ($raw === 1 || $raw === '1' || $raw === 'true') {
            return true;
        }
        if ($raw === 0 || $raw === '0' || $raw === 'false') {
            return false;
        }
        InputValidator::failField('is_on_sale', 'is_on_sale 必须为布尔值');

        return null;
    }

    /**
     * @return array{duration_value: ?int, duration_unit: ?string, is_lifetime: int, duration_days: ?int}
     */
    private function resolveDurationForCreate(array $data): array
    {
        $isLifetime = array_key_exists('is_lifetime', $data) && $data['is_lifetime'] !== null
            ? InputValidator::boolValue('is_lifetime', $data['is_lifetime'])
            : false;
        if ($isLifetime) {
            return $this->buildDuration(0, 'day', true);
        }
        $hasValue = array_key_exists('duration_value', $data) && $data['duration_value'] !== null;
        $hasLegacyDays = array_key_exists('duration_days', $data) && $data['duration_days'] !== null;
        if ($hasValue) {
            $value = InputValidator::intValue('duration_value', $data['duration_value'], 1, VipPlanDuration::MAX_DAYS);
            $unit = array_key_exists('duration_unit', $data) && $data['duration_unit'] !== null
                ? VipPlanDuration::normalizeUnit($data['duration_unit'])
                : 'day';
        } elseif ($hasLegacyDays) {
            $value = InputValidator::intValue('duration_days', $data['duration_days'], 1, VipPlanDuration::MAX_DAYS);
            $unit = 'day';
        } else {
            InputValidator::failField('duration_value', 'duration_value 或 duration_days 必填');
        }

        return $this->buildDuration($value, $unit, false);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $row
     * @return array{duration_value: ?int, duration_unit: ?string, is_lifetime: int, duration_days: ?int}|null
     */
    private function resolveDurationForUpdate(array $data, array $row): ?array
    {
        $hasAny = array_key_exists('duration_value', $data)
            || array_key_exists('duration_unit', $data)
            || array_key_exists('is_lifetime', $data)
            || array_key_exists('duration_days', $data);
        if (!$hasAny) {
            return null;
        }
        $isLifetime = array_key_exists('is_lifetime', $data)
            ? ($data['is_lifetime'] === null ? VipPlanDuration::isLifetime($row) : InputValidator::boolValue('is_lifetime', $data['is_lifetime']))
            : VipPlanDuration::isLifetime($row);
        if ($isLifetime) {
            return $this->buildDuration(0, 'day', true);
        }
        $hasValue = array_key_exists('duration_value', $data) && $data['duration_value'] !== null;
        $hasLegacyDays = array_key_exists('duration_days', $data) && $data['duration_days'] !== null;
        if ($hasValue) {
            $value = InputValidator::intValue('duration_value', $data['duration_value'], 1, VipPlanDuration::MAX_DAYS);
            $unit = array_key_exists('duration_unit', $data) && $data['duration_unit'] !== null
                ? VipPlanDuration::normalizeUnit($data['duration_unit'])
                : VipPlanDuration::unit($row);
        } elseif ($hasLegacyDays) {
            $value = InputValidator::intValue('duration_days', $data['duration_days'], 1, VipPlanDuration::MAX_DAYS);
            $unit = 'day';
        } else {
            $value = VipPlanDuration::value($row);
            if ($value <= 0) {
                InputValidator::failField('duration_value', 'duration_value 必填');
            }
            $unit = array_key_exists('duration_unit', $data) && $data['duration_unit'] !== null
                ? VipPlanDuration::normalizeUnit($data['duration_unit'])
                : VipPlanDuration::unit($row);
        }

        return $this->buildDuration($value, $unit, false);
    }

    /**
     * @return array{duration_value: ?int, duration_unit: ?string, is_lifetime: int, duration_days: ?int}
     */
    private function buildDuration(int $value, string $unit, bool $isLifetime): array
    {
        if ($isLifetime) {
            return [
                'duration_value' => null,
                'duration_unit'  => null,
                'is_lifetime'    => 1,
                'duration_days'  => null,
            ];
        }
        if ($value < 1) {
            InputValidator::failField('duration_value', 'duration_value 必须大于 0');
        }
        $unit = VipPlanDuration::normalizeUnit($unit);
        $factor = match ($unit) {
            'week'  => 7,
            'month' => 30,
            'year'  => 365,
            default => 1,
        };
        if ($value * $factor > VipPlanDuration::MAX_DAYS) {
            InputValidator::failField('duration_value', '会员周期超过上限');
        }

        return [
            'duration_value' => $value,
            'duration_unit'  => $unit,
            'is_lifetime'    => 0,
            'duration_days'  => VipPlanDuration::legacyDays($value, $unit, false),
        ];
    }

    private function assertConfirm(array $data): void
    {
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}
