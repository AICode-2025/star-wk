<?php
declare(strict_types=1);

namespace app\command;

use app\service\ReconcileService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 每日对账命令：php think pay:reconcile --date=YYYY-MM-DD
 * 缺凭据时使用 mock 账单；差异写入 pay_reconcile_diff（唯一键 + INSERT IGNORE 幂等）。
 */
class PayReconcile extends Command
{
    protected function configure()
    {
        $this->setName('pay:reconcile')
            ->addOption(
                'date',
                null,
                Option::VALUE_REQUIRED,
                '对账业务日期 YYYY-MM-DD（默认 Asia/Shanghai 昨日）',
                ''
            )
            ->setDescription('微信支付每日对账：比对渠道账单与本地订单/支付，写 pay_reconcile_diff（幂等）');
    }

    protected function execute(Input $input, Output $output)
    {
        $date = trim((string) $input->getOption('date'));
        if ($date === '') {
            $tz = new \DateTimeZone('Asia/Shanghai');
            $date = (new \DateTimeImmutable('yesterday', $tz))->format('Y-m-d');
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $date);
        if ($dt === false || $dt->format('Y-m-d') !== $date) {
            $output->writeln('[fail] --date 必须为 YYYY-MM-DD 合法日期');

            return 1;
        }

        try {
            $stats = (new ReconcileService())->run($date);
        } catch (\Throwable $e) {
            $output->writeln('[fail] pay:reconcile 失败：' . $e->getMessage());

            return 1;
        }

        $output->writeln(sprintf(
            'pay:reconcile 开始：biz_date=%s provider=%s mock=%s',
            $date,
            (string) $stats['provider'],
            !empty($stats['mock']) ? 'yes' : 'no'
        ));
        $output->writeln(sprintf(
            'provider_rows=%d local_orders=%d local_paid=%d',
            (int) $stats['provider_rows'],
            (int) $stats['local_orders'],
            (int) $stats['local_paid']
        ));
        $output->writeln(sprintf(
            'diff_total=%d inserted=%d skipped=%d',
            (int) $stats['diff_total'],
            (int) $stats['diff_inserted'],
            (int) $stats['diff_skipped']
        ));
        $byType = is_array($stats['by_type'] ?? null) ? $stats['by_type'] : [];
        $output->writeln(sprintf(
            'by_type: missing_local=%d missing_provider=%d amount_mismatch=%d status_mismatch=%d',
            (int) ($byType['missing_local'] ?? 0),
            (int) ($byType['missing_provider'] ?? 0),
            (int) ($byType['amount_mismatch'] ?? 0),
            (int) ($byType['status_mismatch'] ?? 0)
        ));
        $output->writeln('pay:reconcile 完成');

        return 0;
    }
}
