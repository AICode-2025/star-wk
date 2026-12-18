<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 第三批：签名下载流程测试（service + 数据库 + 本地存储）
 * 覆盖：C 端免费 hosted published 可见 -> SignedDownloadUrl；不可见 404/40401、付费 422/42201、
 *       link_only 422/42202、未就绪 409/40902；本地 mock token 下载/篡改 403/40304；
 *       管理端 resource.view 数据范围 + asset_id；响应不含 storage_key/bucket/region。
 * 前置：已执行 php think db:migrate && php think db:seed；APP_ENV=local 且 STORAGE_DRIVER=local
 * 用法：cd server && php tests/p1fix2b/download_flow.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\DownloadService;
use app\service\PublishService;
use app\service\ResourceService;
use app\service\SettingService;
use app\service\UploadService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function dfAssert(bool $cond, string $name, string $detail = ''): void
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

function dfExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        dfAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        dfAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        dfAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$resourceIds = [];
$uploadKeys = [];
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$context = [
    'admin'           => ['admin_id' => $actorId, 'data_scope' => 'all'],
    'permissions'     => AdminSeedData::permissionCodes(),
    'active_role_ids' => [],
    'data_scope'      => 'all',
    'category_ids'    => [],
];
$otherContext = $context;
$otherContext['admin']['admin_id'] = $actorId + 99999;
$otherContext['admin']['data_scope'] = 'self';
$otherContext['data_scope'] = 'self';

$originalSetting = Db::table('setting')->where('key', 'link_domain_whitelist')->find();

try {
    (new SettingService())->setLinkDomainWhitelist(['example.com'], $context);
    $uploadService = new UploadService();
    $resourceService = new ResourceService();
    $publishService = new PublishService();

    $content = 'p1fix2b-download-' . $suffix;
    $checksum = hash('sha256', $content);
    $sig = $uploadService->signature([
        'filename'        => 'p1fix2b-' . $suffix . '.txt',
        'content_type'    => 'text/plain',
        'size_bytes'      => strlen($content),
        'checksum_sha256' => $checksum,
    ], $context);
    $key = (string) $sig['storage_key'];
    $uploadKeys[] = $key;
    $uploadService->localUpload($key, $content, $context);
    $uploadService->callback([
        'storage_key'     => $key,
        'size_bytes'      => strlen($content),
        'checksum_sha256' => $checksum,
        'mime_type'       => 'text/plain',
    ], $context);

    // 1. 免费 hosted published（h5 可见）
    $free = $resourceService->create([
        'type'         => 'document',
        'title'        => "p1fix2b-免费下载-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
        'assets'       => [['role' => 'main', 'storage_key' => $key]],
    ], $context);
    $freeId = (int) $free['resource_id'];
    $resourceIds[] = $freeId;
    $publishService->publish($freeId, ['channels' => ['h5']], $context);

    $downloadService = new DownloadService();
    $viewerH5 = ['platform' => 'h5', 'channel' => 'h5'];
    $viewerMp = ['platform' => 'mp-weixin', 'channel' => 'mp-weixin'];
    $signed = $downloadService->publicDownloadUrl($freeId, $viewerH5);
    dfAssert(
        array_keys($signed) === ['url', 'expires_at', 'expires_in'],
        'C 端下载仅返回 url/expires_at/expires_in',
        json_encode(array_keys($signed))
    );
    dfAssert(
        str_starts_with((string) $signed['url'], '/api/downloads/local?token=')
        && !str_contains((string) $signed['url'], $key)
        && !str_contains(json_encode($signed), 'storage_key')
        && !str_contains(json_encode($signed), 'bucket')
        && !str_contains(json_encode($signed), 'region'),
        '下载响应不暴露 storage_key/bucket/region'
    );
    $ttl = (int) $signed['expires_in'];
    dfAssert($ttl >= 60 && $ttl <= 900, 'expires_in 在 60–900 范围内', "ttl={$ttl}");

    $query = [];
    parse_str((string) parse_url((string) $signed['url'], PHP_URL_QUERY), $query);
    $token = (string) ($query['token'] ?? '');
    $local = $downloadService->localDownload($token);
    dfAssert($local['content'] === $content && $local['size'] === strlen($content), '本地 mock 下载合法 token 返回文件内容');
    dfExpectBiz(fn () => $downloadService->localDownload($token . 'x'), 403, 40304, '本地 mock 下载篡改 token 返回 403/40304');

    // 2. 可见性 / 状态
    dfExpectBiz(fn () => $downloadService->publicDownloadUrl($freeId, $viewerMp), 404, 40401, '当前端不可见返回 404/40401');
    dfExpectBiz(fn () => $downloadService->publicDownloadUrl(999999999, $viewerH5), 404, 40401, '不存在资源返回 404/40401');

    $draft = $resourceService->create([
        'type'         => 'document',
        'title'        => "p1fix2b-草稿-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $context);
    $draftId = (int) $draft['resource_id'];
    $resourceIds[] = $draftId;
    dfExpectBiz(fn () => $downloadService->publicDownloadUrl($draftId, $viewerH5), 404, 40401, '未发布资源下载返回 404/40401');

    // 3. 未就绪 409/40902（无 assets/storage_key；以及 storage_key 未匹配 upload_record）
    $notReady = $resourceService->create([
        'type'         => 'document',
        'title'        => "p1fix2b-未就绪-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $context);
    $notReadyId = (int) $notReady['resource_id'];
    $resourceIds[] = $notReadyId;
    $publishService->publish($notReadyId, ['channels' => ['h5']], $context);
    dfExpectBiz(fn () => $downloadService->publicDownloadUrl($notReadyId, $viewerH5), 409, 40902, '无就绪文件返回 409/40902');

    $fakeKey = 'uploads/20261216/' . str_repeat('d', 32) . '.txt';
    $fakeReady = $resourceService->create([
        'type'         => 'document',
        'title'        => "p1fix2b-假key-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
        'storage_key'  => $fakeKey,
        'size_bytes'   => 10,
    ], $context);
    $fakeReadyId = (int) $fakeReady['resource_id'];
    $resourceIds[] = $fakeReadyId;
    $publishService->publish($fakeReadyId, ['channels' => ['h5']], $context);
    dfExpectBiz(fn () => $downloadService->publicDownloadUrl($fakeReadyId, $viewerH5), 409, 40902, 'storage_key 未匹配 ready upload_record 返回 409/40902');

    // 4. 付费资源 422/42201
    $paid = $resourceService->create([
        'type'         => 'document',
        'title'        => "p1fix2b-付费-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
        'is_paid'      => true,
        'price_cents'  => 100,
        'assets'       => [['role' => 'main', 'storage_key' => $key]],
    ], $context);
    $paidId = (int) $paid['resource_id'];
    $resourceIds[] = $paidId;
    $publishService->publish($paidId, ['channels' => ['h5']], $context);
    dfExpectBiz(fn () => $downloadService->publicDownloadUrl($paidId, $viewerH5), 422, 42201, '付费资源 C 端下载返回 422/42201');

    // 5. link_only 422/42202
    $link = $resourceService->create([
        'type'         => 'link',
        'title'        => "p1fix2b-外链下载-{$suffix}",
        'storage_kind' => 'link_only',
        'access_mode'  => 'free',
        'extra'        => ['link_url' => 'https://example.com/s/abc'],
    ], $context);
    $linkId = (int) $link['resource_id'];
    $resourceIds[] = $linkId;
    $publishService->publish($linkId, ['channels' => ['h5']], $context);
    dfExpectBiz(fn () => $downloadService->publicDownloadUrl($linkId, $viewerH5), 422, 42202, 'link_only 资源 C 端下载返回 422/42202');

    // 6. 管理端下载：数据范围 + asset_id
    $adminSigned = $downloadService->adminDownloadUrl($freeId, null, $context);
    dfAssert(
        str_starts_with((string) $adminSigned['url'], '/api/downloads/local?token=')
        && (int) $adminSigned['expires_in'] >= 60,
        '管理端可获取短时签名下载 URL'
    );
    dfExpectBiz(
        fn () => $downloadService->adminDownloadUrl($freeId, null, $otherContext),
        403,
        40301,
        '管理端下载超出数据范围返回 403/40301'
    );
    dfExpectBiz(
        fn () => $downloadService->adminDownloadUrl($freeId, 999999999, $context),
        404,
        40401,
        '管理端指定不存在 asset_id 返回 404/40401'
    );
    dfExpectBiz(
        fn () => $downloadService->adminDownloadUrl($linkId, null, $context),
        422,
        42202,
        '管理端 link_only 下载返回 422/42202'
    );
} catch (Throwable $e) {
    dfAssert(false, '前置异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach ($resourceIds as $rid) {
        Db::table('resource_asset')->where('resource_id', $rid)->delete();
        Db::table('resource_channel')->where('resource_id', $rid)->delete();
        Db::table('publish_task')->where('resource_id', $rid)->delete();
        Db::table('resource_owner')->where('resource_id', $rid)->delete();
        Db::table('resource_category_rel')->where('resource_id', $rid)->delete();
        Db::table('resource_tag_rel')->where('resource_id', $rid)->delete();
        Db::table('resource')->where('resource_id', $rid)->delete();
    }
    foreach ($uploadKeys as $k) {
        Db::table('upload_record')->where('storage_key', $k)->delete();
        $root = (string) config('upload.local_root', '');
        if ($root === '') {
            $root = dirname(__DIR__, 2) . '/storage/uploads';
        }
        @unlink(rtrim($root, '/\\') . '/' . $k);
    }
    if (is_array($originalSetting)) {
        Db::table('setting')->where('key', 'link_domain_whitelist')->update([
            'value'      => $originalSetting['value'],
            'type'       => $originalSetting['type'],
            'version'    => (int) $originalSetting['version'],
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    } else {
        Db::table('setting')->where('key', 'link_domain_whitelist')->delete();
    }
}

echo PHP_EOL . "p1fix2b 签名下载流程测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
