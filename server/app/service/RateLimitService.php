<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Cache;

/**
 * C 端应用级限流（固定窗口）：按「作用域 + IP + 用户」缓存计数。
 * 阈值/窗口来自 config/rate_limit.php（env 可配）；超限由中间件返回 429/42901 与限流响应头。
 * 缓存使用 ThinkPHP Cache（默认 file，可配 redis）；读写非严格原子，单机场景足够，超限后不再递增。
 */
class RateLimitService
{
    private ?object $store;
    /** @var array<string, mixed>|null */
    private ?array $config;

    /**
     * @param object|null $store 可注入缓存实现（需 get/set 方法，便于单元测试）
     * @param array<string, mixed>|null $config 可注入配置（默认读 config('rate_limit')）
     */
    public function __construct(?object $store = null, ?array $config = null)
    {
        $this->store = $store;
        $this->config = $config;
    }

    /**
     * 计数并判定是否放行。
     *
     * @return array{allowed: bool, limit: int, remaining: int, reset_at: int, retry_after: int, scope: string}
     */
    public function hit(string $scope, string $ip, int $userId): array
    {
        $cfg = $this->scopeConfig($scope);
        $limit = max(1, (int) ($cfg['max'] ?? 1));
        $window = max(1, (int) ($cfg['window'] ?? 60));
        $now = time();
        $store = $this->store();
        $key = $this->key($scope, $ip, $userId);

        $state = $store->get($key);
        if (
            !is_array($state)
            || !isset($state['count'], $state['reset_at'])
            || (int) $state['reset_at'] <= $now
        ) {
            $state = ['count' => 0, 'reset_at' => $now + $window];
        }

        $count = (int) $state['count'];
        $resetAt = (int) $state['reset_at'];
        $allowed = $count < $limit;
        if ($allowed) {
            $count++;
            $store->set($key, ['count' => $count, 'reset_at' => $resetAt], max(1, $resetAt - $now));
            $remaining = max(0, $limit - $count);
        } else {
            $remaining = 0;
        }

        return [
            'allowed'     => $allowed,
            'limit'       => $limit,
            'remaining'   => $remaining,
            'reset_at'    => $resetAt,
            'retry_after' => max(1, $resetAt - $now),
            'scope'       => $scope,
        ];
    }

    /**
     * 按自定义主体与阈值/窗口计数（用于按 user_id / device_id 等动态主体限流的场景）。
     *
     * @return array{allowed: bool, limit: int, remaining: int, reset_at: int, retry_after: int, scope: string}
     */
    public function hitSubject(string $scope, string $subject, int $limit, int $window): array
    {
        $limit = max(1, $limit);
        $window = max(1, $window);
        $now = time();
        $store = $this->store();
        $key = 'rate_limit:' . $scope . ':' . hash('sha256', $subject);

        $state = $store->get($key);
        if (
            !is_array($state)
            || !isset($state['count'], $state['reset_at'])
            || (int) $state['reset_at'] <= $now
        ) {
            $state = ['count' => 0, 'reset_at' => $now + $window];
        }

        $count = (int) $state['count'];
        $resetAt = (int) $state['reset_at'];
        $allowed = $count < $limit;
        if ($allowed) {
            $count++;
            $store->set($key, ['count' => $count, 'reset_at' => $resetAt], max(1, $resetAt - $now));
            $remaining = max(0, $limit - $count);
        } else {
            $remaining = 0;
        }

        return [
            'allowed'     => $allowed,
            'limit'       => $limit,
            'remaining'   => $remaining,
            'reset_at'    => $resetAt,
            'retry_after' => max(1, $resetAt - $now),
            'scope'       => $scope,
        ];
    }

    public function isEnabled(): bool
    {
        $cfg = $this->config ?? (array) config('rate_limit', []);

        return (bool) ($cfg['enabled'] ?? true);
    }

    /**
     * @param array{limit: int, remaining: int, reset_at: int} $result
     * @return array<string, string>
     */
    public function headers(array $result): array
    {
        return [
            'X-RateLimit-Limit'     => (string) $result['limit'],
            'X-RateLimit-Remaining' => (string) $result['remaining'],
            'X-RateLimit-Reset'     => (string) $result['reset_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scopeConfig(string $scope): array
    {
        $cfg = $this->config ?? (array) config('rate_limit', []);
        $scopes = $cfg['scopes'] ?? [];
        if (!is_array($scopes)) {
            return [];
        }
        $item = $scopes[$scope] ?? [];

        return is_array($item) ? $item : [];
    }

    private function store(): object
    {
        if ($this->store !== null) {
            return $this->store;
        }
        $cfg = $this->config ?? (array) config('rate_limit', []);
        $name = trim((string) ($cfg['cache_store'] ?? ''));
        if ($name !== '') {
            return Cache::store($name);
        }

        return Cache::store();
    }

    private function key(string $scope, string $ip, int $userId): string
    {
        $normalizedIp = trim($ip) !== '' ? trim($ip) : 'unknown';
        $userPart = $userId > 0 ? 'user:' . $userId : 'guest';
        $digest = hash('sha256', $normalizedIp . '|' . $userPart);

        return 'rate_limit:' . $scope . ':' . $digest;
    }
}
