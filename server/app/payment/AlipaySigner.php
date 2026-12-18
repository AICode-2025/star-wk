<?php
declare(strict_types=1);

namespace app\payment;

/**
 * 支付宝开放平台 RSA2 签名/验签辅助（公钥模式）。
 * 待签串规则：排除 sign、sign_type 与空值，按 key 升序，k=v 用 & 连接（值不做 URL 编码）。
 */
final class AlipaySigner
{
    /**
     * @param array<string, mixed> $params
     */
    public static function signContent(array $params): string
    {
        $filtered = [];
        foreach ($params as $key => $value) {
            $name = (string) $key;
            if ($name === 'sign' || $name === 'sign_type') {
                continue;
            }
            if ($value === null) {
                continue;
            }
            $text = is_scalar($value) ? (string) $value : '';
            if ($text === '') {
                continue;
            }
            $filtered[$name] = $text;
        }
        ksort($filtered, SORT_STRING);
        $pairs = [];
        foreach ($filtered as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }

        return implode('&', $pairs);
    }

    public static function rsa2Sign(string $content, string $privateKeyPem): string
    {
        $privateKeyPem = trim($privateKeyPem);
        if ($content === '' || $privateKeyPem === '') {
            return '';
        }
        $key = @openssl_pkey_get_private($privateKeyPem);
        if ($key === false) {
            return '';
        }
        $signature = '';
        $ok = @openssl_sign($content, $signature, $key, OPENSSL_ALGO_SHA256);
        if (!$ok) {
            return '';
        }

        return base64_encode($signature);
    }

    public static function rsa2Verify(string $content, string $signatureBase64, string $publicKeyPem): bool
    {
        $signatureBase64 = trim($signatureBase64);
        $publicKeyPem = trim($publicKeyPem);
        if ($content === '' || $signatureBase64 === '' || $publicKeyPem === '') {
            return false;
        }
        $raw = base64_decode($signatureBase64, true);
        if ($raw === false) {
            return false;
        }
        $key = @openssl_pkey_get_public($publicKeyPem);
        if ($key === false) {
            return false;
        }
        $verified = @openssl_verify($content, $raw, $key, OPENSSL_ALGO_SHA256);

        return $verified === 1;
    }
}
