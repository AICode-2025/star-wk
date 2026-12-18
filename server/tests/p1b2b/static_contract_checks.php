<?php
declare(strict_types=1);

/**
 * 阶段 1B · 后端第二批补口静态契约核对（无需 PHP 框架/数据库）
 * 覆盖：管理端对账差异三接口（列表/详情/标记处理）、筛选与排序白名单、权限 reconcile.manage、
 *       404/40401、409/40902、审计 reconcile.resolve、契约 0.3.0-stage1b action/note 字段对齐。
 * 用法：php server/tests/p1b2b/static_contract_checks.php
 */

$serverDir = dirname(__DIR__, 2);
$repoDir = dirname($serverDir, 1);
$passed = 0;
$failed = 0;

function p1b2bAssert(bool $cond, string $name, string $detail = ''): void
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

function p1b2bRead(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

foreach ([
    '/app/admin/controller/ReconcileDiff.php',
    '/app/service/AdminReconcileService.php',
] as $file) {
    p1b2bAssert(is_file($serverDir . $file), "存在文件 {$file}");
}

$ctrl = p1b2bRead($serverDir . '/app/admin/controller/ReconcileDiff.php');
$svc = p1b2bRead($serverDir . '/app/service/AdminReconcileService.php');
$route = p1b2bRead($serverDir . '/route/app.php');
$perm = p1b2bRead($serverDir . '/app/middleware/AdminPermission.php');
$seed = p1b2bRead($serverDir . '/app/support/AdminSeedData.php');
$contract = p1b2bRead($repoDir . '/contracts/admin.yaml');

p1b2bAssert(
    str_contains($route, "reconcile-diffs', '\\app\\admin\\controller\\ReconcileDiff@index'")
    && str_contains($route, "reconcile-diffs/<diff_id>', '\\app\\admin\\controller\\ReconcileDiff@show'")
    && str_contains($route, "reconcile-diffs/<diff_id>/resolve', '\\app\\admin\\controller\\ReconcileDiff@resolve'"),
    '注册三条 adminapi 对账差异路由（列表/详情/标记处理）'
);
$routeLines = array_values(array_filter(
    explode("\n", $route),
    static fn (string $ln): bool => str_contains($ln, 'reconcile-diffs') && !str_contains(trim($ln), '//')
));
p1b2bAssert(count($routeLines) === 3, '对账差异路由注册数量为 3');
$allPattern = true;
foreach ($routeLines as $ln) {
    if (str_contains($ln, '<diff_id>') && !str_contains($ln, "\\d+")) {
        $allPattern = false;
    }
}
p1b2bAssert($allPattern, 'diff_id 路径参数限定为数字');
$adminGroupIdx = strpos($route, "Route::group('adminapi'");
$reconcileIdx = strpos($route, 'reconcile-diffs');
$adminAuthIdx = strpos($route, 'AdminAuth::class');
p1b2bAssert(
    $adminGroupIdx !== false && $reconcileIdx !== false && $adminAuthIdx !== false
    && $adminGroupIdx < $reconcileIdx && $reconcileIdx < $adminAuthIdx,
    '对账差异路由位于 adminapi 受保护组'
);

foreach ([
    '#^adminapi/reconcile-diffs$#',
    '#^adminapi/reconcile-diffs/\\d+$#',
    '#^adminapi/reconcile-diffs/\\d+/resolve$#',
] as $pattern) {
    p1b2bAssert(str_contains($perm, "'{$pattern}'"), "AdminPermission 映射 {$pattern}");
}
$permLines = array_values(array_filter(
    explode("\n", $perm),
    static fn (string $ln): bool => str_contains($ln, 'adminapi/reconcile-diffs')
));
$permAll = count($permLines) === 3;
foreach ($permLines as $ln) {
    if (!str_contains($ln, 'reconcile.manage')) {
        $permAll = false;
    }
}
p1b2bAssert($permAll, '三条对账差异权限均要求 reconcile.manage');
p1b2bAssert(str_contains($seed, "'reconcile.manage'"), '权限种子包含 reconcile.manage');

p1b2bAssert(
    str_contains($ctrl, 'pagination($request)')
    && str_contains($ctrl, 'AdminReconcileService::SORT_FIELDS')
    && str_contains($ctrl, "'diff_id'")
    && str_contains($ctrl, "'desc'"),
    '控制器使用分页与排序白名单（默认 diff_id desc）'
);
foreach (['provider', 'biz_date', 'diff_type', 'status', 'order_no'] as $field) {
    p1b2bAssert(str_contains($ctrl, "'{$field}'"), "控制器透传筛选字段 {$field}");
}
p1b2bAssert(
    str_contains($ctrl, "intParam(\$request, 'diff_id')")
    && str_contains($ctrl, 'AdminContext::get()')
    && str_contains($ctrl, 'jsonBody($request)'),
    '详情/标记处理取 diff_id，写接口取管理员上下文与 JSON 请求体'
);
p1b2bAssert(
    str_contains($ctrl, 'ApiResponse::success') && !str_contains($ctrl, '404') && !str_contains($ctrl, '409'),
    '控制器统一返回 Envelope，业务错误码在服务层抛出'
);

p1b2bAssert(
    str_contains($svc, "public const SORT_FIELDS = ['diff_id', 'biz_date', 'created_at', 'updated_at'];")
    && str_contains($svc, "public const STATUS_ENUM = ['pending', 'resolved', 'ignored'];")
    && str_contains($svc, "public const RESOLVE_ACTION_ENUM = ['resolved', 'ignored'];")
    && str_contains($svc, "public const PROVIDER_ENUM = ['wechat', 'alipay'];"),
    '排序白名单/状态/标记动作/渠道枚举与契约一致'
);
foreach (["where('provider'", "where('biz_date'", "where('diff_type'", "where('status'", "where('order_no'"] as $needle) {
    p1b2bAssert(str_contains($svc, $needle), "列表筛选 {$needle}");
}
p1b2bAssert(str_contains($svc, 'ReconcileService::DIFF_TYPES'), 'diff_type 枚举复用 ReconcileService::DIFF_TYPES');
p1b2bAssert(substr_count($svc, 'InputValidator::enumValue') >= 3, '非法枚举返回 422/40002');
p1b2bAssert(str_contains($svc, 'isValidDate') && str_contains($svc, 'YYYY-MM-DD'), 'biz_date 校验 YYYY-MM-DD 合法日期');
p1b2bAssert(str_contains($svc, "->where('order_no', \$orderNo)"), 'order_no 为精确匹配');
p1b2bAssert(
    str_contains($svc, "'list'") && str_contains($svc, "'total'")
    && str_contains($svc, "'page'") && str_contains($svc, "'page_size'"),
    '分页响应含 list/total/page/page_size'
);
p1b2bAssert(str_contains($svc, '->page($page, $pageSize)'), '分页使用 page/page_size');

p1b2bAssert(
    str_contains($svc, '404, 40401') && str_contains($svc, '对账差异不存在'),
    '详情/标记处理不存在返回 404/40401'
);
p1b2bAssert(
    str_contains($svc, '409, 40902') && str_contains($svc, "'pending'"),
    '仅 pending 可标记处理，否则 409/40902'
);
p1b2bAssert(
    str_contains($svc, "where('status', 'pending')") && str_contains($svc, "'status'"),
    '更新使用 status=pending 条件防并发'
);
p1b2bAssert(
    str_contains($svc, "InputValidator::requireEnum(\$data, 'action', self::RESOLVE_ACTION_ENUM)")
    && str_contains($svc, "InputValidator::requireString(\$data, 'note', 255)"),
    '标记请求按契约 action(resolved/ignored) + note(必填 1-255) 校验'
);
p1b2bAssert(!str_contains($svc, "'remark'"), '未引入契约外的 remark 字段');
p1b2bAssert(
    str_contains($svc, "array_key_exists('confirm', \$data)") && str_contains($svc, '!== true'),
    'confirm 可选；传入非 true 返回 422/40001'
);
p1b2bAssert(
    str_contains($svc, "'resolution_note'")
    && str_contains($svc, "'resolved_by'")
    && str_contains($svc, "'resolved_at'")
    && str_contains($svc, "'updated_at'"),
    '处理写入 resolution_note/resolved_by/resolved_at/updated_at'
);
p1b2bAssert(
    str_contains($svc, "'reconcile.resolve'")
    && str_contains($svc, "'pay_reconcile_diff'")
    && str_contains($svc, 'AuditService')
    && str_contains($svc, '->write('),
    '标记处理写审计 reconcile.resolve（对象类型 pay_reconcile_diff）'
);
p1b2bAssert(
    !str_contains($svc, "->table('order')")
    && !str_contains($svc, "->table('entitlement')")
    && !str_contains($svc, "->table('payment_record')"),
    '标记处理不自动改订单/支付记录/权益'
);
foreach (['diff_id', 'provider', 'biz_date', 'diff_type', 'status', 'local_amount_cents', 'provider_amount_cents', 'resolution_note'] as $field) {
    p1b2bAssert(str_contains($svc, "'{$field}'"), "响应含字段 {$field}");
}
p1b2bAssert(
    str_contains($svc, 'centsFromDecimal') && str_contains($svc, 'TimeFormat::rfc3339'),
    '金额由 decimal 转整数分、时间转 RFC3339'
);
p1b2bAssert(!str_contains($svc, 'floatval') && !str_contains($svc, 'round('), '金额不做浮点运算');

p1b2bAssert(
    str_contains($contract, 'x-permission: reconcile.manage')
    && str_contains($contract, 'x-sort-whitelist: [diff_id, biz_date, created_at, updated_at]')
    && str_contains($contract, 'ReconcileResolveRequest:')
    && str_contains($contract, 'reconcile.resolve')
    && str_contains($contract, 'pay_reconcile_diff'),
    '契约 0.3.0-stage1b 含对账差异路径、权限、排序白名单、action/note 与审计枚举'
);
p1b2bAssert(
    str_contains($contract, '仅 `pending` 可操作（其他 `409/40902`）')
    && str_contains($contract, '不存在返回 `404/40401`'),
    '契约约定仅 pending 可操作（409/40902）与不存在（404/40401）'
);
p1b2bAssert(
    str_contains($contract, '/reconcile-diffs:')
    && str_contains($contract, '/reconcile-diffs/{diff_id}:')
    && str_contains($contract, '/reconcile-diffs/{diff_id}/resolve:'),
    '契约路径与实现一致'
);

echo PHP_EOL . "p1b2b 静态契约核对: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
