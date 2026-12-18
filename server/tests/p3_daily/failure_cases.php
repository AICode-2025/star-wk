<?php
declare(strict_types=1);

/**
 * 阶段 3 · p3_daily 失败用例与日报口径测试（ReportService + 数据库）
 * 覆盖：越权 report.view、非法日期 422/40001、默认昨日 Asia/Shanghai、空数据零值、
 *       stat_daily 优先覆盖（业务/资金）、实时补算（订单收入/分润/提现/对账）、
 *       日报 CSV 导出（BOM/文件名/四列/上限/非 Envelope 元数据）与 report.daily_export 审计。
 * 前置：cd server && php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p3_daily/failure_cases.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\middleware\AdminPermission;
use app\service\RbacService;
use app\service\ReportService;
use app\support\AdminSeedData;
use think\facade\Db;

$passed = 0;
$failed = 0;

function p3dAssert(bool $cond, string $name, string $detail = ''): void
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

function p3dExpectField(callable $fn, int $http, int $code, string $field, string $name): void
{
    try {
        $fn();
        p3dAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) && isset($data['fields']) && is_array($data['fields'])
            ? $data['fields']
            : [];
        $ok = $e->getHttpStatus() === $http
            && $e->getBizCode() === $code
            && array_key_exists($field, $fields);
        p3dAssert(
            $ok,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, field={$field}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        p3dAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$service = new ReportService();
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$ctx = ['admin' => ['admin_id' => $actorId, 'permissions' => ['report.view']]];

$statDate1 = '2032-04-05';
$statDate2 = '2032-04-06';
$createdUserId = 0;
$createdOrderIds = [];
$createdPaymentIds = [];
$createdRebateIds = [];
$createdWithdrawIds = [];
$createdTaskIds = [];
$createdDiffIds = [];
$auditBefore = (int) Db::table('audit_log')->order('audit_id', 'desc')->value('audit_id');

try {
    // 0. 越权与权限映射：日报复用 report.view
    $ref = new ReflectionClass(AdminPermission::class);
    $permConst = $ref->getReflectionConstant('ROUTE_PERMISSIONS');
    $routePermissions = $permConst === false ? [] : $permConst->getValue();
    $permMap = [];
    foreach ($routePermissions as [$method, $pattern, $permCode]) {
        $permMap[$method . ' ' . $pattern] = $permCode;
    }
    p3dAssert(
        ($permMap['GET #^adminapi/reports/daily$#'] ?? '') === 'report.view'
        && ($permMap['GET #^adminapi/reports/daily/export$#'] ?? '') === 'report.view',
        '权限映射：日报与日报导出均要求 report.view'
    );
    p3dAssert(in_array('report.view', AdminSeedData::permissionCodes(), true), '权限种子包含 report.view');
    $rbac = new RbacService();
    $noReportCtx = ['admin' => ['admin_id' => $actorId, 'permissions' => ['order.view']], 'permissions' => ['order.view']];
    $reportCtx = ['admin' => ['admin_id' => $actorId, 'permissions' => ['report.view']], 'permissions' => ['report.view']];
    p3dAssert(
        $rbac->hasPermission($noReportCtx, 'report.view') === false
        && $rbac->hasPermission($reportCtx, 'report.view') === true,
        '缺少 report.view 判定无权限（403/40301），具备时可访问'
    );

    // 1. 非法日期失败用例（日报与导出）
    p3dExpectField(
        fn () => $service->dailyReport('2026/01/01'),
        422,
        40001,
        'date',
        'date 非法格式返回 422/40001'
    );
    p3dExpectField(
        fn () => $service->dailyReport('2026-02-30'),
        422,
        40001,
        'date',
        'date 非法日期返回 422/40001'
    );
    p3dExpectField(
        fn () => $service->dailyExport('bad-date', $ctx),
        422,
        40001,
        'date',
        '日报导出非法日期返回 422/40001'
    );

    // 2. 默认昨日（Asia/Shanghai）+ 结构完整
    $defaultReport = $service->dailyReport();
    $expectedYesterday = (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))
        ->modify('-1 day')->format('Y-m-d');
    p3dAssert(
        $defaultReport['report_date'] === $expectedYesterday
        && $defaultReport['timezone'] === 'Asia/Shanghai'
        && is_string($defaultReport['generated_at'])
        && $defaultReport['generated_at'] !== '',
        'date 省略默认昨日，时区固定 Asia/Shanghai 且返回 generated_at',
        (string) $defaultReport['report_date']
    );
    $requiredTop = ['report_date', 'timezone', 'generated_at', 'business', 'finance', 'reconcile', 'copyright', 'ops'];
    $missingTop = [];
    foreach ($requiredTop as $key) {
        if (!array_key_exists($key, $defaultReport)) {
            $missingTop[] = $key;
        }
    }
    p3dAssert($missingTop === [], '日报顶层字段齐全', implode(',', $missingTop));
    p3dAssert(
        is_int($defaultReport['business']['orders_paid_amount_cents'])
        && is_int($defaultReport['finance']['rebate_settle_amount_cents'])
        && is_int($defaultReport['reconcile']['tasks_total'])
        && is_int($defaultReport['copyright']['requests_open'])
        && $defaultReport['ops']['slow_query_count'] === null
        && $defaultReport['ops']['alerts'] === 0,
        '金额字段为整数分，ops.slow_query_count=null、alerts=0'
    );

    // 3. 空数据：零值结构
    $empty = $service->dailyReport('1970-01-01');
    $emptyOk = $empty['timezone'] === 'Asia/Shanghai'
        && $empty['business']['resources_created'] === 0
        && $empty['business']['orders_paid_count'] === 0
        && $empty['business']['orders_paid_amount_cents'] === 0
        && $empty['business']['users_new'] === 0
        && $empty['reconcile']['tasks_total'] === 0
        && $empty['reconcile']['diffs_created'] === 0;
    p3dAssert($emptyOk, '空日期日报返回零值结构且无 500');

    // 4. stat_daily 优先覆盖：业务与资金指标
    $now = date('Y-m-d H:i:s');
    foreach ([
        ['stat_date' => $statDate1, 'metric' => 'orders_paid_amount_cents', 'value' => 9876],
        ['stat_date' => $statDate1, 'metric' => 'users_new', 'value' => 5],
        ['stat_date' => $statDate1, 'metric' => 'rebate_settle_amount_cents', 'value' => 12345],
        ['stat_date' => $statDate1, 'metric' => 'withdraw_pending_count', 'value' => 3],
    ] as $row) {
        Db::table('stat_daily')
            ->where('stat_date', $row['stat_date'])
            ->where('metric', $row['metric'])
            ->where('dimension', '')
            ->where('dimension_key', '')
            ->delete();
        Db::table('stat_daily')->insert([
            'stat_date'     => $row['stat_date'],
            'metric'        => $row['metric'],
            'dimension'     => '',
            'dimension_key' => '',
            'value'         => $row['value'],
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
    }
    $statReport = $service->dailyReport($statDate1);
    p3dAssert(
        $statReport['business']['orders_paid_amount_cents'] === 9876
        && $statReport['business']['users_new'] === 5
        && $statReport['finance']['rebate_settle_amount_cents'] === 12345
        && $statReport['finance']['withdraw_pending_count'] === 3,
        'stat_daily 存在汇总值时优先使用（业务 + 资金指标）'
    );

    // 5. 缺失 stat_daily 时实时补算：分润/提现/对账/订单收入
    $pendingBefore = (int) Db::table('withdraw_apply')
        ->whereIn('status', ['pending_review', 'approved', 'paying'])
        ->count();

    $createdUserId = (int) Db::table('user')->insertGetId([
        'nickname'   => 'p3d-user-' . $suffix,
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $statDate2 . ' 09:00:00',
        'updated_at' => $statDate2 . ' 09:00:00',
    ]);
    $orderId = (int) Db::table('order')->insertGetId([
        'order_no'   => 'P3D' . strtoupper($suffix) . strtoupper(bin2hex(random_bytes(3))),
        'user_id'    => $createdUserId,
        'biz_type'   => 'resource',
        'biz_id'     => 1,
        'amount'     => '12.34',
        'status'     => 'fulfilled',
        'created_at' => $statDate2 . ' 10:00:00',
        'updated_at' => $statDate2 . ' 10:00:00',
    ]);
    $createdOrderIds[] = $orderId;
    $paymentId = (int) Db::table('payment_record')->insertGetId([
        'order_id'       => $orderId,
        'provider'       => 'wechat',
        'transaction_id' => 'p3d-wx-' . $suffix . '-' . bin2hex(random_bytes(3)),
        'amount'         => '12.34',
        'status'         => 'success',
        'paid_at'        => $statDate2 . ' 10:00:00',
        'created_at'     => $statDate2 . ' 10:00:00',
        'updated_at'     => $statDate2 . ' 10:00:00',
    ]);
    $createdPaymentIds[] = $paymentId;

    $rebateSettleId = (int) Db::table('rebate_record')->insertGetId([
        'order_id'        => $orderId,
        'order_no'        => 'P3D' . strtoupper($suffix),
        'biz_type'        => 'resource',
        'beneficiary_type' => 'creator',
        'base_amount'     => '100.00',
        'rate_bps'        => 7000,
        'rebate_amount'   => '70.00',
        'direction'       => 'settle',
        'status'          => 'active',
        'settled_at'      => $statDate2 . ' 11:00:00',
        'created_at'      => $statDate2 . ' 11:00:00',
        'updated_at'      => $statDate2 . ' 11:00:00',
    ]);
    $createdRebateIds[] = $rebateSettleId;
    $rebateReversalId = (int) Db::table('rebate_record')->insertGetId([
        'order_id'        => $orderId,
        'order_no'        => 'P3D' . strtoupper($suffix),
        'biz_type'        => 'resource',
        'beneficiary_type' => 'creator',
        'base_amount'     => '10.00',
        'rate_bps'        => 7000,
        'rebate_amount'   => '10.00',
        'direction'       => 'reversal',
        'status'          => 'active',
        'created_at'      => $statDate2 . ' 12:00:00',
        'updated_at'      => $statDate2 . ' 12:00:00',
    ]);
    $createdRebateIds[] = $rebateReversalId;

    $withdrawSucceededId = (int) Db::table('withdraw_apply')->insertGetId([
        'withdraw_no'   => 'P3DW' . strtoupper($suffix) . '1',
        'user_id'       => $createdUserId,
        'amount'        => '60.00',
        'fee'           => '3.00',
        'actual_amount' => '50.00',
        'account_type'  => 'wechat',
        'account_no'    => 'wx_p3d_' . $suffix,
        'account_name'  => '测试用户',
        'status'        => 'succeeded',
        'paid_at'       => $statDate2 . ' 13:00:00',
        'created_at'    => $statDate2 . ' 13:00:00',
        'updated_at'    => $statDate2 . ' 13:00:00',
    ]);
    $createdWithdrawIds[] = $withdrawSucceededId;
    $withdrawPendingId = (int) Db::table('withdraw_apply')->insertGetId([
        'withdraw_no'   => 'P3DW' . strtoupper($suffix) . '2',
        'user_id'       => $createdUserId,
        'amount'        => '30.00',
        'fee'           => '1.50',
        'actual_amount' => '28.50',
        'account_type'  => 'wechat',
        'account_no'    => 'wx_p3d_' . $suffix,
        'account_name'  => '测试用户',
        'status'        => 'pending_review',
        'created_at'    => $statDate2 . ' 14:00:00',
        'updated_at'    => $statDate2 . ' 14:00:00',
    ]);
    $createdWithdrawIds[] = $withdrawPendingId;

    $taskOkId = (int) Db::table('reconcile_task')->insertGetId([
        'provider'   => 'wechat',
        'biz_date'   => $statDate2,
        'attempt'    => 1,
        'status'     => 'success',
        'created_at' => $statDate2 . ' 15:00:00',
        'updated_at' => $statDate2 . ' 15:00:00',
    ]);
    $createdTaskIds[] = $taskOkId;
    $taskFailId = (int) Db::table('reconcile_task')->insertGetId([
        'provider'   => 'wechat',
        'biz_date'   => $statDate2,
        'attempt'    => 2,
        'status'     => 'failed',
        'created_at' => $statDate2 . ' 15:10:00',
        'updated_at' => $statDate2 . ' 15:10:00',
    ]);
    $createdTaskIds[] = $taskFailId;

    $diffPendingId = (int) Db::table('pay_reconcile_diff')->insertGetId([
        'provider'                => 'wechat',
        'biz_date'                => $statDate2,
        'diff_type'               => 'missing_local',
        'status'                  => 'pending',
        'order_no'                => 'P3DD' . strtoupper($suffix) . '1',
        'provider_transaction_id' => 'p3d-diff-' . $suffix . '-1',
        'created_at'              => $statDate2 . ' 16:00:00',
        'updated_at'              => $statDate2 . ' 16:00:00',
    ]);
    $createdDiffIds[] = $diffPendingId;
    $diffResolvedId = (int) Db::table('pay_reconcile_diff')->insertGetId([
        'provider'                => 'wechat',
        'biz_date'                => $statDate2,
        'diff_type'               => 'amount_mismatch',
        'status'                  => 'resolved',
        'order_no'                => 'P3DD' . strtoupper($suffix) . '2',
        'provider_transaction_id' => 'p3d-diff-' . $suffix . '-2',
        'created_at'              => $statDate2 . ' 16:05:00',
        'updated_at'              => $statDate2 . ' 16:05:00',
    ]);
    $createdDiffIds[] = $diffResolvedId;

    $realtime = $service->dailyReport($statDate2);
    p3dAssert(
        $realtime['business']['orders_paid_count'] === 1
        && $realtime['business']['orders_paid_amount_cents'] === 1234
        && $realtime['business']['users_new'] === 1,
        '缺失 stat_daily 时实时补算订单已支付笔数/金额（整数分）与新增用户'
    );
    p3dAssert(
        $realtime['finance']['rebate_settle_amount_cents'] === 7000
        && $realtime['finance']['rebate_reversal_amount_cents'] === 1000
        && $realtime['finance']['withdraw_succeeded_amount_cents'] === 5000
        && $realtime['finance']['withdraw_succeeded_count'] === 1
        && $realtime['finance']['withdraw_pending_count'] === $pendingBefore + 1,
        '缺失 stat_daily 时实时补算分润结算/冲正、提现成功金额/笔数与待处理提现数'
    );
    p3dAssert(
        $realtime['reconcile']['tasks_total'] === 2
        && $realtime['reconcile']['tasks_failed'] === 1
        && $realtime['reconcile']['diffs_pending'] === 1
        && $realtime['reconcile']['diffs_created'] === 2,
        '对账指标按 biz_date 统计任务总数/失败数/差异待处理/差异数'
    );
    p3dAssert(
        is_int($realtime['copyright']['requests_open'])
        && is_int($realtime['copyright']['requests_overdue_48h'])
        && is_int($realtime['copyright']['temp_takedown_count'])
        && is_int($realtime['copyright']['confirmed_count']),
        '版权投诉指标齐全（表未迁移时安全降级为 0）'
    );

    // 6. 日报 CSV 导出：BOM/表头/文件名/非 Envelope 元数据 + report.daily_export 审计
    $exported = $service->dailyExport($statDate2, $ctx);
    p3dAssert(
        $exported['filename'] === "daily_report_{$statDate2}.csv"
        && $exported['content_type'] === 'text/csv; charset=utf-8'
        && str_starts_with($exported['content'], "\xEF\xBB\xBF")
        && str_contains($exported['content'], 'report_date,section,metric,value'),
        '日报 CSV 含 UTF-8 BOM、固定表头与 daily_report_<date>.csv 文件名'
    );
    p3dAssert(
        $exported['row_count'] >= 24
        && str_contains($exported['content'], $statDate2)
        && str_contains($exported['content'], 'orders_paid_amount_cents')
        && str_contains($exported['content'], 'withdraw_pending_count')
        && str_contains($exported['content'], 'slow_query_count'),
        '日报 CSV 输出五分组指标行（含资金/对账/版权/运维指标）'
    );
    $audit = Db::table('audit_log')
        ->where('action', 'report.daily_export')
        ->where('object_type', 'report')
        ->where('object_id', 'daily')
        ->order('audit_id', 'desc')
        ->find();
    p3dAssert(
        $audit !== null
        && (int) $audit['actor_id'] === $actorId
        && str_contains((string) $audit['after_value'], '"report_date":"' . $statDate2 . '"'),
        '导出成功写审计 report.daily_export（object_type=report，object_id=daily）'
    );
    $auditAfterValid = (int) Db::table('audit_log')->order('audit_id', 'desc')->value('audit_id');
    try {
        $service->dailyExport('2026-13-40', $ctx);
        p3dAssert(false, '非法日期导出不写审计', '未抛出异常');
    } catch (BusinessException $e) {
        $auditAfterInvalid = (int) Db::table('audit_log')->order('audit_id', 'desc')->value('audit_id');
        p3dAssert(
            $e->getHttpStatus() === 422
            && $e->getBizCode() === 40001
            && $auditAfterInvalid === $auditAfterValid,
            '非法日期导出返回 422/40001 且不写审计'
        );
    }
} finally {
    if ($createdPaymentIds !== []) {
        Db::table('payment_record')->whereIn('payment_id', $createdPaymentIds)->delete();
    }
    if ($createdRebateIds !== []) {
        Db::table('rebate_record')->whereIn('rebate_id', $createdRebateIds)->delete();
    }
    if ($createdWithdrawIds !== []) {
        Db::table('withdraw_apply')->whereIn('withdraw_id', $createdWithdrawIds)->delete();
    }
    if ($createdOrderIds !== []) {
        Db::table('order')->whereIn('order_id', $createdOrderIds)->delete();
    }
    if ($createdDiffIds !== []) {
        Db::table('pay_reconcile_diff')->whereIn('diff_id', $createdDiffIds)->delete();
    }
    if ($createdTaskIds !== []) {
        Db::table('reconcile_task')->whereIn('task_id', $createdTaskIds)->delete();
    }
    if ($createdUserId > 0) {
        Db::table('user')->where('user_id', $createdUserId)->delete();
    }
    Db::table('stat_daily')->whereIn('stat_date', [$statDate1, $statDate2])->delete();
    Db::table('audit_log')
        ->where('audit_id', '>', $auditBefore)
        ->where('action', 'report.daily_export')
        ->delete();
}

echo PHP_EOL . "p3_daily 失败用例测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
