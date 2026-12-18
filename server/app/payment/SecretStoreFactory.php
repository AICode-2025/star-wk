<?php
declare(strict_types=1);

namespace app\payment;

final class SecretStoreFactory
{
    public static function make(): SecretStore
    {
        $driver = strtolower(trim((string) config('payment.secret_store', 'local')));
        if ($driver === 'local') {
            $dir = (string) config('payment.secret_dir', '');
            if ($dir === '') {
                $dir = root_path('storage/secrets');
            }

            $key = (string) config('payment.secret_store_key', '');
            if ($key === '') {
                $key = (string) env('SECRET_STORE_KEY', '');
            }

            return new LocalSecretStore($dir, $key);
        }

        // 生产 Vault 驱动通过容器绑定/配置替换，本批不内置外部 Vault SDK
        throw new \RuntimeException('不支持的 SecretStore 驱动: ' . $driver);
    }
}
