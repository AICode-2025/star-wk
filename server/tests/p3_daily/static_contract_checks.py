#!/usr/bin/env python3
"""阶段 3 · p3_daily 静态契约核对（无需 PHP/MySQL）。

基线：contracts/admin.yaml 当前版本。
覆盖：
  1) 契约 GET /reports/daily、GET /reports/daily/export 与 DailyReport* schema
  2) 路由与权限映射（report.view，复用不新增权限码）
  3) 日报业务/资金/对账/版权/运维字段与整数分、stat_daily 优先 + 实时补算
  4) 日期默认昨日、Asia/Shanghai、非法日期 422/40001
  5) CSV 非 Envelope、daily_report_<date>.csv、report.daily_export 审计与上限
  6) 失败用例覆盖与待决 P3-06 登记
用法：python3 server/tests/p3_daily/static_contract_checks.py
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
readme_text = read(ROOT / "contracts/README.md")
admin_version = ""
for _line in readme_text.splitlines():
    if _line.startswith("| `contracts/admin.yaml`"):
        _m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", _line)
        admin_version = _m.group(1) if _m else ""
        break
pending_doc = read(ROOT / "docs/02-进度&过程管理文档/待决事项.md")
route = read(SERVER / "route/app.php")
perm = read(SERVER / "app/middleware/AdminPermission.php")
seed_data = read(SERVER / "app/support/AdminSeedData.php")
service = read(SERVER / "app/service/ReportService.php")
controller = read(SERVER / "app/admin/controller/Report.php")
failure_test = read(SERVER / "tests/p3_daily/failure_cases.php")

# ---------- 1. 契约基线 ----------
check(bool(admin_version) and re.search(rf"^  version: {re.escape(admin_version)}\s*$", contract, re.M) is not None,
      f"契约基线 contracts/admin.yaml 为 {admin_version or '缺失'}")
check(has_all(contract, [
    "/reports/daily:", "/reports/daily/export:",
    "operationId: dailyReport", "operationId: dailyReportExport",
]), "契约含 GET /reports/daily 与 GET /reports/daily/export")
for path in ["/reports/daily:", "/reports/daily/export:"]:
    idx = contract.find(path)
    block = contract[idx: idx + 2200] if idx >= 0 else ""
    check("x-permission: report.view" in block, f"{path} 声明 x-permission: report.view")
idx = contract.find("/reports/daily/export:")
block = contract[idx: idx + 1600] if idx >= 0 else ""
check(has_all(block, ["x-protocol: csv", "daily_report_<date>.csv"]), "日报导出声明 csv 协议与文件名 daily_report_<date>.csv")
check(has_all(contract, [
    "DailyReportBusiness:", "DailyReportFinance:", "DailyReportReconcile:",
    "DailyReportCopyright:", "DailyReportOps:", "DailyReport:", "DailyReportResponse:",
]), "契约含 DailyReport* schema")
check("        - report.daily_export" in contract, "契约 AuditAction 枚举包含 report.daily_export")

schema_start = contract.find("    DailyReport:")
schema_block = contract[schema_start: schema_start + 4200] if schema_start >= 0 else ""
daily_fields = [
    "report_date", "timezone", "generated_at", "business", "finance",
    "reconcile", "copyright", "ops",
]
check(all(f"{f}:" in schema_block for f in daily_fields), "DailyReport 字段齐全（report_date/timezone/generated_at/五分组）")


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
      "ReportMetric 枚举与 ReportService::METRICS 一致（含 5 个阶段 3 资金指标）",
      ",".join(php_const_list("METRICS")))

# ---------- 2. 路由与权限 ----------
check(has_all(route, [
    "reports/daily/export", "Report@dailyExport",
    "reports/daily'", "Report@daily'",
]), "route/app.php 注册日报与日报导出路由并指向 Report 控制器")
check(re.search(r"\['GET',\s*'#\^adminapi/reports/daily\$#',\s*'report\.view'\]", perm) is not None,
      "AdminPermission 映射 GET /reports/daily → report.view")
check(re.search(r"\['GET',\s*'#\^adminapi/reports/daily/export\$#',\s*'report\.view'\]", perm) is not None,
      "AdminPermission 映射 GET /reports/daily/export → report.view")
check("'report.view'" in seed_data, "权限种子包含 report.view（日报复用不新增权限码）")
check("report.daily_export" not in seed_data, "未在权限种子错误新增 report.daily_export 权限码")

# ---------- 3. 服务字段与口径 ----------
business_keys = [
    "resources_created", "resources_published", "users_new",
    "orders_paid_count", "orders_paid_amount_cents", "memberships_activated",
    "imports_succeeded", "imports_failed", "links_invalid",
]
finance_keys = [
    "rebate_settle_amount_cents", "rebate_reversal_amount_cents",
    "withdraw_succeeded_amount_cents", "withdraw_succeeded_count", "withdraw_pending_count",
]
reconcile_keys = ["tasks_total", "tasks_failed", "diffs_pending", "diffs_created"]
copyright_keys = ["requests_open", "requests_overdue_48h", "temp_takedown_count", "confirmed_count"]
ops_keys = ["alerts", "slow_query_count"]

for group, keys in [
    ("business", business_keys),
    ("finance", finance_keys),
    ("reconcile", reconcile_keys),
    ("copyright", copyright_keys),
    ("ops", ops_keys),
]:
    missing = [k for k in keys if f"'{k}'" not in service]
    check(missing == [], f"日报 {group} 字段完整", ",".join(missing))

check(has_all(service, ["public function dailyReport", "public function dailyExport"]),
      "ReportService 提供 dailyReport 与 dailyExport")
check(has_all(service, ["self::METRICS", "realtimeDailyMetrics", "applyStatDailyOverride", "stat_daily"]),
      "日报复用实时口径与 stat_daily 优先覆盖（缺失实时补算）")
check(has_all(service, [
    "DATE(`settled_at`)", "DATE(`created_at`)", "DATE(`paid_at`)", "actual_amount",
    "pending_review", "approved", "paying",
]), "资金指标实时补算与 FinanceReconcileService 口径一致（结算/冲正/提现成功/待处理）")
check(has_all(service, ["reconcile_task", "pay_reconcile_diff", "biz_date"]),
      "对账指标读取 reconcile_task 与 pay_reconcile_diff")
check(has_all(service, ["takedown_request", "sla_deadline_at", "information_schema.tables"]),
      "版权指标读取 takedown_request 且表未迁移时安全降级")
check(has_all(service, ["'slow_query_count'", "null", "'alerts'"]),
      "运维指标缺来源：slow_query_count 为 null、alerts 为 0")
check(has_all(service, ["'Asia/Shanghai'", "modify('-1 day')", "parseDate($dateRaw, 'date')"]),
      "日报时区固定 Asia/Shanghai、date 省略默认昨日、非法日期 422/40001")
check(has_all(service, ["InputValidator::failField('date'", "parseDate(mixed $value, string $field)"]),
      "非法 date 通过 InputValidator 返回 422/40001 与 data.fields.date")
check("(float)" not in service and "floatval(" not in service and "number_format(" not in service,
      "ReportService 不使用浮点金额运算/格式化")
check(has_all(service, ["'report.daily_export'", "'report'", "'row_count'", "EXPORT_LIMIT"]),
      "日报导出写审计 report.daily_export 并遵守导出行上限")
check(has_all(service, ["daily_report_{$", "fputcsv", "\\xEF\\xBB\\xBF"]),
      "日报 CSV 使用 daily_report_<date>.csv、UTF-8 BOM 与 fputcsv")
check("complainant_contact" not in service and "complainant_name" not in service,
      "日报实现不读取/输出投诉人联系方式明文")
check("storage_key" not in service and "api_v3_key" not in service and "password" not in service.lower(),
      "日报实现不暴露密钥/原始存储地址")

# ---------- 4. 控制器与 CSV 边界 ----------
check(has_all(controller, ["function daily", "function dailyExport"]),
      "Report 控制器新增 daily 与 dailyExport")
daily_export_fn = controller[controller.find("function dailyExport"):] if "function dailyExport" in controller else ""
check(has_all(daily_export_fn, [
    "AdminContext::get()", "Response::create", "text/csv; charset=utf-8",
    "Content-Disposition", "attachment; filename=", "no-store", "X-Request-Id",
]), "dailyExport 返回 CSV 流 + attachment/Content-Type/no-store")
check("ApiResponse::success" not in daily_export_fn and "ApiResponse::error" not in daily_export_fn,
      "日报导出成功响应为显式非 Envelope 例外（错误仍由异常处理返回 JSON Envelope）")

# ---------- 5. 失败用例与待决 ----------
check(has_all(failure_test, [
    "ReportService", "p3dExpectField", "40301", "40001",
    "1970-01-01", "date", "report.view", "daily", "report.daily_export",
    "CSV", "stat_daily", "slow_query_count", "Asia/Shanghai",
]), "failure_cases.php 覆盖越权/非法日期/空数据/stat_daily/导出审计失败用例")
check(has_all(pending_doc, ["P3-06", "p3_daily"]),
      "待决事项追加 p3_daily 实现口径（P3-06）")

print(f"\np3_daily 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
