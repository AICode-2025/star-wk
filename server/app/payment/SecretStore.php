<?php
declare(strict_types=1);

namespace app\payment;

/**
 * 支付密钥/证书存储抽象：只写不读；生产可替换为 Vault 实现。
 * 约定：value 只含敏感字段（api_v3_key / private_key_pem / cert_pem / alipay_public_key_pem），不得记录到日志/响应/审计。
 */
interface SecretStore
{
    /**
     * @param array<string, string> $secrets
     */
    public function put(string $ref, array $secrets): void;

    /**
     * @return array<string, string>
     */
    public function get(string $ref): array;

    public function has(string $ref): bool;

    public function delete(string $ref): void;
}
