<?php
declare(strict_types=1);

return [
    // C 端限流总开关（默认开启；测试/本地可按需关闭）
    'enabled'     => filter_var(env('RATE_LIMIT_ENABLED', 'true'), FILTER_VALIDATE_BOOLEAN),
    // 留空使用默认缓存驱动（生产默认 redis）；本地无 Redis 时可显式填 file
    'cache_store' => trim((string) env('RATE_LIMIT_CACHE_STORE', '')),
    // 按作用域配置阈值（max）与固定窗口（window，秒）；按 IP+用户计数
    'scopes' => [
        'wechat_login' => [
            'max'    => max(1, (int) env('RATE_LIMIT_LOGIN_MAX', 20)),
            'window' => max(1, (int) env('RATE_LIMIT_LOGIN_WINDOW', 60)),
        ],
        'jsapi_prepay' => [
            'max'    => max(1, (int) env('RATE_LIMIT_PREPAY_MAX', 10)),
            'window' => max(1, (int) env('RATE_LIMIT_PREPAY_WINDOW', 60)),
        ],
        'order_query' => [
            'max'    => max(1, (int) env('RATE_LIMIT_QUERY_MAX', 30)),
            'window' => max(1, (int) env('RATE_LIMIT_QUERY_WINDOW', 60)),
        ],
        'h5_oauth' => [
            'max'    => max(1, (int) env('RATE_LIMIT_OAUTH_MAX', 30)),
            'window' => max(1, (int) env('RATE_LIMIT_OAUTH_WINDOW', 60)),
        ],
        // 版权投诉公开入口按 IP 限流（防刷；阈值/窗口待运营/法务确认）
        'copyright_complaint' => [
            'max'    => max(1, (int) env('RATE_LIMIT_COMPLAINT_MAX', 5)),
            'window' => max(1, (int) env('RATE_LIMIT_COMPLAINT_WINDOW', 600)),
        ],
        // C 端提现申请/查询限流（契约 /withdrawals 声明 429/42901，按 IP+用户计数）
        'withdrawal' => [
            'max'    => max(1, (int) env('RATE_LIMIT_WITHDRAW_MAX', 10)),
            'window' => max(1, (int) env('RATE_LIMIT_WITHDRAW_WINDOW', 60)),
        ],
        // 匿名访问归因上报按 IP 限流（默认 60 次/分钟/IP，可配置）
        'attribution_visit' => [
            'max'    => max(1, (int) env('RATE_LIMIT_ATTRIBUTION_VISIT_MAX', 60)),
            'window' => max(1, (int) env('RATE_LIMIT_ATTRIBUTION_VISIT_WINDOW', 60)),
        ],
        // 登录后绑定归因按 IP+用户限流（429/42901）
        'attribution_bind' => [
            'max'    => max(1, (int) env('RATE_LIMIT_ATTRIBUTION_BIND_MAX', 30)),
            'window' => max(1, (int) env('RATE_LIMIT_ATTRIBUTION_BIND_WINDOW', 60)),
        ],
        // 管理端登录按 IP 限流（独立阈值，比 api_default 更严；防暴力破解前置拦截至 429/42901）
        'admin_login' => [
            'max'    => max(1, (int) env('RATE_LIMIT_ADMIN_LOGIN_MAX', 10)),
            'window' => max(1, (int) env('RATE_LIMIT_ADMIN_LOGIN_WINDOW', 60)),
        ],
        // 其余声明 429 的 C 端路由默认兜底作用域（按 IP+用户计数）
        'api_default' => [
            'max'    => max(1, (int) env('RATE_LIMIT_API_MAX', 120)),
            'window' => max(1, (int) env('RATE_LIMIT_API_WINDOW', 60)),
        ],
    ],
];
