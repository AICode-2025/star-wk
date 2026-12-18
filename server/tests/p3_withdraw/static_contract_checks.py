#!/usr/bin/env python3
"""阶段 3 · p3_withdraw 静态契约核对（无需 PHP/MySQL）。

基线：contracts/admin.yaml、openapi.yaml 当前版本（D-020）。
覆盖：
  1) 契约基线（0.6.0/1.6.0-stage3 已含提现/分润/对账重试端点，P3-01 已关闭）
  2) 迁移 0014 幂等/无 app_id/无 DROP·TRUNCATE/金额 decimal(10,2)/唯一键/登记 schema_migrations
  3) 路由与权限映射（withdraw.approve / reconcile.manage；未扩给默认非超管角色）
  4) 提现状态机、原子条件更新/版本锁、幂等键+请求哈希、mock 显式开关、账号掩码、二次确认、审计
  5) 分润整数分（intdiv/余数归平台/无浮点）、幂等唯一键、退款/关闭冲正挂接
  6) 日对账任务/重试/stat_daily 资金指标/命令注册
  7) 失败用例文件覆盖负金额/重复打款/越权/并发/非法状态跃迁
用法：python3 server/tests/p3_withdraw/static_contract_checks.py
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
openapi = read(ROOT / "openapi.yaml")
readme_text = read(ROOT / "contracts/README.md")
def contract_version(row_prefix: str) -> str:
    for line in readme_text.splitlines():
        if line.startswith(row_prefix):
            m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", line)
            return m.group(1) if m else ""
    return ""
admin_version = contract_version("| `contracts/admin.yaml`")
openapi_version = contract_version("| `../openapi.yaml`")
pending_doc = read(ROOT / "docs/02-进度&过程管理文档/待决事项.md")
route = read(SERVER / "route/app.php")
perm = read(SERVER / "app/middleware/AdminPermission.php")
seed_data = read(SERVER / "app/support/AdminSeedData.php")
db_seed = read(SERVER / "app/command/DbSeed.php")
console = read(SERVER / "config/console.php")
withdraw_cfg = read(SERVER / "config/withdraw.php")
withdraw_svc = read(SERVER / "app/service/WithdrawService.php")
rebate_svc = read(SERVER / "app/service/RebateService.php")
finance_svc = read(SERVER / "app/service/FinanceReconcileService.php")
withdraw_ctrl = read(SERVER / "app/admin/controller/Withdraw.php")
rebate_ctrl = read(SERVER / "app/admin/controller/Rebate.php")
api_withdraw_ctrl = read(SERVER / "app/api/controller/Withdraw.php")
reconcile_ctrl = read(SERVER / "app/admin/controller/ReconcileDiff.php")
payment_svc = read(SERVER / "app/service/PaymentService.php")
order_svc = read(SERVER / "app/service/AdminOrderService.php")
migration = read(SERVER / "database/migrations/20261217_0014_create_p3_withdraw_tables.sql")
failure_test = read(SERVER / "tests/p3_withdraw/failure_cases.php")
channel_iface = read(SERVER / "app/payment/WithdrawChannel.php")
mock_channel = read(SERVER / "app/payment/MockWithdrawChannel.php")
command = read(SERVER / "app/command/FinanceReconcile.php")
rate_limit_cfg = read(SERVER / "config/rate_limit.php")
rate_limit_mw = read(SERVER / "app/middleware/ApiRateLimit.php")
rate_limit_svc = read(SERVER / "app/service/RateLimitService.php")
api_response = read(SERVER / "app/support/ApiResponse.php")
env_example = read(SERVER / ".env.example")
cors_mw = read(SERVER / "app/middleware/Cors.php")

# ---------- 1. 基线契约与缺口登记 ----------
check(bool(admin_version) and re.search(rf"^  version: {re.escape(admin_version)}\s*$", contract, re.M) is not None,
      f"基线管理端契约 contracts/admin.yaml 为 {admin_version or '缺失'}")
check(bool(openapi_version) and re.search(rf"^  version: {re.escape(openapi_version)}\s*$", openapi, re.M) is not None,
      f"基线 C 端契约 openapi.yaml 为 {openapi_version or '缺失'}")
check(has_all(contract, ["  /withdrawals:", "  /withdrawals/{withdraw_id}/pay:", "  /rebates:", "  /reconcile-diffs/{diff_id}/retry:"])
      and "  /withdrawals:" in openapi,
      f"契约 {admin_version}/{openapi_version} 含提现/分润/对账重试端点（D-020）")
check(has_all(pending_doc, ["P3-01", "P3-02", "P3-03", "已按 A 关闭（D-020）"]),
      "待决事项 P3-01 已关闭，P3-02/P3-03 保留待确认")
check(has_all(contract, ["withdraw.approve", "reconcile.manage"]),
      "契约已存在 withdraw.approve 与 reconcile.manage 权限码")

# ---------- 2. 文件与迁移 ----------
for rel in [
    "app/service/WithdrawService.php",
    "app/service/RebateService.php",
    "app/service/FinanceReconcileService.php",
    "app/admin/controller/Withdraw.php",
    "app/admin/controller/Rebate.php",
    "app/api/controller/Withdraw.php",
    "app/command/FinanceReconcile.php",
    "app/payment/WithdrawChannel.php",
    "app/payment/MockWithdrawChannel.php",
    "config/withdraw.php",
    "database/migrations/20261217_0014_create_p3_withdraw_tables.sql",
    "tests/p3_withdraw/failure_cases.php",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

for table in ["withdraw_apply", "withdraw_transfer", "rebate_record", "reconcile_task", "reconcile_diff_retry"]:
    check(f"CREATE TABLE IF NOT EXISTS `{table}`" in migration, f"迁移幂等创建表 {table}")
check("uk_withdraw_no" in migration and "uk_withdraw_user_idem" in migration,
      "withdraw_apply 唯一键：withdraw_no、(user_id, idempotency_key)")
check("uk_withdraw_transfer_attempt" in migration and "(`withdraw_id`, `attempt`)" in migration,
      "withdraw_transfer 唯一键 (withdraw_id, attempt) 防重复打款")
check("uk_rebate_order_beneficiary_direction" in migration
      and "(`order_id`, `beneficiary_type`, `direction`)" in migration,
      "rebate_record 唯一键 (order_id, beneficiary_type, direction) 保证结算/冲正幂等")
check("uk_reconcile_task_attempt" in migration and "uk_reconcile_diff_retry_attempt" in migration,
      "reconcile_task / reconcile_diff_retry 唯一键保证重跑/重试幂等")
check("DECIMAL(10,2)" in migration and "`amount` DECIMAL(10,2)" in migration,
      "库表金额使用 DECIMAL(10,2)")
check("`app_id`" not in migration and "`tenant_id`" not in migration,
      "阶段 3 迁移不含 app_id/tenant_id")
check("DROP TABLE" not in migration.upper() and "TRUNCATE" not in migration.upper(),
      "阶段 3 迁移不含 DROP/TRUNCATE")
check("INSERT IGNORE INTO `schema_migrations`" in migration
      and "20261217_0014_create_p3_withdraw_tables" in migration,
      "阶段 3 迁移登记 schema_migrations")
migration_files = sorted(p.name for p in (SERVER / "database/migrations").glob("20261217_0014_*.sql"))
check(migration_files == ["20261217_0014_create_p3_withdraw_tables.sql"]
      and "20261217_0014_create_p3_withdraw_tables" in migration,
      "迁移版本号 0014 单个文件且未与既有 0001~0013 冲突")

# ---------- 3. 路由与权限 ----------
check(has_all(route, [
    "api/withdrawals", "Withdraw@create", "Withdraw@index",
    "withdrawals", "Withdraw@index", "Withdraw@show",
    "withdrawals/<withdraw_id>/approve", "Withdraw@approve",
    "withdrawals/<withdraw_id>/reject", "Withdraw@reject",
    "withdrawals/<withdraw_id>/pay", "Withdraw@pay",
    "rebates", "Rebate@index", "Rebate@show",
    "reconcile-diffs/<diff_id>/retry", "ReconcileDiff@retry",
]), "route/app.php 注册提现/分润/对账重试路由")
create_route = re.search(r"Route::post\('api/withdrawals'[^;]+;", route)
index_route = re.search(r"Route::get\('api/withdrawals'[^;]+;", route)
check(create_route is not None
      and "ApiRateLimit::class" in create_route.group(0)
      and "ApiAuth::class" in create_route.group(0),
      "C 端提现申请（POST /api/withdrawals）挂 ApiRateLimit + ApiAuth")
check(index_route is not None
      and "ApiRateLimit::class" in index_route.group(0)
      and "ApiAuth::class" in index_route.group(0),
      "C 端我的提现（GET /api/withdrawals）挂 ApiRateLimit + ApiAuth")
for ep in ["approve", "reject", "pay"]:
    check(re.search(rf"\['POST',\s*'#\^adminapi/withdrawals/\\d\+/{ep}\$#',\s*'withdraw\.approve'\]", perm) is not None,
          f"AdminPermission 映射 POST /withdrawals/:id/{ep} → withdraw.approve")
check(re.search(r"\['GET',\s*'#\^adminapi/withdrawals\$#',\s*'withdraw\.approve'\]", perm) is not None,
      "AdminPermission 映射 GET /withdrawals → withdraw.approve")
check(re.search(r"\['GET',\s*'#\^adminapi/rebates\$#',\s*'withdraw\.approve'\]", perm) is not None,
      "AdminPermission 映射 GET /rebates → withdraw.approve")
check(re.search(r"\['POST',\s*'#\^adminapi/reconcile-diffs/\\d\+/retry\$#',\s*'reconcile\.manage'\]", perm) is not None,
      "AdminPermission 映射 POST /reconcile-diffs/:id/retry → reconcile.manage")
check("'withdraw.approve'" in seed_data and "withdraw.approve" in seed_data,
      "权限种子包含 withdraw.approve")
roles_pos = seed_data.find("public static function roles")
operator_pos = seed_data.find("'name'        => self::ROLE_OPERATOR", roles_pos)
operator_block = seed_data[operator_pos:] if roles_pos >= 0 and operator_pos >= 0 else ""
check("withdraw.approve" not in operator_block and operator_block != "",
      "withdraw.approve 未扩给运营角色（默认仅超管，D-022 角色收敛为超管/运营）")
check("withdraw.approve" in contract and "reconcile.manage" in contract
      and "finance.manage" not in contract and "settlement.manage" not in contract,
      "阶段 3 未新增契约权限码（提现/分润复用 withdraw.approve，对账复用 reconcile.manage）")

# ---------- 4. 提现服务 ----------
check(has_all(withdraw_svc, [
    "STATUS_ENUM = ['pending_review', 'approved', 'rejected', 'paying', 'succeeded', 'failed']",
    "public function apply", "public function approve", "public function reject", "public function pay",
]), "WithdrawService 覆盖申请/通过/驳回/打款与 6 状态")
check(has_all(withdraw_svc, ["pending_review", "approved", "paying", "succeeded", "failed", "rejected"]),
      "提现状态机：申请→审核→打款中→成功/失败")
check("->where('status', 'pending_review')" in withdraw_svc
      and "->where('version', (int) $row['version'])" in withdraw_svc
      and "->where('status', 'approved')" in withdraw_svc
      and "->where('status', 'paying')" in withdraw_svc,
      "状态迁移使用 status + version 原子条件更新（并发保护）")
check(has_all(withdraw_svc, [
    "idempotency_key", "request_hash", "hash_equals", "Idempotency-Key 冲突",
    "isDuplicateKey",
]), "申请幂等：Idempotency-Key + 请求哈希冲突检测 + 唯一键兜底")
check(has_all(withdraw_svc, ["$this->requireConfirm($data)", "confirm=true 二次确认"]),
      "审核通过/驳回/打款均要求 confirm=true 二次确认")
check(has_all(withdraw_svc, [
    "'withdraw.apply'", "'withdraw.approve'", "'withdraw.reject'", "'withdraw.pay'",
]), "提现全流程写审计（apply/approve/reject/pay）")
check(has_all(withdraw_svc, ["mockChannelEnabled", "config('withdraw.mock_channel'", "WITHDRAW_MOCK_CHANNEL"]),
      "打款渠道 mock 受显式配置开关控制")
check(has_all(withdraw_cfg, ["WITHDRAW_MOCK_CHANNEL', false", "WITHDRAW_MIN_CENTS", "WITHDRAW_FEE_BPS", "PROFIT_CREATOR_RATE_BPS"]),
      "config/withdraw.php 开关默认 false、默认值走 env 无硬编码密钥")
check("maskAccount" in withdraw_svc and "str_repeat('*'" in withdraw_svc and "'account_no'          => $this->maskAccount" in withdraw_svc,
      "提现账号掩码输出，不返回明文")
check("InputValidator::centsFromDecimal" in withdraw_svc and "InputValidator::decimalFromCents" in withdraw_svc,
      "接口整数分 ↔ 库表 decimal(10,2) 转换")
check("(float)" not in withdraw_svc and "floatval(" not in withdraw_svc and "number_format(" not in withdraw_svc,
      "WithdrawService 不使用浮点金额运算")
check("Db::startTrans" in withdraw_svc and "withdraw_transfer" in withdraw_svc and "attempt" in withdraw_svc,
      "打款阶段用事务 + withdraw_transfer 唯一 attempt 留痕")
check("仅已审核通过的提现可打款" in withdraw_svc and "防重复打款" in withdraw_svc,
      "重复打款/非 approved 状态被拒绝")
check(has_all(withdraw_svc, ["可提现余额不足", "提现金额低于最低提现额", "amount_cents 必填"]),
      "提现金额/余额/最低额校验失败用例")
check(has_all(withdraw_svc, ["listMine", "availableBalanceCents", "rebate_record", "direction', 'settle"]),
      "可提现余额按有效分润结算扣除占用，C 端只能查看本人提现")
check(has_all(channel_iface, ["interface WithdrawChannel", "public function transfer"]),
      "WithdrawChannel 接口抽象打款渠道")
check(has_all(mock_channel, ["implements WithdrawChannel", "mock_channel_rejected", "FAIL"]),
      "MockWithdrawChannel 受开关调用且支持失败分支")
check(has_all(withdraw_ctrl, ["function index", "function show", "function approve", "function reject", "function pay", "AdminContext::get"]),
      "管理端 Withdraw 控制器覆盖列表/详情/审核/驳回/打款")
check(has_all(api_withdraw_ctrl, ["UserContext::get", "idempotency-key", "function create", "function index"]),
      "C 端 Withdraw 控制器使用 JWT 用户与 Idempotency-Key")

# ---------- 5. 分润 ----------
check(has_all(rebate_svc, [
    "public function settleForOrder", "public function reverseForOrder", "public function list", "public function detail",
]), "RebateService 覆盖结算/冲正/列表/详情")
check("intdiv($amountCents * $creatorBps, 10000)" in rebate_svc
      and "$platformCents = $amountCents - $creatorCents" in rebate_svc,
      "分润按整数分计算且余数归平台（总额守恒）")
check("INSERT IGNORE INTO `rebate_record`" in rebate_svc
      and "'settle', 'active'" in rebate_svc and "'reversal', 'active'" in rebate_svc,
      "分润结算/冲正使用 INSERT IGNORE 幂等")
check("->where('status', 'active')" in rebate_svc and "'status'      => 'reversed'" in rebate_svc
      and "'reversal_of'" in rebate_svc,
      "退款/关闭冲正：原结算置 reversed 并写 reversal_of 记录")
check("'creator', 'platform'" in rebate_svc and "resource.extra.creator_user_id" in rebate_svc,
      "创作者/平台分成与创作者来源可追溯（extra.creator_user_id）")
check("(float)" not in rebate_svc and "floatval(" not in rebate_svc and "number_format(" not in rebate_svc,
      "RebateService 不使用浮点金额运算")
check("(new RebateService())->settleForOrder($orderId)" in payment_svc
      and payment_svc.count("settleForOrder($orderId)") >= 2,
      "支付履约事务内挂接分润结算（含重复履约分支幂等）")
check("(new RebateService())->reverseForOrder($orderId, 'refund')" in order_svc
      and "(new RebateService())->reverseForOrder($orderId, 'close')" in order_svc,
      "退款成功与订单关闭挂接分润冲正")
check(has_all(rebate_ctrl, ["function index", "function show"]), "管理端 Rebate 控制器查询分润明细")

# ---------- 6. 对账 ----------
check(has_all(finance_svc, [
    "public function runDaily", "public function retryDiff", "public function writeFinanceStats",
    "ReconcileService", "reconcile_task", "reconcile_diff_retry",
]), "FinanceReconcileService 覆盖日对账任务/差异重试/stat_daily 资金指标")
check("stat_daily" in finance_svc and "ON DUPLICATE KEY UPDATE" in finance_svc,
      "资金指标复用既有 stat_daily 并按唯一键 upsert（可重跑纠偏）")
check(has_all(finance_svc, [
    "rebate_settle_amount_cents", "rebate_reversal_amount_cents",
    "withdraw_succeeded_amount_cents", "withdraw_pending_count",
]), "资金指标覆盖分润结算/冲正、提现成功金额/笔数、待处理提现数")
check(has_all(finance_svc, ["'reconcile.run'", "'reconcile.retry'", "pay_reconcile_diff", "仅 pending 差异可重试"]),
      "对账任务/重试写审计且仅 pending 差异可重试")
check("RUNNABLE_PROVIDERS = ['wechat']" in finance_svc and "当前仅支持 wechat" in finance_svc,
      "日对账当前仅支持 wechat（支付宝范围待 P3-03，不臆造渠道账单）")
check("finance:reconcile" in console and "FinanceReconcile::class" in console,
      "console.php 注册 finance:reconcile 命令")
check(has_all(command, ["finance:reconcile", "runDaily", "--date", "--provider"]),
      "FinanceReconcile 命令支持 --date/--provider 并输出指标")
check("FinanceReconcileService" in reconcile_ctrl and "function retry" in reconcile_ctrl,
      "ReconcileDiff 控制器新增 retry 方法")

# ---------- 7. 种子与失败用例 ----------
check(has_all(db_seed, ["withdraw_min_cents", "withdraw_fee_bps", "profit_share_config"]),
      "DbSeed 幂等补缺提现/分润默认设置")
check(has_all(failure_test, [
    "负金额提现被拒绝", "零金额提现被拒绝", "低于最低提现额", "超过可提现余额",
    "Idempotency-Key", "缺少 confirm=true", "未审核通过直接打款",
    "重复审核被拒绝", "重复打款被拒绝", "并发版本冲突", "mock 开关关闭",
    "打款失败", "审核驳回", "分润整数分拆分", "退款冲正", "日对账任务",
    "差异重试", "reconcile.retry", "withdraw.approve", "403/40301",
]), "failure_cases.php 覆盖负金额/重复打款/越权/并发/非法状态跃迁/分润/对账失败用例")

# ---------- 8. C 端提现限流（P1-1：契约 429/42901） ----------
withdrawal_scope = re.search(r"'withdrawal'\s*=>\s*\[(.*?)\]", rate_limit_cfg, re.S)
check(withdrawal_scope is not None
      and "RATE_LIMIT_WITHDRAW_MAX" in withdrawal_scope.group(1)
      and "RATE_LIMIT_WITHDRAW_WINDOW" in withdrawal_scope.group(1),
      "rate_limit.php 配置 withdrawal 作用域（env 可配阈值/窗口）")
max_default = re.search(r"env\('RATE_LIMIT_WITHDRAW_MAX',\s*(\d+)\)", rate_limit_cfg)
window_default = re.search(r"env\('RATE_LIMIT_WITHDRAW_WINDOW',\s*(\d+)\)", rate_limit_cfg)
check(max_default is not None and window_default is not None
      and int(max_default.group(1)) >= 1 and int(window_default.group(1)) >= 1,
      "withdrawal 作用域默认阈值/窗口为正整数（默认值合理）")
check("'withdrawal'" in rate_limit_mw and "api/withdrawals" in rate_limit_mw,
      "ApiRateLimit 将 /api/withdrawals 映射到 withdrawal 作用域")
check(all(k in env_example for k in ["RATE_LIMIT_WITHDRAW_MAX", "RATE_LIMIT_WITHDRAW_WINDOW"]),
      ".env.example 提供 RATE_LIMIT_WITHDRAW_MAX/WINDOW 占位")
check("ApiResponse::error(42901, '请求过于频繁', 429, null, $headers)" in rate_limit_mw
      and "$headers['Retry-After'] = (string) $result['retry_after'];" in rate_limit_mw,
      "超限返回 429/42901 统一信封并附带 Retry-After")
check(has_all(rate_limit_svc, [
    "'X-RateLimit-Limit'", "'X-RateLimit-Remaining'", "'X-RateLimit-Reset'",
]), "限流响应输出 X-RateLimit-Limit/Remaining/Reset 头")
check(has_all(api_response, [
    "'code'", "'message'", "'data'", "'request_id'", "Response::create($body, 'json', $httpStatus)",
]), "429 响应结构为统一信封 {code,message,data,request_id} + HTTP 状态码")
check(has_all(cors_mw, ["Retry-After", "X-RateLimit-Limit", "X-RateLimit-Remaining", "X-RateLimit-Reset"]),
      "CORS 暴露限流响应头（Retry-After/X-RateLimit-*）")
withdraw_openapi = ""
if "  /withdrawals:" in openapi and "  /copyright/complaints:" in openapi:
    withdraw_openapi = openapi.split("  /withdrawals:", 1)[1].split("  /copyright/complaints:", 1)[0]
check(withdraw_openapi.count('"429":') == 2 and withdraw_openapi.count("TooManyRequests") == 2,
      "契约 /withdrawals POST/GET 均声明 429/TooManyRequests（openapi 1.6.0-stage3 只读未改）")
check(has_all(failure_test, [
    "withdrawal 作用域", "429/42901", "Retry-After", "X-RateLimit-Limit", "request_id",
]), "failure_cases.php 覆盖 withdrawal 作用域与 429/42901 响应结构失败用例")

print(f"\np3_withdraw 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
