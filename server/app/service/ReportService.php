<?php
declare(strict_types=1);

namespace app\service;

use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 管理端报表（contracts/admin.yaml，含日报）：
 * - GET /reports/overview：日期范围概览指标（Asia/Shanghai 自然日，最大跨度 366 天）
 * - GET /reports/trends：按日/周/月趋势（优先 stat_daily，缺失日期实时补算）
 * - GET /reports/export：CSV 导出（非 Envelope 例外，单次上限 50000 行，写 report.export 审计）
 * - GET /reports/daily：日报（业务/资金/对账/版权/运维，优先 stat_daily，缺失实时补算）
 * - GET /reports/daily/export：日报 CSV 导出（非 Envelope 例外，写 report.daily_export 审计）
 * 金额一律整数分返回；统计口径按推荐方案 A（已支付计入收入，退款/关闭单独计数不冲减）。
 */
class ReportService
{
    public const TIMEZONE = 'Asia/Shanghai';
    public const MAX_RANGE_DAYS = 366;
    public const EXPORT_LIMIT = 50000;

    public const METRICS = [
        'resources_created',
        'resources_published',
        'orders_paid_count',
        'orders_paid_amount_cents',
        'memberships_activated',
        'imports_succeeded',
        'imports_failed',
        'links_invalid',
        'users_new',
        'rebate_settle_amount_cents',
        'rebate_reversal_amount_cents',
        'withdraw_succeeded_amount_cents',
        'withdraw_succeeded_count',
        'withdraw_pending_count',
    ];

    public const DAILY_BUSINESS_METRICS = [
        'resources_created',
        'resources_published',
        'users_new',
        'orders_paid_count',
        'orders_paid_amount_cents',
        'memberships_activated',
        'imports_succeeded',
        'imports_failed',
        'links_invalid',
    ];

    public const DAILY_FINANCE_METRICS = [
        'rebate_settle_amount_cents',
        'rebate_reversal_amount_cents',
        'withdraw_succeeded_amount_cents',
        'withdraw_succeeded_count',
        'withdraw_pending_count',
    ];

    public const GRANULARITIES = ['day', 'week', 'month'];
    public const REPORT_TYPES = ['resources', 'orders', 'membership', 'links', 'imports', 'biji'];

    public const ORDER_STATUSES = ['created', 'paid', 'fulfilled', 'closed', 'refunding', 'refunded'];
    public const RESOURCE_STATUSES = ['draft', 'published', 'offline', 'takedown_pending', 'takedown', 'blocked'];
    public const ENTITLEMENT_STATUSES = ['active', 'expired', 'revoked'];
    public const KNOWLEDGE_STATUSES = ['active', 'archived'];
    public const LINK_STATUSES = ['valid', 'invalid', 'expired', 'removed'];
    public const JOB_STATUSES = ['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled'];

    public const IMPORT_JOB_TYPES = ['resource_import', 'biji_import'];
    public const ASYNC_JOB_TYPES = ['resource_import', 'biji_import', 'link_check', 'stat_daily_rollup'];
    public const IMPORT_BACKLOG_THRESHOLD_KEY = 'import_backlog_threshold';
    public const DEFAULT_IMPORT_BACKLOG_THRESHOLD = 500;

    /**
     * 概览指标：实时聚合 + stat_daily（金额整数分，日期按 Asia/Shanghai 自然日）。
     *
     * @return array<string, mixed>
     */
    public function overview(mixed $dateFrom = null, mixed $dateTo = null): array
    {
        $today = $this->today();
        $from = $this->isBlank($dateFrom) ? $today : $this->parseDate($dateFrom, 'date_from');
        $to = $this->isBlank($dateTo) ? $today : $this->parseDate($dateTo, 'date_to');
        $this->assertDateRange($from, $to, true);

        $fromDt = $from . ' 00:00:00';
        $toDt = $to . ' 23:59:59';
        $now = date('Y-m-d H:i:s');

        // 资源：当前状态快照 + 外链状态（extra 解析，避免依赖 JSON 函数差异）
        $resource = [
            'total'            => 0,
            'published'        => 0,
            'draft'            => 0,
            'offline'          => 0,
            'takedown'         => 0,
            'link_only'        => 0,
            'link_invalid'     => 0,
            'link_expiring_7d' => 0,
        ];
        $statusRows = Db::query(
            'SELECT `status`, COUNT(*) AS c FROM `resource` GROUP BY `status`'
        );
        foreach ($statusRows as $row) {
            $count = (int) ($row['c'] ?? 0);
            $status = (string) ($row['status'] ?? '');
            $resource['total'] += $count;
            if (array_key_exists($status, $resource) && $status !== 'total' && $status !== 'link_only'
                && $status !== 'link_invalid' && $status !== 'link_expiring_7d') {
                $resource[$status] += $count;
            }
        }
        $resource['link_only'] = (int) Db::table('resource')->where('storage_kind', 'link_only')->count();
        $nowTs = time();
        $expireLimitTs = $nowTs + 7 * 86400;
        $linkRows = Db::table('resource')
            ->field('extra')
            ->where('storage_kind', 'link_only')
            ->select()
            ->toArray();
        foreach ($linkRows as $row) {
            $extra = $this->decodeExtra($row['extra'] ?? null);
            if ((string) ($extra['link_status'] ?? '') === 'invalid') {
                $resource['link_invalid']++;
            }
            $expireAt = (string) ($extra['link_expire_at'] ?? '');
            if ($expireAt !== '') {
                $ts = strtotime($expireAt);
                if ($ts !== false && $ts >= $nowTs && $ts <= $expireLimitTs) {
                    $resource['link_expiring_7d']++;
                }
            }
        }

        // 用户
        $users = [
            'total'         => (int) Db::table('user')->count(),
            'new_in_range'  => (int) Db::table('user')
                ->where('created_at', '>=', $fromDt)
                ->where('created_at', '<=', $toDt)
                ->count(),
        ];

        // 订单/支付：收入仅统计 payment_record.status=success 且 paid_at 归属范围；
        // 退款/关闭为订单状态单独计数，不冲减已支付金额（推荐方案 A）。
        $paymentRows = Db::table('payment_record')
            ->field('order_id, provider, amount')
            ->where('status', 'success')
            ->where('paid_at', '>=', $fromDt)
            ->where('paid_at', '<=', $toDt)
            ->select()
            ->toArray();
        $paidOrderIds = [];
        $paidAmountCents = 0;
        $wechatCents = 0;
        $alipayCents = 0;
        foreach ($paymentRows as $row) {
            $orderId = (int) ($row['order_id'] ?? 0);
            if ($orderId > 0) {
                $paidOrderIds[$orderId] = true;
            }
            $cents = InputValidator::centsFromDecimal((string) ($row['amount'] ?? '0.00'));
            $paidAmountCents += $cents;
            $provider = (string) ($row['provider'] ?? '');
            if ($provider === 'wechat') {
                $wechatCents += $cents;
            } elseif ($provider === 'alipay') {
                $alipayCents += $cents;
            }
        }

        $orderStatusRows = Db::query(
            'SELECT `status`, COUNT(*) AS c FROM `order` WHERE `created_at` >= ? AND `created_at` <= ? GROUP BY `status`',
            [$fromDt, $toDt]
        );
        $orderStatusCounts = [];
        foreach ($orderStatusRows as $row) {
            $orderStatusCounts[(string) ($row['status'] ?? '')] = (int) ($row['c'] ?? 0);
        }

        $orders = [
            'paid_count'        => count($paidOrderIds),
            'paid_amount_cents' => $paidAmountCents,
            'refunding_count'   => $orderStatusCounts['refunding'] ?? 0,
            'refunded_count'    => $orderStatusCounts['refunded'] ?? 0,
            'closed_count'      => $orderStatusCounts['closed'] ?? 0,
        ];
        $payments = [
            'wechat_paid_amount_cents' => $wechatCents,
            'alipay_paid_amount_cents' => $alipayCents,
        ];

        // 会员/权益：活跃会员按当前有效 membership 权益去重；激活按范围内新增有效权益计数
        $activeUserIds = Db::table('entitlement')
            ->where('source_type', 'membership')
            ->where('status', 'active')
            ->whereRaw('(`expire_at` IS NULL OR `expire_at` > ?)', [$now])
            ->column('user_id');
        $activeUserMap = [];
        foreach ($activeUserIds as $uid) {
            $activeUserMap[(int) $uid] = true;
        }
        $membership = [
            'active_count'        => count($activeUserMap),
            'activated_in_range'  => (int) Db::table('entitlement')
                ->where('source_type', 'membership')
                ->where('status', 'active')
                ->whereRaw('(`expire_at` IS NULL OR `expire_at` > ?)', [$now])
                ->where('granted_at', '>=', $fromDt)
                ->where('granted_at', '<=', $toDt)
                ->count(),
        ];

        // 导入积压（推荐方案 A：覆盖异步任务类型）
        $threshold = $this->backlogThreshold();
        $pendingJobs = (int) Db::table('job')
            ->whereIn('job_type', self::ASYNC_JOB_TYPES)
            ->where('status', 'pending')
            ->count();
        $runningJobs = (int) Db::table('job')
            ->whereIn('job_type', self::ASYNC_JOB_TYPES)
            ->where('status', 'running')
            ->count();
        $failed24h = (int) Db::table('job')
            ->whereIn('job_type', self::ASYNC_JOB_TYPES)
            ->whereIn('status', ['failed', 'partial_failed'])
            ->where('updated_at', '>=', date('Y-m-d H:i:s', time() - 86400))
            ->count();
        $imports = [
            'pending_jobs'       => $pendingJobs,
            'running_jobs'       => $runningJobs,
            'failed_jobs_24h'    => $failed24h,
            'backlog_exceeded'   => ($pendingJobs > $threshold) || ($runningJobs > $threshold),
            'backlog_threshold'  => $threshold,
        ];

        // 得到大脑素材
        $knowledgeTotal = (int) Db::table('knowledge_item')->count();
        $lastImportAt = null;
        $lastFetched = Db::table('knowledge_item')
            ->whereNotNull('fetched_at')
            ->order('fetched_at', 'desc')
            ->value('fetched_at');
        if ($lastFetched !== null && (string) $lastFetched !== '') {
            $lastImportAt = TimeFormat::rfc3339((string) $lastFetched);
        } else {
            $lastJobAt = Db::table('job')
                ->where('job_type', 'biji_import')
                ->where('status', 'success')
                ->order('updated_at', 'desc')
                ->value('updated_at');
            if ($lastJobAt !== null && (string) $lastJobAt !== '') {
                $lastImportAt = TimeFormat::rfc3339((string) $lastJobAt);
            }
        }
        $biji = [
            'knowledge_items_total' => $knowledgeTotal,
            'last_import_at'        => $lastImportAt,
        ];

        $reconcilePending = (int) Db::table('pay_reconcile_diff')
            ->where('status', 'pending')
            ->count();

        return [
            'date_from'         => $from,
            'date_to'           => $to,
            'timezone'          => self::TIMEZONE,
            'generated_at'      => TimeFormat::rfc3339(date('Y-m-d H:i:s')),
            'resources'         => $resource,
            'users'             => $users,
            'orders'            => $orders,
            'membership'        => $membership,
            'payments'          => $payments,
            'imports'           => $imports,
            'biji'              => $biji,
            'reconcile_pending' => $reconcilePending,
        ];
    }

    /**
     * 趋势指标：metrics 1..5 个，粒度 day/week/month，优先 stat_daily，缺失日期实时补算。
     *
     * @return array<string, mixed>
     */
    public function trends(
        mixed $metricsRaw = null,
        mixed $granularityRaw = null,
        mixed $dateFrom = null,
        mixed $dateTo = null
    ): array {
        $metrics = $this->parseMetrics($metricsRaw);
        $granularity = $this->parseGranularity($granularityRaw);

        $tz = $this->timezone();
        $today = $this->today();
        $defaultFrom = (new \DateTimeImmutable('now', $tz))->modify('-30 days')->format('Y-m-d');
        $from = $this->isBlank($dateFrom) ? $defaultFrom : $this->parseDate($dateFrom, 'date_from');
        $to = $this->isBlank($dateTo) ? $today : $this->parseDate($dateTo, 'date_to');
        $this->assertDateRange($from, $to, true);

        $daily = $this->realtimeDailyMetrics($metrics, $from, $to);
        $daily = $this->applyStatDailyOverride($metrics, $from, $to, $daily);

        $buckets = [];
        $current = new \DateTimeImmutable($from, $tz);
        $end = new \DateTimeImmutable($to, $tz);
        while ($current <= $end) {
            $date = $current->format('Y-m-d');
            $bucket = $this->bucketKey($date, $granularity, $tz);
            if (!isset($buckets[$bucket])) {
                $buckets[$bucket] = array_fill_keys($metrics, 0);
            }
            foreach ($metrics as $metric) {
                $buckets[$bucket][$metric] += (int) ($daily[$metric][$date] ?? 0);
            }
            $current = $current->modify('+1 day');
        }
        ksort($buckets);

        $list = [];
        foreach ($buckets as $bucketDate => $values) {
            $ordered = [];
            foreach ($metrics as $metric) {
                $ordered[$metric] = (int) ($values[$metric] ?? 0);
            }
            $list[] = [
                'date'   => $bucketDate,
                'values' => $ordered,
            ];
        }

        return [
            'date_from'   => $from,
            'date_to'     => $to,
            'granularity' => $granularity,
            'timezone'    => self::TIMEZONE,
            'metrics'     => $metrics,
            'list'        => $list,
        ];
    }

    /**
     * CSV 导出：返回 filename/content 等，由控制器以非 Envelope 流输出；成功写 report.export 审计。
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function export(
        mixed $reportRaw = null,
        mixed $dateFrom = null,
        mixed $dateTo = null,
        mixed $statusRaw = null,
        array $context = []
    ): array {
        if (!is_string($reportRaw) || trim($reportRaw) === '') {
            InputValidator::failField('report', 'report 必填');
        }
        $report = trim($reportRaw);
        if (!in_array($report, self::REPORT_TYPES, true)) {
            InputValidator::failField('report', 'report 枚举值非法', 40002);
        }

        $from = $this->isBlank($dateFrom) ? null : $this->parseDate($dateFrom, 'date_from');
        $to = $this->isBlank($dateTo) ? null : $this->parseDate($dateTo, 'date_to');
        if ($from !== null && $to !== null) {
            $this->assertDateRange($from, $to, false);
        }
        $fromDt = $from !== null ? $from . ' 00:00:00' : null;
        $toDt = $to !== null ? $to . ' 23:59:59' : null;

        $status = '';
        if (!$this->isBlank($statusRaw)) {
            if (!is_string($statusRaw)) {
                InputValidator::failField('status', 'status 必须为字符串');
            }
            $status = trim($statusRaw);
            if (mb_strlen($status) > 32) {
                InputValidator::failField('status', 'status 长度不能超过 32');
            }
            if ($status !== '' && !in_array($status, $this->exportStatuses($report), true)) {
                InputValidator::failField('status', 'status 枚举值非法', 40002);
            }
        }

        $exported = match ($report) {
            'resources'  => $this->exportResources($fromDt, $toDt, $status),
            'orders'     => $this->exportOrders($fromDt, $toDt, $status),
            'membership' => $this->exportMembership($fromDt, $toDt, $status),
            'links'      => $this->exportLinks($fromDt, $toDt, $status),
            'imports'    => $this->exportImports($fromDt, $toDt, $status),
            'biji'       => $this->exportBiji($fromDt, $toDt, $status),
            default      => ['headers' => [], 'rows' => []],
        };

        $fromLabel = $from ?? 'all';
        $toLabel = $to ?? 'all';
        $filename = "{$report}_{$fromLabel}_{$toLabel}.csv";
        $content = $this->buildCsv($exported['headers'], $exported['rows']);

        $actorId = (int) ($context['admin']['admin_id'] ?? 0);
        (new AuditService())->write(
            $actorId,
            'report.export',
            'report',
            $report,
            null,
            [
                'report'    => $report,
                'date_from' => $from,
                'date_to'   => $to,
                'status'    => $status !== '' ? $status : null,
                'row_count' => count($exported['rows']),
            ]
        );

        return [
            'report'       => $report,
            'filename'     => $filename,
            'content_type' => 'text/csv; charset=utf-8',
            'content'      => $content,
            'row_count'    => count($exported['rows']),
        ];
    }

    /**
     * 运营日报：指定业务日（Asia/Shanghai 自然日，默认昨日）聚合业务/资金/对账/版权/运维指标。
     * 业务与资金指标优先 stat_daily，缺失日期按实时口径补算；金额整数分。
     *
     * @return array<string, mixed>
     */
    public function dailyReport(mixed $dateRaw = null): array
    {
        if ($this->isBlank($dateRaw)) {
            $date = (new \DateTimeImmutable('now', $this->timezone()))->modify('-1 day')->format('Y-m-d');
        } else {
            if (!is_string($dateRaw)) {
                InputValidator::failField('date', 'date 必须为 YYYY-MM-DD 合法日期');
            }
            $date = $this->parseDate($dateRaw, 'date');
        }

        $metrics = array_merge(self::DAILY_BUSINESS_METRICS, self::DAILY_FINANCE_METRICS);
        $daily = $this->realtimeDailyMetrics($metrics, $date, $date);
        $daily = $this->applyStatDailyOverride($metrics, $date, $date, $daily);

        $business = [];
        foreach (self::DAILY_BUSINESS_METRICS as $metric) {
            $business[$metric] = (int) ($daily[$metric][$date] ?? 0);
        }
        $finance = [];
        foreach (self::DAILY_FINANCE_METRICS as $metric) {
            $finance[$metric] = (int) ($daily[$metric][$date] ?? 0);
        }

        $reconcile = [
            'tasks_total'   => (int) Db::table('reconcile_task')->where('biz_date', $date)->count(),
            'tasks_failed'  => (int) Db::table('reconcile_task')
                ->where('biz_date', $date)
                ->where('status', 'failed')
                ->count(),
            'diffs_pending' => (int) Db::table('pay_reconcile_diff')
                ->where('biz_date', $date)
                ->where('status', 'pending')
                ->count(),
            'diffs_created' => (int) Db::table('pay_reconcile_diff')->where('biz_date', $date)->count(),
        ];

        $copyright = $this->copyrightStats($date);
        $ops = [
            'alerts'           => 0,
            'slow_query_count' => null,
        ];

        return [
            'report_date'  => $date,
            'timezone'     => self::TIMEZONE,
            'generated_at' => TimeFormat::rfc3339(date('Y-m-d H:i:s')),
            'business'     => $business,
            'finance'      => $finance,
            'reconcile'    => $reconcile,
            'copyright'    => $copyright,
            'ops'          => $ops,
        ];
    }

    /**
     * 日报 CSV 导出：返回 filename/content 等，由控制器以非 Envelope 流输出；成功写 report.daily_export 审计。
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function dailyExport(mixed $dateRaw = null, array $context = []): array
    {
        $report = $this->dailyReport($dateRaw);
        $date = (string) $report['report_date'];

        $headers = ['report_date', 'section', 'metric', 'value'];
        $rows = [];
        foreach ([
            'business'  => $report['business'],
            'finance'   => $report['finance'],
            'reconcile' => $report['reconcile'],
            'copyright' => $report['copyright'],
            'ops'       => $report['ops'],
        ] as $section => $values) {
            foreach ($values as $metric => $value) {
                $rows[] = [$date, $section, $metric, $value === null ? '' : $value];
            }
        }
        if (count($rows) > self::EXPORT_LIMIT) {
            InputValidator::failField('report', '导出行数超过上限 ' . self::EXPORT_LIMIT);
        }

        $filename = "daily_report_{$date}.csv";
        $content = $this->buildCsv($headers, $rows);
        $actorId = (int) ($context['admin']['admin_id'] ?? 0);
        (new AuditService())->write(
            $actorId,
            'report.daily_export',
            'report',
            'daily',
            null,
            [
                'report'      => 'daily',
                'report_date' => $date,
                'row_count'   => count($rows),
            ]
        );

        return [
            'report'       => 'daily',
            'report_date'  => $date,
            'filename'     => $filename,
            'content_type' => 'text/csv; charset=utf-8',
            'content'      => $content,
            'row_count'    => count($rows),
        ];
    }

    /**
     * @param string[] $metrics
     * @return array<string, array<string, int>>
     */
    private function realtimeDailyMetrics(array $metrics, string $from, string $to): array
    {
        $fromDt = $from . ' 00:00:00';
        $toDt = $to . ' 23:59:59';
        $now = date('Y-m-d H:i:s');
        $metrics = array_values(array_unique($metrics));
        $out = [];
        foreach ($metrics as $metric) {
            $out[$metric] = [];
        }

        foreach ($metrics as $metric) {
            $map = [];
            switch ($metric) {
                case 'resources_created':
                    $map = $this->groupCount(
                        'SELECT DATE(`created_at`) AS d, COUNT(*) AS c FROM `resource` WHERE `created_at` >= ? AND `created_at` <= ? GROUP BY DATE(`created_at`)',
                        [$fromDt, $toDt]
                    );
                    break;
                case 'resources_published':
                    $map = $this->groupCount(
                        "SELECT DATE(`updated_at`) AS d, COUNT(DISTINCT `resource_id`) AS c FROM `publish_task` WHERE `status` = 'success' AND `updated_at` >= ? AND `updated_at` <= ? GROUP BY DATE(`updated_at`)",
                        [$fromDt, $toDt]
                    );
                    break;
                case 'orders_paid_count':
                    $map = $this->groupCount(
                        "SELECT DATE(`paid_at`) AS d, COUNT(DISTINCT `order_id`) AS c FROM `payment_record` WHERE `status` = 'success' AND `paid_at` >= ? AND `paid_at` <= ? GROUP BY DATE(`paid_at`)",
                        [$fromDt, $toDt]
                    );
                    break;
                case 'orders_paid_amount_cents':
                    $map = $this->groupCount(
                        "SELECT DATE(`paid_at`) AS d, CAST(ROUND(SUM(`amount`) * 100, 0) AS SIGNED) AS c FROM `payment_record` WHERE `status` = 'success' AND `paid_at` >= ? AND `paid_at` <= ? GROUP BY DATE(`paid_at`)",
                        [$fromDt, $toDt]
                    );
                    break;
                case 'memberships_activated':
                    $map = $this->groupCount(
                        "SELECT DATE(`granted_at`) AS d, COUNT(*) AS c FROM `entitlement` WHERE `source_type` = 'membership' AND `status` = 'active' AND (`expire_at` IS NULL OR `expire_at` > ?) AND `granted_at` >= ? AND `granted_at` <= ? GROUP BY DATE(`granted_at`)",
                        [$now, $fromDt, $toDt]
                    );
                    break;
                case 'imports_succeeded':
                    $placeholders = implode(',', array_fill(0, count(self::IMPORT_JOB_TYPES), '?'));
                    $map = $this->groupCount(
                        "SELECT DATE(`updated_at`) AS d, COUNT(*) AS c FROM `job` WHERE `job_type` IN ({$placeholders}) AND `status` = 'success' AND `updated_at` >= ? AND `updated_at` <= ? GROUP BY DATE(`updated_at`)",
                        array_merge(self::IMPORT_JOB_TYPES, [$fromDt, $toDt])
                    );
                    break;
                case 'imports_failed':
                    $placeholders = implode(',', array_fill(0, count(self::IMPORT_JOB_TYPES), '?'));
                    $map = $this->groupCount(
                        "SELECT DATE(`updated_at`) AS d, COUNT(*) AS c FROM `job` WHERE `job_type` IN ({$placeholders}) AND `status` IN ('failed', 'partial_failed') AND `updated_at` >= ? AND `updated_at` <= ? GROUP BY DATE(`updated_at`)",
                        array_merge(self::IMPORT_JOB_TYPES, [$fromDt, $toDt])
                    );
                    break;
                case 'links_invalid':
                    $rows = Db::table('resource')
                        ->field('extra, updated_at')
                        ->where('storage_kind', 'link_only')
                        ->where('updated_at', '>=', $fromDt)
                        ->where('updated_at', '<=', $toDt)
                        ->select()
                        ->toArray();
                    foreach ($rows as $row) {
                        $extra = $this->decodeExtra($row['extra'] ?? null);
                        if ((string) ($extra['link_status'] ?? '') === 'invalid') {
                            $date = substr((string) ($row['updated_at'] ?? ''), 0, 10);
                            if ($date !== '') {
                                $map[$date] = ($map[$date] ?? 0) + 1;
                            }
                        }
                    }
                    break;
                case 'users_new':
                    $map = $this->groupCount(
                        'SELECT DATE(`created_at`) AS d, COUNT(*) AS c FROM `user` WHERE `created_at` >= ? AND `created_at` <= ? GROUP BY DATE(`created_at`)',
                        [$fromDt, $toDt]
                    );
                    break;
                case 'rebate_settle_amount_cents':
                    $map = $this->groupCount(
                        "SELECT DATE(`settled_at`) AS d, CAST(ROUND(SUM(`rebate_amount`) * 100, 0) AS SIGNED) AS c FROM `rebate_record` WHERE `direction` = 'settle' AND `settled_at` >= ? AND `settled_at` <= ? GROUP BY DATE(`settled_at`)",
                        [$fromDt, $toDt]
                    );
                    break;
                case 'rebate_reversal_amount_cents':
                    $map = $this->groupCount(
                        "SELECT DATE(`created_at`) AS d, CAST(ROUND(SUM(`rebate_amount`) * 100, 0) AS SIGNED) AS c FROM `rebate_record` WHERE `direction` = 'reversal' AND `created_at` >= ? AND `created_at` <= ? GROUP BY DATE(`created_at`)",
                        [$fromDt, $toDt]
                    );
                    break;
                case 'withdraw_succeeded_amount_cents':
                    $map = $this->groupCount(
                        "SELECT DATE(`paid_at`) AS d, CAST(ROUND(SUM(`actual_amount`) * 100, 0) AS SIGNED) AS c FROM `withdraw_apply` WHERE `status` = 'succeeded' AND `paid_at` >= ? AND `paid_at` <= ? GROUP BY DATE(`paid_at`)",
                        [$fromDt, $toDt]
                    );
                    break;
                case 'withdraw_succeeded_count':
                    $map = $this->groupCount(
                        "SELECT DATE(`paid_at`) AS d, COUNT(*) AS c FROM `withdraw_apply` WHERE `status` = 'succeeded' AND `paid_at` >= ? AND `paid_at` <= ? GROUP BY DATE(`paid_at`)",
                        [$fromDt, $toDt]
                    );
                    break;
                case 'withdraw_pending_count':
                    $map[$to] = (int) Db::table('withdraw_apply')
                        ->whereIn('status', ['pending_review', 'approved', 'paying'])
                        ->count();
                    break;
            }
            $out[$metric] = $map;
        }

        return $out;
    }

    /**
     * stat_daily 优先：范围/指标存在汇总值的日期用汇总值，缺失日期保留实时补算值。
     *
     * @param string[] $metrics
     * @param array<string, array<string, int>> $daily
     * @return array<string, array<string, int>>
     */
    private function applyStatDailyOverride(array $metrics, string $from, string $to, array $daily): array
    {
        $rows = Db::table('stat_daily')
            ->field('stat_date, metric, value')
            ->whereIn('metric', $metrics)
            ->where('dimension', '')
            ->where('dimension_key', '')
            ->where('stat_date', '>=', $from)
            ->where('stat_date', '<=', $to)
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $metric = (string) ($row['metric'] ?? '');
            if (!in_array($metric, $metrics, true)) {
                continue;
            }
            $date = substr((string) ($row['stat_date'] ?? ''), 0, 10);
            if ($date === '') {
                continue;
            }
            $daily[$metric][$date] = (int) ($row['value'] ?? 0);
        }

        return $daily;
    }

    /**
     * @param array<int, mixed> $bindings
     * @return array<string, int>
     */
    private function groupCount(string $sql, array $bindings): array
    {
        $rows = Db::query($sql, $bindings);
        $map = [];
        foreach ($rows as $row) {
            $date = (string) ($row['d'] ?? '');
            if ($date !== '') {
                $map[$date] = (int) ($row['c'] ?? 0);
            }
        }

        return $map;
    }

    /**
     * @return array{headers: string[], rows: array<int, array<int, mixed>>}
     */
    private function exportResources(?string $fromDt, ?string $toDt, string $status): array
    {
        $headers = [
            'resource_id', 'type', 'title', 'status', 'storage_kind', 'is_paid',
            'price_cents', 'link_status', 'created_at', 'updated_at',
        ];
        $build = function (bool $forCount = false) use ($fromDt, $toDt, $status) {
            $query = Db::table('resource');
            if (!$forCount) {
                $query->field(
                    'resource_id, type, title, status, storage_kind, is_paid, price, extra, created_at, updated_at'
                );
            }
            $this->applyDateRange($query, 'created_at', $fromDt, $toDt);
            if ($status !== '') {
                $query->where('status', $status);
            }
            return $query;
        };

        return $this->collectExport($build, $headers, function (array $row): array {
            $extra = $this->decodeExtra($row['extra'] ?? null);
            return [
                (int) ($row['resource_id'] ?? 0),
                (string) ($row['type'] ?? ''),
                (string) ($row['title'] ?? ''),
                (string) ($row['status'] ?? ''),
                (string) ($row['storage_kind'] ?? ''),
                (int) ($row['is_paid'] ?? 0),
                InputValidator::centsFromDecimal((string) ($row['price'] ?? '0.00')),
                (string) ($extra['link_status'] ?? ''),
                (string) ($row['created_at'] ?? ''),
                (string) ($row['updated_at'] ?? ''),
            ];
        });
    }

    /**
     * @return array{headers: string[], rows: array<int, array<int, mixed>>}
     */
    private function exportOrders(?string $fromDt, ?string $toDt, string $status): array
    {
        $headers = [
            'order_id', 'order_no', 'user_id', 'biz_type', 'biz_id',
            'status', 'amount_cents', 'created_at', 'updated_at',
        ];
        $build = function (bool $forCount = false) use ($fromDt, $toDt, $status) {
            $query = Db::table('order');
            if (!$forCount) {
                $query->field(
                    'order_id, order_no, user_id, biz_type, biz_id, status, amount, created_at, updated_at'
                );
            }
            $this->applyDateRange($query, 'created_at', $fromDt, $toDt);
            if ($status !== '') {
                $query->where('status', $status);
            }
            return $query;
        };

        return $this->collectExport($build, $headers, function (array $row): array {
            return [
                (int) ($row['order_id'] ?? 0),
                (string) ($row['order_no'] ?? ''),
                (int) ($row['user_id'] ?? 0),
                (string) ($row['biz_type'] ?? ''),
                (int) ($row['biz_id'] ?? 0),
                (string) ($row['status'] ?? ''),
                InputValidator::centsFromDecimal((string) ($row['amount'] ?? '0.00')),
                (string) ($row['created_at'] ?? ''),
                (string) ($row['updated_at'] ?? ''),
            ];
        });
    }

    /**
     * @return array{headers: string[], rows: array<int, array<int, mixed>>}
     */
    private function exportMembership(?string $fromDt, ?string $toDt, string $status): array
    {
        $headers = [
            'entitlement_id', 'user_id', 'resource_id', 'source_type', 'source_id',
            'status', 'granted_at', 'expire_at', 'version', 'updated_at',
        ];
        $build = function (bool $forCount = false) use ($fromDt, $toDt, $status) {
            $query = Db::table('entitlement');
            if (!$forCount) {
                $query->field(
                    'entitlement_id, user_id, resource_id, source_type, source_id, status, granted_at, expire_at, version, updated_at'
                );
            }
            $this->applyDateRange($query, 'granted_at', $fromDt, $toDt);
            if ($status !== '') {
                $query->where('status', $status);
            }
            return $query;
        };

        return $this->collectExport($build, $headers, function (array $row): array {
            return [
                (int) ($row['entitlement_id'] ?? 0),
                (int) ($row['user_id'] ?? 0),
                (int) ($row['resource_id'] ?? 0),
                (string) ($row['source_type'] ?? ''),
                (int) ($row['source_id'] ?? 0),
                (string) ($row['status'] ?? ''),
                (string) ($row['granted_at'] ?? ''),
                (string) ($row['expire_at'] ?? ''),
                (int) ($row['version'] ?? 0),
                (string) ($row['updated_at'] ?? ''),
            ];
        });
    }

    /**
     * @return array{headers: string[], rows: array<int, array<int, mixed>>}
     */
    private function exportLinks(?string $fromDt, ?string $toDt, string $status): array
    {
        // 外链导出仅输出巡检状态字段，不导出 link_url/link_code（脱敏边界）
        $headers = [
            'resource_id', 'title', 'status', 'link_status', 'link_expire_at',
            'last_checked_at', 'last_http_status', 'fail_count', 'last_error', 'updated_at',
        ];
        $build = function (bool $forCount = false) use ($fromDt, $toDt, $status) {
            $query = Db::table('resource')->where('storage_kind', 'link_only');
            if (!$forCount) {
                $query->field('resource_id, title, status, extra, updated_at');
            }
            $this->applyDateRange($query, 'updated_at', $fromDt, $toDt);
            if ($status !== '') {
                $query->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(`extra`, '$.link_status')) = ?", [$status]);
            }
            return $query;
        };

        return $this->collectExport($build, $headers, function (array $row): array {
            $extra = $this->decodeExtra($row['extra'] ?? null);
            return [
                (int) ($row['resource_id'] ?? 0),
                (string) ($row['title'] ?? ''),
                (string) ($row['status'] ?? ''),
                (string) ($extra['link_status'] ?? ''),
                (string) ($extra['link_expire_at'] ?? ''),
                (string) ($extra['last_checked_at'] ?? ''),
                isset($extra['last_http_status']) && $extra['last_http_status'] !== ''
                    ? (int) $extra['last_http_status']
                    : '',
                (int) ($extra['fail_count'] ?? 0),
                (string) ($extra['last_error'] ?? ''),
                (string) ($row['updated_at'] ?? ''),
            ];
        });
    }

    /**
     * @return array{headers: string[], rows: array<int, array<int, mixed>>}
     */
    private function exportImports(?string $fromDt, ?string $toDt, string $status): array
    {
        $headers = [
            'job_id', 'job_type', 'status', 'total_count', 'success_count',
            'failed_count', 'created_by', 'created_at', 'updated_at',
        ];
        $build = function (bool $forCount = false) use ($fromDt, $toDt, $status) {
            $query = Db::table('job')->whereIn('job_type', self::IMPORT_JOB_TYPES);
            if (!$forCount) {
                $query->field(
                    'job_id, job_type, status, total_count, success_count, failed_count, created_by, created_at, updated_at'
                );
            }
            $this->applyDateRange($query, 'created_at', $fromDt, $toDt);
            if ($status !== '') {
                $query->where('status', $status);
            }
            return $query;
        };

        return $this->collectExport($build, $headers, function (array $row): array {
            return [
                (int) ($row['job_id'] ?? 0),
                (string) ($row['job_type'] ?? ''),
                (string) ($row['status'] ?? ''),
                (int) ($row['total_count'] ?? 0),
                (int) ($row['success_count'] ?? 0),
                (int) ($row['failed_count'] ?? 0),
                (int) ($row['created_by'] ?? 0),
                (string) ($row['created_at'] ?? ''),
                (string) ($row['updated_at'] ?? ''),
            ];
        });
    }

    /**
     * @return array{headers: string[], rows: array<int, array<int, mixed>>}
     */
    private function exportBiji(?string $fromDt, ?string $toDt, string $status): array
    {
        $headers = [
            'knowledge_id', 'note_id', 'knowledge_base_id', 'directory_id', 'title',
            'status', 'source', 'note_updated_at', 'fetched_at', 'created_at', 'updated_at',
        ];
        $build = function (bool $forCount = false) use ($fromDt, $toDt, $status) {
            $query = Db::table('knowledge_item');
            if (!$forCount) {
                $query->field(
                    'knowledge_id, note_id, knowledge_base_id, directory_id, title, status, source, note_updated_at, fetched_at, created_at, updated_at'
                );
            }
            $this->applyDateRange($query, 'created_at', $fromDt, $toDt);
            if ($status !== '') {
                $query->where('status', $status);
            }
            return $query;
        };

        return $this->collectExport($build, $headers, function (array $row): array {
            return [
                (int) ($row['knowledge_id'] ?? 0),
                (string) ($row['note_id'] ?? ''),
                (string) ($row['knowledge_base_id'] ?? ''),
                (string) ($row['directory_id'] ?? ''),
                (string) ($row['title'] ?? ''),
                (string) ($row['status'] ?? ''),
                (string) ($row['source'] ?? ''),
                (string) ($row['note_updated_at'] ?? ''),
                (string) ($row['fetched_at'] ?? ''),
                (string) ($row['created_at'] ?? ''),
                (string) ($row['updated_at'] ?? ''),
            ];
        });
    }

    /**
     * @param callable $build
     * @param string[] $headers
     * @param callable $map
     * @return array{headers: string[], rows: array<int, array<int, mixed>>}
     */
    private function collectExport(callable $build, array $headers, callable $map): array
    {
        $total = (int) $build(true)->count();
        if ($total > self::EXPORT_LIMIT) {
            InputValidator::failField('report', '导出行数超过上限 ' . self::EXPORT_LIMIT);
        }
        $rows = [];
        if ($total > 0) {
            foreach ($build(false)->limit(self::EXPORT_LIMIT)->select()->toArray() as $row) {
                $rows[] = $map($row);
            }
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function applyDateRange($query, string $column, ?string $fromDt, ?string $toDt): void
    {
        if ($fromDt !== null) {
            $query->where($column, '>=', $fromDt);
        }
        if ($toDt !== null) {
            $query->where($column, '<=', $toDt);
        }
    }

    /**
     * @param string[] $headers
     * @param array<int, array<int, mixed>> $rows
     */
    private function buildCsv(array $headers, array $rows): string
    {
        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            throw new \RuntimeException('无法创建 CSV 临时流');
        }
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $headers, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($fh, $row, ',', '"', '');
        }
        rewind($fh);
        $content = stream_get_contents($fh);
        fclose($fh);

        return $content === false ? '' : $content;
    }

    /**
     * @return string[]
     */
    private function exportStatuses(string $report): array
    {
        return match ($report) {
            'resources'  => self::RESOURCE_STATUSES,
            'orders'     => self::ORDER_STATUSES,
            'membership' => self::ENTITLEMENT_STATUSES,
            'links'      => self::LINK_STATUSES,
            'imports'    => self::JOB_STATUSES,
            'biji'       => self::KNOWLEDGE_STATUSES,
            default      => [],
        };
    }

    /**
     * @return string[]
     */
    private function parseMetrics(mixed $raw): array
    {
        if ($raw === null) {
            InputValidator::failField('metrics', 'metrics 必填');
        }
        $parts = [];
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (!is_string($item)) {
                    InputValidator::failField('metrics', 'metrics 包含非法指标', 40002);
                }
                $parts = array_merge($parts, explode(',', $item));
            }
        } elseif (is_string($raw)) {
            $parts = explode(',', $raw);
        } else {
            InputValidator::failField('metrics', 'metrics 必填');
        }
        $metrics = [];
        $seen = [];
        foreach ($parts as $part) {
            $metric = trim((string) $part);
            if ($metric === '') {
                continue;
            }
            if (!in_array($metric, self::METRICS, true)) {
                InputValidator::failField('metrics', "metrics 包含非法指标 {$metric}", 40002);
            }
            if (!isset($seen[$metric])) {
                $seen[$metric] = true;
                $metrics[] = $metric;
            }
        }
        if (count($metrics) === 0) {
            InputValidator::failField('metrics', 'metrics 必填');
        }
        if (count($metrics) > 5) {
            InputValidator::failField('metrics', 'metrics 最多 5 个指标');
        }

        return $metrics;
    }

    private function parseGranularity(mixed $raw): string
    {
        if ($raw === null || $raw === '') {
            return 'day';
        }
        if (!is_string($raw)) {
            InputValidator::failField('granularity', 'granularity 枚举值非法', 40002);
        }
        $granularity = trim($raw);
        if (!in_array($granularity, self::GRANULARITIES, true)) {
            InputValidator::failField('granularity', 'granularity 枚举值非法', 40002);
        }

        return $granularity;
    }

    private function parseDate(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            InputValidator::failField($field, "{$field} 必须为 YYYY-MM-DD 合法日期");
        }
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            InputValidator::failField($field, "{$field} 必须为 YYYY-MM-DD 合法日期");
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->timezone());
        if ($dt === false || $dt->format('Y-m-d') !== $value) {
            InputValidator::failField($field, "{$field} 必须为 YYYY-MM-DD 合法日期");
        }

        return $value;
    }

    private function assertDateRange(string $from, string $to, bool $enforceMaxDays): void
    {
        $tz = $this->timezone();
        $fromDt = new \DateTimeImmutable($from . ' 00:00:00', $tz);
        $toDt = new \DateTimeImmutable($to . ' 00:00:00', $tz);
        if ($fromDt > $toDt) {
            InputValidator::failField('date_from', 'date_from 不能晚于 date_to');
        }
        $days = (int) $fromDt->diff($toDt)->days;
        $span = $days + 1;
        if ($enforceMaxDays && $span > self::MAX_RANGE_DAYS) {
            InputValidator::failField('date_from', '日期跨度不能超过 ' . self::MAX_RANGE_DAYS . ' 天');
        }
    }

    private function bucketKey(string $date, string $granularity, \DateTimeZone $tz): string
    {
        if ($granularity === 'day') {
            return $date;
        }
        $dt = new \DateTimeImmutable($date . ' 00:00:00', $tz);
        if ($granularity === 'month') {
            return $dt->format('Y-m-01');
        }
        $dayOfWeek = (int) $dt->format('N');
        if ($dayOfWeek > 1) {
            $dt = $dt->modify('-' . ($dayOfWeek - 1) . ' days');
        }

        return $dt->format('Y-m-d');
    }

    private function backlogThreshold(): int
    {
        $value = Db::table('setting')
            ->where('key', self::IMPORT_BACKLOG_THRESHOLD_KEY)
            ->value('value');
        if ($value !== null) {
            $threshold = (int) trim((string) $value);
            if ($threshold > 0) {
                return $threshold;
            }
        }

        return self::DEFAULT_IMPORT_BACKLOG_THRESHOLD;
    }

    /**
     * 版权投诉指标：takedown_request 表待迁移评审，未建表时降级为 0。
     *
     * @return array<string, int>
     */
    private function copyrightStats(string $date): array
    {
        $stats = [
            'requests_open'        => 0,
            'requests_overdue_48h' => 0,
            'temp_takedown_count'  => 0,
            'confirmed_count'      => 0,
        ];
        if (!$this->tableExists('takedown_request')) {
            return $stats;
        }

        $now = date('Y-m-d H:i:s');
        $stats['requests_open'] = (int) Db::table('takedown_request')
            ->whereIn('status', ['pending', 'temp_takedown'])
            ->count();
        $stats['requests_overdue_48h'] = (int) Db::table('takedown_request')
            ->where('status', 'pending')
            ->where('sla_deadline_at', '<', $now)
            ->count();
        $stats['temp_takedown_count'] = (int) Db::table('takedown_request')
            ->whereNotNull('temp_takedown_at')
            ->whereRaw('DATE(`temp_takedown_at`) = ?', [$date])
            ->count();
        $stats['confirmed_count'] = (int) Db::table('takedown_request')
            ->whereNotNull('confirmed_at')
            ->whereRaw('DATE(`confirmed_at`) = ?', [$date])
            ->count();

        return $stats;
    }

    private function tableExists(string $table): bool
    {
        $rows = Db::query(
            'SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );

        return (int) ($rows[0]['c'] ?? 0) > 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeExtra(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function today(): string
    {
        return (new \DateTimeImmutable('now', $this->timezone()))->format('Y-m-d');
    }

    private function timezone(): \DateTimeZone
    {
        return new \DateTimeZone(self::TIMEZONE);
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || $value === '';
    }
}
