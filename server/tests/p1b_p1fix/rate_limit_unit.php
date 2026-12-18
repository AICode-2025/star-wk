<?php
declare(strict_types=1);

/**
 * RateLimitService 运行时单元测试（仅需 PHP，注入内存缓存实现，不依赖框架/数据库）。
 * 覆盖：IP+用户计数、阈值放行/超限拒绝、不同 IP/用户隔离、作用域隔离、窗口重置、响应头、禁用开关。
 * 用法：php server/tests/p1b_p1fix/rate_limit_unit.php
 */

require_once dirname(__DIR__, 2) . '/app/service/RateLimitService.php';

use app\service\RateLimitService;

class MemoryRateLimitStore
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

function rAssert(bool $cond, string $name, string $detail = ''): void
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

$config = [
    'enabled'     => true,
    'cache_store' => '',
    'scopes'      => [
        'wechat_login' => ['max' => 2, 'window' => 60],
        'jsapi_prepay' => ['max' => 1, 'window' => 60],
        'order_query'  => ['max' => 3, 'window' => 30],
    ],
];

$store = new MemoryRateLimitStore();
$svc = new RateLimitService($store, $config);

$r1 = $svc->hit('wechat_login', '1.2.3.4', 0);
$r2 = $svc->hit('wechat_login', '1.2.3.4', 0);
$r3 = $svc->hit('wechat_login', '1.2.3.4', 0);

rAssert($r1['allowed'] && $r1['limit'] === 2 && $r1['remaining'] === 1, '第 1 次放行且 remaining=1');
rAssert($r2['allowed'] && $r2['remaining'] === 0, '第 2 次放行且 remaining=0');
rAssert(!$r3['allowed'] && $r3['remaining'] === 0 && $r3['retry_after'] > 0, '第 3 次超限拒绝并给出 retry_after');
rAssert(count($store->data) === 1, '同 IP+用户共享同一计数 key');

$otherIp = $svc->hit('wechat_login', '5.6.7.8', 0);
rAssert($otherIp['allowed'], '不同 IP 计数隔离');

$userA = $svc->hit('jsapi_prepay', '1.2.3.4', 101);
$userA2 = $svc->hit('jsapi_prepay', '1.2.3.4', 101);
$userB = $svc->hit('jsapi_prepay', '1.2.3.4', 102);
rAssert($userA['allowed'] && !$userA2['allowed'], '同 IP 同用户预支付超限 429');
rAssert($userB['allowed'], '同 IP 不同用户计数隔离');
rAssert($svc->hit('order_query', '1.2.3.4', 101)['allowed'], '不同作用域计数隔离');

$headers = $svc->headers($r1);
rAssert(
    ($headers['X-RateLimit-Limit'] ?? '') === '2'
    && ($headers['X-RateLimit-Remaining'] ?? '') === '1'
    && ($headers['X-RateLimit-Reset'] ?? '') === (string) $r1['reset_at'],
    'headers 输出 X-RateLimit-Limit/Remaining/Reset'
);

// 模拟窗口滑出：把已存计数窗口重置时间改为过去
foreach ($store->data as $key => $state) {
    if (is_array($state)) {
        $store->data[$key]['reset_at'] = time() - 1;
    }
}
$afterReset = $svc->hit('wechat_login', '1.2.3.4', 0);
rAssert($afterReset['allowed'] && $afterReset['remaining'] === 1, '窗口过期后计数重置并重新放行');

$disabled = new RateLimitService($store, ['enabled' => false, 'scopes' => $config['scopes']]);
rAssert(!$disabled->isEnabled(), 'enabled=false 时 isEnabled 返回 false');

echo PHP_EOL . "rate_limit_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
