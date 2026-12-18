<?php
declare(strict_types=1);

/**
 * 缓存 / 限流 / 短期锁（生产启用 Redis 256MB；本地/测试默认 file，不依赖本机 Redis）。
 * - APP_ENV=production 且未显式配置 CACHE_DRIVER 时默认 redis；其它环境默认 file；
 * - 显式 CACHE_DRIVER=redis 但本机无 Redis 时按框架异常显式报错（不静默降级，避免生产误判）；
 * - 本地无 Redis 时保持 CACHE_DRIVER=file（或 RATE_LIMIT_CACHE_STORE=file），缓存/限流/短期锁走文件存储。
 */
$appEnv = strtolower(trim((string) env('APP_ENV', 'local')));
$defaultDriver = trim((string) env('CACHE_DRIVER', ''));
if ($defaultDriver === '') {
    $defaultDriver = $appEnv === 'production' ? 'redis' : 'file';
}
$prefix = trim((string) env('CACHE_PREFIX', 'xcwk_'));
if ($prefix === '') {
    $prefix = 'xcwk_';
}
$redisPrefix = trim((string) env('REDIS_PREFIX', $prefix));
if ($redisPrefix === '') {
    $redisPrefix = $prefix;
}

return [
    'default' => $defaultDriver,
    'stores'  => [
        'file'  => [
            'type'   => 'File',
            'path'   => root_path('runtime/cache/'),
            'prefix' => $prefix,
            'expire' => 0,
        ],
        'redis' => [
            'type'       => 'redis',
            'host'       => env('REDIS_HOST', '127.0.0.1'),
            'port'       => (int) env('REDIS_PORT', 6379),
            'password'   => env('REDIS_PASSWORD', ''),
            'select'     => (int) env('REDIS_DB', 0),
            'timeout'    => (float) env('REDIS_TIMEOUT', 2),
            'persistent' => filter_var(env('REDIS_PERSISTENT', false), FILTER_VALIDATE_BOOLEAN),
            'prefix'     => $redisPrefix,
            'expire'     => 0,
        ],
    ],
    // 短期锁复用同一缓存驱动（Redis 256MB 预算内）；键前缀与默认 TTL 可按需覆盖
    'lock'    => [
        'store'  => trim((string) env('CACHE_LOCK_STORE', '')) ?: $defaultDriver,
        'prefix' => env('CACHE_LOCK_PREFIX', 'lock:'),
        'ttl'    => max(1, (int) env('CACHE_LOCK_TTL', 30)),
    ],
];
