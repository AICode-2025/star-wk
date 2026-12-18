<?php
declare(strict_types=1);

namespace app\command;

use app\service\ImportService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 资源导入 worker（单实例消费 pending 的 resource_import 任务）。
 * 用法：
 *   php think import:run --limit=10
 *   php think import:run --job_id=123
 */
class ImportRun extends Command
{
    protected function configure()
    {
        $this->setName('import:run')
            ->setDescription('执行 pending 状态的资源导入任务（单实例 worker；CSV/ZIP/batch）')
            ->addOption('job_id', null, Option::VALUE_REQUIRED, '仅执行指定导入任务（--job_id=<job_id>）')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次最多执行 pending 任务数（--limit=10）', '10');
    }

    protected function execute(Input $input, Output $output)
    {
        $service = new ImportService();
        $jobIdOption = $input->getOption('job_id');
        if ($jobIdOption !== null && trim((string) $jobIdOption) !== '') {
            if (!is_numeric($jobIdOption) || (int) $jobIdOption <= 0) {
                $output->writeln('[fail] --job_id 必须为正整数');

                return 1;
            }
            $jobId = (int) $jobIdOption;
            try {
                $detail = $service->executeJob($jobId);
                $job = $detail['job'] ?? [];
                $output->writeln(sprintf(
                    '[ok] job_id=%d status=%s success=%d failed=%d skipped=%d',
                    $jobId,
                    (string) ($job['status'] ?? ''),
                    (int) ($job['success_count'] ?? 0),
                    (int) ($job['failed_count'] ?? 0),
                    (int) ($job['skipped_count'] ?? 0)
                ));

                return 0;
            } catch (\Throwable $e) {
                $output->writeln('[fail] job_id=' . $jobId . ': ' . $e->getMessage());

                return 1;
            }
        }

        $limitOption = (int) $input->getOption('limit');
        if ($limitOption <= 0) {
            $limitOption = 10;
        }
        $result = $service->runPendingJobs($limitOption);
        $output->writeln(sprintf(
            'import:run 完成：processed=%d failed=%d',
            (int) ($result['processed'] ?? 0),
            count($result['failed'] ?? [])
        ));

        return empty($result['failed']) ? 0 : 1;
    }
}
