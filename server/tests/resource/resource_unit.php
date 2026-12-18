<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_resource 单元/集成测试（service + 数据库）
 * 覆盖：分类/标签 CRUD 与树、资源 CRUD、数据范围 self/category/all、发布与重试、审计。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/resource/resource_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\AuditService;
use app\service\CategoryService;
use app\service\PublishService;
use app\service\ResourceService;
use app\service\TagService;
use app\service\UploadService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function rAssert(bool $cond, string $name, string $detail = ''): void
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

function rExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        rAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        rAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        rAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function rRemoveDir(string $dir): void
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
            rRemoveDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = bin2hex(random_bytes(4));
$localRoot = dirname(__DIR__, 2) . '/storage/uploads/_test_resource_' . $suffix;
$categoryIds = [];
$tagIds = [];
$resourceIds = [];
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$otherActorId = $actorId + 900000 + random_int(1, 9999);

function makeContext(int $adminId, string $scope = 'all', array $categoryIds = [], array $permissions = []): array
{
    return [
        'admin'           => [
            'admin_id'    => $adminId,
            'data_scope'  => $scope,
            'category_ids' => $categoryIds,
        ],
        'permissions'     => $permissions,
        'active_role_ids' => [],
        'data_scope'      => $scope,
        'category_ids'    => $categoryIds,
    ];
}

$allPermissions = AdminSeedData::permissionCodes();
$superCtx = makeContext($actorId, 'all', [], $allPermissions);

try {
    $categoryService = new CategoryService();
    $tagService = new TagService();
    $uploadService = new UploadService([
        'provider'            => 'local',
        'app_env'             => 'local',
        'storage_driver'      => 'local',
        'max_size_bytes'      => 1048576,
        'sign_expire_seconds' => 300,
        'local_root'          => $localRoot,
        'cache_store'         => 'file',
    ]);
    $resourceService = new ResourceService(
        linkWhitelist: new LinkWhitelist(['example.com']),
        uploadService: $uploadService
    );
    $publishService = new PublishService();
    $auditService = new AuditService();

    // 0. 迁移与权限码前提
    $tables = array_map(
        fn ($row) => (string) array_values($row)[0],
        Db::query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')
    );
    $requiredTables = [
        'resource', 'resource_asset', 'resource_channel', 'publish_task',
        'resource_category', 'resource_tag', 'resource_category_rel',
        'resource_tag_rel', 'resource_owner', 'role_category',
    ];
    $missing = array_diff($requiredTables, $tables);
    rAssert($missing === [], '资源相关表已迁移', 'missing=' . implode(',', $missing));
    $codes = AdminSeedData::permissionCodes();
    rAssert(count($codes) === 22, '权限码共 22 个（1A 18 + 1B 4）', 'count=' . count($codes));
    rAssert(
        in_array('resource.view', $codes, true) && in_array('entitlement.manage', $codes, true),
        '包含 resource.view 与 entitlement.manage'
    );

    // 1. 分类 CRUD 与树
    $catParent = $categoryService->create([
        'name'   => "信息差-{$suffix}",
        'slug'   => "info-gap-{$suffix}",
        'sort'   => 10,
        'status' => 'active',
    ], $actorId);
    $categoryIds[] = (int) $catParent['category_id'];
    rAssert(($catParent['status'] ?? '') === 'active' && ($catParent['parent_id'] ?? -1) === 0, '创建顶级分类成功');
    rAssert(Db::table('resource_category')->where('category_id', $catParent['category_id'])->find() !== null, '分类已落库');

    $catChild = $categoryService->create([
        'parent_id' => (int) $catParent['category_id'],
        'name'      => "前端源码-{$suffix}",
        'slug'      => "frontend-src-{$suffix}",
        'sort'      => 5,
        'status'    => 'disabled',
    ], $actorId);
    $categoryIds[] = (int) $catChild['category_id'];
    rAssert((int) $catChild['parent_id'] === (int) $catParent['category_id'] && $catChild['status'] === 'disabled', '创建子分类成功');

    $catPage = $categoryService->list(['parent_id' => (int) $catParent['category_id']], 1, 20);
    rAssert(($catPage['total'] ?? 0) === 1 && (int) ($catPage['list'][0]['category_id'] ?? 0) === (int) $catChild['category_id'], '分类平铺分页按 parent_id 筛选');

    $tree = $categoryService->tree();
    $parentNode = null;
    foreach ($tree as $node) {
        if ((int) $node['category_id'] === (int) $catParent['category_id']) {
            $parentNode = $node;
            break;
        }
    }
    rAssert(
        $parentNode !== null && count($parentNode['children'] ?? []) === 1
        && (int) $parentNode['children'][0]['category_id'] === (int) $catChild['category_id'],
        '分类树返回 children 层级'
    );

    $catUpdated = $categoryService->update((int) $catChild['category_id'], ['name' => "前端源码改-{$suffix}"], $actorId);
    rAssert($catUpdated['name'] === "前端源码改-{$suffix}", '更新分类成功');

    rExpectBiz(
        fn () => $categoryService->update((int) $catParent['category_id'], ['parent_id' => (int) $catChild['category_id']], $actorId),
        422,
        40002,
        '分类父节点成环被拒绝 422/40002'
    );
    rExpectBiz(
        fn () => $categoryService->delete((int) $catParent['category_id'], $actorId),
        409,
        40902,
        '存在子分类禁止删除 409/40902'
    );

    // 2. 标签 CRUD
    $tag = $tagService->create([
        'name'   => "AI-{$suffix}",
        'slug'   => "ai-{$suffix}",
        'status' => 'active',
    ], $actorId);
    $tagIds[] = (int) $tag['tag_id'];
    rAssert((int) $tag['tag_id'] > 0 && $tag['status'] === 'active', '创建标签成功');
    $tagUpdated = $tagService->update((int) $tag['tag_id'], ['name' => "AI工具-{$suffix}"], $actorId);
    rAssert($tagUpdated['name'] === "AI工具-{$suffix}", '更新标签成功');
    $tagPage = $tagService->list(['keyword' => $suffix], 1, 20, 'tag_id', 'desc');
    rAssert(($tagPage['total'] ?? 0) >= 1, '标签列表关键词筛选');
    rExpectBiz(
        fn () => $tagService->create(['name' => "AI工具-{$suffix}", 'slug' => "ai2-{$suffix}"], $actorId),
        409,
        40901,
        '重复标签名冲突 409/40901'
    );

    // 3. 资源创建（hosted + 资产 + 分类 + 标签）
    // P1 修复：assets 必须来自上传回调，先走签名 -> 直传 -> 回调
    $assetContent = 'resource-unit-asset-' . $suffix;
    $assetSize = strlen($assetContent);
    $assetHash = hash('sha256', $assetContent);
    $assetSig = $uploadService->signature([
        'filename'        => 'main.pdf',
        'content_type'    => 'application/pdf',
        'size_bytes'      => $assetSize,
        'checksum_sha256' => $assetHash,
    ], $superCtx);
    $assetKey = (string) $assetSig['storage_key'];
    $uploadService->localUpload($assetKey, $assetContent, $superCtx);
    $uploadService->callback([
        'storage_key'     => $assetKey,
        'size_bytes'      => $assetSize,
        'checksum_sha256' => $assetHash,
        'mime_type'       => 'application/pdf',
    ], $superCtx);
    $created = $resourceService->create([
        'type'            => 'document',
        'title'           => "资料-{$suffix}",
        'subtitle'        => '副标题',
        'summary'         => '摘要内容',
        'format'          => 'pdf',
        'storage_kind'    => 'hosted',
        'size_bytes'      => $assetSize,
        'storage_key'     => $assetKey,
        'storage_provider' => 'local',
        'license_type'    => 'original',
        'is_paid'         => true,
        'price_cents'     => 1990,
        'access_mode'     => 'single_purchase',
        'category_ids'    => [(int) $catParent['category_id']],
        'tag_ids'         => [(int) $tag['tag_id']],
        'assets'          => [[
            'role'            => 'main',
            'storage_key'     => $assetKey,
            'storage_provider' => 'local',
            'format'          => 'pdf',
            'size_bytes'      => $assetSize,
            'checksum_sha256' => $assetHash,
        ]],
        'extra'           => ['subtype' => 'info_gap', 'source' => 'direct'],
        'metadata'        => ['author' => 'tester', 'pages' => 12],
    ], $superCtx);
    $resourceId = (int) $created['resource_id'];
    $resourceIds[] = $resourceId;
    rAssert($resourceId > 0 && $created['status'] === 'draft', '创建资源初始状态 draft');
    rAssert($created['price_cents'] === 1990 && $created['is_paid'] === true, '价格分与付费标记回显正确');
    rAssert($created['category_ids'] === [(int) $catParent['category_id']], '资源分类回显');
    rAssert($created['tag_ids'] === [(int) $tag['tag_id']], '资源标签回显');
    rAssert(count($created['assets']) === 1 && $created['assets'][0]['role'] === 'main', '资源配置资产回显');
    rAssert(($created['extra']['subtype'] ?? '') === 'info_gap', '资源 extra JSON 回显');
    rAssert(Db::table('resource_owner')->where('resource_id', $resourceId)->where('created_by', $actorId)->find() !== null, '资源创建人归属记录存在');

    $createAudit = Db::table('audit_log')->where('action', 'resource.create')->where('object_type', 'resource')->where('object_id', (string) $resourceId)->find();
    rAssert($createAudit !== null && (int) $createAudit['actor_id'] === $actorId, '创建资源写审计');

    rExpectBiz(
        fn () => $resourceService->create([
            'type' => 'link', 'title' => '外链', 'storage_kind' => 'link_only',
            'access_mode' => 'free', 'size_bytes' => 100,
        ], $superCtx),
        422,
        40001,
        'link_only 资源 size_bytes 非 0 被拒绝 422/40001'
    );
    rExpectBiz(
        fn () => $resourceService->create([
            'type' => 'document', 'title' => '非法枚举', 'storage_kind' => 'hosted',
            'access_mode' => 'invalid_mode',
        ], $superCtx),
        422,
        40002,
        '非法 access_mode 422/40002'
    );

    $linkOnly = $resourceService->create([
        'type'         => 'link',
        'title'        => "外链-{$suffix}",
        'storage_kind' => 'link_only',
        'access_mode'  => 'free',
        'extra'        => ['link_url' => 'https://example.com/x'],
    ], $superCtx);
    $resourceIds[] = (int) $linkOnly['resource_id'];
    rAssert($linkOnly['storage_kind'] === 'link_only' && $linkOnly['size_bytes'] === 0, 'link_only 资源 size_bytes=0');

    // 4. 列表筛选与排序白名单
    $list = $resourceService->list(['keyword' => $suffix, 'type' => 'document', 'status' => 'draft'], 1, 20, 'resource_id', 'asc', $superCtx);
    rAssert(($list['total'] ?? 0) === 1 && (int) $list['list'][0]['resource_id'] === $resourceId, '资源列表关键词/类型/状态筛选');
    $listByCat = $resourceService->list(['category_id' => (int) $catParent['category_id']], 1, 20, 'resource_id', 'desc', $superCtx);
    rAssert(($listByCat['total'] ?? 0) === 1, '资源列表按分类筛选');
    $listByTag = $resourceService->list(['tag_id' => (int) $tag['tag_id']], 1, 20, 'resource_id', 'desc', $superCtx);
    rAssert(($listByTag['total'] ?? 0) === 1, '资源列表按标签筛选');
    rExpectBiz(
        fn () => $resourceService->list([], 1, 20, 'title', 'asc', $superCtx),
        422,
        40001,
        '资源列表排序白名单外字段 422/40001'
    );

    // 5. 数据范围：self / category / all
    $selfCtxA = makeContext($actorId, 'self', [], ['resource.view', 'resource.edit']);
    $selfCtxB = makeContext($otherActorId, 'self', [], ['resource.view', 'resource.edit']);
    $selfListA = $resourceService->list(['keyword' => $suffix], 1, 20, 'resource_id', 'desc', $selfCtxA);
    rAssert(($selfListA['total'] ?? 0) >= 1, 'self 范围本人可见');
    $selfListB = $resourceService->list(['keyword' => $suffix], 1, 20, 'resource_id', 'desc', $selfCtxB);
    rAssert(($selfListB['total'] ?? 0) === 0, 'self 范围他人不可见');
    rExpectBiz(fn () => $resourceService->get($resourceId, $selfCtxB), 403, 40301, 'self 范围他人详情 403/40301');
    rAssert((int) $resourceService->get($resourceId, $selfCtxA)['resource_id'] === $resourceId, 'self 范围本人详情可见');

    $catCtxAllowed = makeContext($otherActorId, 'category', [(int) $catParent['category_id']], ['resource.view']);
    $catCtxDenied = makeContext($otherActorId, 'category', [(int) $catChild['category_id']], ['resource.view']);
    $catListAllowed = $resourceService->list([], 1, 20, 'resource_id', 'desc', $catCtxAllowed);
    rAssert(($catListAllowed['total'] ?? 0) >= 1, 'category 范围授权分类列表可见');
    $catListDenied = $resourceService->list([], 1, 20, 'resource_id', 'desc', $catCtxDenied);
    rAssert(($catListDenied['total'] ?? 0) === 0, 'category 范围未授权分类列表不可见');
    rAssert((int) $resourceService->get($resourceId, $catCtxAllowed)['resource_id'] === $resourceId, 'category 范围授权分类详情可见');
    rExpectBiz(fn () => $resourceService->get($resourceId, $catCtxDenied), 403, 40301, 'category 范围越权详情 403/40301');

    // 6. 资源更新与敏感改价二次确认
    $updated = $resourceService->update($resourceId, [
        'title'        => "资料改-{$suffix}",
        'extra'        => ['channel_note' => 'keep-subtype'],
        'category_ids' => [(int) $catParent['category_id'], (int) $catChild['category_id']],
    ], $superCtx);
    rAssert($updated['title'] === "资料改-{$suffix}", '更新资源标题');
    rAssert((int) $updated['version'] === 2, '更新资源版本号递增');
    rAssert(($updated['extra']['subtype'] ?? '') === 'info_gap' && ($updated['extra']['channel_note'] ?? '') === 'keep-subtype', 'extra 浅合并保留旧键');
    rAssert(count($updated['category_ids']) === 2, '更新资源分类关联');

    rExpectBiz(
        fn () => $resourceService->update($resourceId, ['status' => 'published'], $superCtx),
        422,
        40001,
        '资源更新禁止直接改 status 422/40001'
    );
    rExpectBiz(
        fn () => $resourceService->update($resourceId, ['price_cents' => 2990], $superCtx),
        422,
        40001,
        '改价缺少 confirm=true 422/40001'
    );
    $noPriceCtx = makeContext($actorId, 'all', [], ['resource.view', 'resource.edit']);
    rExpectBiz(
        fn () => $resourceService->update($resourceId, ['price_cents' => 2990, 'confirm' => true], $noPriceCtx),
        403,
        40301,
        '改价缺少 resource.price 权限 403/40301'
    );
    $priced = $resourceService->update($resourceId, ['price_cents' => 2990, 'is_paid' => true, 'confirm' => true], $superCtx);
    rAssert($priced['price_cents'] === 2990 && $priced['is_paid'] === true, '带权限与 confirm 改价成功');
    rExpectBiz(
        fn () => $resourceService->update($resourceId, ['title' => 'x', 'version' => 1], $superCtx),
        409,
        40902,
        '乐观锁版本不一致 409/40902'
    );
    $updateAudit = Db::table('audit_log')->where('action', 'resource.update')->where('object_id', (string) $resourceId)->find();
    rAssert($updateAudit !== null, '更新资源写审计');

    // 7. 通道发布、任务列表与重试
    $published = $publishService->publish($resourceId, ['channels' => ['h5', 'mp-weixin']], $superCtx);
    rAssert(($published['resource']['status'] ?? '') === 'published', '发布后资源状态 published');
    rAssert(count($published['tasks'] ?? []) === 2, '发布生成两个通道任务');
    $taskPairs = [];
    foreach ($published['tasks'] as $task) {
        $taskPairs[] = $task['channel'] . ':' . $task['platform'];
    }
    sort($taskPairs);
    rAssert($taskPairs === ['h5:h5', 'mp-weixin:mp-weixin'], '默认平台映射正确', implode(',', $taskPairs));
    $channelsInExtra = $published['resource']['extra']['channels'] ?? [];
    rAssert(in_array('h5', $channelsInExtra, true) && in_array('mp-weixin', $channelsInExtra, true), 'resource.extra.channels 已写入');
    rAssert(Db::table('resource_channel')->where('resource_id', $resourceId)->count() === 2, 'resource_channel 已落库');
    $publishAudit = Db::table('audit_log')->where('action', 'resource.publish')->where('object_id', (string) $resourceId)->find();
    rAssert($publishAudit !== null, '发布资源写审计');

    $republished = $publishService->publish($resourceId, ['channels' => ['h5', 'mp-weixin']], $superCtx);
    $beforeIds = array_map(fn ($t) => (int) $t['task_id'], $published['tasks']);
    $afterIds = array_map(fn ($t) => (int) $t['task_id'], $republished['tasks']);
    sort($beforeIds);
    sort($afterIds);
    rAssert($beforeIds === $afterIds && Db::table('publish_task')->where('resource_id', $resourceId)->count() === 2, '重复发布幂等返回既有任务');
    rAssert($republished['tasks'][0]['status'] === 'pending', '发布任务初始状态 pending');

    rExpectBiz(
        fn () => $publishService->publish($resourceId, ['channels' => ['h5'], 'platforms' => ['android']], $superCtx),
        422,
        40002,
        'platform 与 channel 不一致 422/40002'
    );
    rExpectBiz(
        fn () => $publishService->publish((int) $linkOnly['resource_id'], ['channels' => ['mp-weixin']], $superCtx),
        422,
        40002,
        'link_only 资源禁止勾选小程序 422/40002'
    );

    $taskList = $publishService->listTasks(['resource_id' => $resourceId], 1, 20, 'task_id', 'asc', $superCtx);
    rAssert(($taskList['total'] ?? 0) === 2, '发布任务列表按 resource_id 筛选');
    rExpectBiz(
        fn () => $publishService->listTasks(['status' => 'unknown'], 1, 20, 'task_id', 'asc', $superCtx),
        422,
        40002,
        '发布任务非法状态筛选 422/40002'
    );

    $firstTaskId = (int) $published['tasks'][0]['task_id'];
    rExpectBiz(fn () => $publishService->retryTask($firstTaskId, $superCtx), 409, 40902, '非 failed 任务重试 409/40902');
    Db::table('publish_task')->where('task_id', $firstTaskId)->update(['status' => 'failed', 'error_message' => 'mock failure']);
    $retried = $publishService->retryTask($firstTaskId, $superCtx);
    rAssert($retried['status'] === 'pending' && (int) $retried['retry_count'] === 1, 'failed 任务重试回 pending 且 retry_count+1');
    Db::table('publish_task')->where('task_id', $firstTaskId)->update(['status' => 'failed', 'retry_count' => 99]);
    rExpectBiz(fn () => $publishService->retryTask($firstTaskId, $superCtx), 409, 40902, '达到重试上限 409/40902');
    $retryAudit = Db::table('audit_log')->where('action', 'resource.publish_retry')->where('object_id', (string) $firstTaskId)->find();
    rAssert($retryAudit !== null, '重试发布任务写审计');

    // 8. 下架
    $offline = $resourceService->offline($resourceId, ['reason' => '测试下架'], $superCtx);
    rAssert($offline['status'] === 'offline', '下架后状态 offline');
    rAssert((int) Db::table('resource_channel')->where('resource_id', $resourceId)->where('is_visible', 1)->count() === 0, '下架后通道可见性置 0');
    $offlineAudit = Db::table('audit_log')->where('action', 'resource.offline')->where('object_id', (string) $resourceId)->find();
    rAssert($offlineAudit !== null, '下架资源写审计');
    rExpectBiz(fn () => $resourceService->offline($resourceId, [], $superCtx), 409, 40902, '非 published 资源下架 409/40902');

    // 9. 删除与引用保护
    $draft = $resourceService->create([
        'type' => 'document', 'title' => "待删-{$suffix}", 'storage_kind' => 'hosted', 'access_mode' => 'free',
    ], $superCtx);
    $resourceIds[] = (int) $draft['resource_id'];
    $resourceService->delete((int) $draft['resource_id'], $superCtx);
    rAssert(Db::table('resource')->where('resource_id', $draft['resource_id'])->find() === null, 'draft 资源可删除');

    $publishedForDelete = $resourceService->create([
        'type' => 'document', 'title' => "已发布待删-{$suffix}", 'storage_kind' => 'hosted', 'access_mode' => 'free',
    ], $superCtx);
    $resourceIds[] = (int) $publishedForDelete['resource_id'];
    $publishService->publish((int) $publishedForDelete['resource_id'], ['channels' => ['h5']], $superCtx);
    rExpectBiz(
        fn () => $resourceService->delete((int) $publishedForDelete['resource_id'], $superCtx),
        409,
        40902,
        'published 资源禁止删除 409/40902'
    );
    rAssert(Db::table('resource')->where('resource_id', $publishedForDelete['resource_id'])->find() !== null, '删除被拒后资源仍存在');
    rAssert(Db::table('resource_tag_rel')->where('tag_id', $tag['tag_id'])->find() !== null, '资源标签关联仍存在');

    // offline 且无有效权益资源可删除（契约草案默认），并清理发布任务/关系
    $resourceService->delete($resourceId, $superCtx);
    rAssert(Db::table('resource')->where('resource_id', $resourceId)->find() === null, 'offline 资源可删除');
    rAssert(Db::table('publish_task')->where('resource_id', $resourceId)->count() === 0, '删除资源清理发布任务');

    // 10. 审计查询映射（log_id/before/after/actor_name）
    $auditPage = $auditService->list(['action' => 'resource.create', 'object_id' => (string) $resourceId], 1, 20);
    rAssert(($auditPage['total'] ?? 0) >= 1, '审计查询按动作/对象过滤');
    $row = $auditPage['list'][0] ?? [];
    rAssert(
        array_key_exists('log_id', $row) && array_key_exists('before', $row) && array_key_exists('after', $row)
        && ($row['actor_name'] ?? null) !== null,
        '审计字段映射 log_id/before/after/actor_name'
    );
} catch (Throwable $e) {
    rAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    try {
        if ($resourceIds !== []) {
            Db::table('publish_task')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_channel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_asset')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_category_rel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_tag_rel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_owner')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource')->whereIn('resource_id', $resourceIds)->delete();
        }
        if ($tagIds !== []) {
            Db::table('resource_tag_rel')->whereIn('tag_id', $tagIds)->delete();
            Db::table('resource_tag')->whereIn('tag_id', $tagIds)->delete();
        }
        if ($categoryIds !== []) {
            Db::table('resource_category_rel')->whereIn('category_id', $categoryIds)->delete();
            Db::table('role_category')->whereIn('category_id', $categoryIds)->delete();
            Db::table('resource_category')->whereIn('category_id', array_reverse($categoryIds))->delete();
        }
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
    rRemoveDir($localRoot);
}

echo PHP_EOL . "p1a_resource 单元测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
