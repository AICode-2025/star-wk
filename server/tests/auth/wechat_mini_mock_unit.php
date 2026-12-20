<?php
declare(strict_types=1);

/**
 * 微信小程序登录 mock 开关单测（无需数据库）。
 * 覆盖：无凭据 + 生产 → 503 且不返回 mock openid；无凭据 + 非生产且未开 mock → 503；
 *       无凭据 + 非生产且显式 mock → 固定 mock openid。
 * 用法：cd server && php tests/auth/wechat_mini_mock_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\WechatMiniService;

$passed = 0;
$failed = 0;

function wmAssert(bool $cond, string $name, string $detail = ''): void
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

function wmExpect503(callable $fn, string $name): void
{
    try {
        $fn();
        wmAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        wmAssert(
            $e->getHttpStatus() === 503,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        wmAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

// 1. 无凭据 + 生产：即使 mock 配置为 true 也必须 503（生产硬条件）
wmExpect503(
    fn () => (new WechatMiniService('', '', true, 'production'))->code2Session('code'),
    '无凭据 + APP_ENV=production（mock=true）→ 503'
);

// 2. 无凭据 + 生产 + mock 关闭：503
wmExpect503(
    fn () => (new WechatMiniService('', '', false, 'production'))->code2Session('code'),
    '无凭据 + APP_ENV=production（mock=false）→ 503'
);

// 3. 无凭据 + 非生产 + mock 未开启：默认 false，503
wmExpect503(
    fn () => (new WechatMiniService('', '', false, 'local'))->code2Session('code'),
    '无凭据 + APP_ENV=local（mock=false）→ 503'
);

// 4. 无凭据 + 非生产 + 显式开启 mock：固定 mock openid 且 mock=true
$mock = (new WechatMiniService('', '', true, 'local'))->code2Session('code');
wmAssert(
    ($mock['mock'] ?? false) === true && ($mock['openid'] ?? '') === WechatMiniService::MOCK_OPENID,
    '无凭据 + APP_ENV=local + mock=true → 固定 mock openid 且 mock=true',
    json_encode($mock, JSON_UNESCAPED_UNICODE) ?: ''
);

echo PHP_EOL . "wechat_mini_mock_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
