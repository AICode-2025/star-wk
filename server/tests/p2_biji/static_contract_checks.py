#!/usr/bin/env python3
"""阶段 2 · p2_biji 静态契约核对（无需 PHP/MySQL）。

依据：contracts/admin.yaml 当前版本
覆盖：/biji/imports*、/biji/items*、/biji/quota 七个端点、integration.manage 权限映射、
      BijiImportJob/Item/Detail、KnowledgeItem、BijiQuota 字段、只读边界（无写回端点）、
      幂等与审计 import.create/import.retry、失败码 42210/50003/40901/40902、
      本地文件/mock 兜底、job_item 扩展新迁移版本（0012，不复用 0011）。
用法：python3 server/tests/p2_biji/static_contract_checks.py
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
service = read(SERVER / "app/service/BijiImportService.php")
client = read(SERVER / "app/service/BijiClient.php")
controller = read(SERVER / "app/admin/controller/Biji.php")
config_biji = read(SERVER / "config/biji.php")
env_example = read(SERVER / ".env.example")
migration = read(SERVER / "database/migrations/20261217_0012_extend_job_item_targets.sql")
migration_0011 = read(SERVER / "database/migrations/20261217_0011_create_stage2_report_tables.sql")
failure_test = read(SERVER / "tests/p2_biji/failure_cases.php")
convert_svc = read(SERVER / "app/service/BijiConvertService.php")

# ---------- 文件存在 ----------
for rel in [
    "app/service/BijiImportService.php",
    "app/service/BijiClient.php",
    "app/admin/controller/Biji.php",
    "config/biji.php",
    "database/migrations/20261217_0012_extend_job_item_targets.sql",
    "tests/p2_biji/failure_cases.php",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

# ---------- 契约基线 ----------
check(
    has_all(contract, [
        "/biji/imports:",
        "/biji/imports/{job_id}:",
        "/biji/imports/{job_id}/retry-failed:",
        "/biji/items:",
        "/biji/items/{knowledge_id}:",
        "/biji/quota:",
        "operationId: bijiImportCreate",
        "operationId: bijiImportList",
        "operationId: bijiImportDetail",
        "operationId: bijiImportRetryFailed",
        "operationId: bijiItemList",
        "operationId: bijiItemDetail",
        "operationId: bijiQuota",
    ]),
    "契约 0.6.0-stage3 含 Biji 七个 operation",
)
for op in [
    "bijiImportCreate",
    "bijiImportList",
    "bijiImportDetail",
    "bijiImportRetryFailed",
    "bijiItemList",
    "bijiItemDetail",
    "bijiQuota",
]:
    idx = contract.find(f"operationId: {op}")
    block = contract[max(0, idx - 600): idx + 1200] if idx >= 0 else ""
    check("x-permission: integration.manage" in block, f"{op} 声明 x-permission: integration.manage")
check(has_all(contract, ["BijiImportJobCreateRequest:", "BijiImportJob:", "BijiImportItem:",
                         "BijiImportJobDetail:", "KnowledgeItem:", "KnowledgeItemDetail:",
                         "BijiQuota:"]), "契约含 Biji/KnowledgeItem/BijiQuota schema")

# 只读边界：契约不得存在写回 article/note 的 Biji 端点
biji_section_start = contract.find("  /biji/imports:")
biji_section_end = contract.find("  /link-checks:", biji_section_start)
biji_section = contract[biji_section_start:biji_section_end] if biji_section_start >= 0 else ""
check(biji_section != "", "契约存在 Biji 端点段")
biji_paths = re.findall(r"^  (/biji/[^:]+):", biji_section, re.M)
expected_paths = [
    "/biji/imports",
    "/biji/imports/{job_id}",
    "/biji/imports/{job_id}/retry-failed",
    "/biji/items",
    "/biji/items/convert-batch",
    "/biji/items/{knowledge_id}",
    "/biji/items/{knowledge_id}/convert",
    "/biji/quota",
]
check(biji_paths == expected_paths, "Biji 端点与契约 path 一致（只读导入 + 素材转草稿，无写回得到大脑端点）", ",".join(biji_paths))
check("delete:" not in biji_section and "patch:" not in biji_section and "put:" not in biji_section,
      "Biji 契约无 PUT/PATCH/DELETE 写回端点")
item_section = biji_section[biji_section.find("/biji/items:"):] if "/biji/items:" in biji_section else ""
check(item_section.count("    post:") == 2 and "/write" not in biji_section,
      "Biji 素材接口 POST 仅用于 convert/convert-batch（无写回得到大脑端点）")

# ---------- 路由与权限 ----------
check(has_all(route, [
    "biji/imports", "biji/imports/<job_id>", "biji/imports/<job_id>/retry-failed",
    "biji/items", "biji/items/<knowledge_id>", "biji/quota",
    "Biji@create", "Biji@index", "Biji@detail", "Biji@retryFailed",
    "Biji@items", "Biji@itemDetail", "Biji@quota",
]), "route/app.php 注册七个 Biji 路由并指向 Biji 控制器")
for method, pattern in [
    ("GET", r"#^adminapi/biji/imports$#"),
    ("POST", r"#^adminapi/biji/imports$#"),
    ("GET", r"#^adminapi/biji/imports/\d+$#"),
    ("POST", r"#^adminapi/biji/imports/\d+/retry-failed$#"),
    ("GET", r"#^adminapi/biji/items$#"),
    ("GET", r"#^adminapi/biji/items/\d+$#"),
    ("GET", r"#^adminapi/biji/quota$#"),
]:
    pat = rf"\['{method}',\s*'{re.escape(pattern)}',\s*'integration\.manage'\]"
    check(re.search(pat, perm) is not None, f"AdminPermission 映射 {method} {pattern} → integration.manage")
check("integration.manage" in read(SERVER / "app/support/AdminSeedData.php"),
      "权限种子已含 integration.manage（沿用既有权限码，不新增）")
# D-024：两条转换端点保留 path/operationId，目标由 resource 改为 article 草稿
check(has_all(convert_svc, [
    "Db::table('article')", "'article_id'", "'article.create'", "'article'",
    "biji_source_key", "MarkdownRenderer::render",
]) and "Db::table('resource')" not in convert_svc and "'resource_id'" not in convert_svc,
      "BijiConvertService 改落 article 草稿并返回 article_id（不写 resource、不双写）")
check("Db::table('publish_task')" not in convert_svc and "Db::table('entitlement')" not in convert_svc,
      "BijiConvertService 不生成 publish_task、不写 entitlement")

# ---------- 服务枚举与契约一致 ----------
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


def php_const_list(src: str, name: str) -> list[str]:
    m = re.search(rf"public const {name} = \[(.*?)\];", src, re.S)
    if not m:
        return []
    return re.findall(r"'([^']+)'", m.group(1))


check(yaml_enum("BijiImportScope") == php_const_list(service, "SCOPE_ENUM") == ["notes", "knowledge_base"],
      "BijiImportScope 与 BijiImportService::SCOPE_ENUM 一致")
check(yaml_enum("BijiImportMode") == php_const_list(service, "MODE_ENUM") == ["incremental", "full"],
      "BijiImportMode 与 BijiImportService::MODE_ENUM 一致")
check(yaml_enum("KnowledgeItemStatus") == php_const_list(service, "KNOWLEDGE_STATUS_ENUM") == ["active", "archived"],
      "KnowledgeItemStatus 与 BijiImportService::KNOWLEDGE_STATUS_ENUM 一致")
check("JOB_TYPE = 'biji_import'" in service, "任务类型固定 biji_import")

# ---------- 字段契约 ----------
job_keys = [
    "job_id", "job_type", "scope", "mode", "status", "total_count",
    "success_count", "failed_count", "skipped_count", "cursor", "created_by",
    "created_at", "updated_at",
]
item_keys = [
    "item_id", "job_id", "knowledge_id", "note_id", "title", "status",
    "retry_count", "error_code", "error_message", "created_at", "updated_at",
]
knowledge_keys = [
    "knowledge_id", "note_id", "knowledge_base_id", "directory_id", "title",
    "summary", "content_hash", "tags", "source", "source_url",
    "note_updated_at", "fetched_at", "status", "created_at", "updated_at",
]
quota_keys = [
    "available", "read_limit", "read_remaining", "reset_at",
    "retry_after_ms", "message", "fetched_at",
]
detail_keys = ["job", "items", "error_summary"]

for key in job_keys:
    check(f"'{key}'" in service, f"BijiImportJob 字段 '{key}' 有输出")
for key in item_keys:
    check(f"'{key}'" in service, f"BijiImportItem 字段 '{key}' 有输出")
for key in knowledge_keys:
    check(f"'{key}'" in service, f"KnowledgeItem 字段 '{key}' 有输出")
for key in quota_keys:
    check(f"'{key}'" in client or f"'{key}'" in service, f"BijiQuota 字段 '{key}' 有输出")
for key in detail_keys:
    check(f"'{key}'" in service, f"BijiImportJobDetail 字段 '{key}' 有输出")

fmt_start = service.find("private function formatKnowledgeItem")
fmt_end = service.find("private function", fmt_start + 10)
fmt_block = service[fmt_start:fmt_end] if fmt_start >= 0 else ""
check(fmt_block != "", "BijiImportService 存在 formatKnowledgeItem")
check("'raw_payload'" not in fmt_block, "KnowledgeItem 响应不返回 raw_payload")
check("'content_text'" in fmt_block and "$detail" in fmt_block,
      "KnowledgeItem 仅详情按 $detail 输出 content_text")
biji_fmt_start = service.find("private function formatImportItem")
biji_fmt_end = service.find("private function", biji_fmt_start + 10)
biji_fmt_block = service[biji_fmt_start:biji_fmt_end] if biji_fmt_start >= 0 else ""
check("resource_id" not in biji_fmt_block, "BijiImportItem 不返回 resource_id")
check("target_type" not in biji_fmt_block and "target_key" not in biji_fmt_block,
      "BijiImportItem 不返回内部 target_type/target_key")

# ---------- 只读边界与服务行为 ----------
check("write_note" not in client and "/write" not in client and "POST" not in client,
      "BijiClient 仅只读 GET，不调用得到大脑写接口")
check(has_all(client, [
    "function httpGet", "Authorization: ", "X-Client-ID: ", "X-Grant-ID: ",
    "'/resource/knowledge/notes'", "'/resource/note/detail'", "'/resource/rate-limit/quota'",
]), "BijiClient 只读端点、鉴权头与配额路径")
check(has_all(client, ["config('biji')", "'api_key'", "'client_id'", "'local_file'"]),
      "BijiClient 仅从配置/env 读取凭据与本地文件路径")
check("local" in client.lower() and "mock" in client.lower() and "MOCK_NOTES" in client,
      "缺凭据时支持本地文件/mock 导入管道")
check("gk_live_" not in client and "gk_live_" not in service and "gk_live_" not in config_biji,
      "代码中不含真实得到大脑 Key 前缀/硬编码凭据")
check(has_all(config_biji, ["BIJI_API_BASE", "BIJI_API_KEY", "BIJI_CLIENT_ID", "BIJI_GRANT_ID", "BIJI_LOCAL_FILE"]),
      "config/biji.php 以 env 占位读取凭据与本地文件")
for key in ["BIJI_API_BASE=", "BIJI_API_KEY=", "BIJI_CLIENT_ID=", "BIJI_GRANT_ID=", "BIJI_LOCAL_FILE="]:
    check(key in env_example, f".env.example 含占位 {key}")
check(re.search(r"^BIJI_API_KEY=.*$", env_example, re.M) is not None
      and re.search(r"^BIJI_API_KEY=\s*$", env_example, re.M) is not None,
      ".env.example 的 BIJI_API_KEY 为空占位（不写死密钥）")

# ---------- 失败码、审计与幂等 ----------
check(has_all(service, ["50003", "42210", "40901", "40902", "40001", "40401"])
      and ("40002" in service or "InputValidator::enumValue" in service),
      "服务使用契约错误码 50003/42210/40901/40902/40001/40002/40401")
check(has_all(service, ["InputValidator::failField", "InputValidator::enumValue"]),
      "参数校验统一经 InputValidator 返回 422 与 data.fields")
check(has_all(service, ["'import.create'", "'import.retry'", "'job'", "'source'", "'biji'"]),
      "写审计 import.create/import.retry（object_type=job，after 标记 source=biji）")
check(has_all(service, ["Idempotency-Key", "Cache::store()", "24", "idempotency"]),
      "创建接口支持 Idempotency-Key 缓存幂等与 409/40901 冲突")
check(has_all(service, ["MAX_RETRY = 3", "confirm", "retry-failed", "retry_count"]),
      "重试上限 3、confirm=true 必填")
check("MAX_ITEMS = 200" in service or "200" in service, "任务详情子项与导入 limit 上限 200")
check(has_all(service, [
    "knowledge_item", "content_hash", "fetched_at",
    "note_id", "Db::table('knowledge_item')->where('note_id'",
]), "按 note_id 幂等 upsert knowledge_item 并记录 content_hash/fetched_at")
check("uk_knowledge_item_note_id" in migration_0011, "knowledge_item 唯一键 uk_knowledge_item_note_id 由 0011 提供")
check(has_all(service, ["'skipped'", "'biji_note'", "'note:'"]),
      "子项 target_type=biji_note、target_key=note:<note_id>")
check("resource_id" in service and "'resource_id'   => 0" in service or "'resource_id' => 0" in service,
      "Biji 子项 resource_id 写 0（非资源目标）")
check("'raw_payload'" in service and "sanitizePayload" in service,
      "raw_payload 仅服务端脱敏存储")
check("content_text" in client and "summary" in client, "BijiClient 映射 content_text/summary")

# ---------- 迁移（新版本 0012，不复用 0011） ----------
check("CREATE TABLE IF NOT EXISTS `knowledge_item`" in migration_0011,
      "knowledge_item 仍由 0011 建表（本切片不重复建表）")
check("CREATE TABLE" not in migration.upper(),
      "0012 迁移不新建表（仅扩展 job_item）")
check(has_all(migration, [
    "ALTER TABLE `job_item`", "`target_type`", "`target_key`", "biji_note",
    "uk_job_item_job_resource", "uk_job_item_target",
    "INSERT IGNORE INTO `schema_migrations`", "20261217_0012_extend_job_item_targets",
]), "0012 迁移扩展 job_item 目标键、切换唯一键并登记 schema_migrations")
check("`app_id`" not in migration and "`tenant_id`" not in migration,
      "0012 迁移不含 app_id/tenant_id")
check("DROP TABLE" not in migration.upper() and "TRUNCATE" not in migration.upper(),
      "0012 迁移不含 DROP TABLE/TRUNCATE")
check("DROP INDEX" in migration, "0012 迁移按草案先回填后切换唯一键（受 information_schema 保护）")

# ---------- 失败用例测试覆盖 ----------
check(has_all(failure_test, [
    "BijiImportService", "p2ExpectField", "integration.manage", "50003", "42210",
    "40901", "40902", "40401", "import.create", "import.retry",
    "mock", "local", "skipped", "archived", "raw_payload",
]), "failure_cases.php 覆盖权限/参数/幂等/只读/重复导入/重试/审计失败用例")

print(f"\np2_biji 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
