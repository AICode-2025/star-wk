#!/usr/bin/env python3
"""阶段 2 · p2_import 最小切片静态契约核对（无需 PHP/MySQL 运行态）。

覆盖：契约基线（contracts/admin.yaml 0.6.0-stage3 含 /imports）、路由/权限映射、控制器/服务/解析器/命令/迁移/种子、
      幂等/去重/审计/错误码/CSV/ZIP 安全校验、失败分支关键词。
用法：python3 server/tests/p2import/static_contract_checks.py
"""
from pathlib import Path
import re
import sys

SERVER = Path(__file__).resolve().parents[2]
REPO = SERVER.parent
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


contract = read(REPO / "contracts" / "admin.yaml")
route = read(SERVER / "route" / "app.php")
perm = read(SERVER / "app" / "middleware" / "AdminPermission.php")
controller = read(SERVER / "app" / "admin" / "controller" / "Import.php")
service = read(SERVER / "app" / "service" / "ImportService.php")
parser = read(SERVER / "app" / "support" / "ImportFileParser.php")
command = read(SERVER / "app" / "command" / "ImportRun.php")
console = read(SERVER / "config" / "console.php")
migration = read(SERVER / "database" / "migrations" / "20261216_0009_extend_job_item_for_import.sql")
seed = read(SERVER / "app" / "command" / "DbSeed.php")
batch_service = read(SERVER / "app" / "service" / "BatchPricingService.php")
flow_test = read(SERVER / "tests" / "p2import" / "import_flow.php")
parser_test = read(SERVER / "tests" / "p2import" / "import_parser_unit.php")

# ---------- 契约基线 ----------
readme_text = read(REPO / "contracts" / "README.md")
admin_version = ""
for _line in readme_text.splitlines():
    if _line.startswith("| `contracts/admin.yaml`"):
        _m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", _line)
        admin_version = _m.group(1) if _m else ""
        break
check(bool(admin_version) and re.search(rf"^  version: {re.escape(admin_version)}\s*$", contract, re.M) is not None,
      f"契约基线 contracts/admin.yaml 版本与 README 一致（{admin_version or '缺失'}）")
check(has_all(contract, ["/imports:", "/imports/backlog:", "/imports/{job_id}:", "/imports/{job_id}/items:", "/imports/{job_id}/retry-failed:", "/imports/{job_id}/cancel:"]), f"契约基线 {admin_version} 含 /imports 7 个 path")
check(has_all(contract, ["operationId: importJobCreate", "operationId: importJobList", "operationId: importBacklog", "operationId: importJobDetail", "operationId: importJobItems", "operationId: importJobRetryFailed", "operationId: importJobCancel"]), "契约 operationId 齐全")

# ---------- 文件存在 ----------
for rel in [
    "app/admin/controller/Import.php",
    "app/service/ImportService.php",
    "app/support/ImportFileParser.php",
    "app/command/ImportRun.php",
    "database/migrations/20261216_0009_extend_job_item_for_import.sql",
    "tests/p2import/import_flow.php",
    "tests/p2import/import_parser_unit.php",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

# ---------- 路由与权限 ----------
check("Route::group('adminapi'" in route and "'\\app\\admin\\controller\\Import@" in route, "adminapi 路由组注册 Import 控制器")
expected_routes = [
    "Route::get('imports', '\\app\\admin\\controller\\Import@index')",
    "Route::post('imports', '\\app\\admin\\controller\\Import@create')",
    "Route::get('imports/backlog', '\\app\\admin\\controller\\Import@backlog')",
    "Route::get('imports/<job_id>', '\\app\\admin\\controller\\Import@show')",
    "Route::get('imports/<job_id>/items', '\\app\\admin\\controller\\Import@items')",
    "Route::post('imports/<job_id>/retry-failed', '\\app\\admin\\controller\\Import@retryFailed')",
    "Route::post('imports/<job_id>/cancel', '\\app\\admin\\controller\\Import@cancel')",
]
for expected in expected_routes:
    check(expected in route, f"路由注册: {expected}")
check(route.count("Import@") >= 7, "Import 控制器 7 个入口均注册")
check(
    perm.count("resource.import") >= 7
    and "adminapi/imports/backlog" in perm
    and "adminapi/imports/\\d+/retry-failed" in perm
    and "adminapi/imports/\\d+/cancel" in perm,
    "AdminPermission 为 /imports* 映射 resource.import（含 backlog/retry/cancel）",
)
check(
    "adminapi/imports" in perm and "adminapi/imports/backlog" in perm
    and perm.index("adminapi/imports/backlog") < perm.index("adminapi/imports/\\d+"),
    "权限映射中 /imports/backlog 先于 /imports/{id}",
)

# ---------- 控制器 ----------
check(
    has_all(controller, ["namespace app\\admin\\controller", "class Import extends BaseController", "function index", "function create", "function show", "function items", "function retryFailed", "function cancel", "function backlog"]),
    "Import 控制器含 index/create/show/items/retryFailed/cancel/backlog",
)
check(
    has_all(controller, ["Idempotency-Key", "idempotency-key", "createImportJob", "ApiResponse::success", "201"]),
    "POST /imports 读取 Idempotency-Key，创建返回 201",
)
check(
    has_all(controller, ["['job_id', 'created_at', 'updated_at']", "['item_id', 'created_at', 'updated_at']"]),
    "列表/明细排序白名单与契约一致",
)

# ---------- 服务：接口语义/错误码/审计 ----------
check(
    has_all(service, [
        "JOB_TYPE = 'resource_import'",
        "FORMAT_ENUM = ['csv', 'zip', 'batch']",
        "DEDUPE_ENUM = ['skip', 'update', 'create']",
        "MAX_RETRY = 3",
        "MAX_BATCH_ITEMS = 200",
        "STATUS_ENUM = ['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled']",
    ]),
    "ImportService 常量覆盖格式/去重/重试/状态枚举",
)
check(
    has_all(service, [
        "function createImportJob",
        "function listImportJobs",
        "function getImportJob",
        "function listImportItems",
        "function retryFailed",
        "function cancelImportJob",
        "function getBacklog",
        "function executeJob",
        "function runPendingJobs",
    ]),
    "ImportService 方法覆盖创建/列表/详情/明细/重试/取消/积压/执行",
)
check(
    has_all(service, [
        "409, 40901",  # idempotency body conflict / duplicate
        "429, 42902",  # backlog
        "404, 40401",  # job not found / wrong type
        "403, 40301",  # data scope
        "409, 40902",  # terminal retry/cancel, max retry
        "InputValidator::failField",  # 422/40001
        "InputValidator::enumValue",  # 422/40002
        "422, 42210",  # import file/item
    ]),
    "ImportService 覆盖契约错误码 40001/40002/40401/40301/40901/40902/42210/42902",
)
check(
    has_all(service, ["'import.create'", "'import.retry'", "'import.cancel'", "'job'", "'resource.create'"]),
    "审计动作 import.create/import.retry/import.cancel 与执行期 resource.create",
)
check(
    has_all(service, ["Idempotency-Key", "Cache::store", "request_hash", "idempotency_ttl", "24"]),
    "创建幂等：Idempotency-Key 按管理员+路由+key 缓存 24h，同 key 不同请求体 409/40901",
)
check(
    has_all(service, ["dedupe_policy", "source_ref", "checksum_sha256", "skipped", "dedupe_hit"]),
    "去重策略 skip/update/create 基于 checksum_sha256/source_ref，命中记 skipped",
)
check(
    has_all(service, ["dry_run", "Db::startTrans", "Db::rollback", "'draft'"]),
    "dry_run 校验不落资源；成功项创建 draft 资源",
)
check(
    has_all(service, ["cancel_requested", "skipped", "cancelled"]),
    "取消 pending/running 状态机：pending 子项 skipped、running 置 cancel_requested 后收敛 cancelled",
)
check(
    has_all(service, ["uk_job_item_target", "target_type", "target_key", "row_no"]),
    "子项使用 target_type/target_key/row_no 并防重复（目标键唯一）",
)
check(
    has_all(service, ["backlog_threshold", "import_backlog_threshold", "by_type", "oldest_pending", "failed_jobs_24h"]),
    "积压接口返回阈值/告警/按类型/最久等待/24h 失败数",
)
check(
    has_all(service, ["error_summary", "created_by_name", "admin_profile", "skipped_count", "source"]),
    "详情失败聚合；任务输出 created_by_name/skipped_count/source（不含存储 key）",
)
check(
    "storage_key" in service and "source" in service and "unset" in service.lower(),
    "source 摘要剔除内部存储 key（脱敏）",
)

# ---------- 解析器：CSV/ZIP/batch ----------
check(
    has_all(parser, [
        "class ImportFileParser",
        "function parseCsv",
        "function parseZip",
        "function parseBatch",
        "function readZipEntry",
        "MAX_CSV_BYTES = 10485760",
        "MAX_CSV_ROWS = 5000",
        "MAX_ZIP_ENTRIES = 500",
        "MAX_ZIP_UNCOMPRESSED_BYTES = 1073741824",
        "ZipArchive",
        "fgetcsv",
        "mb_check_encoding",
        "\\xEF\\xBB\\xBF",
        "..",
        "422, 42210",
    ]),
    "ImportFileParser 覆盖 CSV(BOM/UTF-8/10MB/5000行)/ZIP(500条目/1GB/路径穿越)/batch 限制",
)
check(
    has_all(parser, ["title", "type", "storage_kind", "access_mode", "price_cents", "category_ids", "tag_ids", "license_type", "extra", "file"]),
    "CSV 固定模板表头字段覆盖（含 ZIP file 绑定列）",
)
check(
    has_all(parser, ["manifest.csv", "manifest_path", "sha1", "zip:"]),
    "ZIP 默认 manifest.csv、路径安全校验与 zip:<sha1(path)> 目标键",
)

# ---------- 迁移/种子/兼容 ----------
check(
    has_all(migration, [
        "target_type", "target_key", "row_no",
        "uk_job_item_job_resource", "uk_job_item_target",
        "INFORMATION_SCHEMA", "PREPARE", "EXECUTE",
        "INSERT IGNORE INTO `schema_migrations`",
        "20261216_0009_extend_job_item_for_import",
    ]),
    "迁移 0009 幂等扩展 job_item 并切换唯一键、登记 schema_migrations",
)
check(
    "`app_id`" not in migration and "`tenant_id`" not in migration
    and "DROP TABLE" not in migration.upper() and "TRUNCATE" not in migration.upper(),
    "迁移不含 app_id/tenant_id、无 DROP TABLE/TRUNCATE",
)
check(
    all(f"PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;" not in line for line in migration.splitlines()),
    "迁移每个 PREPARE/EXECUTE/DEALLOCATE 单独成行（DbMigrate 按行拆句安全）",
)
check(
    has_all(seed, ["import_backlog_threshold", "'500'", "'int'"]),
    "DbSeed 幂等写入 setting import_backlog_threshold=500",
)
check(
    has_all(batch_service, ["'target_type'", "'target_key'", "'resource'"]),
    "批量改价写入 target_type=resource 与 target_key，兼容新唯一键",
)
check(
    has_all(console, ["'import:run'", "ImportRun::class"]),
    "console 注册 import:run worker 命令",
)
check(
    has_all(command, ["setName('import:run')", "runPendingJobs", "executeJob", "--job_id", "--limit"]),
    "ImportRun 命令支持 --job_id / --limit 执行导入任务",
)

# ---------- 测试文件 ----------
check(
    "42210" in flow_test
    and re.search(r"409\s*,\s*40901", flow_test) is not None
    and re.search(r"429\s*,\s*42902", flow_test) is not None,
    "流程测试覆盖失败用例 42210/40901/42902",
)
check("parseCsv" in parser_test and "parseZip" in parser_test and "parseBatch" in parser_test, "解析单测覆盖 CSV/ZIP/batch")

# ---------- PHP 括号粗检查 ----------
for name, src in [("Import.php", controller), ("ImportService.php", service), ("ImportFileParser.php", parser), ("ImportRun.php", command)]:
    if src:
        check(src.count("{") == src.count("}"), f"{name} 花括号配平")

print()
print(f"p2import 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
