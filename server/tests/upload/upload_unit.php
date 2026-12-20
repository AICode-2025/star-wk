<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_upload 单元/集成测试（service + 数据库 + 本地存储）
 * 覆盖：签名 provider（local/cos）、类型/大小拒绝、本地 mock 上传与幂等、
 *       回调校验/幂等/去重、resource_asset 关联与 created_by、confirm 与审计枚举对齐。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/upload/upload_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\CategoryService;
use app\service\ResourceService;
use app\service\TagService;
use app\service\UploadService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function uAssert(bool $cond, string $name, string $detail = ''): void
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

function uExpectBiz(callable $fn, int $http, int $code, string $name, array $fieldKeys = []): void
{
    try {
        $fn();
        uAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $ok = $e->getHttpStatus() === $http && $e->getBizCode() === $code;
        $fields = $e->getData()['fields'] ?? [];
        foreach ($fieldKeys as $key) {
            if (!is_array($fields) || !array_key_exists($key, $fields)) {
                $ok = false;
            }
        }
        uAssert(
            $ok,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        uAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function uRemoveDir(string $dir): void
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
            uRemoveDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = bin2hex(random_bytes(4));
$localRoot = dirname(__DIR__, 2) . '/storage/uploads/_test_' . $suffix;
$resourceIds = [];
$categoryIds = [];
$tagIds = [];

$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$allPermissions = AdminSeedData::permissionCodes();
$context = [
    'admin'           => [
        'admin_id'   => $actorId,
        'data_scope' => 'all',
    ],
    'permissions'     => $allPermissions,
    'active_role_ids' => [],
    'data_scope'      => 'all',
    'category_ids'    => [],
];

try {
    // 1. 签名 provider：local / cos / 默认 / 非法
    $localConfig = [
        'provider'              => 'local',
        'app_env'               => 'local',
        'storage_driver'        => 'local',
        'max_size_bytes'        => 1024,
        'sign_expire_seconds'   => 300,
        'local_root'            => $localRoot,
        'cache_store'           => 'file',
    ];
    $localService = new UploadService($localConfig);

    $localSig = $localService->signature([
        'filename'     => 'demo.txt',
        'content_type' => 'text/plain',
        'size_bytes'   => 12,
    ], $context);
    uAssert(($localSig['provider'] ?? '') === 'local', '签名默认 local provider');
    uAssert(($localSig['method'] ?? '') === 'PUT', 'local 签名 method=PUT');
    uAssert(
        str_starts_with((string) ($localSig['upload_url'] ?? ''), '/adminapi/uploads/local?storage_key='),
        'local 签名 upload_url 指向 /adminapi/uploads/local',
        (string) ($localSig['upload_url'] ?? '')
    );
    uAssert(
        preg_match('#^uploads/\d{8}/[a-f0-9]{32}\.txt$#', (string) ($localSig['storage_key'] ?? '')) === 1,
        'local 签名预分配 storage_key 格式合法',
        (string) ($localSig['storage_key'] ?? '')
    );
    uAssert(
        is_string($localSig['expire_at'] ?? null) && strtotime((string) $localSig['expire_at']) > time(),
        'local 签名返回未来过期时间',
        (string) ($localSig['expire_at'] ?? '')
    );
    uAssert(
        ($localSig['headers']['Content-Type'] ?? '') !== '',
        'local 签名返回直传请求头 Content-Type'
    );

    $cosService = new UploadService([
        'provider' => 'cos',
        'cos'      => [
            'region'     => 'ap-guangzhou',
            'bucket'     => 'examplebucket-1250000000',
            'secret_id'  => 'fake-secret-id',
            'secret_key' => 'fake-secret-key',
            'cdn_url'    => '',
        ],
    ]);
    $cosSig = $cosService->signature([
        'filename'     => 'demo.pdf',
        'content_type' => 'application/pdf',
        'size_bytes'   => 64,
        'provider'     => 'cos',
    ], $context);
    $cosUrlDecoded = rawurldecode((string) ($cosSig['upload_url'] ?? ''));
    uAssert(($cosSig['provider'] ?? '') === 'cos', '签名 cos provider');
    uAssert(
        str_contains($cosUrlDecoded, 'q-sign-algorithm=sha1')
        && str_contains($cosUrlDecoded, 'q-signature='),
        'cos 签名返回预签名 URL（不连真实桶）'
    );
    uAssert(
        ($cosSig['headers']['Content-Type'] ?? '') === 'application/pdf'
        && preg_match('#^uploads/\d{8}/[a-f0-9]{32}\.pdf$#', (string) ($cosSig['storage_key'] ?? '')) === 1,
        'cos 签名返回 storage_key 与 Content-Type 请求头'
    );

    // COS + checksum：Metadata 入参需被 SDK 转为 x-cos-meta-sha256 并纳入预签名 URL 的签名头
    $cosChecksum = hash('sha256', 'demo-pdf-content');
    $cosSigChecksum = $cosService->signature([
        'filename'        => 'demo.pdf',
        'content_type'    => 'application/pdf',
        'size_bytes'      => 64,
        'checksum_sha256' => $cosChecksum,
        'provider'        => 'cos',
    ], $context);
    $cosUrlChecksumDecoded = rawurldecode((string) ($cosSigChecksum['upload_url'] ?? ''));
    uAssert(
        ($cosSigChecksum['headers']['x-cos-meta-sha256'] ?? '') === $cosChecksum,
        'cos 签名响应头携带 x-cos-meta-sha256 且等于申报校验和',
        (string) ($cosSigChecksum['headers']['x-cos-meta-sha256'] ?? '')
    );
    uAssert(
        str_contains($cosUrlChecksumDecoded, 'q-header-list=')
        && str_contains($cosUrlChecksumDecoded, 'x-cos-meta-sha256'),
        'cos 预签名 URL 签名头包含 x-cos-meta-sha256（Metadata 入参生效）',
        $cosUrlChecksumDecoded
    );

    $prodLocalService = new UploadService([
        'provider'       => 'cos',
        'app_env'        => 'production',
        'storage_driver' => 'cos',
    ]);
    uExpectBiz(
        fn () => $prodLocalService->signature([
            'filename'     => 'demo.txt',
            'content_type' => 'text/plain',
            'size_bytes'   => 10,
            'provider'     => 'local',
        ], $context),
        422,
        40002,
        '非 local 环境请求 provider=local 拒绝 422/40002',
        ['provider']
    );
    uExpectBiz(
        fn () => $localService->signature([
            'filename'     => 'demo.txt',
            'content_type' => 'text/plain',
            'size_bytes'   => 10,
            'provider'     => 'oss',
        ], $context),
        422,
        40002,
        '签名非法 provider 422/40002',
        ['provider']
    );

    // 2. 类型/大小/字段拒绝
    uExpectBiz(
        fn () => $localService->signature([
            'filename'     => 'evil.exe',
            'content_type' => 'application/x-msdownload',
            'size_bytes'   => 10,
        ], $context),
        422,
        40001,
        '非法扩展名拒绝 422/40001',
        ['filename']
    );
    uExpectBiz(
        fn () => $localService->signature([
            'filename'     => 'demo.pdf',
            'content_type' => 'image/png',
            'size_bytes'   => 10,
        ], $context),
        422,
        40001,
        'MIME 与扩展名不一致拒绝 422/40001',
        ['content_type']
    );
    uExpectBiz(
        fn () => $localService->signature([
            'filename'     => 'demo.txt',
            'content_type' => 'text/plain',
            'size_bytes'   => 1025,
        ], $context),
        422,
        40001,
        '签名大小超限拒绝 422/40001',
        ['size_bytes']
    );
    uExpectBiz(
        fn () => $localService->signature([
            'content_type' => 'text/plain',
            'size_bytes'   => 10,
        ], $context),
        422,
        40001,
        '签名缺少 filename 422/40001',
        ['filename']
    );
    uExpectBiz(
        fn () => $localService->signature([
            'filename'        => 'demo.txt',
            'content_type'    => 'text/plain',
            'size_bytes'      => 10,
            'checksum_sha256' => 'not-a-sha256',
        ], $context),
        422,
        40001,
        '签名非法 checksum 422/40001',
        ['checksum_sha256']
    );

    // 3. PUT /uploads/local：写入、幂等、去重、路径安全与非 local 拒绝
    $content = 'hello upload ' . $suffix;
    $contentSize = strlen($content);
    $contentHash = hash('sha256', $content);
    $sig = $localService->signature([
        'filename'     => 'note.txt',
        'content_type' => 'text/plain',
        'size_bytes'   => $contentSize,
        'checksum_sha256' => $contentHash,
    ], $context);
    $localKey = (string) $sig['storage_key'];

    $localResult = $localService->localUpload($localKey, $content, $context);
    uAssert(
        ($localResult['storage_key'] ?? '') === $localKey
        && ($localResult['size_bytes'] ?? -1) === $contentSize
        && ($localResult['checksum_sha256'] ?? '') === $contentHash
        && ($localResult['status'] ?? '') === 'ready',
        'local 上传返回 UploadLocalData',
        json_encode($localResult, JSON_UNESCAPED_UNICODE) ?: ''
    );
    uAssert(
        is_file($localRoot . '/' . $localKey) && file_get_contents($localRoot . '/' . $localKey) === $content,
        'local 上传写入 storage/uploads 且内容一致'
    );
    $localResultAgain = $localService->localUpload($localKey, $content, $context);
    uAssert(
        ($localResultAgain['checksum_sha256'] ?? '') === $contentHash
        && ($localResultAgain['size_bytes'] ?? -1) === $contentSize,
        'local 同 key 同内容重复上传幂等返回'
    );
    uExpectBiz(
        fn () => $localService->localUpload($localKey, 'different content', $context),
        409,
        40901,
        'local 同 key 不同内容返回 409/40901'
    );
    uExpectBiz(
        fn () => $localService->localUpload('uploads/20261216/' . str_repeat('a', 32) . '.txt', $content, $context),
        422,
        40002,
        'local 未签名 key 拒绝 422/40002',
        ['storage_key']
    );
    uExpectBiz(
        fn () => $localService->localUpload('uploads/../../etc/passwd', $content, $context),
        422,
        40002,
        'local 路径穿越 key 拒绝 422/40002',
        ['storage_key']
    );
    uExpectBiz(
        fn () => $prodLocalService->localUpload($localKey, $content, $context),
        403,
        40301,
        '非 local 环境 PUT /uploads/local 拒绝 403/40301'
    );
    $mismatchSig = $localService->signature([
        'filename'     => 'mismatch.txt',
        'content_type' => 'text/plain',
        'size_bytes'   => 3,
    ], $context);
    uExpectBiz(
        fn () => $localService->localUpload((string) $mismatchSig['storage_key'], $content, $context),
        422,
        40001,
        'local 实际上传大小与签名不一致拒绝 422/40001',
        ['size_bytes']
    );

    // 4. 上传回调：校验、幂等、审计、去重
    $callback = $localService->callback([
        'storage_key'     => $localKey,
        'size_bytes'      => $contentSize,
        'checksum_sha256' => $contentHash,
        'mime_type'       => 'text/plain',
    ], $context);
    uAssert(
        ($callback['storage_key'] ?? '') === $localKey
        && ($callback['size_bytes'] ?? -1) === $contentSize
        && ($callback['checksum_sha256'] ?? '') === $contentHash
        && ($callback['status'] ?? '') === 'ready'
        && ($callback['dedup_hit'] ?? null) === false
        && array_key_exists('asset_id', $callback) && $callback['asset_id'] === null,
        '回调成功返回 UploadCallbackData（1A asset_id=null）',
        json_encode($callback, JSON_UNESCAPED_UNICODE) ?: ''
    );
    $auditCount = (int) Db::table('audit_log')
        ->where('action', 'upload.callback')
        ->where('object_type', 'upload')
        ->where('object_id', $localKey)
        ->count();
    uAssert($auditCount === 1, '回调写审计 upload.callback/upload', 'count=' . $auditCount);
    $callbackAgain = $localService->callback([
        'storage_key'     => $localKey,
        'size_bytes'      => $contentSize,
        'checksum_sha256' => $contentHash,
        'mime_type'       => 'text/plain',
    ], $context);
    $auditCountAgain = (int) Db::table('audit_log')
        ->where('action', 'upload.callback')
        ->where('object_type', 'upload')
        ->where('object_id', $localKey)
        ->count();
    uAssert(
        $callbackAgain === $callback && $auditCountAgain === 1,
        '同一 (storage_key, checksum) 重复回调幂等且不重复登记',
        'auditCount=' . $auditCountAgain
    );
    uAssert(
        (int) Db::table('resource_asset')->where('storage_key', $localKey)->count() === 0,
        '0.2.1 口径：回调不直接写 resource_asset（P1A-30）'
    );

    $badChecksumSig = $localService->signature([
        'filename'        => 'badsum.txt',
        'content_type'    => 'text/plain',
        'size_bytes'      => $contentSize,
        'checksum_sha256' => $contentHash,
    ], $context);
    uExpectBiz(
        fn () => $localService->callback([
            'storage_key'     => (string) $badChecksumSig['storage_key'],
            'size_bytes'      => $contentSize,
            'checksum_sha256' => str_repeat('b', 64),
            'mime_type'       => 'text/plain',
        ], $context),
        422,
        40001,
        '回调校验和不一致拒绝 422/40001',
        ['checksum_sha256']
    );
    $badSizeSig = $localService->signature([
        'filename'     => 'badsize.txt',
        'content_type' => 'text/plain',
        'size_bytes'   => $contentSize,
    ], $context);
    uExpectBiz(
        fn () => $localService->callback([
            'storage_key'     => (string) $badSizeSig['storage_key'],
            'size_bytes'      => $contentSize + 1,
            'checksum_sha256' => $contentHash,
            'mime_type'       => 'text/plain',
        ], $context),
        422,
        40001,
        '回调大小与签名不一致拒绝 422/40001',
        ['size_bytes']
    );
    $badMimeSig = $localService->signature([
        'filename'     => 'badmime.txt',
        'content_type' => 'text/plain',
        'size_bytes'   => $contentSize,
    ], $context);
    uExpectBiz(
        fn () => $localService->callback([
            'storage_key'     => (string) $badMimeSig['storage_key'],
            'size_bytes'      => $contentSize,
            'checksum_sha256' => $contentHash,
            'mime_type'       => 'image/png',
        ], $context),
        422,
        40001,
        '回调 MIME 与扩展名不一致拒绝 422/40001',
        ['mime_type']
    );
    uExpectBiz(
        fn () => $localService->callback([
            'storage_key'     => 'uploads/20261216/' . str_repeat('d', 32) . '.txt',
            'size_bytes'      => $contentSize,
            'checksum_sha256' => $contentHash,
        ], $context),
        422,
        40002,
        '回调未签名 storage_key 拒绝 422/40002',
        ['storage_key']
    );
    $expireService = new UploadService(array_merge($localConfig, ['sign_expire_seconds' => 0]));
    $expireSig = $expireService->signature([
        'filename'     => 'expired.txt',
        'content_type' => 'text/plain',
        'size_bytes'   => 5,
    ], $context);
    uExpectBiz(
        fn () => $expireService->callback([
            'storage_key'     => (string) $expireSig['storage_key'],
            'size_bytes'      => 5,
            'checksum_sha256' => hash('sha256', '12345'),
        ], $context),
        422,
        40001,
        '签名过期后回调拒绝 422/40001',
        ['storage_key']
    );

    // 5. SHA-256 去重（命中已有 ready 资产 / 已有回调）
    $resourceService = new ResourceService(
        linkWhitelist: new LinkWhitelist(['example.com']),
        uploadService: $localService
    );
    $dedupContent = 'dedup-content-' . $suffix;
    $dedupHash = hash('sha256', $dedupContent);
    // P1 修复：资产需先完成上传回调才可落库
    $dedupSeedSig = $localService->signature([
        'filename'        => 'dedup-seed.txt',
        'content_type'    => 'text/plain',
        'size_bytes'      => strlen($dedupContent),
        'checksum_sha256' => $dedupHash,
    ], $context);
    $dedupSeedKey = (string) $dedupSeedSig['storage_key'];
    $localService->localUpload($dedupSeedKey, $dedupContent, $context);
    $localService->callback([
        'storage_key'     => $dedupSeedKey,
        'size_bytes'      => strlen($dedupContent),
        'checksum_sha256' => $dedupHash,
        'mime_type'       => 'text/plain',
    ], $context);
    $dedupResource = $resourceService->create([
        'type'         => 'document',
        'title'        => "去重资源-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
        'assets'       => [[
            'role'            => 'main',
            'storage_key'     => $dedupSeedKey,
            'format'          => 'txt',
            'size_bytes'      => strlen($dedupContent),
            'checksum_sha256' => $dedupHash,
        ]],
    ], $context);
    $dedupResourceId = (int) $dedupResource['resource_id'];
    $resourceIds[] = $dedupResourceId;
    $dedupSig = $localService->signature([
        'filename'     => 'dedup.txt',
        'content_type' => 'text/plain',
        'size_bytes'   => strlen($dedupContent),
    ], $context);
    $localService->localUpload((string) $dedupSig['storage_key'], $dedupContent, $context);
    $dedupCb = $localService->callback([
        'storage_key'     => (string) $dedupSig['storage_key'],
        'size_bytes'      => strlen($dedupContent),
        'checksum_sha256' => $dedupHash,
        'mime_type'       => 'text/plain',
    ], $context);
    uAssert(($dedupCb['dedup_hit'] ?? false) === true, '回调命中已有 ready 资产 checksum 时 dedup_hit=true');

    $dedupSig2 = $localService->signature([
        'filename'     => 'dedup2.txt',
        'content_type' => 'text/plain',
        'size_bytes'   => strlen($dedupContent),
    ], $context);
    $localService->localUpload((string) $dedupSig2['storage_key'], $dedupContent, $context);
    $dedupCb2 = $localService->callback([
        'storage_key'     => (string) $dedupSig2['storage_key'],
        'size_bytes'      => strlen($dedupContent),
        'checksum_sha256' => $dedupHash,
        'mime_type'       => 'text/plain',
    ], $context);
    uAssert(($dedupCb2['dedup_hit'] ?? false) === true, '相同 SHA-256 不同 key 回调也命中 dedup_hit=true');

    // 6. resource_asset 关联、created_by 与 0.2.1 hosted/link_only 规则
    $makeVerified = function (string $filename, string $mime, string $content) use ($localService, $context): array {
        $size = strlen($content);
        $hash = hash('sha256', $content);
        $sig = $localService->signature([
            'filename'        => $filename,
            'content_type'    => $mime,
            'size_bytes'      => $size,
            'checksum_sha256' => $hash,
        ], $context);
        $key = (string) $sig['storage_key'];
        $localService->localUpload($key, $content, $context);
        $localService->callback([
            'storage_key'     => $key,
            'size_bytes'      => $size,
            'checksum_sha256' => $hash,
            'mime_type'       => $mime,
        ], $context);

        return ['key' => $key, 'size' => $size, 'hash' => $hash];
    };
    $mainUpload = $makeVerified('main.pdf', 'application/pdf', 'upload-unit-main-' . $suffix);
    $previewUpload = $makeVerified('preview.pdf', 'application/pdf', 'upload-unit-preview-' . $suffix);
    $created = $resourceService->create([
        'type'         => 'document',
        'title'        => "资产资源-{$suffix}",
        'storage_kind' => 'hosted',
        'storage_key'  => $mainUpload['key'],
        'size_bytes'   => $mainUpload['size'],
        'access_mode'  => 'free',
        'assets'       => [
            [
                'asset_id'        => 999999,
                'role'            => 'main',
                'storage_key'     => $mainUpload['key'],
                'format'          => 'pdf',
                'size_bytes'      => $mainUpload['size'],
                'checksum_sha256' => $mainUpload['hash'],
            ],
            [
                'role'            => 'preview',
                'kind'            => 'sample',
                'storage_key'     => $previewUpload['key'],
                'storage_provider' => 'local',
                'format'          => 'pdf',
                'size_bytes'      => $previewUpload['size'],
                'checksum_sha256' => $previewUpload['hash'],
            ],
        ],
    ], $context);
    $assetResourceId = (int) $created['resource_id'];
    $resourceIds[] = $assetResourceId;
    uAssert(
        array_key_exists('created_by', $created) && $created['created_by'] === $actorId,
        'Resource.created_by 来自 resource_owner',
        'created_by=' . var_export($created['created_by'] ?? null, true)
    );
    uAssert(
        is_array($created['assets'] ?? null) && count($created['assets']) === 2
        && ($created['assets'][0]['role'] ?? '') === 'main'
        && (int) $created['assets'][0]['asset_id'] !== 999999
        && ($created['assets'][0]['status'] ?? '') === 'ready',
        '创建资源内联 assets 落库并忽略 asset_id 占位'
    );
    $assetRowCount = (int) Db::table('resource_asset')->where('resource_id', $assetResourceId)->count();
    uAssert($assetRowCount === 2, 'resource_asset 与资源关联 2 条', 'count=' . $assetRowCount);

    $packageUpload = $makeVerified('source.zip', 'application/zip', 'upload-unit-package-' . $suffix);
    $updatedAssets = $resourceService->update($assetResourceId, [
        'assets' => [[
            'role'            => 'package',
            'storage_key'     => $packageUpload['key'],
            'format'          => 'zip',
            'size_bytes'      => $packageUpload['size'],
            'checksum_sha256' => $packageUpload['hash'],
        ]],
    ], $context);
    $afterAssetRows = Db::table('resource_asset')->where('resource_id', $assetResourceId)->select()->toArray();
    uAssert(
        count($updatedAssets['assets']) === 1
        && count($afterAssetRows) === 1
        && ($afterAssetRows[0]['storage_key'] ?? '') === $packageUpload['key']
        && ($afterAssetRows[0]['status'] ?? '') === 'ready',
        '更新资源传入 assets 全量替换既有资产'
    );
    $titleOnly = $resourceService->update($assetResourceId, ['title' => "资产资源改-{$suffix}"], $context);
    uAssert(
        count($titleOnly['assets']) === 1
        && (int) Db::table('resource_asset')->where('resource_id', $assetResourceId)->count() === 1,
        '更新资源未传 assets 时保留既有资产'
    );

    $maxAssets = (int) config('upload.max_assets', 20);
    if ($maxAssets <= 0) {
        $maxAssets = 20;
    }
    $tooManyAssets = [];
    for ($i = 0; $i <= $maxAssets; $i++) {
        $tooManyAssets[] = ['role' => 'attachment', 'storage_key' => "res/{$suffix}/too-many-{$i}.txt"];
    }
    uExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'document',
            'title'        => "资产超限-{$suffix}",
            'storage_kind' => 'hosted',
            'access_mode'  => 'free',
            'assets'       => $tooManyAssets,
        ], $context),
        422,
        40001,
        'assets 数量超过上限拒绝 422/40001',
        ['assets']
    );

    $linkOnly = $resourceService->create([
        'type'         => 'link',
        'title'        => "外链-{$suffix}",
        'storage_kind' => 'link_only',
        'storage_key'  => "res/{$suffix}/should-clear.pdf",
        'size_bytes'   => 0,
        'access_mode'  => 'free',
        'extra'        => ['link_url' => 'https://example.com/link'],
    ], $context);
    $resourceIds[] = (int) $linkOnly['resource_id'];
    uAssert(
        ($linkOnly['storage_kind'] ?? '') === 'link_only'
        && ($linkOnly['storage_key'] ?? 'x') === ''
        && ($linkOnly['size_bytes'] ?? -1) === 0,
        'link_only 强制清空 storage_key 且 size_bytes=0'
    );
    uExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'link',
            'title'        => "外链非零-{$suffix}",
            'storage_kind' => 'link_only',
            'size_bytes'   => 8,
            'access_mode'  => 'free',
        ], $context),
        422,
        40001,
        'link_only size_bytes 非 0 拒绝 422/40001',
        ['size_bytes']
    );
    $switched = $resourceService->update($linkOnly['resource_id'], [
        'storage_kind' => 'hosted',
        'storage_key'  => "res/{$suffix}/switched.pdf",
        'size_bytes'   => 10,
    ], $context);
    uAssert(
        ($switched['storage_kind'] ?? '') === 'hosted'
        && ($switched['storage_key'] ?? '') === "res/{$suffix}/switched.pdf"
        && ($switched['size_bytes'] ?? -1) === 10,
        'link_only 切换 hosted 成功并保留 storage_key/size_bytes'
    );
    uExpectBiz(
        fn () => $resourceService->update($linkOnly['resource_id'], ['storage_kind' => 'link_only'], $context),
        422,
        40001,
        '切换回 link_only 且有效 size_bytes 非 0 未显式传 0 拒绝 422/40001',
        ['size_bytes']
    );
    $backToLink = $resourceService->update($linkOnly['resource_id'], [
        'storage_kind' => 'link_only',
        'size_bytes'   => 0,
    ], $context);
    uAssert(
        ($backToLink['storage_kind'] ?? '') === 'link_only'
        && ($backToLink['storage_key'] ?? 'x') === ''
        && ($backToLink['size_bytes'] ?? -1) === 0,
        '切换回 link_only 传 size_bytes=0 成功并清空 storage_key'
    );

    // confirm 行为与改价权限顺序
    uExpectBiz(
        fn () => $resourceService->update($assetResourceId, ['price_cents' => 100], $context),
        422,
        40001,
        '改价缺少 confirm=true 422/40001',
        ['confirm']
    );
    $noPriceCtx = array_merge($context, ['permissions' => ['resource.view', 'resource.edit']]);
    uExpectBiz(
        fn () => $resourceService->update($assetResourceId, ['price_cents' => 100, 'confirm' => true], $noPriceCtx),
        403,
        40301,
        '改价缺少 resource.price 优先返回 403/40301'
    );
    $priced = $resourceService->update($assetResourceId, ['price_cents' => 100, 'confirm' => true], $context);
    uAssert(($priced['price_cents'] ?? -1) === 100, '带 resource.price 与 confirm=true 改价成功');

    // 审计枚举 category.* / tag.* 对齐（已完成项回归）
    $categoryService = new CategoryService();
    $tagService = new TagService();
    $category = $categoryService->create([
        'name' => "上传测试分类-{$suffix}",
        'slug' => "upload-cat-{$suffix}",
    ], $actorId);
    $categoryIds[] = (int) $category['category_id'];
    $tag = $tagService->create([
        'name' => "上传测试标签-{$suffix}",
        'slug' => "upload-tag-{$suffix}",
    ], $actorId);
    $tagIds[] = (int) $tag['tag_id'];
    $catAudit = Db::table('audit_log')
        ->where('action', 'category.create')
        ->where('object_type', 'resource_category')
        ->where('object_id', (string) $category['category_id'])
        ->find();
    $tagAudit = Db::table('audit_log')
        ->where('action', 'tag.create')
        ->where('object_type', 'resource_tag')
        ->where('object_id', (string) $tag['tag_id'])
        ->find();
    uAssert($catAudit !== null && $tagAudit !== null, '审计 category.*/resource_category 与 tag.*/resource_tag 已对齐');
} catch (Throwable $e) {
    uAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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
    uRemoveDir($localRoot);
}

echo PHP_EOL . "p1a_upload 单元测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
