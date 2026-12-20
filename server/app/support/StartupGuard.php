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

        if (filter_var(env('PAYMENT_MOCK_ENABLED', false), FILTER_VALIDATE_BOOL)) {
            throw new \RuntimeException('生产环境禁止开启 PAYMENT_MOCK_ENABLED=true，请关闭后重启');
        }
        if (filter_var(env('WECHAT_MINI_MOCK', false), FILTER_VALIDATE_BOOL)) {
            throw new \RuntimeException('生产环境禁止开启 WECHAT_MINI_MOCK=true，请关闭后重启');
        }
    }
}
