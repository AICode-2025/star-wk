<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 管理端每日对账差异：分页列表、详情、标记处理结果（仅 pending）。
 * GET /reconcile-diffs、GET /reconcile-diffs/{diff_id}、
 * POST /reconcile-diffs/{diff_id}/resolve；本服务只改 pay_reconcile_diff，不改订单/权益。
 */
class AdminReconcileService
{
    public const SORT_FIELDS = ['diff_id', 'biz_date', 'created_at', 'updated_at'];
    public const PROVIDER_ENUM = ['wechat', 'alipay'];
    public const STATUS_ENUM = ['pending', 'resolved', 'ignored'];
    public const RESOLVE_ACTION_ENUM = ['resolved', 'ignored'];

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField = 'diff_id',
        string $sortDir = 'desc'
    ): array {
        $sortMap = [
            'diff_id'    => 'diff_id',
            'biz_date'   => 'biz_date',
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('pay_reconcile_diff');

        $provider = $filters['provider'] ?? '';
        if ($provider !== null && $provider !== '') {
            $provider = InputValidator::enumValue('provider', $provider, self::PROVIDER_ENUM);
            $query->where('provider', $provider);
        }

        $bizDate = $filters['biz_date'] ?? '';
        if ($bizDate !== null && $bizDate !== '') {
            if (!is_string($bizDate) || !$this->isValidDate(trim($bizDate))) {
                InputValidator::failField('biz_date', 'biz_date 必须为 YYYY-MM-DD 合法日期');
            }
            $query->where('biz_date', trim($bizDate));
        }

        $diffType = $filters['diff_type'] ?? '';
        if ($diffType !== null && $diffType !== '') {
            $diffType = InputValidator::enumValue('diff_type', $diffType, ReconcileService::DIFF_TYPES);
            $query->where('diff_type', $diffType);
        }

        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $status = InputValidator::enumValue('status', $status, self::STATUS_ENUM);
            $query->where('status', $status);
        }

        $orderNo = $filters['order_no'] ?? '';
        if ($orderNo !== null && $orderNo !== '') {
            if (!is_string($orderNo)) {
                InputValidator::failField('order_no', 'order_no 必须为字符串');
            }
            $orderNo = trim($orderNo);
            if (mb_strlen($orderNo) > 64) {
                InputValidator::failField('order_no', 'order_no 长度不能超过 64');
            }
            if ($orderNo !== '') {
                $query->where('order_no', $orderNo);
            }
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

    /**
     * @return array<string, mixed>
     */
    public function detail(int $diffId): array
    {
        return $this->format($this->findOrFail($diffId));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function resolve(int $diffId, array $data, array $context): array
    {
        $row = $this->findOrFail($diffId);
        if (array_key_exists('confirm', $data) && $data['confirm'] !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $action = InputValidator::requireEnum($data, 'action', self::RESOLVE_ACTION_ENUM);
        $note = InputValidator::requireString($data, 'note', 255);

        if ((string) $row['status'] !== 'pending') {
            throw new BusinessException(409, 40902, '仅 pending 差异可标记处理结果');
        }

        $before = $this->format($row);
        $now = date('Y-m-d H:i:s');
        $adminId = (int) ($context['admin']['admin_id'] ?? 0);

        $affected = Db::table('pay_reconcile_diff')
            ->where('diff_id', $diffId)
            ->where('status', 'pending')
            ->update([
                'status'          => $action,
                'resolution_note' => $note,
                'resolved_by'     => $adminId,
                'resolved_at'     => $now,
                'updated_at'      => $now,
            ]);
        if ($affected === 0) {
            throw new BusinessException(409, 40902, '仅 pending 差异可标记处理结果');
        }

        $afterRow = Db::table('pay_reconcile_diff')->where('diff_id', $diffId)->find();
        $after = $this->format(is_array($afterRow) ? $afterRow : $row);
        (new AuditService())->write(
            $adminId,
            'reconcile.resolve',
            'pay_reconcile_diff',
            (string) $diffId,
            $before,
            $after
        );

        return $after;
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $diffId): array
    {
        $row = Db::table('pay_reconcile_diff')->where('diff_id', $diffId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '对账差异不存在');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        $orderId = isset($row['order_id']) && $row['order_id'] !== null ? (int) $row['order_id'] : null;
        $resolvedBy = (int) ($row['resolved_by'] ?? 0);
        $resolvedAt = $row['resolved_at'] ?? null;

        return [
            'diff_id'                 => (int) $row['diff_id'],
            'provider'                => (string) $row['provider'],
            'biz_date'                => (string) $row['biz_date'],
            'diff_type'               => (string) $row['diff_type'],
            'status'                  => (string) $row['status'],
            'order_id'                => $orderId,
            'order_no'                => $this->nullableString($row['order_no'] ?? ''),
            'local_transaction_id'    => $this->nullableString($row['local_transaction_id'] ?? ''),
            'provider_transaction_id' => $this->nullableString($row['provider_transaction_id'] ?? ''),
            'local_amount_cents'      => $this->nullableCents($row['local_amount'] ?? null),
            'provider_amount_cents'   => $this->nullableCents($row['provider_amount'] ?? null),
            'local_status'            => $this->nullableString($row['local_status'] ?? ''),
            'provider_status'         => $this->nullableString($row['provider_status'] ?? ''),
            'note'                    => $this->nullableString($row['note'] ?? ''),
            'resolution_note'         => $this->nullableString($row['resolution_note'] ?? ''),
            'resolved_by'             => $resolvedBy > 0 ? $resolvedBy : null,
            'resolved_at'             => $resolvedAt !== null && $resolvedAt !== ''
                ? TimeFormat::rfc3339((string) $resolvedAt)
                : null,
            'created_at'              => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'              => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        $text = (string) ($value ?? '');

        return $text === '' ? null : $text;
    }

    private function nullableCents(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return InputValidator::centsFromDecimal((string) $value);
    }

    private function isValidDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $value);

        return $dt !== false && $dt->format('Y-m-d') === $value;
    }
}
