<?php
declare(strict_types=1);

/**
 * G-3 公开调试端点收敛测试（纯静态，不依赖框架/数据库）。
 * 覆盖：api/demo/validate 与 api/demo/boom 路由声明已删除、Demo 控制器文件已删除；
 *       health 仅返回 status/service/version，service 为本项目名，不暴露 php_version/environment。
 * 用法：php server/tests/p1fix/health_demo_cleanup_unit.php
 */

$serverDir = dirname(__DIR__, 2);
$route = (string) file_get_contents($serverDir . '/route/app.php');
$health = (string) file_get_contents($serverDir . '/app/controller/Health.php');

$passed = 0;
$failed = 0;

function hdAssert(bool $cond, string $name, string $detail = ''): void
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

hdAssert(
    !str_contains($route, 'api/demo/validate') && !str_contains($route, 'api/demo/boom'),
    'demo 路由声明已删除（api/demo/validate、api/demo/boom）'
);
hdAssert(
    !is_file($serverDir . '/app/api/controller/Demo.php'),
    'Demo 控制器文件已删除'
);
hdAssert(
    str_contains($route, "Route::get('health', '\\app\\controller\\Health@index');"),
    'health 路由保留'
);
hdAssert(
    str_contains($health, "'status'") && str_contains($health, "'service'") && str_contains($health, "'version'"),
    'health 返回 status/service/version'
);
hdAssert(
    !str_contains($health, 'php_version')
    && !str_contains($health, 'environment')
    && !str_contains($health, 'timestamp'),
    'health 不返回 php_version/environment/timestamp 等内部信息'
);
hdAssert(
    !str_contains($health, 'xcwk-server') && str_contains($health, 'star-wk-server'),
    'health.service 使用本项目名 star-wk-server'
);

echo PHP_EOL . "health_demo_cleanup_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
