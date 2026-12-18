<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 日对账任务 + 差异重试 + 资金类指标写入 stat_daily。
 * 复用既有 ReconcileService（微信账单比对写 pay_reconcile_diff）与 stat_daily 表；
 * 新表 reconcile_task 记录每次运行，reconcile_diff_retry 记录差异重试。
 */
class FinanceReconcileService
{
    public const PROVIDERS = ['wechat', 'alipay'];
    public const RUNNABLE_PROVIDERS = ['wechat'];

    /**
     * 日对账：运行比对、记录任务日志、写资金类 stat_daily 指标（幂等覆盖）。
     *
     * @return array<string, mixed>
     */
    public function runDaily(string $bizDate, string $provider = 'wechat', int $actorId = 0): array
    {
        if (!$this->isValidDate($bizDate)) {
            InputValidator::failField('biz_date', 'biz_date 必须为 YYYY-MM-DD 合法日期');
        }
        $provider = InputValidator::enumValue('provider', $provider, self::PROVIDERS);
        if (!in_array($provider, self::RUNNABLE_PROVIDERS, true)) {
            InputValidator::failField('provider', '当前仅支持 wechat 日对账', 40002);
        }

        $attempt = ((int) Db::table('reconcile_task')
            ->where('provider', $provider)
            ->where('biz_date', $bizDate)
            ->max('attempt')) + 1;
        $startedAt = date('Y-m-d H:i:s');
        $taskId = (int) Db::table('reconcile_task')->insertGetId([
            'provider'      => $provider,
            'biz_date'      => $bizDate,
            'attempt'       => $attempt,
            'status'        => 'running',
            'mock'          => 0,
            'stats'         => null,
            'error_message' => '',
            'triggered_by'  => $actorId,
            'started_at'    => $startedAt,
            'finished_at'   => null,
            'created_at'    => $startedAt,
            'updated_at'    => $startedAt,
        ]);

        try {
            $stats = (new ReconcileService())->run($bizDate);
            $finishedAt = date('Y-m-d H:i:s');
            Db::table('reconcile_task')->where('task_id', $taskId)->update([
                'status'      => 'success',
                'mock'        => !empty($stats['mock']) ? 1 : 0,
                'stats'       => json_encode($stats, JSON_UNESCAPED_UNICODE),
                'finished_at' => $finishedAt,
                'updated_at'  => $finishedAt,
            ]);
            $metrics = $this->writeFinanceStats($bizDate);
            (new AuditService())->write(
                $actorId,
                'reconcile.run',
                'reconcile_task',
                (string) $taskId,
                null,
                [
                    'provider' => $provider,
                    'biz_date' => $bizDate,
                    'attempt'  => $attempt,
                    'status'   => 'success',
                    'diff_inserted' => (int) ($stats['diff_inserted'] ?? 0),
                    'metrics'  => $metrics,
                ]
            );

            return [
                'task_id'  => $taskId,
                'provider' => $provider,
                'biz_date' => $bizDate,
                'attempt'  => $attempt,
                'status'   => 'success',
                'mock'     => !empty($stats['mock']),
                'stats'    => $stats,
                'metrics'  => $metrics,
            ];
        } catch (\Throwable $e) {
            $finishedAt = date('Y-m-d H:i:s');
            Db::table('reconcile_task')->where('task_id', $taskId)->update([
                'status'        => 'failed',
                'error_message' => mb_substr($e->getMessage(), 0, 255),
                'finished_at'   => $finishedAt,
                'updated_at'    => $finishedAt,
            ]);
            (new AuditService())->write(
                $actorId,
                'reconcile.run',
                'reconcile_task',
                (string) $taskId,
                null,
                ['provider' => $provider, 'biz_date' => $bizDate, 'attempt' => $attempt, 'status' => 'failed']
            );
            throw $e;
        }
    }

    /**
     * 差异重试：仅 pending 差异可重试；按差异的 biz_date 重跑对账并记录 reconcile_diff_retry。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function retryDiff(int $diffId, array $data, array $context): array
    {
        $diff = Db::table('pay_reconcile_diff')->where('diff_id', $diffId)->find();
        if ($diff === null) {
            throw new BusinessException(404, 40401, '对账差异不存在');
        }
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        if ((string) $diff['status'] !== 'pending') {
            throw new BusinessException(409, 40902, '仅 pending 差异可重试');
        }

        $adminId = (int) ($context['admin']['admin_id'] ?? 0);
        $provider = (string) $diff['provider'];
        $bizDate = (string) $diff['biz_date'];
        $attempt = ((int) Db::table('reconcile_diff_retry')->where('diff_id', $diffId)->max('attempt')) + 1;
        $now = date('Y-m-d H:i:s');
        $retryId = (int) Db::table('reconcile_diff_retry')->insertGetId([
            'diff_id'      => $diffId,
            'provider'     => $provider,
            'biz_date'     => $bizDate,
            'attempt'      => $attempt,
            'status'       => 'running',
            'note'         => '',
            'triggered_by' => $adminId,
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);

        try {
            $result = $this->runDaily($bizDate, $provider, $adminId);
            $finishedAt = date('Y-m-d H:i:s');
            Db::table('reconcile_diff_retry')->where('retry_id', $retryId)->update([
                'status'     => 'success',
                'note'       => 'rerun reconcile success',
                'updated_at' => $finishedAt,
            ]);
            (new AuditService())->write(
                $adminId,
                'reconcile.retry',
                'pay_reconcile_diff',
                (string) $diffId,
                ['status' => (string) $diff['status'], 'biz_date' => $bizDate],
                ['attempt' => $attempt, 'task_id' => (int) $result['task_id'], 'status' => 'success']
            );

            return [
                'diff_id'       => $diffId,
                'provider'      => $provider,
                'biz_date'      => $bizDate,
                'attempt'       => $attempt,
                'retry_count'   => (int) Db::table('reconcile_diff_retry')->where('diff_id', $diffId)->count(),
                'last_retry_at' => TimeFormat::rfc3339($finishedAt),
                'task'          => $result,
            ];
        } catch (\Throwable $e) {
            $finishedAt = date('Y-m-d H:i:s');
            Db::table('reconcile_diff_retry')->where('retry_id', $retryId)->update([
                'status'     => 'failed',
                'note'       => mb_substr($e->getMessage(), 0, 255),
                'updated_at' => $finishedAt,
            ]);
            (new AuditService())->write(
                $adminId,
                'reconcile.retry',
                'pay_reconcile_diff',
                (string) $diffId,
                ['status' => (string) $diff['status'], 'biz_date' => $bizDate],
                ['attempt' => $attempt, 'status' => 'failed']
            );
            throw new BusinessException(500, 50000, '对账重试失败');
        }
    }

    /**
     * 写资金类日指标到 stat_daily（value 为整数分/计数；按唯一键 upsert，可重跑纠偏）。
     *
     * @return array<string, int>
     */
    public function writeFinanceStats(string $bizDate): array
    {
        $settleCents = 0;
        foreach (Db::table('rebate_record')
            ->where('direction', 'settle')
            ->whereRaw('DATE(`settled_at`) = ?', [$bizDate])
            ->field('rebate_amount')
            ->select()->toArray() as $row) {
            $settleCents += InputValidator::centsFromDecimal((string) ($row['rebate_amount'] ?? '0.00'));
        }

        $reversalCents = 0;
        foreach (Db::table('rebate_record')
            ->where('direction', 'reversal')
            ->whereRaw('DATE(`created_at`) = ?', [$bizDate])
            ->field('rebate_amount')
            ->select()->toArray() as $row) {
            $reversalCents += InputValidator::centsFromDecimal((string) ($row['rebate_amount'] ?? '0.00'));
        }

        $withdrawRows = Db::table('withdraw_apply')
            ->where('status', 'succeeded')
            ->whereRaw('DATE(`paid_at`) = ?', [$bizDate])
            ->field('actual_amount')
            ->select()->toArray();
        $withdrawCents = 0;
        foreach ($withdrawRows as $row) {
            $withdrawCents += InputValidator::centsFromDecimal((string) ($row['actual_amount'] ?? '0.00'));
        }
        $withdrawCount = count($withdrawRows);
        $withdrawPending = (int) Db::table('withdraw_apply')
            ->whereIn('status', ['pending_review', 'approved', 'paying'])
            ->count();

        $metrics = [
            'rebate_settle_amount_cents'    => $settleCents,
            'rebate_reversal_amount_cents'  => $reversalCents,
            'withdraw_succeeded_amount_cents' => $withdrawCents,
            'withdraw_succeeded_count'      => $withdrawCount,
            'withdraw_pending_count'        => $withdrawPending,
        ];
        $now = date('Y-m-d H:i:s');
        foreach ($metrics as $metric => $value) {
            $sql = "INSERT INTO `stat_daily` (`stat_date`, `metric`, `dimension`, `dimension_key`, `value`, `created_at`, `updated_at`) "
                . "VALUES (?, ?, '', '', ?, ?, ?) "
                . "ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = VALUES(`updated_at`)";
            Db::execute($sql, [$bizDate, $metric, (int) $value, $now, $now]);
        }

        return $metrics;
    }

    /**
     * @return array{retry_count: int, last_retry_at: ?string, last_status: ?string}
     */
    public function retryInfo(int $diffId): array
    {
        $count = (int) Db::table('reconcile_diff_retry')->where('diff_id', $diffId)->count();
        $last = Db::table('reconcile_diff_retry')->where('diff_id', $diffId)->order('retry_id', 'desc')->find();
        if ($last === null) {
            return ['retry_count' => 0, 'last_retry_at' => null, 'last_status' => null];
        }

        return [
            'retry_count'   => $count,
            'last_retry_at' => TimeFormat::rfc3339((string) $last['updated_at']),
            'last_status'   => (string) $last['status'],
        ];
    }

    private function isValidDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $value);

        return $dt !== false && $dt->format('Y-m-d') === $value;
    }
}
