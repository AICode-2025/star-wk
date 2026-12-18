<?php
declare(strict_types=1);

/**
 * 外链签名跳转配置（待拍板默认值）。
 * - redirect_ttl：签名有效期秒数，默认 120；范围 60–600，越界收敛到边界；
 * - sign_secret：HMAC 签名密钥，仅来自 LINK_SIGN_SECRET；缺失时 fail-closed（拒绝签发/验签并记错误日志），不提供硬编码回退。
 */
$ttl = (int) env('LINK_REDIRECT_TTL', 120);
if ($ttl < 60) {
    $ttl = 60;
} elseif ($ttl > 600) {
    $ttl = 600;
}

$secret = trim((string) env('LINK_SIGN_SECRET', ''));

return [
    'domain_whitelist' => [],
    'redirect_ttl' => $ttl,
    'sign_secret'  => $secret,
];
