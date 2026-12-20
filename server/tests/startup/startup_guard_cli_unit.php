<?php
declare(strict_types=1);

/**
 * StartupGuard CLI 退出码单测（子进程方式，无需数据库/网络）。
 *
 * 运行：php server/tests/startup/startup_guard_cli_unit.php
 *   或：cd server && php tests/startup/startup_guard_cli_unit.php
 *
 * 场景：
 *  1) APP_ENV=production + WECHAT_MINI_MOCK=true  -> 非 0，且 stderr 含中文原因
 *  2) APP_ENV=production + PAYMENT_MOCK_ENABLED=true -> 非 0
 *  3) APP_ENV=local + 两个 mock 开关均 true -> 0（不误杀开发环境）
 *
 * 说明：ThinkPHP 会读取 server/.env，且 .env 中的键会覆盖进程环境变量；为保证三个场景只由
 * 子进程环境变量决定，测试期间临时把 server/.env 改名为同目录备份文件，结束后（含异常/退出）
 * 原样恢复，不修改其内容。
 */

$serverRoot = dirname(__DIR__, 2);

if (!is_file($serverRoot . '/vendor/autoload.php')) {
    fwrite(STDERR, "[SKIP] 缺少 server/vendor/autoload.php，请先在 server/ 执行 composer install 后再运行本测试\n");
    exit(2);
}

/**
 * @param array<string, string> $overrides
 * @return array{0:int,1:string,2:string} [exitCode, stdout, stderr]
 */
function startupGuardRunThink(string $serverRoot, array $overrides): array
{
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    // 显式覆盖三个开关，避免宿主环境残留值影响断言
    $env['APP_ENV'] = $overrides['APP_ENV'];
    $env['WECHAT_MINI_MOCK'] = $overrides['WECHAT_MINI_MOCK'];
    $env['PAYMENT_MOCK_ENABLED'] = $overrides['PAYMENT_MOCK_ENABLED'];

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open(
        [PHP_BINARY, $serverRoot . '/think', 'list'],
        $descriptors,
        $pipes,
        $serverRoot,
        $env
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('proc_open 启动 php think list 失败');
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    return [$exitCode, (string) $stdout, (string) $stderr];
}

$envFile = $serverRoot . '/.env';
$envBackup = null;
$restoreEnv = static function () use ($envFile, &$envBackup): void {
    if ($envBackup !== null && is_file($envBackup)) {
        if (is_file($envFile)) {
            @unlink($envFile);
        }
        @rename($envBackup, $envFile);
        $envBackup = null;
    }
};

if (is_file($envFile)) {
    $candidate = $envFile . '.startup_guard_test_' . getmypid() . '.bak';
    if (!@rename($envFile, $candidate)) {
        fwrite(STDERR, "[FAIL] 无法临时隔离 server/.env（rename 失败），终止测试\n");
        exit(1);
    }
    $envBackup = $candidate;
    register_shutdown_function($restoreEnv);
}

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}\n";
        return;
    }
    $failed++;
    echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
};

try {
    // 场景 1：生产 + 小程序登录 mock
    [$code1, , $err1] = startupGuardRunThink($serverRoot, [
        'APP_ENV' => 'production',
        'WECHAT_MINI_MOCK' => 'true',
        'PAYMENT_MOCK_ENABLED' => 'false',
    ]);
    $assert($code1 !== 0, '场景1 生产+WECHAT_MINI_MOCK=true 退出码非 0', "exit={$code1}");
    $assert(
        str_contains($err1, '生产环境禁止开启 WECHAT_MINI_MOCK=true'),
        '场景1 stderr 含中文原因',
        'stderr=' . trim($err1)
    );

    // 场景 2：生产 + 支付 mock
    [$code2, , $err2] = startupGuardRunThink($serverRoot, [
        'APP_ENV' => 'production',
        'WECHAT_MINI_MOCK' => 'false',
        'PAYMENT_MOCK_ENABLED' => 'true',
    ]);
    $assert($code2 !== 0, '场景2 生产+PAYMENT_MOCK_ENABLED=true 退出码非 0', "exit={$code2}");
    $assert(
        str_contains($err2, '生产环境禁止开启 PAYMENT_MOCK_ENABLED=true'),
        '场景2 stderr 含中文原因',
        'stderr=' . trim($err2)
    );

    // 场景 3：开发环境 + 两个 mock 开关均开启
    [$code3, $out3, $err3] = startupGuardRunThink($serverRoot, [
        'APP_ENV' => 'local',
        'WECHAT_MINI_MOCK' => 'true',
        'PAYMENT_MOCK_ENABLED' => 'true',
    ]);
    $assert($code3 === 0, '场景3 local+两个mock开关 退出码 0（不误杀开发环境）', "exit={$code3}, stderr=" . trim($err3));
    $assert(trim($out3) !== '', '场景3 正常输出命令列表', 'stdout 为空');
} catch (Throwable $e) {
    $assert(false, '测试执行异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    $restoreEnv();
}

echo PHP_EOL . "startup_guard_cli 单元测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
