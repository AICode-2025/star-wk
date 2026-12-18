<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 第三批：本地 mock 下载令牌签名单元测试（不依赖数据库）
 * 覆盖：LocalStorage::url 短时签名、token 不含明文 storage_key、校验、篡改、过期、错误密钥、非本地服务拒绝 403/40304。
 * 用法：cd server && php tests/p1fix2b/download_local_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\DownloadService;
use app\storage\LocalStorage;

$passed = 0;
$failed = 0;

function dlAssert(bool $cond, string $name, string $detail = ''): void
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

function dlExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        dlAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        dlAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        dlAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$root = dirname(__DIR__, 2) . '/storage/uploads/_test_p1fix2b_dl_' . $suffix;
$key = 'p1fix2b_upload_' . $suffix . '.txt';

try {
    $storage = new LocalStorage($root, '/storage/local', 'unit-secret-' . $suffix);
    $storage->put($key, 'hello-download-' . $suffix);

    $url = $storage->url($key, 120);
    dlAssert(str_starts_with($url, '/api/downloads/local?token='), 'LocalStorage::url 返回本地 mock 签名下载地址', $url);
    dlAssert(!str_contains($url, $key) && !str_contains($url, 'storage/app/local'), '下载 URL 不明文暴露 storage_key/path');

    $query = [];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $token = (string) ($query['token'] ?? '');
    $payload = $storage->validateToken($token);
    dlAssert(is_array($payload) && ($payload['key'] ?? '') === $key, '合法 token 校验通过并解析 key');
    dlAssert(is_array($payload) && ($payload['expires_in'] ?? 0) > 0 && ($payload['expires_in'] ?? 0) <= 120, 'token expires_in 在签发 TTL 内');

    dlAssert($storage->validateToken($token . 'x') === null, '篡改 token 校验失败');
    dlAssert($storage->validateToken('') === null, '空 token 校验失败');
    dlAssert((new LocalStorage($root, '/storage/local', 'other-secret'))->validateToken($token) === null, '不同密钥签发 token 校验失败');

    $ref = new ReflectionMethod(LocalStorage::class, 'encodeToken');
    $ref->setAccessible(true);
    $expiredToken = (string) $ref->invoke($storage, $key, time() - 5);
    dlAssert($storage->validateToken($expiredToken) === null, '过期 token 校验失败');

    $ttl = (int) config('download.ttl', 300);
    dlAssert($ttl >= 60 && $ttl <= 900, '下载 TTL 配置收敛在 60–900 秒', "ttl={$ttl}");

    $service = new DownloadService();
    dlExpectBiz(fn () => $service->localDownload('invalid-token'), 403, 40304, '本地下载非法 token 返回 403/40304');
    dlExpectBiz(fn () => $service->localDownload($expiredToken), 403, 40304, '本地下载过期 token 返回 403/40304');
} catch (Throwable $e) {
    dlAssert(false, '前置异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    if (is_dir($root)) {
        foreach (scandir($root) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $root . '/' . $item;
            if (is_dir($path)) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($root);
    }
}

echo PHP_EOL . "p1fix2b 本地下载单元测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
