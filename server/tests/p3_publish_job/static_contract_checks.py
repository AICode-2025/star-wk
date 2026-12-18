#!/usr/bin/env python3
"""阶段 3 · D-033 内容手动发布（/publish-jobs*）静态契约核对（无需 PHP/MySQL）。

依据：contracts/admin.yaml 1.7.0-stage3、docs/02-进度&过程管理文档/ADR-D-033-内容手动发布.md。
覆盖：
  1) 契约 /publish-jobs 4 个端点与 PublishJob* schema/枚举；
  2) 路由、控制器、AdminPermission 条件权限（resource.publish / article.publish）；
  3) 服务常量与契约枚举一致；请求校验（ids 1..100、channels 1..4、platforms 映射、compliance_override）；
  4) Idempotency-Key 8-64/24h/同体返回同任务/异体 40901；
  5) 复用 job/job_item（job_type=content_publish、target_type/target_key、非资源 resource_id=0）；
  6) 发布/下线复用既有服务、合规 trigger_type=batch_publish 与 42213/42214、web 不受拦截；
  7) 逐条失败不中断、重试仅 failed 子项且上限 3、写 publish.batch 审计；
  8) 无 DDL 变更、无新增权限码/错误码、不撤 entitlement。
用法：python3 server/tests/p3_publish_job/static_contract_checks.py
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
    return re.findall(r"^\s*- ([A-Za-z0-9_.-]+)\s*$", tail, re.M)


def php_const_list(src: str, name: str):
    m = re.search(rf"public const {name} = \[(.*?)\];", src, re.S)
    if not m:
        return []
    values = []
    for literal, ref in re.findall(r"'([^']+)'|self::([A-Z0-9_]+)", m.group(1)):
        if literal:
            values.append(literal)
        elif ref:
            cm = re.search(rf"public const {ref} = '([^']+)';", src)
            values.append(cm.group(1) if cm else f"<{ref}>")
    return values


contract = read_repo("contracts/admin.yaml")
service = read_server("app/service/PublishJobService.php")
publish_service = read_server("app/service/PublishService.php")
article_service = read_server("app/service/ArticleService.php")
controller = read_server("app/admin/controller/PublishJob.php")
route = read_server("route/app.php")
perm = read_server("app/middleware/AdminPermission.php")
migrations_dir = SERVER / "database/migrations"

# ---------- 1. 文件与契约端点 ----------
for rel in [
    "app/service/PublishJobService.php",
    "app/admin/controller/PublishJob.php",
    "tests/p3_publish_job/static_contract_checks.py",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

check(has_all(contract, [
    "  /publish-jobs:",
    "  /publish-jobs/{job_id}:",
    "  /publish-jobs/{job_id}/retry-failed:",
    "operationId: publishJobCreate",
    "operationId: publishJobList",
    "operationId: publishJobDetail",
    "operationId: publishJobRetryFailed",
    "Idempotency-Key",
    "x-conditional-permission",
    "PublishJobCreateRequest",
    "PublishJobItem",
    "PublishJobDetailResponse",
]), "契约 1.7.0-stage3 含 /publish-jobs 4 个端点与 PublishJob* schema")

for path in ["/publish-jobs:", "/publish-jobs/{job_id}:", "/publish-jobs/{job_id}/retry-failed:"]:
    check(path in contract, f"契约含路径 {path}")

# ---------- 2. 枚举与契约一致 ----------
check(
    schema_enum(contract, "PublishContentType") == php_const_list(service, "CONTENT_TYPE_ENUM") == [
        "resource", "article", "weekly"
    ],
    "PublishContentType 与 CONTENT_TYPE_ENUM 一致（resource/article/weekly）",
)
check(
    schema_enum(contract, "PublishJobAction") == php_const_list(service, "ACTION_ENUM") == [
        "publish", "offline"
    ],
    "PublishJobAction 与 ACTION_ENUM 一致（publish/offline）",
)
check(
    schema_enum(contract, "PublishChannelOutcome") == php_const_list(service, "CHANNEL_OUTCOME_ENUM"),
    "PublishChannelOutcome 与 CHANNEL_OUTCOME_ENUM 一致",
)
check(
    schema_enum(contract, "JobStatus") == php_const_list(service, "STATUS_ENUM"),
    "JobStatus 与 STATUS_ENUM 一致",
)
check(
    schema_enum(contract, "JobItemStatus") == php_const_list(service, "ITEM_STATUS_ENUM"),
    "JobItemStatus 与 ITEM_STATUS_ENUM 一致",
)
check("content_publish" in schema_enum(contract, "JobType"), "契约 JobType 含 content_publish")
check("publish.batch" in schema_enum(contract, "AuditAction"), "契约 AuditAction 含 publish.batch")
check("content_publish" in service, "服务使用 job_type=content_publish")

# ---------- 3. 路由 / 控制器 / 条件权限 ----------
check(has_all(route, [
    "Route::get('publish-jobs', '\\app\\admin\\controller\\PublishJob@index');",
    "Route::post('publish-jobs', '\\app\\admin\\controller\\PublishJob@store');",
    "Route::get('publish-jobs/<job_id>', '\\app\\admin\\controller\\PublishJob@show')",
    "Route::post('publish-jobs/<job_id>/retry-failed', '\\app\\admin\\controller\\PublishJob@retryFailed')",
    "'job_id' => '\\d+'",
]), "route/app.php 注册 /publish-jobs 4 路由并约束 job_id 为数字")

check(has_all(controller, [
    "public function index", "public function store", "public function show",
    "public function retryFailed", "idempotency-key", "ApiResponse::success($data, 'ok', 201)",
    "['job_id', 'created_at', 'updated_at']",
]), "PublishJob 控制器提供 index/store/show/retryFailed、Idempotency-Key 读取、201 与排序白名单")

check(has_all(perm, [
    "ROUTE_ANY_PERMISSIONS",
    "#^adminapi/publish-jobs$#",
    "#^adminapi/publish-jobs/\\d+$#",
    "#^adminapi/publish-jobs/\\d+/retry-failed$#",
    "'resource.publish'", "'article.publish'",
]), "AdminPermission 为 /publish-jobs* 配置任一发布权限放行，再由服务按 content_type 精确校验")

check(has_all(service, [
    "private function permissionForContentType(string $contentType): string",
    "return $contentType === 'resource' ? 'resource.publish' : 'article.publish';",
    "private function allowedContentTypes(array $context): array",
    "allowedContentTypes($context)",
]), "服务按 content_type 条件校验 resource.publish / article.publish，列表按权限过滤")

# ---------- 4. 请求校验与幂等 ----------
check(has_all(service, [
    "public const MAX_IDS = 100",
    "public const MAX_CHANNELS = 4",
    "public const MAX_RETRY = 3",
    "public const MIN_IDEMPOTENCY_KEY_LEN = 8",
    "public const MAX_IDEMPOTENCY_KEY_LEN = 64",
    "public const IDEMPOTENCY_TTL_DEFAULT = 86400",
    "public const IDEMPOTENCY_ROUTE = '/adminapi/publish-jobs'",
]), "服务常量：ids 1..100、channels 最多 4、重试上限 3、Idempotency-Key 8-64 与 24h")

check(has_all(service, [
    "InputValidator::requireEnum($data, 'content_type', self::CONTENT_TYPE_ENUM)",
    "InputValidator::optionalEnum($data, 'action', self::ACTION_ENUM, 'publish')",
    "count($raw) > self::MAX_IDS",
    "count($ids) !== count(array_unique($ids))",
    "array_is_list($raw)",
    "if ($id <= 0)",
    "count($raw) > self::MAX_CHANNELS",
    "count($channels) !== count(array_unique($channels))",
    "InputValidator::optionalString($data, 'reason', 512, true, '')",
    "InputValidator::failField('compliance_override.reason', '放行理由必填且为 4-500 字符')",
]), "请求校验覆盖 content_type/action/ids/channels/reason/compliance_override 与 422/40001")

check(has_all(service, [
    "private const CHANNEL_DEFAULT_PLATFORM = [",
    "'h5'        => 'h5'",
    "'mp-weixin' => 'mp-weixin'",
    "'app'       => 'android'",
    "'web'       => 'web'",
    "InputValidator::failField('platforms', 'platforms 与 channels 不一致', 40002)",
    "if ($isResourcePublish && !$channelsProvided)",
]), "platforms 默认映射与 channels 一致性校验（422/40002），资源发布 channels 必填")

check(has_all(service, [
    "if (strlen($key) < self::MIN_IDEMPOTENCY_KEY_LEN || strlen($key) > self::MAX_IDEMPOTENCY_KEY_LEN)",
    "InputValidator::failField('Idempotency-Key', 'Idempotency-Key 长度须为 8-64')",
    "hash_equals((string) $cached['request_hash'], $requestHash)",
    "throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致')",
    "Cache::store()->set($cacheKey",
    "$this->idempotencyTtl",
    "private function canonicalize(mixed $value): mixed",
]), "Idempotency-Key：长度校验 422/40001、规范化请求体哈希、同体重放、异体 409/40901、24h 缓存")

# ---------- 5. 复用 job/job_item 与逐条执行 ----------
check(has_all(service, [
    "'job_type'      => self::JOB_TYPE",
    "'status'        => 'running'",
    "'total_count'   => count($ids)",
    "'target_type'   => $contentType",
    "'target_key'    => $contentType . ':' . $id",
    "'resource_id'   => $contentType === 'resource' ? $id : 0",
    "'status'        => 'pending'",
    "'retry_count'   => 0",
]), "创建 job(job_type=content_publish, status=running) 与 job_item(target_type/target_key/resource_id)")

check(has_all(service, [
    "foreach ($itemIds as $targetId => $itemId) {",
    "$this->executeItem($jobId, $itemId, $contentType, (int) $targetId, $params, $context, false);",
    "catch (BusinessException $e)",
    "catch (\\Throwable $e)",
    "'status'        => $ok ? 'success' : 'failed'",
    "'error_code'    => $errorCode",
    "'error_message' => mb_substr($errorMessage, 0, 255)",
]), "同步逐条执行，单条失败只更新该 job_item 并继续，不中断其他条目")

check(has_all(service, [
    "private function recalcJob(int $jobId): array",
    "if ($failed === 0) {",
    "$status = 'success';",
    "} elseif ($success === 0) {",
    "$status = 'failed';",
    "} else {",
    "$status = 'partial_failed';",
]), "任务汇总状态三态：success / partial_failed / failed")

# ---------- 6. 复用既有发布/下线服务与合规 D-027 ----------
check(has_all(service, [
    "new PublishService($this->linkWhitelist)",
    "->publish($targetId, $publishData, $context, 'batch_publish')",
    "new ResourceService($this->linkWhitelist)",
    "->offline($targetId, ['reason' => $reason], $context)",
    "new ArticleService())->publishForBatch($targetId, $context, $publishData)",
    "new ArticleService())->offlineForBatch($targetId, $context, $reason)",
]), "资源/资讯/周报发布与下线复用既有 PublishService/ResourceService/ArticleService，不重复实现状态机")

check(has_all(service, [
    "ComplianceService::ERROR_CODE_HARD",
    "ComplianceService::ERROR_CODE_WARN",
    "in_array('mp-weixin', $channels, true)",
    "in_array($mpStatus, ['block', 'warn'], true)",
    "ARTICLE_CHANNELS = ['h5', 'mp-weixin', 'app', 'web']",
]) and "compliance" not in service.split("private function runArticleOffline")[1][:600],
    "合规仅针对 mp-weixin：hard/warn 42213/42214；web 不在拦截判断内，下线不扫描合规")

check(
    "$triggerType" in publish_service
    and "checkForPublish('resource', $resourceId, $triggerType, $context, $overrideReason)" in publish_service
    and "publishForBatch" in article_service
    and "executePublish($articleId, $context, $data, 'batch_publish', true)" in article_service
    and "executePublish($articleId, $context, $data, 'publish', false)" in article_service,
    "PublishService/ArticleService 支持批量 trigger_type=batch_publish 且保持单条 publish 默认行为",
)

check(has_all(service, [
    "private function runResourceOffline",
    "private function runArticleOffline",
]), "下线走独立分支，不触发合规扫描")

check(has_all(service, [
    "->offlineForBatch($targetId, $context, $reason)",
    "private function runResourceOffline",
]) and "Db::table('entitlement')" not in service and "revoked" not in service.lower(),
    "下线不写/不撤 entitlement，不物理删除内容")

check(
    "Db::table('publish_task')" not in service
    and "Db::table('entitlement')" not in service
    and "->update([" not in service.split("private function runResourcePublish")[1].split("private function runResourceOffline")[0]
    and "->update([" not in service.split("private function runArticlePublish")[1].split("private function runArticleOffline")[0],
    "服务不直接改写 publish_task/entitlement/内容表（发布与下线由既有服务处理）",
)

# ---------- 7. 逐条结果、重试与审计 ----------
check(has_all(service, [
    "'content_status'",
    "'task_ids'",
    "'blocked_channels'",
    "'channel_results'",
    "'mp_compliance'",
    "private function publishedChannelResults(array $channels, array $blockedChannels): array",
    "private function mpComplianceSummary(string $targetType, int $targetId): ?array",
    "ContentVisibilityService())->formatComplianceSummary($row)",
]), "PublishJobItem 输出 content_status/task_ids/blocked_channels/channel_results/mp_compliance")

check(has_all(service, [
    "public function listJobs(",
    "JSON_UNQUOTE(JSON_EXTRACT(`params`, '$.content_type'))",
    "JSON_UNQUOTE(JSON_EXTRACT(`params`, '$.action'))",
    "public function getJob(int $jobId, array $context): array",
    "private function findContentPublishJobOrFail(int $jobId): array",
    "'发布任务不存在'",
    "->order('item_id', 'asc')",
]), "列表支持 content_type/action/status 筛选与排序白名单，详情仅返回 content_publish 任务且 item 升序")

check(has_all(service, [
    "public function retryFailed(int $jobId, array $data, array $context): array",
    "->where('status', 'failed')",
    "if ((int) $item['retry_count'] >= self::MAX_RETRY)",
    "throw new BusinessException(409, 40902, '无失败项可重试')",
    "throw new BusinessException(409, 40902, '已达到重试上限')",
    "if ($overrideReason !== null) {",
    "$params['compliance_override'] = ['reason' => $overrideReason];",
    "$auditAfter['retried_item_ids'] = $retriedItemIds;",
]), "retry-failed 仅重试 failed 子项、上限 3、无失败项/达上限 409/40902、可带新 compliance_override")

check(has_all(service, [
    "(new AuditService())->write($actorId, 'publish.batch', 'job', (string) $jobId, null, $auditAfter)",
    "(new AuditService())->write(",
    "'publish.batch'",
    "'job'",
    "$auditAfter['content_type'] = $contentType;",
    "$auditAfter['action'] = $action;",
    "$auditAfter['ids'] = $ids;",
    "$auditAfter['channels'] = $channels;",
    "$auditAfter['platforms'] = $platforms ?? [];",
    "$auditAfter['job_id'] = $jobId;",
    "$auditAfter['failed_count'] = (int) $jobRow['failed_count'];",
]), "创建/重试写 publish.batch 审计（对象 job，含 content_type/action/ids/channels/platforms/job_id/failed_count/retried_item_ids）")

check(has_all(service, [
    "private function assertJobAccess(array $job, string $contentType, array $context): void",
    "if ($contentType !== 'resource') {",
    "if ((int) $job['created_by'] === $this->adminIdOf($context))",
    "resource_category_rel",
]), "资源任务按数据范围 self/category/all 过滤与校验，文章/周报无数据范围限制")

check(has_all(service, [
    "private function resourceSnapshot(array $row): array",
    "private function decodeJson(mixed $raw): ?array",
    "'status'   => (string) $row['status']",
    "'channels' => array_values(array_unique($channels))",
]), "before/after 快照脱敏（仅 status/channels/task_ids/blocked_channels/mp_compliance 等）")

# ---------- 8. 无新增 DDL / 不改只读契约与边界 ----------
migrations = sorted(p.name for p in migrations_dir.glob("*.sql")) if migrations_dir.is_dir() else []
check(
    not any("publish_job" in name or "content_publish" in name for name in migrations),
    "无新增 publish_job 表迁移（复用既有 job/job_item）",
)
check(
    "CREATE TABLE" not in service.upper() and "ALTER TABLE" not in service.upper(),
    "PublishJobService 不含 DDL（不新建/不改表）",
)
check(
    "resource.publish" in service and "article.publish" in service
    and "compliance_override" in service,
    "服务复用既有权限码 resource.publish/article.publish 与合规放行参数 compliance_override",
)
check(
    not re.search(r"BusinessException\(\s*\d+\s*,\s*40003", service),
    "不新增错误码（复用 40001/40002/40301/40401/40901/40902/42213/42214/50000）",
)

print(f"\np3_publish_job 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
