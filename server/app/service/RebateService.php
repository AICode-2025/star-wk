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
