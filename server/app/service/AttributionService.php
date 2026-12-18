<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\AttributionNormalizer;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 流量来源归因服务：
 * - reportVisit：匿名访问幂等 upsert（保留首次来源快照与渠道，仅更新 last_seen_at/脱敏 IP/缺失的 carried_visit_id）
 * - bindVisit：登录后绑定 visit_id 与 carried_visit_id，维护首/末触点（每用户 first/last 各一条）
 * - snapshotOrder：订单创建同事务写入 attribution_order 快照（无有效 visit 且无末访记 unattributed）
 * - summary / sourceReport / orderReport：管理端 3 个只读归因报表（权限沿用 report.view，不写审计）
 * 仅存归因字段与脱敏 IP，不存原始 IP、UA、完整 referrer URL、页面路径或个人信息。
 */
class AttributionService
{
    public const CHANNELS = AttributionNormalizer::CHANNELS;
    public const SOURCE_TYPES = AttributionNormalizer::SOURCE_TYPES;
    public const TIMEZONE = 'Asia/Shanghai';
    public const MAX_RANGE_DAYS = 366;
    public const PAID_STATUSES = ['paid', 'fulfilled', 'refunding', 'refunded'];
    public const ATTRIBUTION_STATUSES = ['attributed', 'unattributed'];
    public const ORDER_STATUSES = ['created', 'paid', 'fulfilled', 'closed', 'refunding', 'refunded'];
    public const BIZ_TYPES = ['resource', 'vip'];
    public const GRANULARITIES = ['day', 'week', 'month'];

    public const SOURCE_SORT_WHITELIST = [
        'period', 'visits', 'registrations', 'orders', 'paid_orders', 'amount_cents',
    ];
    public const ORDER_SORT_WHITELIST = [
        'order_created_at', 'order_id', 'amount_cents',
    ];

    /**
     * 匿名访问上报：按 visit_id 幂等 upsert attribution_visit。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function reportVisit(array $data, string $clientIp, string $refererHeader = ''): array
    {
        $visitId = AttributionNormalizer::requireVisitId($data, 'visit_id');
        $channel = InputValidator::requireEnum($data, 'channel', self::CHANNELS);

        $utmSource = AttributionNormalizer::normalizeUtm($data['utm_source'] ?? null, 'utm_source', 64);
        $utmMedium = AttributionNormalizer::normalizeUtm($data['utm_medium'] ?? null, 'utm_medium', 64);
        $utmCampaign = AttributionNormalizer::normalizeUtm($data['utm_campaign'] ?? null, 'utm_campaign', 128);

        $referrerHost = AttributionNormalizer::optionalReferrerHost($data['referrer_host'] ?? null);
        if ($referrerHost === '' && $refererHeader !== '') {
            $referrerHost = AttributionNormalizer::refererHostFromHeader($refererHeader);
        }
        $scene = AttributionNormalizer::optionalScene($data['scene'] ?? null);
        $carriedVisitId = AttributionNormalizer::optionalVisitId(
            $data['carried_visit_id'] ?? null,
            'carried_visit_id'
        );

        // carried_visit_id 仅记录存在且未绑定的来源 visit；未知或已绑定用户时静默忽略。
        if ($carriedVisitId === $visitId) {
            $carriedVisitId = '';
        }
        if ($carriedVisitId !== '') {
            $carried = Db::table('attribution_visit')
                ->field('visit_id,user_id')
                ->where('visit_id', $carriedVisitId)
                ->find();
            if ($carried === null || $carried['user_id'] !== null) {
                $carriedVisitId = '';
            }
        }

        $resolved = AttributionNormalizer::resolveSource($utmSource, $scene, $referrerHost);
        $ipMasked = AttributionNormalizer::maskIp($clientIp);
        $now = date('Y-m-d H:i:s');

        // 首次写入保存完整快照；重复上报只更新 last_seen_at、脱敏 IP 与缺失的 carried_visit_id，
        // 不覆盖 channel/source/utm/referrer/scene/first_seen_at，也不改 user_id/bound_at。
        $sql = 'INSERT INTO `attribution_visit` ('
            . '`visit_id`, `channel`, `source_type`, `source`, `utm_source`, `utm_medium`, `utm_campaign`, '
            . '`referrer_source`, `scene`, `carried_visit_id`, `ip_masked`, `user_id`, `bound_at`, '
            . '`first_seen_at`, `last_seen_at`, `created_at`, `updated_at`'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE '
            . '`last_seen_at` = VALUES(`last_seen_at`), '
            . '`ip_masked` = VALUES(`ip_masked`), '
            . '`carried_visit_id` = IF(`carried_visit_id` = \'\' AND VALUES(`carried_visit_id`) <> \'\', '
            . 'VALUES(`carried_visit_id`), `carried_visit_id`), '
            . '`updated_at` = VALUES(`updated_at`)';
        Db::execute($sql, [
            $visitId,
            $channel,
            $resolved['source_type'],
            $resolved['source'],
            $utmSource,
            $utmMedium,
            $utmCampaign,
            $resolved['referrer_source'],
            $scene,
            $carriedVisitId,
            $ipMasked,
            $now,
            $now,
            $now,
            $now,
        ]);

        $row = Db::table('attribution_visit')->where('visit_id', $visitId)->find();
        if ($row === null) {
            throw new BusinessException(500, 50000, '归因记录写入失败');
        }

        return [
            'visit_id'        => (string) $row['visit_id'],
            'channel'         => (string) $row['channel'],
            'source_type'     => (string) $row['source_type'],
            'source'          => (string) $row['source'],
            'utm_source'      => (string) $row['utm_source'],
            'utm_medium'      => (string) $row['utm_medium'],
            'utm_campaign'    => (string) $row['utm_campaign'],
            'referrer_source' => (string) $row['referrer_source'],
            'first_seen_at'   => TimeFormat::rfc3339((string) $row['first_seen_at']),
            'last_seen_at'    => TimeFormat::rfc3339((string) $row['last_seen_at']),
        ];
    }

    /**
     * 登录后绑定 visit_id（及可选 carried_visit_id），维护首/末触点。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function bindVisit(int $userId, array $data): array
    {
        $visitId = AttributionNormalizer::requireVisitId($data, 'visit_id');
        $carriedId = AttributionNormalizer::optionalVisitId(
            $data['carried_visit_id'] ?? null,
            'carried_visit_id'
        );

        $visit = Db::table('attribution_visit')->where('visit_id', $visitId)->find();
        if ($visit === null) {
            throw new BusinessException(404, 40401, '访问记录不存在');
        }
        if ($visit['user_id'] !== null && (int) $visit['user_id'] !== $userId) {
            throw new BusinessException(409, 40902, 'visit_id 已绑定其他用户');
        }

        $now = date('Y-m-d H:i:s');
        Db::startTrans();
        try {
            if ($visit['user_id'] === null) {
                Db::table('attribution_visit')
                    ->where('visit_id', $visitId)
                    ->whereNull('user_id')
                    ->update([
                        'user_id'    => $userId,
                        'bound_at'   => $now,
                        'updated_at' => $now,
                    ]);
            }

            $bindable = [];
            $current = Db::table('attribution_visit')->where('visit_id', $visitId)->find();
            if ($current !== null) {
                $bindable[] = $current;
            }

            if ($carriedId !== '' && $carriedId !== $visitId) {
                $carried = Db::table('attribution_visit')->where('visit_id', $carriedId)->find();
                if ($carried !== null) {
                    if ($carried['user_id'] === null) {
                        Db::table('attribution_visit')
                            ->where('visit_id', $carriedId)
                            ->whereNull('user_id')
                            ->update([
                                'user_id'    => $userId,
                                'bound_at'   => $now,
                                'updated_at' => $now,
                            ]);
                        $carried = Db::table('attribution_visit')->where('visit_id', $carriedId)->find();
                        if ($carried !== null) {
                            $bindable[] = $carried;
                        }
                    } elseif ((int) $carried['user_id'] === $userId) {
                        $bindable[] = $carried;
                    }
                    // 已绑定其他用户：静默忽略，不转移绑定、不泄露对方信息。
                }
            }

            $this->ensureFirstTouch($userId, $bindable, $now);
            $candidate = $this->pickVisit($bindable, 'last_seen_at', 'desc');
            if ($candidate !== null) {
                $this->upsertLastTouch($userId, $candidate, $now, true);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $first = $this->findTouch($userId, 'first');
        $last = $this->findTouch($userId, 'last');
        if ($first === null || $last === null) {
            throw new BusinessException(500, 50000, '归因触点维护失败');
        }
        $current = Db::table('attribution_visit')->where('visit_id', $visitId)->find();
        $boundAt = ($current !== null && $current['bound_at'] !== null)
            ? (string) $current['bound_at']
            : $now;

        return [
            'user_id'     => $userId,
            'first_touch' => $this->formatTouch($first),
            'last_touch'  => $this->formatTouch($last),
            'bound_at'    => TimeFormat::rfc3339($boundAt),
        ];
    }

    /**
     * 订单归因快照：在订单创建事务内调用（不自行开启事务）。
     * 优先请求 visit_id（有效且属于本人/未绑定，必要时绑定），否则回退当前用户 last 触点；
     * 都没有则写 attribution_status=unattributed（不伪造来源）。
     */
    public function snapshotOrder(
        int $orderId,
        int $userId,
        string $visitId,
        string $orderCreatedAt,
        string $attributedAt
    ): void {
        $visitRow = null;
        if ($visitId !== '') {
            $candidate = Db::table('attribution_visit')->where('visit_id', $visitId)->find();
            if ($candidate !== null) {
                $owner = $candidate['user_id'];
                if ($owner === null) {
                    Db::table('attribution_visit')
                        ->where('visit_id', $visitId)
                        ->whereNull('user_id')
                        ->update([
                            'user_id'    => $userId,
                            'bound_at'   => $attributedAt,
                            'updated_at' => $attributedAt,
                        ]);
                    $candidate = Db::table('attribution_visit')->where('visit_id', $visitId)->find();
                    if ($candidate !== null) {
                        $visitRow = $candidate;
                    }
                } elseif ((int) $owner === $userId) {
                    $visitRow = $candidate;
                }
            }
        }

        if ($visitRow !== null) {
            $touch = $this->upsertLastTouch($userId, $visitRow, $attributedAt, true);
            $snapshot = [
                'visit_id'           => (string) $visitRow['visit_id'],
                'touch_id'           => $touch !== null ? (int) $touch['touch_id'] : 0,
                'attribution_status' => 'attributed',
                'channel'            => (string) $visitRow['channel'],
                'source_type'        => (string) $visitRow['source_type'],
                'source'             => (string) $visitRow['source'],
                'utm_source'         => (string) $visitRow['utm_source'],
                'utm_medium'         => (string) $visitRow['utm_medium'],
                'utm_campaign'       => (string) $visitRow['utm_campaign'],
                'referrer_source'    => (string) $visitRow['referrer_source'],
            ];
        } else {
            $last = $this->findTouch($userId, 'last');
            if ($last !== null) {
                $snapshot = [
                    'visit_id'           => (string) $last['visit_id'],
                    'touch_id'           => (int) $last['touch_id'],
                    'attribution_status' => 'attributed',
                    'channel'            => (string) $last['channel'],
                    'source_type'        => (string) $last['source_type'],
                    'source'             => (string) $last['source'],
                    'utm_source'         => (string) $last['utm_source'],
                    'utm_medium'         => (string) $last['utm_medium'],
                    'utm_campaign'       => (string) $last['utm_campaign'],
                    'referrer_source'    => (string) $last['referrer_source'],
                ];
            } else {
                $snapshot = [
                    'visit_id'           => '',
                    'touch_id'           => 0,
                    'attribution_status' => 'unattributed',
                    'channel'            => '',
                    'source_type'        => '',
                    'source'             => '',
                    'utm_source'         => '',
                    'utm_medium'         => '',
                    'utm_campaign'       => '',
                    'referrer_source'    => '',
                ];
            }
        }

        Db::table('attribution_order')->insert([
            'order_id'           => $orderId,
            'user_id'            => $userId,
            'visit_id'           => $snapshot['visit_id'],
            'touch_id'           => $snapshot['touch_id'],
            'attribution_status' => $snapshot['attribution_status'],
            'channel'            => $snapshot['channel'],
            'source_type'        => $snapshot['source_type'],
            'source'             => $snapshot['source'],
            'utm_source'         => $snapshot['utm_source'],
            'utm_medium'         => $snapshot['utm_medium'],
            'utm_campaign'       => $snapshot['utm_campaign'],
            'referrer_source'    => $snapshot['referrer_source'],
            'order_created_at'   => $orderCreatedAt,
            'attributed_at'      => $attributedAt,
            'created_at'         => $attributedAt,
            'updated_at'         => $attributedAt,
        ]);
    }

    /**
     * 归因报表汇总（GET /adminapi/reports/attribution/summary）。
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters): array
    {
        $base = $this->parseBaseFilters($filters);
        $fromDt = $base['date_from'] . ' 00:00:00';
        $toDt = $base['date_to'] . ' 23:59:59';
        $paidIn = $this->paidStatusSql();

        $visitConditions = ['`v`.`first_seen_at` >= ?', '`v`.`first_seen_at` <= ?'];
        $visitBindings = [$fromDt, $toDt];
        $this->appendDimConditions('v', $base, $visitConditions, $visitBindings);
        $visitRows = Db::query(
            'SELECT `v`.`channel` AS channel, COUNT(DISTINCT `v`.`visit_id`) AS c '
            . 'FROM `attribution_visit` `v` WHERE ' . implode(' AND ', $visitConditions)
            . ' GROUP BY `v`.`channel`',
            $visitBindings
        );

        $regConditions = [
            '`t`.`touch_type` = \'first\'',
            '`u`.`created_at` >= ?',
            '`u`.`created_at` <= ?',
        ];
        $regBindings = [$fromDt, $toDt];
        $this->appendDimConditions('t', $base, $regConditions, $regBindings);
        $regRows = Db::query(
            'SELECT `t`.`channel` AS channel, COUNT(DISTINCT `t`.`user_id`) AS c '
            . 'FROM `attribution_touchpoint` `t` '
            . 'INNER JOIN `user` `u` ON `u`.`user_id` = `t`.`user_id` '
            . 'WHERE ' . implode(' AND ', $regConditions)
            . ' GROUP BY `t`.`channel`',
            $regBindings
        );

        $orderConditions = [
            '`ao`.`attribution_status` = \'attributed\'',
            '`ao`.`order_created_at` >= ?',
            '`ao`.`order_created_at` <= ?',
        ];
        $orderBindings = [$fromDt, $toDt];
        $this->appendDimConditions('ao', $base, $orderConditions, $orderBindings);
        $orderRows = Db::query(
            'SELECT `ao`.`channel` AS channel, COUNT(*) AS orders, '
            . "SUM(CASE WHEN `o`.`status` IN ({$paidIn}) THEN 1 ELSE 0 END) AS paid_orders, "
            . "SUM(CASE WHEN `o`.`status` IN ({$paidIn}) THEN CAST(ROUND(`o`.`amount` * 100, 0) AS SIGNED) ELSE 0 END) AS amount_cents "
            . 'FROM `attribution_order` `ao` '
            . 'INNER JOIN `order` `o` ON `o`.`order_id` = `ao`.`order_id` '
            . 'WHERE ' . implode(' AND ', $orderConditions)
            . ' GROUP BY `ao`.`channel`',
            $orderBindings
        );

        $unattributedConditions = [
            '`ao`.`attribution_status` = \'unattributed\'',
            '`ao`.`order_created_at` >= ?',
            '`ao`.`order_created_at` <= ?',
        ];
        $unattributedBindings = [$fromDt, $toDt];
        $this->appendDimConditions('ao', $base, $unattributedConditions, $unattributedBindings);
        $unattributedRows = Db::query(
            'SELECT COUNT(*) AS orders, '
            . "SUM(CASE WHEN `o`.`status` IN ({$paidIn}) THEN CAST(ROUND(`o`.`amount` * 100, 0) AS SIGNED) ELSE 0 END) AS amount_cents "
            . 'FROM `attribution_order` `ao` '
            . 'INNER JOIN `order` `o` ON `o`.`order_id` = `ao`.`order_id` '
            . 'WHERE ' . implode(' AND ', $unattributedConditions),
            $unattributedBindings
        );

        $channelList = $base['channel'] !== '' ? [$base['channel']] : self::CHANNELS;
        sort($channelList, SORT_STRING);
        $channels = [];
        foreach ($channelList as $channel) {
            $channels[$channel] = [
                'channel'       => $channel,
                'visits'        => 0,
                'registrations' => 0,
                'orders'        => 0,
                'paid_orders'   => 0,
                'amount_cents'  => 0,
            ];
        }
        foreach ($visitRows as $row) {
            $channel = (string) ($row['channel'] ?? '');
            if (isset($channels[$channel])) {
                $channels[$channel]['visits'] = (int) ($row['c'] ?? 0);
            }
        }
        foreach ($regRows as $row) {
            $channel = (string) ($row['channel'] ?? '');
            if (isset($channels[$channel])) {
                $channels[$channel]['registrations'] = (int) ($row['c'] ?? 0);
            }
        }
        foreach ($orderRows as $row) {
            $channel = (string) ($row['channel'] ?? '');
            if (isset($channels[$channel])) {
                $channels[$channel]['orders'] = (int) ($row['orders'] ?? 0);
                $channels[$channel]['paid_orders'] = (int) ($row['paid_orders'] ?? 0);
                $channels[$channel]['amount_cents'] = (int) ($row['amount_cents'] ?? 0);
            }
        }

        $totals = [
            'visits'        => 0,
            'registrations' => 0,
            'orders'        => 0,
            'paid_orders'   => 0,
            'amount_cents'  => 0,
        ];
        foreach ($channels as $item) {
            $totals['visits'] += (int) $item['visits'];
            $totals['registrations'] += (int) $item['registrations'];
            $totals['orders'] += (int) $item['orders'];
            $totals['paid_orders'] += (int) $item['paid_orders'];
            $totals['amount_cents'] += (int) $item['amount_cents'];
        }
        $unattributed = $unattributedRows[0] ?? [];
        $totals['unattributed_orders'] = (int) ($unattributed['orders'] ?? 0);
        $totals['unattributed_amount_cents'] = (int) ($unattributed['amount_cents'] ?? 0);

        return [
            'date_from'    => $base['date_from'],
            'date_to'      => $base['date_to'],
            'timezone'     => self::TIMEZONE,
            'generated_at' => TimeFormat::rfc3339(date('Y-m-d H:i:s')),
            'totals'       => $totals,
            'channels'     => array_values($channels),
        ];
    }

    /**
     * 归因按来源分组报表（GET /adminapi/reports/attribution/sources）。
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function sourceReport(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField = 'period',
        string $sortDir = 'desc'
    ): array {
        $base = $this->parseBaseFilters($filters);
        $granularity = $this->parseGranularity($filters['granularity'] ?? null);
        $sortMap = [
            'period'        => 'period',
            'visits'        => 'visits',
            'registrations' => 'registrations',
            'orders'        => 'orders',
            'paid_orders'   => 'paid_orders',
            'amount_cents'  => 'amount_cents',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        [$unionSql, $bindings] = $this->buildSourceUnion($base, $granularity);
        $groupSql = 'SELECT period, channel, source_type, source, utm_source, utm_medium, utm_campaign, '
            . 'SUM(visits) AS visits, SUM(registrations) AS registrations, SUM(orders) AS orders, '
            . 'SUM(paid_orders) AS paid_orders, SUM(amount_cents) AS amount_cents '
            . "FROM ({$unionSql}) `x` "
            . 'GROUP BY period, channel, source_type, source, utm_source, utm_medium, utm_campaign';

        $countRows = Db::query("SELECT COUNT(*) AS c FROM ({$groupSql}) `g`", $bindings);
        $total = (int) ($countRows[0]['c'] ?? 0);

        $sortCol = $sortMap[$sortField];
        $offset = max(0, ($page - 1) * $pageSize);
        $listSql = "SELECT * FROM ({$groupSql}) `g` "
            . "ORDER BY `{$sortCol}` {$sortDir}, `channel` ASC, `source_type` ASC, `source` ASC, "
            . '`utm_source` ASC, `utm_medium` ASC, `utm_campaign` ASC '
            . "LIMIT {$offset}, {$pageSize}";
        $rows = Db::query($listSql, $bindings);

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'period'        => (string) ($row['period'] ?? ''),
                'channel'       => (string) ($row['channel'] ?? ''),
                'source_type'   => (string) ($row['source_type'] ?? ''),
                'source'        => (string) ($row['source'] ?? ''),
                'utm_source'    => (string) ($row['utm_source'] ?? ''),
                'utm_medium'    => (string) ($row['utm_medium'] ?? ''),
                'utm_campaign'  => (string) ($row['utm_campaign'] ?? ''),
                'visits'        => (int) ($row['visits'] ?? 0),
                'registrations' => (int) ($row['registrations'] ?? 0),
                'orders'        => (int) ($row['orders'] ?? 0),
                'paid_orders'   => (int) ($row['paid_orders'] ?? 0),
                'amount_cents'  => (int) ($row['amount_cents'] ?? 0),
            ];
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * 归因下钻订单报表（GET /adminapi/reports/attribution/orders）。
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function orderReport(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField = 'order_created_at',
        string $sortDir = 'desc'
    ): array {
        $base = $this->parseBaseFilters($filters);
        $status = $filters['attribution_status'] ?? '';
        if ($status === null || $status === '') {
            $status = 'attributed';
        } else {
            $status = $this->parseOptionalEnumValue('attribution_status', $status, self::ATTRIBUTION_STATUSES);
        }
        $orderId = $this->parseOptionalPositiveInt($filters, 'order_id');
        $userId = $this->parseOptionalPositiveInt($filters, 'user_id');
        $orderNo = $this->parseOptionalString($filters, 'order_no', 64);
        $bizType = $this->parseOptionalEnum($filters, 'biz_type', self::BIZ_TYPES);
        $orderStatus = $this->parseOptionalEnum($filters, 'order_status', self::ORDER_STATUSES);

        $sortMap = [
            'order_created_at' => '`ao`.`order_created_at`',
            'order_id'         => '`ao`.`order_id`',
            'amount_cents'     => '`o`.`amount`',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $fromDt = $base['date_from'] . ' 00:00:00';
        $toDt = $base['date_to'] . ' 23:59:59';
        $conditions = [
            '`ao`.`order_created_at` >= ?',
            '`ao`.`order_created_at` <= ?',
            '`ao`.`attribution_status` = ?',
        ];
        $bindings = [$fromDt, $toDt, $status];
        $this->appendDimConditions('ao', $base, $conditions, $bindings);
        if ($orderId !== null) {
            $conditions[] = '`ao`.`order_id` = ?';
            $bindings[] = $orderId;
        }
        if ($userId !== null) {
            $conditions[] = '`ao`.`user_id` = ?';
            $bindings[] = $userId;
        }
        if ($orderNo !== '') {
            $conditions[] = '`o`.`order_no` = ?';
            $bindings[] = $orderNo;
        }
        if ($bizType !== '') {
            $conditions[] = '`o`.`biz_type` = ?';
            $bindings[] = $bizType;
        }
        if ($orderStatus !== '') {
            $conditions[] = '`o`.`status` = ?';
            $bindings[] = $orderStatus;
        }
        $fromSql = 'FROM `attribution_order` `ao` '
            . 'INNER JOIN `order` `o` ON `o`.`order_id` = `ao`.`order_id` '
            . 'WHERE ' . implode(' AND ', $conditions);

        $countRows = Db::query("SELECT COUNT(*) AS c {$fromSql}", $bindings);
        $total = (int) ($countRows[0]['c'] ?? 0);

        $offset = max(0, ($page - 1) * $pageSize);
        $sortCol = $sortMap[$sortField];
        $rows = Db::query(
            'SELECT `ao`.`order_id`, `ao`.`user_id`, `ao`.`visit_id`, `ao`.`attribution_status`, '
            . '`ao`.`channel`, `ao`.`source_type`, `ao`.`source`, `ao`.`utm_source`, `ao`.`utm_medium`, '
            . '`ao`.`utm_campaign`, `ao`.`order_created_at`, `ao`.`attributed_at`, '
            . '`o`.`order_no`, `o`.`biz_type`, `o`.`biz_id`, `o`.`status` AS `order_status`, '
            . "`o`.`amount` AS `order_amount` {$fromSql} "
            . "ORDER BY {$sortCol} {$sortDir}, `ao`.`order_id` DESC "
            . "LIMIT {$offset}, {$pageSize}",
            $bindings
        );

        $paidMap = $this->paidAtMap($rows);
        $list = [];
        foreach ($rows as $row) {
            $oid = (int) ($row['order_id'] ?? 0);
            $list[] = [
                'order_id'           => $oid,
                'order_no'           => (string) ($row['order_no'] ?? ''),
                'user_id'            => (int) ($row['user_id'] ?? 0),
                'biz_type'           => (string) ($row['biz_type'] ?? ''),
                'biz_id'             => (int) ($row['biz_id'] ?? 0),
                'order_status'       => (string) ($row['order_status'] ?? ''),
                'amount_cents'       => InputValidator::centsFromDecimal((string) ($row['order_amount'] ?? '0.00')),
                'paid_at'            => $paidMap[$oid] ?? null,
                'order_created_at'   => TimeFormat::rfc3339((string) ($row['order_created_at'] ?? '')),
                'attribution_status' => (string) ($row['attribution_status'] ?? ''),
                'channel'            => (string) ($row['channel'] ?? ''),
                'source_type'        => (string) ($row['source_type'] ?? ''),
                'source'             => (string) ($row['source'] ?? ''),
                'utm_source'         => (string) ($row['utm_source'] ?? ''),
                'utm_medium'         => (string) ($row['utm_medium'] ?? ''),
                'utm_campaign'       => (string) ($row['utm_campaign'] ?? ''),
                'visit_id'           => (string) ($row['visit_id'] ?? ''),
                'attributed_at'      => TimeFormat::rfc3339((string) ($row['attributed_at'] ?? '')),
            ];
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function parseBaseFilters(array $filters): array
    {
        [$from, $to] = $this->parseDateRange($filters);

        return [
            'date_from'    => $from,
            'date_to'      => $to,
            'channel'      => $this->parseOptionalEnum($filters, 'channel', self::CHANNELS),
            'source_type'  => $this->parseOptionalEnum($filters, 'source_type', self::SOURCE_TYPES),
            'source'       => $this->parseOptionalString($filters, 'source', 64),
            'utm_source'   => $this->parseOptionalString($filters, 'utm_source', 64),
            'utm_medium'   => $this->parseOptionalString($filters, 'utm_medium', 64),
            'utm_campaign' => $this->parseOptionalString($filters, 'utm_campaign', 128),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function parseDateRange(array $filters): array
    {
        $tz = new \DateTimeZone(self::TIMEZONE);
        $now = new \DateTimeImmutable('now', $tz);
        $today = $now->format('Y-m-d');
        $defaultFrom = $now->modify('-30 days')->format('Y-m-d');
        $rawFrom = $filters['date_from'] ?? null;
        $rawTo = $filters['date_to'] ?? null;
        $from = ($rawFrom === null || $rawFrom === '') ? $defaultFrom : $this->parseDate($rawFrom, 'date_from');
        $to = ($rawTo === null || $rawTo === '') ? $today : $this->parseDate($rawTo, 'date_to');

        $fromDt = new \DateTimeImmutable($from . ' 00:00:00', $tz);
        $toDt = new \DateTimeImmutable($to . ' 00:00:00', $tz);
        if ($fromDt > $toDt) {
            InputValidator::failField('date_from', 'date_from 不能晚于 date_to');
        }
        $span = (int) $fromDt->diff($toDt)->days + 1;
        if ($span > self::MAX_RANGE_DAYS) {
            InputValidator::failField('date_from', '日期跨度不能超过 ' . self::MAX_RANGE_DAYS . ' 天');
        }

        return [$from, $to];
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
        $tz = new \DateTimeZone(self::TIMEZONE);
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
        if ($dt === false || $dt->format('Y-m-d') !== $value) {
            InputValidator::failField($field, "{$field} 必须为 YYYY-MM-DD 合法日期");
        }

        return $value;
    }

    private function parseGranularity(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'day';
        }

        return $this->parseOptionalEnumValue('granularity', $value, self::GRANULARITIES);
    }

    /**
     * @param string[] $allowed
     */
    private function parseOptionalEnumValue(string $field, mixed $value, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            InputValidator::failField($field, "{$field} 枚举值非法", 40002);
        }

        return $value;
    }

    /**
     * @param string[] $allowed
     */
    private function parseOptionalEnum(array $filters, string $field, array $allowed): string
    {
        $value = $filters[$field] ?? null;
        if ($value === null || $value === '') {
            return '';
        }

        return $this->parseOptionalEnumValue($field, $value, $allowed);
    }

    private function parseOptionalString(array $filters, string $field, int $maxLen): string
    {
        if (!array_key_exists($field, $filters) || $filters[$field] === null) {
            return '';
        }
        if (!is_string($filters[$field])) {
            InputValidator::failField($field, "{$field} 必须为字符串");
        }
        $value = trim($filters[$field]);
        if ($value === '') {
            return '';
        }
        if (mb_strlen($value) > $maxLen) {
            InputValidator::failField($field, "{$field} 长度不能超过 {$maxLen}");
        }

        return $value;
    }

    private function parseOptionalPositiveInt(array $filters, string $field): ?int
    {
        if (!array_key_exists($field, $filters) || $filters[$field] === null || $filters[$field] === '') {
            return null;
        }
        if (is_array($filters[$field])) {
            InputValidator::failField($field, "{$field} 必须为大于等于 1 的整数");
        }

        return InputValidator::intValue($field, $filters[$field], 1);
    }

    /**
     * @param string[] $conditions
     * @param array<int, mixed> $bindings
     */
    private function appendDimConditions(string $alias, array $base, array &$conditions, array &$bindings): void
    {
        foreach (['channel', 'source_type', 'source', 'utm_source', 'utm_medium', 'utm_campaign'] as $column) {
            $value = (string) ($base[$column] ?? '');
            if ($value === '') {
                continue;
            }
            $conditions[] = "`{$alias}`.`{$column}` = ?";
            $bindings[] = $value;
        }
    }

    private function paidStatusSql(): string
    {
        return "'" . implode("','", self::PAID_STATUSES) . "'";
    }

    private function periodExpr(string $column, string $granularity): string
    {
        return match ($granularity) {
            'week'  => "DATE_FORMAT(DATE_SUB({$column}, INTERVAL WEEKDAY({$column}) DAY), '%Y-%m-%d')",
            'month' => "DATE_FORMAT({$column}, '%Y-%m-01')",
            default => "DATE_FORMAT({$column}, '%Y-%m-%d')",
        };
    }

    /**
     * @param array<string, string> $base
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function buildSourceUnion(array $base, string $granularity): array
    {
        $fromDt = $base['date_from'] . ' 00:00:00';
        $toDt = $base['date_to'] . ' 23:59:59';
        $paidIn = $this->paidStatusSql();

        $visitConditions = ['`v`.`first_seen_at` >= ?', '`v`.`first_seen_at` <= ?'];
        $visitBindings = [$fromDt, $toDt];
        $this->appendDimConditions('v', $base, $visitConditions, $visitBindings);
        $visitPeriod = $this->periodExpr('`v`.`first_seen_at`', $granularity);
        $visitSql = "SELECT {$visitPeriod} AS period, `v`.`channel` AS channel, "
            . '`v`.`source_type` AS source_type, `v`.`source` AS source, '
            . '`v`.`utm_source` AS utm_source, `v`.`utm_medium` AS utm_medium, '
            . '`v`.`utm_campaign` AS utm_campaign, '
            . 'COUNT(DISTINCT `v`.`visit_id`) AS visits, 0 AS registrations, 0 AS orders, '
            . '0 AS paid_orders, 0 AS amount_cents '
            . 'FROM `attribution_visit` `v` WHERE ' . implode(' AND ', $visitConditions)
            . ' GROUP BY period, `v`.`channel`, `v`.`source_type`, `v`.`source`, '
            . '`v`.`utm_source`, `v`.`utm_medium`, `v`.`utm_campaign`';

        $regConditions = [
            '`t`.`touch_type` = \'first\'',
            '`u`.`created_at` >= ?',
            '`u`.`created_at` <= ?',
        ];
        $regBindings = [$fromDt, $toDt];
        $this->appendDimConditions('t', $base, $regConditions, $regBindings);
        $regPeriod = $this->periodExpr('`u`.`created_at`', $granularity);
        $regSql = "SELECT {$regPeriod} AS period, `t`.`channel` AS channel, "
            . '`t`.`source_type` AS source_type, `t`.`source` AS source, '
            . '`t`.`utm_source` AS utm_source, `t`.`utm_medium` AS utm_medium, '
            . '`t`.`utm_campaign` AS utm_campaign, '
            . '0 AS visits, COUNT(DISTINCT `t`.`user_id`) AS registrations, 0 AS orders, '
            . '0 AS paid_orders, 0 AS amount_cents '
            . 'FROM `attribution_touchpoint` `t` '
            . 'INNER JOIN `user` `u` ON `u`.`user_id` = `t`.`user_id` '
            . 'WHERE ' . implode(' AND ', $regConditions)
            . ' GROUP BY period, `t`.`channel`, `t`.`source_type`, `t`.`source`, '
            . '`t`.`utm_source`, `t`.`utm_medium`, `t`.`utm_campaign`';

        $orderConditions = [
            '`ao`.`attribution_status` = \'attributed\'',
            '`ao`.`order_created_at` >= ?',
            '`ao`.`order_created_at` <= ?',
        ];
        $orderBindings = [$fromDt, $toDt];
        $this->appendDimConditions('ao', $base, $orderConditions, $orderBindings);
        $orderPeriod = $this->periodExpr('`ao`.`order_created_at`', $granularity);
        $orderSql = "SELECT {$orderPeriod} AS period, `ao`.`channel` AS channel, "
            . '`ao`.`source_type` AS source_type, `ao`.`source` AS source, '
            . '`ao`.`utm_source` AS utm_source, `ao`.`utm_medium` AS utm_medium, '
            . '`ao`.`utm_campaign` AS utm_campaign, '
            . '0 AS visits, 0 AS registrations, COUNT(*) AS orders, '
            . "SUM(CASE WHEN `o`.`status` IN ({$paidIn}) THEN 1 ELSE 0 END) AS paid_orders, "
            . "SUM(CASE WHEN `o`.`status` IN ({$paidIn}) THEN CAST(ROUND(`o`.`amount` * 100, 0) AS SIGNED) ELSE 0 END) AS amount_cents "
            . 'FROM `attribution_order` `ao` '
            . 'INNER JOIN `order` `o` ON `o`.`order_id` = `ao`.`order_id` '
            . 'WHERE ' . implode(' AND ', $orderConditions)
            . ' GROUP BY period, `ao`.`channel`, `ao`.`source_type`, `ao`.`source`, '
            . '`ao`.`utm_source`, `ao`.`utm_medium`, `ao`.`utm_campaign`';

        $unionSql = $visitSql . ' UNION ALL ' . $regSql . ' UNION ALL ' . $orderSql;
        $bindings = array_merge($visitBindings, $regBindings, $orderBindings);

        return [$unionSql, $bindings];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, string>
     */
    private function paidAtMap(array $rows): array
    {
        $orderIds = [];
        foreach ($rows as $row) {
            $oid = (int) ($row['order_id'] ?? 0);
            if ($oid > 0) {
                $orderIds[$oid] = true;
            }
        }
        if ($orderIds === []) {
            return [];
        }
        $records = Db::table('payment_record')
            ->whereIn('order_id', array_keys($orderIds))
            ->where('status', 'success')
            ->whereNotNull('paid_at')
            ->order('payment_id', 'desc')
            ->field('order_id,paid_at')
            ->select()
            ->toArray();
        $map = [];
        foreach ($records as $record) {
            $oid = (int) $record['order_id'];
            if (!isset($map[$oid]) && $record['paid_at'] !== null) {
                $map[$oid] = TimeFormat::rfc3339((string) $record['paid_at']);
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $visits
     */
    private function ensureFirstTouch(int $userId, array $visits, string $now): void
    {
        if ($this->findTouch($userId, 'first') !== null) {
            return;
        }
        $earliest = $this->pickVisit($visits, 'first_seen_at', 'asc');
        if ($earliest === null) {
            return;
        }
        $sql = 'INSERT IGNORE INTO `attribution_touchpoint` ('
            . '`user_id`, `touch_type`, `visit_id`, `channel`, `source_type`, `source`, '
            . '`utm_source`, `utm_medium`, `utm_campaign`, `referrer_source`, `scene`, '
            . '`occurred_at`, `created_at`, `updated_at`'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
        Db::execute($sql, $this->touchBindings(
            $userId,
            'first',
            $earliest,
            (string) $earliest['first_seen_at'],
            $now
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $visits
     * @return array<string, mixed>|null
     */
    private function pickVisit(array $visits, string $field, string $dir): ?array
    {
        $best = null;
        foreach ($visits as $visit) {
            if (!is_array($visit) || !isset($visit[$field])) {
                continue;
            }
            if ($best === null) {
                $best = $visit;
                continue;
            }
            $cmp = strcmp((string) $visit[$field], (string) $best[$field]);
            if ($dir === 'asc') {
                if ($cmp < 0 || ($cmp === 0 && strcmp((string) $visit['visit_id'], (string) $best['visit_id']) < 0)) {
                    $best = $visit;
                }
            } else {
                if ($cmp > 0 || ($cmp === 0 && strcmp((string) $visit['visit_id'], (string) $best['visit_id']) < 0)) {
                    $best = $visit;
                }
            }
        }

        return $best;
    }

    /**
     * @param array<string, mixed> $visitRow
     * @return array<string, mixed>|null
     */
    private function upsertLastTouch(
        int $userId,
        array $visitRow,
        string $now,
        bool $onlyIfNewer
    ): ?array {
        $existing = $this->findTouch($userId, 'last');
        $occurredAt = (string) $visitRow['last_seen_at'];
        if ($existing === null) {
            $sql = 'INSERT IGNORE INTO `attribution_touchpoint` ('
                . '`user_id`, `touch_type`, `visit_id`, `channel`, `source_type`, `source`, '
                . '`utm_source`, `utm_medium`, `utm_campaign`, `referrer_source`, `scene`, '
                . '`occurred_at`, `created_at`, `updated_at`'
                . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            Db::execute($sql, $this->touchBindings($userId, 'last', $visitRow, $occurredAt, $now));

            return $this->findTouch($userId, 'last');
        }
        if (!$onlyIfNewer || strcmp($occurredAt, (string) $existing['occurred_at']) > 0) {
            Db::table('attribution_touchpoint')
                ->where('touch_id', (int) $existing['touch_id'])
                ->update([
                    'visit_id'        => (string) $visitRow['visit_id'],
                    'channel'         => (string) $visitRow['channel'],
                    'source_type'     => (string) $visitRow['source_type'],
                    'source'          => (string) $visitRow['source'],
                    'utm_source'      => (string) $visitRow['utm_source'],
                    'utm_medium'      => (string) $visitRow['utm_medium'],
                    'utm_campaign'    => (string) $visitRow['utm_campaign'],
                    'referrer_source' => (string) $visitRow['referrer_source'],
                    'scene'           => (string) ($visitRow['scene'] ?? ''),
                    'occurred_at'     => $occurredAt,
                    'updated_at'      => $now,
                ]);

            return $this->findTouch($userId, 'last');
        }

        return $existing;
    }

    /**
     * @param array<string, mixed> $visitRow
     * @return array<int, mixed>
     */
    private function touchBindings(
        int $userId,
        string $touchType,
        array $visitRow,
        string $occurredAt,
        string $now
    ): array {
        return [
            $userId,
            $touchType,
            (string) $visitRow['visit_id'],
            (string) $visitRow['channel'],
            (string) $visitRow['source_type'],
            (string) $visitRow['source'],
            (string) $visitRow['utm_source'],
            (string) $visitRow['utm_medium'],
            (string) $visitRow['utm_campaign'],
            (string) $visitRow['referrer_source'],
            (string) ($visitRow['scene'] ?? ''),
            $occurredAt,
            $now,
            $now,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findTouch(int $userId, string $touchType): ?array
    {
        return Db::table('attribution_touchpoint')
            ->where('user_id', $userId)
            ->where('touch_type', $touchType)
            ->find();
    }

    /**
     * @param array<string, mixed> $touch
     * @return array<string, mixed>
     */
    private function formatTouch(array $touch): array
    {
        return [
            'touch_type'      => (string) $touch['touch_type'],
            'visit_id'        => (string) $touch['visit_id'],
            'channel'         => (string) $touch['channel'],
            'source_type'     => (string) $touch['source_type'],
            'source'          => (string) $touch['source'],
            'utm_source'      => (string) $touch['utm_source'],
            'utm_medium'      => (string) $touch['utm_medium'],
            'utm_campaign'    => (string) $touch['utm_campaign'],
            'referrer_source' => (string) $touch['referrer_source'],
            'occurred_at'     => TimeFormat::rfc3339((string) $touch['occurred_at']),
        ];
    }
}
