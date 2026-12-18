<?php
declare(strict_types=1);

/**
 * 阶段 2 · p2_import 最小切片流程与失败用例测试（service + 数据库 + 本地存储）。
 * 覆盖：
 *  - 静态：路由/权限/迁移/种子/批量改价兼容；
 *  - 失败用例：格式/必填/枚举/上传未就绪/CSV 表头/镜像/幂等冲突/范围/重试校验/终态取消/积压 429；
 *  - 创建-执行-明细-重试-取消全链路（CSV/ZIP/batch），幂等与去重不产生重复导入；
 *  - 审计 import.create/import.retry/import.cancel 与执行期 resource.create。
 * 前置：php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p2import/import_flow.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\middleware\AdminPermission;
use app\service\ImportService;
use app\service\ResourceService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Cache;
use think\facade\Db;

$passed = 0;
$failed = 0;

function fAssert(bool $cond, string $name, string $detail = ''): void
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

function fExpectBiz(callable $fn, int $http, int $code, string $name, array $requiredFields = []): void
{
    try {
        $fn();
        fAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? []) : [];
        $okFields = true;
        foreach ($requiredFields as $field) {
            if (!is_array($fields) || !array_key_exists($field, $fields)) {
                $okFields = false;
            }
        }
        fAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $okFields,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        fAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function fCtx(int $adminId, string $scope, array $categoryIds = [], ?array $permissions = null): array
{
    return [
        'admin'           => [
            'admin_id'     => $adminId,
            'data_scope'   => $scope,
            'category_ids' => $categoryIds,
        ],
        'permissions'     => $permissions ?? AdminSeedData::permissionCodes(),
        'active_role_ids' => [],
        'data_scope'      => $scope,
        'category_ids'    => $categoryIds,
    ];
}

function fRemoveDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            fRemoveDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = bin2hex(random_bytes(4));
$maxUploadId = (int) Db::table('upload_record')->max('upload_id');
$localRoot = dirname(__DIR__, 2) . '/storage/uploads/_test_p2import_' . $suffix;
$filePrefix = 'p2imp-' . $suffix . '-';
$jobIds = [];
$tmpFiles = [];
$createdResourceIds = [];

$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$superCtx = fCtx($actorId, 'all');
$otherCtx = fCtx($actorId + 900000 + random_int(1, 9999), 'self');
$noPermCtx = fCtx($actorId, 'all', [], ['resource.view']);

$uploadConfig = [
    'provider'            => 'local',
    'app_env'             => 'local',
    'storage_driver'      => 'local',
    'max_size_bytes'      => 52428800,
    'sign_expire_seconds' => 300,
    'local_root'          => $localRoot,
    'cache_store'         => 'file',
];
$importConfig = [
    'provider'       => 'local',
    'app_env'        => 'local',
    'storage_driver' => 'local',
    'local_root'     => $localRoot,
    'cos'            => [],
];

$upload = new \app\service\UploadService($uploadConfig);
$service = new ImportService($importConfig);
$resourceService = new ResourceService(new LinkWhitelist([]), $upload);

$makeUpload = function (string $filename, string $mime, string $content) use ($upload, $superCtx): array {
    $sig = $upload->signature([
        'filename'     => $filename,
        'content_type' => $mime,
        'size_bytes'   => strlen($content),
        'purpose'      => 'resource_import',
    ], $superCtx);
    $key = (string) $sig['storage_key'];
    $upload->localUpload($key, $content, $superCtx);
    $cb = $upload->callback([
        'storage_key'     => $key,
        'size_bytes'      => strlen($content),
        'checksum_sha256' => hash('sha256', $content),
        'mime_type'       => $mime,
    ], $superCtx);

    return ['upload_id' => (int) $cb['upload_id'], 'storage_key' => $key];
};

$makeZip = function (string $path, array $files) use (&$tmpFiles): void {
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('无法创建测试 ZIP');
    }
    foreach ($files as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    $tmpFiles[] = $path;
};

try {
    // ============ 0. 静态核对 ============
    $route = (string) file_get_contents(dirname(__DIR__, 2) . '/route/app.php');
    fAssert(
        str_contains($route, "Route::group('adminapi'")
        && str_contains($route, "Route::get('imports'") && str_contains($route, "Route::post('imports'")
        && str_contains($route, "Route::get('imports/backlog'")
        && str_contains($route, "Route::get('imports/<job_id>'")
        && str_contains($route, "Route::get('imports/<job_id>/items'")
        && str_contains($route, "Route::post('imports/<job_id>/retry-failed'")
        && str_contains($route, "Route::post('imports/<job_id>/cancel'"),
        '路由注册 /imports 7 个接口（adminapi 组内）'
    );
    $permRef = new ReflectionClass(AdminPermission::class);
    $permConst = $permRef->getReflectionConstant('ROUTE_PERMISSIONS');
    $permMap = [];
    foreach (($permConst === false ? [] : $permConst->getValue()) as [$m, $p, $code]) {
        $permMap[$m . ' ' . $p] = $code;
    }
    fAssert(
        ($permMap['POST #^adminapi/imports$#'] ?? '') === 'resource.import'
        && ($permMap['GET #^adminapi/imports$#'] ?? '') === 'resource.import'
        && ($permMap['GET #^adminapi/imports/backlog$#'] ?? '') === 'resource.import'
        && ($permMap['GET #^adminapi/imports/\d+$#'] ?? '') === 'resource.import'
        && ($permMap['GET #^adminapi/imports/\d+/items$#'] ?? '') === 'resource.import'
        && ($permMap['POST #^adminapi/imports/\d+/retry-failed$#'] ?? '') === 'resource.import',
        '权限映射：/imports* 全部 resource.import'
    );
    $migration = (string) file_get_contents(dirname(__DIR__, 2) . '/database/migrations/20261216_0009_extend_job_item_for_import.sql');
    fAssert(
        str_contains($migration, 'target_type') && str_contains($migration, 'target_key')
        && str_contains($migration, 'uk_job_item_target') && str_contains($migration, 'INSERT IGNORE INTO `schema_migrations`'),
        '迁移 0009 扩展 job_item 并切换唯一键'
    );
    $batchSource = (string) file_get_contents(dirname(__DIR__, 2) . '/app/service/BatchPricingService.php');
    fAssert(
        str_contains($batchSource, "'target_type'") && str_contains($batchSource, "'target_key'"),
        '批量改价兼容新唯一键（写入 target_type/target_key）'
    );

    // ============ 1. 请求级失败用例 ============
    fExpectBiz(fn () => $service->createImportJob([], $superCtx), 422, 40001, '缺少 format -> 422/40001', ['format']);
    fExpectBiz(fn () => $service->createImportJob(['format' => 'xlsx'], $superCtx), 422, 40002, '非法 format -> 422/40002', ['format']);
    fExpectBiz(fn () => $service->createImportJob(['format' => 'csv'], $superCtx), 422, 40001, 'csv 缺少 upload_id -> 422/40001', ['upload_id']);
    fExpectBiz(fn () => $service->createImportJob(['format' => 'zip'], $superCtx), 422, 40001, 'zip 缺少 upload_id -> 422/40001', ['upload_id']);
    fExpectBiz(fn () => $service->createImportJob(['format' => 'batch'], $superCtx), 422, 40001, 'batch 缺少 items -> 422/40001', ['items']);
    fExpectBiz(fn () => $service->createImportJob(['format' => 'batch', 'items' => array_fill(0, 201, ['title' => 'x'])], $superCtx), 422, 40001, 'batch items 超过 200 -> 422/40001', ['items']);
    fExpectBiz(fn () => $service->createImportJob(['format' => 'csv', 'upload_id' => 99999999], $superCtx), 422, 42210, 'upload_id 不存在/未就绪 -> 422/42210', ['upload_id']);
    fExpectBiz(
        fn () => $service->createImportJob(['format' => 'batch', 'items' => [['title' => 'x']]], fCtx($actorId, 'all', [], ['resource.view'])),
        403,
        40301,
        '缺少 resource.import 权限 -> 403/40301'
    );

    // 非法表头 CSV
    $badCsvUp = $makeUpload($filePrefix . 'bad.csv', 'text/csv', "title,type\nA,book\n");
    fExpectBiz(
        fn () => $service->createImportJob(['format' => 'csv', 'upload_id' => $badCsvUp['upload_id']], $superCtx),
        422,
        42210,
        'CSV 表头非法 -> 422/42210',
        ['header']
    );

    // ============ 2. CSV 创建 / 幂等 / 执行 / 明细 / 重试 ============
    $csvContent = "\xEF\xBB\xBF" . implode("\r\n", [
        'title,type,storage_kind,access_mode,price_cents,summary,category_ids,tag_ids,license_type,extra',
        $filePrefix . 'CSV-OK,book,hosted,free,990,摘要A,,,original,"{""subtype"":""info_gap""}"',
        $filePrefix . 'CSV-BAD,book,hosted,,0,缺少 access_mode,,,original,',
        $filePrefix . 'CSV-LINK,link,link_only,free,0,外链,,,,"{""link_url"":""ftp://evil.example/x""}"',
    ]);
    $csvUp = $makeUpload($filePrefix . 'ok.csv', 'text/csv', $csvContent);
    $idemKey = 'p2imp-key-' . $suffix;
    $createReq = ['format' => 'csv', 'upload_id' => $csvUp['upload_id'], 'dedupe_policy' => 'skip', 'reason' => '测试导入'];
    $created = $service->createImportJob($createReq, $superCtx, $idemKey);
    $jobId = (int) ($created['job']['job_id'] ?? 0);
    $jobIds[] = $jobId;
    fAssert($jobId > 0, 'CSV 创建任务返回 job_id');
    fAssert(($created['job']['job_type'] ?? '') === 'resource_import' && ($created['job']['format'] ?? '') === 'csv', 'ImportJob job_type=resource_import/format=csv');
    fAssert(($created['job']['status'] ?? '') === 'pending' && ($created['job']['total_count'] ?? -1) === 3, '任务初始 pending，total_count=3');
    fAssert(!isset($created['job']['source']['storage_key']), 'source 摘要不返回 storage_key');
    fAssert(array_key_exists('created_by_name', $created['job']), '任务返回 created_by_name');
    fAssert(($created['error_summary'] ?? []) === [], '初始失败聚合为空');

    // 幂等：同 key 同请求体返回同一任务，不同请求体 409/40901
    $replay = $service->createImportJob($createReq, $superCtx, $idemKey);
    fAssert((int) ($replay['job']['job_id'] ?? 0) === $jobId, 'Idempotency-Key 同 key 同请求体返回同一任务');
    $jobCountBefore = (int) Db::table('job')->where('job_type', 'resource_import')->where('created_by', $actorId)->where('params', 'like', '%' . $idemKey . '%')->count();
    fAssert($jobCountBefore === 1, '重复提交不产生重复任务');
    fExpectBiz(
        fn () => $service->createImportJob(['format' => 'csv', 'upload_id' => $csvUp['upload_id'], 'reason' => '不同请求体'], $superCtx, $idemKey),
        409,
        40901,
        'Idempotency-Key 同 key 不同请求体 -> 409/40901'
    );
    fExpectBiz(
        fn () => $service->createImportJob($createReq, $superCtx, 'short'),
        422,
        40001,
        'Idempotency-Key 长度非法 -> 422/40001',
        ['Idempotency-Key']
    );

    // 审计 import.create
    $createAudits = (int) Db::table('audit_log')->where('action', 'import.create')->where('object_type', 'job')->where('object_id', (string) $jobId)->count();
    fAssert($createAudits >= 1, '创建写审计 import.create（object_type=job）');

    // 明细列表查询（pending）
    $itemsPage = $service->listImportItems($jobId, [], 1, 20, 'item_id', 'asc', $superCtx);
    fAssert(($itemsPage['total'] ?? 0) === 3, '明细返回 3 条');
    fAssert(($itemsPage['list'][0]['target_type'] ?? '') === 'resource' && ($itemsPage['list'][0]['target_key'] ?? '') === 'row:1', '明细 target_type=resource/target_key=row:1');
    fAssert(array_key_exists('resource_id', $itemsPage['list'][0]) && $itemsPage['list'][0]['resource_id'] === null && ($itemsPage['list'][0]['row_no'] ?? 0) === 1, '未创建前 resource_id=null，row_no=1');
    fAssert(($itemsPage['list'][0]['status'] ?? '') === 'pending', '明细初始 status=pending');

    // 详情/范围
    $detail = $service->getImportJob($jobId, $superCtx);
    fAssert((int) ($detail['job']['job_id'] ?? 0) === $jobId, '详情返回任务');
    fExpectBiz(fn () => $service->getImportJob($jobId, $otherCtx), 403, 40301, 'self 范围非本人任务 -> 403/40301');
    fExpectBiz(fn () => $service->getImportJob(99999999, $superCtx), 404, 40401, '任务不存在 -> 404/40401');

    // 列表过滤/排序
    $list = $service->listImportJobs(['status' => 'pending', 'format' => 'csv'], 1, 20, 'job_id', 'desc', $superCtx);
    fAssert(($list['total'] ?? 0) >= 1 && (int) $list['list'][0]['job_id'] > 0, '列表按 status/format 筛选可用');
    fExpectBiz(fn () => $service->listImportJobs([], 1, 20, 'bad_field', 'desc', $superCtx), 422, 40001, '列表非法排序字段 -> 422/40001');
    fExpectBiz(fn () => $service->listImportJobs(['status' => 'bad'], 1, 20, 'job_id', 'desc', $superCtx), 422, 40002, '列表非法状态枚举 -> 422/40002');

    // 执行 CSV（逐条：1 成功、2 字段缺失失败、3 外链未命中白名单失败）
    $executed = $service->executeJob($jobId, $superCtx);
    fAssert(($executed['job']['status'] ?? '') === 'partial_failed', 'CSV 执行后 partial_failed');
    fAssert(($executed['job']['success_count'] ?? -1) === 1 && ($executed['job']['failed_count'] ?? -1) === 2, 'CSV 执行成功 1 / 失败 2');
    $itemsAfter = $service->listImportItems($jobId, [], 1, 20, 'item_id', 'asc', $superCtx)['list'];
    fAssert(($itemsAfter[0]['status'] ?? '') === 'success' && (int) ($itemsAfter[0]['resource_id'] ?? 0) > 0, '第 1 行成功并回填 resource_id');
    $createdResourceId = (int) ($itemsAfter[0]['resource_id'] ?? 0);
    if ($createdResourceId > 0) {
        $createdResourceIds[] = $createdResourceId;
        $res = Db::table('resource')->where('resource_id', $createdResourceId)->find();
        fAssert($res !== null && (string) $res['status'] === 'draft', '导入创建资源初始 status=draft');
    }
    fAssert(($itemsAfter[1]['status'] ?? '') === 'failed' && (int) ($itemsAfter[1]['error_code'] ?? 0) === 40001, '第 2 行校验失败 error_code=40001');
    fAssert(($itemsAfter[2]['status'] ?? '') === 'failed' && (int) ($itemsAfter[2]['error_code'] ?? 0) === 42203, '第 3 行外链白名单失败 error_code=42203');
    fAssert(array_key_exists('resource_id', $itemsAfter[1]) && $itemsAfter[1]['resource_id'] === null, '失败项 resource_id=null');
    $detailAfter = $service->getImportJob($jobId, $superCtx);
    fAssert(count($detailAfter['error_summary'] ?? []) >= 2, '详情返回失败聚合 error_summary');

    // 重复执行幂等：终态任务再次 executeJob 不产生新资源
    $resCountBefore = (int) Db::table('resource')->where('title', 'like', $filePrefix . '%')->count();
    $service->executeJob($jobId, $superCtx);
    $resCountAfter = (int) Db::table('resource')->where('title', 'like', $filePrefix . '%')->count();
    fAssert($resCountBefore === $resCountAfter, '重复执行不产生重复导入');

    // 重试校验
    $successItemId = (int) $itemsAfter[0]['item_id'];
    $failedItemId = (int) $itemsAfter[1]['item_id'];
    fExpectBiz(fn () => $service->retryFailed($jobId, [], $superCtx), 422, 40001, '重试缺少 confirm -> 422/40001', ['confirm']);
    fExpectBiz(
        fn () => $service->retryFailed($jobId, ['confirm' => true, 'item_ids' => [$successItemId]], $superCtx),
        422,
        40001,
        '重试包含非失败项 -> 422/40001',
        ['item_ids']
    );
    $retried = $service->retryFailed($jobId, ['confirm' => true, 'reason' => '修复后重试'], $superCtx);
    fAssert(in_array($retried['job']['status'] ?? '', ['partial_failed', 'failed'], true), '重试后任务仍为非成功终态');
    $itemsRetried = $service->listImportItems($jobId, [], 1, 20, 'item_id', 'asc', $superCtx)['list'];
    fAssert((int) ($itemsRetried[1]['retry_count'] ?? 0) === 1, '失败项 retry_count+1');
    fAssert((int) ($itemsRetried[0]['retry_count'] ?? 0) === 0, '成功项不重试、retry_count 不变');
    $resRetryCount = (int) Db::table('resource')->where('title', 'like', $filePrefix . '%')->count();
    fAssert($resRetryCount === 1, '重试不重复创建已成功资源');
    $retryAudit = (int) Db::table('audit_log')->where('action', 'import.retry')->where('object_type', 'job')->where('object_id', (string) $jobId)->count();
    fAssert($retryAudit >= 1, '重试写审计 import.retry');
    Db::table('job_item')->where('item_id', $failedItemId)->update(['retry_count' => 3, 'status' => 'failed']);
    fExpectBiz(
        fn () => $service->retryFailed($jobId, ['confirm' => true], $superCtx),
        409,
        40902,
        '任一失败项达重试上限 3 -> 409/40902'
    );

    // 取消 pending 任务
    $cancelCreated = $service->createImportJob([
        'format' => 'batch',
        'items'  => [['title' => $filePrefix . 'CANCEL', 'type' => 'book', 'storage_kind' => 'hosted', 'access_mode' => 'free']],
    ], $superCtx);
    $cancelJobId = (int) $cancelCreated['job']['job_id'];
    $jobIds[] = $cancelJobId;
    fExpectBiz(fn () => $service->cancelImportJob($cancelJobId, [], $superCtx), 422, 40001, '取消缺少 confirm -> 422/40001', ['confirm']);
    $cancelled = $service->cancelImportJob($cancelJobId, ['confirm' => true, 'reason' => '测试取消'], $superCtx);
    fAssert(($cancelled['status'] ?? '') === 'cancelled', 'pending 任务取消 -> cancelled');
    $cancelItems = $service->listImportItems($cancelJobId, [], 1, 20, 'item_id', 'asc', $superCtx)['list'];
    fAssert(($cancelItems[0]['status'] ?? '') === 'skipped', 'pending 子项取消后置 skipped');
    fExpectBiz(fn () => $service->cancelImportJob($cancelJobId, ['confirm' => true], $superCtx), 409, 40902, '终态任务再次取消 -> 409/40902');
    $cancelAudit = (int) Db::table('audit_log')->where('action', 'import.cancel')->where('object_type', 'job')->where('object_id', (string) $cancelJobId)->count();
    fAssert($cancelAudit >= 1, '取消写审计 import.cancel');

    // 其他类型任务详情 -> 404/40401
    $otherJobId = (int) Db::table('job')->insertGetId([
        'job_type'      => 'link_check',
        'status'        => 'success',
        'total_count'   => 0,
        'success_count' => 0,
        'failed_count'  => 0,
        'params'        => '{}',
        'created_by'    => $actorId,
        'created_at'    => date('Y-m-d H:i:s'),
        'updated_at'    => date('Y-m-d H:i:s'),
    ]);
    $jobIds[] = $otherJobId;
    fExpectBiz(fn () => $service->getImportJob($otherJobId, $superCtx), 404, 40401, '非 resource_import 任务详情 -> 404/40401');

    // ============ 3. ZIP 解析与执行（含文件资产绑定） ============
    $zipPath = sys_get_temp_dir() . '/xcwk_p2import_ok_' . $suffix . '.zip';
    $makeZip($zipPath, [
        'manifest.csv' => "title,type,storage_kind,access_mode,price_cents,file\n" . $filePrefix . 'ZIP-OK,book,hosted,free,120,docs/a.txt' . "\n",
        'docs/a.txt'   => 'zip-file-' . $suffix,
    ]);
    $zipContent = (string) file_get_contents($zipPath);
    $zipUp = $makeUpload($filePrefix . 'ok.zip', 'application/zip', $zipContent);
    $zipCreated = $service->createImportJob(['format' => 'zip', 'upload_id' => $zipUp['upload_id']], $superCtx);
    $zipJobId = (int) $zipCreated['job']['job_id'];
    $jobIds[] = $zipJobId;
    fAssert(($zipCreated['job']['format'] ?? '') === 'zip' && ($zipCreated['job']['total_count'] ?? 0) === 1, 'ZIP 任务创建 total_count=1');
    $zipItemsBefore = $service->listImportItems($zipJobId, [], 1, 20, 'item_id', 'asc', $superCtx)['list'];
    fAssert(($zipItemsBefore[0]['target_key'] ?? '') === 'zip:' . sha1('docs/a.txt'), 'ZIP 子项 target_key=zip:<sha1(path)>');
    $zipExecuted = $service->executeJob($zipJobId, $superCtx);
    fAssert(($zipExecuted['job']['status'] ?? '') === 'success' && ($zipExecuted['job']['success_count'] ?? 0) === 1, 'ZIP 执行成功');
    $zipItemsAfter = $service->listImportItems($zipJobId, [], 1, 20, 'item_id', 'asc', $superCtx)['list'];
    $zipResourceId = (int) ($zipItemsAfter[0]['resource_id'] ?? 0);
    fAssert($zipResourceId > 0, 'ZIP 条目创建资源并回填 resource_id');
    if ($zipResourceId > 0) {
        $createdResourceIds[] = $zipResourceId;
        $assetCount = (int) Db::table('resource_asset')->where('resource_id', $zipResourceId)->where('status', 'ready')->count();
        fAssert($assetCount >= 1, 'ZIP 文件绑定为 ready 资产');
    }

    // ZIP 路径穿越失败（上传阶段允许，解析创建阶段拒绝）
    $travZipPath = sys_get_temp_dir() . '/xcwk_p2import_trav_' . $suffix . '.zip';
    $makeZip($travZipPath, [
        'manifest.csv' => "title,type,storage_kind,access_mode\n" . $filePrefix . 'BAD,book,hosted,free' . "\n",
        '../evil.txt'  => 'bad',
    ]);
    $travContent = (string) file_get_contents($travZipPath);
    $travUp = $makeUpload($filePrefix . 'trav.zip', 'application/zip', $travContent);
    fExpectBiz(
        fn () => $service->createImportJob(['format' => 'zip', 'upload_id' => $travUp['upload_id']], $superCtx),
        422,
        42210,
        'ZIP 路径穿越 -> 422/42210'
    );

    // ============ 4. batch / dry_run / 去重 skip ============
    $batchDry = $service->createImportJob([
        'format'        => 'batch',
        'dry_run'       => true,
        'dedupe_policy' => 'skip',
        'items'         => [
            ['title' => $filePrefix . 'DRY-OK', 'type' => 'book', 'storage_kind' => 'hosted', 'access_mode' => 'free'],
            ['title' => '', 'type' => 'book', 'storage_kind' => 'hosted', 'access_mode' => 'free'],
        ],
    ], $superCtx);
    $batchDryId = (int) $batchDry['job']['job_id'];
    $jobIds[] = $batchDryId;
    $dryExecuted = $service->executeJob($batchDryId, $superCtx);
    fAssert(($dryExecuted['job']['status'] ?? '') === 'partial_failed', 'dry_run 批次：成功 1 失败 1 -> partial_failed');
    $dryItem = $service->listImportItems($batchDryId, [], 1, 20, 'item_id', 'asc', $superCtx)['list'][0];
    fAssert(($dryItem['status'] ?? '') === 'success' && array_key_exists('resource_id', $dryItem) && $dryItem['resource_id'] === null, 'dry_run 成功项不创建资源（resource_id=null）');
    fAssert((int) Db::table('resource')->where('title', $filePrefix . 'DRY-OK')->count() === 0, 'dry_run 不落资源');

    $srcRef = $filePrefix . 'src-ref';
    $existing = $resourceService->create([
        'title'         => $filePrefix . 'EXIST',
        'type'          => 'book',
        'storage_kind'  => 'hosted',
        'access_mode'   => 'free',
        'source_ref'    => $srcRef,
    ], $superCtx);
    $existingResourceId = (int) $existing['resource_id'];
    $createdResourceIds[] = $existingResourceId;
    $dedupeJob = $service->createImportJob([
        'format'        => 'batch',
        'dedupe_policy' => 'skip',
        'items'         => [
            ['title' => $filePrefix . 'DUP', 'type' => 'book', 'storage_kind' => 'hosted', 'access_mode' => 'free', 'source_ref' => $srcRef],
        ],
    ], $superCtx);
    $dedupeJobId = (int) $dedupeJob['job']['job_id'];
    $jobIds[] = $dedupeJobId;
    $dedupeExec = $service->executeJob($dedupeJobId, $superCtx);
    fAssert(($dedupeExec['job']['status'] ?? '') === 'success' && ($dedupeExec['job']['skipped_count'] ?? 0) === 1, 'dedupe_policy=skip 命中 source_ref -> skipped');
    $dedupeItem = $service->listImportItems($dedupeJobId, [], 1, 20, 'item_id', 'asc', $superCtx)['list'][0];
    fAssert(($dedupeItem['status'] ?? '') === 'skipped', '去重命中子项 status=skipped');
    fAssert((int) Db::table('resource')->where('title', $filePrefix . 'DUP')->count() === 0, '去重命中不创建重复资源');

    // ============ 5. 积压阈值 429/42902 与 backlog 接口 ============
    $backlog = $service->getBacklog();
    fAssert(
        isset($backlog['backlog_threshold'], $backlog['backlog_exceeded'], $backlog['alert_active'], $backlog['by_type'])
        && ($backlog['threshold_setting_key'] ?? '') === 'import_backlog_threshold',
        'backlog 返回阈值/告警/按类型/threshold_setting_key'
    );
    // 保留一个 pending 任务用于触发超限
    $pendingCreated = $service->createImportJob([
        'format' => 'batch',
        'items'  => [
            ['title' => $filePrefix . 'PENDING-1', 'type' => 'book', 'storage_kind' => 'hosted', 'access_mode' => 'free'],
            ['title' => $filePrefix . 'PENDING-2', 'type' => 'book', 'storage_kind' => 'hosted', 'access_mode' => 'free'],
        ],
    ], $superCtx);
    $pendingJobId = (int) $pendingCreated['job']['job_id'];
    $jobIds[] = $pendingJobId;

    $thresholdRow = Db::table('setting')->where('key', 'import_backlog_threshold')->find();
    $originalThreshold = $thresholdRow === null ? null : $thresholdRow;
    try {
        if ($thresholdRow === null) {
            Db::table('setting')->insert([
                'key' => 'import_backlog_threshold', 'value' => '1', 'type' => 'int', 'version' => 1,
                'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
        } else {
            Db::table('setting')->where('key', 'import_backlog_threshold')->update([
                'value' => '1', 'version' => (int) $thresholdRow['version'] + 1, 'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }
        $exceeded = $service->getBacklog();
        fAssert(($exceeded['backlog_exceeded'] ?? false) === true && ($exceeded['alert_active'] ?? false) === true, '超过阈值 backlog_exceeded/alert_active=true');
        fExpectBiz(
            fn () => $service->createImportJob([
                'format' => 'batch',
                'items'  => [['title' => $filePrefix . 'OVER', 'type' => 'book', 'storage_kind' => 'hosted', 'access_mode' => 'free']],
            ], $superCtx),
            429,
            42902,
            '积压超阈值创建导入 -> 429/42902'
        );
    } finally {
        if ($originalThreshold === null) {
            Db::table('setting')->where('key', 'import_backlog_threshold')->delete();
        } else {
            Db::table('setting')->where('key', 'import_backlog_threshold')->update([
                'value' => $originalThreshold['value'],
                'version' => $originalThreshold['version'],
                'updated_at' => $originalThreshold['updated_at'],
            ]);
        }
    }
} catch (Throwable $e) {
    fAssert(false, '未捕获异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    // 清理本次测试数据（仅本测试产生的记录/文件/缓存）
    if ($jobIds !== []) {
        $ids = array_values(array_unique(array_map('intval', $jobIds)));
        Db::table('job_item')->whereIn('job_id', $ids)->delete();
        Db::table('job')->whereIn('job_id', $ids)->delete();
        Db::table('audit_log')->where('object_type', 'job')->whereIn('object_id', array_map('strval', $ids))->delete();
    }
    $testResourceIds = array_values(array_unique(array_filter(array_map('intval', $createdResourceIds))));
    $extraIds = Db::table('resource')->where('title', 'like', $filePrefix . '%')->column('resource_id');
    $allResIds = array_values(array_unique(array_merge($testResourceIds, array_map('intval', $extraIds))));
    if ($allResIds !== []) {
        Db::table('resource_tag_rel')->whereIn('resource_id', $allResIds)->delete();
        Db::table('resource_category_rel')->whereIn('resource_id', $allResIds)->delete();
        Db::table('resource_asset')->whereIn('resource_id', $allResIds)->delete();
        Db::table('resource_owner')->whereIn('resource_id', $allResIds)->delete();
        Db::table('resource_channel')->whereIn('resource_id', $allResIds)->delete();
        Db::table('resource')->whereIn('resource_id', $allResIds)->delete();
    }
    Db::table('audit_log')->where('action', 'resource.create')->where('after_value', 'like', '%' . $filePrefix . '%')->delete();
    Db::table('audit_log')->where('action', 'resource.update')->where('after_value', 'like', '%' . $filePrefix . '%')->delete();
    Db::table('upload_record')->where('upload_id', '>', $maxUploadId)->where('uploaded_by', $actorId)->delete();
    Db::table('upload_record')->where('original_name', 'like', $filePrefix . '%')->delete();
    try {
        Cache::store('file')->delete('import_create:' . $actorId . ':' . hash('sha256', 'p2imp-key-' . $suffix));
    } catch (Throwable $e) {
        // ignore
    }
    foreach ($tmpFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    fRemoveDir($localRoot);
}

echo PHP_EOL . "p2import 流程测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
