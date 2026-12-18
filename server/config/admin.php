<?php
declare(strict_types=1);

return [
    // 管理端会话 Cookie（契约 securitySchemes.sessionCookie 占位名 ADMIN_SESSION）
    'session_cookie' => env('ADMIN_SESSION_COOKIE', 'ADMIN_SESSION'),
    // CSRF Cookie（前端可读，配合请求头 X-CSRF-Token；默认）
    'csrf_cookie'    => env('ADMIN_CSRF_COOKIE', 'csrf_token'),
    'csrf_header'    => 'X-CSRF-Token',
    // Session 绝对有效期（秒）；契约未定，暂定 7200
    'session_ttl'    => (int) env('ADMIN_SESSION_TTL', 7200),
    // 本地开发可设 false；生产（APP_ENV!=local）默认 true
    'cookie_secure'  => filter_var(
        env('ADMIN_COOKIE_SECURE', (string) env('APP_ENV', 'local') !== 'local'),
        FILTER_VALIDATE_BOOLEAN
    ),
    'cookie_samesite' => 'Lax',
    // 登录失败计数/锁定：窗口内连续失败达到阈值后锁定至窗口滑出
    'login_max_failures' => (int) env('ADMIN_LOGIN_MAX_FAILURES', 5),
    'login_fail_window'  => (int) env('ADMIN_LOGIN_FAIL_WINDOW', 900),
];
