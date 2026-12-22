<?php
declare(strict_types=1);

namespace app\service;

use app\support\AdminSeedData;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;

class JwtService
{
    public const ROLE_USER = 'user';
    public const ROLE_OPERATOR = 'operator';
    public const ROLE_SUPER_ADMIN = 'super_admin';

    /** 允许写入 token 的角色声明枚举（只带角色，不带 permissions 数组）。 */
    private const ALLOWED_ROLES = [
        self::ROLE_USER,
        self::ROLE_OPERATOR,
        self::ROLE_SUPER_ADMIN,
        'admin',
        'sales',
        'finance',
    ];

    private string $secret;
    private string $alg;
    private int $ttl;
    private string $issuer;

    public function __construct(
        ?string $secret = null,
        ?string $alg = null,
        ?int $ttl = null,
        ?string $issuer = null
    ) {
        $this->secret = $secret ?? (string) config('jwt.secret');
        if (strlen($this->secret) < 32) {
            throw new InvalidArgumentException('JWT_SECRET 未配置或长度不足 32 字节');
        }
        $this->alg = $alg ?? (string) config('jwt.alg', 'HS256');
        $this->ttl = $ttl ?? (int) config('jwt.ttl', 2592000);
        $this->issuer = $issuer ?? (string) config('jwt.issuer', 'xcwk');
    }

    public function issue(int $userId, array $claims = [], ?int $ttl = null, string $role = self::ROLE_USER): string
    {
        $now = time();
        $ttl = $ttl ?? $this->ttl;
        if (!in_array($role, self::ALLOWED_ROLES, true)) {
            $role = self::ROLE_USER;
        }

        $payload = array_merge($claims, [
            'iss' => $this->issuer,
            'sub' => (string) $userId,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(16)),
            'role' => $role,
        ]);
        // 权限不写入 token：避免体积膨胀与逐请求解析成本，权限仍由服务端按契约校验
        unset($payload['permissions']);

        return JWT::encode($payload, $this->secret, $this->alg);
    }

    /**
     * 为管理端账号签发带角色声明的 token（C 端用户登录仍走 issue() 默认 role=user）。
     */
    public function issueForAdmin(int $adminId, ?int $ttl = null): string
    {
        return $this->issue($adminId, [], $ttl, $this->resolveAdminRole($adminId));
    }

    /**
     * 由 RBAC 解析管理端角色：admin_user -> user_role -> role（仅 status=1 的角色）。
     * 内置「超管」角色或具备仅超管权限 setting.payment 的角色 → super_admin；
     * 其它已启用角色（如内置「运营」）→ operator；账号不存在/禁用/无启用角色 → user。
     */
    public function resolveAdminRole(int $adminId): string
    {
        $auth = (new RbacService())->getAdminAuth($adminId);
        if ($auth === null || (string) ($auth['admin']['status'] ?? '') !== 'active') {
            return self::ROLE_USER;
        }
        $activeRoleIds = array_map('intval', $auth['active_role_ids'] ?? []);
        if ($activeRoleIds === []) {
            return self::ROLE_USER;
        }
        foreach (($auth['admin']['roles'] ?? []) as $role) {
            if (!in_array((int) ($role['role_id'] ?? 0), $activeRoleIds, true)) {
                continue;
            }
            if ((string) ($role['name'] ?? '') === AdminSeedData::ROLE_SUPER) {
                return self::ROLE_SUPER_ADMIN;
            }
            if (in_array('setting.payment', (array) ($role['permissions'] ?? []), true)) {
                return self::ROLE_SUPER_ADMIN;
            }
        }

        return self::ROLE_OPERATOR;
    }

    public function verify(string $token): object
    {
        return JWT::decode($token, new Key($this->secret, $this->alg));
    }
}
