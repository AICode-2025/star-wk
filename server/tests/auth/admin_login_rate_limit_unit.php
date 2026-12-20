<?php
declare(strict_types=1);

/**
 * G-4 管理端登录 IP 限流单元测试（RateLimitService + 实际配置；注入内存缓存，不依赖数据库/HTTP）。
 * 覆盖：admin_login 独立作用域且阈值比 api_default 更严；按 IP 计数达到阈值后触发 429 判定；
 *       路由挂 ApiRateLimit 中间件，中间件映射 admin_login 并输出 429/42901。
 * 前置：cd server && composer install（bootstrap 需要 vendor）
 * 用法：cd server && php tests/auth/admin_login_rate_limit_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\service\RateLimitService;

class AdminLoginMemoryStore
{
    /** @var array<string, mixed> */
    public array $data = [];

    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, mixed $value, int $ttl = 0): void
    {
        $this->data[$key] = $value;
    }
}

$passed = 0;
$failed = 0;

function alAssert(bool $cond, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

$config = (array) config('rate_limit', []);
$scopes = $config['scopes'] ?? [];
$adminScope = $scopes['admin_login'] ?? null;
$apiScope = $scopes['api_default'] ?? null;
alAssert(is_array($adminScope) && is_array($apiScope), 'config/rate_limit.php 存在 admin_login 与 api_default 作用域');
alAssert(
    is_array($adminScope) && is_array($apiScope)
    && (int) $adminScope['max'] >= 1
    && (int) $adminScope['window'] >= 1
    && (int) $adminScope['max'] < (int) $apiScope['max'],
    'admin_login 阈值比 api_default 更严',
    is_array($adminScope) && is_array($apiScope)
        ? "admin_login={$adminScope['max']}/{$adminScope['window']}s, api_default={$apiScope['max']}/{$apiScope['window']}s"
        : ''
);

$store = new AdminLoginMemoryStore();
$limiter = new RateLimitService($store, $config);
$max = is_array($adminScope) ? (int) $adminScope['max'] : 1;
$last = null;
for ($i = 1; $i <= $max; $i++) {
    $last = $limiter->hit('admin_login', '203.0.113.9', 0);
}
$blocked = $limiter->hit('admin_login', '203.0.113.9', 0);
alAssert(
    $last !== null && $last['allowed'] === true && $last['remaining'] === 0,
    '阈值内最后一次放行且 remaining=0'
);
alAssert(
    $blocked['allowed'] === false && $blocked['retry_after'] > 0,
    '超过阈值触发 429 拒绝判定并给出 retry_after',
    "limit={$blocked['limit']}, retry_after={$blocked['retry_after']}"
);
alAssert(
    $limiter->hit('admin_login', '203.0.113.10', 0)['allowed'] === true,
    '不同 IP 计数隔离'
);

$route = (string) file_get_contents(dirname(__DIR__, 2) . '/route/app.php');
$middleware = (string) file_get_contents(dirname(__DIR__, 2) . '/app/middleware/ApiRateLimit.php');
$loginPos = strpos($route, "Route::post('adminapi/auth/login'");
$loginBlock = $loginPos === false ? '' : substr($route, $loginPos, 240);
alAssert(
    $loginPos !== false
    && str_contains($loginBlock, '->middleware(\\app\\middleware\\ApiRateLimit::class)'),
    '管理端登录路由挂 ApiRateLimit 中间件'
);
alAssert(
    str_contains($middleware, "if (\$path === 'adminapi/auth/login')")
    && str_contains($middleware, "return 'admin_login';")
    && str_contains($middleware, "ApiResponse::error(42901, '请求过于频繁', 429, null, \$headers)"),
    'ApiRateLimit 映射 admin_login 并返回 429/42901'
);

echo PHP_EOL . "admin_login_rate_limit_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
