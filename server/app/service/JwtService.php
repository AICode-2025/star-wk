<?php
declare(strict_types=1);

namespace app\service;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;

class JwtService
{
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

    public function issue(int $userId, array $claims = [], ?int $ttl = null): string
    {
        $now = time();
        $ttl = $ttl ?? $this->ttl;

        $payload = array_merge($claims, [
            'iss' => $this->issuer,
            'sub' => (string) $userId,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(16)),
        ]);

        return JWT::encode($payload, $this->secret, $this->alg);
    }

    public function verify(string $token): object
    {
        return JWT::decode($token, new Key($this->secret, $this->alg));
    }
}
