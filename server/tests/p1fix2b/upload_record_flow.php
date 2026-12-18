<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 第三批：upload_record 回调落库 + 资源 assets 校验流程（service + 数据库 + 本地存储）
 * 覆盖：POST /uploads/callback 写 upload_record(status=ready) 并返回 upload_id、同 key 同内容幂等、不同内容 409/40901；
 *       资源 assets 仅接受 ready 记录，伪造/未回调/大小/校验和/供应商不一致返回 422/42204（fields.assets），
 *       status 内联返回 422/40001；服务端回填 size/checksum/provider。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p1fix2b/upload_record_flow.php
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

function urAssert(bool $cond, string $name, string $detail = ''): void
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

function urExpectBiz(callable $fn, int $http, int $code, string $name, array $requiredFields = []): void
{
    try {
        $fn();
        urAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? []) : [];
        $hasFields = true;
        foreach ($requiredFields as $field) {
            if (!is_array($fields) || !array_key_exists($field, $fields)) {
                $hasFields = false;
            }
        }
        urAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasFields,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        urAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function urRemoveDir(string $dir): void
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
            urRemoveDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = bin2hex(random_bytes(4));
$localRoot = dirname(__DIR__, 2) . '/storage/uploads/_test_p1fix2b_ur_' . $suffix;
$resourceIds = [];
$storageKeys = [];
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

    $content = 'p1fix2b-upload-' . $suffix;
    $checksum = hash('sha256', $content);
    $filename = 'p1fix2b-' . $suffix . '.txt';
    $sig = $uploadService->signature([
        'filename'        => $filename,
        'content_type'    => 'text/plain',
        'size_bytes'      => strlen($content),
        'checksum_sha256' => $checksum,
    ], $context);
    $key = (string) $sig['storage_key'];
    $storageKeys[] = $key;
    $uploadService->localUpload($key, $content, $context);

    // 1. 回调写 upload_record(status=ready) 并返回 upload_id
    $cb = $uploadService->callback([
        'storage_key'     => $key,
        'size_bytes'      => strlen($content),
        'checksum_sha256' => $checksum,
        'mime_type'       => 'text/plain',
    ], $context);
    $uploadId = (int) ($cb['upload_id'] ?? 0);
    urAssert($uploadId > 0 && ($cb['status'] ?? '') === 'ready' && ($cb['asset_id'] ?? 'x') === null, '回调返回 upload_id>0、status=ready、asset_id=null');

    $record = Db::table('upload_record')->where('upload_id', $uploadId)->find();
    urAssert(is_array($record), 'upload_record 已落库');
    urAssert(
        is_array($record)
        && (string) $record['storage_key'] === $key
        && (string) $record['storage_provider'] === 'local'
        && (string) $record['mime_type'] === 'text/plain'
        && (int) $record['size_bytes'] === strlen($content)
        && (string) $record['checksum_sha256'] === $checksum
        && (string) $record['original_name'] === $filename
        && (string) $record['status'] === 'ready'
        && (int) $record['uploaded_by'] === $actorId
        && $record['callback_at'] !== null,
        'upload_record 字段（provider/mime/size/checksum/name/status/uploaded_by/callback_at）与回调一致'
    );

    // 2. 同 key 同内容幂等
    $cbAgain = $uploadService->callback([
        'storage_key'     => $key,
        'size_bytes'      => strlen($content),
        'checksum_sha256' => $checksum,
        'mime_type'       => 'text/plain',
    ], $context);
    urAssert(
        (int) ($cbAgain['upload_id'] ?? 0) === $uploadId
        && (int) Db::table('upload_record')->where('storage_key', $key)->count() === 1,
        '同 key 同 checksum 重复回调返回既有 upload_id 且不重复落库'
    );

    // 3. 同 key 不同 checksum 返回 409/40901
    urExpectBiz(
        fn () => $uploadService->callback([
            'storage_key'     => $key,
            'size_bytes'      => strlen($content),
            'checksum_sha256' => str_repeat('a', 64),
            'mime_type'       => 'text/plain',
        ], $context),
        409,
        40901,
        '同 key 不同 checksum 回调返回 409/40901'
    );

    // 4. 资源 assets 仅传 role+storage_key -> 成功且服务端回填
    $ok = $resourceService->create([
        'type'         => 'document',
        'title'        => "p1fix2b-资产回填-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
        'assets'       => [[
            'role'        => 'main',
            'storage_key' => $key,
        ]],
    ], $context);
    $okId = (int) $ok['resource_id'];
    $resourceIds[] = $okId;
    $asset = Db::table('resource_asset')->where('resource_id', $okId)->where('role', 'main')->find();
    urAssert(
        is_array($asset)
        && (int) $asset['size_bytes'] === strlen($content)
        && (string) $asset['checksum_sha256'] === $checksum
        && (string) $asset['storage_provider'] === 'local'
        && (string) $asset['status'] === 'ready',
        '资源 assets 仅提供 storage_key 时服务端按 upload_record 回填 size/checksum/provider'
    );

    // 5. 伪造/未回调 storage_key 拒绝 422/42204（fields.assets）
    $fakeKey = 'uploads/20261216/' . str_repeat('c', 32) . '.txt';
    $fakeTitle = "p1fix2b-伪造资产-{$suffix}";
    urExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => $fakeTitle,
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => [['role' => 'main', 'storage_key' => $fakeKey]],
        ], $context),
        422,
        42204,
        '未回调伪造 storage_key 返回 422/42204',
        ['assets']
    );
    urAssert((int) Db::table('resource')->where('title', $fakeTitle)->count() === 0, '伪造资产被拒后资源不落库');

    // 6. 大小/校验和/供应商不一致 -> 422/42204
    urExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => "p1fix2b-大小不一致-{$suffix}",
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => [[
                'role'            => 'main',
                'storage_key'     => $key,
                'size_bytes'      => strlen($content) + 1,
                'checksum_sha256' => $checksum,
                'storage_provider' => 'local',
            ]],
        ], $context),
        422,
        42204,
        '资产 size_bytes 与 upload_record 不一致返回 422/42204',
        ['assets']
    );
    urExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => "p1fix2b-校验和不一致-{$suffix}",
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => [[
                'role'            => 'main',
                'storage_key'     => $key,
                'size_bytes'      => strlen($content),
                'checksum_sha256' => str_repeat('b', 64),
                'storage_provider' => 'local',
            ]],
        ], $context),
        422,
        42204,
        '资产 checksum_sha256 与 upload_record 不一致返回 422/42204',
        ['assets']
    );
    urExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => "p1fix2b-供应商不一致-{$suffix}",
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => [[
                'role'            => 'main',
                'storage_key'     => $key,
                'size_bytes'      => strlen($content),
                'checksum_sha256' => $checksum,
                'storage_provider' => 'cos',
            ]],
        ], $context),
        422,
        42204,
        '资产 storage_provider 与 upload_record 不一致返回 422/42204',
        ['assets']
    );

    // 7. 内联 status 字段返回 422/40001
    urExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => "p1fix2b-内联状态-{$suffix}",
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => [[
                'role'        => 'main',
                'storage_key' => $key,
                'status'      => 'ready',
            ]],
        ], $context),
        422,
        40001,
        '资产传入内联 status 返回 422/40001',
        ['assets.status']
    );

    // 8. 非 ready 的 upload_record 不可用 -> 422/42204
    $pendingKey = 'uploads/20261216/' . str_repeat('f', 32) . '.txt';
    $storageKeys[] = $pendingKey;
    Db::table('upload_record')->insert([
        'storage_key'      => $pendingKey,
        'storage_provider' => 'local',
        'mime_type'        => 'text/plain',
        'size_bytes'       => 1,
        'checksum_sha256'  => str_repeat('e', 64),
        'original_name'    => 'pending.txt',
        'status'           => 'uploading',
        'uploaded_by'      => $actorId,
        'callback_at'      => null,
        'created_at'       => date('Y-m-d H:i:s'),
        'updated_at'       => date('Y-m-d H:i:s'),
    ]);
    urExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => "p1fix2b-未就绪资产-{$suffix}",
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => [['role' => 'main', 'storage_key' => $pendingKey]],
        ], $context),
        422,
        42204,
        'upload_record 非 ready 状态引用返回 422/42204',
        ['assets']
    );
} catch (Throwable $e) {
    urAssert(false, '前置异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach ($resourceIds as $rid) {
        Db::table('resource_asset')->where('resource_id', $rid)->delete();
        Db::table('resource_channel')->where('resource_id', $rid)->delete();
        Db::table('resource_owner')->where('resource_id', $rid)->delete();
        Db::table('resource_category_rel')->where('resource_id', $rid)->delete();
        Db::table('resource_tag_rel')->where('resource_id', $rid)->delete();
        Db::table('resource')->where('resource_id', $rid)->delete();
    }
    foreach ($storageKeys as $k) {
        Db::table('upload_record')->where('storage_key', $k)->delete();
    }
    urRemoveDir($localRoot);
}

echo PHP_EOL . "p1fix2b upload_record 流程测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
