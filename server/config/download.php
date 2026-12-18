<?php
declare(strict_types=1);

/**
 * 签名下载配置。
 * - ttl：签名有效期秒数，默认 300；允许 60–900，越界按默认(300)/上限(900)收敛；
 * - local_secret：本地 mock 下载令牌签名密钥（仅 local 环境；优先 DOWNLOAD_SIGN_SECRET，其次 APP_KEY）。
 */
$ttl = (int) env('DOWNLOAD_URL_TTL', 300);
if ($ttl <= 0 || $ttl < 60) {
    $ttl = 300;
} elseif ($ttl > 900) {
    $ttl = 900;
}

$secret = (string) env('DOWNLOAD_SIGN_SECRET', '');
if ($secret === '') {
    $secret = (string) env('APP_KEY', '');
}
if ($secret === '') {
    $secret = 'xcwk-local-download-dev-secret';
}

return [
    'ttl'          => $ttl,
    'local_secret' => $secret,
];
