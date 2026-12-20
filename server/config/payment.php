<?php
declare(strict_types=1);

$appEnv = strtolower(trim((string) env('APP_ENV', 'local')));

return [
    // 密钥/证书存储驱动：local（开发期 server/storage/secrets，AES-256-GCM 加密文件 0600）| 生产替换为 Vault 驱动
    'secret_store' => env('SECRET_STORE_DRIVER', 'local'),
    'secret_dir'   => env('SECRET_STORE_DIR', '') !== ''
        ? (string) env('SECRET_STORE_DIR', '')
        : root_path('storage/secrets'),
    // local 驱动主密钥（32 字节；支持 base64: 前缀）
    'secret_store_key' => (string) env('SECRET_STORE_KEY', ''),
    // 启用渠道与场景（兼容：wechat + mp_weixin_jsapi 保留）
    'supported_providers' => ['wechat', 'alipay'],
    'supported_scenes'    => ['mp_weixin_jsapi', 'h5_weixin_jsapi', 'h5_weixin_mweb', 'h5_alipay_wap'],
    // 凭据缺失时是否允许 mock：必须显式开启（仅本地/测试），生产强制 false
    'mock_enabled' => !in_array($appEnv, ['production', 'prod'], true)
        && filter_var(env('PAYMENT_MOCK_ENABLED', false), FILTER_VALIDATE_BOOL),
];
