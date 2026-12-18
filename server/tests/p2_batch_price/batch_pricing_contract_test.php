<?php
declare(strict_types=1);

/**
 * 阶段 2 · p2_batch_price 批量定价契约边界与失败用例测试（service + 数据库）
 *
 * 基线：contracts/admin.yaml 0.6.0-stage3 批量定价 4 端点（沿用 1A 语义、不重复设计）。
 * 覆盖：
 *   1) JobType/JobStatus/JobItemStatus 枚举与契约一致（筛选续段可用，非法仍 422/40002）；
 *   2) 请求级失败用例：confirm 严格 true、price_cents 负数/超上限/浮点/字符串/布尔、
 *      access_mode 非法、is_paid 非法、reason 超 255、resource_ids 缺失/空/重复/非正整数/超 200/非列表、
 *      双权限缺失；失败均不创建 job；
 *   3) 金额边界：0 元（price "0.00"）与上限 9999999999 分（price "99999999.99"），整数分入参/DB decimal(10,2)；
 *   4) 越权分类：category 范围越界项记 40301 失败且不改资源，同批允许项成功（partial_failed）；
 *   5) 审计：逐条 resource.update（actor/时间/before/after/原因）与任务级 resource.batch_price（job），
 *      失败项不写 resource.update；重试审计记录 retried_item_ids/reason；
 *   6) 结果明细/列表筛选/数据范围/重试上限 3 与成功项不重复执行（契约未定义 Idempotency-Key，见 P2-21）。
 *
 * 前置：已执行 php think db:migrate && php think db:seed（需 MySQL/MariaDB）
 * 用法：cd server && php tests/p2_batch_price/batch_pricing_contract_test.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\BatchPricingService;
use app\service\ResourceService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function p2bpAssert(bool $cond, string $name, string $detail = ''): void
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

function p2bpExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        p2bpAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        p2bpAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        p2bpAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function p2bpExpectField(callable $fn, int $http, int $code, string $field, string $name): void
{
    try {
        $fn();
        p2bpAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? null) : null;
        $hasField = is_array($fields)
            && array_key_exists($field, $fields)
            && is_array($fields[$field])
            && $fields[$field] !== [];
        p2bpAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasField,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        p2bpAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function p2bpContext(int $adminId, string $scope, array $categoryIds, array $permissions): array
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
$auditMaxId = 0;

try {
    $actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
    if ($actorId <= 0) {
        echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
        exit(1);
    }
    $auditMaxId = (int) Db::table('audit_log')->max('audit_id');
    $otherActorId = $actorId + 900000 + random_int(1, 9999);
    $allPermissions = AdminSeedData::permissionCodes();
    $superCtx = p2bpContext($actorId, 'all', [], $allPermissions);
    $actorSelfCtx = p2bpContext($actorId, 'self', [], $allPermissions);
    $otherSelfCtx = p2bpContext($otherActorId, 'self', [], $allPermissions);
    $noPriceCtx = p2bpContext($actorId, 'all', [], ['resource.edit', 'resource.view']);
    $noEditCtx = p2bpContext($actorId, 'all', [], ['resource.price', 'resource.view']);

    // 0. 服务常量与契约枚举一致
    $ref = new ReflectionClass(BatchPricingService::class);
    p2bpAssert(
        $ref->getConstant('JOB_TYPE_ENUM') === [
            'batch_resource_pricing',
            'resource_import',
            'biji_import',
            'link_check',
            'pay_reconcile_daily',
            'stat_daily_rollup',
        ],
        'JOB_TYPE_ENUM 与契约 JobType（含阶段 2 续段）一致'
    );
    p2bpAssert(
        $ref->getConstant('JOB_STATUS_ENUM') === [
            'pending',
            'running',
            'success',
            'partial_failed',
            'failed',
            'cancelled',
        ],
        'JOB_STATUS_ENUM 与契约 JobStatus 一致'
    );
    p2bpAssert(
        $ref->getConstant('ITEM_STATUS_ENUM') === [
            'pending',
            'running',
            'success',
            'failed',
            'skipped',
        ],
        'ITEM_STATUS_ENUM 与契约 JobItemStatus 一致'
    );

    $resourceService = new ResourceService(linkWhitelist: new LinkWhitelist(['example.com']));
    $batchService = new BatchPricingService();

    $now = date('Y-m-d H:i:s');
    $catId = (int) Db::table('resource_category')->insertGetId([
        'parent_id'  => 0,
        'name'       => "P2批量定价分类-{$suffix}",
        'slug'       => "p2-batch-cat-{$suffix}",
        'sort'       => 0,
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $categoryIds[] = $catId;
    $categoryCtx = p2bpContext($actorId, 'category', [$catId], $allPermissions);

    $rCat = $resourceService->create([
        'type'         => 'document',
        'title'        => "P2批量资源-分类内-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
        'is_paid'      => true,
        'price_cents'  => 1000,
        'category_ids' => [$catId],
    ], $superCtx);
    $rCatId = (int) $rCat['resource_id'];
    $resourceIds[] = $rCatId;

    $rOut1 = $resourceService->create([
        'type'         => 'document',
        'title'        => "P2批量资源-分类外1-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
        'is_paid'      => true,
        'price_cents'  => 1000,
    ], $superCtx);
    $rOut1Id = (int) $rOut1['resource_id'];
    $resourceIds[] = $rOut1Id;

    $rOut2 = $resourceService->create([
        'type'         => 'document',
        'title'        => "P2批量资源-分类外2-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
        'is_paid'      => true,
        'price_cents'  => 1000,
    ], $superCtx);
    $rOut2Id = (int) $rOut2['resource_id'];
    $resourceIds[] = $rOut2Id;

    $missingId = 900000000 + random_int(1, 999999);
    while (Db::table('resource')->where('resource_id', $missingId)->find() !== null) {
        $missingId++;
    }

    // 1. 请求级失败用例（均不建 job）
    $batchJobsBefore = (int) Db::table('job')
        ->where('job_type', 'batch_resource_pricing')
        ->where('created_by', $actorId)
        ->count();

    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'price_cents' => 100, 'confirm' => 1],
            $superCtx
        ),
        422,
        40001,
        'confirm',
        'confirm=1（非严格 true）返回 422/40001 data.fields.confirm'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'price_cents' => 100, 'confirm' => 'true'],
            $superCtx
        ),
        422,
        40001,
        'confirm',
        'confirm="true"（字符串）返回 422/40001 data.fields.confirm'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'price_cents' => -1, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'price_cents',
        'price_cents=-1 负数返回 422/40001 data.fields.price_cents'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'price_cents' => 10000000000, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'price_cents',
        'price_cents=10000000000 超上限返回 422/40001 data.fields.price_cents'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'price_cents' => 1.5, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'price_cents',
        'price_cents=1.5 浮点返回 422/40001 data.fields.price_cents'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'price_cents' => true, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'price_cents',
        'price_cents=true 布尔返回 422/40001 data.fields.price_cents'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'price_cents' => 'abc', 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'price_cents',
        'price_cents="abc" 非整数返回 422/40001 data.fields.price_cents'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'access_mode' => 'vip', 'confirm' => true],
            $superCtx
        ),
        422,
        40002,
        'access_mode',
        'access_mode 非法枚举返回 422/40002 data.fields.access_mode'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'is_paid' => 'yes', 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'is_paid',
        'is_paid 非布尔返回 422/40001 data.fields.is_paid'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'price_cents' => 100, 'reason' => str_repeat('x', 256), 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'reason',
        'reason 超 255 返回 422/40001 data.fields.reason'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => ['not-id' => 1], 'price_cents' => 100, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'resource_ids',
        'resource_ids 非列表（关联数组）返回 422/40001 data.fields.resource_ids'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId, 'abc'], 'price_cents' => 100, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'resource_ids',
        'resource_ids 含非正整数元素返回 422/40001 data.fields.resource_ids'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId, $rCatId], 'price_cents' => 100, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'resource_ids',
        'resource_ids 重复返回 422/40001 data.fields.resource_ids'
    );
    p2bpExpectField(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => range(1, 201), 'price_cents' => 100, 'confirm' => true],
            $superCtx
        ),
        422,
        40001,
        'resource_ids',
        'resource_ids 超过 200 返回 422/40001 data.fields.resource_ids'
    );
    p2bpExpectBiz(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'price_cents' => 100, 'confirm' => true],
            $noPriceCtx
        ),
        403,
        40301,
        '缺 resource.price 返回 403/40301'
    );
    p2bpExpectBiz(
        fn () => $batchService->createBatchPricing(
            ['resource_ids' => [$rCatId], 'price_cents' => 100, 'confirm' => true],
            $noEditCtx
        ),
        403,
        40301,
        '缺 resource.edit 返回 403/40301'
    );
    p2bpAssert(
        (int) Db::table('job')
            ->where('job_type', 'batch_resource_pricing')
            ->where('created_by', $actorId)
            ->count() === $batchJobsBefore,
        '请求级失败用例均不创建 job'
    );

    // 2. 金额边界：0 元 + reason 255 边界，逐条审计可追溯
    $reason255 = str_repeat('r', 255);
    $zeroJob = $batchService->createBatchPricing([
        'resource_ids' => [$rCatId],
        'access_mode'  => 'free',
        'is_paid'      => false,
        'price_cents'  => 0,
        'reason'       => $reason255,
        'confirm'      => true,
    ], $superCtx);
    $zeroJobId = (int) ($zeroJob['job']['job_id'] ?? 0);
    $jobIds[] = $zeroJobId;
    $zeroItemId = (int) ($zeroJob['items'][0]['item_id'] ?? 0);
    $rCatAfterZero = Db::table('resource')->where('resource_id', $rCatId)->find();
    p2bpAssert(
        ($zeroJob['job']['status'] ?? '') === 'success'
        && ($zeroJob['job']['success_count'] ?? -1) === 1
        && ($zeroJob['items'][0]['before']['price_cents'] ?? null) === 1000
        && ($zeroJob['items'][0]['after']['price_cents'] ?? null) === 0
        && ($zeroJob['items'][0]['after']['access_mode'] ?? '') === 'free'
        && ($zeroJob['items'][0]['after']['is_paid'] ?? null) === false
        && $rCatAfterZero !== null
        && (string) $rCatAfterZero['price'] === '0.00'
        && (int) $rCatAfterZero['is_paid'] === 0
        && (string) $rCatAfterZero['access_mode'] === 'free',
        'price_cents=0（0 元）与 255 字符 reason 合法：资源 price 落库 "0.00"、item before/after 为整数分'
    );
    $zeroAudit = Db::table('audit_log')
        ->where('action', 'resource.update')
        ->where('object_type', 'resource')
        ->where('object_id', (string) $rCatId)
        ->order('audit_id', 'desc')
        ->find();
    $zeroAuditBefore = $zeroAudit !== null ? json_decode((string) $zeroAudit['before_value'], true) : null;
    $zeroAuditAfter = $zeroAudit !== null ? json_decode((string) $zeroAudit['after_value'], true) : null;
    p2bpAssert(
        $zeroAudit !== null
        && (int) $zeroAudit['actor_id'] === $actorId
        && (string) $zeroAudit['created_at'] !== ''
        && is_array($zeroAuditBefore)
        && ($zeroAuditBefore['price_cents'] ?? null) === 1000
        && is_array($zeroAuditAfter)
        && ($zeroAuditAfter['price_cents'] ?? null) === 0
        && ($zeroAuditAfter['job_id'] ?? 0) === $zeroJobId
        && ($zeroAuditAfter['item_id'] ?? 0) === $zeroItemId
        && ($zeroAuditAfter['reason'] ?? '') === $reason255,
        '逐条 resource.update 审计记录操作人/时间/before/after 整数分/job_id/item_id/reason'
    );
    $zeroJobAudit = Db::table('audit_log')
        ->where('action', 'resource.batch_price')
        ->where('object_type', 'job')
        ->where('object_id', (string) $zeroJobId)
        ->order('audit_id', 'desc')
        ->find();
    $zeroJobAuditAfter = $zeroJobAudit !== null ? json_decode((string) $zeroJobAudit['after_value'], true) : null;
    p2bpAssert(
        $zeroJobAudit !== null
        && $zeroJobAudit['before_value'] === null
        && is_array($zeroJobAuditAfter)
        && ($zeroJobAuditAfter['status'] ?? '') === 'success'
        && ($zeroJobAuditAfter['success_count'] ?? -1) === 1
        && ($zeroJobAuditAfter['params']['price_cents'] ?? null) === 0,
        '任务级 resource.batch_price 审计记录 job 汇总与参数快照'
    );

    // 3. 上限 9999999999 分 -> "99999999.99"（decimal(10,2) 可容纳）
    $maxJob = $batchService->createBatchPricing([
        'resource_ids' => [$rOut1Id],
        'price_cents'  => 9999999999,
        'confirm'      => true,
    ], $superCtx);
    $maxJobId = (int) ($maxJob['job']['job_id'] ?? 0);
    $jobIds[] = $maxJobId;
    $rOut1AfterMax = Db::table('resource')->where('resource_id', $rOut1Id)->find();
    p2bpAssert(
        ($maxJob['job']['status'] ?? '') === 'success'
        && ($maxJob['items'][0]['after']['price_cents'] ?? null) === 9999999999
        && $rOut1AfterMax !== null
        && (string) $rOut1AfterMax['price'] === '99999999.99',
        'price_cents=9999999999（上限）成功并落库 decimal "99999999.99"'
    );

    // 4. 越权分类：同批允许项成功、越界项 40301 失败且不改资源、不写资源审计
    $rOut2AuditBefore = (int) Db::table('audit_log')
        ->where('action', 'resource.update')
        ->where('object_type', 'resource')
        ->where('object_id', (string) $rOut2Id)
        ->count();
    $rOut2Before = Db::table('resource')->where('resource_id', $rOut2Id)->find();
    $catJob = $batchService->createBatchPricing([
        'resource_ids' => [$rCatId, $rOut2Id],
        'price_cents'  => 1234,
        'confirm'      => true,
    ], $categoryCtx);
    $catJobId = (int) ($catJob['job']['job_id'] ?? 0);
    $jobIds[] = $catJobId;
    $catItemsByRes = [];
    foreach (($catJob['items'] ?? []) as $item) {
        $catItemsByRes[(int) $item['resource_id']] = $item;
    }
    $rOut2AfterCat = Db::table('resource')->where('resource_id', $rOut2Id)->find();
    p2bpAssert(
        ($catJob['job']['status'] ?? '') === 'partial_failed'
        && ($catJob['job']['total_count'] ?? -1) === 2
        && ($catJob['job']['success_count'] ?? -1) === 1
        && ($catJob['job']['failed_count'] ?? -1) === 1
        && ($catItemsByRes[$rCatId]['status'] ?? '') === 'success'
        && ($catItemsByRes[$rCatId]['after']['price_cents'] ?? null) === 1234
        && ($catItemsByRes[$rOut2Id]['status'] ?? '') === 'failed'
        && ($catItemsByRes[$rOut2Id]['error_code'] ?? null) === 40301
        && ($catItemsByRes[$rOut2Id]['before'] ?? null) === null
        && $rOut2Before !== null && $rOut2AfterCat !== null
        && (string) $rOut2AfterCat['price'] === (string) $rOut2Before['price']
        && (int) $rOut2AfterCat['version'] === (int) $rOut2Before['version'],
        'category 范围同批：分类内成功、越界项 40301 失败且不修改资源/版本'
    );
    p2bpAssert(
        (int) Db::table('audit_log')
            ->where('action', 'resource.update')
            ->where('object_type', 'resource')
            ->where('object_id', (string) $rOut2Id)
            ->count() === $rOut2AuditBefore,
        '越界失败项不写 resource.update 审计'
    );

    // 5. 列表筛选：阶段 2 枚举续段可用；数据范围/详情/404/403
    $dummyJobId = (int) Db::table('job')->insertGetId([
        'job_type'      => 'resource_import',
        'status'        => 'pending',
        'total_count'   => 0,
        'success_count' => 0,
        'failed_count'  => 0,
        'params'        => null,
        'created_by'    => $actorId,
        'created_at'    => $now,
        'updated_at'    => $now,
    ]);
    $jobIds[] = $dummyJobId;

    $importList = $batchService->listJobs(
        ['job_type' => 'resource_import', 'status' => 'pending'],
        1,
        20,
        'job_id',
        'desc',
        $superCtx
    );
    $importListIds = array_map('intval', array_column($importList['list'] ?? [], 'job_id'));
    $importFilterOk = true;
    foreach (($importList['list'] ?? []) as $job) {
        if (($job['job_type'] ?? '') !== 'resource_import' || ($job['status'] ?? '') !== 'pending') {
            $importFilterOk = false;
        }
    }
    p2bpAssert(
        ($importList['total'] ?? 0) >= 1
        && in_array($dummyJobId, $importListIds, true)
        && $importFilterOk,
        'GET /batch-jobs 支持阶段 2 续段 job_type/status 筛选（resource_import + pending）'
    );
    $allEnumsOk = true;
    foreach (['batch_resource_pricing', 'resource_import', 'biji_import', 'link_check', 'pay_reconcile_daily', 'stat_daily_rollup'] as $jt) {
        try {
            $batchService->listJobs(['job_type' => $jt], 1, 20, 'job_id', 'desc', $superCtx);
        } catch (Throwable $e) {
            $allEnumsOk = false;
        }
    }
    foreach (['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled'] as $st) {
        try {
            $batchService->listJobs(['status' => $st], 1, 20, 'job_id', 'desc', $superCtx);
        } catch (Throwable $e) {
            $allEnumsOk = false;
        }
    }
    p2bpAssert($allEnumsOk, 'GET /batch-jobs 接受契约 JobType/JobStatus 全部枚举值');
    p2bpExpectBiz(
        fn () => $batchService->listJobs(['job_type' => 'bad'], 1, 20, 'job_id', 'desc', $superCtx),
        422,
        40002,
        'job_type 非法枚举仍返回 422/40002'
    );
    p2bpExpectBiz(
        fn () => $batchService->listJobs(['status' => 'bad'], 1, 20, 'job_id', 'desc', $superCtx),
        422,
        40002,
        'status 非法枚举仍返回 422/40002'
    );
    p2bpExpectBiz(
        fn () => $batchService->listJobs([], 1, 20, 'bad', 'desc', $superCtx),
        422,
        40001,
        '排序字段非法返回 422/40001'
    );

    $catList = $batchService->listJobs([], 1, 100, 'job_id', 'desc', $categoryCtx);
    $catListIds = array_map('intval', array_column($catList['list'] ?? [], 'job_id'));
    p2bpAssert(
        in_array($catJobId, $catListIds, true),
        'category 范围列表包含涉及授权分类资源的任务'
    );
    $includeOutOnly = true;
    foreach (($catList['list'] ?? []) as $job) {
        if ((int) $job['job_id'] === $maxJobId) {
            $includeOutOnly = false;
        }
    }
    p2bpAssert($includeOutOnly, 'category 范围列表排除仅涉及未授权分类资源的任务');

    $selfList = $batchService->listJobs([], 1, 100, 'job_id', 'desc', $otherSelfCtx);
    p2bpAssert(($selfList['total'] ?? -1) === 0, 'self 范围他人看不到任务');

    $detail = $batchService->getJob($catJobId, $superCtx);
    $detailItemIds = array_map('intval', array_column($detail['items'] ?? [], 'item_id'));
    $sortedDetailItemIds = $detailItemIds;
    sort($sortedDetailItemIds);
    p2bpAssert(
        (int) ($detail['job']['job_id'] ?? 0) === $catJobId
        && count($detailItemIds) === 2
        && $detailItemIds === $sortedDetailItemIds,
        '任务详情返回 job 与全部 items（按 item_id 升序）'
    );
    p2bpExpectBiz(
        fn () => $batchService->getJob(999999999, $superCtx),
        404,
        40401,
        '任务不存在返回 404/40401'
    );
    p2bpExpectBiz(
        fn () => $batchService->getJob($catJobId, $otherSelfCtx),
        403,
        40301,
        '超出数据范围任务详情返回 403/40301'
    );

    // 6. 失败项重试：confirm/权限/范围/上限 3/审计 retried_item_ids/成功项不重复执行
    p2bpExpectField(
        fn () => $batchService->retryFailed($catJobId, [], $superCtx),
        422,
        40001,
        'confirm',
        '重试缺 confirm 返回 422/40001 data.fields.confirm'
    );
    p2bpExpectBiz(
        fn () => $batchService->retryFailed($catJobId, ['confirm' => true], $noPriceCtx),
        403,
        40301,
        '重试缺 resource.price 返回 403/40301'
    );
    p2bpExpectBiz(
        fn () => $batchService->retryFailed($zeroJobId, ['confirm' => true], $superCtx),
        409,
        40902,
        'success 任务不可重试返回 409/40902'
    );

    $catRetryDenied = $batchService->retryFailed(
        $catJobId,
        ['confirm' => true, 'reason' => '分类范围重试'],
        $categoryCtx
    );
    $catRetryDeniedByRes = [];
    foreach (($catRetryDenied['items'] ?? []) as $item) {
        $catRetryDeniedByRes[(int) $item['resource_id']] = $item;
    }
    p2bpAssert(
        ($catRetryDenied['job']['status'] ?? '') === 'partial_failed'
        && ($catRetryDeniedByRes[$rOut2Id]['status'] ?? '') === 'failed'
        && ($catRetryDeniedByRes[$rOut2Id]['error_code'] ?? null) === 40301
        && ($catRetryDeniedByRes[$rOut2Id]['retry_count'] ?? -1) === 1
        && ($catRetryDeniedByRes[$rCatId]['status'] ?? '') === 'success'
        && ($catRetryDeniedByRes[$rCatId]['retry_count'] ?? -1) === 0,
        'category 范围重试越界项仍失败 40301、retry_count+1，已成功项不重放'
    );

    $catRetryOk = $batchService->retryFailed(
        $catJobId,
        ['confirm' => true, 'reason' => 'all 范围重试成功'],
        $superCtx
    );
    $catRetryOkByRes = [];
    foreach (($catRetryOk['items'] ?? []) as $item) {
        $catRetryOkByRes[(int) $item['resource_id']] = $item;
    }
    $rOut2AfterRetry = Db::table('resource')->where('resource_id', $rOut2Id)->find();
    p2bpAssert(
        ($catRetryOk['job']['status'] ?? '') === 'success'
        && ($catRetryOk['job']['success_count'] ?? -1) === 2
        && ($catRetryOk['job']['failed_count'] ?? -1) === 0
        && ($catRetryOkByRes[$rOut2Id]['status'] ?? '') === 'success'
        && ($catRetryOkByRes[$rOut2Id]['retry_count'] ?? -1) === 2
        && ($catRetryOkByRes[$rOut2Id]['after']['price_cents'] ?? null) === 1234
        && ($catRetryOkByRes[$rCatId]['retry_count'] ?? -1) === 0
        && $rOut2AfterRetry !== null
        && (string) $rOut2AfterRetry['price'] === '12.34',
        'all 范围重试失败项成功：job=success、price 12.34、成功项 retry_count 仍为 0'
    );
    $catRetryAudit = Db::table('audit_log')
        ->where('action', 'resource.batch_price')
        ->where('object_type', 'job')
        ->where('object_id', (string) $catJobId)
        ->order('audit_id', 'desc')
        ->find();
    $catRetryAuditAfter = $catRetryAudit !== null ? json_decode((string) $catRetryAudit['after_value'], true) : null;
    p2bpAssert(
        $catRetryAudit !== null
        && is_array($catRetryAuditAfter)
        && is_array($catRetryAuditAfter['retried_item_ids'] ?? null)
        && count($catRetryAuditAfter['retried_item_ids']) === 1
        && ($catRetryAuditAfter['reason'] ?? '') === 'all 范围重试成功'
        && ($catRetryAuditAfter['status'] ?? '') === 'success',
        '重试写 resource.batch_price 审计（retried_item_ids 仅失败项、含 reason 与最新状态）'
    );
    p2bpExpectBiz(
        fn () => $batchService->retryFailed($catJobId, ['confirm' => true], $superCtx),
        409,
        40902,
        '已全部成功的任务再次重试返回 409/40902（不重复执行）'
    );

    // 重试上限 3：持续失败项第 3 次后 retry_count=3，第 4 次 409/40902
    $limitJob = $batchService->createBatchPricing([
        'resource_ids' => [$missingId],
        'price_cents'  => 102,
        'confirm'      => true,
    ], $superCtx);
    $limitJobId = (int) ($limitJob['job']['job_id'] ?? 0);
    $jobIds[] = $limitJobId;
    $limitItemId = (int) ($limitJob['items'][0]['item_id'] ?? 0);
    for ($i = 1; $i <= 3; $i++) {
        $limitRetry = $batchService->retryFailed($limitJobId, ['confirm' => true], $superCtx);
        p2bpAssert(
            ($limitRetry['items'][0]['status'] ?? '') === 'failed'
            && ($limitRetry['items'][0]['error_code'] ?? null) === 40401
            && ($limitRetry['items'][0]['retry_count'] ?? -1) === $i,
            "不存在资源第 {$i} 次重试失败且 retry_count={$i}"
        );
    }
    p2bpExpectBiz(
        fn () => $batchService->retryFailed($limitJobId, ['confirm' => true], $superCtx),
        409,
        40902,
        '失败项 retry_count 达到上限 3 后再次重试返回 409/40902'
    );
    p2bpAssert(
        (int) Db::table('job_item')->where('item_id', $limitItemId)->value('retry_count') === 3,
        '重试上限落库 retry_count=3 未被第 4 次覆盖'
    );
} catch (Throwable $e) {
    p2bpAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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
        Db::table('audit_log')->where('audit_id', '>', $auditMaxId)->delete();
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "p2_batch_price 批量定价契约边界测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
