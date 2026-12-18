<?php
declare(strict_types=1);

namespace app\support;

use app\exception\BusinessException;
use app\service\AuthService;
use think\Request;

final class AdminContext
{
    public static function set(array $context): void
    {
        app()->instance('admin_context', $context);
    }

    public static function get(): array
    {
        $app = app();
        if (!$app->has('admin_context')) {
            throw new BusinessException(401, 40101, '未登录');
        }

        return (array) $app->make('admin_context');
    }

    /**
     * 惰性确保当前请求已完成 Session 认证，避免中间件注册顺序影响 CSRF/权限校验。
     */
    public static function ensure(Request $request): array
    {
        $app = app();
        if ($app->has('admin_context')) {
            $context = (array) $app->make('admin_context');
            if ($context !== []) {
                return $context;
            }
        }

        $cookieName = (string) config('admin.session_cookie', 'ADMIN_SESSION');
        $token = (string) $request->cookie($cookieName, '');
        $context = (new AuthService())->authenticate(
            $token,
            (string) $request->ip(),
            (string) $request->header('user-agent', '')
        );
        self::set($context);

        return $context;
    }
}
