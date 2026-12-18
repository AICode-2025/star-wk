<?php
declare(strict_types=1);

/**
 * P2-7 外部告警通道（飞书群机器人 Webhook）单元测试
 * 覆盖：签名算法、禁用/缺 URL 静默、敏感字段过滤、长度限制、重试、冷却去重、异常不外抛。
 * 用法：cd server && php tests/alert/alert_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\service\AlertService;

$passed = 0;
$failed = 0;

function aAssert(bool $cond, string $name, string $detail = ''): void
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

// 1. 签名算法（与飞书自定义机器人文档一致：HMAC-SHA256，key = timestamp + "\n" + secret，空消息体，Base64）
$signer = new AlertService(['enabled' => false]);
$expectedSign = 'q4jswNiMy51J5JuQV566yJat0/lQ/c+22kINzUgKsGU=';
aAssert(
    $signer->sign('1599360473', 'secret') === $expectedSign,
    '签名算法与飞书自定义机器人一致',
    $signer->sign('1599360473', 'secret')
);
aAssert(
    $signer->sign('1599360473', 'other-secret') !== $expectedSign,
    '签名随 secret 变化'
);
aAssert(
    $signer->sign('1599360474', 'secret') !== $expectedSign,
    '签名随 timestamp 变化'
);

// 2. 禁用 / 缺 URL 静默返回 false，不触发发送
$calls = 0;
$counter = function (string $url, string $json) use (&$calls): array {
    $calls++;
    return ['ok' => true];
};
$disabled = new AlertService(
    ['enabled' => false, 'webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test', 'cooldown_seconds' => 0],
    $counter
);
aAssert($disabled->notify('evt', 'title') === false && $calls === 0, '禁用状态不发送');

$noUrl = new AlertService(['enabled' => true, 'webhook_url' => '', 'cooldown_seconds' => 0], $counter);
aAssert($noUrl->notify('evt', 'title') === false && $calls === 0, '启用但缺 Webhook URL 不发送');

// 3. 正常发送：payload 结构、签名、文本字段
$captured = [];
$okSender = function (string $url, string $json) use (&$captured): array {
    $captured[] = ['url' => $url, 'json' => $json];
    return ['ok' => true];
};
$svc = new AlertService(
    [
        'enabled' => true,
        'webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test',
        'secret' => 'unit-test-secret',
        'cooldown_seconds' => 0,
    ],
    $okSender
);
$sent = $svc->notify('payment.rejected', '支付金额/币种不一致', [
    'order_id' => 123,
    'order_no' => 'ORDER202612190001',
    'local_amount_cents' => 100,
    'provider_amount_cents' => 200,
]);
aAssert($sent === true && count($captured) === 1, '启用配置下成功发送');
$payload = json_decode($captured[0]['json'], true);
aAssert(($payload['msg_type'] ?? '') === 'text', '消息体 msg_type=text');
$text = (string) ($payload['content']['text'] ?? '');
aAssert(
    str_contains($text, 'payment.rejected') && str_contains($text, 'ORDER202612190001') && str_contains($text, '200'),
    '文本包含事件与出站字段'
);
aAssert(
    isset($payload['timestamp'], $payload['sign'])
    && $payload['sign'] === $svc->sign((string) $payload['timestamp'], 'unit-test-secret'),
    '配置密钥时附带 timestamp 与正确 sign'
);
aAssert(!str_contains($captured[0]['json'], 'unit-test-secret'), '消息体不泄露签名密钥');

// 4. 无密钥时不带 timestamp/sign
$noSecret = new AlertService(
    ['enabled' => true, 'webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test', 'cooldown_seconds' => 0],
    $okSender
);
$captured = [];
$noSecret->notify('evt.no_secret', 'title');
$noSecretPayload = json_decode($captured[0]['json'] ?? '{}', true);
aAssert(!isset($noSecretPayload['timestamp']) && !isset($noSecretPayload['sign']), '未配置密钥时不带签名');

// 5. 敏感字段过滤 + 值截断 + 总体积控制
$captured = [];
$filterSvc = new AlertService(
    ['enabled' => true, 'webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test', 'cooldown_seconds' => 0],
    $okSender
);
$filterSvc->notify('security.test', '过滤测试', [
    'order_id' => 9,
    'api_key' => 'SECRET_API_KEY_VALUE',
    'webhook_url' => 'http://SECRET_URL_VALUE',
    'token' => 'TOKEN_VALUE_123',
    'authorization' => 'Bearer SECRET_BEARER',
    'private_key' => 'PRIVATE_KEY_VALUE',
    'long_value' => str_repeat('A', 5000),
]);
$filterText = (string) (json_decode($captured[0]['json'] ?? '{}', true)['content']['text'] ?? '');
aAssert(str_contains($filterText, 'order_id: 9'), '普通字段正常输出');
aAssert(
    !str_contains($filterText, 'SECRET_API_KEY_VALUE')
    && !str_contains($filterText, 'SECRET_URL_VALUE')
    && !str_contains($filterText, 'TOKEN_VALUE_123')
    && !str_contains($filterText, 'SECRET_BEARER')
    && !str_contains($filterText, 'PRIVATE_KEY_VALUE'),
    '敏感键字段被过滤'
);
aAssert(strlen($filterText) <= 3500, '告警文本体积受控', 'bytes=' . strlen($filterText));
aAssert(strlen((string) ($captured[0]['json'] ?? '')) < 20000, '请求体小于飞书 20KB 上限');

// 6. 重试：首次失败第二次成功；连续失败则返回 false
$retryCalls = 0;
$retrySender = function (string $url, string $json) use (&$retryCalls): array {
    $retryCalls++;
    return $retryCalls === 1 ? ['ok' => false, 'reason' => 'http_500'] : ['ok' => true, 'reason' => 'ok'];
};
$retrySvc = new AlertService(
    ['enabled' => true, 'webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test', 'max_retries' => 1, 'cooldown_seconds' => 0],
    $retrySender
);
aAssert($retrySvc->notify('evt.retry', 'title', [], ['dedupe_key' => 'retry-' . bin2hex(random_bytes(4))]) === true && $retryCalls === 2, '首次失败后重试成功');

$failCalls = 0;
$failSender = function (string $url, string $json) use (&$failCalls): array {
    $failCalls++;
    return ['ok' => false, 'reason' => 'http_500'];
};
$failSvc = new AlertService(
    ['enabled' => true, 'webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test', 'max_retries' => 1, 'cooldown_seconds' => 0],
    $failSender
);
aAssert($failSvc->notify('evt.fail', 'title', [], ['dedupe_key' => 'fail-' . bin2hex(random_bytes(4))]) === false && $failCalls === 2, '连续失败返回 false 且不重试超限');

// 7. 冷却去重：同 dedupe_key 冷却期内只发一次；不同 key 不受影响
$cdCalls = 0;
$cdSender = function (string $url, string $json) use (&$cdCalls): array {
    $cdCalls++;
    return ['ok' => true];
};
$cdSvc = new AlertService(
    ['enabled' => true, 'webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test', 'cooldown_seconds' => 60],
    $cdSender
);
$uniqueKey = 'unit-cd-' . bin2hex(random_bytes(6));
aAssert($cdSvc->notify('evt.cd', 'title', [], ['dedupe_key' => $uniqueKey]) === true && $cdCalls === 1, '冷却期首次发送');
aAssert($cdSvc->notify('evt.cd', 'title', [], ['dedupe_key' => $uniqueKey]) === false && $cdCalls === 1, '冷却期内重复告警被抑制');
aAssert($cdSvc->notify('evt.cd', 'title', [], ['dedupe_key' => $uniqueKey . '-other']) === true && $cdCalls === 2, '不同 dedupe_key 不受冷却影响');

// 8. 发送器抛异常不向外传播
$throwSender = function (string $url, string $json): array {
    throw new RuntimeException('boom');
};
$throwSvc = new AlertService(
    ['enabled' => true, 'webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test', 'cooldown_seconds' => 0],
    $throwSender
);
$threw = false;
$result = true;
try {
    $result = $throwSvc->notify('evt.throw', 'title');
} catch (Throwable $e) {
    $threw = true;
}
aAssert($threw === false && $result === false, '发送异常被吞掉并返回 false');

echo PHP_EOL . "外部告警通道单元测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
