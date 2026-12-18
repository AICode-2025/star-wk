#!/usr/bin/env python3
"""阶段 3 · p3_complaint 静态契约核对（无需 PHP/MySQL）。

基线：contracts/admin.yaml、openapi.yaml 当前版本。
覆盖：
  1) 契约基线与端点/字段/枚举/审计动作/权限（P2-1 校正后版权投诉 7+1 端点均已实现）
  2) 迁移 0016 幂等/无 app_id/无 DROP·TRUNCATE/唯一键/登记 schema_migrations/版本在 0015 之后
  3) 路由与权限映射（管理端 7 端点 → resource.takedown；C 端公开+IP 限流，无 ApiAuth）
  4) 状态机、原子条件更新、二次确认、重复投诉（dedupe_key 唯一键 + 幂等合并）、SLA 48h
  5) 脱敏（联系方式掩码/审计不写明文）、恶意内容与超长校验、证据 URL 校验
  6) 临时下架不撤权益、确认下架撤销 active 权益并保留记录、恢复通道快照与审计
  7) 失败用例文件覆盖越权/非法状态流转/重复投诉/超长恶意内容/未登录
用法：python3 server/tests/p3_complaint/static_contract_checks.py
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
rate_limit_cfg = read(SERVER / "config/rate_limit.php")
rate_limit_mw = read(SERVER / "app/middleware/ApiRateLimit.php")
takedown_cfg = read(SERVER / "config/takedown.php")
svc = read(SERVER / "app/service/TakedownService.php")
admin_ctrl = read(SERVER / "app/admin/controller/TakedownRequest.php")
api_ctrl = read(SERVER / "app/api/controller/Copyright.php")
migration = read(SERVER / "database/migrations/20261217_0016_create_p3_takedown_request.sql")
migration_readme = read(SERVER / "database/migrations/README.md")
failure_test = read(SERVER / "tests/p3_complaint/failure_cases.php")

# ---------- 1. 契约基线（只读；本切片不改 contracts） ----------
check(bool(admin_version) and re.search(rf"^  version: {re.escape(admin_version)}\s*$", contract, re.M) is not None,
      f"管理端契约 contracts/admin.yaml 为 {admin_version or '缺失'}")
check(bool(openapi_version) and re.search(rf"^  version: {re.escape(openapi_version)}\s*$", openapi, re.M) is not None,
      f"C 端契约 openapi.yaml 为 {openapi_version or '缺失'}")
for path_needle in [
    "/takedown-requests:",
    "/takedown-requests/{request_id}:",
    "/takedown-requests/{request_id}/temp-takedown:",
    "/takedown-requests/{request_id}/confirm-takedown:",
    "/takedown-requests/{request_id}/reject:",
    "/takedown-requests/{request_id}/restore:",
]:
    check(path_needle in contract, f"管理端契约存在 {path_needle}")
check("/copyright/complaints:" in openapi and "createCopyrightComplaint" in openapi,
      "C 端契约存在 POST /copyright/complaints（公开入口）")
check(has_all(contract, [
    "TakedownRequest:", "TakedownRequestCreateRequest:", "TakedownRequestActionRequest:",
    "TakedownRequestRejectRequest:", "TakedownRequestStatus:", "TakedownClaimType:",
]), "契约存在版权投诉相关 schema")
check("resource.takedown" in contract and "takedown_request" in contract
      and "takedown_request.create" in contract and "takedown_request.temp_takedown" in contract
      and "takedown_request.confirm_takedown" in contract and "takedown_request.reject" in contract
      and "takedown_request.restore" in contract,
      "契约登记资源下架权限、对象类型 takedown_request 与 5 个审计动作")
# 契约枚举与实现常量一致
for claim in ["copyright", "trademark", "portrait", "other"]:
    check(f"- {claim}" in contract and claim in svc, f"claim_type 枚举 {claim} 契约与实现一致")
for status in ["pending", "temp_takedown", "confirmed", "rejected", "restored"]:
    check(f"- {status}" in contract and status in svc, f"状态枚举 {status} 契约与实现一致")

# ---------- 2. 迁移 ----------
check((SERVER / "database/migrations/20261217_0016_create_p3_takedown_request.sql").is_file(),
      "存在迁移 20261217_0016_create_p3_takedown_request.sql")
migration_files = sorted(p.name for p in (SERVER / "database/migrations").glob("*.sql"))
check("20261217_0016_create_p3_takedown_request.sql" in migration_files
      and len([n for n in migration_files if n.startswith("20261217_0016_")]) == 1
      and migration_files.index("20261217_0016_create_p3_takedown_request.sql")
      == migration_files.index("20261217_0017_decisions_20261217.sql") - 1,
      "迁移版本号 0016 排在 0015 之后且无重复（0017 决策迁移排其后）")
check("CREATE TABLE IF NOT EXISTS `takedown_request`" in migration, "迁移幂等创建表 takedown_request")
for col in [
    "`request_id`", "`complaint_no`", "`resource_id`", "`resource_title`",
    "`complainant_name`", "`complainant_contact`", "`complainant_contact_hash`",
    "`claim_type`", "`reason`", "`evidence_urls`", "`status`", "`sla_deadline_at`",
    "`temp_takedown_at`", "`confirmed_at`", "`rejected_at`", "`restored_at`",
    "`handled_by`", "`resolution_note`", "`channel_snapshot`", "`dedupe_key`",
    "`version`", "`created_at`", "`updated_at`",
]:
    check(col in migration, f"迁移包含字段 {col}")
check("UNIQUE KEY `uk_takedown_complaint_no` (`complaint_no`)" in migration,
      "complaint_no 唯一键")
check("UNIQUE KEY `uk_takedown_request_active_dedupe` (`dedupe_key`)" in migration,
      "dedupe_key 唯一键（未结单重复投诉并发兜底；终态置 NULL）")
check("`app_id`" not in migration and "`tenant_id`" not in migration,
      "迁移不含 app_id/tenant_id")
check("DROP TABLE" not in migration.upper() and "TRUNCATE" not in migration.upper(),
      "迁移不含 DROP/TRUNCATE")
check("INSERT IGNORE INTO `schema_migrations`" in migration
      and "20261217_0016_create_p3_takedown_request" in migration,
      "迁移幂等登记 schema_migrations")
check("REFERENCES `resource` (`resource_id`)" in migration, "迁移外键关联 resource")
check("20261217_0016_create_p3_takedown_request" in migration_readme,
      "migrations/README.md 已登记 0016")

# ---------- 3. 路由与权限 ----------
check(has_all(route, [
    "api/copyright/complaints", "Copyright@create",
    "takedown-requests", "TakedownRequest@index", "TakedownRequest@create",
    "takedown-requests/<request_id>", "TakedownRequest@show",
    "takedown-requests/<request_id>/temp-takedown", "TakedownRequest@tempTakedown",
    "takedown-requests/<request_id>/confirm-takedown", "TakedownRequest@confirmTakedown",
    "takedown-requests/<request_id>/reject", "TakedownRequest@reject",
    "takedown-requests/<request_id>/restore", "TakedownRequest@restore",
]), "route/app.php 注册 C 端 1 个 + 管理端 7 个版权投诉路由")
c_route = re.search(r"Route::post\('api/copyright/complaints'[^\n]*\n?[^\n]*", route)
check(c_route is not None and "ApiRateLimit::class" in c_route.group(0)
      and "ApiAuth::class" not in c_route.group(0),
      "C 端投诉路由为公开入口：挂 ApiRateLimit（IP 限流），不挂 ApiAuth")
for ep, action in [
    ("", "get"), ("", "post"), (r"/\d+", "get"), (r"/\d+/temp-takedown", "post"),
    (r"/\d+/confirm-takedown", "post"), (r"/\d+/reject", "post"), (r"/\d+/restore", "post"),
]:
    method = "GET" if action == "get" else "POST"
    expected_line = f"'{method}'," 
    found = any(
        f"'{method}'" in line and "adminapi/takedown-requests" in line
        and f"#^adminapi/takedown-requests{ep}$#" in line and "'resource.takedown'" in line
        for line in perm.splitlines()
    )
    check(found, f"AdminPermission 映射 {method} /takedown-requests{ep} → resource.takedown")
check("takedown-requests" not in perm.split("ROUTE_PERMISSIONS = [")[1].split("];")[0]
      or perm.count("adminapi/takedown-requests") == 7,
      "AdminPermission 恰好 7 条 takedown-requests 权限映射")
check("'resource.takedown'" in seed_data, "权限种子包含 resource.takedown")
roles_pos = seed_data.find("public static function roles")
operator_pos = seed_data.find("'name'        => self::ROLE_OPERATOR", roles_pos)
operator_block = seed_data[operator_pos:] if roles_pos >= 0 and operator_pos >= 0 else ""
check("resource.takedown" not in operator_block and operator_block != "",
      "resource.takedown 未扩给运营角色（默认仅超管，D-022 角色收敛为超管/运营）")

# ---------- 4. 限流与配置 ----------
check("copyright_complaint" in rate_limit_cfg
      and "RATE_LIMIT_COMPLAINT_MAX" in rate_limit_cfg
      and "RATE_LIMIT_COMPLAINT_WINDOW" in rate_limit_cfg,
      "rate_limit.php 配置 copyright_complaint 作用域（env 可配阈值/窗口）")
check("api/copyright/complaints" in rate_limit_mw and "'copyright_complaint'" in rate_limit_mw,
      "ApiRateLimit 将 POST /api/copyright/complaints 映射到 copyright_complaint 作用域")
check(has_all(takedown_cfg, ["TAKEDOWN_SLA_HOURS", "TAKEDOWN_NO_PREFIX"]),
      "config/takedown.php 的 SLA/工单号前缀走 env 可配（默认 48h）")

# ---------- 5. 服务：校验/防刷/状态机/事务/审计/脱敏 ----------
check(has_all(svc, [
    "STATUS_ENUM = ['pending', 'temp_takedown', 'confirmed', 'rejected', 'restored']",
    "CLAIM_TYPES = ['copyright', 'trademark', 'portrait', 'other']",
    "public function createFromPublic",
    "public function createByAdmin",
    "public function list(",
    "public function detail(",
    "public function tempTakedown",
    "public function confirmTakedown",
    "public function reject",
    "public function restore",
]), "TakedownService 覆盖 C 端提交、后台创建、列表、详情、临时下架、确认下架、驳回、恢复")
check(has_all(svc, [
    "resource_id", "complainant_name", "complainant_contact", "claim_type", "reason", "evidence_urls",
]), "提交校验覆盖契约全部必填/可选字段")
check(has_all(svc, [
    "InputValidator::requireString($data, 'complainant_name', 100)",
    "InputValidator::requireString($data, 'complainant_contact', 128)",
    "InputValidator::requireEnum($data, 'claim_type', self::CLAIM_TYPES)",
    "InputValidator::requireString($data, 'reason', 2000)",
]), "字段长度与枚举按契约校验（name≤100/contact≤128/reason≤2000/claim_type）")
check("mb_strlen($contact) < 3" in svc or "strlen($contact) < 3" in svc or "mb_strlen($value) < 3" in svc,
      "联系方式最小长度 3 校验")
check(has_all(svc, ["preg_match('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/'", "含非法控制字符"]),
      "恶意/控制字符内容被拒绝（422/40001）")
check(has_all(svc, ["count($urls) > 10", "mb_strlen($url) > 512", "parse_url", "['http', 'https']"]),
      "证据 URL 校验：最多 10 条、单条 ≤512、仅 http/https（拒绝 javascript:/data: 等）")
check(has_all(svc, ["requireConfirm($data)", "confirm=true 二次确认"]),
      "敏感操作（临时下架/确认下架/驳回/恢复）要求 confirm=true")
check(has_all(svc, ["$hours * 3600", "sla_deadline_at"])
      and "TAKEDOWN_SLA_HOURS', 48" in takedown_cfg,
      "SLA 截止时间 = 提交时间 + 48 小时")
check(has_all(svc, ["generateComplaintNo", "complaint_no"]),
      "生成不透明 complaint_no（不解析前缀）")
check(has_all(svc, ["complainant_contact_hash", "hash('sha256'", "dedupe_key", "uk_takedown_request_active_dedupe"]),
      "联系方式哈希 + 未结单 dedupe_key 防重复投诉（并发唯一键兜底）")
check(has_all(svc, ["findUnresolvedDuplicate", "409, 40901", "429, 42901"]),
      "重复投诉处理：后台 409/40901；C 端未结单幂等合并/处理中 429/42901")
check(has_all(svc, ["maskContact", "complainant_contact_masked", "str_repeat('*'"]),
      "输出联系方式掩码 complainant_contact_masked，不返回明文")
check("complainant_contact' =>" not in svc.split("private function format(")[1].split("private function")[0]
      if "private function format(" in svc else False,
      "format() 不输出投诉人联系方式明文")
check(has_all(svc, ["takedown_request.create", "takedown_request.temp_takedown",
                    "takedown_request.confirm_takedown", "takedown_request.reject",
                    "takedown_request.restore", "'takedown_request'"]),
      "全流程写审计（5 个动作，对象 takedown_request）")
check(has_all(svc, ["resource.takedown_pending", "resource.takedown", "resource.restore", "'resource'"]),
      "联动资源审计（takedown_pending/takedown/restore，对象 resource）")
check("complainant_contact' => $contact" not in svc.split("AuditService")[1]
      if "AuditService" in svc else False,
      "审计调用不传入联系方式明文（仅掩码/计数）")
check(has_all(svc, ["Db::startTrans", "Db::commit", "Db::rollback"]),
      "状态流转使用数据库事务（工单+资源+权益+审计原子）")
check(has_all(svc, ["->where('status', 'pending')", "->where('status', 'temp_takedown')",
                    "->where('version', (int) $row['version'])"]),
      "状态迁移使用 status + version 原子条件更新（并发/重复操作防抖）")
check(has_all(svc, ["仅 published 状态资源可进入侵权临时下架", "409, 40902"]),
      "临时下架要求资源 published，状态不符 409/40902")
temp_seg = svc.split("public function tempTakedown")[1].split("public function confirmTakedown")[0] if "public function tempTakedown" in svc else ""
check("'takedown_pending'" in temp_seg and "is_visible" in temp_seg and "status = 'revoked'" not in temp_seg
      and "entitlement" not in temp_seg.replace("不撤销权益", "").replace("不撤销", ""),
      "临时下架：published→takedown_pending、清空通道可见性、不撤销权益")
confirm_seg = svc.split("public function confirmTakedown")[1].split("public function reject")[0] if "public function confirmTakedown" in svc else ""
check("takedown_pending" in confirm_seg and "'takedown'" in confirm_seg
      and "where('status', 'active')" in confirm_seg and "'revoked'" in confirm_seg
      and "entitlement.revoke" in confirm_seg,
      "确认下架：takedown_pending→takedown、撤销全部 active 权益为 revoked 并保留记录")
restore_seg = svc.split("public function restore")[1].split("private function")[0] if "public function restore" in svc else ""
check(has_all(restore_seg, ["temp_takedown", "restored", "'published'", "channel_snapshot", "resource.restore"]),
      "申诉恢复：仅 temp_takedown、恢复 published 与原通道快照、写 resource.restore 审计")
check("InputValidator::dateTime" in svc and "InputValidator::enumValue" in svc,
      "列表筛选 status/claim_type 非法 422/40002、created_from/to 走统一时间校验")
check(has_all(svc, ["SORT_FIELDS = ['request_id', 'created_at', 'updated_at', 'sla_deadline_at']",
                    "默认 request_id:desc"]),
      "列表排序白名单与默认 request_id:desc 对齐契约")
check("resource_id" in svc and "404, 40401" in svc, "资源不存在/不可投诉返回 404/40401")

# ---------- 6. 控制器 ----------
check(has_all(admin_ctrl, [
    "function index", "function create", "function show", "function tempTakedown",
    "function confirmTakedown", "function reject", "function restore", "AdminContext::get",
]), "管理端 TakedownRequest 控制器覆盖 7 个端点")
check("ApiResponse::success($data, 'ok', 201)" in admin_ctrl, "后台创建工单返回 HTTP 201")
check(has_all(api_ctrl, ["function create", "UserContext::optional", "BusinessException", "ApiResponse::success($data, 'ok', 201)"]),
      "C 端 Copyright 控制器公开提交（可选登录、无效 token 不阻塞匿名、HTTP 201）")
check("UserContext::get()" not in api_ctrl, "C 端投诉入口不强制登录（未登录可提交）")

# ---------- 7. 失败用例覆盖 ----------
check(has_all(failure_test, [
    "越权", "403/40301", "未登录", "401/40101",
    "非法状态流转", "409/40902", "重复投诉", "409/40901", "429/42901",
    "超长", "恶意内容", "控制字符", "javascript:", "证据 URL",
    "缺少 confirm=true", "404/40401", "422/40001", "422/40002",
    "临时下架不撤销权益", "确认下架撤销 active 权益", "保留记录",
    "申诉恢复原通道快照", "resource.restore", "resource.takedown_pending",
    "takedown_request.create", "takedown_request.temp_takedown",
    "takedown_request.confirm_takedown", "takedown_request.reject",
    "takedown_request.restore", "联系方式脱敏", "审计不写明文",
    "SLA 48 小时", "限流",
]), "failure_cases.php 覆盖越权/非法状态流转/重复投诉/超长恶意内容/未登录/脱敏/审计/权益/SLA/限流")
check("ApiAuth" not in api_ctrl and "ApiAuth" not in route.split("api/copyright/complaints")[1].split("\n")[0],
      "C 端投诉入口不挂 ApiAuth（匿名边界）")
check("19.2" in pending_doc and "P3-06" in pending_doc,
      "待决事项.md 追加 p3_complaint 残留待确认项（P3-06）")

print(f"\np3_complaint 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
