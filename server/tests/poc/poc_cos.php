<?php
declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/lib.php';

use app\storage\CosStorage;
use app\storage\LocalStorage;
use Qcloud\Cos\Client;

$localRoot = dirname(__DIR__, 2) . '/storage/app/local';
$local = new LocalStorage($localRoot);
$key = 'poc/' . date('YmdHis') . '.txt';
$local->put($key, 'local-storage-poc');
pocAssert($local->exists($key), 'LocalStorage 写入后可查');
pocAssert($local->get($key) === 'local-storage-poc', 'LocalStorage 读取内容一致');
pocAssert(str_starts_with($local->url($key), '/storage/local/'), 'LocalStorage 本地 URL', $local->url($key));
pocAssert($local->delete($key) && !$local->exists($key), 'LocalStorage 删除生效');

pocAssert(class_exists(Client::class), 'COS SDK 类可加载', Client::class);

// .env.example 中 COS_* 为空占位：空值按未设置处理，回落本地签名 mock 值（不连真实桶）
$envOr = static function (string $name, string $default): string {
    $value = env($name, '');
    $value = is_string($value) ? trim($value) : '';
    return $value === '' ? $default : $value;
};

$secretId = $envOr('COS_SECRET_ID', 'placeholder-secret-id');
$cos = new CosStorage([
    'region'     => $envOr('COS_REGION', 'ap-guangzhou'),
    'bucket'     => $envOr('COS_BUCKET', 'examplebucket-1250000000'),
    'secret_id'  => $secretId,
    'secret_key' => $envOr('COS_SECRET_KEY', 'placeholder-secret-key'),
    'cdn_url'    => $envOr('COS_CDN_URL', ''),
]);
pocAssert($cos instanceof \app\storage\StorageInterface, 'CosStorage 实现 StorageInterface');

try {
    $signed = $cos->url('poc/example.txt', 600);
    $decoded = rawurldecode($signed);
    $hasSign = str_contains($signed, 'sign=') && str_contains($decoded, 'q-sign-algorithm=sha1') && str_contains($decoded, 'q-signature=');
    pocAssert($hasSign, 'COS 本地生成签名 URL（不连真实桶）', substr($signed, 0, 80) . '...');
    pocAssert(
        str_contains($decoded, 'q-ak=' . $secretId),
        'COS 签名使用配置凭据（空值回落本地占位）',
        $secretId === 'placeholder-secret-id' ? 'placeholder' : 'env-configured'
    );
} catch (Throwable $e) {
    pocAssert(false, 'COS 本地生成签名 URL（不连真实桶）', get_class($e) . ': ' . $e->getMessage());
}

pocSummary('存储 / COS POC');
