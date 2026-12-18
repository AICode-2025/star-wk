<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use think\facade\Db;
use think\facade\Log;

class AuthService
{
    // 用于账号不存在时执行一次 password_verify，降低时序差异
    private const DUMMY_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    /**
     * @return array{token: string, csrf_token: string, expires_at: string, admin: array}
     */
    public function login(string $username, string $password, string $ip = '', string $userAgent = ''): array
    {
        $username = trim($username);
        if ($username === '' || $password === '') {
            throw new BusinessException(400, 40001, '用户名和密码不能为空');
        }
        $normalizedUsername = mb_strtolower(mb_substr($username, 0, 64));
        $now = date('Y-m-d H:i:s');
        $window = max(60, (int) config('admin.login_fail_window', 900));
        $maxFailures = max(1, (int) config('admin.login_max_failures', 5));
        $windowStart = date('Y-m-d H:i:s', time() - $window);

        if ($this->recentFailures($normalizedUsername, $windowStart) >= $maxFailures) {
            $this->audit()->write(
                0,
                'auth.login_locked',
                'admin_user',
                '',
                null,
                ['username' => $username, 'ip' => $ip]
            );

            throw new BusinessException(429, 42901, '登录失败次数过多，请稍后再试');
        }

        $admin = Db::table('admin_user')->where('username', $username)->find();
        $hash = $admin !== null ? (string) $admin['password_hash'] : self::DUMMY_HASH;
        $passwordOk = password_verify($password, $hash);
        $active = $admin !== null && (int) $admin['status'] === 1;

        if (!$passwordOk || !$active) {
            Db::table('admin_login_attempt')->insert([
                'username'   => $normalizedUsername,
                'ip'         => mb_substr($ip, 0, 45),
                'success'    => 0,
                'created_at' => $now,
            ]);
            $this->audit()->write(
                $admin !== null ? (int) $admin['admin_id'] : 0,
                'auth.login_failed',
                'admin_user',
                $admin !== null ? (string) $admin['admin_id'] : '',
                null,
                ['username' => $username, 'ip' => $ip, 'reason' => 'invalid_credentials']
            );
            Log::warning(sprintf('admin login failed username=%s ip=%s', $username, $ip));

            throw new BusinessException(401, 40101, '账号或密码错误');
        }

        Db::table('admin_login_attempt')->insert([
            'username'   => $normalizedUsername,
            'ip'         => mb_substr($ip, 0, 45),
            'success'    => 1,
            'created_at' => $now,
        ]);

        $adminId = (int) $admin['admin_id'];
        $this->touchLastLogin($adminId, $now);

        // 清理已过期 Session（不做物理删除 admin_user/审计）
        Db::table('admin_session')->where('expires_at', '<', $now)->delete();

        $token = bin2hex(random_bytes(32));
        $csrfToken = bin2hex(random_bytes(32));
        $ttl = max(60, (int) config('admin.session_ttl', 7200));
        $expiresAt = date('Y-m-d H:i:s', time() + $ttl);

        Db::table('admin_session')->insert([
            'session_id'   => hash('sha256', $token),
            'admin_id'     => $adminId,
            'csrf_token'   => $csrfToken,
            'ip'           => mb_substr($ip, 0, 45),
            'user_agent'   => mb_substr($userAgent, 0, 512),
            'expires_at'   => $expiresAt,
            'created_at'   => $now,
            'last_seen_at' => $now,
        ]);

        $auth = (new RbacService())->getAdminAuth($adminId);
        if ($auth === null) {
            throw new BusinessException(401, 40101, '账号不可用');
        }

        $this->audit()->write($adminId, 'auth.login', 'admin_user', (string) $adminId, null, [
            'username'           => (string) $admin['username'],
            'ip'                 => $ip,
            'session_expires_at' => $expiresAt,
        ]);

        return [
            'token'      => $token,
            'csrf_token' => $csrfToken,
            'expires_at' => $expiresAt,
            'admin'      => $auth['admin'],
        ];
    }

    public function authenticate(string $token, string $ip = '', string $userAgent = ''): array
    {
        if ($token === '' || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            throw new BusinessException(401, 40101, '未登录');
        }
        $sessionHash = hash('sha256', $token);
        $session = Db::table('admin_session')->where('session_id', $sessionHash)->find();
        if ($session === null) {
            throw new BusinessException(401, 40101, '未登录');
        }
        if (strtotime((string) $session['expires_at']) <= time()) {
            throw new BusinessException(401, 40102, 'Session 已过期，请重新登录');
        }

        $adminId = (int) $session['admin_id'];
        $admin = Db::table('admin_user')->where('admin_id', $adminId)->find();
        if ($admin === null || (int) $admin['status'] !== 1) {
            throw new BusinessException(401, 40101, '账号不可用或未登录');
        }

        $auth = (new RbacService())->getAdminAuth($adminId);
        if ($auth === null) {
            throw new BusinessException(401, 40101, '未登录');
        }

        return array_merge($auth, [
            'session_hash' => $sessionHash,
            'csrf_token'   => (string) $session['csrf_token'],
            'expires_at'   => (string) $session['expires_at'],
        ]);
    }

    public function logout(string $sessionHash, int $adminId): void
    {
        Db::table('admin_session')->where('session_id', $sessionHash)->delete();
        $this->audit()->write($adminId, 'auth.logout', 'admin_user', (string) $adminId, null, [
            'session_invalidated' => true,
        ]);
    }

    private function recentFailures(string $normalizedUsername, string $windowStart): int
    {
        $lastSuccess = Db::table('admin_login_attempt')
            ->where('username', $normalizedUsername)
            ->where('success', 1)
            ->order('attempt_id', 'desc')
            ->value('attempt_id');
        $lastSuccessId = $lastSuccess !== null ? (int) $lastSuccess : 0;

        $query = Db::table('admin_login_attempt')
            ->where('username', $normalizedUsername)
            ->where('success', 0)
            ->where('created_at', '>=', $windowStart);
        if ($lastSuccessId > 0) {
            $query->where('attempt_id', '>', $lastSuccessId);
        }

        return (int) $query->count();
    }

    private function touchLastLogin(int $adminId, string $now): void
    {
        $profile = Db::table('admin_profile')->where('admin_id', $adminId)->find();
        if ($profile === null) {
            Db::table('admin_profile')->insert([
                'admin_id'      => $adminId,
                'display_name'  => '',
                'last_login_at' => $now,
                'updated_at'    => $now,
            ]);
        } else {
            Db::table('admin_profile')->where('admin_id', $adminId)->update([
                'last_login_at' => $now,
                'updated_at'    => $now,
            ]);
        }
    }

    private function audit(): AuditService
    {
        return new AuditService();
    }
}
