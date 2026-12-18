<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 修复（A-12）外链域名白名单单元测试（不依赖数据库；对齐契约 0.2.2）
 * 覆盖：域名精确/通配匹配、大小写与末尾点归一、端口、仿冒后缀、非 http/https、
 *       缺失/非字符串 URL 422/40001、非法/未命中白名单 422/42203、字段 extra.link_url；
 *       assertExtraAllowed 仅校验 extra.link_url（旧 url/external_url 不再兼容）。
 * 用法：cd server && php tests/p1fix/link_whitelist_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\support\LinkWhitelist;

$passed = 0;
$failed = 0;

function lwAssert(bool $cond, string $name, string $detail = ''): void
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

function lwExpectBiz(callable $fn, int $http, int $code, string $name, array $requiredFields = []): void
{
    try {
        $fn();
        lwAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? []) : [];
        $hasFields = true;
        foreach ($requiredFields as $field) {
            if (!is_array($fields) || !array_key_exists($field, $fields)) {
                $hasFields = false;
            }
        }
        lwAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasFields,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        lwAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

try {
    $whitelist = new LinkWhitelist([' Example.COM ', '*.allowed.test', '', 'http://raw.example.org/path']);

    lwAssert($whitelist->isHostAllowed('example.com'), '精确域名命中白名单');
    lwAssert($whitelist->isHostAllowed('EXAMPLE.COM'), '域名大小写不敏感');
    lwAssert($whitelist->isHostAllowed('sub.allowed.test'), '通配子域名命中白名单');
    lwAssert($whitelist->isHostAllowed('a.b.allowed.test'), '多级子域名命中通配');
    lwAssert(!$whitelist->isHostAllowed('allowed.test'), '通配条目不匹配裸域');
    lwAssert(!$whitelist->isHostAllowed('evil-example.com'), '后缀仿冒域名不命中');
    lwAssert(!$whitelist->isHostAllowed('example.com.evil.com'), '前缀仿冒域名不命中');
    lwAssert($whitelist->isHostAllowed('raw.example.org'), '配置项带 scheme 时归一为 host');
    lwAssert(!$whitelist->isHostAllowed(''), '空 host 不命中');

    lwAssert(
        $whitelist->assertUrlAllowed('https://example.com/a/b?x=1') === 'example.com',
        'assertUrlAllowed 返回归一 host'
    );
    lwAssert(
        $whitelist->assertUrlAllowed('http://Example.com:8443/x') === 'example.com',
        '带端口与大小写 URL 归一 host 后命中'
    );
    lwExpectBiz(
        fn () => $whitelist->assertUrlAllowed('https://sub.allowed.test.x/'),
        422,
        42203,
        '非白名单域名拒绝 422/42203',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertUrlAllowed('https://evil.com/x'),
        422,
        42203,
        '非白名单域名错误字段为 extra.link_url',
        ['extra.link_url']
    );
} catch (Throwable $e) {
    lwAssert(false, '前置异常', get_class($e) . ': ' . $e->getMessage());
}

try {
    $whitelist = new LinkWhitelist(['example.com', '*.allowed.test']);

    lwAssert(
        $whitelist->assertUrlAllowed('https://example.com./x') === 'example.com',
        'URL host 末尾点归一后命中'
    );
    lwExpectBiz(
        fn () => $whitelist->assertUrlAllowed('ftp://example.com/x'),
        422,
        42203,
        '非 http/https 协议拒绝 422/42203',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertUrlAllowed('javascript:alert(1)'),
        422,
        42203,
        'javascript 伪协议拒绝 422/42203',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertUrlAllowed('//example.com/x'),
        422,
        42203,
        '缺协议相对 URL 拒绝 422/42203',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertUrlAllowed('https://example.com@evil.com/x'),
        422,
        42203,
        'userinfo 伪装 host 拒绝 422/42203',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertUrlAllowed(''),
        422,
        40001,
        '空 URL 拒绝 422/40001',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertUrlAllowed(null),
        422,
        40001,
        'null URL 拒绝 422/40001',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertUrlAllowed(123),
        422,
        40001,
        '非字符串 URL 拒绝 422/40001',
        ['extra.link_url']
    );

    lwAssert(
        $whitelist->assertExtraAllowed(['link_url' => 'https://example.com/a']) === 'example.com',
        'assertExtraAllowed 读取 extra.link_url'
    );
    lwAssert(
        $whitelist->assertExtraAllowed([
            'link_url' => 'https://example.com/a',
            'url'      => 'https://evil.com/x',
        ]) === 'example.com',
        'assertExtraAllowed 仅校验 extra.link_url，忽略其他键'
    );
    lwExpectBiz(
        fn () => $whitelist->assertExtraAllowed(['link_url' => 'https://evil.com/a']),
        422,
        42203,
        'extra.link_url 非白名单拒绝 422/42203',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertExtraAllowed(['link_url' => '']),
        422,
        40001,
        'extra.link_url 为空拒绝 422/40001',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertExtraAllowed([]),
        422,
        40001,
        'link_only 缺少 extra.link_url 拒绝 422/40001',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertExtraAllowed(null),
        422,
        40001,
        'extra 为 null 时拒绝 422/40001',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertExtraAllowed(['link_url' => 42]),
        422,
        40001,
        'extra.link_url 非字符串拒绝 422/40001',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertExtraAllowed(['url' => 'https://example.com/a']),
        422,
        40001,
        '旧 extra.url 键不再兼容，缺少 link_url 拒绝 422/40001',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $whitelist->assertExtraAllowed(['external_url' => 'https://evil.com/a']),
        422,
        40001,
        '旧 extra.external_url 键不再兼容，缺少 link_url 拒绝 422/40001',
        ['extra.link_url']
    );

    $empty = new LinkWhitelist([]);
    lwExpectBiz(
        fn () => $empty->assertUrlAllowed('https://example.com/x'),
        422,
        42203,
        '空白名单拒绝所有外链 422/42203',
        ['extra.link_url']
    );
    lwExpectBiz(
        fn () => $empty->assertExtraAllowed(['link_url' => 'https://example.com/x']),
        422,
        42203,
        '空白名单 assertExtraAllowed 拒绝 422/42203',
        ['extra.link_url']
    );
} catch (Throwable $e) {
    lwAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

echo PHP_EOL . "p1fix A-12 外链白名单单元测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
