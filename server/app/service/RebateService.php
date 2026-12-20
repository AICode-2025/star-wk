<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 分润台账：按订单计算创作者/平台分成（整数分计算，库表 decimal(10,2)），
 * 明细可追溯；退款/关闭订单写冲正（原结算置 reversed 并新增 reversal 行），重复调用幂等。
 */
class RebateService
{
    public const BENEFICIARY_TYPES = ['creator', 'platform'];
    public const DIRECTIONS = ['settle', 'reversal'];
    public const STATUSES = ['active', 'reversed'];
    public const SORT_FIELDS = ['rebate_id', 'created_at', 'rebate_amount'];

    /**
     * 订单履约后结算分润（幂等：唯一键 order_id+beneficiary_type+direction + INSERT IGNORE）。
     * 调用方负责事务（PaymentService 履约事务内调用）。
     *
     * @return array{settled: int, skipped: bool, creator_cents: int, platform_cents: int}
     */
    public function settleForOrder(int $orderId): array
    {
        $order = Db::table('order')->where('order_id', $orderId)->find();
        if ($order === null) {
            return ['settled' => 0, 'skipped' => true, 'creator_cents' => 0, 'platform_cents' => 0];
        }
        $status = (string) $order['status'];
        if (!in_array($status, ['paid', 'fulfilled'], true)) {
            return ['settled' => 0, 'skipped' => true, 'creator_cents' => 0, 'platform_cents' => 0];
        }

        $amountCents = InputValidator::centsFromDecimal((string) ($order['amount'] ?? '0.00'));
        if ($amountCents <= 0) {
            return ['settled' => 0, 'skipped' => true, 'creator_cents' => 0, 'platform_cents' => 0];
        }

        $creatorId = $this->resolveCreatorUserId($order);
        $creatorBps = $this->creatorRateBps();
        $creatorCents = $creatorId > 0 ? intdiv($amountCents * $creatorBps, 10000) : 0;
        // 余数归平台，保证创作者 + 平台 = 订单金额（整数分，无浮点）。
        $platformCents = $amountCents - $creatorCents;
        $platformBps = $creatorId > 0 ? (10000 - $creatorBps) : 10000;

        $now = date('Y-m-d H:i:s');
        $baseAmount = InputValidator::decimalFromCents($amountCents);
        $rows = [];
        if ($creatorId > 0 && $creatorCents > 0) {
            $rows[] = [
                'user_id'   => $creatorId,
                'type'      => 'creator',
                'rate_bps'  => $creatorBps,
                'cents'     => $creatorCents,
            ];
        }
        if ($platformCents > 0) {
            $rows[] = [
                'user_id'  => 0,
                'type'     => 'platform',
                'rate_bps' => $platformBps,
                'cents'    => $platformCents,
            ];
        }

        $settled = 0;
        foreach ($rows as $row) {
            $sql = "INSERT IGNORE INTO `rebate_record` "
                . "(`order_id`, `order_no`, `biz_type`, `biz_id`, `beneficiary_user_id`, `beneficiary_type`, "
                . "`base_amount`, `rate_bps`, `rebate_amount`, `direction`, `status`, `settled_at`, `created_at`, `updated_at`) "
                . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'settle', 'active', ?, ?, ?)";
            $affected = (int) Db::execute($sql, [
                $orderId,
                (string) $order['order_no'],
                (string) $order['biz_type'],
                (int) $order['biz_id'],
                (int) $row['user_id'],
                (string) $row['type'],
                $baseAmount,
                (int) $row['rate_bps'],
                InputValidator::decimalFromCents((int) $row['cents']),
                $now,
                $now,
                $now,
            ]);
            $settled += $affected > 0 ? 1 : 0;
        }

        return [
            'settled'        => $settled,
            'skipped'        => false,
            'creator_cents'  => $creatorCents,
            'platform_cents' => $platformCents,
        ];
    }

    /**
     * 退款成功/订单关闭冲正：原结算置 reversed，并写 reversal 行（幂等）。
     * 调用方负责事务（AdminOrderService 退款确认事务内调用）。
     *
     * @return array{reversed: int, reversed_cents: int}
     */
    public function reverseForOrder(int $orderId, string $reason = 'refund'): array
    {
        $rows = Db::table('rebate_record')
            ->where('order_id', $orderId)
            ->where('direction', 'settle')
            ->where('status', 'active')
            ->order('rebate_id', 'asc')
            ->select()
            ->toArray();
        if ($rows === []) {
            return ['reversed' => 0, 'reversed_cents' => 0];
        }

        // 对受益人 user 行按 id 升序加锁，与提现申请（同样锁 user 行）互斥，
        // 避免退款冲正与提现余额快照并发导致超额预留。
        $beneficiaryIds = [];
        foreach ($rows as $row) {
            $beneficiaryId = (int) ($row['beneficiary_user_id'] ?? 0);
            if ($beneficiaryId > 0) {
                $beneficiaryIds[$beneficiaryId] = $beneficiaryId;
            }
        }
        if ($beneficiaryIds !== []) {
            $beneficiaryIds = array_values($beneficiaryIds);
            sort($beneficiaryIds);
            Db::table('user')
                ->whereIn('user_id', $beneficiaryIds)
                ->order('user_id', 'asc')
                ->lock(true)
                ->select();
        }

        $now = date('Y-m-d H:i:s');
        $reversed = 0;
        $reversedCents = 0;
        foreach ($rows as $row) {
            $rebateId = (int) $row['rebate_id'];
            $affected = Db::table('rebate_record')
                ->where('rebate_id', $rebateId)
                ->where('status', 'active')
                ->update([
                    'status'      => 'reversed',
                    'reason'      => mb_substr($reason, 0, 255),
                    'reversed_at' => $now,
                    'updated_at'  => $now,
                ]);
            if ($affected === 0) {
                continue;
            }
            $sql = "INSERT IGNORE INTO `rebate_record` "
                . "(`order_id`, `order_no`, `biz_type`, `biz_id`, `beneficiary_user_id`, `beneficiary_type`, "
                . "`base_amount`, `rate_bps`, `rebate_amount`, `direction`, `status`, `reversal_of`, `reason`, "
                . "`settled_at`, `reversed_at`, `created_at`, `updated_at`) "
                . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'reversal', 'active', ?, ?, NULL, NULL, ?, ?)";
            Db::execute($sql, [
                (int) $row['order_id'],
                (string) $row['order_no'],
                (string) $row['biz_type'],
                (int) $row['biz_id'],
                (int) $row['beneficiary_user_id'],
                (string) $row['beneficiary_type'],
                (string) $row['base_amount'],
                (int) $row['rate_bps'],
                (string) $row['rebate_amount'],
                $rebateId,
                mb_substr($reason, 0, 255),
                $now,
                $now,
            ]);
            $reversed++;
            $reversedCents += InputValidator::centsFromDecimal((string) $row['rebate_amount']);
        }

        return ['reversed' => $reversed, 'reversed_cents' => $reversedCents];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function list(array $filters, int $page, int $pageSize, string $sortField = 'rebate_id', string $sortDir = 'desc'): array
    {
        $sortMap = ['rebate_id' => 'rebate_id', 'created_at' => 'created_at', 'rebate_amount' => 'rebate_amount'];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('rebate_record');
        foreach (['order_no'] as $field) {
            $value = $filters[$field] ?? '';
            if (is_string($value) && trim($value) !== '') {
                $query->where($field, trim($value));
            }
        }
        foreach (['order_id', 'beneficiary_user_id'] as $field) {
            $value = $filters[$field] ?? '';
            if ($value !== null && $value !== '') {
                $query->where($field, InputValidator::intValue($field, $value, 0));
            }
        }
        foreach (['beneficiary_type' => self::BENEFICIARY_TYPES, 'direction' => self::DIRECTIONS, 'status' => self::STATUSES] as $field => $allowed) {
            $value = $filters[$field] ?? '';
            if ($value !== null && $value !== '') {
                $query->where($field, InputValidator::enumValue($field, $value, $allowed));
            }
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)->page($page, $pageSize)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->format($row);
        }

        return ['list' => $list, 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }

    /**
     * 分润汇总与可提现余额（GET /adminapi/rebates/summary；HTTP 端点沿用本服务口径）。
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters): array
    {
        $beneficiaryUserId = null;
        $rawUserId = $filters['beneficiary_user_id'] ?? null;
        if ($rawUserId !== null && $rawUserId !== '') {
            if (is_array($rawUserId)) {
                InputValidator::failField('beneficiary_user_id', 'beneficiary_user_id 必须为大于等于 0 的整数');
            }
            $beneficiaryUserId = InputValidator::intValue('beneficiary_user_id', $rawUserId, 0);
        }

        $beneficiaryType = null;
        $rawType = $filters['beneficiary_type'] ?? null;
        if ($rawType !== null && $rawType !== '') {
            $beneficiaryType = InputValidator::enumValue('beneficiary_type', $rawType, self::BENEFICIARY_TYPES);
        }

        $dateFrom = $this->parseOptionalDate($filters['date_from'] ?? null, 'date_from');
        $dateTo = $this->parseOptionalDate($filters['date_to'] ?? null, 'date_to');
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            InputValidator::failField('date_from', 'date_from 不能晚于 date_to');
        }

        $conditions = [];
        $bindings = [];
        if ($beneficiaryUserId !== null) {
            $conditions[] = '`beneficiary_user_id` = ?';
            $bindings[] = $beneficiaryUserId;
        }
        if ($beneficiaryType !== null) {
            $conditions[] = '`beneficiary_type` = ?';
            $bindings[] = $beneficiaryType;
        }
        if ($dateFrom !== null) {
            $conditions[] = '`created_at` >= ?';
            $bindings[] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== null) {
            $conditions[] = '`created_at` <= ?';
            $bindings[] = $dateTo . ' 23:59:59';
        }
        $whereSql = $conditions === [] ? '1 = 1' : implode(' AND ', $conditions);

        $rows = Db::query(
            'SELECT COUNT(*) AS record_count, '
            . "COALESCE(SUM(CASE WHEN `direction` = 'settle' AND `status` = 'active' THEN `rebate_amount` ELSE 0 END), 0) AS settle_amount, "
            . "COALESCE(SUM(CASE WHEN `direction` = 'reversal' AND `status` = 'active' THEN `rebate_amount` ELSE 0 END), 0) AS reversal_amount "
            . 'FROM `rebate_record` WHERE ' . $whereSql,
            $bindings
        );
        $stat = $rows[0] ?? [];
        $recordCount = (int) ($stat['record_count'] ?? 0);
        $settleCents = $this->decimalToCents($stat['settle_amount'] ?? '0');
        $reversalCents = $this->decimalToCents($stat['reversal_amount'] ?? '0');
        $netCents = $settleCents - $reversalCents;

        $reserved = null;
        $available = null;
        if ($beneficiaryUserId !== null) {
            $withdrawRows = Db::table('withdraw_apply')
                ->where('user_id', $beneficiaryUserId)
                ->whereIn('status', WithdrawService::RESERVE_STATUSES)
                ->field('amount')
                ->select()
                ->toArray();
            $reserved = 0;
            foreach ($withdrawRows as $withdrawRow) {
                $reserved += $this->decimalToCents($withdrawRow['amount'] ?? '0');
            }
            $available = max(0, $netCents - $reserved);
        }

        return [
            'beneficiary_user_id'            => $beneficiaryUserId,
            'beneficiary_type'               => $beneficiaryType,
            'date_from'                      => $dateFrom,
            'date_to'                        => $dateTo,
            'record_count'                   => $recordCount,
            'settle_amount_cents'            => $settleCents,
            'reversal_amount_cents'          => $reversalCents,
            'net_amount_cents'               => $netCents,
            'reserved_withdraw_amount_cents' => $reserved,
            'available_withdraw_cents'       => $available,
            'generated_at'                   => TimeFormat::rfc3339(date('Y-m-d H:i:s')),
        ];
    }

    private function parseOptionalDate(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            InputValidator::failField($field, "{$field} 必须为 YYYY-MM-DD 合法日期");
        }
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            InputValidator::failField($field, "{$field} 必须为 YYYY-MM-DD 合法日期");
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('Asia/Shanghai'));
        if ($dt === false || $dt->format('Y-m-d') !== $value) {
            InputValidator::failField($field, "{$field} 必须为 YYYY-MM-DD 合法日期");
        }

        return $value;
    }

    private function decimalToCents(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_int($value)) {
            return $value * 100;
        }
        if (is_float($value)) {
            return (int) round($value * 100);
        }
        $text = trim((string) $value);
        if (preg_match('/^-?\d+(\.\d+)?$/', $text) !== 1) {
            return 0;
        }
        $negative = str_starts_with($text, '-');
        if ($negative) {
            $text = substr($text, 1);
        }
        $cents = InputValidator::centsFromDecimal($text);

        return $negative ? -$cents : $cents;
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $rebateId): array
    {
        $row = Db::table('rebate_record')->where('rebate_id', $rebateId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '分润记录不存在');
        }

        return $this->format($row);
    }

    /**
     * 创作者来源：resource.extra.creator_user_id / extra.author_user_id（契约未固定，见待决事项）。
     *
     * @param array<string, mixed> $order
     */
    public function resolveCreatorUserId(array $order): int
    {
        if ((string) $order['biz_type'] !== 'resource') {
            return 0;
        }
        $resource = Db::table('resource')->where('resource_id', (int) $order['biz_id'])->find();
        if ($resource === null) {
            return 0;
        }
        $extra = $resource['extra'] ?? null;
        if (is_string($extra) && $extra !== '') {
            $decoded = json_decode($extra, true);
            $extra = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($extra)) {
            return 0;
        }
        foreach (['creator_user_id', 'author_user_id'] as $key) {
            if (isset($extra[$key]) && is_numeric($extra[$key]) && (int) $extra[$key] > 0) {
                return (int) $extra[$key];
            }
        }

        return 0;
    }

    public function creatorRateBps(): int
    {
        $row = Db::table('setting')->where('key', 'profit_share_config')->find();
        if ($row !== null) {
            $decoded = json_decode((string) $row['value'], true);
            if (is_array($decoded) && isset($decoded['creator_rate_bps']) && is_numeric($decoded['creator_rate_bps'])) {
                $bps = (int) $decoded['creator_rate_bps'];
                if ($bps >= 0 && $bps <= 10000) {
                    return $bps;
                }
            }
        }
        $bps = (int) config('withdraw.creator_rate_bps', 7000);

        return max(0, min(10000, $bps));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'rebate_id'            => (int) $row['rebate_id'],
            'order_id'             => (int) $row['order_id'],
            'order_no'             => (string) ($row['order_no'] ?? ''),
            'biz_type'             => (string) ($row['biz_type'] ?? ''),
            'biz_id'               => (int) ($row['biz_id'] ?? 0),
            'beneficiary_user_id'  => (int) ($row['beneficiary_user_id'] ?? 0),
            'beneficiary_type'     => (string) $row['beneficiary_type'],
            'base_amount_cents'    => InputValidator::centsFromDecimal((string) ($row['base_amount'] ?? '0.00')),
            'rate_bps'             => (int) ($row['rate_bps'] ?? 0),
            'rebate_amount_cents'  => InputValidator::centsFromDecimal((string) ($row['rebate_amount'] ?? '0.00')),
            'direction'            => (string) $row['direction'],
            'status'               => (string) $row['status'],
            'reversal_of'          => isset($row['reversal_of']) && $row['reversal_of'] !== null ? (int) $row['reversal_of'] : null,
            'reason'               => (string) ($row['reason'] ?? ''),
            'settled_at'           => isset($row['settled_at']) && $row['settled_at'] !== null ? TimeFormat::rfc3339((string) $row['settled_at']) : null,
            'reversed_at'          => isset($row['reversed_at']) && $row['reversed_at'] !== null ? TimeFormat::rfc3339((string) $row['reversed_at']) : null,
            'created_at'           => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'           => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }
}
