<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 第二批 A（A-17）批量改价/付费策略与 job/job_item 测试（service + 数据库）
 * 覆盖：静态路由/权限/迁移核对；请求级预校验（resource_ids/值域/confirm/双权限，不建 job）；
 *       逐条独立事务成功/失败原因、before/after、resource.update 与 resource.batch_price 审计；
 *       job 汇总状态 success/partial_failed/failed；列表分页筛选排序与数据范围；
 *       详情 404/403；失败项重试（confirm、上限 3、独立事务成功/失败、retried_item_ids 审计）。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p1fix2a/batch_pricing_flow.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\middleware\AdminPermission;
use app\service\BatchPricingService;
use app\service\ResourceService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function t2bAssert(bool $cond, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

function t2bExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        t2bAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        t2bAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        t2bAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function t2bExpectField(callable $fn, int $http, int $code, string $field, string $name): void
{
    try {
        $fn();
        t2bAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? null) : null;
        $hasField = is_array($fields)
            && array_key_exists($field, $fields)
            && is_array($fields[$field])
            && $fields[$field] !== [];
        t2bAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasField,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        t2bAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function t2bContext(int $adminId, string $scope, array $categoryIds, array $permissions): array
{
    return [
        'admin'           => [
            'admin_id'     => $adminId,
            'data_scope'   => $scope,
            'category_ids' => $categoryIds,
        ],
        'permissions'     => $permissions,
        'active_role_ids' => [],
        'data_scope'      => $scope,
        'category_ids'    => $categoryIds,
    ];
}

$suffix = bin2hex(random_bytes(4));
$resourceIds = [];
$categoryIds = [];
$jobIds = [];
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$otherActorId = $actorId + 900000 + random_int(1, 9999);
$allPermissions = AdminSeedData::permissionCodes();
$superCtx = t2bContext($actorId, 'all', [], $allPermissions);
$actorSelfCtx = t2bContext($actorId, 'self', [], $allPermissions);
$otherSelfCtx = t2bContext($otherActorId, 'self', [], $allPermissions);
$noPriceCtx = t2bContext($actorId, 'all', [], ['resource.edit', 'resource.view']);
$noEditCtx = t2bContext($actorId, 'all', [], ['resource.price', 'resource.view']);

try {
    // 0. 静态核对：权限映射、路由、控制器、迁移脚本
    $ref = new ReflectionClass(AdminPermission::class);
    $permConst = $ref->getReflectionConstant('ROUTE_PERMISSIONS');
    $routePermissions = $permConst === false ? [] : $permConst->getValue();
    $permMap = [];
    foreach ($routePermissions as [$method, $pattern, $permCode]) {
        $permMap[$method . ' ' . $pattern] = $permCode;
    }
    t2bAssert(
        ($permMap['POST #^adminapi/resources/batch-pricing$#'] ?? '') === 'resource.edit',
        '权限映射：POST /resources/batch-pricing → resource.edit'
    );
    t2bAssert(
        ($permMap['GET #^adminapi/batch-jobs$#'] ?? '') === 'resource.price',
        '权限映射：GET /batch-jobs → resource.price'
    );
    t2bAssert(
        ($permMap['GET #^adminapi/batch-jobs/\d+$#'] ?? '') === 'resource.price',
        '权限映射：GET /batch-jobs/{id} → resource.price'
    );
    t2bAssert(
        ($permMap['POST #^adminapi/batch-jobs/\d+/retry-failed$#'] ?? '') === 'resource.edit',
        '权限映射：POST /batch-jobs/{id}/retry-failed → resource.edit'
    );
    $permissionSource = (string) file_get_contents(dirname(__DIR__, 2) . '/app/middleware/AdminPermission.php');
    t2bAssert(
        str_contains($permissionSource, 'ROUTE_EXTRA_PERMISSIONS')
        && str_contains($permissionSource, 'resource.price'),
        '权限中间件对批量改价/重试追加 resource.price 权限校验'
    );
    $routeSource = (string) file_get_contents(dirname(__DIR__, 2) . '/route/app.php');
    t2bAssert(
        str_contains($routeSource, "resources/batch-pricing")
        && str_contains($routeSource, "batch-jobs'")
        && str_contains($routeSource, "batch-jobs/<job_id>")
        && str_contains($routeSource, "retry-failed"),
        '路由文件注册批量改价与 batch-jobs 查询/重试'
    );
    t2bAssert(
        is_file(dirname(__DIR__, 2) . '/app/admin/controller/BatchJob.php')
        && is_file(dirname(__DIR__, 2) . '/app/service/BatchPricingService.php'),
        'BatchJob 控制器与 BatchPricingService 文件存在'
    );
    $migration = (string) file_get_contents(
        dirname(__DIR__, 2) . '/database/migrations/20261216_0006_create_job_tables.sql'
    );
    t2bAssert(
        str_contains($migration, 'CREATE TABLE IF NOT EXISTS `job`')
        && str_contains($migration, 'CREATE TABLE IF NOT EXISTS `job_item`')
        && str_contains($migration, 'uk_job_item_job_resource')
        && str_contains($migration, 'INSERT IGNORE INTO `schema_migrations`'),
        'job/job_item 幂等迁移含唯一键与 schema_migrations 登记'
    );

    $tables = [];
    foreach (Db::query('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()') as $row) {
        $tables[] = (string) ($row['t'] ?? array_values($row)[0]);
    }
    t2bAssert(
        in_array('job', $tables, true) && in_array('job_item', $tables, true),
        'job/job_item 表已迁移'
    );

    $resourceService = new ResourceService(linkWhitelist: new LinkWhitelist(['example.com']));
    $batchService = new BatchPricingService();

    $now = date('Y-m-d H:i:s');
    $catId = (int) Db::table('resource_category')->insertGetId([
        'parent_id'  => 0,
        'name'       => "批量改价分类-{$suffix}",
        'slug'       => "batch-cat-{$suffix}",
        'sort'       => 0,
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $categoryIds[] = $catId;
    $categoryCtx = t2bContext($actorId, 'category', [$catId], $allPermissions);

    $r1 = $resourceService->create([
        'type'         => 'document',
        'title'        => "批量资源1-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
        'is_paid'      => true,
        'price_cents'  => 1000,
        'category_ids' => [$catId],
    ], $superCtx);
    $r1Id = (int) $r1['resource_id'];
    $resourceIds[] = $r1Id;

    $r2 = $resourceService->create([
        'type'         => 'document',
        'title'        => "批量资源2-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
        'is_paid'      => true,
        'price_cents'  => 1000,
    ], $superCtx);
    $r2Id = (int) $r2['resource_id'];
    $resourceIds[] = $r2Id;

    $r4 = $resourceService->create([
        'type'         => 'document',
        'title'        => "批量资源4-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
        'is_paid'      => true,
        'price_cents'  => 1000,
    ], $superCtx);
    $r4Id = (int) $r4['resource_id'];
    $resourceIds[] = $r4Id;

    $missingId = 900000000 + random_int(1, 999999);
    while (Db::table('resource')->where('resource_id', $missingId)->find() !== null) {
        $missingId++;
    }

    // 1. 请求级预校验（不建 job）
    $jobsBefore = (int) Db::table('job')->where('created_by', $actorId)->count();

    t2bExpectField(
        fn () => $batchService->createBatchPricing(['resource_ids' => [$r1Id], 'price_cents' => 1200], $superCtx),
        422,
        40001,
        'confirm',
        '缺 confirm 返回 422/40001 data.fields.confirm'
    );
    t2bExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$r1Id], 'price_cents' => 1200, 'confirm' => false],
            $superCtx
        ),
        422,
        40001,
        'confirm',
        'confirm=false 返回 422/40001 data.fields.confirm'
    );
    t2bExpectField(
        fn () => $batchService->createBatchPricing(['price_cents' => 1200, 'confirm' => true], $superCtx),
        422,
        40001,
        'resource_ids',
        '缺 resource_ids 返回 422 data.fields.resource_ids'
    );
    t2bExpectField(
        fn () => $batchService->createBatchPricing(['resource_ids' => [], 'price_cents' => 1200, 'confirm' => true], $superCtx),
        422,
        40001,
        'resource_ids',
        'resource_ids 为空返回 422 data.fields.resource_ids'
    );
    t2bExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$r1Id, $r1Id], 'price_cents' => 1200, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'resource_ids',
        'resource_ids 重复返回 422 data.fields.resource_ids'
    );
    t2bExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [0], 'price_cents' => 1200, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'resource_ids',
        'resource_ids 含非正整数返回 422 data.fields.resource_ids'
    );
    $tooMany = range(1, 201);
    t2bExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => $tooMany, 'price_cents' => 1200, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'resource_ids',
        'resource_ids 超过 200 返回 422 data.fields.resource_ids'
    );
    t2bExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$r1Id], 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'fields',
        'access_mode/is_paid/price_cents 全部省略返回 422 data.fields'
    );
    t2bExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$r1Id], 'access_mode' => 'vip', 'confirm' => true],
            $superCtx
        ),
        422,
        40002,
        'access_mode',
        'access_mode 枚举非法返回 422/40002 data.fields.access_mode'
    );
    t2bExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$r1Id], 'price_cents' => -1, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'price_cents',
        'price_cents 负数返回 422/40001 data.fields.price_cents'
    );
    t2bExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$r1Id], 'price_cents' => 10000000000, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'price_cents',
        'price_cents 超上限返回 422/40001 data.fields.price_cents'
    );
    t2bExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$r1Id], 'price_cents' => 1200, 'reason' => str_repeat('x', 256), 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'reason',
        'reason 超 255 字符返回 422 data.fields.reason'
    );
    t2bExpectBiz(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$r1Id], 'price_cents' => 1200, 'confirm' => true],
            $noPriceCtx
        ),
        403,
        40301,
        '缺少 resource.price 权限返回 403/40301'
    );
    t2bExpectBiz(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$r1Id], 'price_cents' => 1200, 'confirm' => true],
            $noEditCtx
        ),
        403,
        40301,
        '缺少 resource.edit 权限返回 403/40301'
    );
    t2bAssert(
        (int) Db::table('job')->where('created_by', $actorId)->count() === $jobsBefore,
        '请求级预校验失败不创建 job'
    );

    // 2. 部分失败批次：成功项更新、失败项记录 40401、逐条独立事务
    $r1VersionBefore = (int) Db::table('resource')->where('resource_id', $r1Id)->value('version');
    $r2VersionBefore = (int) Db::table('resource')->where('resource_id', $r2Id)->value('version');
    $partial = $batchService->createBatchPricing([
        'resource_ids' => [$r1Id, $missingId, $r2Id],
        'access_mode'  => 'both',
        'is_paid'      => true,
        'price_cents'  => 2500,
        'reason'       => '批量改价测试',
        'confirm'      => true,
    ], $superCtx);
    $partialJobId = (int) ($partial['job']['job_id'] ?? 0);
    $jobIds[] = $partialJobId;

    t2bAssert(
        $partialJobId > 0
        && ($partial['job']['job_type'] ?? '') === 'batch_resource_pricing'
        && ($partial['job']['status'] ?? '') === 'partial_failed'
        && ($partial['job']['total_count'] ?? -1) === 3
        && ($partial['job']['success_count'] ?? -1) === 2
        && ($partial['job']['failed_count'] ?? -1) === 1
        && ($partial['job']['created_by'] ?? 0) === $actorId,
        '部分失败任务汇总 status=partial_failed / total 3 / success 2 / failed 1'
    );
    t2bAssert(
        is_array($partial['job']['params'] ?? null)
        && ($partial['job']['params']['resource_ids'] ?? []) === [$r1Id, $missingId, $r2Id]
        && ($partial['job']['params']['access_mode'] ?? '') === 'both'
        && ($partial['job']['params']['is_paid'] ?? null) === true
        && ($partial['job']['params']['price_cents'] ?? null) === 2500
        && ($partial['job']['params']['reason'] ?? '') === '批量改价测试',
        'job.params 快照包含 resource_ids 与目标付费字段/reason'
    );
    $itemIds = array_map('intval', array_column($partial['items'] ?? [], 'item_id'));
    $sortedItemIds = $itemIds;
    sort($sortedItemIds);
    t2bAssert(
        count($itemIds) === 3 && $itemIds === $sortedItemIds,
        'BatchJobDetail.items 含 3 项且按 item_id 升序'
    );
    $byResource = [];
    foreach (($partial['items'] ?? []) as $item) {
        $byResource[(int) $item['resource_id']] = $item;
    }
    $missingItem = $byResource[$missingId] ?? null;
    $r1Item = $byResource[$r1Id] ?? null;
    t2bAssert(
        is_array($missingItem)
        && $missingItem['status'] === 'failed'
        && $missingItem['error_code'] === 40401
        && is_string($missingItem['error_message'])
        && $missingItem['error_message'] !== ''
        && $missingItem['retry_count'] === 0,
        '不存在资源项 status=failed / error_code=40401 / 有失败原因 / retry_count=0'
    );
    t2bAssert(
        is_array($r1Item)
        && $r1Item['status'] === 'success'
        && $r1Item['error_code'] === null
        && $r1Item['error_message'] === null
        && $r1Item['retry_count'] === 0
        && ($r1Item['before']['access_mode'] ?? '') === 'single_purchase'
        && ($r1Item['before']['is_paid'] ?? null) === true
        && ($r1Item['before']['price_cents'] ?? null) === 1000
        && ($r1Item['after']['access_mode'] ?? '') === 'both'
        && ($r1Item['after']['is_paid'] ?? null) === true
        && ($r1Item['after']['price_cents'] ?? null) === 2500,
        '成功项记录 before/after 付费字段快照且错误为空'
    );
    $r1Row = Db::table('resource')->where('resource_id', $r1Id)->find();
    $r2Row = Db::table('resource')->where('resource_id', $r2Id)->find();
    t2bAssert(
        $r1Row !== null && (string) $r1Row['access_mode'] === 'both'
        && (int) $r1Row['is_paid'] === 1 && (string) $r1Row['price'] === '25.00'
        && (int) $r1Row['version'] === $r1VersionBefore + 1,
        '资源1 成功更新 access_mode/is_paid/price 且 version+1'
    );
    t2bAssert(
        $r2Row !== null && (int) $r2Row['version'] === $r2VersionBefore + 1
        && (string) $r2Row['price'] === '25.00',
        '资源2 成功更新且 version+1（不受失败项影响）'
    );
    t2bAssert(
        (int) Db::table('audit_log')
            ->where('action', 'resource.update')
            ->where('object_type', 'resource')
            ->where('object_id', (string) $r1Id)
            ->count() >= 1,
        '成功项写 resource.update 审计'
    );
    $batchAudit = Db::table('audit_log')
        ->where('action', 'resource.batch_price')
        ->where('object_type', 'job')
        ->where('object_id', (string) $partialJobId)
        ->order('audit_id', 'desc')
        ->find();
    $batchAuditAfter = $batchAudit !== null ? json_decode((string) $batchAudit['after_value'], true) : null;
    t2bAssert(
        is_array($batchAuditAfter)
        && ($batchAuditAfter['total_count'] ?? -1) === 3
        && ($batchAuditAfter['success_count'] ?? -1) === 2
        && ($batchAuditAfter['failed_count'] ?? -1) === 1,
        '批量任务写 resource.batch_price 审计（对象 job，after 含汇总计数）'
    );

    // 3. 全成功 / 全失败批次
    $r1Version2 = (int) Db::table('resource')->where('resource_id', $r1Id)->value('version');
    $allSuccess = $batchService->createBatchPricing([
        'resource_ids' => [$r1Id],
        'price_cents'  => 3000,
        'confirm'      => true,
    ], $superCtx);
    $successJobId = (int) ($allSuccess['job']['job_id'] ?? 0);
    $jobIds[] = $successJobId;
    $r1RowAfterSuccess = Db::table('resource')->where('resource_id', $r1Id)->find();
    t2bAssert(
        ($allSuccess['job']['status'] ?? '') === 'success'
        && ($allSuccess['job']['total_count'] ?? -1) === 1
        && ($allSuccess['job']['success_count'] ?? -1) === 1
        && ($allSuccess['job']['failed_count'] ?? -1) === 0
        && $r1RowAfterSuccess !== null
        && (string) $r1RowAfterSuccess['price'] === '30.00'
        && (string) $r1RowAfterSuccess['access_mode'] === 'both'
        && (int) $r1RowAfterSuccess['version'] === $r1Version2 + 1,
        '全成功批次 status=success 且仅更新 price（保留其他字段）'
    );

    $allFail = $batchService->createBatchPricing([
        'resource_ids' => [$missingId],
        'price_cents'  => 5000,
        'confirm'      => true,
    ], $superCtx);
    $failJobId = (int) ($allFail['job']['job_id'] ?? 0);
    $jobIds[] = $failJobId;
    t2bAssert(
        ($allFail['job']['status'] ?? '') === 'failed'
        && ($allFail['job']['total_count'] ?? -1) === 1
        && ($allFail['job']['success_count'] ?? -1) === 0
        && ($allFail['job']['failed_count'] ?? -1) === 1
        && ($allFail['items'][0]['error_code'] ?? null) === 40401,
        '全失败批次 status=failed 且返回逐条失败原因'
    );

    // 4. 列表、筛选、排序、数据范围与详情
    $listAll = $batchService->listJobs(
        ['job_type' => '', 'status' => ''],
        1,
        20,
        'job_id',
        'desc',
        $superCtx
    );
    t2bAssert(
        ($listAll['total'] ?? 0) >= 3
        && ($listAll['page'] ?? 0) === 1
        && ($listAll['page_size'] ?? 0) === 20
        && (int) ($listAll['list'][0]['job_id'] ?? 0) === $failJobId,
        '任务列表默认 job_id 倒序分页'
    );
    $listSuccess = $batchService->listJobs(
        ['job_type' => 'batch_resource_pricing', 'status' => 'success'],
        1,
        20,
        'job_id',
        'desc',
        $superCtx
    );
    $allStatusSuccess = true;
    foreach (($listSuccess['list'] ?? []) as $job) {
        if (($job['status'] ?? '') !== 'success') {
            $allStatusSuccess = false;
        }
    }
    t2bAssert(
        ($listSuccess['total'] ?? 0) >= 1 && $allStatusSuccess,
        '任务列表按 job_type/status 筛选生效'
    );
    t2bExpectBiz(
        fn () => $batchService->listJobs(['job_type' => 'bad'], 1, 20, 'job_id', 'desc', $superCtx),
        422,
        40002,
        '任务列表非法 job_type 返回 422/40002'
    );
    t2bExpectBiz(
        fn () => $batchService->listJobs(['status' => 'bad'], 1, 20, 'job_id', 'desc', $superCtx),
        422,
        40002,
        '任务列表非法 status 返回 422/40002'
    );
    t2bExpectBiz(
        fn () => $batchService->listJobs([], 1, 20, 'bad_field', 'desc', $superCtx),
        422,
        40001,
        '任务列表非法排序字段返回 422/40001'
    );
    $listOther = $batchService->listJobs([], 1, 20, 'job_id', 'desc', $otherSelfCtx);
    t2bAssert(($listOther['total'] ?? -1) === 0, 'self 数据范围他人看不到任务');
    $listSelf = $batchService->listJobs([], 1, 20, 'job_id', 'desc', $actorSelfCtx);
    t2bAssert(($listSelf['total'] ?? 0) >= 3, 'self 数据范围本人能看到自己创建的任务');

    $detail = $batchService->getJob($partialJobId, $superCtx);
    t2bAssert(
        (int) ($detail['job']['job_id'] ?? 0) === $partialJobId
        && count($detail['items'] ?? []) === 3,
        '任务详情返回 job 与全部 items'
    );
    t2bExpectBiz(
        fn () => $batchService->getJob(999999999, $superCtx),
        404,
        40401,
        '任务不存在返回 404/40401'
    );
    t2bExpectBiz(
        fn () => $batchService->getJob($partialJobId, $otherSelfCtx),
        403,
        40301,
        '任务超出数据范围返回 403/40301'
    );

    // 5. 失败项重试：confirm/权限/上限 3/retry_count/审计 retried_item_ids
    t2bExpectBiz(
        fn () => $batchService->retryFailed($successJobId, ['confirm' => true], $superCtx),
        409,
        40902,
        'success 任务不可重试返回 409/40902'
    );
    t2bExpectField(
        fn () => $batchService->retryFailed($partialJobId, [], $superCtx),
        422,
        40001,
        'confirm',
        '重试缺 confirm 返回 422 data.fields.confirm'
    );
    t2bExpectBiz(
        fn () => $batchService->retryFailed($partialJobId, ['confirm' => true], $noPriceCtx),
        403,
        40301,
        '重试缺少 resource.price 权限返回 403/40301'
    );

    $failedItemId = (int) ($missingItem['item_id'] ?? 0);
    $retry1 = $batchService->retryFailed($partialJobId, ['confirm' => true, 'reason' => '第一次重试'], $superCtx);
    $retryByRes = [];
    foreach (($retry1['items'] ?? []) as $item) {
        $retryByRes[(int) $item['resource_id']] = $item;
    }
    t2bAssert(
        ($retry1['job']['status'] ?? '') === 'partial_failed'
        && ($retry1['job']['success_count'] ?? -1) === 2
        && ($retry1['job']['failed_count'] ?? -1) === 1
        && ($retryByRes[$missingId]['status'] ?? '') === 'failed'
        && ($retryByRes[$missingId]['retry_count'] ?? -1) === 1
        && ($retryByRes[$missingId]['error_code'] ?? null) === 40401
        && ($retryByRes[$r1Id]['retry_count'] ?? -1) === 0,
        '重试失败项 retry_count+1 且成功项不受影响'
    );
    $retryAudit = Db::table('audit_log')
        ->where('action', 'resource.batch_price')
        ->where('object_type', 'job')
        ->where('object_id', (string) $partialJobId)
        ->order('audit_id', 'desc')
        ->find();
    $retryAfter = $retryAudit !== null ? json_decode((string) $retryAudit['after_value'], true) : null;
    t2bAssert(
        is_array($retryAfter)
        && is_array($retryAfter['retried_item_ids'] ?? null)
        && in_array($failedItemId, $retryAfter['retried_item_ids'], true),
        '重试写 resource.batch_price 审计且 after 记录 retried_item_ids'
    );
    $batchService->retryFailed($partialJobId, ['confirm' => true], $superCtx);
    $retry3 = $batchService->retryFailed($partialJobId, ['confirm' => true], $superCtx);
    $retryByRes3 = [];
    foreach (($retry3['items'] ?? []) as $item) {
        $retryByRes3[(int) $item['resource_id']] = $item;
    }
    t2bAssert(
        ($retryByRes3[$missingId]['retry_count'] ?? -1) === 3,
        '失败项第 3 次重试后 retry_count=3'
    );
    t2bExpectBiz(
        fn () => $batchService->retryFailed($partialJobId, ['confirm' => true], $superCtx),
        409,
        40902,
        '重试达到上限 3 返回 409/40902'
    );

    // 6. 数据范围失败项重试成功（category 范围失败 -> all 范围重试成功）
    $r4Before = Db::table('resource')->where('resource_id', $r4Id)->find();
    $catJob = $batchService->createBatchPricing([
        'resource_ids' => [$r4Id],
        'price_cents'  => 8800,
        'confirm'      => true,
    ], $categoryCtx);
    $catJobId = (int) ($catJob['job']['job_id'] ?? 0);
    $jobIds[] = $catJobId;
    $catItemId = (int) ($catJob['items'][0]['item_id'] ?? 0);
    $r4AfterCatFail = Db::table('resource')->where('resource_id', $r4Id)->find();
    t2bAssert(
        ($catJob['job']['status'] ?? '') === 'failed'
        && ($catJob['items'][0]['status'] ?? '') === 'failed'
        && ($catJob['items'][0]['error_code'] ?? null) === 40301
        && $r4Before !== null && $r4AfterCatFail !== null
        && (string) $r4AfterCatFail['price'] === (string) $r4Before['price']
        && (int) $r4AfterCatFail['version'] === (int) $r4Before['version'],
        '超出数据范围的项记 40301 失败且不修改资源'
    );
    $catRetry = $batchService->retryFailed($catJobId, ['confirm' => true], $superCtx);
    $r4AfterRetry = Db::table('resource')->where('resource_id', $r4Id)->find();
    t2bAssert(
        ($catRetry['job']['status'] ?? '') === 'success'
        && ($catRetry['job']['success_count'] ?? -1) === 1
        && ($catRetry['job']['failed_count'] ?? -1) === 0
        && ($catRetry['items'][0]['status'] ?? '') === 'success'
        && ($catRetry['items'][0]['error_code'] ?? null) === null
        && ($catRetry['items'][0]['error_message'] ?? null) === null
        && ($catRetry['items'][0]['retry_count'] ?? -1) === 1
        && ($catRetry['items'][0]['after']['price_cents'] ?? null) === 8800
        && $r4AfterRetry !== null
        && (string) $r4AfterRetry['price'] === '88.00'
        && (int) $r4AfterRetry['version'] === (int) $r4Before['version'] + 1,
        '失败项在 all 范围重试成功，更新资源与 item 状态/retry_count'
    );
    $catRetryAudit = Db::table('audit_log')
        ->where('action', 'resource.batch_price')
        ->where('object_type', 'job')
        ->where('object_id', (string) $catJobId)
        ->order('audit_id', 'desc')
        ->find();
    $catRetryAfter = $catRetryAudit !== null ? json_decode((string) $catRetryAudit['after_value'], true) : null;
    t2bAssert(
        is_array($catRetryAfter)
        && in_array($catItemId, ($catRetryAfter['retried_item_ids'] ?? []), true)
        && ($catRetryAfter['status'] ?? '') === 'success',
        '重试成功审计记录 retried_item_ids 与最新汇总状态'
    );

    // 7. 逐条数据范围：self 范围他人资源记 40301 失败
    $otherJob = $batchService->createBatchPricing([
        'resource_ids' => [$r1Id],
        'price_cents'  => 9999,
        'confirm'      => true,
    ], $otherSelfCtx);
    $otherJobId = (int) ($otherJob['job']['job_id'] ?? 0);
    $jobIds[] = $otherJobId;
    t2bAssert(
        $otherJobId > 0
        && ($otherJob['job']['created_by'] ?? 0) === $otherActorId
        && ($otherJob['job']['status'] ?? '') === 'failed'
        && ($otherJob['items'][0]['error_code'] ?? null) === 40301,
        'self 范围任务记录创建人且越界资源项失败 40301'
    );
} catch (Throwable $e) {
    t2bAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    try {
        if ($jobIds !== []) {
            Db::table('job_item')->whereIn('job_id', $jobIds)->delete();
            Db::table('job')->whereIn('job_id', $jobIds)->delete();
        }
        if ($resourceIds !== []) {
            Db::table('publish_task')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_channel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_asset')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_category_rel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_tag_rel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_owner')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource')->whereIn('resource_id', $resourceIds)->delete();
        }
        if ($categoryIds !== []) {
            Db::table('resource_category')->whereIn('category_id', $categoryIds)->delete();
        }
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "p1fix2a A-17 批量改价/job 测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
