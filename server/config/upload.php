<?php
declare(strict_types=1);

/**
 * 上传配置。
 * 说明：先本地临时后迁 COS，生产凭据未填不硬编码，统一使用 COS_* 环境键；
 * 大小上限、扩展名/MIME 白名单与数量阈值为草案默认值；密钥只从环境变量读取，不落库、不写日志。
 */

$appEnv = strtolower(trim((string) env('APP_ENV', 'local')));
$storageDriver = strtolower(trim((string) env('STORAGE_DRIVER', '')));
if ($storageDriver === '') {
    $storageDriver = $appEnv === 'production' ? 'cos' : 'local';
}
if (!in_array($storageDriver, ['local', 'cos'], true)) {
    $storageDriver = $appEnv === 'production' ? 'cos' : 'local';
}
$defaultProvider = ($storageDriver === 'cos' || $appEnv === 'production') ? 'cos' : 'local';
$localRoot = trim((string) env('UPLOAD_LOCAL_ROOT', ''));
if ($localRoot === '') {
    $localRoot = trim((string) env('STORAGE_LOCAL_ROOT', ''));
}
if ($localRoot === '') {
    $localRoot = root_path('runtime/storage');
}

return [
    'provider'              => env('UPLOAD_PROVIDER', '') ?: $defaultProvider,
    'app_env'               => $appEnv,
    'storage_driver'        => $storageDriver,
    'max_size_bytes'        => (int) env('UPLOAD_MAX_SIZE_BYTES', 52428800),
    'max_assets'            => (int) env('UPLOAD_MAX_ASSETS', 20),
    'sign_expire_seconds'   => (int) env('UPLOAD_SIGN_EXPIRE_SECONDS', 900),
    'cache_ttl'             => (int) env('UPLOAD_CACHE_TTL', 86400),
    'cache_store'           => env('UPLOAD_CACHE_STORE', 'file'),
    // 本地临时存储根目录：默认 server/runtime/storage（非 public，禁止写死 /tmp 或指向 public）
    'local_root'            => $localRoot,
    'cos'                   => [
        'region'     => env('COS_REGION', ''),
        'bucket'     => env('COS_BUCKET', ''),
        'secret_id'  => env('COS_SECRET_ID', ''),
        'secret_key' => env('COS_SECRET_KEY', ''),
        'cdn_url'    => env('COS_CDN_URL', ''),
    ],
    // 扩展名（小写）=> 允许的 MIME 类型（小写）；用于扩展名白名单与 MIME/扩展名一致性强校验
    'allowed_mime'          => [
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xls'  => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'ppt'  => ['application/vnd.ms-powerpoint'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'txt'  => ['text/plain'],
        'md'   => ['text/markdown', 'text/plain'],
        'csv'  => ['text/csv', 'application/vnd.ms-excel'],
        'json' => ['application/json', 'text/json'],
        'xml'  => ['application/xml', 'text/xml'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'bmp'  => ['image/bmp'],
        'svg'  => ['image/svg+xml'],
        'mp3'  => ['audio/mpeg'],
        'wav'  => ['audio/wav', 'audio/x-wav'],
        'm4a'  => ['audio/mp4', 'audio/x-m4a'],
        'mp4'  => ['video/mp4'],
        'mov'  => ['video/quicktime'],
        'webm' => ['video/webm'],
        'avi'  => ['video/x-msvideo'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
        'rar'  => ['application/vnd.rar', 'application/x-rar-compressed'],
        '7z'   => ['application/x-7z-compressed'],
        'tar'  => ['application/x-tar'],
        'gz'   => ['application/gzip', 'application/x-gzip'],
        'apk'  => ['application/vnd.android.package-archive'],
        'epub' => ['application/epub+zip'],
        'mobi' => ['application/x-mobipocket-ebook'],
    ],
];
