<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\payment\MockWithdrawChannel;
use app\payment\WithdrawChannel;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 提现：申请（幂等）→审核（通过/驳回）→打款（状态机 paying→succeeded/failed）。
 * 金额接口整数分，库表 decimal(10,2)；状态迁移使用 status + version 原子条件更新防并发/重复打款。
 * 第三方打款渠道目前仅 mock，必须显式开关 WITHDRAW_MOCK_CHANNEL=true。
 */
class WithdrawService
{
    public const STATUS_ENUM = ['pending_review', 'approved', 'rejected', 'paying', 'succeeded', 'failed'];
    public const ACCOUNT_TYPES = ['wechat', 'alipay', 'bank'];
    public const SORT_FIELDS = ['withdraw_id', 'created_at', 'updated_at', 'amount'];
    public const RESERVE_STATUSES = ['pending_review', 'approved', 'paying', 'succeeded'];

    private WithdrawChannel $channel;

    public function __construct(?WithdrawChannel $channel = null)
    {
        $this->channel = $channel ?? new MockWithdrawChannel();
    }

    /**
     * C 端提现申请：幂等键 (user_id, idempotency_key)；可提现余额来自有效创作者分润结算。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function apply(int $userId, array $data, ?string $idempotencyKey = null): array
    {
        if (!array_key_exists('amount_cents', $data) || $data['amount_cents'] === null || $data['amount_cents'] === '') {
            InputValidator::failField('amount_cents', 'amount_cents 必填');
        }
        $amountCents = InputValidator::intValue('amount_cents', $data['amount_cents'], 1, 9999999999);
        $accountType = InputValidator::requireEnum($data, 'account_type', self::ACCOUNT_TYPES);
        $accountNo = InputValidator::requireString($data, 'account_no', 128);
        $accountName = InputValidator::requireString($data, 'account_name', 64);

        $key = null;
        $requestHash = '';
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $key = trim($idempotencyKey);
            if (strlen($key) < 8 || strlen($key) > 64) {
                InputValidator::failField('Idempotency-Key', 'Idempotency-Key 长度须为 8-64');
            }
            $requestHash = hash('sha256', (string) json_encode([
                'amount_cents' => $amountCents,
                'account_type' => $accountType,
                'account_no'   => $accountNo,
                'account_name' => $accountName,
            ], JSON_UNESCAPED_UNICODE));
            if ($key !== null) {
                $existing = Db::table('withdraw_apply')
                    ->where('user_id', $userId)
                    ->where('idempotency_key', $key)
                    ->find();
                if ($existing !== null) {
                    if (!hash_equals((string) $existing['request_hash'], $requestHash)) {
                        throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致');
                    }

                    return $this->format($existing);
                }
            }
        }

        $minCents = max(1, $this->intSetting('withdraw_min_cents', (int) config('withdraw.min_amount_cents', 300)));
        if ($amountCents < $minCents) {
            InputValidator::failField('amount_cents', '提现金额低于最低提现额');
        }
        $feeBps = max(0, min(10000, $this->intSetting('withdraw_fee_bps', (int) config('withdraw.fee_bps', 500))));

        $feeCents = intdiv($amountCents * $feeBps, 10000);
        $actualCents = $amountCents - $feeCents;
        if ($actualCents <= 0) {
            InputValidator::failField('amount_cents', '扣除手续费后实际打款金额必须大于 0');
        }

        $now = date('Y-m-d H:i:s');
        $withdrawNo = $this->generateNo((string) config('withdraw.withdraw_no_prefix', 'WD'));
        Db::startTrans();
        try {
            // 并发防超额：以 user 行作为用户资金账户锚点加行锁，串行化同一用户的提现申请；
            // 余额校验与插入 withdraw_apply 在同一事务内完成（先锁后读，保证读到前序已提交扣减）。
            $account = Db::table('user')->where('user_id', $userId)->lock(true)->find();
            if ($account === null) {
                throw new BusinessException(404, 40401, '用户不存在');
            }
            // 拿到 user 行锁后先复查幂等键：同键并发重试直接返回既有记录，避免先报「余额不足」
            if ($key !== null && $requestHash !== '') {
                $existing = Db::table('withdraw_apply')
                    ->where('user_id', $userId)
                    ->where('idempotency_key', $key)
                    ->find();
                if ($existing !== null) {
                    if (!hash_equals((string) $existing['request_hash'], $requestHash)) {
                        throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致');
                    }
                    Db::commit();
                    return $this->format($existing);
                }
            }
            $availableCents = $this->availableBalanceCents($userId);
            if ($amountCents > $availableCents) {
                InputValidator::failField('amount_cents', '可提现余额不足');
            }

            $withdrawId = (int) Db::table('withdraw_apply')->insertGetId([
                'withdraw_no'     => $withdrawNo,
                'user_id'         => $userId,
                'amount'          => InputValidator::decimalFromCents($amountCents),
                'fee'             => InputValidator::decimalFromCents($feeCents),
                'actual_amount'   => InputValidator::decimalFromCents($actualCents),
                'account_type'    => $accountType,
                'account_no'      => $accountNo,
                'account_name'    => $accountName,
                'status'          => 'pending_review',
                'review_note'     => '',
                'reviewed_by'     => 0,
                'reviewed_at'     => null,
                'paid_by'         => 0,
                'paid_at'         => null,
                'fail_reason'     => '',
                'idempotency_key' => $key,
                'request_hash'    => $requestHash,
                'version'         => 1,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($key !== null && $requestHash !== '' && $this->isDuplicateKey($e)) {
                $existing = Db::table('withdraw_apply')
                    ->where('user_id', $userId)
                    ->where('idempotency_key', $key)
                    ->find();
                if ($existing !== null && hash_equals((string) $existing['request_hash'], $requestHash)) {
                    return $this->format($existing);
                }
                throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致');
            }
            throw $e;
        }

        $row = $this->findOrFail($withdrawId);
        $formatted = $this->format($row);
        (new AuditService())->write(
            0,
            'withdraw.apply',
            'withdraw_apply',
            (string) $withdrawId,
            null,
            $formatted
        );

        return $formatted;
    }

    /**
     * C 端我的提现列表。
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function listMine(int $userId, array $filters, int $page, int $pageSize): array
    {
        $query = Db::table('withdraw_apply')->where('user_id', $userId);
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $total = (int) $query->count();
        $rows = $query->order('withdraw_id', 'desc')->page($page, $pageSize)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->format($row);
        }

        return ['list' => $list, 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function list(array $filters, int $page, int $pageSize, string $sortField = 'withdraw_id', string $sortDir = 'desc'): array
    {
        $sortMap = [
            'withdraw_id' => 'withdraw_id',
            'created_at'  => 'created_at',
            'updated_at'  => 'updated_at',
            'amount'      => 'amount',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('withdraw_apply');
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $userId = $filters['user_id'] ?? '';
        if ($userId !== null && $userId !== '') {
            $query->where('user_id', InputValidator::intValue('user_id', $userId, 1));
        }
        $withdrawNo = $filters['withdraw_no'] ?? '';
        if (is_string($withdrawNo) && trim($withdrawNo) !== '') {
            $query->where('withdraw_no', trim($withdrawNo));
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
    public function detail(int $withdrawId): array
    {
        $row = $this->findOrFail($withdrawId);
        $data = $this->format($row);
        $transfers = [];
        foreach (Db::table('withdraw_transfer')->where('withdraw_id', $withdrawId)
            ->order('attempt', 'asc')->select()->toArray() as $t) {
            $transfers[] = [
                'transfer_id'    => (int) $t['transfer_id'],
                'channel'        => (string) $t['channel'],
                'transfer_no'    => (string) $t['transfer_no'],
                'amount_cents'   => InputValidator::centsFromDecimal((string) ($t['amount'] ?? '0.00')),
                'status'         => (string) $t['status'],
                'channel_tx_id'  => (string) ($t['channel_tx_id'] ?? '') !== '' ? (string) $t['channel_tx_id'] : null,
                'fail_reason'    => (string) ($t['fail_reason'] ?? '') !== '' ? (string) $t['fail_reason'] : null,
                'attempt'        => (int) $t['attempt'],
                'created_by'     => (int) ($t['created_by'] ?? 0) > 0 ? (int) $t['created_by'] : null,
                'created_at'     => TimeFormat::rfc3339((string) $t['created_at']),
                'updated_at'     => TimeFormat::rfc3339((string) $t['updated_at']),
            ];
        }
        $data['transfers'] = $transfers;

        return $data;
    }

    /**
     * 审核通过：pending_review → approved（敏感操作：confirm=true + 审计 + 二次确认由管理端完成）。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function approve(int $withdrawId, array $data, array $context): array
    {
        $row = $this->findOrFail($withdrawId);
        $this->requireConfirm($data);
        $note = InputValidator::optionalString($data, 'note', 255, true, '') ?? '';
        if ((string) $row['status'] !== 'pending_review') {
            throw new BusinessException(409, 40902, '当前状态不允许审核通过');
        }
        $now = date('Y-m-d H:i:s');
        $adminId = $this->adminIdOf($context);
        $affected = Db::table('withdraw_apply')
            ->where('withdraw_id', $withdrawId)
            ->where('status', 'pending_review')
            ->where('version', (int) $row['version'])
            ->update([
                'status'      => 'approved',
                'review_note' => $note,
                'reviewed_by' => $adminId,
                'reviewed_at' => $now,
                'version'     => (int) $row['version'] + 1,
                'updated_at'  => $now,
            ]);
        if ($affected === 0) {
            throw new BusinessException(409, 40902, '状态已变更，请刷新后重试');
        }
        $after = $this->detail($withdrawId);
        (new AuditService())->write(
            $adminId,
            'withdraw.approve',
            'withdraw_apply',
            (string) $withdrawId,
            ['status' => (string) $row['status']],
            ['status' => 'approved', 'note' => $note]
        );

        return $after;
    }

    /**
     * 审核驳回：pending_review → rejected（reason 必填）。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function reject(int $withdrawId, array $data, array $context): array
    {
        $row = $this->findOrFail($withdrawId);
        $this->requireConfirm($data);
        $reason = InputValidator::requireString($data, 'reason', 255);
        if ((string) $row['status'] !== 'pending_review') {
            throw new BusinessException(409, 40902, '当前状态不允许驳回');
        }
        $now = date('Y-m-d H:i:s');
        $adminId = $this->adminIdOf($context);
        $affected = Db::table('withdraw_apply')
            ->where('withdraw_id', $withdrawId)
            ->where('status', 'pending_review')
            ->where('version', (int) $row['version'])
            ->update([
                'status'      => 'rejected',
                'review_note' => $reason,
                'reviewed_by' => $adminId,
                'reviewed_at' => $now,
                'version'     => (int) $row['version'] + 1,
                'updated_at'  => $now,
            ]);
        if ($affected === 0) {
            throw new BusinessException(409, 40902, '状态已变更，请刷新后重试');
        }
        $after = $this->detail($withdrawId);
        (new AuditService())->write(
            $adminId,
            'withdraw.reject',
            'withdraw_apply',
            (string) $withdrawId,
            ['status' => (string) $row['status']],
            ['status' => 'rejected', 'reason' => $reason]
        );

        return $after;
    }

    /**
     * 打款：approved → paying → succeeded/failed；原子迁移 + 唯一 (withdraw_id, attempt) 防重复打款。
     * 渠道 mock 需显式开关；失败落 failed 与失败原因，不自动重试（需重新发起/人工处理）。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function pay(int $withdrawId, array $data, array $context): array
    {
        $row = $this->findOrFail($withdrawId);
        $this->requireConfirm($data);
        if (array_key_exists('expected_version', $data) && $data['expected_version'] !== null) {
            $expected = InputValidator::intValue('expected_version', $data['expected_version'], 1);
            if ($expected !== (int) $row['version']) {
                throw new BusinessException(409, 40902, '状态已变更，请刷新后重试');
            }
        }
        if ((string) $row['status'] !== 'approved') {
            throw new BusinessException(409, 40902, '仅已审核通过的提现可打款');
        }
        if (!$this->mockChannelEnabled()) {
            InputValidator::failField('channel', '打款渠道未启用（需显式开启 WITHDRAW_MOCK_CHANNEL=true）');
        }

        $adminId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        $transferId = 0;
        $transferNo = '';
        $attempt = 1;
        Db::startTrans();
        try {
            $affected = Db::table('withdraw_apply')
                ->where('withdraw_id', $withdrawId)
                ->where('status', 'approved')
                ->where('version', (int) $row['version'])
                ->update([
                    'status'     => 'paying',
                    'paid_by'    => $adminId,
                    'version'    => (int) $row['version'] + 1,
                    'updated_at' => $now,
                ]);
            if ($affected === 0) {
                throw new BusinessException(409, 40902, '状态已变更，请刷新后重试');
            }
            $attempt = ((int) Db::table('withdraw_transfer')->where('withdraw_id', $withdrawId)->max('attempt')) + 1;
            $transferNo = $this->generateNo((string) config('withdraw.transfer_no_prefix', 'WT'));
            $requestPayload = [
                'withdraw_no'      => (string) $row['withdraw_no'],
                'amount_cents'     => InputValidator::centsFromDecimal((string) $row['actual_amount']),
                'account_type'     => (string) $row['account_type'],
                'account_no'       => $this->maskAccount((string) $row['account_no']),
                'account_name'     => $this->maskName((string) $row['account_name']),
            ];
            $transferId = (int) Db::table('withdraw_transfer')->insertGetId([
                'withdraw_id'      => $withdrawId,
                'channel'          => 'mock',
                'transfer_no'      => $transferNo,
                'amount'           => (string) $row['actual_amount'],
                'status'           => 'processing',
                'channel_tx_id'    => '',
                'fail_reason'      => '',
                'attempt'          => $attempt,
                'request_payload'  => json_encode($requestPayload, JSON_UNESCAPED_UNICODE),
                'response_payload' => null,
                'created_by'       => $adminId,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $channelResult = [
            'success'       => false,
            'channel_tx_id' => '',
            'fail_reason'   => 'channel_error',
            'response'      => [],
        ];
        try {
            $channelResult = $this->channel->transfer([
                'withdraw_id'  => $withdrawId,
                'withdraw_no'  => (string) $row['withdraw_no'],
                'transfer_no'  => $transferNo,
                'amount_cents' => InputValidator::centsFromDecimal((string) $row['actual_amount']),
                'account_type' => (string) $row['account_type'],
                'account_no'   => (string) $row['account_no'],
                'account_name' => (string) $row['account_name'],
            ]);
        } catch (\Throwable $e) {
            $channelResult = [
                'success'       => false,
                'channel_tx_id' => '',
                'fail_reason'   => 'channel_exception',
                'response'      => ['error' => 'channel_exception'],
            ];
        }

        $success = (bool) ($channelResult['success'] ?? false);
        $failReason = $success ? '' : mb_substr((string) ($channelResult['fail_reason'] ?? 'channel_failed'), 0, 255);
        $channelTxId = (string) ($channelResult['channel_tx_id'] ?? '');
        $responsePayload = is_array($channelResult['response'] ?? null) ? $channelResult['response'] : [];
        $finishedAt = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            Db::table('withdraw_transfer')
                ->where('transfer_id', $transferId)
                ->where('status', 'processing')
                ->update([
                    'status'           => $success ? 'success' : 'failed',
                    'channel_tx_id'    => mb_substr($channelTxId, 0, 128),
                    'fail_reason'      => $failReason,
                    'response_payload' => json_encode($responsePayload, JSON_UNESCAPED_UNICODE),
                    'updated_at'       => $finishedAt,
                ]);
            $withdrawUpdate = [
                'status'     => $success ? 'succeeded' : 'failed',
                'fail_reason' => $failReason,
                'version'    => (int) $row['version'] + 2,
                'updated_at' => $finishedAt,
            ];
            if ($success) {
                $withdrawUpdate['paid_at'] = $finishedAt;
            }
            $affected = Db::table('withdraw_apply')
                ->where('withdraw_id', $withdrawId)
                ->where('status', 'paying')
                ->update($withdrawUpdate);
            if ($affected === 0) {
                throw new BusinessException(409, 40902, '打款状态已变更，请人工核对');
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $after = $this->detail($withdrawId);
        (new AuditService())->write(
            $adminId,
            'withdraw.pay',
            'withdraw_apply',
            (string) $withdrawId,
            ['status' => (string) $row['status'], 'transfer_no' => $transferNo],
            [
                'status'       => $success ? 'succeeded' : 'failed',
                'attempt'      => $attempt,
                'channel'      => 'mock',
                'channel_tx_id' => $channelTxId !== '' ? $channelTxId : null,
                'fail_reason'  => $failReason !== '' ? $failReason : null,
            ]
        );

        return $after;
    }

    /**
     * 可提现余额（整数分）= 有效创作者分润结算合计 - 处理中/已成功提现金额合计。
     */
    public function availableBalanceCents(int $userId): int
    {
        $rebateRows = Db::table('rebate_record')
            ->where('beneficiary_user_id', $userId)
            ->where('beneficiary_type', 'creator')
            ->where('direction', 'settle')
            ->where('status', 'active')
            ->field('rebate_amount')
            ->select()
            ->toArray();
        $total = 0;
        foreach ($rebateRows as $row) {
            $total += InputValidator::centsFromDecimal((string) ($row['rebate_amount'] ?? '0.00'));
        }

        $reservedRows = Db::table('withdraw_apply')
            ->where('user_id', $userId)
            ->whereIn('status', self::RESERVE_STATUSES)
            ->field('amount')
            ->select()
            ->toArray();
        $reserved = 0;
        foreach ($reservedRows as $row) {
            $reserved += InputValidator::centsFromDecimal((string) ($row['amount'] ?? '0.00'));
        }

        return max(0, $total - $reserved);
    }

    public function mockChannelEnabled(): bool
    {
        return (bool) config('withdraw.mock_channel', false);
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $withdrawId): array
    {
        $row = Db::table('withdraw_apply')->where('withdraw_id', $withdrawId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '提现申请不存在');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requireConfirm(array $data): void
    {
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'withdraw_id'         => (int) $row['withdraw_id'],
            'withdraw_no'         => (string) $row['withdraw_no'],
            'user_id'             => (int) $row['user_id'],
            'amount_cents'        => InputValidator::centsFromDecimal((string) ($row['amount'] ?? '0.00')),
            'fee_cents'           => InputValidator::centsFromDecimal((string) ($row['fee'] ?? '0.00')),
            'actual_amount_cents' => InputValidator::centsFromDecimal((string) ($row['actual_amount'] ?? '0.00')),
            'account_type'        => (string) ($row['account_type'] ?? 'wechat'),
            'account_no'          => $this->maskAccount((string) ($row['account_no'] ?? '')),
            'account_name'        => $this->maskName((string) ($row['account_name'] ?? '')),
            'status'              => (string) $row['status'],
            'review_note'         => (string) ($row['review_note'] ?? ''),
            'reviewed_by'         => (int) ($row['reviewed_by'] ?? 0) > 0 ? (int) $row['reviewed_by'] : null,
            'reviewed_at'         => isset($row['reviewed_at']) && $row['reviewed_at'] !== null ? TimeFormat::rfc3339((string) $row['reviewed_at']) : null,
            'paid_by'             => (int) ($row['paid_by'] ?? 0) > 0 ? (int) $row['paid_by'] : null,
            'paid_at'             => isset($row['paid_at']) && $row['paid_at'] !== null ? TimeFormat::rfc3339((string) $row['paid_at']) : null,
            'fail_reason'         => (string) ($row['fail_reason'] ?? ''),
            'version'             => (int) ($row['version'] ?? 1),
            'created_at'          => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'          => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function maskAccount(string $accountNo): string
    {
        $len = mb_strlen($accountNo);
        if ($len === 0) {
            return '';
        }
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        if ($len <= 7) {
            return mb_substr($accountNo, 0, 1) . str_repeat('*', $len - 2) . mb_substr($accountNo, -1);
        }

        return mb_substr($accountNo, 0, 3) . str_repeat('*', $len - 7) . mb_substr($accountNo, -4);
    }

    private function maskName(string $name): string
    {
        $len = mb_strlen($name);
        if ($len === 0) {
            return '';
        }
        if ($len === 1) {
            return '*';
        }

        return mb_substr($name, 0, 1) . str_repeat('*', $len - 1);
    }

    private function intSetting(string $key, int $default): int
    {
        $row = Db::table('setting')->where('key', $key)->find();
        if ($row === null) {
            return $default;
        }
        $value = trim((string) $row['value']);
        if (preg_match('/^-?\d+$/', $value) !== 1) {
            return $default;
        }

        return (int) $value;
    }

    private function generateNo(string $prefix): string
    {
        return $prefix . date('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry') || str_contains($message, '1062');
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}
