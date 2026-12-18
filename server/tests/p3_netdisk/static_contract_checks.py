#!/usr/bin/env python3
"""D-030 网盘链接失效检测后端静态核对（无需 PHP/MySQL）。

基线：contracts/admin.yaml 当前版本，迁移 0025 已在主干。
覆盖：
  1) 契约 6 个 /netdisk-checks operation、link.manage 权限、schema/枚举/审计动作；
  2) 迁移 0025 幂等/无 app_id/唯一键/schema_migrations；
  3) 适配器注册表仅启用百度网盘/夸克网盘 2 家域名（其余域名统一 skipped/unsupported_domain）、分享标识提取、SHA-256 规范化哈希；
  4) 探测客户端超时/UA/仅 http(s)/响应体上限/无 Cookie/无登录；
  5) 页面分类 403/429→rate_limited、404/410→invalid、提取码/未知保守判定；
  6) 限流器单域名并发上限与平台冷却；
  7) 服务落库唯一键、不存原始 URL/提取码、脱敏、幂等、审计、mark confirm/不撤权益；
  8) 路由、权限映射、worker 命令与 console 注册；
  9) 新增/改动 PHP 文件词法括号与字符串闭合兜底检查（沙箱无 php 时替代 php -l）。
用法：python3 server/tests/p3_netdisk/static_contract_checks.py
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


contract = read(ROOT / "contracts/admin.yaml")
route = read(SERVER / "route/app.php")
perm = read(SERVER / "app/middleware/AdminPermission.php")
console_cfg = read(SERVER / "config/console.php")
netdisk_cfg = read(SERVER / "config/netdisk.php")
registry = read(SERVER / "app/support/NetdiskAdapterRegistry.php")
probe = read(SERVER / "app/support/NetdiskHttpProbe.php")
classifier = read(SERVER / "app/support/NetdiskPageClassifier.php")
limiter = read(SERVER / "app/support/NetdiskRateLimiter.php")
service = read(SERVER / "app/service/NetdiskCheckService.php")
controller = read(SERVER / "app/admin/controller/NetdiskCheck.php")
command = read(SERVER / "app/command/NetdiskCheckRun.php")
migration = read(SERVER / "database/migrations/20261218_0025_create_netdisk_check_result.sql")

# ---------- 1. 契约（只读，不改契约） ----------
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


admin_version = contract_info_version(contract)
check(bool(admin_version) and admin_version == readme_contract_version("| `contracts/admin.yaml`"),
      f"管理端契约 contracts/admin.yaml 版本与 contracts/README.md 一致（{admin_version or '缺失'}）")
for op in [
    "netdiskCheckTaskList",
    "netdiskCheckTaskCreate",
    "netdiskCheckTaskDetail",
    "netdiskCheckResultList",
    "netdiskCheckResultRecheck",
    "netdiskCheckResultMark",
]:
    check(f"operationId: {op}" in contract, f"契约存在 operation {op}")
for path in [
    "/netdisk-checks:",
    "/netdisk-checks/{job_id}:",
    "/netdisk-checks/results:",
    "/netdisk-checks/results/{result_id}/recheck:",
    "/netdisk-checks/results/{result_id}/mark:",
]:
    check(path in contract, f"契约存在 path {path}")
for schema in [
    "NetdiskCheckPlatform:",
    "NetdiskCheckStatus:",
    "NetdiskCheckHandleStatus:",
    "NetdiskCheckScope:",
    "NetdiskCheckSkipReason:",
    "NetdiskCheckTask:",
    "NetdiskCheckTaskItem:",
    "NetdiskCheckTaskDetail:",
    "NetdiskCheckResult:",
    "NetdiskCheckTaskCreateRequest:",
    "NetdiskCheckResultMarkRequest:",
]:
    check(schema in contract, f"契约存在 schema {schema}")
for action in ["netdisk.check", "netdisk.result_recheck", "netdisk.result_mark"]:
    check(action in contract and action in service, f"审计动作 {action} 契约与实现一致")
check("netdisk_check" in contract and "JOB_TYPE = 'netdisk_check'" in service,
      "job_type=netdisk_check 契约与实现一致")
for status in ["valid", "invalid", "password_required", "unknown", "rate_limited"]:
    check(status in contract and f"'{status}'" in service, f"检测状态 {status} 契约与实现一致")
for skip in ["unsupported_domain", "missing_link", "invalid_url"]:
    check(skip in contract and skip in registry, f"跳过原因 {skip} 契约与注册表一致")
check(has_all(controller, [
    "class NetdiskCheck extends BaseController",
    "function index", "function create", "function detail",
    "function results", "function recheck", "function mark",
    "ApiResponse::success($data, '检测任务已创建', 202)",
    "idempotency-key",
]), "控制器实现 6 个端点并返回 202 / 读取 Idempotency-Key")

# ---------- 2. 迁移 0025（只读既有） ----------
check((SERVER / "database/migrations/20261218_0025_create_netdisk_check_result.sql").is_file(),
      "迁移 0025 存在")
check(has_all(migration, [
    "CREATE TABLE IF NOT EXISTS `netdisk_check_result`",
    "UNIQUE KEY `uk_netdisk_check_result_link` (`resource_id`, `link_hash`)",
    "INSERT IGNORE INTO `schema_migrations`",
    "`link_hash` CHAR(64)",
    "`link_host`",
]), "迁移 0025 幂等、唯一键 (resource_id, link_hash) 并登记 schema_migrations")
check(all(x not in migration.upper() for x in ["DROP ", "TRUNCATE ", "DELETE "]),
      "迁移 0025 无 DROP/TRUNCATE/DELETE")
check("`app_id`" not in migration and "`tenant_id`" not in migration,
      "迁移 0025 不含 app_id/tenant_id 列")

# ---------- 3. 适配器注册表 ----------
check((SERVER / "app/support/NetdiskAdapterRegistry.php").is_file()
      and (SERVER / "app/support/NetdiskHttpProbe.php").is_file()
      and (SERVER / "app/support/NetdiskPageClassifier.php").is_file()
      and (SERVER / "app/support/NetdiskRateLimiter.php").is_file(),
      "适配器/探测/分类/限流支持类均存在")
for domain in ["pan.baidu.com", "yun.baidu.com", "pan.quark.cn"]:
    check(domain in registry, f"适配器注册表启用域名 {domain}")
for domain in [
    "alipan.com", "aliyundrive.com", "123pan.com", "123684.com", "123865.com", "123912.com",
    "cloud.189.cn", "pan.xunlei.com",
]:
    check(domain not in registry, f"暂不支持域名未在适配器注册表启用 {domain}")
for platform in ["baidu", "quark"]:
    check(f"PLATFORM_{platform.upper()}" in registry and f"'{platform}'" in service,
          f"已启用平台标识 {platform} 注册表与服务一致")
for platform in ["aliyun", "pan123", "tianyi", "xunlei"]:
    check(f"PLATFORM_{platform.upper()}" not in registry and f"'{platform}'" not in registry
          and f"'{platform}'" not in classifier,
          f"暂不支持平台 {platform} 的适配器/页面特征已移除")
check(has_all(registry, [
    "function analyze", "function platformForHost", "function extractShare",
    "hash('sha256'", "parse_url", "rtrim", "/s/", "surl", "shareid",
    "unsupported_domain", "invalid_url", "missing_link", "code", "share_id",
]), "注册表实现百度/夸克域名识别、分享标识提取（/s/、surl、shareid）与 SHA-256 哈希")
check("/t/" not in registry, "注册表不残留天翼 /t/ 分享路径适配逻辑")
check("'fragment'" not in registry and "parts['fragment']" not in registry,
      "规范化 URL 不读取 fragment（去 fragment）")

# ---------- 4. 探测客户端 ----------
check(has_all(probe, [
    "curl_init", "CURLOPT_CONNECTTIMEOUT", "CURLOPT_TIMEOUT", "CURLOPT_USERAGENT",
    "CURLOPT_SSL_VERIFYPEER", "CURLPROTO_HTTP", "CURLPROTO_HTTPS",
    "CURLOPT_WRITEFUNCTION", "max_body_bytes", "http/https",
]), "探测客户端带超时/UA/仅 http(s)/响应体上限")
check(all(x not in probe for x in ["CURLOPT_COOKIE", "CURLOPT_COOKIEFILE", "CURLOPT_POST", "CURLOPT_USERPWD"]),
      "探测客户端不携带 Cookie/登录凭据、不发送 POST")

# ---------- 5. 页面分类 ----------
check(has_all(classifier, [
    "httpStatus === 429", "httpStatus === 403", "rate_limited",
    "httpStatus === 404 || $httpStatus === 410", "invalid",
    "password_required", "unknown", "请输入提取码", "保存到网盘", "验证码",
]), "分类器：403/429→rate_limited、404/410→invalid、提取码/有效/未知/反爬保守判定")

# ---------- 6. 限流 ----------
check(has_all(limiter, [
    "max_concurrent_per_host", "isCoolingDown", "markCooldown",
    "Cache::store()", "release", "lock_wait_ms",
]), "限流器实现单域名并发上限与平台冷却（缓存）")
check("max_concurrent_per_host" in netdisk_cfg and "cooldown_seconds" in netdisk_cfg
      and "retry_attempts" in netdisk_cfg and "user_agent" in netdisk_cfg,
      "config/netdisk.php 提供并发/冷却/重试/UA 默认值")

# ---------- 7. 服务核心 ----------
check(has_all(service, [
    "JOB_TYPE = 'netdisk_check'",
    "STATUS_ENUM = ['valid', 'invalid', 'password_required', 'unknown', 'rate_limited']",
    "SKIP_REASON_ENUM = ['unsupported_domain', 'missing_link', 'invalid_url']",
    "HANDLE_STATUS_ENUM = ['pending', 'ignored', 'offlined']",
    "SCOPE_ENUM = ['due', 'resources']",
    "ACTION_ENUM = ['offline', 'ignore']",
    "MAX_RESOURCE_IDS = 200", "MAX_LIMIT = 500", "DEFAULT_LIMIT = 200", "DETAIL_ITEM_LIMIT = 500",
    "'target_type'   => 'resource'", "'target_key'    => 'resource:'",
]), "服务常量与 job_item 目标键符合契约")
create_slice = slice_between(service, "public function createTask", "public function listTasks")
check(has_all(create_slice, [
    "Idempotency-Key", "Cache::store()", "request_hash", "job_id",
    "409, 40901", "netdisk.check", "idempotencyTtl", "'status'        => $total > 0 ? 'pending' : 'success'",
]), "创建任务：Idempotency-Key 幂等/冲突 409/40901、审计 netdisk.check、初始 pending")
check("'job_type'      => self::JOB_TYPE" in create_slice and "'job_type'      => self::JOB_TYPE" in service,
      "任务写 job_type=netdisk_check")
check(has_all(service, ["computeCounts", "countsMap", "valid_count", "invalid_count",
                        "password_required_count", "unknown_count", "rate_limited_count",
                        "skipped_count"]),
      "任务汇总计数由 job_item.after_value/status 汇总")
check(has_all(service, ["scope=due", "no_result", "last_checked_at", "resource_id"]) and
      "array_slice($items, 0, $limit)" in service,
      "scope=due 按无结果优先→last_checked_at 升序→resource_id 升序并应用 limit")
check(has_all(service, ["parseResourceIds", "仅允许 link_only 资源", "resource_ids 不能超过"]),
      "scope=resources 校验 1..200/去重/仅 link_only")
execute_slice = slice_between(service, "private function executeItem", "private function probeWithRetry")
check(has_all(execute_slice, [
    "NetdiskAdapterRegistry::analyze", "'skipped'", "skip_reason", "SKIP_REASON_ENUM",
    "upsertResult", "rate_limited", "markCooldown", "platform", "result_id",
]), "执行子项：不支持域名记 skipped、不报错，支持域名落结果并回填 result_id")
check(execute_slice.find("'skipped'") >= 0
      and execute_slice.find("'skipped'") < execute_slice.find("probeWithRetry")
      and "'error_code'    => null" in execute_slice
      and "'skip_reason'  => $skipReason" in execute_slice,
      "未识别/暂不支持域名在探测前直接记 skipped（skip_reason=unsupported_domain）且不报错、不产生结果")
check(has_all(execute_slice, ["isCoolingDown", "probeWithRetry"]),
      "执行子项复用平台冷却与单次重试探测管线")
probe_slice = slice_between(service, "private function probeWithRetry", "private function upsertResult")
check(has_all(probe_slice, [
    "retry_attempts", "acquire", "release", "NetdiskPageClassifier::classify",
    "$raw['http_status'] >= 500", "sanitizeText", "adapter_version",
]), "探测管线：并发锁/单次重试（仅瞬时错误）/分类/脱敏/适配器版本")
upsert_slice = slice_between(service, "private function upsertResult", "private function recalcJob")
check(has_all(upsert_slice, [
    "'link_host'", "'platform'", "'status'", "'http_status'", "'error_summary'",
    "'adapter_version'", "'last_checked_at'", "'last_job_id'", "'last_item_id'",
    "'handle_status'  => 'pending'", "where('resource_id'", "where('link_hash'",
]), "结果落库按 (resource_id, link_hash) upsert，写检测字段与关联 job/item")
check(all(x not in upsert_slice for x in ["'link_url'", "'link_code'", "'share_id'", "raw_url"]),
      "结果落库不写原始 URL/提取码/分享标识")
check("Db::table('netdisk_check_result')" in service and "where('resource_id'" in service
      and "where('link_hash'" in service,
      "结果表唯一键维度 (resource_id, link_hash) 查询/更新")
recheck_slice = slice_between(service, "public function recheck", "public function mark")
check(has_all(recheck_slice, [
    "NetdiskAdapterRegistry::analyze", "hash_equals", "409, self::ERROR_CONFLICT",
    "429, self::ERROR_RATE_LIMITED", "netdisk.result_recheck",
    "last_checked_at", "adapter_version",
]), "单条重检：外链变更/不支持 409/40902、冷却 429/42901、同步更新并写审计")
check("'handle_status'" not in recheck_slice and "entitlement" not in recheck_slice,
      "单条重检不改变 handle_status、不触碰权益")
mark_slice = slice_between(service, "public function mark", "public function executeJob")
check(has_all(mark_slice, [
    "ACTION_ENUM", "confirm", "!== true", "=== 'ignore'",
    "ResourceService", "->offline(", "netdisk.result_mark",
    "404, 40401", "409, self::ERROR_CONFLICT", "'ignored'", "'offlined'",
]) and "ACTION_ENUM = ['offline', 'ignore']" in service,
      "mark：仅 offline/ignore、confirm=true、offline 复用 ResourceService::offline、写审计")
check("Db::table('entitlement')" not in mark_slice and "entitlement" not in mark_slice,
      "mark 不撤销权益、不自动下架（无 entitlement 写操作）")
check(has_all(service, [
    "[URL]", "***", "mb_substr($text, 0, max(1, $maxLen))", "preg_replace('/\\s+/', ' '",
    "isDuplicateKey", "Db::startTrans()",
]), "错误/备注摘要脱敏（去 URL/提取码/控制字符、截断）")
check(has_all(service, [
    "function listTasks", "function detail", "function listResults",
    "->limit(self::DETAIL_ITEM_LIMIT)",
    "InputValidator::enumValue('status'", "'platform'", "'handle_status'",
    "InputValidator::enumValue($field",
]), "任务列表/详情(上限 500)/结果列表筛选与枚举校验")
check(has_all(service, [
    "function executeJob", "function runPending", "where('job_type', self::JOB_TYPE)",
    "where('status', 'pending')", "Log::error",
]), "异步 worker 消费 pending 任务（单实例）")
check("JOB_TYPE = 'netdisk_check'" in service and "job_item" in service
      and "status'        => 'pending'" in service,
      "复用 job/job_item 管线，不新建任务表")

# ---------- 8. 路由 / 权限 / 调度 ----------
for route_needle in [
    "Route::get('netdisk-checks', '\\app\\admin\\controller\\NetdiskCheck@index')",
    "Route::post('netdisk-checks', '\\app\\admin\\controller\\NetdiskCheck@create')",
    "Route::get('netdisk-checks/results', '\\app\\admin\\controller\\NetdiskCheck@results')",
    "Route::get('netdisk-checks/<job_id>', '\\app\\admin\\controller\\NetdiskCheck@detail')",
    "Route::post('netdisk-checks/results/<result_id>/recheck', '\\app\\admin\\controller\\NetdiskCheck@recheck')",
    "Route::post('netdisk-checks/results/<result_id>/mark', '\\app\\admin\\controller\\NetdiskCheck@mark')",
]:
    check(route_needle in route, f"路由注册 {route_needle.split(',')[0]}")
for pattern in [
    r"#^adminapi/netdisk-checks$#",
    r"#^adminapi/netdisk-checks/results$#",
    r"#^adminapi/netdisk-checks/\d+$#",
    r"#^adminapi/netdisk-checks/results/\d+/recheck$#",
    r"#^adminapi/netdisk-checks/results/\d+/mark$#",
]:
    check(pattern in perm, f"权限映射 {pattern} -> link.manage")
check(perm.count("adminapi/netdisk-checks") >= 6, "AdminPermission 覆盖全部 6 个网盘检测端点")
check("netdisk:check" in console_cfg and "NetdiskCheckRun" in console_cfg,
      "worker 命令 netdisk:check 注册到 config/console.php")
check(has_all(command, ["setName('netdisk:check')", "executeJob", "runPending", "--job_id", "--limit"]),
      "命令 NetdiskCheckRun 支持 --job_id 与 --limit")
check("function execute" in command and "return 1" in command,
      "命令执行失败返回非 0 退出码")

# ---------- 9. PHP 词法兜底（替代 php -l） ----------
new_php_files = [
    SERVER / "config/netdisk.php",
    SERVER / "app/support/NetdiskAdapterRegistry.php",
    SERVER / "app/support/NetdiskHttpProbe.php",
    SERVER / "app/support/NetdiskPageClassifier.php",
    SERVER / "app/support/NetdiskRateLimiter.php",
    SERVER / "app/service/NetdiskCheckService.php",
    SERVER / "app/admin/controller/NetdiskCheck.php",
    SERVER / "app/command/NetdiskCheckRun.php",
    SERVER / "route/app.php",
    SERVER / "app/middleware/AdminPermission.php",
    SERVER / "config/console.php",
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
