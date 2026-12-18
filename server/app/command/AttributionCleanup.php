<?php
declare(strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 归因访问 90 天清理命令。
 * 规则：
 * 1. 仅清理 attribution_visit 中 last_seen_at 早于保留期（默认 90 天）的匿名访问记录；
 *    attribution_touchpoint / attribution_order 为快照表，保留历史不删除；
 * 2. 默认 dry-run（只统计不删除），传 --dry-run=0 执行真实清理；
 * 3. 分批删除，避免长事务；保留天数与批大小默认读 config/attribution.php，可用参数覆盖。
 */
class AttributionCleanup extends Command
{
    private const DEFAULT_RETENTION_DAYS = 90;

    protected function configure()
    {
        $this->setName('attribution:cleanup')
            ->addOption(
                'days',
                null,
                Option::VALUE_REQUIRED,
                '保留天数，默认读取 config/attribution.php（90 天）'
            )
            ->addOption(
                'dry-run',
                null,
                Option::VALUE_OPTIONAL,
                '是否仅预演（默认 1=dry-run；传 --dry-run=0 执行真实清理）',
                '1'
            )
            ->addOption(
                'limit',
                null,
                Option::VALUE_REQUIRED,
                '单批删除条数，默认读取 config/attribution.php'
            )
            ->setDescription('清理超过保留期（默认 90 天）的 attribution_visit 访问记录（默认 dry-run）');
    }

    protected function execute(Input $input, Output $output)
    {
        $configuredDays = config('attribution.cleanup_retention_days');
        $defaultDays = is_numeric($configuredDays)
            ? (int) $configuredDays
            : self::DEFAULT_RETENTION_DAYS;
        $days = $this->parsePositiveInt($input->getOption('days'), $defaultDays);
        if ($days < 1) {
            $output->writeln('[fail] --days 必须为正整数');

            return 1;
        }
        $configuredLimit = config('attribution.cleanup_batch_size');
        $defaultLimit = is_numeric($configuredLimit) ? (int) $configuredLimit : 1000;
        $limit = $this->parsePositiveInt($input->getOption('limit'), $defaultLimit);
        if ($limit < 1) {
            $output->writeln('[fail] --limit 必须为正整数');

            return 1;
        }
        $dryRun = $this->toBool($input->getOption('dry-run'), true);

        $timezone = new \DateTimeZone('Asia/Shanghai');
        $now = new \DateTimeImmutable('now', $timezone);
        $cutoff = $now->modify("-{$days} days")->format('Y-m-d H:i:s');

        $tableExists = Db::query(
            'SELECT COUNT(*) AS c FROM information_schema.tables '
            . 'WHERE table_schema = DATABASE() AND table_name = ?',
            ['attribution_visit']
        );
        if ((int) ($tableExists[0]['c'] ?? 0) === 0) {
            $output->writeln('[fail] 缺少数据表 attribution_visit，请先执行 php think db:migrate');

            return 1;
        }

        $output->writeln(
            "attribution:cleanup 开始：days={$days}, cutoff={$cutoff}, limit={$limit}, dry_run="
            . ($dryRun ? 'yes' : 'no')
        );

        try {
            $eligible = (int) Db::table('attribution_visit')
                ->where('last_seen_at', '<', $cutoff)
                ->count();
            if ($dryRun) {
                $output->writeln("[dry-run] 待清理 attribution_visit {$eligible} 条（未执行删除）");
                $output->writeln(
                    "attribution:cleanup 完成：eligible={$eligible}, deleted=0, batches=0, dry_run=yes"
                );

                return 0;
            }

            $deleted = 0;
            $batches = 0;
            while (true) {
                $ids = Db::table('attribution_visit')
                    ->where('last_seen_at', '<', $cutoff)
                    ->order('visit_pk', 'asc')
                    ->limit($limit)
                    ->column('visit_pk');
                if ($ids === []) {
                    break;
                }
                $affected = (int) Db::table('attribution_visit')
                    ->whereIn('visit_pk', array_map('intval', $ids))
                    ->where('last_seen_at', '<', $cutoff)
                    ->delete();
                $deleted += $affected;
                $batches++;
                if (count($ids) < $limit) {
                    break;
                }
            }
            $output->writeln(
                "attribution:cleanup 完成：eligible={$eligible}, deleted={$deleted}, "
                . "batches={$batches}, dry_run=no"
            );

            return 0;
        } catch (\Throwable $e) {
            $output->writeln('[fail] 清理失败：' . $e->getMessage());

            return 1;
        }
    }

    private function parsePositiveInt(mixed $value, int $default): int
    {
        if ($value === null || trim((string) $value) === '') {
            return $default;
        }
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
}
