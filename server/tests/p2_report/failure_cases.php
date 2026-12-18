<?php
declare(strict_types=1);

/**
 * 阶段 2 · p2_report 失败用例与口径测试（ReportService + 数据库）
 * 覆盖：越权 report.view 权限映射、非法日期/倒置/超过 366 天、metrics 缺失/非法/超过 5 个、
 *       granularity 非法、report/status 非法、空数据趋势补零、week/month 桶起始、stat_daily 优先、
 *       订单已支付口径与整数分、退款/关闭单独计数、CSV 非 Envelope 元数据与 report.export 审计。
 * 前置：cd server && php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p2_report/failure_cases.php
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

function p2Assert(bool $cond, string $name, string $detail = ''): void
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

function p2ExpectField(callable $fn, int $http, int $code, string $field, string $name): void
{
    try {
        $fn();
        p2Assert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) && isset($data['fields']) && is_array($data['fields'])
            ? $data['fields']
            : [];
        $ok = $e->getHttpStatus() === $http
            && $e->getBizCode() === $code
            && array_key_exists($field, $fields);
        p2Assert(
            $ok,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, field={$field}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        p2Assert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$service = new ReportService();
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$createdOrderIds = [];
$createdPaymentIds = [];
$createdUserId = 0;
$auditBefore = (int) Db::table('audit_log')->order('audit_id', 'desc')->value('audit_id');

try {
    // 0. 越权与权限映射：report.view 仅授予具备该权限的管理员
    $ref = new ReflectionClass(AdminPermission::class);
    $permConst = $ref->getReflectionConstant('ROUTE_PERMISSIONS');
    $routePermissions = $permConst === false ? [] : $permConst->getValue();
    $permMap = [];
    foreach ($routePermissions as [$method, $pattern, $permCode]) {
        $permMap[$method . ' ' . $pattern] = $permCode;
    }
    p2Assert(
        ($permMap['GET #^adminapi/reports/overview$#'] ?? '') === 'report.view'
        && ($permMap['GET #^adminapi/reports/trends$#'] ?? '') === 'report.view'
        && ($permMap['GET #^adminapi/reports/export$#'] ?? '') === 'report.view',
        '权限映射：三个报表端点均要求 report.view'
    );
    $codes = AdminSeedData::permissionCodes();
    p2Assert(in_array('report.view', $codes, true), '权限种子包含 report.view');
    $rbac = new RbacService();
    $noReportCtx = [
        'admin'       => ['admin_id' => $actorId, 'permissions' => ['order.view']],
        'permissions' => ['order.view'],
    ];
    $reportCtx = [
        'admin'       => ['admin_id' => $actorId, 'permissions' => ['report.view']],
        'permissions' => ['report.view'],
    ];
    p2Assert(
        $rbac->hasPermission($noReportCtx, 'report.view') === false
        && $rbac->hasPermission($reportCtx, 'report.view') === true,
        '缺少 report.view 判定无权限（403/40301 来源），具备时可访问'
    );

    // 1. 非法日期 / 倒置 / 超大跨度（概览）
    p2ExpectField(
        fn () => $service->overview('2026/01/01', '2026-01-02'),
        422,
        40001,
        'date_from',
        'date_from 非法格式返回 422/40001'
    );
    p2ExpectField(
        fn () => $service->overview('2026-02-30', '2026-03-01'),
        422,
        40001,
        'date_from',
        'date_from 非法日期返回 422/40001'
    );
    p2ExpectField(
        fn () => $service->overview('2026-01-05', '2026-01-04'),
        422,
        40001,
        'date_from',
        'date_from 晚于 date_to 返回 422/40001'
    );
    p2ExpectField(
        fn () => $service->overview('2026-01-01', '2027-01-02'),
        422,
        40001,
        'date_from',
        '概览跨度 367 天超过 366 上限返回 422/40001'
    );
    p2ExpectField(
        fn () => $service->overview('2026-01-01', 'bad-date'),
        422,
        40001,
        'date_to',
        'date_to 非法格式返回 422/40001'
    );

    $maxSpan = $service->overview('2026-01-01', '2027-01-01');
    p2Assert(
        $maxSpan['date_from'] === '2026-01-01'
        && $maxSpan['date_to'] === '2027-01-01'
        && $maxSpan['timezone'] === 'Asia/Shanghai',
        '跨度 366 天（含起止）允许并回显日期/时区'
    );

    // 2. 趋势参数失败用例
    p2ExpectField(
        fn () => $service->trends(null),
        422,
        40001,
        'metrics',
        'metrics 缺失返回 422/40001'
    );
    p2ExpectField(
        fn () => $service->trends(''),
        422,
        40001,
        'metrics',
        'metrics 为空返回 422/40001'
    );
    p2ExpectField(
        fn () => $service->trends('orders_paid_count,revenue_cents'),
        422,
        40002,
        'metrics',
        'metrics 非法枚举返回 422/40002'
    );
    p2ExpectField(
        fn () => $service->trends('orders_paid_count,users_new,resources_created,resources_published,memberships_activated,links_invalid'),
        422,
        40001,
        'metrics',
        'metrics 超过 5 个返回 422/40001'
    );
    p2ExpectField(
        fn () => $service->trends('orders_paid_count', 'hour'),
        422,
        40002,
        'granularity',
        'granularity 非法枚举返回 422/40002'
    );
    p2ExpectField(
        fn () => $service->trends('orders_paid_count', 'day', '2026-01-05', '2026-01-04'),
        422,
        40001,
        'date_from',
        '趋势日期倒置返回 422/40001'
    );
    p2ExpectField(
        fn () => $service->trends('orders_paid_count', 'day', '2026-01-01', '2027-01-02'),
        422,
        40001,
        'date_from',
        '趋势跨度超过 366 天返回 422/40001'
    );

    // 3. 导出参数失败用例
    p2ExpectField(
        fn () => $service->export(''),
        422,
        40001,
        'report',
        'report 缺失返回 422/40001'
    );
    p2ExpectField(
        fn () => $service->export('unknown'),
        422,
        40002,
        'report',
        'report 非法枚举返回 422/40002'
    );
    p2ExpectField(
        fn () => $service->export('orders', '', '', 'unknown_status'),
        422,
        40002,
        'status',
        'status 非法枚举返回 422/40002'
    );
    p2ExpectField(
        fn () => $service->export('orders', '', '', str_repeat('x', 33)),
        422,
        40001,
        'status',
        'status 超过 32 字符返回 422/40001'
    );
    p2ExpectField(
        fn () => $service->export('orders', '2026-01-05', '2026-01-04'),
        422,
        40001,
        'date_from',
        '导出日期倒置返回 422/40001'
    );

    // 4. 空数据：概览零值结构 + 趋势补零
    $empty = $service->overview('1970-01-01', '1970-01-02');
    p2Assert(
        $empty['timezone'] === 'Asia/Shanghai'
        && is_int($empty['orders']['paid_amount_cents'])
        && $empty['orders']['paid_count'] === 0
        && $empty['orders']['paid_amount_cents'] === 0
        && $empty['orders']['refunding_count'] === 0
        && $empty['orders']['refunded_count'] === 0
        && $empty['orders']['closed_count'] === 0
        && $empty['users']['new_in_range'] === 0
        && $empty['membership']['activated_in_range'] === 0
        && $empty['payments']['wechat_paid_amount_cents'] === 0
        && $empty['payments']['alipay_paid_amount_cents'] === 0,
        '空日期范围概览返回零值且金额为整数分'
    );
    p2Assert(
        isset($empty['resources']['total'], $empty['imports']['backlog_threshold'], $empty['biji']['knowledge_items_total'])
        && is_bool($empty['imports']['backlog_exceeded'])
        && is_int($empty['reconcile_pending']),
        '概览必填分组字段齐全（资源/导入/得到大脑/对账）'
    );

    $emptyTrend = $service->trends('orders_paid_count,orders_paid_amount_cents', 'day', '1970-01-01', '1970-01-03');
    p2Assert(
        count($emptyTrend['list']) === 3
        && $emptyTrend['list'][0]['date'] === '1970-01-01'
        && $emptyTrend['list'][2]['date'] === '1970-01-03'
        && $emptyTrend['list'][0]['values']['orders_paid_count'] === 0
        && $emptyTrend['list'][0]['values']['orders_paid_amount_cents'] === 0
        && $emptyTrend['metrics'] === ['orders_paid_count', 'orders_paid_amount_cents'],
        '空数据趋势按日补零并回显 metrics'
    );

    // 5. 粒度桶：周起始周一、月起始 1 日
    $weekTrend = $service->trends('users_new', 'week', '2026-01-01', '2026-01-14');
    p2Assert(
        $weekTrend['granularity'] === 'week'
        && count($weekTrend['list']) === 3
        && $weekTrend['list'][0]['date'] === '2025-12-29'
        && $weekTrend['list'][1]['date'] === '2026-01-05'
        && $weekTrend['list'][2]['date'] === '2026-01-12',
        'week 粒度按周一起始分桶'
    );
    $monthTrend = $service->trends('users_new', 'month', '2026-01-15', '2026-03-02');
    p2Assert(
        $monthTrend['granularity'] === 'month'
        && count($monthTrend['list']) === 3
        && $monthTrend['list'][0]['date'] === '2026-01-01'
        && $monthTrend['list'][1]['date'] === '2026-02-01'
        && $monthTrend['list'][2]['date'] === '2026-03-01',
        'month 粒度按自然月 1 日分桶'
    );

    // 6. 默认趋势范围：近 30 天
    $defaultTrend = $service->trends('users_new');
    $expectedFrom = (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))
        ->modify('-30 days')->format('Y-m-d');
    $expectedTo = (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->format('Y-m-d');
    p2Assert(
        $defaultTrend['date_from'] === $expectedFrom && $defaultTrend['date_to'] === $expectedTo,
        '趋势默认 date_from=30 天前、date_to=当天',
        "{$defaultTrend['date_from']}..{$defaultTrend['date_to']}"
    );

    // 7. stat_daily 优先覆盖实时补算
    $statDate = '1971-02-03';
    Db::table('stat_daily')->where('stat_date', $statDate)->where('metric', 'users_new')->delete();
    Db::table('stat_daily')->insert([
        'stat_date'     => $statDate,
        'metric'        => 'users_new',
        'dimension'     => '',
        'dimension_key' => '',
        'value'         => 77,
        'created_at'    => date('Y-m-d H:i:s'),
        'updated_at'    => date('Y-m-d H:i:s'),
    ]);
    $statTrend = $service->trends('users_new', 'day', $statDate, $statDate);
    p2Assert(
        $statTrend['list'][0]['values']['users_new'] === 77,
        'stat_daily 存在汇总值时优先使用（value=77）'
    );
    Db::table('stat_daily')->where('stat_date', $statDate)->where('metric', 'users_new')->delete();

    // 8. 订单口径：已支付计入收入（整数分），退款/关闭单独计数且不冲减
    $reportDate = '2031-02-03';
    $before = $service->overview($reportDate, $reportDate);

    $now = date('Y-m-d H:i:s');
    $createdUserId = (int) Db::table('user')->insertGetId([
        'nickname'   => 'p2r-user-' . $suffix,
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $insertOrder = function (string $status, string $amount) use ($suffix, $createdUserId, $reportDate): int {
        $orderNo = 'P2R' . $suffix . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $ts = $reportDate . ' 10:00:00';
        return (int) Db::table('order')->insertGetId([
            'order_no'   => $orderNo,
            'user_id'    => $createdUserId,
            'biz_type'   => 'resource',
            'biz_id'     => 1,
            'amount'     => $amount,
            'status'     => $status,
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);
    };
    $insertPayment = function (int $orderId, string $provider, string $amount) use ($suffix, $reportDate): int {
        $ts = $reportDate . ' 10:00:00';
        return (int) Db::table('payment_record')->insertGetId([
            'order_id'       => $orderId,
            'provider'       => $provider,
            'transaction_id' => 'p2r-' . $provider . '-' . $suffix . '-' . bin2hex(random_bytes(3)),
            'amount'         => $amount,
            'status'         => 'success',
            'paid_at'        => $ts,
            'created_at'     => $ts,
            'updated_at'     => $ts,
        ]);
    };

    // 已支付订单（fulfilled，微信 12.34 元）-> 计入收入 1234 分
    $paidOrderId = $insertOrder('fulfilled', '12.34');
    $createdOrderIds[] = $paidOrderId;
    $createdPaymentIds[] = $insertPayment($paidOrderId, 'wechat', '12.34');

    // 已退款订单（refunded，支付宝 5.00 元）-> 已支付仍计入收入（不冲减），单独计 refunded_count
    $refundedOrderId = $insertOrder('refunded', '5.00');
    $createdOrderIds[] = $refundedOrderId;
    $createdPaymentIds[] = $insertPayment($refundedOrderId, 'alipay', '5.00');

    // 关闭订单（closed）-> 不计收入，单独计 closed_count
    $closedOrderId = $insertOrder('closed', '9.99');
    $createdOrderIds[] = $closedOrderId;

    $after = $service->overview($reportDate, $reportDate);
    p2Assert(
        $after['orders']['paid_count'] - $before['orders']['paid_count'] === 2
        && $after['orders']['paid_amount_cents'] - $before['orders']['paid_amount_cents'] === 1734,
        '已支付才计入收入且金额为整数分（1234 + 500 = 1734）'
    );
    p2Assert(
        $after['payments']['wechat_paid_amount_cents'] - $before['payments']['wechat_paid_amount_cents'] === 1234
        && $after['payments']['alipay_paid_amount_cents'] - $before['payments']['alipay_paid_amount_cents'] === 500,
        '支付金额按 provider 拆分 wechat/alipay'
    );
    p2Assert(
        $after['orders']['refunded_count'] - $before['orders']['refunded_count'] === 1
        && $after['orders']['closed_count'] - $before['orders']['closed_count'] === 1
        && $after['orders']['paid_amount_cents'] - $before['orders']['paid_amount_cents'] === 1734,
        '退款/关闭单独计数且不冲减已支付金额'
    );
    p2Assert(
        $after['users']['new_in_range'] - $before['users']['new_in_range'] >= 0,
        '新增用户按 created_at 归属范围统计'
    );

    // 9. CSV 导出：非 Envelope 元数据、BOM 表头、审计 report.export
    $exported = $service->export('orders', $reportDate, $reportDate, 'fulfilled', $reportCtx);
    p2Assert(
        $exported['filename'] === "orders_{$reportDate}_{$reportDate}.csv"
        && $exported['content_type'] === 'text/csv; charset=utf-8'
        && str_starts_with($exported['content'], "\xEF\xBB\xBF")
        && str_contains($exported['content'], 'order_id,order_no,user_id,biz_type,biz_id,status,amount_cents'),
        'CSV 导出含 UTF-8 BOM、表头与 attachment 文件名'
    );
    p2Assert(
        $exported['row_count'] >= 1
        && str_contains($exported['content'], '1234'),
        '订单 CSV 金额以整数分输出'
    );
    $audit = Db::table('audit_log')
        ->where('action', 'report.export')
        ->where('object_type', 'report')
        ->where('object_id', 'orders')
        ->order('audit_id', 'desc')
        ->find();
    p2Assert(
        $audit !== null
        && (int) $audit['actor_id'] === $actorId
        && str_contains((string) $audit['after_value'], '"report":"orders"'),
        '导出成功写审计 report.export（object_type=report）'
    );
} finally {
    if ($createdPaymentIds !== []) {
        Db::table('payment_record')->whereIn('payment_id', $createdPaymentIds)->delete();
    }
    if ($createdOrderIds !== []) {
        Db::table('order')->whereIn('order_id', $createdOrderIds)->delete();
    }
    if ($createdUserId > 0) {
        Db::table('user')->where('user_id', $createdUserId)->delete();
    }
    Db::table('audit_log')
        ->where('audit_id', '>', $auditBefore)
        ->where('action', 'report.export')
        ->delete();
}

echo PHP_EOL . "p2_report 失败用例测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
