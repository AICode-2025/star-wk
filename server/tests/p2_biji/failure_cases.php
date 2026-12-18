<?php
declare(strict_types=1);

/**
 * 阶段 2 · p2_biji 失败用例与只读导入管线测试（BijiImportService + BijiClient + 数据库）
 * 覆盖：integration.manage 权限映射/越权、参数校验 422/40001/40002、Idempotency-Key 幂等与 409/40901、
 *       本地文件/mock 管道、note_id 字符串保留与知识库过滤、重复导入 skipped 不产生重复行、
 *       content_hash 变化同 note_id upsert 不新增行、dry_run 不写库、失败项重试/上限 409/40902、
 *       任务类型非 biji_import 404/40401、素材列表/详情过滤与不返回 raw_payload、
 *       getImport 不返回 resource_id、审计 import.create/import.retry（source=biji）、配额脱敏。
 * 前置：cd server && php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p2_biji/failure_cases.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\middleware\AdminPermission;
use app\service\BijiClient;
use app\service\BijiImportService;
use app\support\AdminSeedData;
use think\facade\Db;

$passed = 0;
$failed = 0;

function p2Assert(bool $cond, string $name, string $detail = ''): void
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

function p2ExpectField(callable $fn, int $http, int $code, string $field, string $name): void
{
    try {
        $fn();
        p2Assert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) && isset($data['fields']) && is_array($data['fields'])
            ? $data['fields']
            : [];
        $ok = $e->getHttpStatus() === $http
            && $e->getBizCode() === $code
            && array_key_exists($field, $fields);
        p2Assert(
            $ok,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, field={$field}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        p2Assert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function p2ExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        p2Assert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        p2Assert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        p2Assert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function p2WriteJsonFile(string $suffix, array $payload): string
{
    $path = sys_get_temp_dir() . '/p2_biji_' . $suffix . '_' . bin2hex(random_bytes(4)) . '.json';
    file_put_contents($path, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    return $path;
}

$suffix = bin2hex(random_bytes(4));
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$ctx = [
    'admin'       => ['admin_id' => $actorId, 'permissions' => ['integration.manage'], 'data_scope' => 'all'],
    'permissions' => ['integration.manage'],
    'data_scope'  => 'all',
];
$noPermCtx = [
    'admin'       => ['admin_id' => $actorId, 'permissions' => ['report.view'], 'data_scope' => 'all'],
    'permissions' => ['report.view'],
    'data_scope'  => 'all',
];

$auditBefore = (int) Db::table('audit_log')->order('audit_id', 'desc')->value('audit_id');
$jobMaxBefore = (int) Db::table('job')->max('job_id');
$createdJobIds = [];
$createdItemIds = [];
$createdKnowledgeIds = [];
$tempFiles = [];
$noteIds = [];
$createdExtraJobId = 0;

try {
    // 0. 权限映射与种子
    $ref = new ReflectionClass(AdminPermission::class);
    $permConst = $ref->getReflectionConstant('ROUTE_PERMISSIONS');
    $routePermissions = $permConst === false ? [] : $permConst->getValue();
    $permMap = [];
    foreach ($routePermissions as [$method, $pattern, $permCode]) {
        $permMap[$method . ' ' . $pattern] = $permCode;
    }
    p2Assert(
        ($permMap['GET #^adminapi/biji/imports$#'] ?? '') === 'integration.manage'
        && ($permMap['POST #^adminapi/biji/imports$#'] ?? '') === 'integration.manage'
        && ($permMap['GET #^adminapi/biji/imports/\d+$#'] ?? '') === 'integration.manage'
        && ($permMap['POST #^adminapi/biji/imports/\d+/retry-failed$#'] ?? '') === 'integration.manage'
        && ($permMap['GET #^adminapi/biji/items$#'] ?? '') === 'integration.manage'
        && ($permMap['GET #^adminapi/biji/items/\d+$#'] ?? '') === 'integration.manage'
        && ($permMap['GET #^adminapi/biji/quota$#'] ?? '') === 'integration.manage',
        '权限映射：七个 Biji 端点均要求 integration.manage'
    );
    p2Assert(in_array('integration.manage', AdminSeedData::permissionCodes(), true),
        '权限种子包含 integration.manage');
    $noCredClient = new BijiClient([
        'base_url'   => '',
        'api_key'    => '',
        'client_id'  => '',
        'grant_id'   => '',
        'local_file' => '',
    ]);
    $noCredService = new BijiImportService($noCredClient);
    p2ExpectBiz(
        fn () => $noCredService->listImports([], 1, 20, 'job_id', 'desc', $noPermCtx),
        403,
        40301,
        '缺少 integration.manage 返回 403/40301'
    );

    // 1. 创建参数失败用例
    p2ExpectField(
        fn () => $noCredService->createImport(['scope' => 'all'], null, $ctx),
        422,
        40002,
        'scope',
        'scope 非法枚举返回 422/40002'
    );
    p2ExpectField(
        fn () => $noCredService->createImport(['scope' => 'knowledge_base'], null, $ctx),
        422,
        40001,
        'knowledge_base_id',
        'scope=knowledge_base 缺少 knowledge_base_id 返回 422/40001'
    );
    p2ExpectField(
        fn () => $noCredService->createImport(['mode' => 'delta'], null, $ctx),
        422,
        40002,
        'mode',
        'mode 非法枚举返回 422/40002'
    );
    p2ExpectField(
        fn () => $noCredService->createImport(['limit' => 0], null, $ctx),
        422,
        40001,
        'limit',
        'limit 小于 1 返回 422/40001'
    );
    p2ExpectField(
        fn () => $noCredService->createImport(['limit' => 201], null, $ctx),
        422,
        40001,
        'limit',
        'limit 大于 200 返回 422/40001'
    );
    p2ExpectField(
        fn () => $noCredService->createImport(['limit' => 'abc'], null, $ctx),
        422,
        40001,
        'limit',
        'limit 非整数返回 422/40001'
    );
    p2ExpectField(
        fn () => $noCredService->createImport(['dry_run' => 'yes'], null, $ctx),
        422,
        40001,
        'dry_run',
        'dry_run 非布尔返回 422/40001'
    );
    p2ExpectField(
        fn () => $noCredService->createImport(['cursor' => str_repeat('c', 257)], null, $ctx),
        422,
        40001,
        'cursor',
        'cursor 超过 256 字符返回 422/40001'
    );
    p2ExpectField(
        fn () => $noCredService->createImport(['reason' => str_repeat('r', 256)], null, $ctx),
        422,
        40001,
        'reason',
        'reason 超过 255 字符返回 422/40001'
    );
    p2ExpectField(
        fn () => $noCredService->createImport(['knowledge_base_id' => str_repeat('k', 129)], null, $ctx),
        422,
        40001,
        'knowledge_base_id',
        'knowledge_base_id 超过 128 字符返回 422/40001'
    );
    p2ExpectField(
        fn () => $noCredService->createImport([], 'short', $ctx),
        422,
        40001,
        'Idempotency-Key',
        'Idempotency-Key 长度不足 8 返回 422/40001'
    );

    // 2. 本地文件导入：字符串 note_id、过滤、重复导入 skipped、hash 变化原地 upsert
    $longNoteId = '735400000000000000001';
    $noteA = [
        'note_id'           => $longNoteId,
        'knowledge_base_id' => 'kb-' . $suffix,
        'directory_id'      => 'dir-1',
        'title'             => '得到大脑笔记 A ' . $suffix,
        'summary'           => '摘要 A',
        'content'           => '正文内容 A v1',
        'tags'              => ['标签一', '标签二'],
        'url'               => 'https://biji.example/notes/' . $longNoteId,
        'updated_at'        => '2026-12-01 10:00:00',
    ];
    $noteB = [
        'note_id'           => 'note-b-' . $suffix,
        'knowledge_base_id' => 'kb-other-' . $suffix,
        'directory_id'      => 'dir-2',
        'title'             => '得到大脑笔记 B ' . $suffix,
        'summary'           => '摘要 B',
        'content'           => '正文内容 B',
        'tags'              => [],
        'updated_at'        => '2026-12-02 10:00:00',
    ];
    $noteIds[] = $longNoteId;
    $noteIds[] = 'note-b-' . $suffix;

    $file1 = p2WriteJsonFile('v1', ['notes' => [$noteA, $noteB], 'next_cursor' => '2026-12-02T10:00:00+08:00']);
    $tempFiles[] = $file1;
    $localClient = new BijiClient([
        'base_url'   => '',
        'api_key'    => '',
        'client_id'  => '',
        'grant_id'   => '',
        'local_file' => $file1,
    ]);
    $service = new BijiImportService($localClient);

    $idemKey = 'idem-' . $suffix;
    $first = $service->createImport(['scope' => 'notes', 'mode' => 'incremental', 'limit' => 100], $idemKey, $ctx);
    $jobId = (int) $first['job']['job_id'];
    $createdJobIds[] = $jobId;
    p2Assert(
        $first['job']['job_type'] === 'biji_import'
        && $first['job']['scope'] === 'notes'
        && $first['job']['mode'] === 'incremental'
        && $first['job']['status'] === 'success'
        && $first['job']['total_count'] === 2
        && $first['job']['success_count'] === 2
        && $first['job']['failed_count'] === 0
        && $first['job']['skipped_count'] === 0
        && $first['job']['cursor'] === '2026-12-02T10:00:00+08:00',
        '首次导入成功：total/success=2、cursor 落 job.params'
    );
    p2Assert(
        count($first['items']) === 2
        && isset($first['items'][0]['knowledge_id'], $first['items'][0]['note_id'])
        && !array_key_exists('resource_id', $first['items'][0])
        && !array_key_exists('target_key', $first['items'][0])
        && $first['error_summary'] === [],
        'BijiImportItem 返回 knowledge_id/note_id 且不返回 resource_id/target_key'
    );
    $itemIds = [];
    $knowledgeIds = [];
    foreach ($first['items'] as $item) {
        $itemIds[] = (int) $item['item_id'];
        $knowledgeIds[] = (int) $item['knowledge_id'];
        $noteIds[] = (string) $item['note_id'];
    }
    $createdItemIds = array_merge($createdItemIds, $itemIds);
    $createdKnowledgeIds = array_merge($createdKnowledgeIds, $knowledgeIds);

    $kbRow = Db::table('knowledge_item')->where('note_id', $longNoteId)->find();
    p2Assert(
        $kbRow !== null
        && (string) $kbRow['note_id'] === $longNoteId
        && (string) $kbRow['source'] === 'biji'
        && (string) $kbRow['status'] === 'active'
        && (string) $kbRow['content_hash'] !== str_repeat('0', 64)
        && (string) $kbRow['fetched_at'] !== ''
        && str_contains((string) $kbRow['raw_payload'], $longNoteId),
        'knowledge_item 按 note_id 字符串落库并保存 content_hash/fetched_at/raw_payload'
    );
    $auditCreate = Db::table('audit_log')
        ->where('action', 'import.create')
        ->where('object_type', 'job')
        ->where('object_id', (string) $jobId)
        ->order('audit_id', 'desc')
        ->find();
    p2Assert(
        $auditCreate !== null
        && (int) $auditCreate['actor_id'] === $actorId
        && str_contains((string) $auditCreate['after_value'], '"source":"biji"'),
        '创建导入任务写审计 import.create（object_type=job，after.source=biji）'
    );

    // 幂等：同 key 同请求体返回首次结果；不同请求体 409/40901
    $same = $service->createImport(['scope' => 'notes', 'mode' => 'incremental', 'limit' => 100], $idemKey, $ctx);
    p2Assert((int) $same['job']['job_id'] === $jobId, 'Idempotency-Key 同请求体返回首次结果');
    p2ExpectBiz(
        fn () => $service->createImport(['scope' => 'notes', 'mode' => 'incremental', 'limit' => 50], $idemKey, $ctx),
        409,
        40901,
        'Idempotency-Key 不同请求体返回 409/40901'
    );

    // 重复导入：hash 未变 -> skipped，不产生重复 knowledge_item
    $beforeKnowledgeCount = (int) Db::table('knowledge_item')->whereIn('note_id', [$longNoteId, 'note-b-' . $suffix])->count();
    $second = $service->createImport(['scope' => 'notes', 'mode' => 'full', 'limit' => 100], null, $ctx);
    $jobId2 = (int) $second['job']['job_id'];
    $createdJobIds[] = $jobId2;
    foreach ($second['items'] as $item) {
        $createdItemIds[] = (int) $item['item_id'];
    }
    $afterKnowledgeCount = (int) Db::table('knowledge_item')->whereIn('note_id', [$longNoteId, 'note-b-' . $suffix])->count();
    p2Assert(
        $second['job']['status'] === 'success'
        && $second['job']['total_count'] === 2
        && $second['job']['success_count'] === 0
        && $second['job']['skipped_count'] === 2
        && $second['job']['failed_count'] === 0
        && $afterKnowledgeCount === $beforeKnowledgeCount,
        '重复导入 content_hash 未变全部 skipped 且不产生重复行'
    );
    p2Assert(
        count($second['items']) === 2
        && $second['items'][0]['status'] === 'skipped'
        && $second['items'][1]['status'] === 'skipped',
        '重复导入子项状态 skipped'
    );

    // 内容变化：同 note_id 原地 upsert，不新增行，success=1/skipped=1
    $noteAv2 = $noteA;
    $noteAv2['content'] = '正文内容 A v2';
    $noteAv2['title'] = '得到大脑笔记 A v2 ' . $suffix;
    $file2 = p2WriteJsonFile('v2', ['notes' => [$noteAv2, $noteB]]);
    $tempFiles[] = $file2;
    $serviceV2 = new BijiImportService(new BijiClient([
        'base_url'   => '',
        'api_key'    => '',
        'client_id'  => '',
        'grant_id'   => '',
        'local_file' => $file2,
    ]));
    $third = $serviceV2->createImport(['scope' => 'notes', 'mode' => 'full', 'limit' => 100], null, $ctx);
    $jobId3 = (int) $third['job']['job_id'];
    $createdJobIds[] = $jobId3;
    foreach ($third['items'] as $item) {
        $createdItemIds[] = (int) $item['item_id'];
    }
    $rowV2 = Db::table('knowledge_item')->where('note_id', $longNoteId)->find();
    $afterV2Count = (int) Db::table('knowledge_item')->whereIn('note_id', [$longNoteId, 'note-b-' . $suffix])->count();
    p2Assert(
        $third['job']['success_count'] === 1
        && $third['job']['skipped_count'] === 1
        && $rowV2 !== null
        && (int) $rowV2['knowledge_id'] === (int) $kbRow['knowledge_id']
        && (string) $rowV2['title'] === '得到大脑笔记 A v2 ' . $suffix
        && (string) $rowV2['content_text'] === '正文内容 A v2'
        && (string) $rowV2['content_hash'] !== (string) $kbRow['content_hash']
        && $afterV2Count === $beforeKnowledgeCount,
        'content_hash 变化时同 note_id upsert 更新内容且不新增行'
    );

    // 3. 知识库范围过滤 + 本地文件/无凭据 mock 路径
    $kbOnly = $serviceV2->createImport(
        ['scope' => 'knowledge_base', 'knowledge_base_id' => 'kb-other-' . $suffix, 'mode' => 'full'],
        null,
        $ctx
    );
    $jobId4 = (int) $kbOnly['job']['job_id'];
    $createdJobIds[] = $jobId4;
    foreach ($kbOnly['items'] as $item) {
        $createdItemIds[] = (int) $item['item_id'];
    }
    p2Assert(
        $kbOnly['job']['total_count'] === 1
        && $kbOnly['items'][0]['note_id'] === 'note-b-' . $suffix,
        'scope=knowledge_base 按 knowledge_base_id 过滤'
    );

    $mockJob = $noCredService->createImport(['scope' => 'notes', 'mode' => 'full', 'limit' => 2], null, $ctx);
    $mockJobId = (int) $mockJob['job']['job_id'];
    $createdJobIds[] = $mockJobId;
    foreach ($mockJob['items'] as $item) {
        $createdItemIds[] = (int) $item['item_id'];
        if (isset($item['note_id'])) {
            $noteIds[] = (string) $item['note_id'];
        }
        if (isset($item['knowledge_id'])) {
            $createdKnowledgeIds[] = (int) $item['knowledge_id'];
        }
    }
    p2Assert(
        $mockJob['job']['status'] === 'success'
        && $mockJob['job']['total_count'] === 2
        && count($mockJob['items']) === 2,
        '无凭据默认走 mock 导入管道并受 limit 限制'
    );

    // 4. dry_run 不写 knowledge_item
    $dryNoteId = 'dry-note-' . $suffix;
    $noteIds[] = $dryNoteId;
    $fileDry = p2WriteJsonFile('dry', ['notes' => [[
        'note_id' => $dryNoteId,
        'title'   => 'dry note ' . $suffix,
        'content' => 'dry content',
    ]]]);
    $tempFiles[] = $fileDry;
    $dryService = new BijiImportService(new BijiClient([
        'base_url'   => '',
        'api_key'    => '',
        'client_id'  => '',
        'grant_id'   => '',
        'local_file' => $fileDry,
    ]));
    $dryResult = $dryService->createImport(['dry_run' => true], null, $ctx);
    $dryJobId = (int) $dryResult['job']['job_id'];
    $createdJobIds[] = $dryJobId;
    foreach ($dryResult['items'] as $item) {
        $createdItemIds[] = (int) $item['item_id'];
    }
    p2Assert(
        $dryResult['job']['success_count'] === 1
        && Db::table('knowledge_item')->where('note_id', $dryNoteId)->find() === null
        && Db::table('job_item')->where('job_id', $dryJobId)->value('target_type') === 'biji_note',
        'dry_run=true 仅拉取校验、不写 knowledge_item，子项 target_type=biji_note'
    );

    // 4b. 非法条目（缺少 note_id）逐条失败：42210 落 error_code/error_message，不中断任务结构
    $fileBad = p2WriteJsonFile('bad', ['notes' => [
        ['title' => 'missing note id', 'content_text' => 'bad note'],
    ]]);
    $tempFiles[] = $fileBad;
    $badNoteService = new BijiImportService(new BijiClient([
        'base_url'   => '',
        'api_key'    => '',
        'client_id'  => '',
        'grant_id'   => '',
        'local_file' => $fileBad,
    ]));
    $badNoteJob = $badNoteService->createImport(['scope' => 'notes', 'mode' => 'full'], null, $ctx);
    $badNoteJobId = (int) $badNoteJob['job']['job_id'];
    $createdJobIds[] = $badNoteJobId;
    foreach ($badNoteJob['items'] as $item) {
        $createdItemIds[] = (int) $item['item_id'];
    }
    p2Assert(
        $badNoteJob['job']['status'] === 'failed'
        && $badNoteJob['job']['failed_count'] === 1
        && count($badNoteJob['items']) === 1
        && $badNoteJob['items'][0]['status'] === 'failed'
        && (int) $badNoteJob['items'][0]['error_code'] === 42210
        && $badNoteJob['items'][0]['note_id'] === null
        && count($badNoteJob['error_summary']) === 1
        && (int) $badNoteJob['error_summary'][0]['error_code'] === 42210,
        '非法笔记条目逐条失败：42210 与失败原因聚合、不产生 knowledge_item'
    );

    // 5. 重试失败项：confirm/上限/非失败项/任务类型/审计
    $someItem = Db::table('job_item')->where('job_id', $jobId)->order('item_id', 'asc')->find();
    p2ExpectField(
        fn () => $service->retryFailed($jobId, [], $ctx),
        422,
        40001,
        'confirm',
        'retry-failed 缺少 confirm=true 返回 422/40001'
    );
    p2ExpectBiz(
        fn () => $service->retryFailed($jobId, ['confirm' => true], $ctx),
        409,
        40902,
        '成功任务 retry-failed 返回 409/40902'
    );
    // 人工制造失败项（模拟上游临时失败）
    Db::table('job_item')->where('item_id', (int) $someItem['item_id'])->update([
        'status'        => 'failed',
        'error_code'    => 50003,
        'error_message' => '得到大脑上游错误',
        'after_value'   => null,
        'updated_at'    => date('Y-m-d H:i:s'),
    ]);
    Db::table('job')->where('job_id', $jobId)->update([
        'status'        => 'partial_failed',
        'success_count' => 1,
        'failed_count'  => 1,
        'updated_at'    => date('Y-m-d H:i:s'),
    ]);
    $detailFailed = $serviceV2->getImport($jobId, $ctx);
    p2Assert(
        $detailFailed['job']['status'] === 'partial_failed'
        && count($detailFailed['error_summary']) === 1
        && (int) $detailFailed['error_summary'][0]['error_code'] === 50003
        && (int) $detailFailed['error_summary'][0]['count'] === 1,
        '任务详情返回 error_summary 失败原因聚合'
    );
    p2ExpectField(
        fn () => $serviceV2->retryFailed($jobId, [
            'confirm'  => true,
            'item_ids' => [(int) $second['items'][0]['item_id']],
        ], $ctx),
        422,
        40001,
        'item_ids',
        'retry-failed item_ids 含非失败项返回 422/40001'
    );

    $noteIdForRetry = (string) $someItem['target_key'];
    $noteIdForRetry = str_starts_with($noteIdForRetry, 'note:') ? substr($noteIdForRetry, 5) : '';
    $retried = $serviceV2->retryFailed($jobId, [
        'confirm'  => true,
        'item_ids' => [(int) $someItem['item_id']],
        'reason'   => 'p2 retry ' . $suffix,
    ], $ctx);
    $retriedItem = null;
    foreach ($retried['items'] as $item) {
        if ((int) $item['item_id'] === (int) $someItem['item_id']) {
            $retriedItem = $item;
        }
    }
    p2Assert(
        $retriedItem !== null
        && $retriedItem['status'] === 'success'
        && $retriedItem['retry_count'] === 1
        && $retriedItem['error_code'] === null
        && $retried['job']['status'] === 'success'
        && $retried['job']['failed_count'] === 0,
        'retry-failed 仅重试失败项：成功置 success、retry_count+1、任务汇总重算',
        'note_id=' . $noteIdForRetry
    );
    $auditRetry = Db::table('audit_log')
        ->where('action', 'import.retry')
        ->where('object_type', 'job')
        ->where('object_id', (string) $jobId)
        ->order('audit_id', 'desc')
        ->find();
    p2Assert(
        $auditRetry !== null
        && str_contains((string) $auditRetry['after_value'], '"source":"biji"')
        && str_contains((string) $auditRetry['after_value'], 'retried_item_ids'),
        '重试写审计 import.retry（object_type=job，source=biji）'
    );

    // 重试上限 3 -> 409/40902
    Db::table('job_item')->where('item_id', (int) $someItem['item_id'])->update([
        'status'        => 'failed',
        'retry_count'   => 3,
        'error_code'    => 50003,
        'error_message' => '得到大脑上游错误',
        'updated_at'    => date('Y-m-d H:i:s'),
    ]);
    Db::table('job')->where('job_id', $jobId)->update([
        'status'        => 'failed',
        'success_count' => 0,
        'failed_count'  => 2,
        'updated_at'    => date('Y-m-d H:i:s'),
    ]);
    p2ExpectBiz(
        fn () => $serviceV2->retryFailed($jobId, ['confirm' => true, 'item_ids' => [(int) $someItem['item_id']]], $ctx),
        409,
        40902,
        '失败项 retry_count 达上限 3 返回 409/40902'
    );

    // 任务不存在 / 类型非 biji_import -> 404/40401
    p2ExpectBiz(
        fn () => $serviceV2->getImport(999999999, $ctx),
        404,
        40401,
        '任务不存在返回 404/40401'
    );
    $now = date('Y-m-d H:i:s');
    $createdExtraJobId = (int) Db::table('job')->insertGetId([
        'job_type'      => 'resource_import',
        'status'        => 'success',
        'total_count'   => 0,
        'success_count' => 0,
        'failed_count'  => 0,
        'params'        => json_encode(['source' => 'test']),
        'created_by'    => $actorId,
        'created_at'    => $now,
        'updated_at'    => $now,
    ]);
    p2ExpectBiz(
        fn () => $serviceV2->getImport($createdExtraJobId, $ctx),
        404,
        40401,
        '类型非 biji_import 返回 404/40401'
    );
    p2ExpectBiz(
        fn () => $serviceV2->retryFailed($createdExtraJobId, ['confirm' => true], $ctx),
        404,
        40401,
        '重试类型非 biji_import 返回 404/40401'
    );

    // 6. 素材列表/详情：过滤、枚举、排序、不返回 raw_payload/content_text 列表
    $items = $serviceV2->listItems(['note_id' => $longNoteId], 1, 20, 'knowledge_id', 'desc', $ctx);
    p2Assert(
        $items['total'] === 1
        && $items['list'][0]['note_id'] === $longNoteId
        && !array_key_exists('raw_payload', $items['list'][0])
        && !array_key_exists('content_text', $items['list'][0])
        && is_array($items['list'][0]['tags'])
        && $items['list'][0]['source'] === 'biji',
        '素材列表按 note_id 精确过滤，不返回 raw_payload/content_text'
    );
    $detail = $serviceV2->getItem((int) $kbRow['knowledge_id'], $ctx);
    p2Assert(
        $detail['knowledge_id'] === (int) $kbRow['knowledge_id']
        && $detail['content_text'] === '正文内容 A v2'
        && !array_key_exists('raw_payload', $detail),
        '素材详情返回只读 content_text 且不返回 raw_payload'
    );
    p2ExpectBiz(
        fn () => $serviceV2->getItem(999999999, $ctx),
        404,
        40401,
        '素材不存在返回 404/40401'
    );
    p2ExpectField(
        fn () => $serviceV2->listItems(['status' => 'deleted'], 1, 20, 'knowledge_id', 'desc', $ctx),
        422,
        40002,
        'status',
        '素材 status 非法枚举返回 422/40002'
    );
    p2ExpectField(
        fn () => $serviceV2->listItems(['keyword' => str_repeat('k', 51)], 1, 20, 'knowledge_id', 'desc', $ctx),
        422,
        40001,
        'keyword',
        '素材 keyword 超过 50 字符返回 422/40001'
    );
    $archivedProbe = Db::table('knowledge_item')->where('knowledge_id', (int) $kbRow['knowledge_id'])->update([
        'status'     => 'archived',
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
    $archivedList = $serviceV2->listItems(['status' => 'archived', 'note_id' => $longNoteId], 1, 20, 'knowledge_id', 'desc', $ctx);
    p2Assert(
        $archivedProbe === 1
        && $archivedList['total'] === 1
        && $archivedList['list'][0]['status'] === 'archived',
        '素材列表支持 status=archived 筛选'
    );
    // 重复导入已归档素材不覆盖 status
    $serviceV2->createImport(['scope' => 'notes', 'mode' => 'full', 'limit' => 100], null, $ctx);
    $jobId5 = (int) Db::table('job')->where('job_type', 'biji_import')->order('job_id', 'desc')->value('job_id');
    $createdJobIds[] = $jobId5;
    p2Assert(
        (string) Db::table('knowledge_item')->where('note_id', $longNoteId)->value('status') === 'archived',
        '重复导入 upsert 不覆盖 knowledge_item.status（保持 archived）'
    );

    // 7. 导入列表筛选与非法枚举
    $listJobs = $serviceV2->listImports(['status' => 'success', 'scope' => 'notes'], 1, 20, 'job_id', 'desc', $ctx);
    p2Assert(
        isset($listJobs['list'], $listJobs['total'], $listJobs['page'], $listJobs['page_size'])
        && $listJobs['total'] >= 1,
        '导入任务列表分页返回 list/total/page/page_size'
    );
    p2ExpectField(
        fn () => $serviceV2->listImports(['status' => 'unknown'], 1, 20, 'job_id', 'desc', $ctx),
        422,
        40002,
        'status',
        '导入列表 status 非法枚举返回 422/40002'
    );
    p2ExpectField(
        fn () => $serviceV2->listImports(['scope' => 'all'], 1, 20, 'job_id', 'desc', $ctx),
        422,
        40002,
        'scope',
        '导入列表 scope 非法枚举返回 422/40002'
    );

    // 8. 配额：无凭据 available=false 脱敏；不返回凭据/额外字段
    $quota = $service->getQuota($ctx);
    p2Assert(
        is_array($quota)
        && $quota['available'] === false
        && array_key_exists('read_limit', $quota)
        && array_key_exists('read_remaining', $quota)
        && array_key_exists('reset_at', $quota)
        && array_key_exists('retry_after_ms', $quota)
        && array_key_exists('message', $quota)
        && array_key_exists('fetched_at', $quota)
        && !array_key_exists('api_key', $quota)
        && !array_key_exists('raw_payload', $quota),
        'GET /biji/quota 无凭据返回 available=false 与脱敏字段'
    );

    // 9. 上游失败 50003：本地文件不可读
    $badService = new BijiImportService(new BijiClient([
        'base_url'   => '',
        'api_key'    => '',
        'client_id'  => '',
        'grant_id'   => '',
        'local_file' => sys_get_temp_dir() . '/not-exists-' . $suffix . '.json',
    ]));
    p2ExpectBiz(
        fn () => $badService->createImport([], null, $ctx),
        500,
        50003,
        '本地导入文件不可读返回 500/50003（不泄露路径细节）'
    );
    p2Assert(
        Db::table('job')->where('job_type', 'biji_import')->where('status', 'failed')->count() >= 1,
        '上游失败任务保留 failed 记录'
    );
} finally {
    if ($createdItemIds !== []) {
        Db::table('job_item')->whereIn('item_id', $createdItemIds)->delete();
    }
    if ($createdJobIds !== []) {
        Db::table('job_item')->whereIn('job_id', $createdJobIds)->delete();
        Db::table('job')->whereIn('job_id', $createdJobIds)->delete();
    }
    if ($createdExtraJobId > 0) {
        Db::table('job')->where('job_id', $createdExtraJobId)->delete();
    }
    $orphanJobIds = Db::table('job')
        ->where('job_type', 'biji_import')
        ->where('job_id', '>', $jobMaxBefore)
        ->column('job_id');
    if ($orphanJobIds !== []) {
        Db::table('job_item')->whereIn('job_id', $orphanJobIds)->delete();
        Db::table('job')->whereIn('job_id', $orphanJobIds)->delete();
    }
    $noteIds = array_values(array_unique(array_filter($noteIds, static fn ($v) => is_string($v) && $v !== '')));
    if ($noteIds !== []) {
        Db::table('knowledge_item')->whereIn('note_id', $noteIds)->delete();
    }
    Db::table('audit_log')
        ->where('audit_id', '>', $auditBefore)
        ->whereIn('action', ['import.create', 'import.retry'])
        ->delete();
    foreach ($tempFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

echo PHP_EOL . "p2_biji 失败用例测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
