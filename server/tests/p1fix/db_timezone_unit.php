<?php
declare(strict_types=1);

/**
 * A-2 数据库连接时区配置测试（纯静态，不依赖框架/数据库）。
 * 覆盖：config/database.php 显式 timezone => '+08:00'，且与 config/app.php default_timezone 对齐。
 * 用法：php server/tests/p1fix/db_timezone_unit.php
 */

$serverDir = dirname(__DIR__, 2);
$database = (string) file_get_contents($serverDir . '/config/database.php');
$app = (string) file_get_contents($serverDir . '/config/app.php');

$passed = 0;
$failed = 0;

function tzAssert(bool $cond, string $name, string $detail = ''): void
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

tzAssert(
    preg_match("/'timezone'\s*=>\s*'\+08:00'/", $database) === 1,
    "config/database.php mysql 连接显式 timezone => '+08:00'"
);
tzAssert(
    str_contains($app, "'default_timezone'   => 'Asia/Shanghai'")
    || preg_match("/'default_timezone'\s*=>\s*'Asia\/Shanghai'/", $app) === 1,
    'config/app.php default_timezone 为 Asia/Shanghai（与 +08:00 对齐）'
);

echo PHP_EOL . "db_timezone_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
