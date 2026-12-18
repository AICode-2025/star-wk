#!/usr/bin/env python3
"""阶段 2 · p2_report 静态契约核对（无需 PHP/MySQL）。

依据：contracts/admin.yaml 当前版本
覆盖：路由/权限 report.view、概览/趋势/导出三端点、ReportOverview/ReportTrends 字段、
      ReportMetric/Granularity/Type 枚举、整数分与订单已支付口径、40001/40002 失败码、
      366 天跨度/50000 导出行上限/metrics 1..5、stat_daily 迁移与 CSV 非 Envelope/审计。
用法：python3 server/tests/p2_report/static_contract_checks.py
"""
from pathlib import Path
import re
import sys

SERVER = Path(__file__).resolve().parents[2]
ROOT = SERVER.parent
PASSED = 0
FAILED = 0


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8") if path.is_file() else ""


def check(cond: bool, name: str, detail: str = "") -> None:
    global PASSED, FAILED
    if cond:
        PASSED += 1
        print(f"[PASS] {name}" + (f" — {detail}" if detail else ""))
    else:
        FAILED += 1
        print(f"[FAIL] {name}" + (f" — {detail}" if detail else ""))


def has_all(src: str, needles) -> bool:
    return all(n in src for n in needles)


contract = read(ROOT / "contracts/admin.yaml")
route = read(SERVER / "route/app.php")
perm = read(SERVER / "app/middleware/AdminPermission.php")
seed_data = read(SERVER / "app/support/AdminSeedData.php")
db_seed = read(SERVER / "app/command/DbSeed.php")
service = read(SERVER / "app/service/ReportService.php")
controller = read(SERVER / "app/admin/controller/Report.php")
migration = read(SERVER / "database/migrations/20261217_0011_create_stage2_report_tables.sql")
failure_test = read(SERVER / "tests/p2_report/failure_cases.php")

# ---------- 文件存在 ----------
for rel in [
    "app/service/ReportService.php",
    "app/admin/controller/Report.php",
    "database/migrations/20261217_0011_create_stage2_report_tables.sql",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

# ---------- 契约基线 ----------
check(
    has_all(contract, [
        "/reports/overview:", "/reports/trends:", "/reports/export:",
        "operationId: reportOverview", "operationId: reportTrends", "operationId: reportExport",
    ]),
    "契约 0.6.0-stage3 含 reports/overview、trends、export 三个端点",
)
for path in ["/reports/overview:", "/reports/trends:", "/reports/export:"]:
    idx = contract.find(path)
    block = contract[idx: idx + 3000] if idx >= 0 else ""
    check("x-permission: report.view" in block, f"{path} 声明 x-permission: report.view")
check("        - report.view" in contract, "契约 PermissionCode 枚举包含 report.view")
check("        - report.export" in contract, "契约 AuditAction 枚举包含 report.export")
check("        - report" in contract, "契约 AuditObjectType 枚举包含 report")


def yaml_enum(name: str) -> list[str]:
    start = contract.find(f"    {name}:")
    if start < 0:
        return []
    rest = contract[start:]
    enum_idx = rest.find("      enum:")
    if enum_idx < 0:
        return []
    tail = rest[enum_idx:]
    lines = tail.splitlines()[1:]
    out = []
    for line in lines:
        if not line.strip():
            continue
        if not line.startswith("        - "):
            break
        out.append(line.strip()[2:].strip())
    return out


def php_const_list(name: str) -> list[str]:
    m = re.search(rf"public const {name} = \[(.*?)\];", service, re.S)
    if not m:
        return []
    return re.findall(r"'([^']+)'", m.group(1))


check(yaml_enum("ReportMetric") == php_const_list("METRICS"),
      "ReportMetric 枚举与 ReportService::METRICS 一致", ",".join(php_const_list("METRICS")))
check(yaml_enum("ReportGranularity") == php_const_list("GRANULARITIES"),
      "ReportGranularity 枚举与 ReportService::GRANULARITIES 一致")
check(yaml_enum("ReportType") == php_const_list("REPORT_TYPES"),
      "ReportType 枚举与 ReportService::REPORT_TYPES 一致")

# ---------- 路由与权限 ----------
check(has_all(route, [
    "reports/overview", "reports/trends", "reports/export",
    "Report@overview", "Report@trends", "Report@export",
]), "route/app.php 注册三个报表路由并指向 Report 控制器")
for ep in ["overview", "trends", "export"]:
    check(re.search(rf"\['GET',\s*'#\^adminapi/reports/{ep}\$#',\s*'report\.view'\]", perm) is not None,
          f"AdminPermission 映射 GET /reports/{ep} → report.view")
check("'report.view'" in seed_data, "AdminSeedData 权限种子包含 report.view")
check("report.view" not in seed_data.replace("'report.view'", "").replace("阶段 2 报表 report.view", ""),
      "report.view 仅作为权限码新增，未扩给默认非超管角色", "检查角色权限列表")
super_block = seed_data[seed_data.find("ROLE_SUPER"):] if "ROLE_SUPER" in seed_data else ""
check("permissionCodes()" in super_block, "超管角色通过 permissionCodes() 自动包含 report.view")
check("import_backlog_threshold" in db_seed, "DbSeed 幂等补缺 import_backlog_threshold 默认设置")

# ---------- 概览字段契约 ----------
overview_keys = [
    "date_from", "date_to", "timezone", "generated_at", "resources", "users",
    "orders", "membership", "payments", "imports", "biji", "reconcile_pending",
]
nested_keys = [
    "total", "published", "draft", "offline", "takedown",
    "link_only", "link_invalid", "link_expiring_7d", "new_in_range",
    "paid_count", "paid_amount_cents", "refunding_count", "refunded_count", "closed_count",
    "active_count", "activated_in_range", "wechat_paid_amount_cents", "alipay_paid_amount_cents",
    "pending_jobs", "running_jobs", "failed_jobs_24h", "backlog_exceeded", "backlog_threshold",
    "knowledge_items_total", "last_import_at",
]
missing_overview = [k for k in overview_keys if f"'{k}'" not in service]
missing_nested = [k for k in nested_keys if f"'{k}'" not in service]
check(missing_overview == [], "ReportOverview 顶层字段完整", ",".join(missing_overview))
check(missing_nested == [], "ReportOverview 嵌套字段完整", ",".join(missing_nested))
check(has_all(service, ["'Asia/Shanghai'", "MAX_RANGE_DAYS = 366", "'week'", "'month'", "'day'"]),
      "概览/趋势固定 Asia/Shanghai 与 day/week/month 粒度，最大跨度 366 天")
check(has_all(service, ["assertDateRange($from, $to, true)", "date_from 不能晚于 date_to",
                        "日期跨度不能超过"]),
      "时间范围倒置/超过 366 天返回 422/40001")
check("modify('-30 days')" in service, "趋势默认近 30 天（date_from 默认 30 天前）")
check(has_all(service, ["bucketKey", "array_fill_keys($metrics, 0)", "ksort($buckets)"]),
      "趋势按桶补零并按日期升序返回（空数据也有时间点）")
check("stat_daily" in service and "applyStatDailyOverride" in service,
      "趋势优先读取 stat_daily，缺失日期由实时补算兜底")
check("'value'" in service and "stat_date" in service and "'dimension_key'" in service,
      "stat_daily 读取按维度（dimension=''、dimension_key=''）过滤")

# ---------- 订单状态机与整数分 ----------
paid_section = service[service.find("// 订单/支付"): service.find("// 会员/权益")]
check(has_all(paid_section, ["'status', 'success'", "paid_at", "centsFromDecimal"]),
      "收入仅统计 payment_record.status=success 且按 paid_at 归属范围，金额转整数分")
check(has_all(paid_section, ["paid_amount_cents", "wechat_paid_amount_cents", "alipay_paid_amount_cents"]),
      "支付金额按 provider 拆分 wechat/alipay（整数分）")
check(has_all(paid_section, ["refunding_count", "refunded_count", "closed_count"]),
      "退款/关闭单独口径计数，不冲减已支付金额")
check("centsFromDecimal" in service and "decimalFromCents" not in service,
      "报表返回金额统一整数分，不输出元/浮点")
check("(float)" not in service and "floatval(" not in service and "number_format(" not in service,
      "ReportService 不使用浮点运算/浮点格式化金额")
check(has_all(service, ["'paid_count'", "COUNT(DISTINCT `order_id`)"]),
      "paid_count 按成功支付订单去重（订单状态机口径一致）")
check(has_all(service, ["'membership'", "source_type", "granted_at", "(`expire_at` IS NULL OR `expire_at` > ?)"]),
      "会员活跃/激活按有效 entitlement(source_type=membership) 统计并排除过期")

# ---------- 失败码与边界 ----------
check(has_all(service, [
    "InputValidator::failField('date_from', 'date_from 不能晚于 date_to')",
    "parseDate($dateFrom, 'date_from')", "parseDate($dateTo, 'date_to')",
    "InputValidator::failField('metrics'", "InputValidator::failField('granularity'",
    "InputValidator::failField('report'", "InputValidator::failField('status'",
]), "非法参数均通过 InputValidator 返回 422 与 data.fields")
check(has_all(service, [
    "'metrics 必填'", "'metrics 最多 5 个指标'", "metrics 包含非法指标",
    "granularity 枚举值非法", "report 必填", "report 枚举值非法", "status 枚举值非法",
]), "非法参数错误信息覆盖 metrics 1..5/枚举/缺失")
check("40002" in service and "'metrics 包含非法指标" in service, "枚举非法使用 422/40002")
check("EXPORT_LIMIT = 50000" in service and "导出行数超过上限" in service,
      "CSV 导出单次上限 50000 行，超出 422/40001")
check(has_all(service, [
    "->where('paid_at', '>=', $fromDt)", "->where('paid_at', '<=', $toDt)",
    "->where('created_at', '>=', $fromDt)", "->where('created_at', '<=', $toDt)",
    "->where($column, '>=', $fromDt)", "->where($column, '<=', $toDt)",
]), "日期范围闭区间过滤（含起止日）")

# ---------- CSV 导出边界 ----------
export_method = controller[controller.find("function export"):]
check(has_all(export_method, [
    "Response::create", "text/csv; charset=utf-8", "Content-Disposition",
    "attachment; filename=", "no-store", "X-Request-Id",
]), "导出控制器返回 CSV 流 + attachment/Content-Type/no-store")
check("ApiResponse::success" not in export_method and "ApiResponse::error" not in export_method,
      "导出成功响应为显式非 Envelope 例外（错误仍由异常处理返回 JSON Envelope）")
check(has_all(service, ["'report.export'", "'report'", "row_count"]),
      "导出成功写审计 report.export（object_type=report，记录行数）")
check(has_all(service, ["fputcsv", "\\xEF\\xBB\\xBF", "php://temp"]),
      "CSV 使用 UTF-8 BOM + 表头输出，不落临时文件")
links_fn = service[service.find("private function exportLinks"): service.find("private function exportImports")]
check("'link_url'" not in links_fn and "'link_code'" not in links_fn,
      "外链 CSV 导出不包含 link_url/link_code（避免真实外链泄露）")
biji_fn = service[service.find("private function exportBiji"): service.find("private function collectExport")]
check("raw_payload" not in biji_fn and "content_text" not in biji_fn,
      "得到大脑 CSV 导出不包含 raw_payload/content_text")
order_fn = service[service.find("private function exportOrders"): service.find("private function exportMembership")]
check("centsFromDecimal" in order_fn, "订单 CSV 导出金额为整数分 amount_cents")
check("status" in service and "exportStatuses" in service, "导出 status 筛选按报表类型校验枚举")

# ---------- 迁移 ----------
check(has_all(migration, [
    "CREATE TABLE IF NOT EXISTS `stat_daily`", "uk_stat_daily",
    "`stat_date`, `metric`, `dimension`, `dimension_key`", "`value` BIGINT",
    "CREATE TABLE IF NOT EXISTS `knowledge_item`", "uk_knowledge_item_note_id",
    "INSERT IGNORE INTO `schema_migrations`",
]), "迁移幂等创建 stat_daily/knowledge_item、唯一键并登记 schema_migrations")
check("`app_id`" not in migration and "`tenant_id`" not in migration,
      "阶段 2 报表迁移不含 app_id/tenant_id")
check("DROP TABLE" not in migration.upper() and "TRUNCATE" not in migration.upper(),
      "迁移不含 DROP/TRUNCATE")

# ---------- 失败用例测试覆盖 ----------
check(has_all(failure_test, [
    "ReportService", "p2ExpectField", "40301", "40001", "40002",
    "1970-01-01", "366", "metrics", "granularity", "report", "status",
    "report.export", "CSV", "week", "month",
]), "failure_cases.php 覆盖越权/非法参数/超大跨度/空数据/导出审计失败用例")

print(f"\np2_report 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
