<?php
declare(strict_types=1);

/**
 * 阶段 3 · p3_withdraw 失败用例与主流程测试（提现/分润/对账）。
 * 覆盖：负金额/零金额/低于最低额/余额不足、幂等重复与冲突、越权与二次确认、
 *      非法状态跃迁、重复打款/并发版本冲突、打款 mock 开关与失败分支、
 *       分润整数分与幂等、退款冲正、日对账任务/差异重试/stat_daily 资金指标/审计。
 * 前置：cd server && php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p3_withdraw/failure_cases.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\middleware\AdminPermission;
use app\middleware\ApiRateLimit;
use app\service\FinanceReconcileService;
use app\service\RateLimitService;
use app\service\RbacService;
use app\service\RebateService;
use app\service\WithdrawService;
use app\support\AdminSeedData;
use app\support\ApiResponse;
use think\facade\Config;
use think\facade\Db;
use think\Request;

$passed = 0;
$failed = 0;

function p3Assert(bool $cond, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

function p3ExpectBusiness(callable $fn, int $http, int $code, string $name, string $field = ''): void
{
    try {
        $fn();
        p3Assert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) && isset($data['fields']) && is_array($data['fields']) ? $data['fields'] : [];
        $ok = $e->getHttpStatus() === $http && $e->getBizCode() === $code;
        if ($field !== '') {
            $ok = $ok && array_key_exists($field, $fields);
        }
        p3Assert(
            $ok,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, field={$field}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        p3Assert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$adminId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($adminId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$ctx = ['admin' => ['admin_id' => $adminId, 'permissions' => ['withdraw.approve', 'reconcile.manage']]];
$now = date('Y-m-d H:i:s');
$today = date('Y-m-d');
$withdrawService = new WithdrawService();
$rebateService = new RebateService();
$financeService = new FinanceReconcileService();

// 准备用户/创作者/资源/订单
$userId = (int) Db::table('user')->insertGetId([
    'nickname'   => 'p3_buyer_' . $suffix,
    'avatar'     => '',
    'status'     => 1,
    'created_at' => $now,
    'updated_at' => $now,
]);
$creatorId = (int) Db::table('user')->insertGetId([
    'nickname'   => 'p3_creator_' . $suffix,
    'avatar'     => '',
    'status'     => 1,
    'created_at' => $now,
    'updated_at' => $now,
]);
$resourceId = (int) Db::table('resource')->insertGetId([
    'type'           => 'document',
    'extra'          => json_encode(['creator_user_id' => $creatorId], JSON_UNESCAPED_UNICODE),
    'format'         => 'pdf',
    'title'          => 'p3_withdraw_resource_' . $suffix,
    'subtitle'       => '',
    'summary'        => '',
    'size_bytes'     => 0,
    'storage_kind'   => 'hosted',
    'storage_key'    => '',
    'storage_provider' => 'local',
    'bucket'         => '',
    'region'         => '',
    'checksum_sha256' => '',
    'preview_key'    => '',
    'metadata'       => null,
    'license_type'   => 'original',
    'license_status' => 'valid',
    'license_expire_at' => null,
    'source_type'    => 'admin',
    'source_ref'     => '',
    'version'        => 1,
    'version_of'     => null,
    'is_paid'        => 1,
    'price'          => '100.00',
    'access_mode'    => 'single_purchase',
    'status'         => 'published',
    'created_at'     => $now,
    'updated_at'     => $now,
]);

$makeOrder = function (string $amount, string $status = 'fulfilled', string $bizType = 'resource', int $bizId = 0) use ($userId, $suffix, $now, $resourceId): int {
    return (int) Db::table('order')->insertGetId([
        'order_no'   => 'P3' . strtoupper($suffix) . strtoupper(bin2hex(random_bytes(3))),
        'user_id'    => $userId,
        'biz_type'   => $bizType,
        'biz_id'     => $bizId > 0 ? $bizId : $resourceId,
        'amount'     => $amount,
        'status'     => $status,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
};

// 0. 权限种子与路由权限映射（越权来源）
$ref = new ReflectionClass(AdminPermission::class);
$permConst = $ref->getReflectionConstant('ROUTE_PERMISSIONS');
$routePermissions = $permConst === false ? [] : $permConst->getValue();
$permMap = [];
foreach ($routePermissions as [$method, $pattern, $permCode]) {
    $permMap[$method . ' ' . $pattern] = $permCode;
}
p3Assert(($permMap['POST #^adminapi/withdrawals/\d+/approve$#'] ?? '') === 'withdraw.approve', '权限映射：提现审核要求 withdraw.approve');
p3Assert(($permMap['POST #^adminapi/withdrawals/\d+/pay$#'] ?? '') === 'withdraw.approve', '权限映射：提现打款要求 withdraw.approve');
p3Assert(($permMap['POST #^adminapi/reconcile-diffs/\d+/retry$#'] ?? '') === 'reconcile.manage', '权限映射：对账差异重试要求 reconcile.manage');
p3Assert(in_array('withdraw.approve', AdminSeedData::permissionCodes(), true), '权限种子包含 withdraw.approve（默认仅超管角色拥有）');
$rbac = new RbacService();
$noPermCtx = ['admin' => ['admin_id' => $adminId, 'permissions' => ['order.view']], 'permissions' => ['order.view']];
p3Assert($rbac->hasPermission($noPermCtx, 'withdraw.approve') === false, '缺少 withdraw.approve 判定无权限（403/40301）');

try {
    // 1. 分润：200.00 元 = 20000 分，创作者 70% = 14000 分，平台余数 6000 分；整数分落 decimal(10,2)
    $orderId = $makeOrder('200.00');
    $settle = $rebateService->settleForOrder($orderId);
    p3Assert($settle['creator_cents'] === 14000 && $settle['platform_cents'] === 6000, '分润整数分拆分：创作者 14000 / 平台 6000');
    $rows = Db::table('rebate_record')->where('order_id', $orderId)->order('rebate_id', 'asc')->select()->toArray();
    p3Assert(count($rows) === 2, '分润明细落库 2 条（创作者+平台）');
    $creatorRow = null;
    foreach ($rows as $row) {
        if ((string) $row['beneficiary_type'] === 'creator') {
            $creatorRow = $row;
        }
    }
    p3Assert($creatorRow !== null && (string) $creatorRow['rebate_amount'] === '140.00', '创作者分润 decimal(10,2)=140.00');
    $again = $rebateService->settleForOrder($orderId);
    p3Assert($again['settled'] === 0, '分润重复结算幂等不新增明细');
    p3Assert((int) Db::table('rebate_record')->where('order_id', $orderId)->count() === 2, '分润明细总数不变');

    // 1b. 非整除金额余数归平台：99.99 元 = 9999 分，创作者 floor(9999*7000/10000)=6999，平台 3000
    $oddOrderId = $makeOrder('99.99');
    $odd = $rebateService->settleForOrder($oddOrderId);
    p3Assert($odd['creator_cents'] === 6999 && $odd['platform_cents'] === 3000, '分润余数归平台且总额守恒（6999+3000=9999）');

    // 1c. 退款冲正：原结算置 reversed + reversal 行，重复冲正幂等
    $reverse = $rebateService->reverseForOrder($oddOrderId, 'refund');
    p3Assert($reverse['reversed'] === 2, '退款冲正 2 条结算（创作者+平台）');
    $oddRows = Db::table('rebate_record')->where('order_id', $oddOrderId)->select()->toArray();
    $reversalCount = 0;
    foreach ($oddRows as $row) {
        if ((string) $row['direction'] === 'reversal') {
            $reversalCount++;
        }
    }
    p3Assert($reversalCount === 2, '退款冲正写 reversal 行 2 条');
    p3Assert((int) Db::table('rebate_record')->where('order_id', $oddOrderId)->where('direction', 'settle')->where('status', 'active')->count() === 0, '冲正后无 active 结算');
    $reverseAgain = $rebateService->reverseForOrder($oddOrderId, 'refund');
    p3Assert($reverseAgain['reversed'] === 0, '重复冲正幂等不重复写记录');

    // 2. 提现申请：负金额/零金额/低于最低额/余额不足（422/40001 + data.fields）
    p3ExpectBusiness(
        fn () => $withdrawService->apply($creatorId, ['amount_cents' => -100, 'account_type' => 'wechat', 'account_no' => 'wx_p3_' . $suffix, 'account_name' => '张三']),
        422,
        40001,
        '负金额提现被拒绝（422/40001）',
        'amount_cents'
    );
    p3ExpectBusiness(
        fn () => $withdrawService->apply($creatorId, ['amount_cents' => 0, 'account_type' => 'wechat', 'account_no' => 'wx_p3_' . $suffix, 'account_name' => '张三']),
        422,
        40001,
        '零金额提现被拒绝（422/40001）',
        'amount_cents'
    );
    p3ExpectBusiness(
        fn () => $withdrawService->apply($creatorId, ['amount_cents' => 100, 'account_type' => 'wechat', 'account_no' => 'wx_p3_' . $suffix, 'account_name' => '张三']),
        422,
        40001,
        '低于最低提现额被拒绝（422/40001）',
        'amount_cents'
    );
    p3ExpectBusiness(
        fn () => $withdrawService->apply($creatorId, ['amount_cents' => 99999999, 'account_type' => 'wechat', 'account_no' => 'wx_p3_' . $suffix, 'account_name' => '张三']),
        422,
        40001,
        '超过可提现余额被拒绝（422/40001）',
        'amount_cents'
    );

    // 3. 正常申请 + 幂等 + 冲突 + 余额占用
    $idemKey = 'p3-idem-' . $suffix;
    $w1 = $withdrawService->apply($creatorId, ['amount_cents' => 10000, 'account_type' => 'wechat', 'account_no' => '6222001234567890', 'account_name' => '张三'], $idemKey);
    p3Assert(($w1['status'] ?? '') === 'pending_review' && $w1['amount_cents'] === 10000 && $w1['fee_cents'] === 500 && $w1['actual_amount_cents'] === 9500, '提现申请成功：手续费 5%、实际 9500 分');
    p3Assert(($w1['account_no'] ?? '') === '622*********7890', '提现账号掩码输出，不返回明文');
    $w1Again = $withdrawService->apply($creatorId, ['amount_cents' => 10000, 'account_type' => 'wechat', 'account_no' => '6222001234567890', 'account_name' => '张三'], $idemKey);
    p3Assert((int) $w1Again['withdraw_id'] === (int) $w1['withdraw_id'], '相同 Idempotency-Key + 相同请求体幂等返回同一申请');
    p3ExpectBusiness(
        fn () => $withdrawService->apply($creatorId, ['amount_cents' => 5000, 'account_type' => 'wechat', 'account_no' => '6222001234567890', 'account_name' => '张三'], $idemKey),
        409,
        40901,
        '相同 Idempotency-Key 不同请求体冲突（409/40901）'
    );
    p3Assert($withdrawService->availableBalanceCents($creatorId) === 4000, '申请后余额被占用，可提现余额=14000-10000=4000 分');

    // 4. 审核：二次确认、越权、非法状态跃迁
    p3ExpectBusiness(fn () => $withdrawService->approve((int) $w1['withdraw_id'], [], $ctx), 422, 40001, '审核缺少 confirm=true 被拒绝', 'confirm');
    p3ExpectBusiness(fn () => $withdrawService->reject((int) $w1['withdraw_id'], ['confirm' => true], $ctx), 422, 40001, '驳回缺少 reason 被拒绝', 'reason');
    p3ExpectBusiness(fn () => $withdrawService->pay((int) $w1['withdraw_id'], ['confirm' => true], $ctx), 409, 40902, '未审核通过直接打款被拒绝（非法状态跃迁 409/40902）');
    $approved = $withdrawService->approve((int) $w1['withdraw_id'], ['confirm' => true, 'note' => 'ok'], $ctx);
    p3Assert(($approved['status'] ?? '') === 'approved' && $approved['version'] === 2, '审核通过：pending_review → approved，version+1');
    p3ExpectBusiness(fn () => $withdrawService->approve((int) $w1['withdraw_id'], ['confirm' => true], $ctx), 409, 40902, '重复审核被拒绝（409/40902）');
    p3ExpectBusiness(fn () => $withdrawService->reject((int) $w1['withdraw_id'], ['confirm' => true, 'reason' => 'x'], $ctx), 409, 40902, '已通过后驳回被拒绝（409/40902）');
    $auditApprove = (int) Db::table('audit_log')->where('action', 'withdraw.approve')->where('object_id', (string) $w1['withdraw_id'])->count();
    p3Assert($auditApprove >= 1, '审核通过写审计 withdraw.approve');

    // 5. 打款：显式 mock 开关、失败分支、重复打款/并发版本保护
    $oldWithdrawConfig = (array) config('withdraw');
    Config::set(array_merge($oldWithdrawConfig, ['mock_channel' => false]), 'withdraw');
    p3ExpectBusiness(fn () => $withdrawService->pay((int) $w1['withdraw_id'], ['confirm' => true], $ctx), 422, 40001, 'mock 开关关闭时打款被拒绝（显式开关）', 'channel');

    Config::set(array_merge($oldWithdrawConfig, ['mock_channel' => true]), 'withdraw');
    p3ExpectBusiness(
        fn () => $withdrawService->pay((int) $w1['withdraw_id'], ['confirm' => true, 'expected_version' => 999], $ctx),
        409,
        40902,
        '并发版本冲突（expected_version 不一致）打款被拒绝（409/40902）'
    );
    $paid = $withdrawService->pay((int) $w1['withdraw_id'], ['confirm' => true, 'expected_version' => 2], $ctx);
    p3Assert(($paid['status'] ?? '') === 'succeeded' && count($paid['transfers'] ?? []) === 1, '打款成功：approved → paying → succeeded，生成 1 条打款流水');
    $transfer = $paid['transfers'][0] ?? [];
    p3Assert(($transfer['status'] ?? '') === 'success' && ($transfer['channel'] ?? '') === 'mock', '打款流水成功且渠道为 mock');
    p3ExpectBusiness(fn () => $withdrawService->pay((int) $w1['withdraw_id'], ['confirm' => true], $ctx), 409, 40902, '重复打款被拒绝（防重复打款 409/40902）');
    p3Assert((int) Db::table('withdraw_transfer')->where('withdraw_id', (int) $w1['withdraw_id'])->count() === 1, '重复打款不产生第二条流水');
    p3Assert((int) Db::table('audit_log')->where('action', 'withdraw.pay')->where('object_id', (string) $w1['withdraw_id'])->count() >= 1, '打款写审计 withdraw.pay');

    // 6. 打款失败分支（mock 账号含 FAIL）+ 审核驳回分支
    $order2 = $makeOrder('50.00');
    $rebateService->settleForOrder($order2);
    $w2 = $withdrawService->apply($creatorId, ['amount_cents' => 3100, 'account_type' => 'bank', 'account_no' => '6222FAIL0001', 'account_name' => '李四'], 'p3-fail-' . $suffix);
    $withdrawService->approve((int) $w2['withdraw_id'], ['confirm' => true], $ctx);
    $failedPay = $withdrawService->pay((int) $w2['withdraw_id'], ['confirm' => true], $ctx);
    p3Assert(($failedPay['status'] ?? '') === 'failed' && ($failedPay['fail_reason'] ?? '') === 'mock_channel_rejected', '打款失败：paying → failed 并记录失败原因');
    p3ExpectBusiness(fn () => $withdrawService->pay((int) $w2['withdraw_id'], ['confirm' => true], $ctx), 409, 40902, '失败终态不可重复打款（409/40902）');

    $order3 = $makeOrder('20.00');
    $rebateService->settleForOrder($order3);
    $w3 = $withdrawService->apply($creatorId, ['amount_cents' => 1000, 'account_type' => 'wechat', 'account_no' => 'wx_p3_reject_' . $suffix, 'account_name' => '王五'], 'p3-reject-' . $suffix);
    $rejected = $withdrawService->reject((int) $w3['withdraw_id'], ['confirm' => true, 'reason' => '信息不完整'], $ctx);
    p3Assert(($rejected['status'] ?? '') === 'rejected', '审核驳回：pending_review → rejected');
    p3Assert($withdrawService->availableBalanceCents($creatorId) === 8900, '驳回后释放占用额度（14000-10000+3500+1400=8900 分）');

    // 7. 日对账任务：记录 reconcile_task + stat_daily 资金指标；差异重试
    $task = $financeService->runDaily($today, 'wechat', $adminId);
    p3Assert(($task['status'] ?? '') === 'success' && (int) $task['task_id'] > 0, '日对账任务运行成功并记录 reconcile_task');
    $taskRow = Db::table('reconcile_task')->where('task_id', (int) $task['task_id'])->find();
    p3Assert($taskRow !== null && (string) $taskRow['status'] === 'success', 'reconcile_task 落库状态 success');
    $metricCount = (int) Db::table('stat_daily')->where('stat_date', $today)
        ->whereIn('metric', ['rebate_settle_amount_cents', 'rebate_reversal_amount_cents', 'withdraw_succeeded_amount_cents', 'withdraw_succeeded_count', 'withdraw_pending_count'])
        ->count();
    p3Assert($metricCount === 5, '资金类日指标写入既有 stat_daily（5 项）');
    $taskAgain = $financeService->runDaily($today, 'wechat', $adminId);
    p3Assert((int) $taskAgain['attempt'] === (int) $task['attempt'] + 1, '同日重跑对账 attempt 递增（不覆盖历史任务）');
    p3ExpectBusiness(fn () => $financeService->runDaily($today, 'alipay', $adminId), 422, 40002, '支付宝日对账当前未支持（422/40002，待决 P3-03）', 'provider');
    p3ExpectBusiness(fn () => $financeService->runDaily('2026/01/01', 'wechat', $adminId), 422, 40001, '对账日期非法返回 422/40001', 'biz_date');

    // 差异重试：构造 pending 差异
    $diffId = (int) Db::table('pay_reconcile_diff')->insertGetId([
        'provider'                => 'wechat',
        'biz_date'                => $today,
        'diff_type'               => 'missing_provider',
        'status'                  => 'pending',
        'order_id'                => $orderId,
        'order_no'                => (string) Db::table('order')->where('order_id', $orderId)->value('order_no'),
        'local_transaction_id'    => 'P3TX' . $suffix,
        'provider_transaction_id' => '',
        'local_amount'            => '200.00',
        'provider_amount'         => null,
        'local_status'            => 'fulfilled',
        'provider_status'         => '',
        'note'                    => 'p3 test diff',
        'resolution_note'         => '',
        'resolved_by'             => 0,
        'resolved_at'             => null,
        'created_at'              => $now,
        'updated_at'              => $now,
    ]);
    p3ExpectBusiness(fn () => $financeService->retryDiff($diffId, [], $ctx), 422, 40001, '差异重试缺少 confirm=true 被拒绝', 'confirm');
    $retry = $financeService->retryDiff($diffId, ['confirm' => true], $ctx);
    p3Assert(($retry['attempt'] ?? 0) === 1 && ($retry['retry_count'] ?? 0) === 1, 'pending 差异重试成功并记录 retry_count=1');
    p3Assert((int) Db::table('reconcile_diff_retry')->where('diff_id', $diffId)->where('status', 'success')->count() === 1, 'reconcile_diff_retry 落库 success');
    p3Assert((int) Db::table('audit_log')->where('action', 'reconcile.retry')->where('object_id', (string) $diffId)->count() >= 1, '差异重试写审计 reconcile.retry');
    Db::table('pay_reconcile_diff')->where('diff_id', $diffId)->update(['status' => 'resolved', 'updated_at' => $now]);
    p3ExpectBusiness(fn () => $financeService->retryDiff($diffId, ['confirm' => true], $ctx), 409, 40902, '非 pending 差异重试被拒绝（409/40902）');

    // 清理本测试新增差异，避免污染对账列表
    Db::table('reconcile_diff_retry')->where('diff_id', $diffId)->delete();
    Db::table('pay_reconcile_diff')->where('diff_id', $diffId)->delete();

    // 8. C 端提现限流（P1-1）：withdrawal 作用域 + 中间件 429/42901 响应结构
    $fakeStore = new class {
        private array $data = [];
        public function get(string $key): mixed { return $this->data[$key] ?? null; }
        public function set(string $key, mixed $value, int $ttl = 0): void { $this->data[$key] = $value; }
    };
    $withdrawLimiter = new RateLimitService($fakeStore, [
        'enabled' => true,
        'scopes'  => ['withdrawal' => ['max' => 2, 'window' => 60]],
    ]);
    $wHit1 = $withdrawLimiter->hit('withdrawal', '203.0.113.30', 1001);
    $wHit2 = $withdrawLimiter->hit('withdrawal', '203.0.113.30', 1001);
    $wHit3 = $withdrawLimiter->hit('withdrawal', '203.0.113.30', 1001);
    p3Assert(
        $wHit1['allowed'] === true && $wHit2['allowed'] === true
        && $wHit3['allowed'] === false && $wHit3['retry_after'] > 0,
        '限流：withdrawal 作用域按 IP+用户计数，超限 blocked（429/42901）'
    );
    p3Assert(
        ($withdrawLimiter->headers($wHit1)['X-RateLimit-Limit'] ?? '') === '2',
        '限流：withdrawal 作用域输出 X-RateLimit-Limit 响应头'
    );

    $oldRateConfig = (array) config('rate_limit');
    try {
        Config::set(array_merge($oldRateConfig, [
            'enabled' => true,
            'scopes'  => array_merge((array) ($oldRateConfig['scopes'] ?? []), [
                'withdrawal' => ['max' => 1, 'window' => 60],
            ]),
        ]), 'rate_limit');
        $probeIp = '203.0.113.' . random_int(1, 254);
        $makeWithdrawalRequest = static function () use ($probeIp): Request {
            return Request::create(
                '/api/withdrawals',
                'POST',
                [],
                [],
                [],
                ['REMOTE_ADDR' => $probeIp, 'PATH_INFO' => '/api/withdrawals']
            );
        };
        $middleware = new ApiRateLimit();
        $next = static fn (Request $request) => ApiResponse::success(['ok' => true]);
        $first = $middleware->handle($makeWithdrawalRequest(), $next);
        $second = $middleware->handle($makeWithdrawalRequest(), $next);
        $secondBody = json_decode((string) $second->getContent(), true);
        $secondHeaders = [];
        foreach ($second->getHeader() as $headerName => $headerValue) {
            $secondHeaders[strtolower((string) $headerName)] = $headerValue;
        }
        p3Assert(
            $first->getCode() === 200 && $second->getCode() === 429,
            '限流中间件：POST /api/withdrawals 首次放行，超限返回 HTTP 429'
        );
        p3Assert(
            is_array($secondBody) && ($secondBody['code'] ?? 0) === 42901
            && ($secondBody['message'] ?? '') === '请求过于频繁'
            && array_key_exists('data', $secondBody) && $secondBody['data'] === null
            && is_string($secondBody['request_id'] ?? null)
            && str_starts_with((string) $secondBody['request_id'], 'req_'),
            '429 响应结构：统一信封 code=42901/message/data=null/request_id'
        );
        p3Assert(
            ($secondHeaders['retry-after'] ?? '') !== ''
            && ($secondHeaders['x-ratelimit-limit'] ?? '') === '1'
            && ($secondHeaders['x-ratelimit-remaining'] ?? '') === '0'
            && ($secondHeaders['x-ratelimit-reset'] ?? '') !== '',
            '429 响应头：Retry-After + X-RateLimit-Limit/Remaining/Reset'
        );
    } finally {
        Config::set($oldRateConfig, 'rate_limit');
    }
} catch (Throwable $e) {
    p3Assert(false, '测试执行异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

echo "\np3_withdraw 失败用例与主流程测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
