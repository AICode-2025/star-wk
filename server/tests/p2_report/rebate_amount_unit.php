<?php
declare(strict_types=1);

/**
 * A-1 分润金额换算单元测试（纯 PHP，不依赖框架/数据库）。
 * 覆盖：RebateService::decimalToCents 复用 InputValidator::centsFromDecimal 字符串解析，
 *       无浮点分支；负数、两位以上小数截断、大额、整数输入均精确到分。
 * 用法：php server/tests/p2_report/rebate_amount_unit.php
 */

require_once dirname(__DIR__, 2) . '/app/exception/BusinessException.php';
require_once dirname(__DIR__, 2) . '/app/support/InputValidator.php';
require_once dirname(__DIR__, 2) . '/app/service/RebateService.php';

use app\service\RebateService;
use app\support\InputValidator;

$passed = 0;
$failed = 0;

function raAssert(bool $cond, string $name, string $detail = ''): void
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

$service = (new ReflectionClass(RebateService::class))->newInstanceWithoutConstructor();
$method = new ReflectionMethod(RebateService::class, 'decimalToCents');
$method->setAccessible(true);

$cases = [
    '0'              => 0,
    '0.00'           => 0,
    '0.01'           => 1,
    '0.10'           => 10,
    '0.1'            => 10,
    '0.29'           => 29,
    '19.99'          => 1999,
    '1.005'          => 100,
    '12.345'         => 1234,
    '99999999.99'    => 9999999999,
    '-12.34'         => -1234,
    '-0.01'          => -1,
];
foreach ($cases as $raw => $expected) {
    $actual = $method->invoke($service, $raw);
    raAssert($actual === $expected, "decimalToCents('{$raw}') = {$expected}", "actual={$actual}");
}
raAssert($method->invoke($service, 3) === 300, 'decimalToCents(3) = 300');
raAssert($method->invoke($service, null) === 0 && $method->invoke($service, '') === 0, '空值返回 0');
raAssert($method->invoke($service, 'abc') === 0, '非法字符串返回 0');
raAssert(
    $method->invoke($service, '19.99') === InputValidator::centsFromDecimal('19.99'),
    '字符串解析与 InputValidator::centsFromDecimal 一致'
);

$source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/service/RebateService.php');
$start = strpos($source, 'private function decimalToCents');
$end = $start === false ? false : strpos($source, 'public function detail', $start);
$decimalFn = ($start !== false && $end !== false) ? substr($source, $start, $end - $start) : '';
raAssert(
    $decimalFn !== '' && !str_contains($decimalFn, 'is_float') && !str_contains($decimalFn, 'round('),
    'decimalToCents 已删除 float/round 分支'
);

echo PHP_EOL . "rebate_amount_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
