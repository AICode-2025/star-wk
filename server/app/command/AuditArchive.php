<?php
declare(strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 审计日志按月归档命令。
 *
 * 规则：
 * 1. 归档 audit_log 中 created_at 早于 N 个月的记录，按月份写入 storage/audit_archive/audit-YYYYMM.jsonl；
 * 2. 默认 dry-run（不写文件、不删记录），传 --dry-run=0 执行真实归档；
 * 3. 归档幂等：目标批次文件已存在时跳过该批次；
 * 4. 默认只归档不删除，仅 --purge 且非 dry-run 时删除已归档记录（只删归档文件内已存在的 audit_id）。
 */
class AuditArchive extends Command
{
    private const DEFAULT_MONTHS = 12;
    private const ARCHIVE_SUBDIR = 'storage/audit_archive';

    protected function configure()
    {
        $this->setName('audit:archive')
            ->addOption(
                'months',
                null,
                Option::VALUE_REQUIRED,
                '保留月数：归档早于 N 个月的审计记录，默认 12',
                (string) self::DEFAULT_MONTHS
            )
            ->addOption(
                'dry-run',
                null,
                Option::VALUE_OPTIONAL,
                '是否仅预演（默认 1=dry-run；传 --dry-run=0 执行真实归档）',
                '1'
            )
            ->addOption(
                'purge',
                null,
                Option::VALUE_NONE,
                '归档后删除已归档记录（默认不删除，仅归档）'
            )
            ->setDescription('按月归档 audit_log 超过保留期的记录到 storage/audit_archive/audit-YYYYMM.jsonl（默认 dry-run）');
    }

    protected function execute(Input $input, Output $output)
    {
        $months = $this->parseMonths($input->getOption('months'));
        if ($months < 1) {
            $output->writeln('[fail] --months 必须为正整数');
            return 1;
        }

        $dryRun = $this->toBool($input->getOption('dry-run'), true);
        $purge = $this->toBool($input->getOption('purge'), false);

        $timezone = new \DateTimeZone('Asia/Shanghai');
        $now = new \DateTimeImmutable('now', $timezone);
        $cutoff = $now->modify("-{$months} months")->format('Y-m-d H:i:s');
        $archiveDir = root_path(self::ARCHIVE_SUBDIR);

        $tableExists = Db::query(
            'SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            ['audit_log']
        );
        if ((int) ($tableExists[0]['c'] ?? 0) === 0) {
            $output->writeln('[fail] 缺少数据表 audit_log，请先执行 php think db:migrate');
            return 1;
        }

        $output->writeln(
            "audit:archive 开始：months={$months}, cutoff={$cutoff}, dry_run=" . ($dryRun ? 'yes' : 'no')
            . ', purge=' . ($purge ? 'yes' : 'no')
        );

        $rows = Db::table('audit_log')
            ->where('created_at', '<', $cutoff)
            ->order('audit_id', 'asc')
            ->select()
            ->toArray();

        $batches = [];
        foreach ($rows as $row) {
            $month = $this->monthOf((string) ($row['created_at'] ?? ''));
            if ($month === '') {
                continue;
            }
            $batches[$month][] = $row;
        }
        ksort($batches, SORT_STRING);

        $stats = [
            'batches'           => count($batches),
            'eligible'          => count($rows),
            'archived_files'    => 0,
            'skipped_batches'   => 0,
            'archived_records'  => 0,
            'pending_records'   => 0,
            'purge_candidates'  => 0,
            'purged'            => 0,
        ];
        $archivedIds = [];

        try {
            foreach ($batches as $month => $batchRows) {
                $fileName = 'audit-' . $month . '.jsonl';
                $filePath = $archiveDir . '/' . $fileName;
                $batchCount = count($batchRows);

                if (is_file($filePath)) {
                    $stats['skipped_batches']++;
                    $existingIds = $this->readArchivedIds($filePath);
                    $matched = 0;
                    foreach ($batchRows as $row) {
                        $id = (int) $row['audit_id'];
                        if (isset($existingIds[$id])) {
                            $archivedIds[] = $id;
                            $matched++;
                        }
                    }
                    $output->writeln("[skip] {$fileName} 已存在（已归档批次），本批 {$batchCount} 条中已归档 {$matched} 条");
                    continue;
                }

                $stats['pending_records'] += $batchCount;

                if ($dryRun) {
                    $output->writeln("[dry-run] {$fileName} 待归档 {$batchCount} 条");
                    continue;
                }

                if (!is_dir($archiveDir) && !mkdir($archiveDir, 0775, true) && !is_dir($archiveDir)) {
                    throw new \RuntimeException("无法创建归档目录：{$archiveDir}");
                }

                $content = $this->encodeJsonLines($batchRows);
                $tmpPath = $filePath . '.tmp.' . getmypid();
                if (file_put_contents($tmpPath, $content, LOCK_EX) === false) {
                    @unlink($tmpPath);
                    throw new \RuntimeException("写入归档文件失败：{$tmpPath}");
                }
                if (!rename($tmpPath, $filePath)) {
                    @unlink($tmpPath);
                    throw new \RuntimeException("落盘归档文件失败：{$filePath}");
                }

                $stats['archived_files']++;
                $stats['archived_records'] += $batchCount;
                foreach ($batchRows as $row) {
                    $archivedIds[] = (int) $row['audit_id'];
                }
                $output->writeln("[archive] {$fileName} 已写入 {$batchCount} 条");
            }
        } catch (\Throwable $e) {
            $output->writeln('[fail] 归档失败：' . $e->getMessage());
            return 1;
        }

        $archivedIds = array_values(array_unique($archivedIds));
        $stats['purge_candidates'] = count($archivedIds);

        if ($purge) {
            if ($dryRun) {
                $output->writeln("[dry-run] 已归档可清理 {$stats['purge_candidates']} 条（未执行删除）");
            } elseif ($archivedIds !== []) {
                try {
                    foreach (array_chunk($archivedIds, 500) as $chunk) {
                        $stats['purged'] += (int) Db::table('audit_log')
                            ->whereIn('audit_id', $chunk)
                            ->where('created_at', '<', $cutoff)
                            ->delete();
                    }
                } catch (\Throwable $e) {
                    $output->writeln('[fail] 清理已归档记录失败：' . $e->getMessage());
                    return 1;
                }
                $output->writeln("[purge] 已删除已归档记录 {$stats['purged']} 条");
            } else {
                $output->writeln('[purge] 无可删除的已归档记录');
            }
        } elseif ($archivedIds !== []) {
            $output->writeln('提示：未指定 --purge，已归档记录保留在 audit_log 中');
        }

        $output->writeln(
            'audit:archive 完成：batches=' . $stats['batches']
            . ', eligible=' . $stats['eligible']
            . ', archived_files=' . $stats['archived_files']
            . ', skipped_batches=' . $stats['skipped_batches']
            . ', pending_records=' . $stats['pending_records']
            . ', archived_records=' . $stats['archived_records']
            . ', purge_candidates=' . $stats['purge_candidates']
            . ', purged=' . $stats['purged']
            . ', dry_run=' . ($dryRun ? 'yes' : 'no')
        );

        return 0;
    }

    private function parseMonths(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return 0;
    }

    private function toBool(mixed $value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if ($normalized === '') {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }

            return true;
        }

        return $default;
    }

    private function monthOf(string $createdAt): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-\d{2}/', $createdAt, $matches) !== 1) {
            return '';
        }

        return $matches[1] . $matches[2];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function encodeJsonLines(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $record = [
                'audit_id'     => (int) $row['audit_id'],
                'actor_id'     => (int) $row['actor_id'],
                'action'       => (string) $row['action'],
                'object_type'  => (string) $row['object_type'],
                'object_id'    => (string) $row['object_id'],
                'before_value' => $this->decodeJsonColumn($row['before_value'] ?? null),
                'after_value'  => $this->decodeJsonColumn($row['after_value'] ?? null),
                'ip'           => (string) $row['ip'],
                'user_agent'   => (string) $row['user_agent'],
                'request_id'   => (string) $row['request_id'],
                'created_at'   => (string) $row['created_at'],
            ];
            $encoded = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new \RuntimeException('审计记录序列化失败：audit_id=' . $record['audit_id']);
            }
            $lines[] = $encoded;
        }

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    private function decodeJsonColumn(mixed $raw): mixed
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        return (string) $raw;
    }

    /**
     * @return array<int, bool> 已归档的 audit_id 集合
     */
    private function readArchivedIds(string $filePath): array
    {
        $ids = [];
        if (!is_readable($filePath)) {
            return $ids;
        }
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return $ids;
        }
        try {
            while (($line = fgets($handle)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $decoded = json_decode($line, true);
                if (is_array($decoded) && isset($decoded['audit_id']) && is_numeric($decoded['audit_id'])) {
                    $ids[(int) $decoded['audit_id']] = true;
                }
            }
        } finally {
            fclose($handle);
        }

        return $ids;
    }
}
