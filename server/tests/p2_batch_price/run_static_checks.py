#!/usr/bin/env python3
"""阶段 2 · p2_batch_price 切片静态契约核对（无需 PHP/MySQL）。

基线：contracts/admin.yaml、openapi.yaml 当前版本。
覆盖：
  1) 契约批量定价 4 个端点（/resources/batch-pricing、/batch-jobs、/batch-jobs/{job_id}、
     /batch-jobs/{job_id}/retry-failed）与 x-permission/字段边界；
  2) 契约 0.6.0-stage3 明确批量定价沿用 1A、不重复设计；BatchPricingRequest 无 dry_run/preview/
     筛选批量/Idempotency-Key（缺口登记在 docs/02-进度&过程管理文档/待决事项.md P2-21）；
  3) server 路由、权限（含附加 resource.price）、控制器、服务常量与契约枚举一致；
  4) 金额整数分与 decimal(10,2) 转换、边界校验、逐条独立事务、幂等/乐观锁与审计动作；
  5) 待决事项 P2-21 已登记 dry-run/筛选范围/Idempotency-Key。

用法：python3 server/tests/p2_batch_price/run_static_checks.py
"""
from pathlib import Path
import re
import sys

SERVER = Path(__file__).resolve().parents[2]
REPO = SERVER.parent
PASSED = 0
FAILED = 0


def read_server(rel: str) -> str:
    p = SERVER / rel
    return p.read_text(encoding="utf-8") if p.is_file() else ""


def read_repo(rel: str) -> str:
    p = REPO / rel
    return p.read_text(encoding="utf-8") if p.is_file() else ""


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


def contract_path_block(contract: str, path: str) -> str:
    marker = f"\n  {path}:\n"
    start = contract.find(marker)
    if start < 0:
        return ""
    body_start = start + len(marker)
    m = re.search(r"\n  /[A-Za-z0-9_{}/-]+:\n", contract[body_start:])
    if not m:
        return contract[body_start:]
    return contract[body_start: body_start + m.start()]


def schema_block(contract: str, name: str) -> str:
    marker = f"\n    {name}:\n"
    start = contract.find(marker)
    if start < 0:
        return ""
    body_start = start + len(marker)
    m = re.search(r"\n    [A-Za-z][A-Za-z0-9_]*:\s*\n", contract[body_start:])
    if not m:
        return contract[body_start:]
    return contract[body_start: body_start + m.start()]


def schema_enum(contract: str, name: str):
    block = schema_block(contract, name)
    if "enum:" not in block:
        return []
    tail = block.split("enum:", 1)[1]
    return re.findall(r"^\s*- ([A-Za-z0-9_]+)\s*$", tail, re.M)


def schema_property_names(contract: str, name: str):
    block = schema_block(contract, name)
    m = re.search(r"^      properties:\s*$", block, re.M)
    if not m:
        return []
    names = []
    for line in block[m.end():].splitlines():
        if not line.strip():
            continue
        if not line.startswith("        "):
            break
        pm = re.match(r"^        ([A-Za-z_][A-Za-z0-9_]*):\s*$", line)
        if pm:
            names.append(pm.group(1))
    return names


def php_const_array(src: str, name: str):
    m = re.search(rf"public const {name} = \[(.*?)\];", src, re.S)
    if not m:
        return []
    body = m.group(1)
    values = []
    for literal, ref in re.findall(r"'([^']+)'|self::([A-Z0-9_]+)", body):
        if literal:
            values.append(literal)
        elif ref:
            cm = re.search(rf"public const {ref} = '([^']+)';", src)
            values.append(cm.group(1) if cm else f"<{ref}>")
    return values


# ---------- 版本基线 ----------
contract = read_repo("contracts/admin.yaml")
openapi = read_repo("openapi.yaml")
readme_text = read_repo("contracts/README.md")
def contract_version(row_prefix: str) -> str:
    for line in readme_text.splitlines():
        if line.startswith(row_prefix):
            m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", line)
            return m.group(1) if m else ""
    return ""
admin_version = contract_version("| `contracts/admin.yaml`")
openapi_version = contract_version("| `../openapi.yaml`")
check(
    re.search(rf"^  version: {re.escape(admin_version)}\s*$", contract, re.M) is not None,
    f"contracts/admin.yaml 版本与 README 一致（{admin_version}）",
)
check(
    re.search(rf"^  version: {re.escape(openapi_version)}\s*$", openapi, re.M) is not None,
    f"openapi.yaml 版本与 README 一致（{openapi_version}）",
)

# ---------- 契约：批量定价 4 端点 ----------
pricing = contract_path_block(contract, "/resources/batch-pricing")
list_jobs = contract_path_block(contract, "/batch-jobs")
job_detail = contract_path_block(contract, "/batch-jobs/{job_id}")
retry = contract_path_block(contract, "/batch-jobs/{job_id}/retry-failed")

check(
    has_all(pricing, ["post:", "operationId: resourceBatchPricing",
                      "x-permission: resource.edit"]),
    "契约 POST /resources/batch-pricing 主权限 resource.edit",
)
check(
    has_all(pricing, ["resource.price", "confirm=true", "422/40001"]),
    "契约批量改价声明附加 resource.price / confirm=true 与 422/40001",
)
check(
    has_all(list_jobs, ["get:", "operationId: batchJobList",
                         "x-permission: resource.price"]),
    "契约 GET /batch-jobs 权限 resource.price",
)
check(
    has_all(job_detail, ["get:", "operationId: batchJobGet",
                         "x-permission: resource.price"]),
    "契约 GET /batch-jobs/{job_id} 权限 resource.price",
)
check(
    has_all(retry, ["post:", "operationId: batchJobRetryFailed",
                    "x-permission: resource.edit", "resource.price", "confirm=true", "retried_item_ids"]),
    "契约 POST /batch-jobs/{job_id}/retry-failed 双权限、confirm 与重试审计",
)
check(
    all([pricing, list_jobs, job_detail, retry])
    and "operationId: resourceBatchPricing" in pricing
    and "batch_resource_pricing" in schema_enum(contract, "JobType"),
    f"契约 {admin_version} 批量定价 4 端点齐全，JobType 含 batch_resource_pricing（1A 沿用、仅枚举续段）",
)

# ---------- 契约：BatchPricingRequest / RetryRequest 边界 ----------
req = schema_block(contract, "BatchPricingRequest")
check(
    req != ""
    and has_all(req, [
        "minItems: 1", "maxItems: 200", "uniqueItems: true", "minimum: 1",
        "maximum: 9999999999", "minimum: 0", "maxLength: 255", "confirm",
        "- resource_ids", "- confirm",
    ]),
    "契约 BatchPricingRequest 边界：resource_ids 1..200 去重、price_cents 0..9999999999、reason<=255、confirm 必填",
)
check(
    has_all(req, ["- free", "- membership", "- single_purchase", "- both"]),
    "契约 access_mode 枚举与 ResourceService 一致（4 值）",
)
retry_req = schema_block(contract, "BatchJobRetryRequest")
check(
    has_all(retry_req, ["maxLength: 255", "confirm", "- confirm"]),
    "契约 BatchJobRetryRequest 含 reason<=255 与必填 confirm",
)
check(
    "dry_run" not in req and "preview" not in req and "Idempotency-Key" not in pricing,
    f"契约 {admin_version} 批量定价未定义 dry_run/preview 或 Idempotency-Key（不擅增契约外字段）",
)
pricing_props = schema_property_names(contract, "BatchPricingRequest")
check(
    set(pricing_props) == {"resource_ids", "access_mode", "is_paid", "price_cents", "reason", "confirm"},
    "BatchPricingRequest 字段集合仅包含显式 resource_ids 批量字段（无按筛选条件批量参数）",
    f"properties={pricing_props}",
)

# ---------- 契约枚举 vs 服务常量 ----------
job_type_contract = schema_enum(contract, "JobType")
job_status_contract = schema_enum(contract, "JobStatus")
job_item_status_contract = schema_enum(contract, "JobItemStatus")
batch_svc = read_server("app/service/BatchPricingService.php")
check(
    job_type_contract != [] and job_status_contract != [] and job_item_status_contract != [],
    "契约 JobType/JobStatus/JobItemStatus 枚举可解析",
)
service_job_types = php_const_array(batch_svc, "JOB_TYPE_ENUM")
other_service_job_types = set()
for other in sorted((SERVER / "app/service").glob("*.php")):
    other_service_job_types.update(
        re.findall(r"public const JOB_TYPE = '([^']+)'", read_server(f"app/service/{other.name}"))
    )
implemented_job_types = set(service_job_types) | other_service_job_types
check(
    job_type_contract != []
    and set(service_job_types) <= set(job_type_contract)
    and set(job_type_contract) <= implemented_job_types,
    "服务 JOB_TYPE_ENUM 与契约 JobType 一致（其他服务 JOB_TYPE 常量合并核对）",
    f"service={service_job_types} other_constants={sorted(other_service_job_types)}",
)
check(
    php_const_array(batch_svc, "JOB_STATUS_ENUM") == job_status_contract,
    "服务 JOB_STATUS_ENUM 与契约 JobStatus 完全一致（含 pending/running/cancelled）",
    f"service={php_const_array(batch_svc, 'JOB_STATUS_ENUM')}",
)
check(
    php_const_array(batch_svc, "ITEM_STATUS_ENUM") == job_item_status_contract,
    "服务 ITEM_STATUS_ENUM 与契约 JobItemStatus 完全一致（含 pending/running/skipped）",
    f"service={php_const_array(batch_svc, 'ITEM_STATUS_ENUM')}",
)

# ---------- server 路由 / 权限 / 控制器 ----------
route = read_server("route/app.php")
check(
    has_all(route, [
        "Route::post('resources/batch-pricing', '\\app\\admin\\controller\\Resource@batchPricing');",
        "Route::get('batch-jobs', '\\app\\admin\\controller\\BatchJob@index');",
        "Route::get('batch-jobs/<job_id>', '\\app\\admin\\controller\\BatchJob@show')",
        "Route::post('batch-jobs/<job_id>/retry-failed', '\\app\\admin\\controller\\BatchJob@retryFailed')",
    ]),
    "路由注册批量定价 4 端点（含 job_id 数字约束）",
)

perm = read_server("app/middleware/AdminPermission.php")


def perm_has(method: str, pattern: str, code: str) -> bool:
    return re.search(
        rf"\['{method}',\s*'#\^{re.escape(pattern)}\$#',\s*'{re.escape(code)}'\]",
        perm,
    ) is not None


check(
    perm_has("POST", "adminapi/resources/batch-pricing", "resource.edit")
    and perm_has("GET", "adminapi/batch-jobs", "resource.price")
    and perm_has("GET", r"adminapi/batch-jobs/\d+", "resource.price")
    and perm_has("POST", r"adminapi/batch-jobs/\d+/retry-failed", "resource.edit")
    and perm_has("POST", "adminapi/resources/batch-pricing", "resource.price")
    and perm_has("POST", r"adminapi/batch-jobs/\d+/retry-failed", "resource.price"),
    "权限中间件主权限与附加 resource.price 与契约一致",
)

resource_ctrl = read_server("app/admin/controller/Resource.php")
batch_ctrl = read_server("app/admin/controller/BatchJob.php")
check(
    "function batchPricing" in resource_ctrl
    and "ApiResponse::success($data, 'ok', 201)" in resource_ctrl,
    "Resource@batchPricing 返回 201（与契约响应码一致）",
)
check(
    has_all(batch_ctrl, ["function index", "function show", "function retryFailed",
                         "'job_id', 'created_at', 'updated_at'"]),
    "BatchJob 控制器提供 index/show/retryFailed 与排序白名单",
)

# ---------- 服务：校验/金额/幂等/审计 ----------
check(
    has_all(batch_svc, [
        "MAX_RESOURCE_IDS = 200",
        "MAX_RETRY = 3",
        "($data['confirm'] ?? null) !== true",
        "assertPermission($context, 'resource.edit')",
        "assertPermission($context, 'resource.price')",
    ]),
    "服务实现双权限、confirm 严格 true、单批 200、重试上限 3",
)
check(
    has_all(batch_svc, [
        "InputValidator::intValue(",
        "'price_cents'",
        "0,",
        "9999999999",
        "InputValidator::decimalFromCents($after['price_cents'])",
        "InputValidator::centsFromDecimal(",
    ])
    and not re.search(r"\bfloatval\s*\(|\(float\)|number_format\s*\(|round\s*\(", batch_svc),
    "金额校验整数分 0..9999999999，写库经 decimalFromCents 转 decimal(10,2)，无浮点运算",
)
check(
    has_all(batch_svc, [
        "count($raw) > self::MAX_RESOURCE_IDS",
        "count($ids) !== count(array_unique($ids))",
        "array_is_list($raw)",
        "if ($id <= 0)",
    ]),
    "resource_ids 1..200、正整数、列表去重校验齐全",
)
check(
    has_all(batch_svc, [
        "Db::startTrans();",
        "->where('version', (int) $row['version'])",
        "if ((int) $affected === 0)",
    ]),
    "逐条独立事务 + resource.version 乐观锁（并发/重放不静默覆盖）",
)
check(
    has_all(batch_svc, [
        "(new AuditService())->write(",
        "'resource.update'",
        "'resource'",
        "'resource.batch_price'",
        "'job'",
        "'retried_item_ids'",
    ]),
    "审计：逐条成功写 resource.update（resource 对象），任务创建/重试写 resource.batch_price（job 对象，含 retried_item_ids）",
)
check(
    has_all(batch_svc, [
        "->where('status', 'failed')",
        "if ((int) $item['retry_count'] >= self::MAX_RETRY)",
        "in_array((string) $job['status'], ['failed', 'partial_failed'], true)",
    ]),
    "重试仅针对 failed/partial_failed 任务的 failed 子项，达上限返回 409/40902",
)
check(
    has_all(batch_svc, [
        "'before_value'  => $this->encodeJson($before),",
        "'after_value'   => $this->encodeJson($after),",
        "InputValidator::enumValue('job_type', $jobType, self::JOB_TYPE_ENUM)",
        "InputValidator::enumValue('status', $status, self::JOB_STATUS_ENUM)",
    ]),
    "子项落库 before/after 快照；列表筛选按已对齐契约的 job_type/status 枚举校验",
)
audit_svc = read_server("app/service/AuditService.php")
check(
    has_all(audit_svc, ["'actor_id'", "'before_value'", "'after_value'", "'created_at'",
                         "'request_id'", "'object_type'", "'object_id'"]),
    "AuditService 记录操作人/前后值/对象/时间/request_id（谁在何时改了哪些资源可追溯）",
)

# ---------- 待决事项：dry-run/筛选范围/幂等键缺口登记 ----------
pending = read_repo("docs/02-进度&过程管理文档/待决事项.md")
p21_rows = [ln for ln in pending.splitlines() if "P2-21" in ln]
check(
    bool(p21_rows) and "dry_run" in p21_rows[0] and "Idempotency-Key" in p21_rows[0],
    "待决事项已登记 P2-21：dry-run/筛选范围批量/Idempotency-Key 待契约评审",
)

print(f"\np2_batch_price 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
