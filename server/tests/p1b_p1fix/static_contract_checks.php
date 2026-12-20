<?php
declare(strict_types=1);

/**
 * 阶段 1B · P1 后端修复静态契约核对（无需 PHP 框架/数据库）。
 * 覆盖 P1-1 查单路由、P1-3 AES-256-GCM SecretStore、P1-4 会员通配判定、P1-5 C 端限流。
 * 用法：php server/tests/p1b_p1fix/static_contract_checks.php
 */

$serverDir = dirname(__DIR__, 2);
$repoDir = dirname($serverDir, 1);
$passed = 0;
$failed = 0;

function p1fAssert(bool $cond, string $name, string $detail = ''): void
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

function p1fRead(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

function p1fHasAll(string $src, array $needles): bool
{
    foreach ($needles as $needle) {
        if (!str_contains($src, $needle)) {
            return false;
        }
    }

    return true;
}

foreach ([
    '/app/api/controller/Order.php',
    '/app/service/OrderService.php',
    '/app/service/RateLimitService.php',
    '/app/middleware/ApiRateLimit.php',
    '/config/rate_limit.php',
    '/app/payment/LocalSecretStore.php',
    '/app/service/EntitlementService.php',
    '/app/service/PaymentService.php',
    '/tests/p1b_p1fix/secret_store_unit.php',
    '/tests/p1b_p1fix/rate_limit_unit.php',
] as $file) {
    p1fAssert(is_file($serverDir . $file), "存在文件 {$file}");
}

$route = p1fRead($serverDir . '/route/app.php');
$orderCtrl = p1fRead($serverDir . '/app/api/controller/Order.php');
$orderSvc = p1fRead($serverDir . '/app/service/OrderService.php');
$paySvc = p1fRead($serverDir . '/app/service/PaymentService.php');
$entSvc = p1fRead($serverDir . '/app/service/EntitlementService.php');
$rateSvc = p1fRead($serverDir . '/app/service/RateLimitService.php');
$rateMw = p1fRead($serverDir . '/app/middleware/ApiRateLimit.php');
$rateCfg = p1fRead($serverDir . '/config/rate_limit.php');
$secret = p1fRead($serverDir . '/app/payment/LocalSecretStore.php');
$factory = p1fRead($serverDir . '/app/payment/SecretStoreFactory.php');
$env = p1fRead($serverDir . '/.env.example');
$openapi = p1fRead($repoDir . '/openapi.yaml');

p1fAssert(
    str_contains($route, "Route::post('api/orders/<order_id>/query', '\\app\\api\\controller\\Order@query')")
    && str_contains($route, "Route::get('api/orders/<order_id>/status'")
    && !str_contains($route, 'api/orders/<order_id>/jsapi'),
    'P1-1 路由：补齐 query、保留 status、移除契约外 jsapi 别名'
);
p1fAssert(
    p1fHasAll($orderCtrl, ['public function query(Request $request): Response', 'queryForUser((int) $context[\'user_id\'], $orderId)'])
    && p1fHasAll($orderSvc, [
        'public function queryForUser(int $userId, int $orderId): array',
        '(new PaymentService())->syncOrderOnQuery($orderId)',
        "'order'                => \$this->formatDetail(\$row)",
        "'provider_trade_state' => \$tradeState",
        "'synced_at'            => date('c')",
    ]),
    'P1-1 控制器/服务复用主动查单并返回 OrderSyncData 结构'
);
p1fAssert(
    str_contains($openapi, '/orders/{order_id}/query:') && str_contains($openapi, 'operationId: queryOrder'),
    'P1-1 openapi 契约存在 queryOrder（只读核对）'
);

p1fAssert(
    p1fHasAll($rateCfg, [
        'RATE_LIMIT_LOGIN_MAX', 'RATE_LIMIT_LOGIN_WINDOW',
        'RATE_LIMIT_PREPAY_MAX', 'RATE_LIMIT_PREPAY_WINDOW',
        'RATE_LIMIT_QUERY_MAX', 'RATE_LIMIT_QUERY_WINDOW',
        "'wechat_login'", "'jsapi_prepay'", "'order_query'",
    ]) && p1fHasAll($env, ['RATE_LIMIT_LOGIN_MAX=', 'RATE_LIMIT_PREPAY_MAX=', 'RATE_LIMIT_QUERY_MAX=']),
    'P1-5 三作用域阈值/窗口 env 可配'
);
p1fAssert(
    p1fHasAll($rateSvc, [
        'public function hit(string $scope, string $ip, int $userId): array',
        "hash('sha256', \$normalizedIp . '|' . \$userPart)",
        "'rate_limit:' . \$scope . ':' . \$digest",
        "'X-RateLimit-Limit'", "'X-RateLimit-Remaining'", "'X-RateLimit-Reset'",
    ]),
    'P1-5 RateLimitService 按 IP+用户计数并输出限流头'
);
p1fAssert(
    p1fHasAll($rateMw, [
        "return 'wechat_login';",
        "return 'jsapi_prepay';",
        "preg_match('#^api/orders/\\d+/(query|status)$#', \$path) === 1",
        "return 'order_query';",
        "\$headers['Retry-After'] = (string) \$result['retry_after'];",
        "ApiResponse::error(42901, '请求过于频繁', 429, null, \$headers)",
        "\$response->header(\$headers);",
    ]),
    'P1-5 中间件映射三作用域并返回 429/42901 + Retry-After/X-RateLimit-*'
);
p1fAssert(
    str_contains($route, '->middleware(\\app\\middleware\\ApiRateLimit::class)')
    && substr_count($route, 'ApiRateLimit::class') >= 4,
    'P1-5 登录/预支付/查单/状态路由均挂限流中间件'
);

p1fAssert(
    p1fHasAll($secret, [
        "private const CIPHER = 'aes-256-gcm';",
        'private const NONCE_LEN = 12;',
        'private const TAG_LEN = 16;',
        'SECRET_STORE_KEY',
        'strlen($raw) !== 32',
        'openssl_encrypt(',
        'openssl_decrypt(',
        '$encoded = $nonce . $tag . $ciphertext;',
        'file_put_contents($tmp, $encoded, LOCK_EX)',
        'chmod($tmp, 0600)',
        '密钥存储为未加密旧版文件',
        '密钥存储解密失败（SECRET_STORE_KEY 不匹配或文件损坏）',
    ]),
    'P1-3 LocalSecretStore AES-256-GCM + 32 字节 key + 仅 nonce+tag+ciphertext + 0600 + 旧文件口径'
);
p1fAssert(
    p1fHasAll($factory, ['new LocalSecretStore($dir, $key)', "env('SECRET_STORE_KEY', '')"])
    && str_contains(p1fRead($serverDir . '/config/payment.php'), 'SECRET_STORE_KEY')
    && str_contains($env, 'SECRET_STORE_KEY='),
    'P1-3 SECRET_STORE_KEY 配置/env 贯通至 LocalSecretStore'
);

p1fAssert(
    !str_contains($entSvc, 'hasValidUnlocksAllMembershipOrder')
    && !str_contains($entSvc, 'planUnlocksAll')
    && !str_contains($entSvc, 'getMembershipUnlocksAll')
    && str_contains($entSvc, 'MEMBER-03'),
    'MEMBER-03：EntitlementService 移除会员全域通配/已履约订单现算'
);
p1fAssert(
    str_contains($entSvc, "->whereIn('resource_id', \$ids)")
    && !str_contains($entSvc, '`resource_id` = 0 AND `source_type` = ?')
    && str_contains($entSvc, "return array_values(array_filter(\$ids, static fn (int \$id): bool => isset(\$owned[\$id])));"),
    'MEMBER-03：entitledResourceIds 仅按显式逐资源有效权益判定'
);
p1fAssert(
    !str_contains($paySvc, "insertEntitlement(\$userId, 0, 'membership'")
    && !str_contains($paySvc, 'isForeignKeyError')
    && p1fHasAll($paySvc, [
        'VipPlanDuration',
        'INSERT IGNORE INTO `entitlement`',
        "SELECT ?, `resource_id`, 'membership'",
        "`status` = 'published' AND `access_mode` IN ('membership', 'both')",
    ]),
    'MEMBER-03/P0-10：会员履约单条 INSERT IGNORE SELECT 仅发会员专区权益并按新周期模型计算'
);

echo PHP_EOL . "p1b_p1fix 静态契约核对: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
