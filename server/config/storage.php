<?php
declare(strict_types=1);

/**
 * 存储驱动配置：
 * - local：本地临时存储（开发/联调），根目录默认 server/runtime/storage（非 public，禁止落 public）；
 * - cos：生产对象存储（腾讯云 COS 私有桶 + CDN），凭据只从环境变量读取，不在代码或种子中写死。
 */
$appEnv = strtolower(trim((string) env('APP_ENV', 'local')));
$defaultDriver = $appEnv === 'production' ? 'cos' : 'local';
$driver = strtolower(trim((string) env('STORAGE_DRIVER', $defaultDriver)));
if (!in_array($driver, ['local', 'cos'], true)) {
    $driver = $defaultDriver;
}

$localRoot = trim((string) env('STORAGE_LOCAL_ROOT', ''));
if ($localRoot === '') {
    $localRoot = trim((string) env('UPLOAD_LOCAL_ROOT', ''));
}
if ($localRoot === '') {
    $localRoot = root_path('runtime/storage');
}

return [
    'default' => $driver,
    'local'   => [
        'root'       => $localRoot,
        'url_prefix' => env('LOCAL_STORAGE_URL_PREFIX', '/api/downloads/local'),
    ],
    'cos'     => [
        'region'     => env('COS_REGION', ''),
        'bucket'     => env('COS_BUCKET', ''),
        'secret_id'  => env('COS_SECRET_ID', ''),
        'secret_key' => env('COS_SECRET_KEY', ''),
        'cdn_url'    => env('COS_CDN_URL', ''),
    ],
];
