<?php
declare(strict_types=1);

namespace app\support;

use app\exception\BusinessException;
use app\service\JwtService;
use Firebase\JWT\ExpiredException;
use think\facade\Db;
use think\Request;

/**
 * C 端 JWT 用户上下文：请求头 Authorization: <token>（无 Bearer 前缀，兼容误带）。
 * 无效 token 401/40101；过期 401/40102；用户禁用/不存在 401/40101。
 */
final class UserContext
{
    public static function set(array $context): void
    {
        app()->instance('user_context', $context);
    }

    public static function get(): array
    {
        $app = app();
        if (!$app->has('user_context')) {
            throw new BusinessException(401, 40101, '未登录');
        }
        $context = (array) $app->make('user_context');
        if ($context === []) {
            throw new BusinessException(401, 40101, '未登录');
        }

        return $context;
    }

    /**
     * 可选 JWT：未携带 Authorization 时返回 null（按游客处理）；携带则校验，无效/过期仍抛 401/40101 或 401/40102。
     */
    public static function optional(Request $request): ?array
    {
        $app = app();
        if ($app->has('user_context')) {
            $context = (array) $app->make('user_context');
            if ($context !== []) {
                return $context;
            }
        }

        if (trim((string) $request->header('authorization', '')) === '') {
            return null;
        }

        return self::ensure($request);
    }

    public static function ensure(Request $request): array
    {
        $app = app();
        if ($app->has('user_context')) {
            $context = (array) $app->make('user_context');
            if ($context !== []) {
                return $context;
            }
        }

        $header = trim((string) $request->header('authorization', ''));
        if (stripos($header, 'Bearer ') === 0) {
            $header = trim(substr($header, 7));
        }
        if ($header === '') {
            throw new BusinessException(401, 40101, '未登录');
        }

        try {
            $payload = (new JwtService())->verify($header);
        } catch (ExpiredException $e) {
            throw new BusinessException(401, 40102, '登录已过期，请重新登录');
        } catch (\Throwable $e) {
            throw new BusinessException(401, 40101, '登录状态无效');
        }

        $userId = isset($payload->sub) ? (int) $payload->sub : 0;
        if ($userId <= 0) {
            throw new BusinessException(401, 40101, '登录状态无效');
        }

        $user = Db::table('user')->where('user_id', $userId)->find();
        if ($user === null || (int) $user['status'] !== 1) {
            throw new BusinessException(401, 40101, '账号不可用或未登录');
        }

        $context = [
            'user_id' => $userId,
            'user'    => $user,
            'claims'  => $payload,
        ];
        self::set($context);

        return $context;
    }
}
