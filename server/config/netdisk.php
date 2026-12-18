<?php
declare(strict_types=1);

/**
 * 网盘公开分享链接失效检测配置（默认值，可按需调整）。
 * - 仅访问公开分享页：不登录、不携带 Cookie、不转存、不抓取私有内容；
 * - 超时沿用外链巡检口径（连接 5s / 总 10s），单次探测仅对瞬时错误重试 1 次；
 * - 同域名并发上限默认 1；平台限流冷却默认 1h；探测间隔 1–3s（含随机抖动）。
 */
$intEnv = static function (string $name, int $default, int $min, int $max): int {
    $raw = env($name, null);
    if ($raw === null || $raw === '') {
        return $default;
    }
    if (!is_numeric($raw)) {
        return $default;
    }
    $value = (int) $raw;

    return max($min, min($max, $value));
};

$ua = trim((string) env('NETDISK_USER_AGENT', 'XingchenWeiku-NetdiskChecker/1.0'));

return [
    'adapter_version'           => (string) env('NETDISK_ADAPTER_VERSION', '1.0'),
    'connect_timeout'           => $intEnv('NETDISK_CONNECT_TIMEOUT', 5, 1, 30),
    'timeout'                   => $intEnv('NETDISK_TIMEOUT', 10, 1, 60),
    'max_body_bytes'            => $intEnv('NETDISK_MAX_BODY_BYTES', 262144, 4096, 2097152),
    'user_agent'                => $ua !== '' ? $ua : 'XingchenWeiku-NetdiskChecker/1.0',
    'max_concurrent_per_host'   => $intEnv('NETDISK_MAX_CONCURRENT_PER_HOST', 1, 1, 4),
    'lock_ttl'                  => $intEnv('NETDISK_LOCK_TTL', 15, 5, 120),
    'lock_wait_ms'              => $intEnv('NETDISK_LOCK_WAIT_MS', 2000, 0, 30000),
    'retry_attempts'            => $intEnv('NETDISK_RETRY_ATTEMPTS', 2, 1, 3),
    'cooldown_seconds'          => $intEnv('NETDISK_COOLDOWN_SECONDS', 3600, 60, 86400),
    'interval_ms'               => $intEnv('NETDISK_INTERVAL_MS', 1000, 0, 10000),
    'jitter_ms'                 => $intEnv('NETDISK_JITTER_MS', 1000, 0, 5000),
    'default_limit'             => 200,
    'max_limit'                 => 500,
    'max_resource_ids'          => 200,
    'detail_item_limit'         => 500,
    'idempotency_ttl'           => 86400,
];
