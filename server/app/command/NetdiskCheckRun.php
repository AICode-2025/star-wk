<?php
declare(strict_types=1);

namespace app\command;

use app\service\NetdiskCheckService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 网盘检测 worker（单实例消费 pending 的 netdisk_check 任务）。
 * 用法：
 *   php think netdisk:check --limit=10
 *   php think netdisk:check --job_id=123
 */
class NetdiskCheckRun extends Command
{
    protected function configure()
    {
        $this->setName('netdisk:check')
            ->setDescription('执行 pending 状态的网盘链接检测任务（单实例 worker）')
            ->addOption('job_id', null, Option::VALUE_REQUIRED, '仅执行指定检测任务（--job_id=<job_id>）')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次最多执行 pending 任务数', '10');
    }

    protected function execute(Input $input, Output $output)
    {
        $service = new NetdiskCheckService();
        $jobIdOption = $input->getOption('job_id');
        if ($jobIdOption !== null && trim((string) $jobIdOption) !== '') {
            if (!is_numeric($jobIdOption) || (int) $jobIdOption <= 0) {
                $output->writeln('[fail] --job_id 必须为正整数');

                return 1;
            }
            $jobId = (int) $jobIdOption;
            try {
                $job = $service->executeJob($jobId);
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
        $result = $service->runPending($limitOption);
        $output->writeln(sprintf(
            'netdisk:check 完成：processed=%d failed=%d',
            (int) ($result['processed'] ?? 0),
            count($result['failed'] ?? [])
        ));

        return empty($result['failed']) ? 0 : 1;
    }
}
