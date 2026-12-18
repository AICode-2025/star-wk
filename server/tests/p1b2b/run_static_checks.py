#!/usr/bin/env python3
"""阶段 1B · 后端第二批补口静态契约核对（无需 PHP/MySQL）。

覆盖：管理端对账差异三接口（列表/详情/标记处理）、筛选与排序白名单、权限 reconcile.manage、
      404/40401、409/40902、审计 reconcile.resolve、契约 0.3.0-stage1b action/note 字段对齐。
用法：python3 server/tests/p1b2b/run_static_checks.py
"""
from pathlib import Path
import sys

SERVER = Path(__file__).resolve().parents[2]
REPO = SERVER.parent
PASSED = 0
FAILED = 0


def read(rel: str) -> str:
    p = SERVER / rel
    return p.read_text(encoding="utf-8") if p.is_file() else ""


def has_all(src: str, needles) -> bool:
    return all(n in src for n in needles)


def check(cond: bool, name: str, detail: str = "") -> None:
    global PASSED, FAILED
    if cond:
        PASSED += 1
        print(f"[PASS] {name}" + (f" — {detail}" if detail else ""))
    else:
        FAILED += 1
        print(f"[FAIL] {name}" + (f" — {detail}" if detail else ""))


# ---------- 文件存在 ----------
for rel in [
    "app/admin/controller/ReconcileDiff.php",
    "app/service/AdminReconcileService.php",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

ctrl = read("app/admin/controller/ReconcileDiff.php")
svc = read("app/service/AdminReconcileService.php")
route = read("route/app.php")
perm = read("app/middleware/AdminPermission.php")
seed = read("app/support/AdminSeedData.php")
contract = (REPO / "contracts/admin.yaml").read_text(encoding="utf-8") if (REPO / "contracts/admin.yaml").is_file() else ""

# ---------- 路由 ----------
check(
    "reconcile-diffs', '\\app\\admin\\controller\\ReconcileDiff@index'" in route
    and "reconcile-diffs/<diff_id>', '\\app\\admin\\controller\\ReconcileDiff@show'" in route
    and "reconcile-diffs/<diff_id>/resolve', '\\app\\admin\\controller\\ReconcileDiff@resolve'" in route
    and "reconcile-diffs/<diff_id>/retry', '\\app\\admin\\controller\\ReconcileDiff@retry'" in route,
    "注册四条 adminapi 对账差异路由（列表/详情/标记处理/阶段3 重试）",
)
route_lines = [ln for ln in route.splitlines() if "reconcile-diffs" in ln and not ln.strip().startswith("//")]
check(len(route_lines) == 4, "对账差异路由注册数量为 4（含阶段 3 retry，无多余路径）")
check(
    all("\\d+" in ln for ln in route_lines if "<diff_id>" in ln),
    "diff_id 路径参数限定为数字",
)
admin_group_idx = route.find("Route::group('adminapi'")
reconcile_idx = route.find("reconcile-diffs")
check(
    0 <= admin_group_idx < reconcile_idx < route.find("\\app\\middleware\\AdminAuth::class"),
    "对账差异路由位于 adminapi 受保护组（AdminAuth/AdminCsrf/AdminPermission 之前注册、同组包裹）",
)

# ---------- 权限 ----------
for pattern in [
    "#^adminapi/reconcile-diffs$#",
    "#^adminapi/reconcile-diffs/\\d+$#",
    "#^adminapi/reconcile-diffs/\\d+/resolve$#",
]:
    check(pattern in perm and f"'{pattern}'" in perm, f"AdminPermission 映射 {pattern}")
perm_lines = [ln for ln in perm.splitlines() if "adminapi/reconcile-diffs" in ln]
check(
    len(perm_lines) == 4 and all("reconcile.manage" in ln for ln in perm_lines),
    "四条对账差异权限（含阶段 3 retry）均要求 reconcile.manage",
)
check("'reconcile.manage'" in seed, "权限种子包含 reconcile.manage")

# ---------- 控制器 ----------
check(
    has_all(ctrl, ["pagination($request)", "AdminReconcileService::SORT_FIELDS", "'diff_id'", "'desc'"]),
    "控制器使用分页与排序白名单（默认 diff_id desc）",
)
check(
    has_all(ctrl, ["'provider'", "'biz_date'", "'diff_type'", "'status'", "'order_no'"]),
    "控制器透传 provider/biz_date/diff_type/status/order_no 五项筛选",
)
check(
    has_all(ctrl, ["intParam($request, 'diff_id')", "AdminContext::get()", "jsonBody($request)"]),
    "详情/标记处理取 diff_id，写接口取管理员上下文与 JSON 请求体",
)
check("ApiResponse::success" in ctrl and "409" not in ctrl and "404" not in ctrl,
      "控制器统一返回 Envelope，业务错误码在服务层抛出")

# ---------- 服务：列表 ----------
check(
    has_all(svc, [
        "public const SORT_FIELDS = ['diff_id', 'biz_date', 'created_at', 'updated_at'];",
        "public const STATUS_ENUM = ['pending', 'resolved', 'ignored'];",
        "public const RESOLVE_ACTION_ENUM = ['resolved', 'ignored'];",
        "public const PROVIDER_ENUM = ['wechat', 'alipay'];",
    ]),
    "排序白名单/状态/标记动作/渠道枚举与契约一致",
)
check(
    has_all(svc, [
        "where('provider'", "where('biz_date'", "where('diff_type'", "where('status'", "where('order_no'",
    ]),
    "列表覆盖渠道、业务日期、差异类型、状态、订单号五项筛选",
)
check(
    "ReconcileService::DIFF_TYPES" in svc,
    "diff_type 枚举复用 ReconcileService::DIFF_TYPES（四类差异）",
)
check(
    svc.count("InputValidator::enumValue") >= 3,
    "provider/diff_type/status 非法枚举返回 422/40002",
)
check(
    "isValidDate" in svc and "YYYY-MM-DD" in svc,
    "biz_date 校验 YYYY-MM-DD 合法日期（非法 422/40001）",
)
check(
    "order('order_no'" not in svc and "->where('order_no', $orderNo)" in svc,
    "order_no 为精确匹配且不返回原始渠道链接",
)
check(
    has_all(svc, ["'list'", "'total'", "'page'", "'page_size'"]),
    "分页响应含 list/total/page/page_size",
)
check(
    "'page('" not in svc and "->page($page, $pageSize)" in svc,
    "分页使用 page/page_size",
)
check(
    "default diff_id" not in svc and "defaultField" not in svc,
    "排序默认值由控制器提供，服务仅校验白名单",
)

# ---------- 服务：详情与标记处理 ----------
check(
    has_all(svc, ["404, 40401", "对账差异不存在"]),
    "详情/标记处理不存在返回 404/40401",
)
check(
    has_all(svc, ["409, 40902", "'pending'"]),
    "仅 pending 可标记处理，否则 409/40902",
)
check(
    "where('status', 'pending')" in svc and "'status'          => $action" in svc,
    "更新使用 status=pending 条件防并发，目标状态取 action( resolved/ignored )",
)
check(
    has_all(svc, [
        "InputValidator::requireEnum($data, 'action', self::RESOLVE_ACTION_ENUM)",
        "InputValidator::requireString($data, 'note', 255)",
    ]),
    "标记请求按契约 action(resolved/ignored) + note(必填 1-255) 校验",
)
check("'remark'" not in svc, "未引入契约外的 remark 字段")
check(
    "array_key_exists('confirm', $data)" in svc and "!== true" in svc,
    "confirm 可选；传入非 true 返回 422/40001",
)
check(
    has_all(svc, ["'resolution_note'", "'resolved_by'", "'resolved_at'", "'updated_at'"]),
    "处理写入 resolution_note/resolved_by/resolved_at/updated_at",
)
check(
    has_all(svc, ["'reconcile.resolve'", "'pay_reconcile_diff'", "AuditService", "->write("]),
    "标记处理写审计 reconcile.resolve（对象类型 pay_reconcile_diff）",
)
check(
    "->table('order')" not in svc and "->table('entitlement')" not in svc
    and "->table('payment_record')" not in svc,
    "标记处理不自动改订单/支付记录/权益",
)
check(
    "'diff_id'" in svc and "'provider'" in svc and "'biz_date'" in svc and "'diff_type'" in svc
    and "'status'" in svc and "'local_amount_cents'" in svc and "'provider_amount_cents'" in svc
    and "'resolution_note'" in svc,
    "响应字段对齐 ReconcileDiff schema",
)
check(
    has_all(svc, ["centsFromDecimal", "TimeFormat::rfc3339", "'biz_date'"]),
    "金额由 decimal 转整数分、时间转 RFC3339",
)
check(
    "floatval" not in svc and "round(" not in svc,
    "金额不做浮点运算",
)

# ---------- 契约对齐（0.3.0-stage1b） ----------
check(
    has_all(contract, [
        "x-permission: reconcile.manage",
        "x-sort-whitelist: [diff_id, biz_date, created_at, updated_at]",
        "ReconcileResolveRequest:",
        "action:",
        "note:",
        "reconcile.resolve",
        "pay_reconcile_diff",
    ]),
    "契约 0.3.0-stage1b 含对账差异路径、权限、排序白名单、action/note 与审计枚举",
)
check(
    "409/40902" in contract and "404/40401" in contract and "仅 `pending` 可操作" in contract,
    "契约约定仅 pending 可操作（409/40902）与不存在（404/40401）",
)
check(
    "/reconcile-diffs:" in contract
    and "/reconcile-diffs/{diff_id}:" in contract
    and "/reconcile-diffs/{diff_id}/resolve:" in contract,
    "契约路径与实现一致",
)

print(f"\np1b2b 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
