<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 管理端订单：列表/详情/关闭未支付订单/人工退款登记/确认退款结果。
 * 退款先人工：不调用微信退款 API；成功时撤销本订单 order/membership 权益（保留记录）。
 */
class AdminOrderService
{
    public const STATUS_ENUM = ['created', 'paid', 'fulfilled', 'closed', 'refunding', 'refunded'];
    public const BIZ_TYPE_ENUM = ['resource', 'vip', 'score', 'topic'];
    public const SORT_FIELDS = ['order_id', 'created_at', 'updated_at', 'amount'];

    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir
    ): array {
        $sortMap = [
            'order_id'   => 'order_id',
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
            'amount'     => 'amount',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('order');
        $orderNo = $filters['order_no'] ?? '';
        if (is_string($orderNo) && trim($orderNo) !== '') {
            $query->where('order_no', trim($orderNo));
        }
        $userId = $filters['user_id'] ?? '';
        if ($userId !== null && $userId !== '') {
            $query->where('user_id', InputValidator::intValue('user_id', $userId, 1));
        }
        $bizType = $filters['biz_type'] ?? '';
        if ($bizType !== null && $bizType !== '') {
            $query->where('biz_type', InputValidator::enumValue('biz_type', $bizType, self::BIZ_TYPE_ENUM));
        }
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $createdFrom = $this->optionalDate($filters, 'created_from');
        $createdTo = $this->optionalDate($filters, 'created_to');
        if ($createdFrom !== null && $createdTo !== null && $createdFrom > $createdTo) {
            InputValidator::failField('created_from', 'created_from 不能晚于 created_to');
        }
        if ($createdFrom !== null) {
            $query->where('created_at', '>=', $createdFrom);
        }
        if ($createdTo !== null) {
            $query->where('created_at', '<=', $createdTo);
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $titles = $this->bizTitles($rows);
        $paidMap = $this->paidAtMap($rows);
        $nickMap = $this->nicknameMap($rows);
        $list = [];
        foreach ($rows as $row) {
            $id = (int) $row['order_id'];
            $list[] = $this->formatOrder(
                $row,
                $nickMap[(int) $row['user_id']] ?? null,
                $titles[$id] ?? null,
                $paidMap[$id] ?? null
            );
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function detail(int $orderId): array
    {
        $row = $this->findOrFail($orderId);
        $order = $this->formatDetail($row);

        $payments = [];
        foreach (Db::table('payment_record')->where('order_id', $orderId)
            ->order('payment_id', 'asc')->select()->toArray() as $p) {
            $payments[] = [
                'payment_id'     => (int) $p['payment_id'],
                'provider'       => (string) $p['provider'],
                'transaction_id' => isset($p['transaction_id']) && (string) $p['transaction_id'] !== ''
                    ? (string) $p['transaction_id']
                    : null,
                'amount_cents'   => InputValidator::centsFromDecimal((string) ($p['amount'] ?? '0.00')),
                'status'         => (string) $p['status'],
                'paid_at'        => isset($p['paid_at']) && $p['paid_at'] !== null
                    ? TimeFormat::rfc3339((string) $p['paid_at'])
                    : null,
                'created_at'     => TimeFormat::rfc3339((string) $p['created_at']),
                'updated_at'     => TimeFormat::rfc3339((string) $p['updated_at']),
            ];
        }
        $order['payments'] = $payments;

        $refunds = [];
        foreach (Db::table('refund_record')->where('order_id', $orderId)
            ->order('refund_id', 'asc')->select()->toArray() as $r) {
            $refunds[] = $this->formatRefund($r, (string) $row['order_no']);
        }
        $order['refunds'] = $refunds;

        $entitlements = [];
        foreach (Db::table('entitlement')
            ->whereIn('source_type', ['order', 'membership'])
            ->where('source_id', $orderId)
            ->order('entitlement_id', 'asc')
            ->select()
            ->toArray() as $e) {
            $entitlements[] = [
                'entitlement_id' => (int) $e['entitlement_id'],
                'user_id'        => (int) $e['user_id'],
                'resource_id'    => (int) $e['resource_id'],
                'source_type'    => (string) $e['source_type'],
                'source_id'      => (int) $e['source_id'],
                'order_id'       => $orderId,
                'order_no'       => (string) $row['order_no'],
                'order_biz_type' => (string) $row['biz_type'],
                'order_status'   => (string) $row['status'],
                'granted_at'     => TimeFormat::rfc3339((string) $e['granted_at']),
                'expire_at'      => isset($e['expire_at']) && $e['expire_at'] !== null
                    ? TimeFormat::rfc3339((string) $e['expire_at'])
                    : null,
                'status'         => (string) $e['status'],
                'version'        => (int) $e['version'],
                'updated_at'     => TimeFormat::rfc3339((string) $e['updated_at']),
            ];
        }
        $order['entitlements'] = $entitlements;

        return $order;
    }

    public function close(int $orderId, array $data, array $context): array
    {
        $row = $this->findOrFail($orderId);
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        if ((string) $row['status'] !== 'created') {
            throw new BusinessException(409, 40902, '仅待支付订单可关闭');
        }
        $now = date('Y-m-d H:i:s');
        Db::table('order')->where('order_id', $orderId)->where('status', 'created')->update([
            'status'     => 'closed',
            'updated_at' => $now,
        ]);
        (new RebateService())->reverseForOrder($orderId, 'close');
        (new AuditService())->write(
            $this->adminIdOf($context),
            'order.close',
            'order',
            (string) $orderId,
            ['status' => (string) $row['status']],
            ['status' => 'closed', 'reason' => $reason]
        );

        return $this->detail($orderId);
    }

    public function refundApply(int $orderId, array $data, array $context): array
    {
        $row = $this->findOrFail($orderId);
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::requireString($data, 'reason', 255);
        $remark = InputValidator::optionalString($data, 'remark', 255, true, '') ?? '';
        $orderCents = InputValidator::centsFromDecimal((string) ($row['amount'] ?? '0.00'));
        if (array_key_exists('amount_cents', $data) && $data['amount_cents'] !== null) {
            $amountCents = InputValidator::intValue('amount_cents', $data['amount_cents'], 1, 9999999999);
            if ($amountCents !== $orderCents) {
                InputValidator::failField('amount_cents', '1B 仅支持全额退款');
            }
        }
        $provider = Db::table('payment_record')->where('order_id', $orderId)
            ->order('payment_id', 'desc')->value('provider');
        if (!is_string($provider) || $provider === '') {
            $provider = 'wechat';
        }
        $now = date('Y-m-d H:i:s');
        $adminId = $this->adminIdOf($context);
        $refundId = 0;
        $status = '';
        Db::startTrans();
        try {
            // 并发防重复退款：固定锁序 order → refund_record（与 refundComplete 一致）；
            // 先锁订单行，再在同一事务内复核状态/待处理退款/累计已退金额后插入退款记录。
            $lockedOrder = Db::table('order')->where('order_id', $orderId)->lock(true)->find();
            if ($lockedOrder === null) {
                throw new BusinessException(404, 40401, '订单不存在');
            }
            $status = (string) $lockedOrder['status'];
            if (!in_array($status, ['paid', 'fulfilled'], true)) {
                throw new BusinessException(409, 40902, '当前订单状态不允许申请退款');
            }
            $pending = (int) Db::table('refund_record')
                ->where('order_id', $orderId)
                ->where('status', 'pending')
                ->count();
            if ($pending > 0) {
                throw new BusinessException(409, 40901, '该订单已有待处理的退款记录');
            }
            $refundedRows = Db::table('refund_record')
                ->where('order_id', $orderId)
                ->where('status', 'success')
                ->field('amount')
                ->select()
                ->toArray();
            $refundedCents = 0;
            foreach ($refundedRows as $refundedRow) {
                $refundedCents += InputValidator::centsFromDecimal((string) ($refundedRow['amount'] ?? '0.00'));
            }
            $refundableCents = $orderCents - $refundedCents;
            if ($orderCents > $refundableCents) {
                throw new BusinessException(409, 40902, '退款金额超过订单可退金额');
            }
            $refundId = (int) Db::table('refund_record')->insertGetId([
                'order_id'            => $orderId,
                'provider'            => $provider,
                'amount'              => InputValidator::decimalFromCents($orderCents),
                'status'              => 'pending',
                'reason'              => $reason,
                'order_status_before' => $status,
                'provider_refund_no'  => '',
                'remark'              => $remark,
                'created_by'          => $adminId,
                'completed_by'        => 0,
                'completed_at'        => null,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);
            $affected = Db::table('order')->where('order_id', $orderId)
                ->whereIn('status', ['paid', 'fulfilled'])
                ->update([
                    'status'     => 'refunding',
                    'updated_at' => $now,
                ]);
            if ($affected !== 1) {
                throw new BusinessException(409, 40902, '订单状态已变更，请刷新后重试');
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $refundRow = Db::table('refund_record')->where('refund_id', $refundId)->find();
        $formatted = $this->formatRefund($refundRow, (string) $row['order_no']);
        (new AuditService())->write(
            $adminId,
            'order.refund_apply',
            'refund_record',
            (string) $refundId,
            ['order_status' => $status],
            $formatted + ['order_id' => $orderId]
        );

        return $formatted;
    }

    public function refundComplete(int $refundId, array $data, array $context): array
    {
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $result = InputValidator::requireEnum($data, 'result', ['success', 'failed']);
        $providerRefundNo = array_key_exists('provider_refund_no', $data)
            ? (InputValidator::optionalString($data, 'provider_refund_no', 128, true, '') ?? '')
            : null;
        $remark = array_key_exists('remark', $data)
            ? (InputValidator::optionalString($data, 'remark', 255, true, '') ?? '')
            : null;

        $now = date('Y-m-d H:i:s');
        $adminId = $this->adminIdOf($context);
        $before = [];
        $orderNo = '';
        $orderStatusAfter = '';
        Db::startTrans();
        try {
            // 并发防重复确认：固定锁序 order → refund_record（与 refundApply 一致）；
            // 先普通查退款记录拿到 order_id，锁 order，再锁 refund_record，最后复核状态并条件更新（affected 必须为 1）。
            $refundRef = Db::table('refund_record')->where('refund_id', $refundId)->find();
            if ($refundRef === null) {
                throw new BusinessException(404, 40401, '退款记录不存在');
            }
            $orderId = (int) $refundRef['order_id'];
            $order = Db::table('order')->where('order_id', $orderId)->lock(true)->find();
            if ($order === null) {
                throw new BusinessException(404, 40401, '订单不存在');
            }
            $refund = Db::table('refund_record')->where('refund_id', $refundId)->lock(true)->find();
            if ($refund === null) {
                throw new BusinessException(404, 40401, '退款记录不存在');
            }
            if ((string) $refund['status'] !== 'pending') {
                throw new BusinessException(409, 40902, '仅待处理退款记录可确认结果');
            }
            if ((string) $order['status'] !== 'refunding') {
                throw new BusinessException(409, 40902, '订单当前状态不允许确认退款');
            }
            $orderNo = (string) $order['order_no'];
            $before = $this->formatRefund($refund, $orderNo);

            $refundUpdate = [
                'status'       => $result,
                'completed_by' => $adminId,
                'completed_at' => $now,
                'updated_at'   => $now,
            ];
            if ($providerRefundNo !== null) {
                $refundUpdate['provider_refund_no'] = $providerRefundNo;
            }
            if ($remark !== null) {
                $refundUpdate['remark'] = $remark;
            }
            $refundAffected = Db::table('refund_record')
                ->where('refund_id', $refundId)
                ->where('status', 'pending')
                ->update($refundUpdate);
            if ($refundAffected !== 1) {
                throw new BusinessException(409, 40902, '退款记录状态已变更，请刷新后重试');
            }

            if ($result === 'success') {
                $orderAffected = Db::table('order')
                    ->where('order_id', $orderId)
                    ->where('status', 'refunding')
                    ->update([
                        'status'     => 'refunded',
                        'updated_at' => $now,
                    ]);
                if ($orderAffected !== 1) {
                    throw new BusinessException(409, 40902, '订单状态已变更，请刷新后重试');
                }
                $entitlements = Db::table('entitlement')
                    ->where('user_id', (int) $order['user_id'])
                    ->whereIn('source_type', ['order', 'membership'])
                    ->where('source_id', $orderId)
                    ->where('status', 'active')
                    ->select()
                    ->toArray();
                foreach ($entitlements as $entitlement) {
                    Db::table('entitlement')
                        ->where('entitlement_id', (int) $entitlement['entitlement_id'])
                        ->where('status', 'active')
                        ->update([
                            'status'     => 'revoked',
                            'version'    => (int) $entitlement['version'] + 1,
                            'updated_at' => $now,
                        ]);
                }
                (new RebateService())->reverseForOrder($orderId, 'refund');
                $orderStatusAfter = 'refunded';
            } else {
                $restore = (string) $refund['order_status_before'];
                if (!in_array($restore, ['paid', 'fulfilled'], true)) {
                    $restore = 'paid';
                }
                $orderAffected = Db::table('order')
                    ->where('order_id', $orderId)
                    ->where('status', 'refunding')
                    ->update([
                        'status'     => $restore,
                        'updated_at' => $now,
                    ]);
                if ($orderAffected !== 1) {
                    throw new BusinessException(409, 40902, '订单状态已变更，请刷新后重试');
                }
                $orderStatusAfter = $restore;
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $afterRow = Db::table('refund_record')->where('refund_id', $refundId)->find();
        $after = $this->formatRefund($afterRow, $orderNo);
        (new AuditService())->write(
            $adminId,
            'order.refund_complete',
            'refund_record',
            (string) $refundId,
            $before,
            $after + ['order_status' => $orderStatusAfter]
        );

        return $after;
    }

    private function findOrFail(int $orderId): array
    {
        $row = Db::table('order')->where('order_id', $orderId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '订单不存在');
        }

        return $row;
    }

    private function formatDetail(array $row): array
    {
        $orderId = (int) $row['order_id'];
        $titles = $this->bizTitles([$row]);
        $paidMap = $this->paidAtMap([$row]);
        $nickMap = $this->nicknameMap([$row]);

        return $this->formatOrder(
            $row,
            $nickMap[(int) $row['user_id']] ?? null,
            $titles[$orderId] ?? null,
            $paidMap[$orderId] ?? null
        );
    }

    private function formatOrder(array $row, ?string $nickname, ?string $bizTitle, ?string $paidAt): array
    {
        return [
            'order_id'      => (int) $row['order_id'],
            'order_no'      => (string) $row['order_no'],
            'user_id'       => (int) $row['user_id'],
            'user_nickname' => $nickname,
            'biz_type'      => (string) $row['biz_type'],
            'biz_id'        => (int) $row['biz_id'],
            'biz_title'     => $bizTitle,
            'amount_cents'  => InputValidator::centsFromDecimal((string) ($row['amount'] ?? '0.00')),
            'status'        => (string) $row['status'],
            'paid_at'       => $paidAt,
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatRefund(array $row, string $orderNo): array
    {
        $providerRefundNo = (string) ($row['provider_refund_no'] ?? '');
        $remark = (string) ($row['remark'] ?? '');
        $createdBy = (int) ($row['created_by'] ?? 0);
        $completedBy = (int) ($row['completed_by'] ?? 0);

        return [
            'refund_id'           => (int) $row['refund_id'],
            'order_id'            => (int) $row['order_id'],
            'order_no'            => $orderNo,
            'provider'            => (string) $row['provider'],
            'amount_cents'        => InputValidator::centsFromDecimal((string) ($row['amount'] ?? '0.00')),
            'status'              => (string) $row['status'],
            'reason'              => (string) ($row['reason'] ?? ''),
            'order_status_before' => (string) ($row['order_status_before'] ?? ''),
            'provider_refund_no'  => $providerRefundNo !== '' ? $providerRefundNo : null,
            'remark'              => $remark !== '' ? $remark : null,
            'created_by'          => $createdBy > 0 ? $createdBy : null,
            'completed_by'        => $completedBy > 0 ? $completedBy : null,
            'completed_at'        => isset($row['completed_at']) && $row['completed_at'] !== null
                ? TimeFormat::rfc3339((string) $row['completed_at'])
                : null,
            'created_at'          => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'          => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function bizTitles(array $rows): array
    {
        $resourceIds = [];
        $planIds = [];
        foreach ($rows as $row) {
            if ((string) $row['biz_type'] === 'resource') {
                $resourceIds[] = (int) $row['biz_id'];
            } elseif ((string) $row['biz_type'] === 'vip') {
                $planIds[] = (int) $row['biz_id'];
            }
        }
        $map = [];
        if ($resourceIds !== []) {
            foreach (Db::table('resource')->whereIn('resource_id', array_values(array_unique($resourceIds)))
                ->field('resource_id,title')->select()->toArray() as $r) {
                $map['resource:' . (int) $r['resource_id']] = (string) $r['title'];
            }
        }
        if ($planIds !== []) {
            foreach (Db::table('vip_plan')->whereIn('plan_id', array_values(array_unique($planIds)))
                ->field('plan_id,name')->select()->toArray() as $p) {
                $map['vip:' . (int) $p['plan_id']] = (string) $p['name'];
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['order_id']] = $map[(string) $row['biz_type'] . ':' . (int) $row['biz_id']] ?? null;
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    private function paidAtMap(array $rows): array
    {
        $ids = array_values(array_unique(array_map(fn ($r) => (int) $r['order_id'], $rows)));
        if ($ids === []) {
            return [];
        }
        $records = Db::table('payment_record')
            ->whereIn('order_id', $ids)
            ->where('status', 'success')
            ->whereNotNull('paid_at')
            ->order('payment_id', 'desc')
            ->select()
            ->toArray();
        $map = [];
        foreach ($records as $record) {
            $oid = (int) $record['order_id'];
            if (!isset($map[$oid]) && $record['paid_at'] !== null) {
                $map[$oid] = TimeFormat::rfc3339((string) $record['paid_at']);
            }
        }

        return $map;
    }

    /**
     * @return array<int, string>
     */
    private function nicknameMap(array $rows): array
    {
        $ids = array_values(array_unique(array_map(fn ($r) => (int) $r['user_id'], $rows)));
        if ($ids === []) {
            return [];
        }
        $map = [];
        foreach (Db::table('user')->whereIn('user_id', $ids)->field('user_id,nickname')->select()->toArray() as $u) {
            $map[(int) $u['user_id']] = (string) $u['nickname'];
        }

        return $map;
    }

    private function optionalDate(array $filters, string $field): ?string
    {
        $value = $filters[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        return InputValidator::dateTime($field, $value);
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}
