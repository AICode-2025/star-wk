<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 修复（资源 assets 内联绕过）测试（service + 数据库 + 本地存储）
 * 覆盖：create/update 的 assets 必须来自上传回调且 status=ready、storage_key/checksum/size 匹配；
 *       未回调/伪造/校验和不一致/大小不一致均拒绝 422/42204（fields.assets），缺省 checksum/size 由上传记录回填；
 *       被拒后不写 resource_asset。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p1fix/assets_inline_bypass.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\ResourceService;
use app\service\UploadService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function abAssert(bool $cond, string $name, string $detail = ''): void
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

function abExpectBiz(callable $fn, int $http, int $code, string $name, array $requiredFields = []): void
{
    try {
        $fn();
        abAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? []) : [];
        $hasFields = true;
        foreach ($requiredFields as $field) {
            if (!is_array($fields) || !array_key_exists($field, $fields)) {
                $hasFields = false;
            }
        }
        abAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasFields,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        abAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function abRemoveDir(string $dir): void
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
            abRemoveDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = bin2hex(random_bytes(4));
$localRoot = dirname(__DIR__, 2) . '/storage/uploads/_test_p1fix_' . $suffix;
$resourceIds = [];
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$context = [
    'admin'           => [
        'admin_id'   => $actorId,
        'data_scope' => 'all',
    ],
    'permissions'     => AdminSeedData::permissionCodes(),
    'active_role_ids' => [],
    'data_scope'      => 'all',
    'category_ids'    => [],
];

try {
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

    // 1. 任意 inline ready 资产（无上传签名/回调）拒绝
    $fakeTitle = "内联绕过-{$suffix}";
    abExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => $fakeTitle,
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => [[
                'role'            => 'main',
                'storage_key'     => "uploads/20261216/" . str_repeat('a', 32) . '.pdf',
                'format'          => 'pdf',
                'size_bytes'      => 1234,
                'checksum_sha256' => str_repeat('a', 64),
            ]],
        ], $context),
        422,
        42204,
        'create 传入未回调 inline assets 拒绝 422/42204',
        ['assets']
    );
    abAssert(
        (int) Db::table('resource')->where('title', $fakeTitle)->count() === 0,
        'inline assets 被拒后资源不落库'
    );

    // 2. 已签名并直传但未回调 -> 仍拒绝
    $content = 'p1fix-assets-' . $suffix;
    $size = strlen($content);
    $hash = hash('sha256', $content);
    $sigNoCb = $uploadService->signature([
        'filename'        => 'nocb.txt',
        'content_type'    => 'text/plain',
        'size_bytes'      => $size,
        'checksum_sha256' => $hash,
    ], $context);
    $keyNoCb = (string) $sigNoCb['storage_key'];
    $uploadService->localUpload($keyNoCb, $content, $context);
    abExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => "未回调资产-{$suffix}",
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => [[
                'role'            => 'main',
                'storage_key'     => $keyNoCb,
                'format'          => 'txt',
                'size_bytes'      => $size,
                'checksum_sha256' => $hash,
            ]],
        ], $context),
        422,
        42204,
        '已直传但未回调的资产拒绝 422/42204',
        ['assets']
    );

    // 3. 完成回调后可创建成功，status=ready 且字段与回调一致
    $uploadService->callback([
        'storage_key'     => $keyNoCb,
        'size_bytes'      => $size,
        'checksum_sha256' => $hash,
        'mime_type'       => 'text/plain',
    ], $context);
    $ok = $resourceService->create([
        'type'         => 'document',
        'title'        => "已回调资产-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
        'assets'       => [[
            'role'            => 'main',
            'storage_key'     => $keyNoCb,
            'format'          => 'txt',
            'checksum_sha256' => $hash,
        ]],
    ], $context);
    $okId = (int) $ok['resource_id'];
    $resourceIds[] = $okId;
    $okAssets = $ok['assets'] ?? [];
    abAssert(
        count($okAssets) === 1
        && ($okAssets[0]['status'] ?? '') === 'ready'
        && ($okAssets[0]['storage_key'] ?? '') === $keyNoCb
        && ($okAssets[0]['checksum_sha256'] ?? '') === $hash
        && (int) ($okAssets[0]['size_bytes'] ?? -1) === $size
        && ($okAssets[0]['storage_provider'] ?? '') === 'local',
        '回调校验通过的资产可落库且 status=ready',
        json_encode($okAssets, JSON_UNESCAPED_UNICODE) ?: ''
    );
    $dbAsset = Db::table('resource_asset')->where('resource_id', $okId)->find();
    abAssert(
        $dbAsset !== null && (string) $dbAsset['status'] === 'ready'
        && (string) $dbAsset['checksum_sha256'] === $hash,
        'resource_asset 落库状态 ready 且校验和一致'
    );

    // 4. 校验和不一致/大小不一致拒绝；未传 checksum/size 时按 upload_record 回填
    abExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => "校验和不一致-{$suffix}",
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => [[
                'role'            => 'main',
                'storage_key'     => $keyNoCb,
                'checksum_sha256' => str_repeat('b', 64),
            ]],
        ], $context),
        422,
        42204,
        '资产 checksum 与回调不一致拒绝 422/42204',
        ['assets']
    );
    $missingChecksum = $resourceService->create([
        'type'         => 'document',
        'title'        => "缺校验和-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
        'assets'       => [[
            'role'        => 'main',
            'storage_key' => $keyNoCb,
        ]],
    ], $context);
    $resourceIds[] = (int) $missingChecksum['resource_id'];
    abAssert(
        ($missingChecksum['assets'][0]['checksum_sha256'] ?? '') === $hash
        && (int) ($missingChecksum['assets'][0]['size_bytes'] ?? -1) === $size
        && ($missingChecksum['assets'][0]['status'] ?? '') === 'ready',
        '资产未传 checksum/size 时按 upload_record 回填'
    );
    abExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => "大小不一致-{$suffix}",
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => [[
                'role'            => 'main',
                'storage_key'     => $keyNoCb,
                'size_bytes'      => $size + 1,
                'checksum_sha256' => $hash,
            ]],
        ], $context),
        422,
        42204,
        '资产 size 与回调不一致拒绝 422/42204',
        ['assets']
    );

    // 5. 更新资产同样校验：伪造资产拒绝且既有资产保持
    $beforeRows = Db::table('resource_asset')->where('resource_id', $okId)->select()->toArray();
    abExpectBiz(
        fn () => $resourceService->update($okId, [
            'assets' => [[
                'role'            => 'package',
                'storage_key'     => "uploads/20261216/" . str_repeat('c', 32) . '.zip',
                'format'          => 'zip',
                'size_bytes'      => 100,
                'checksum_sha256' => str_repeat('c', 64),
            ]],
        ], $context),
        422,
        42204,
        'update 传入伪造 inline assets 拒绝 422/42204',
        ['assets']
    );
    $afterRows = Db::table('resource_asset')->where('resource_id', $okId)->select()->toArray();
    abAssert(
        count($afterRows) === count($beforeRows)
        && (string) $afterRows[0]['storage_key'] === (string) $beforeRows[0]['storage_key'],
        'update 被拒后既有资产保持'
    );

    // 6. 更新为另一份已完成回调的资产成功替换
    $content2 = 'p1fix-package-' . $suffix;
    $size2 = strlen($content2);
    $hash2 = hash('sha256', $content2);
    $sig2 = $uploadService->signature([
        'filename'        => 'source.zip',
        'content_type'    => 'application/zip',
        'size_bytes'      => $size2,
        'checksum_sha256' => $hash2,
    ], $context);
    $key2 = (string) $sig2['storage_key'];
    $uploadService->localUpload($key2, $content2, $context);
    $uploadService->callback([
        'storage_key'     => $key2,
        'size_bytes'      => $size2,
        'checksum_sha256' => $hash2,
        'mime_type'       => 'application/zip',
    ], $context);
    $updated = $resourceService->update($okId, [
        'assets' => [[
            'role'            => 'package',
            'kind'            => 'source_zip',
            'storage_key'     => $key2,
            'format'          => 'zip',
            'size_bytes'      => $size2,
            'checksum_sha256' => $hash2,
        ]],
    ], $context);
    $updatedRows = Db::table('resource_asset')->where('resource_id', $okId)->select()->toArray();
    abAssert(
        count($updated['assets']) === 1
        && count($updatedRows) === 1
        && (string) $updatedRows[0]['storage_key'] === $key2
        && (string) $updatedRows[0]['status'] === 'ready'
        && (string) $updatedRows[0]['checksum_sha256'] === $hash2,
        'update 传入已回调资产成功替换且 status=ready'
    );
} catch (Throwable $e) {
    abAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
    abRemoveDir($localRoot);
}

echo PHP_EOL . "p1fix assets 内联绕过测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
