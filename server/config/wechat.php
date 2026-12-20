<?php
declare(strict_types=1);

/**
 * 微信公众号 H5 网页授权配置（openapi.yaml）。
 * 凭据仅通过 env/Vault 占位，禁止写死真实值；mock 必须显式开启（生产环境强制关闭）。
 */
$stateTtl = (int) env('WECHAT_OAUTH_STATE_TTL', 600);
if ($stateTtl < 60) {
    $stateTtl = 60;
} elseif ($stateTtl > 1800) {
    $stateTtl = 1800;
}

return [
    // 微信小程序登录 mock 开关：必须显式开启 WECHAT_MINI_MOCK=true；生产环境（APP_ENV=production）强制不可用
    'mock_enabled' => filter_var(env('WECHAT_MINI_MOCK', false), FILTER_VALIDATE_BOOL),
    'oauth' => [
        'app_id'        => (string) env('WECHAT_OAUTH_APPID', ''),
        'app_secret'    => (string) env('WECHAT_OAUTH_SECRET', ''),
        'redirect_uri'  => (string) env('WECHAT_OAUTH_REDIRECT_URI', ''),
        'scope'         => 'snsapi_userinfo',
        'state_ttl'     => $stateTtl,
        'mock_enabled'  => filter_var(env('WECHAT_OAUTH_MOCK_ENABLED', false), FILTER_VALIDATE_BOOL),
        'authorize_url' => 'https://open.weixin.qq.com/connect/oauth2/authorize',
        'api_base'      => 'https://api.weixin.qq.com',
    ],
];
