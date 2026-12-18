<?php
declare(strict_types=1);

namespace app\storage;

use RuntimeException;

class LocalStorage implements StorageInterface
{
    private string $secret;

    public function __construct(
        private string $root,
        private string $urlPrefix = '/storage/local',
        ?string $secret = null
    ) {
        $this->root = rtrim($this->root, '/\\');
        if ($secret === null || $secret === '') {
            try {
                $secret = (string) config('download.local_secret', '');
            } catch (\Throwable $e) {
                $secret = '';
            }
        }
        $this->secret = ($secret !== '' && $secret !== null)
            ? $secret
            : 'xcwk-local-download-dev-secret';
    }

    public function put(string $key, string $content, array $options = []): array
    {
        $path = $this->path($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("无法创建目录: {$dir}");
        }
        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new RuntimeException("写入失败: {$key}");
        }

        return ['key' => $key, 'size' => strlen($content)];
    }

    public function get(string $key): string
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            throw new RuntimeException("文件不存在: {$key}");
        }

        return (string) file_get_contents($path);
    }

    public function delete(string $key): bool
    {
        $path = $this->path($key);

        return is_file($path) && unlink($path);
    }

    public function exists(string $key): bool
    {
        try {
            return is_file($this->path($key));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 生成短期签名本地下载 URL：不暴露 storage_key 或永久路径。
     */
    public function url(string $key, int $ttl = 300): string
    {
        $ttl = $ttl > 0 ? $ttl : 300;
        $token = $this->encodeToken($key, time() + $ttl);

        return '/api/downloads/local?token=' . rawurlencode($token);
    }

    /**
     * 校验本地 mock 下载令牌；非法、篡改或过期返回 null。
     *
     * @return array{key:string,expires_at:int,expires_in:int}|null
     */
    public function validateToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 4096) {
            return null;
        }
        $payload = $this->decodeToken($token);
        if ($payload === null) {
            return null;
        }
        $key = $payload['key'] ?? '';
        $exp = (int) ($payload['exp'] ?? 0);
        if (!is_string($key) || $key === '' || str_contains($key, '..') || $exp <= time()) {
            return null;
        }
        try {
            $this->path($key);
        } catch (\Throwable $e) {
            return null;
        }

        return [
            'key'        => $key,
            'expires_at' => $exp,
            'expires_in' => $exp - time(),
        ];
    }

    private function encodeToken(string $key, int $exp): string
    {
        $plain = (string) json_encode(['k' => $key, 'e' => $exp], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt(
                $plain,
                'aes-256-gcm',
                hash('sha256', $this->secret, true),
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                '',
                16
            );
            if (is_string($cipher)) {
                return 'e1.' . $this->b64urlEncode($iv . $tag . $cipher);
            }
        }
        $encoded = $this->b64urlEncode($plain);
        $sig = hash_hmac('sha256', $encoded, $this->secret);

        return 'h1.' . $encoded . '.' . $sig;
    }

    /**
     * @return array{key?:mixed,exp?:mixed}|null
     */
    private function decodeToken(string $token): ?array
    {
        if (str_starts_with($token, 'e1.')) {
            $raw = $this->b64urlDecode(substr($token, 3));
            if ($raw === null || strlen($raw) < 29) {
                return null;
            }
            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $cipher = substr($raw, 28);
            if (!function_exists('openssl_decrypt')) {
                return null;
            }
            $plain = openssl_decrypt(
                $cipher,
                'aes-256-gcm',
                hash('sha256', $this->secret, true),
                OPENSSL_RAW_DATA,
                $iv,
                $tag
            );
            if (!is_string($plain)) {
                return null;
            }
            $decoded = json_decode($plain, true);

            return is_array($decoded) ? $decoded : null;
        }
        if (str_starts_with($token, 'h1.')) {
            $rest = substr($token, 3);
            $pos = strrpos($rest, '.');
            if ($pos === false) {
                return null;
            }
            $encoded = substr($rest, 0, $pos);
            $sig = substr($rest, $pos + 1);
            $expected = hash_hmac('sha256', $encoded, $this->secret);
            if (!hash_equals($expected, $sig)) {
                return null;
            }
            $plain = $this->b64urlDecode($encoded);
            if ($plain === null) {
                return null;
            }
            $decoded = json_decode($plain, true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    private function b64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function b64urlDecode(string $data): ?string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }

    private function path(string $key): string
    {
        $key = ltrim(str_replace('\\', '/', $key), '/');
        if ($key === '' || str_contains($key, '..')) {
            throw new RuntimeException('非法存储 key');
        }

        return $this->root . '/' . $key;
    }
}
