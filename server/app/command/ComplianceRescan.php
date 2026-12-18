<?php
declare(strict_types=1);

namespace app\command;

use app\service\ComplianceService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 合规重扫 worker（单实例消费 pending 的 compliance_rescan 任务）。
 * 用法：
 *   php think compliance:rescan --limit=10
 *   php think compliance:rescan --job_id=123
 */
class ComplianceRescan extends Command
{
    protected function configure()
    {
        $this->setName('compliance:rescan')
            ->setDescription('执行 pending 状态的合规重扫任务（单实例 worker）')
            ->addOption('job_id', null, Option::VALUE_REQUIRED, '仅执行指定重扫任务（--job_id=<job_id>）')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次最多执行 pending 任务数', '10');
    }

    protected function execute(Input $input, Output $output)
    {
        $service = new ComplianceService();
        $jobIdOption = $input->getOption('job_id');
        if ($jobIdOption !== null && trim((string) $jobIdOption) !== '') {
            if (!is_numeric($jobIdOption) || (int) $jobIdOption <= 0) {
                $output->writeln('[fail] --job_id 必须为正整数');

                return 1;
            }
            $jobId = (int) $jobIdOption;
            try {
                $job = $service->rescanExecuteJob($jobId);
                $output->writeln(sprintf(
                    '[ok] job_id=%d status=%s success=%d failed=%d',
                    $jobId,
                    (string) ($job['status'] ?? ''),
                    (int) ($job['success_count'] ?? 0),
                    (int) ($job['failed_count'] ?? 0)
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
        $result = $service->rescanRunPending($limitOption);
        $output->writeln(sprintf(
            'compliance:rescan 完成：processed=%d failed=%d',
            (int) ($result['processed'] ?? 0),
            count($result['failed'] ?? [])
        ));

        return empty($result['failed']) ? 0 : 1;
    }
}
