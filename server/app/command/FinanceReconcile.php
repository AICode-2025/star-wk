<?php
declare(strict_types=1);

namespace app\command;

use app\service\FinanceReconcileService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 日对账命令：php think finance:reconcile --date=YYYY-MM-DD [--provider=wechat]
 * 复用 ReconcileService 写 pay_reconcile_diff，记录 reconcile_task 并写 stat_daily 资金指标。
 */
class FinanceReconcile extends Command
{
    protected function configure()
    {
        $this->setName('finance:reconcile')
            ->addOption('date', null, Option::VALUE_REQUIRED, '对账业务日期 YYYY-MM-DD（默认 Asia/Shanghai 昨日）', '')
            ->addOption('provider', null, Option::VALUE_REQUIRED, '支付渠道（当前支持 wechat）', 'wechat')
            ->setDescription('阶段 3 日对账任务：对账差异 + 资金指标 stat_daily + 任务日志');
    }

    protected function execute(Input $input, Output $output)
    {
        $date = trim((string) $input->getOption('date'));
        if ($date === '') {
            $tz = new \DateTimeZone('Asia/Shanghai');
            $date = (new \DateTimeImmutable('yesterday', $tz))->format('Y-m-d');
        }
        $provider = trim((string) $input->getOption('provider'));
        if ($provider === '') {
            $provider = 'wechat';
        }

        try {
            $result = (new FinanceReconcileService())->runDaily($date, $provider, 0);
        } catch (\Throwable $e) {
            $output->writeln('[fail] finance:reconcile 失败：' . $e->getMessage());

            return 1;
        }

        $output->writeln(sprintf(
            'finance:reconcile 完成：task_id=%d provider=%s biz_date=%s attempt=%d',
            (int) $result['task_id'],
            (string) $result['provider'],
            (string) $result['biz_date'],
            (int) $result['attempt']
        ));
        $stats = is_array($result['stats'] ?? null) ? $result['stats'] : [];
        $output->writeln(sprintf(
            'diff_total=%d inserted=%d skipped=%d mock=%s',
            (int) ($stats['diff_total'] ?? 0),
            (int) ($stats['diff_inserted'] ?? 0),
            (int) ($stats['diff_skipped'] ?? 0),
            !empty($stats['mock']) ? 'yes' : 'no'
        ));
        $metrics = is_array($result['metrics'] ?? null) ? $result['metrics'] : [];
        foreach ($metrics as $key => $value) {
            $output->writeln(sprintf('metric %s=%d', (string) $key, (int) $value));
        }

        return 0;
    }
}
