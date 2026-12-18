<?php
declare(strict_types=1);

/**
 * PaymentAmount 金额边界单元测试（纯 PHP，不依赖框架/数据库）。
 * 用法：php server/tests/p2_h5_alipay/payment_amount_unit.php
 */

require_once dirname(__DIR__, 2) . '/app/payment/PaymentAmount.php';

use app\payment\PaymentAmount;

$passed = 0;
$failed = 0;

function paAssert(bool $cond, string $name, string $detail = ''): void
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

// 合法元字符串 → 分（禁止浮点误差）
$cases = [
    '0'          => 0,
    '0.00'       => 0,
    '0.01'       => 1,
    '0.10'       => 10,
    '0.1'        => 10,
    '1.00'       => 100,
    '12.34'      => 1234,
    '99.99'      => 9999,
    '9999999999.99' => 999999999999,
];
foreach ($cases as $yuan => $expected) {
    paAssert(
        PaymentAmount::yuanToCents((string) $yuan) === $expected,
        "yuanToCents('{$yuan}') = {$expected}"
    );
}

// 非法/越界元字符串 → null
$invalid = ['', ' ', '-1', '-0.01', '1.234', '1.', '.5', 'abc', '1e2', ' 1.2 ', '01.00', '99999999999.99', "1.00\n"];
foreach ($invalid as $raw) {
    paAssert(PaymentAmount::yuanToCents($raw) === null, "yuanToCents 拒绝非法金额 " . json_encode($raw));
}

// 分 → 元字符串
$fromCases = [0 => '0.00', 1 => '0.01', 10 => '0.10', 99 => '0.99', 100 => '1.00', 1234 => '12.34', 999999999999 => '9999999999.99'];
foreach ($fromCases as $cents => $expected) {
    paAssert(PaymentAmount::yuanFromCents((int) $cents) === $expected, "yuanFromCents({$cents}) = {$expected}");
}
$negThrown = false;
try {
    PaymentAmount::yuanFromCents(-1);
} catch (InvalidArgumentException $e) {
    $negThrown = true;
}
paAssert($negThrown, 'yuanFromCents 负数抛 InvalidArgumentException');

// 库表 decimal 字符串严格转分
$decCases = ['0.00' => 0, '0.01' => 1, '0.10' => 10, '12.34' => 1234, '9999999999.99' => 999999999999];
foreach ($decCases as $dec => $expected) {
    paAssert(PaymentAmount::centsFromDecimalStrict((string) $dec) === $expected, "centsFromDecimalStrict('{$dec}') = {$expected}");
}
$badDec = ['', '-1.00', '1.234', '1', '1.2', 'abc', '01.00', '99999999999.99'];
foreach ($badDec as $raw) {
    paAssert(PaymentAmount::centsFromDecimalStrict($raw) === null, "centsFromDecimalStrict 拒绝非法库表金额 " . json_encode($raw));
}

echo PHP_EOL . "payment_amount_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
