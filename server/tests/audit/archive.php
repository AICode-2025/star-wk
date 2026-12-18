<?php
declare(strict_types=1);

/**
 * 阶段 1A · P2 清理 A-35：审计归档命令静态/单元测试（不依赖 ThinkPHP 框架与数据库）
 * 覆盖：命令注册与选项默认值、按月文件名、目录 gitignore + .gitkeep、幂等跳过、
 *       dry-run 默认保护、--purge 仅删除已归档 audit_id、统计输出、禁止 DROP/TRUNCATE。
 * 说明：真实写档/清理需 PHP + MySQL 环境执行 `php think audit:archive`；无 PHP/MySQL 时本脚本仅做静态核对。
 * 用法：php server/tests/audit/archive.php
 */

$serverDir = dirname(__DIR__, 2);
$passed = 0;
$failed = 0;

function aaAssert(bool $cond, string $name, string $detail = ''): void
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

function aaRead(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

$console = aaRead($serverDir . '/config/console.php');
$command = aaRead($serverDir . '/app/command/AuditArchive.php');
$gitignore = aaRead($serverDir . '/.gitignore');

aaAssert(
    str_contains($console, "'audit:archive'") && str_contains($console, 'AuditArchive::class'),
    'config/console.php 注册 audit:archive 命令'
);
aaAssert(
    $command !== '' && str_contains($command, 'class AuditArchive extends Command'),
    '存在 app/command/AuditArchive.php 命令类'
);
aaAssert(
    str_contains($command, "setName('audit:archive')"),
    '命令名称为 audit:archive'
);
aaAssert(
    str_contains($command, "'months'")
    && str_contains($command, 'Option::VALUE_REQUIRED')
    && str_contains($command, 'DEFAULT_MONTHS = 12'),
    '--months 选项默认 12'
);
aaAssert(
    str_contains($command, "'dry-run'")
    && str_contains($command, 'Option::VALUE_OPTIONAL')
    && str_contains($command, "'1'")
    && str_contains($command, 'toBool($input->getOption(\'dry-run\'), true)'),
    '--dry-run 默认 dry-run（1）且可传值关闭'
);
aaAssert(
    str_contains($command, "'purge'") && str_contains($command, 'Option::VALUE_NONE'),
    '--purge 为默认关闭的开关选项'
);
aaAssert(
    str_contains($command, "storage/audit_archive") && str_contains($command, "audit-")
    && str_contains($command, ".jsonl"),
    '归档目录 storage/audit_archive 与文件名 audit-YYYYMM.jsonl'
);
aaAssert(
    str_contains($command, "->where('created_at', '<', \$cutoff)")
    && str_contains($command, 'modify("-{$months} months")'),
    '按早于 N 个月的 created_at 截止时间筛选 audit_log'
);
aaAssert(
    str_contains($command, 'is_file($filePath)') && str_contains($command, '[skip]'),
    '归档幂等：目标批次文件已存在时跳过'
);
aaAssert(
    str_contains($command, 'if ($dryRun)') && str_contains($command, 'continue;')
    && str_contains($command, 'file_put_contents'),
    '默认 dry-run 不写归档文件'
);
aaAssert(
    str_contains($command, 'if ($purge)')
    && str_contains($command, 'if ($dryRun)')
    && str_contains($command, "whereIn('audit_id'")
    && str_contains($command, '->delete()'),
    '仅 --purge 且非 dry-run 时按已归档 audit_id 删除记录'
);
aaAssert(
    str_contains($command, 'readArchivedIds') && str_contains($command, 'JSON_UNESCAPED_UNICODE'),
    '归档 JSONL 编码并读取已归档 audit_id 进行安全清理'
);
aaAssert(
    str_contains($command, 'audit:archive 完成')
    && str_contains($command, 'eligible=')
    && str_contains($command, 'purged='),
    '命令输出归档统计'
);
aaAssert(
    preg_match('/\b(DROP|TRUNCATE)\b/i', $command) !== 1,
    '归档命令不含 DROP/TRUNCATE'
);
aaAssert(
    str_contains($gitignore, '/storage/audit_archive/*')
    && str_contains($gitignore, '!/storage/audit_archive/.gitkeep'),
    '.gitignore 忽略审计归档内容并保留 .gitkeep'
);
aaAssert(
    is_file($serverDir . '/storage/audit_archive/.gitkeep'),
    'storage/audit_archive/.gitkeep 存在'
);

echo PHP_EOL . "audit:archive 静态核对: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
