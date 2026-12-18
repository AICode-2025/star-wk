<?php
declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/lib.php';

use app\service\JwtService;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;

$jwt = new JwtService();

try {
    $token = $jwt->issue(1001, ['app_code' => 'kb', 'platform' => 'mp-weixin']);
    $parts = explode('.', $token);
    pocAssert(count($parts) === 3, 'JWT 签发为三段式', 'len=' . strlen($token));

    $payload = $jwt->verify($token);
    pocAssert((int) $payload->sub === 1001, '校验通过且 sub=1001');
    pocAssert(($payload->app_code ?? null) === 'kb', '自定义 claims 保留', (string) ($payload->app_code ?? ''));
    pocAssert(((int) $payload->exp - (int) $payload->iat) === (int) config('jwt.ttl'), '默认有效期与配置一致', (string) ((int) $payload->exp - (int) $payload->iat) . 's');

    $tampered = substr($token, 0, -3) . 'abc';
    $caught = '';
    try {
        $jwt->verify($tampered);
    } catch (SignatureInvalidException $e) {
        $caught = 'SignatureInvalidException';
    } catch (Throwable $e) {
        $caught = get_class($e);
    }
    pocAssert($caught === 'SignatureInvalidException', '篡改 token 被拒绝', $caught);

    $other = new JwtService('another-secret-at-least-32-bytes-long-xxxx');
    $caught = '';
    try {
        $other->verify($token);
    } catch (SignatureInvalidException $e) {
        $caught = 'SignatureInvalidException';
    } catch (Throwable $e) {
        $caught = get_class($e);
    }
    pocAssert($caught === 'SignatureInvalidException', '错误密钥被拒绝', $caught);

    $expired = $jwt->issue(1001, [], -60);
    $caught = '';
    try {
        $jwt->verify($expired);
    } catch (ExpiredException $e) {
        $caught = 'ExpiredException';
    } catch (Throwable $e) {
        $caught = get_class($e);
    }
    pocAssert($caught === 'ExpiredException', '过期 token 被拒绝', $caught);
} catch (Throwable $e) {
    pocAssert(false, 'JWT POC 异常', get_class($e) . ': ' . $e->getMessage());
}

pocSummary('JWT POC');
