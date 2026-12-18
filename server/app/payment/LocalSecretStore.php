<?php
declare(strict_types=1);

namespace app\payment;

/**
 * 开发期本地文件 SecretStore：server/storage/secrets/ 下 0600 文件（目录 0700），已被 .gitignore 忽略。
 * 文件格式：nonce(12) + tag(16) + ciphertext，使用 AES-256-GCM 加密（密钥来自 env SECRET_STORE_KEY，32 字节）；
 * 盘上不落明文 JSON。旧版明文 JSON 文件按 fail-closed 拒绝读取，需通过管理端重新保存支付配置覆盖。
 * 仅用于本地/开发，不得作为生产存储方案（生产替换为 Vault 实现）。
 */
class LocalSecretStore implements SecretStore
{
    private const CIPHER = 'aes-256-gcm';
    private const NONCE_LEN = 12;
    private const TAG_LEN = 16;
    private const AAD = 'xcwk:secret_store:v1';
    private const FIELDS = ['api_v3_key', 'private_key_pem', 'cert_pem', 'alipay_public_key_pem'];

    private string $root;
    private string $key;

    public function __construct(string $root, string $key = '')
    {
        $this->root = rtrim($root, '/');
        if ($key === '' && function_exists('config')) {
            $key = (string) config('payment.secret_store_key', '');
        }
        // 空 key 允许构造（列表/详情不读写密文），实际 put/get 时 fail-closed 报错
        $this->key = $key === '' ? '' : $this->normalizeKey($key);
    }

    public function put(string $ref, array $secrets): void
    {
        $path = $this->pathOf($ref);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('密钥存储目录创建失败');
        }
        @chmod($dir, 0700);

        $payload = [];
        foreach (self::FIELDS as $key) {
            if (array_key_exists($key, $secrets)) {
                $payload[$key] = (string) $secrets[$key];
            }
        }
        $plain = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($plain === false) {
            throw new \RuntimeException('密钥序列化失败');
        }

        $key = $this->requireKey();
        $nonce = random_bytes(self::NONCE_LEN);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plain,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            self::AAD,
            self::TAG_LEN
        );
        if ($ciphertext === false || strlen($tag) !== self::TAG_LEN) {
            throw new \RuntimeException('密钥加密失败');
        }
        // 文件只包含 nonce + tag + ciphertext，无明文元数据
        $encoded = $nonce . $tag . $ciphertext;

        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        $oldUmask = umask(0077);
        try {
            $written = @file_put_contents($tmp, $encoded, LOCK_EX);
            if ($written === false) {
                throw new \RuntimeException('密钥写入失败');
            }
            @chmod($tmp, 0600);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                throw new \RuntimeException('密钥写入失败');
            }
            @chmod($path, 0600);
        } finally {
            umask($oldUmask);
        }
    }

    public function get(string $ref): array
    {
        $path = $this->pathOf($ref);
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('密钥存储读取失败');
        }
        if ($raw === '') {
            return [];
        }
        $trimmed = ltrim($raw);
        if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            throw new \RuntimeException('密钥存储为未加密旧版文件，请重新保存支付配置');
        }
        if (strlen($raw) < self::NONCE_LEN + self::TAG_LEN) {
            throw new \RuntimeException('密钥存储内容损坏');
        }

        $key = $this->requireKey();
        $nonce = substr($raw, 0, self::NONCE_LEN);
        $tag = substr($raw, self::NONCE_LEN, self::TAG_LEN);
        $ciphertext = substr($raw, self::NONCE_LEN + self::TAG_LEN);
        $plain = @openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            self::AAD
        );
        if ($plain === false) {
            throw new \RuntimeException('密钥存储解密失败（SECRET_STORE_KEY 不匹配或文件损坏）');
        }

        $decoded = json_decode($plain, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('密钥存储内容损坏');
        }

        $out = [];
        foreach (self::FIELDS as $key) {
            if (isset($decoded[$key]) && is_string($decoded[$key])) {
                $out[$key] = $decoded[$key];
            }
        }

        return $out;
    }

    public function has(string $ref): bool
    {
        return is_file($this->pathOf($ref));
    }

    public function delete(string $ref): void
    {
        $path = $this->pathOf($ref);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function requireKey(): string
    {
        if ($this->key === '') {
            throw new \RuntimeException('SECRET_STORE_KEY 必须为 32 字节');
        }

        return $this->key;
    }

    private function normalizeKey(string $raw): string
    {
        $raw = trim($raw);
        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);
            if ($decoded === false) {
                throw new \RuntimeException('SECRET_STORE_KEY base64 非法');
            }
            $raw = $decoded;
        }
        if (strlen($raw) !== 32) {
            throw new \RuntimeException('SECRET_STORE_KEY 必须为 32 字节');
        }

        return $raw;
    }

    private function pathOf(string $ref): string
    {
        $normalized = trim($ref);
        if ($normalized === '' || preg_match('#^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*$#', $normalized) !== 1) {
            throw new \RuntimeException('secret_ref 非法');
        }

        return $this->root . '/' . $normalized . '.json';
    }
}
