<?php
declare(strict_types=1);

/**
 * LocalSecretStore 运行时单元测试（仅需 PHP openssl 扩展，不依赖 PHP 框架/数据库）。
 * 覆盖：32 字节 key 校验、AES-256-GCM 加密/解密、文件仅 nonce+tag+ciphertext、0600/0700 权限、
 *      无明文落盘、错误 key 解密失败、旧版明文 JSON 文件 fail-closed 与覆盖后恢复。
 * 用法：php server/tests/p1b_p1fix/secret_store_unit.php
 */

require_once dirname(__DIR__, 2) . '/app/payment/SecretStore.php';
require_once dirname(__DIR__, 2) . '/app/payment/LocalSecretStore.php';

use app\payment\LocalSecretStore;

$passed = 0;
$failed = 0;

function sAssert(bool $cond, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

function sRemoveDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            sRemoveDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$key = '0123456789abcdef0123456789abcdef';
$otherKey = 'fedcba9876543210fedcba9876543210';
$root = sys_get_temp_dir() . '/xcwk_secret_test_' . bin2hex(random_bytes(4));

try {
    $keyRejected = false;
    try {
        new LocalSecretStore($root, 'too-short');
    } catch (\RuntimeException $e) {
        $keyRejected = true;
    }
    sAssert($keyRejected, '非 32 字节 SECRET_STORE_KEY 拒绝初始化');

    $emptyKeyRejected = false;
    try {
        (new LocalSecretStore($root))->put('payment_config/empty_key', ['api_v3_key' => 'x']);
    } catch (\RuntimeException $e) {
        $emptyKeyRejected = str_contains($e->getMessage(), 'SECRET_STORE_KEY');
    }
    sAssert($emptyKeyRejected, '未配置 SECRET_STORE_KEY 时 put fail-closed 拒绝加密');

    $store = new LocalSecretStore($root, $key);
    $ref = 'payment_config/wechat_mp_weixin_jsapi';
    $secrets = [
        'api_v3_key'      => 'apiv3-secret-value-1234567890abcd',
        'private_key_pem' => "-----BEGIN PRIVATE KEY-----\nTESTONLY\n-----END PRIVATE KEY-----",
        'cert_pem'        => "-----BEGIN CERTIFICATE-----\nTESTONLY\n-----END CERTIFICATE-----",
    ];
    $store->put($ref, $secrets);

    $path = $root . '/payment_config/wechat_mp_weixin_jsapi.json';
    sAssert(is_file($path), 'put 写入密钥文件');
    $raw = (string) file_get_contents($path);
    sAssert(
        !str_contains($raw, 'apiv3-secret-value')
        && !str_contains($raw, 'PRIVATE KEY')
        && !str_contains($raw, 'CERTIFICATE')
        && !str_starts_with(ltrim($raw), '{'),
        '文件无明文 JSON/密钥内容'
    );
    sAssert(strlen($raw) > 28, '文件为 nonce(12)+tag(16)+ciphertext 二进制格式');
    clearstatcache(true, $path);
    sAssert((fileperms($path) & 0777) === 0600, '密钥文件权限 0600', decoct(fileperms($path) & 0777));
    sAssert((fileperms(dirname($path)) & 0777) === 0700, '密钥目录权限 0700', decoct(fileperms(dirname($path)) & 0777));

    $nonce = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ciphertext = substr($raw, 28);
    $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'xcwk:secret_store:v1');
    $decoded = is_string($plain) ? json_decode($plain, true) : null;
    sAssert(
        is_array($decoded) && ($decoded['api_v3_key'] ?? null) === $secrets['api_v3_key'],
        '文件内容仅 nonce+tag+ciphertext 且可用同 key 解出原文'
    );

    $got = (new LocalSecretStore($root, $key))->get($ref);
    sAssert($got === $secrets, 'get 解密返回原始密钥字段');
    sAssert((new LocalSecretStore($root, $key))->has($ref), 'has 命中已存在文件');
    sAssert((new LocalSecretStore($root, $key))->get('payment_config/not-exist') === [], '不存在 ref 返回空数组');

    $wrongKeyRejected = false;
    try {
        (new LocalSecretStore($root, $otherKey))->get($ref);
    } catch (\RuntimeException $e) {
        $wrongKeyRejected = str_contains($e->getMessage(), '解密失败');
    }
    sAssert($wrongKeyRejected, '错误 key 解密失败且不返回明文');

    $legacyRef = 'payment_config/legacy_plain';
    $legacyPath = $root . '/payment_config/legacy_plain.json';
    file_put_contents($legacyPath, json_encode(['api_v3_key' => 'legacy-plain-secret']));
    $legacyRejected = false;
    try {
        (new LocalSecretStore($root, $key))->get($legacyRef);
    } catch (\RuntimeException $e) {
        $legacyRejected = str_contains($e->getMessage(), '未加密旧版文件');
    }
    sAssert($legacyRejected, '旧版明文 JSON 文件 fail-closed 拒绝读取');

    (new LocalSecretStore($root, $key))->put($legacyRef, ['api_v3_key' => 'new-encrypted-secret']);
    $legacyRaw = (string) file_get_contents($legacyPath);
    sAssert(!str_contains($legacyRaw, 'new-encrypted-secret'), 'put 覆盖旧明文文件后无明文落盘');
    sAssert(
        (new LocalSecretStore($root, $key))->get($legacyRef) === ['api_v3_key' => 'new-encrypted-secret'],
        '覆盖旧文件后可正常解密读取'
    );

    file_put_contents($path, 'short');
    $corruptRejected = false;
    try {
        (new LocalSecretStore($root, $key))->get($ref);
    } catch (\RuntimeException $e) {
        $corruptRejected = str_contains($e->getMessage(), '损坏');
    }
    sAssert($corruptRejected, '截断/损坏文件明确报错');

    (new LocalSecretStore($root, $key))->delete($legacyRef);
    sAssert(!file_exists($legacyPath), 'delete 删除密钥文件');
} catch (\Throwable $e) {
    sAssert(false, '未捕获异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    sRemoveDir($root);
}

echo PHP_EOL . "secret_store_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
