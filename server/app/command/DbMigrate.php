<?php
declare(strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

class DbMigrate extends Command
{
    protected function configure()
    {
        $this->setName('db:migrate')
            ->setDescription('执行 database/migrations 下全部 SQL 迁移（幂等，登记 schema_migrations）');
    }

    protected function execute(Input $input, Output $output)
    {
        $dir = root_path('database/migrations');
        $files = glob($dir . '*.sql') ?: [];
        sort($files, SORT_STRING);

        $applied = [];
        if (!empty(Db::query("SHOW TABLES LIKE 'schema_migrations'"))) {
            $applied = array_map('strval', Db::table('schema_migrations')->column('version'));
        }
        $appliedMap = array_fill_keys($applied, true);

        $appliedCount = 0;
        $skipped = 0;

        foreach ($files as $file) {
            $version = basename($file, '.sql');
            if (isset($appliedMap[$version])) {
                $skipped++;
                $output->writeln("[skip] {$version}");
                continue;
            }

            $sql = (string) file_get_contents($file);
            $statements = $this->splitStatements($sql);
            try {
                foreach ($statements as $statement) {
                    Db::execute($statement);
                }
                $checksum = hash('sha256', $sql);
                Db::execute(
                    'INSERT IGNORE INTO `schema_migrations` (`version`, `name`, `checksum`, `applied_by`) VALUES (?, ?, ?, ?)',
                    [$version, $version, $checksum, 'cli']
                );
                Db::execute(
                    'UPDATE `schema_migrations` SET `checksum` = ?, `applied_by` = ? WHERE `version` = ?',
                    [$checksum, 'cli', $version]
                );
            } catch (\Throwable $e) {
                $output->writeln("[fail] {$version}: {$e->getMessage()}");
                return 1;
            }

            $appliedCount++;
            $output->writeln("[apply] {$version} ({$version}.sql)");
        }

        $output->writeln("db:migrate 完成：applied={$appliedCount}, skipped={$skipped}");

        return 0;
    }

    /**
     * @return string[]
     */
    private function splitStatements(string $sql): array
    {
        $sql = (string) preg_replace('/^\xEF\xBB\xBF/', '', $sql);
        $statements = [];
        $buffer = [];

        foreach (preg_split('/\r\n|\r|\n/', $sql) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            $buffer[] = $line;
            if (str_ends_with(rtrim($line), ';')) {
                $statement = trim(implode("\n", $buffer));
                $statement = rtrim(substr($statement, 0, -1));
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $buffer = [];
            }
        }

        if ($buffer) {
            $statement = trim(implode("\n", $buffer));
            if ($statement !== '') {
                $statements[] = rtrim($statement, ';');
            }
        }

        return $statements;
    }
}
