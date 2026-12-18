<?php
declare(strict_types=1);

/**
 * 阶段 2 · p2_external 单元测试（无数据库依赖）
 * 覆盖：签名跳转签名/校验/过期/篡改（403/40305）、不泄露真实外链与提取码；
 *       外链可用性校验失败用例（缺失/非白名单 422/42203、invalid/removed/expired/过期 422/42202）；
 *       外链摘要 ResourceLinkSummary 字段（不含 URL/提取码）。
 * 用法：cd server && php tests/p2external/external_unit.php
 */

require __DIR__ . '/../bootstrap.php';

date_default_timezone_set('Asia/Shanghai');

use app\exception\BusinessException;
use app\service\LinkRedirectService;
use app\support\LinkWhitelist;

$passed = 0;
$failed = 0;

function p2euAssert(bool $cond, string $name, string $detail = ''): void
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

function p2euExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        p2euAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        p2euAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        p2euAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$secret = 'p2-external-unit-secret';
$service = new LinkRedirectService($secret, 120, new LinkWhitelist(['example.com', '*.allowed.test']));

// 1. 签发：返回相对签名地址，不含真实外链/提取码
$issued = $service->issue(123);
p2euAssert(
    isset($issued['url'], $issued['resource_id'], $issued['expires_at'], $issued['expires_in'])
    && $issued['resource_id'] === 123
    && $issued['expires_in'] === 120
    && str_starts_with($issued['url'], '/api/link/123?sig='),
    'issue 返回 SignedLinkRedirect 字段',
    json_encode($issued, JSON_UNESCAPED_UNICODE)
);
p2euAssert(
    !str_contains($issued['url'], 'example.com')
    && !str_contains(json_encode($issued), 'link_url')
    && !str_contains(json_encode($issued), 'link_code'),
    '签名地址不泄露真实外链与提取码'
);
$query = parse_url($issued['url'], PHP_URL_QUERY) ?: '';
parse_str($query, $params);
$sig = (string) ($params['sig'] ?? '');
$exp = (int) ($params['exp'] ?? 0);
p2euAssert(
    $exp > time() && $service->verifySignature(123, $sig, $exp),
    '签名可通过 verifySignature 校验'
);
p2euAssert(
    !$service->verifySignature(124, $sig, $exp) && !$service->verifySignature(123, $sig . 'x', $exp),
    '篡改 resource_id 或 sig 校验失败'
);

// 2. 签名无效/过期失败用例（follow 在查库前先验签）
p2euExpectBiz(
    fn () => $service->follow(123, str_repeat('a', 32), time() + 60, ['channel' => 'h5', 'user_id' => null]),
    403,
    40305,
    '签名伪造返回 403/40305'
);
$expiredSig = $service->sign(123, time() - 10);
p2euExpectBiz(
    fn () => $service->follow(123, $expiredSig, time() - 10, ['channel' => 'h5', 'user_id' => null]),
    403,
    40305,
    '签名过期返回 403/40305'
);
p2euExpectBiz(
    fn () => $service->follow(123, 'short', time() + 60, ['channel' => 'h5', 'user_id' => null]),
    422,
    40001,
    'sig 长度非法返回 422/40001'
);
p2euExpectBiz(
    fn () => $service->follow(123, $sig, 'not-a-number', ['channel' => 'h5', 'user_id' => null]),
    422,
    40001,
    'exp 非整数返回 422/40001'
);

// 3. 外链可用性校验失败用例
$rowWith = static function (array $extra, string $storageKind = 'link_only'): array {
    return [
        'resource_id'  => 123,
        'storage_kind' => $storageKind,
        'status'       => 'published',
        'extra'        => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
};
p2euExpectBiz(
    fn () => $service->validateExternalAvailable($rowWith(['link_code' => 'abcd'])),
    422,
    42203,
    'extra.link_url 缺失返回 422/42203'
);
p2euExpectBiz(
    fn () => $service->validateExternalAvailable($rowWith(['link_url' => 'https://evil.example.net/s/1'])),
    422,
    42203,
    '外链域名不在白名单返回 422/42203'
);
p2euExpectBiz(
    fn () => $service->validateExternalAvailable($rowWith(['link_url' => 'ftp://example.com/s/1'])),
    422,
    42203,
    '非 http/https 外链返回 422/42203'
);
foreach (['invalid', 'removed', 'expired'] as $status) {
    p2euExpectBiz(
        fn () => $service->validateExternalAvailable($rowWith([
            'link_url'    => 'https://example.com/s/1',
            'link_status' => $status,
        ])),
        422,
        42202,
        "link_status={$status} 返回 422/42202"
    );
}
p2euExpectBiz(
    fn () => $service->validateExternalAvailable($rowWith([
        'link_url'        => 'https://example.com/s/1',
        'link_status'     => 'valid',
        'link_expire_at'  => date('c', time() - 60),
    ])),
    422,
    42202,
    '已过 link_expire_at 返回 422/42202'
);
$validUrl = $service->validateExternalAvailable($rowWith([
    'link_url'       => 'https://sub.allowed.test/s/abc?x=1',
    'link_status'    => 'valid',
    'link_expire_at' => date('c', time() + 3600),
]));
p2euAssert($validUrl === 'https://sub.allowed.test/s/abc?x=1', '白名单通配子域名外链可用');

// 4. ResourceLinkSummary：不含 URL/提取码
$summary = LinkRedirectService::linkSummary($rowWith([
    'link_url'       => 'https://example.com/s/secret',
    'link_code'      => 'secret-code',
    'link_status'    => 'valid',
    'link_expire_at' => date('c', time() + 3600),
]), 'h5');
p2euAssert(
    is_array($summary)
    && $summary['available'] === true
    && $summary['status'] === 'valid'
    && $summary['requires_code'] === true
    && $summary['expires_at'] !== null
    && !str_contains(json_encode($summary), 'example.com')
    && !str_contains(json_encode($summary), 'secret-code'),
    'linkSummary 字段正确且不含真实 URL/提取码',
    json_encode($summary, JSON_UNESCAPED_UNICODE)
);
$summaryMp = LinkRedirectService::linkSummary($rowWith([
    'link_url'    => 'https://example.com/s/secret',
    'link_status' => 'valid',
]), 'mp-weixin');
p2euAssert(
    is_array($summaryMp) && $summaryMp['available'] === false,
    '小程序端外链摘要 available=false'
);
p2euAssert(
    LinkRedirectService::linkSummary($rowWith(['link_url' => 'https://example.com/x'], 'hosted'), 'h5') === null,
    'hosted 资源不返回 link 摘要'
);

echo PHP_EOL . "p2external 单元测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
