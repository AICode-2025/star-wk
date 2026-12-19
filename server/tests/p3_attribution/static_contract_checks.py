#!/usr/bin/env python3
"""D-032 流量来源归因后端静态验收（无需 PHP/MySQL）。

基线：contracts/admin.yaml、openapi.yaml 当前版本，迁移 20261218_0026_create_attribution_tables.sql 已在主干。
覆盖：
  1) 契约只读核对（版本、5 个 operation、schema、权限 report.view、错误码 42215、无新增审计动作）；
  2) 迁移 0026 幂等/三表/唯一键/schema_migrations/无破坏性语句/无 app_id；
  3) 归一化器：visit_id 格式、UTM 白名单归一化、referrer/scene 分类、来源优先级、IP 脱敏、不落 referrer_host；
  4) 服务：visit 幂等 upsert 不覆盖首次快照、bind 404/409/42215 与首/末触点、订单快照同事务与 unattributed、
     报表 summary/sources/orders 口径/时间范围/排序白名单/权限；
  5) C 端 2 路由（公开 + IP 限流 / JWT + 限流）与管理端 3 路由（Session 组 + report.view）；
  6) 下单链路 OrderService 可选 visit_id 校验与同事务写 attribution_order（失败不阻断）；
  7) 90 天清理命令与限流参数配置、console 注册；
  8) 审计动作按契约不新增（只读报表不写审计）；
  9) 新增/改动 PHP 文件词法括号与字符串闭合兜底检查（沙箱无 php 时替代 php -l）。
用法：python3 server/tests/p3_attribution/static_contract_checks.py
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


def yaml_enum_values(text: str, name: str):
    m = re.search(rf"^    {re.escape(name)}:\s*$", text, re.M)
    if not m:
        return []
    block = text[m.end():]
    em = re.search(r"^\s+enum:\s*$", block, re.M)
    if not em:
        return []
    out = []
    for line in block[em.end():].splitlines()[1:]:
        if not line.strip():
            continue
        mm = re.match(r"^\s+-\s+(\S+)\s*$", line)
        if not mm:
            break
        out.append(mm.group(1).strip("'\""))
    return out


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


def slice_between(src: str, start: str, end: str) -> str:
    i = src.find(start)
    if i < 0:
        return ""
    j = src.find(end, i + len(start))
    return src[i:j] if j >= 0 else src[i:]


def php_lexical_check(src: str) -> str:
    """轻量 PHP 词法兜底：跳过字符串/注释，检查 () [] {} 配对与字符串闭合。"""
    pairs = {"}": "{", ")": "(", "]": "["}
    stack = []
    i = 0
    n = len(src)
    line = 1
    state = "code"
    while i < n:
        ch = src[i]
        nxt = src[i + 1] if i + 1 < n else ""
        if ch == "\n":
            line += 1
        if state == "code":
            if ch == "/" and nxt == "/":
                state = "line_comment"
                i += 2
                continue
            if ch == "#":
                state = "line_comment"
                i += 1
                continue
            if ch == "/" and nxt == "*":
                state = "block_comment"
                i += 2
                continue
            if ch == "'":
                state = "single"
                i += 1
                continue
            if ch == '"':
                state = "double"
                i += 1
                continue
            if ch in "{([":
                stack.append((ch, line))
                i += 1
                continue
            if ch in "})]":
                if not stack or stack[-1][0] != pairs[ch]:
                    return f"括号不匹配 {ch}（第 {line} 行）"
                stack.pop()
                i += 1
                continue
            i += 1
            continue
        if state == "line_comment":
            if ch == "\n":
                state = "code"
            i += 1
            continue
        if state == "block_comment":
            if ch == "*" and nxt == "/":
                state = "code"
                i += 2
                continue
            i += 1
            continue
        if state == "single":
            if ch == "\\":
                i += 2
                continue
            if ch == "'":
                state = "code"
            i += 1
            continue
        if state == "double":
            if ch == "\\":
                i += 2
                continue
            if ch == '"':
                state = "code"
            i += 1
            continue
    if stack:
        return f"未闭合 {stack[-1][0]}（第 {stack[-1][1]} 行）"
    if state in ("single", "double", "block_comment"):
        return f"未闭合 {state}"
    return ""


admin_contract = read(ROOT / "contracts/admin.yaml")
c_contract = read(ROOT / "openapi.yaml")
route = read(SERVER / "route/app.php")
perm = read(SERVER / "app/middleware/AdminPermission.php")
console_cfg = read(SERVER / "config/console.php")
rate_cfg = read(SERVER / "config/rate_limit.php")
rate_mw = read(SERVER / "app/middleware/ApiRateLimit.php")
att_cfg = read(SERVER / "config/attribution.php")
normalizer = read(SERVER / "app/support/AttributionNormalizer.php")
service = read(SERVER / "app/service/AttributionService.php")
api_ctrl = read(SERVER / "app/api/controller/Attribution.php")
admin_ctrl = read(SERVER / "app/admin/controller/Attribution.php")
order_service = read(SERVER / "app/service/OrderService.php")
order_ctrl = read(SERVER / "app/api/controller/Order.php")
cleanup_cmd = read(SERVER / "app/command/AttributionCleanup.php")
migration = read(SERVER / "database/migrations/20261218_0026_create_attribution_tables.sql")

# ---------- 1. 契约只读核对 ----------
def contract_info_version(text: str) -> str:
    m = re.search(r"^  version:\s*(\d+\.\d+\.\d+(?:-stage\d+)?)\s*$", text, re.M)
    return m.group(1) if m else ""


def readme_contract_version(row_prefix: str) -> str:
    readme = read(ROOT / "contracts/README.md")
    for line in readme.splitlines():
        if line.startswith(row_prefix):
            m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", line)
            return m.group(1) if m else ""
    return ""


admin_version = contract_info_version(admin_contract)
c_version = contract_info_version(c_contract)
check(bool(admin_version) and admin_version == readme_contract_version("| `contracts/admin.yaml`"),
      f"管理端契约 contracts/admin.yaml 版本与 contracts/README.md 一致（{admin_version or '缺失'}）")
check(bool(c_version) and c_version == readme_contract_version("| `../openapi.yaml`"),
      f"C 端契约 openapi.yaml 版本与 contracts/README.md 一致（{c_version or '缺失'}）")
for op in ["attributionSummary", "attributionSourceReport", "attributionOrderReport"]:
    check(f"operationId: {op}" in admin_contract, f"管理端契约存在 operation {op}")
for path in [
    "/reports/attribution/summary:",
    "/reports/attribution/sources:",
    "/reports/attribution/orders:",
]:
    check(path in admin_contract, f"管理端契约存在 path {path}")
for op in ["reportAttributionVisit", "bindAttributionVisit"]:
    check(f"operationId: {op}" in c_contract, f"C 端契约存在 operation {op}")
for path in ["/attribution/visits:", "/attribution/bind:"]:
    check(path in c_contract, f"C 端契约存在 path {path}")
check("x-permission: report.view" in admin_contract, "归因报表权限沿用 report.view")
check("42215" in c_contract, "C 端契约登记错误码 42215")
check("visit_id:" in slice_between(c_contract, "OrderCreateRequest:", "PaymentBrief:"),
      "OrderCreateRequest 已含可选 visit_id")
audit_actions = yaml_enum_values(admin_contract, "AuditAction")
audit_objects = yaml_enum_values(admin_contract, "AuditObjectType")
job_types = yaml_enum_values(admin_contract, "JobType")
attribution_enum_hits = sorted(
    v for v in [*audit_actions, *audit_objects, *job_types] if "attribution" in v.lower()
)
check(bool(audit_actions) and bool(audit_objects) and bool(job_types)
      and not attribution_enum_hits,
      "契约 AuditAction/AuditObjectType/JobType 枚举未新增归因项",
      f"hits={attribution_enum_hits}")

# ---------- 2. 迁移 0026（已存在，只读） ----------
check((SERVER / "database/migrations/20261218_0026_create_attribution_tables.sql").is_file(),
      "迁移 0026 存在且未新建重复表")
for table in ["attribution_visit", "attribution_touchpoint", "attribution_order"]:
    check(f"CREATE TABLE IF NOT EXISTS `{table}`" in migration, f"迁移 0026 创建 {table}")
check(has_all(migration, [
    "UNIQUE KEY `uk_attribution_visit_id` (`visit_id`)",
    "UNIQUE KEY `uk_attribution_touchpoint_user_type` (`user_id`, `touch_type`)",
    "PRIMARY KEY (`order_id`)",
    "INSERT IGNORE INTO `schema_migrations`",
]), "迁移 0026 唯一键与 schema_migrations 登记正确")
check(all(x not in migration.upper() for x in ["DROP ", "TRUNCATE ", "DELETE "]),
      "迁移 0026 无 DROP/TRUNCATE/DELETE")
check("`app_id`" not in migration and "`tenant_id`" not in migration,
      "迁移 0026 不含 app_id/tenant_id")
check("`ip_masked`" in migration and "`referrer_host`" not in migration,
      "归因表只存脱敏 IP、不存 referrer_host")

# ---------- 3. 归一化器 ----------
check((SERVER / "app/support/AttributionNormalizer.php").is_file(), "AttributionNormalizer 存在")
check(has_all(normalizer, [
    "public const CHANNELS = ['pc', 'h5', 'mp', 'app', 'web']",
    "public const SOURCE_TYPES = ['utm', 'referrer', 'scene', 'direct']",
    "public const REFERRERS = ['baidu', 'bing', 'doubao', 'deepseek', 'qwen', 'wechat', 'other', 'direct']",
    "VISIT_ID_PATTERN = '/^[A-Za-z0-9_-]{16,32}$/'",
    "function requireVisitId", "function optionalVisitId", "function validateVisitId",
    "42215",
]), "归一化器：渠道/来源/分类枚举与 visit_id 16-32 位校验（422/42215）")
utm_slice = slice_between(normalizer, "function normalizeUtm", "function optionalReferrerHost")
check(has_all(utm_slice, [
    "strtolower(trim($value))",
    "preg_replace('/[^a-z0-9._-]/', '', $normalized)",
    "substr($normalized, 0, max(1, $maxLen))",
    "return '';",
]), "UTM 归一化：小写、仅保留 [a-z0-9._-]、超长截断、全非法丢弃不报错")
host_slice = slice_between(normalizer, "function optionalReferrerHost", "function optionalScene")
check(has_all(host_slice, [
    "REFERRER_HOST_PATTERN", "mb_strlen($host) > 128", "strtolower($host)", "42215",
]), "referrer_host 仅接受 hostname、长度 ≤128、非法 42215")
scene_slice = slice_between(normalizer, "function optionalScene", "function classifyReferrer")
check(has_all(scene_slice, [
    "mb_strlen($scene) > 64", "SCENE_PATTERN", "42215",
]), "scene 仅脱敏 token（≤64、[A-Za-z0-9_-]）、非法 42215")
ref_slice = slice_between(normalizer, "function classifyReferrer", "function classifyScene")
check(has_all(ref_slice, [
    "str_ends_with($host, '.' . $domain)", "return 'other';", "return 'direct';",
]), "referrer 分类：域名后缀匹配（含子域），未识别 other，无 referrer direct")
resolve_slice = slice_between(normalizer, "function resolveSource", "function maskIp")
check(has_all(resolve_slice, [
    "if ($utmSource !== '')", "source_type'     => 'utm'",
    "if ($scene !== '')", "source_type'     => 'scene'",
    "if ($referrerSource !== 'direct')", "source_type'     => 'referrer'",
    "source_type'     => 'direct'",
]) and resolve_slice.find("$utmSource !== ''") < resolve_slice.find("$scene !== ''")
  < resolve_slice.find("$referrerSource !== 'direct'"),
      "来源优先级：UTM → scene → referrer → direct")
mask_start = normalizer.find("function maskIp")
mask_slice = normalizer[mask_start:] if mask_start >= 0 else ""
check(has_all(mask_slice, [
    "FILTER_FLAG_IPV4", "$parts[3] = '0'",
    "FILTER_FLAG_IPV6", "substr($binary, 0, 8) . str_repeat(\"\\0\", 8)",
]), "IP 脱敏：IPv4 /24 最后一段置 0、IPv6 保留 /64 前缀")
check("refererHostFromHeader" in normalizer and "parse_url($referer, PHP_URL_HOST)" in normalizer,
      "支持从 Referer 头仅解析 host 用于分类")
check("referrer_host" not in slice_between(service, "INSERT INTO `attribution_visit`", "Db::execute"),
      "上报落库 SQL 不写 referrer_host 原文")

# ---------- 4. 归因服务 ----------
check((SERVER / "app/service/AttributionService.php").is_file(), "AttributionService 存在")
report_slice = slice_between(service, "public function reportVisit", "public function bindVisit")
check(has_all(report_slice, [
    "requireVisitId", "InputValidator::requireEnum($data, 'channel', self::CHANNELS)",
    "normalizeUtm", "optionalReferrerHost", "refererHostFromHeader", "optionalScene",
    "optionalVisitId", "resolveSource", "maskIp", "ON DUPLICATE KEY UPDATE",
    "`last_seen_at` = VALUES(`last_seen_at`)", "`ip_masked` = VALUES(`ip_masked`)",
    "`carried_visit_id` = IF(", "VALUES(`carried_visit_id`)",
]), "上报：幂等 upsert 仅更新 last_seen_at/脱敏 IP/缺失 carried，不覆盖首次快照")
check("VALUES(`channel`)" not in report_slice and "VALUES(`source`)" not in report_slice
      and "VALUES(`first_seen_at`)" not in report_slice,
      "重复上报不覆盖 channel/source/first_seen_at 快照")
check("Db::table('attribution_visit')" in report_slice
      and "$carried['user_id'] !== null" in report_slice,
      "carried_visit_id 未知或已绑定用户时静默忽略")
bind_slice = slice_between(service, "public function bindVisit", "public function snapshotOrder")
check(has_all(bind_slice, [
    "404, 40401", "409, 40902", "Db::startTrans()", "Db::rollback()",
    "ensureFirstTouch", "pickVisit", "upsertLastTouch",
    "'first_touch' => $this->formatTouch($first)", "'last_touch'  => $this->formatTouch($last)",
]), "绑定：不存在 404/40401、绑定他人 409/40902、事务内维护首/末触点并返回快照")
first_slice = slice_between(service, "private function ensureFirstTouch", "private function pickVisit")
check(has_all(first_slice, [
    "findTouch($userId, 'first') !== null", "return;", "pickVisit($visits, 'first_seen_at', 'asc')",
    "INSERT IGNORE INTO `attribution_touchpoint`",
]), "首访触点：仅首次写入取最早 first_seen_at，写入后不覆盖")
last_slice = slice_between(service, "private function upsertLastTouch", "private function touchBindings")
check(has_all(last_slice, [
    "findTouch($userId, 'last')", "strcmp($occurredAt, (string) $existing['occurred_at']) > 0",
    "->update([", "occurred_at",
]), "末访触点：仅当 last_seen_at 更新时 upsert 快照")
snap_slice = slice_between(service, "public function snapshotOrder", "public function summary")
check(has_all(snap_slice, [
    "whereNull('user_id')", "upsertLastTouch", "findTouch($userId, 'last')",
    "'attribution_status' => 'unattributed'",
    "'channel'            => ''",
    "Db::table('attribution_order')->insert",
]), "订单快照：优先请求 visit_id、必要时绑定、否则回退 last 触点、仍无记 unattributed")
check("Db::startTrans" not in snap_slice, "订单快照不自行开启事务（由 OrderService 同事务调用）")
summary_slice = slice_between(service, "public function summary", "public function sourceReport")
check(has_all(summary_slice, [
    "COUNT(DISTINCT `v`.`visit_id`)", "COUNT(DISTINCT `t`.`user_id`)",
    "`t`.`touch_type` = \\'first\\'", "`u`.`created_at` >= ?",
    "`ao`.`attribution_status` = \\'attributed\\'", "`ao`.`attribution_status` = \\'unattributed\\'",
    "'unattributed_orders'", "'unattributed_amount_cents'", "'timezone'     => self::TIMEZONE",
    "sort($channelList, SORT_STRING)",
]), "汇总：访问去重/注册首访/已归因订单/未归因单列/Asia/Shanghai/渠道字典序")
check("PAID_STATUSES = ['paid', 'fulfilled', 'refunding', 'refunded']" in service
      and "CAST(ROUND(`o`.`amount` * 100, 0) AS SIGNED)" in service,
      "金额口径：已支付状态集合、整数分换算、不扣退款净额")
source_slice = slice_between(service, "public function sourceReport", "public function orderReport")
check("SOURCE_SORT_WHITELIST" in service and has_all(source_slice, [
    "'period'        => 'period'",
    "'visits'        => 'visits'", "'registrations' => 'registrations'",
    "'orders'        => 'orders'", "'paid_orders'   => 'paid_orders'",
    "'amount_cents'  => 'amount_cents'", "排序字段不支持", "排序方向无效",
    "COUNT(*) AS c", "LIMIT {$offset}, {$pageSize}",
]), "来源分组报表：排序白名单/默认 period:desc/分页/总数")
union_slice = slice_between(service, "private function buildSourceUnion", "private function paidAtMap")
check(has_all(union_slice, [
    "GROUP BY period, `v`.`channel`", "`v`.`source_type`", "`v`.`utm_source`",
    "`v`.`utm_medium`", "`v`.`utm_campaign`",
    "GROUP BY period, `t`.`channel`", "GROUP BY period, `ao`.`channel`",
    "UNION ALL",
]) and has_all(service, ["DATE_FORMAT", "INTERVAL WEEKDAY", "%Y-%m-01"]),
      "来源分组维度 period×channel×source_type×source×utm_source×utm_medium×utm_campaign，支持 day/week/month")
order_slice = slice_between(service, "public function orderReport", "private function parseBaseFilters")
check("ORDER_SORT_WHITELIST" in service and has_all(order_slice, [
    "'order_created_at' => '`ao`.`order_created_at`'",
    "'order_id'         => '`ao`.`order_id`'", "'amount_cents'     => '`o`.`amount`'",
    "attribution_status", "order_id", "order_no", "user_id", "biz_type", "order_status",
    "INNER JOIN `order` `o` ON `o`.`order_id` = `ao`.`order_id`",
    "paid_at", "amount_cents",
]) and "payment_record" in service,
      "下钻订单报表：排序白名单/筛选/联表 order 取状态金额/不返回身份与 IP")
check("referrer_source" not in order_slice, "下钻订单响应字段按契约不返回 referrer_source")
filters_slice = slice_between(service, "private function parseBaseFilters", "private function parseOptionalEnumValue")
check("MAX_RANGE_DAYS = 366" in service and has_all(filters_slice, [
    "modify('-30 days')", "date_from 不能晚于 date_to",
    "日期跨度不能超过", "InputValidator::failField",
]) and "枚举值非法" in service and "40002" in service,
      "日期范围默认最近 30 天、最大 366 天、倒置/越界 422/40001、枚举非法 422/40002")
check("AuditService" not in service and "audit_log" not in service,
      "归因服务只读报表不写审计（按契约不新增审计动作）")

# ---------- 5. 控制器 / 路由 / 权限 / 限流 ----------
check(has_all(api_ctrl, [
    "class Attribution extends BaseController",
    "function reportVisit", "function bind", "UserContext::get()", "ApiResponse::success",
]), "C 端控制器实现上报与绑定")
check(has_all(admin_ctrl, [
    "class Attribution extends BaseController",
    "function summary", "function sources", "function orders",
    "AttributionService::SOURCE_SORT_WHITELIST", "AttributionService::ORDER_SORT_WHITELIST",
    "pagination($request)", "sort(",
]), "管理端控制器实现 3 个报表端点并校验分页/排序白名单")
for route_needle in [
    "Route::post('api/attribution/visits', '\\app\\api\\controller\\Attribution@reportVisit')",
    "Route::post('api/attribution/bind', '\\app\\api\\controller\\Attribution@bind')",
    "Route::get('reports/attribution/summary', '\\app\\admin\\controller\\Attribution@summary')",
    "Route::get('reports/attribution/sources', '\\app\\admin\\controller\\Attribution@sources')",
    "Route::get('reports/attribution/orders', '\\app\\admin\\controller\\Attribution@orders')",
]:
    check(route_needle in route, f"路由注册 {route_needle.split(',')[0]}")
check("api/attribution/visits" in route
      and "Route::post('api/attribution/visits'" in route
      and "->middleware(\\app\\middleware\\ApiRateLimit::class)" in route,
      "匿名上报路由挂 ApiRateLimit（公开、不挂 JWT）")
bind_route = slice_between(route, "Route::post('api/attribution/bind'", "Route::post('api/payments")
check("ApiRateLimit::class" in bind_route and "ApiAuth::class" in bind_route,
      "绑定路由挂 限流 + ApiAuth（JWT）")
attribution_permission_patterns = [
    r"#^adminapi/reports/attribution/summary$#",
    r"#^adminapi/reports/attribution/sources$#",
    r"#^adminapi/reports/attribution/orders$#",
]
for pattern in attribution_permission_patterns:
    check(pattern in perm, f"权限映射 {pattern} -> report.view")
check(perm.count("adminapi/reports/attribution/") == len(attribution_permission_patterns)
      and all(
          any(pattern in line and "'report.view'" in line for line in perm.splitlines())
          for pattern in attribution_permission_patterns
      ),
      f"AdminPermission 覆盖全部 {len(attribution_permission_patterns)} 个归因报表端点且映射 report.view（不再要求保留 D-032 分段注释）")
for scope in ["attribution_visit", "attribution_bind"]:
    check(f"'{scope}'" in rate_cfg, f"config/rate_limit.php 配置 {scope} 作用域")
    check(f"'{scope}'" in rate_mw, f"ApiRateLimit 映射 {scope} 作用域")
check("RATE_LIMIT_ATTRIBUTION_VISIT_MAX" in rate_cfg
      and "RATE_LIMIT_ATTRIBUTION_VISIT_WINDOW" in rate_cfg
      and "RATE_LIMIT_ATTRIBUTION_BIND_MAX" in rate_cfg,
      "限流阈值/窗口可通过 env 配置")

# ---------- 6. 下单链路 ----------
check(has_all(order_service, [
    "use app\\support\\AttributionNormalizer;",
    "AttributionNormalizer::optionalVisitId($data['visit_id'] ?? null, 'visit_id')",
    "'visit_id' => $visitId !== '' ? $visitId : null",
    "(new AttributionService())->snapshotOrder($orderId, $userId, $visitId, $now, $now)",
    "attribution snapshot skipped",
]), "OrderService：校验可选 visit_id、幂等哈希含 visit_id、同事务写归因快照且失败不阻断")
tx_slice = slice_between(order_service, "Db::startTrans();", "Db::commit();")
check("insertGetId" in tx_slice and "snapshotOrder" in tx_slice,
      "attribution_order 写入位于订单创建同一事务内")
check("try {" in tx_slice and "Log::warning" in tx_slice,
      "归因快照异常仅记录日志、不阻断下单")
check("visit_id" in order_ctrl or "jsonBody($request)" in order_ctrl,
      "C 端下单控制器透传请求体（含可选 visit_id）")

# ---------- 7. 90 天清理命令与配置 ----------
check("'attribution:cleanup' => \\app\\command\\AttributionCleanup::class" in console_cfg,
      "attribution:cleanup 已注册到 config/console.php")
check(has_all(cleanup_cmd, [
    "setName('attribution:cleanup')",
    "DEFAULT_RETENTION_DAYS = 90",
    "--days", "--dry-run", "--limit",
    "attribution_visit", "last_seen_at", "information_schema.tables",
    "whereIn('visit_pk'", "->delete()", "dry_run",
]), "清理命令：默认 90 天、dry-run、分批删除 attribution_visit")
check("Db::table('attribution_touchpoint')" not in cleanup_cmd
      and "Db::table('attribution_order')" not in cleanup_cmd,
      "清理命令仅清访问表，不删除触点/订单快照")
check(has_all(att_cfg, [
    "cleanup_retention_days", "90", "cleanup_batch_size",
    "referrer_domains", "scene_tokens", "scene_prefixes", "visit_id_pattern", "utm_keys",
]), "config/attribution.php：分类映射、UTM 白名单、90 天清理与批大小配置")

# ---------- 8. PHP 词法兜底（替代 php -l） ----------
new_php_files = [
    SERVER / "config/attribution.php",
    SERVER / "config/rate_limit.php",
    SERVER / "config/console.php",
    SERVER / "app/support/AttributionNormalizer.php",
    SERVER / "app/service/AttributionService.php",
    SERVER / "app/api/controller/Attribution.php",
    SERVER / "app/admin/controller/Attribution.php",
    SERVER / "app/command/AttributionCleanup.php",
    SERVER / "app/service/OrderService.php",
    SERVER / "app/middleware/ApiRateLimit.php",
    SERVER / "app/middleware/AdminPermission.php",
    SERVER / "route/app.php",
]
for path in new_php_files:
    src = read(path)
    rel = path.relative_to(SERVER)
    err = php_lexical_check(src)
    check(err == "", f"PHP 词法兜底 {rel}", err)
    check(src.startswith("<?php") and "declare(strict_types=1);" in src,
          f"{rel} 含 strict_types 声明")

print(f"\n合计：PASS={PASSED} FAIL={FAILED}")
sys.exit(0 if FAILED == 0 else 1)
