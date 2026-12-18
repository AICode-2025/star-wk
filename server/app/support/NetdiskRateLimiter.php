<?php
declare(strict_types=1);

namespace app\support;

use think\facade\Cache;

/**
 * 网盘检测平台级限流闸门（复用现有缓存驱动）：
 * - 同一 host 并发上限默认 1（跨进程短期锁）；
 * - 收到 429/403 限流信号后进入平台冷却窗口（默认 1h），冷却期内不再探测。
 */
class NetdiskRateLimiter
{
    private array $config;
    private array $heldSlots = [];

    public function __construct(?array $config = null)
    {
        $this->config = is_array($config) ? $config : [];
    }

    public function isCoolingDown(string $host): bool
    {
        return Cache::store()->get($this->cooldownKey($host)) !== null;
    }

    public function markCooldown(string $host): void
    {
        $ttl = max(60, (int) ($this->config['cooldown_seconds'] ?? 3600));
        Cache::store()->set($this->cooldownKey($host), time(), $ttl);
    }

    public function acquire(string $host): bool
    {
        $max = max(1, (int) ($this->config['max_concurrent_per_host'] ?? 1));
        $ttl = max(5, (int) ($this->config['lock_ttl'] ?? 15));
        $waitMs = max(0, (int) ($this->config['lock_wait_ms'] ?? 2000));
        $deadline = microtime(true) + ($waitMs / 1000);
        while (true) {
            for ($slot = 0; $slot < $max; $slot++) {
                $key = $this->lockKey($host, $slot);
                if (Cache::store()->get($key) === null) {
                    Cache::store()->set($key, time(), $ttl);
                    $this->heldSlots[$host] = $slot;

                    return true;
                }
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(100000);
        }
    }

    public function release(string $host): void
    {
        $slot = $this->heldSlots[$host] ?? 0;
        unset($this->heldSlots[$host]);
        Cache::store()->delete($this->lockKey($host, $slot));
    }

    private function lockKey(string $host, int $slot): string
    {
        return 'netdisk:lock:' . sha1(strtolower(trim($host))) . ':' . $slot;
    }

    private function cooldownKey(string $host): string
    {
        return 'netdisk:cooldown:' . sha1(strtolower(trim($host)));
    }
}
