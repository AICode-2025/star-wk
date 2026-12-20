<?php
declare(strict_types=1);

namespace app\support;

use think\Service;

/**
 * 生产启动自检：APP_ENV=production 时拒绝任何 mock 开关开启，发现即抛异常终止启动。
 * 覆盖：PAYMENT_MOCK_ENABLED（支付 mock）、WECHAT_MINI_MOCK（小程序登录 mock）。
 */
class StartupGuard extends Service
{
    public function register(): void
    {
    }

    public function boot(): void
    {
        $appEnv = strtolower(trim((string) env('APP_ENV', 'local')));
        if (!in_array($appEnv, ['production', 'prod'], true)) {
            return;
        }

        if ($this->readBoolEnv('PAYMENT_MOCK_ENABLED')) {
            throw new \RuntimeException('生产环境禁止开启 PAYMENT_MOCK_ENABLED=true，请关闭后重启');
        }
        if ($this->readBoolEnv('WECHAT_MINI_MOCK')) {
            throw new \RuntimeException('生产环境禁止开启 WECHAT_MINI_MOCK=true，请关闭后重启');
        }
    }

    private function readBoolEnv(string $name): bool
    {
        // 先读进程环境变量再回落到 config/.env：ThinkPHP 的 .env 会覆盖进程环境变量，而真实部署靠环境变量注入，必须进程环境变量优先
        $raw = getenv($name);
        if ($raw === false) {
            $raw = env($name, false);
        }
        if (is_bool($raw)) {
            return $raw;
        }
        $value = strtolower(trim((string) $raw));
        if ($value === '') {
            return false;
        }
        return in_array($value, ['1', 'true', 'on', 'yes'], true);
    }
}
