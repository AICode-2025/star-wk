<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\AuthService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Auth extends BaseController
{
    public function login(Request $request): Response
    {
        $data = $this->jsonBody($request);
        $username = isset($data['username']) && is_string($data['username']) ? $data['username'] : '';
        $password = isset($data['password']) && is_string($data['password']) ? $data['password'] : '';
        $ip = (string) $request->ip();
        $userAgent = (string) $request->header('user-agent', '');

        $result = (new AuthService())->login($username, $password, $ip, $userAgent);
        $explicitExpires = (int) strtotime($result['expires_at']);
        $expires = $explicitExpires > 0 ? $explicitExpires : time() + (int) config('admin.session_ttl', 7200);

        $this->writeCookie(
            (string) config('admin.session_cookie', 'ADMIN_SESSION'),
            $result['token'],
            $expires,
            true
        );
        $this->writeCookie(
            (string) config('admin.csrf_cookie', 'csrf_token'),
            $result['csrf_token'],
            $expires,
            false
        );

        return ApiResponse::success([
            'admin'      => $result['admin'],
            'csrf_token' => $result['csrf_token'],
        ]);
    }

    public function logout(): Response
    {
        $context = AdminContext::get();
        (new AuthService())->logout(
            (string) $context['session_hash'],
            (int) $context['admin']['admin_id']
        );

        $expiredAt = time() - 3600;
        $this->writeCookie((string) config('admin.session_cookie', 'ADMIN_SESSION'), '', $expiredAt, true);
        $this->writeCookie((string) config('admin.csrf_cookie', 'csrf_token'), '', $expiredAt, false);

        return ApiResponse::success(null);
    }

    public function me(): Response
    {
        $context = AdminContext::get();

        return ApiResponse::success($context['admin']);
    }

    private function writeCookie(string $name, string $value, int $expires, bool $httpOnly): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie($name, $value, [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => (bool) config('admin.cookie_secure', false),
            'httponly' => $httpOnly,
            'samesite' => (string) config('admin.cookie_samesite', 'Lax'),
        ]);
    }
}
