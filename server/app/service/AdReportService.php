<?php
declare(strict_types=1);

namespace app\service;

use app\support\AdSlotCatalog;
use app\support\AttributionNormalizer;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 管理端广告事件报表（contracts/admin.yaml，/reports/ads 3 path / 3 op）。
 * - GET /adminapi/reports/ads/summary：汇总（totals/by_slot/by_channel/by_source/trend）；
 * - GET /adminapi/reports/ads/events：明细分页（脱敏，不返回 dedup_key/完整 device_id/IP/UA）；
 * - GET /adminapi/reports/ads/events/export：CSV 导出（非 Envelope 例外，上限 50000 行，写 report.export 审计）；
 * 时间按 Asia/Shanghai 自然日（occurred_at），默认最近 30 天、最大跨度 366 天；不记收益金额。
 */
class AdReportService
{
    public const TIMEZONE = 'Asia/Shanghai';
    public const MAX_RANGE_DAYS = 366;
    public const EXPORT_LIMIT = 50000;
    public const AD_TYPES = ['reward_video', 'banner', 'interstitial', 'native'];
    public const EVENT_TYPES = AdService::EVENT_TYPES;
    public const CHANNELS = AttributionNormalizer::CHANNELS;
    public const SOURCE_TYPES = AttributionNormalizer::SOURCE_TYPES;
    public const GRANULARITIES = ['day', 'week', 'month'];
    public const SORT_FIELDS = ['occurred_at', 'event_id'];
    public const EXPORT_COLUMNS = [
        'occurred_at', 'event_id', 'slot', 'ad_type', 'event_type', 'channel',
        'visit_id', 'resource_id', 'user_id', 'device_id_masked', 'reason',
        'source_type', 'source',
    ];

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters, mixed $granularityRaw = null): array
    {
        $base = $this->parseFilters($filters);
        $granularity = $this->parseGranularity($granularityRaw);
        [$whereSql, $bindings] = $this->buildWhere($base);
        $fromSql = 'FROM `ad_event` `ae` LEFT JOIN `attribution_visit` `av` ON `av`.`visit_id` = `ae`.`visit_id` WHERE '
            . $whereSql;

        $totals = $this->emptyCounts();
        $totals['visit_count'] = 0;
        $totals['unattributed_count'] = 0;

        $typeRows = Db::query(
            'SELECT `ae`.`event_type` AS event_type, COUNT(*) AS c ' . $fromSql . ' GROUP BY `ae`.`event_type`',
            $bindings
        );
        foreach ($typeRows as $row) {
            $type = (string) ($row['event_type'] ?? '');
            if (array_key_exists($type, $totals)) {
                $totals[$type] = (int) ($row['c'] ?? 0);
            }
        }
        $totalsRow = Db::query(
            'SELECT COUNT(DISTINCT CASE WHEN `ae`.`visit_id` <> \'\' THEN `ae`.`visit_id` END) AS visit_count, '
            . 'COALESCE(SUM(CASE WHEN `av`.`visit_pk` IS NULL THEN 1 ELSE 0 END), 0) AS unattributed_count '
            . $fromSql,
            $bindings
        );
        $totals['visit_count'] = (int) ($totalsRow[0]['visit_count'] ?? 0);
        $totals['unattributed_count'] = (int) ($totalsRow[0]['unattributed_count'] ?? 0);

        $bySlot = $this->buildBySlot($whereSql, $bindings);
        $byChannel = $this->buildByChannel($whereSql, $bindings);
        $bySource = $this->buildBySource($whereSql, $bindings);
        $trend = $this->buildTrend($whereSql, $bindings, $granularity);

        return [
            'date_from'    => $base['date_from'],
            'date_to'      => $base['date_to'],
            'timezone'     => self::TIMEZONE,
            'generated_at' => TimeFormat::rfc3339(date('Y-m-d H:i:s')),
            'totals'       => $totals,
            'by_slot'      => $bySlot,
            'by_channel'   => $byChannel,
            'by_source'    => $bySource,
            'trend'        => $trend,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function events(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField = 'occurred_at',
        string $sortDir = 'desc'
    ): array {
        $base = $this->parseFilters($filters);
        if (!in_array($sortField, self::SORT_FIELDS, true)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            InputValidator::failField('sort', '排序方向无效');
        }
        [$whereSql, $bindings] = $this->buildWhere($base);
        $fromSql = 'FROM `ad_event` `ae` LEFT JOIN `attribution_visit` `av` ON `av`.`visit_id` = `ae`.`visit_id` WHERE '
            . $whereSql;

        $countRows = Db::query('SELECT COUNT(*) AS c ' . $fromSql, $bindings);
        $total = (int) ($countRows[0]['c'] ?? 0);

        $offset = max(0, ($page - 1) * $pageSize);
        $orderSql = "`ae`.`{$sortField}` " . strtoupper($sortDir);
        if ($sortField !== 'event_id') {
            $orderSql .= ', `ae`.`event_id` DESC';
        }
        $rows = Db::query(
            $this->eventSelectSql() . $fromSql . ' ORDER BY ' . $orderSql . ' LIMIT ' . $offset . ', ' . $pageSize,
            $bindings
        );

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->formatEventRow($row);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * CSV 导出：固定 occurred_at:asc, event_id:asc；不分页；超过 50000 行返回 422/40001；写 report.export 审计。
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $context
     * @return array{filename: string, content: string, row_count: int}
     */
    public function export(array $filters, array $context = []): array
    {
        $base = $this->parseFilters($filters);
        [$whereSql, $bindings] = $this->buildWhere($base);
        $fromSql = 'FROM `ad_event` `ae` LEFT JOIN `attribution_visit` `av` ON `av`.`visit_id` = `ae`.`visit_id` WHERE '
            . $whereSql;

        $countRows = Db::query('SELECT COUNT(*) AS c ' . $fromSql, $bindings);
        $total = (int) ($countRows[0]['c'] ?? 0);
        if ($total > self::EXPORT_LIMIT) {
            InputValidator::failField('date_from', '导出行数超过上限 ' . self::EXPORT_LIMIT);
        }

        $rows = [];
        if ($total > 0) {
            $dbRows = Db::query(
                $this->eventSelectSql() . $fromSql
                . ' ORDER BY `ae`.`occurred_at` ASC, `ae`.`event_id` ASC LIMIT ' . self::EXPORT_LIMIT,
                $bindings
            );
            foreach ($dbRows as $row) {
                $attributed = ($row['visit_pk'] ?? null) !== null && $row['visit_pk'] !== '';
                $rows[] = [
                    (string) ($row['occurred_at'] ?? ''),
                    (int) ($row['event_id'] ?? 0),
                    (string) ($row['slot'] ?? ''),
                    (string) ($row['ad_type'] ?? ''),
                    (string) ($row['event_type'] ?? ''),
                    (string) ($row['channel'] ?? ''),
                    (string) ($row['visit_id'] ?? ''),
                    (int) ($row['resource_id'] ?? 0),
                    $row['user_id'] !== null ? (int) $row['user_id'] : '',
                    $this->maskDeviceId((string) ($row['device_id'] ?? '')),
                    (string) ($row['reason'] ?? ''),
                    $attributed ? (string) ($row['source_type'] ?? '') : '',
                    $attributed ? (string) ($row['source'] ?? '') : '',
                ];
            }
        }

        $filename = 'ad_events_' . $base['date_from'] . '_' . $base['date_to'] . '.csv';
        $content = $this->buildCsv(self::EXPORT_COLUMNS, $rows);

        $actorId = (int) ($context['admin']['admin_id'] ?? 0);
        $auditFilters = [];
        foreach (['slot', 'ad_type', 'event_type', 'channel', 'resource_id', 'user_id', 'visit_id', 'source_type', 'source'] as $key) {
            if ($base[$key] !== null && $base[$key] !== '') {
                $auditFilters[$key] = $base[$key];
            }
        }
        (new AuditService())->write(
            $actorId,
            'report.export',
            'report',
            'ads_events',
            null,
            [
                'report'    => 'ads_events',
                'date_from' => $base['date_from'],
                'date_to'   => $base['date_to'],
                'filters'   => $auditFilters,
                'row_count' => $total,
            ]
        );

        return [
            'filename'  => $filename,
            'content'   => $content,
            'row_count' => $total,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function parseFilters(array $filters): array
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($filters);

        return [
            'date_from'   => $dateFrom,
            'date_to'     => $dateTo,
            'slot'        => $this->optionalEnum($filters, 'slot', AdSlotCatalog::POSITIONS),
            'ad_type'     => $this->optionalEnum($filters, 'ad_type', self::AD_TYPES),
            'event_type'  => $this->optionalEnum($filters, 'event_type', self::EVENT_TYPES),
            'channel'     => $this->optionalEnum($filters, 'channel', self::CHANNELS),
            'resource_id' => $this->optionalPositiveInt($filters, 'resource_id'),
            'user_id'     => $this->optionalPositiveInt($filters, 'user_id'),
            'visit_id'    => $this->optionalString($filters, 'visit_id', 64),
            'source_type' => $this->optionalEnum($filters, 'source_type', self::SOURCE_TYPES),
            'source'      => $this->optionalString($filters, 'source', 64),
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function buildWhere(array $base): array
    {
        $conditions = ['`ae`.`occurred_at` >= ?', '`ae`.`occurred_at` <= ?'];
        $bindings = [
            $base['date_from'] . ' 00:00:00',
            $base['date_to'] . ' 23:59:59',
        ];
        foreach (['slot', 'ad_type', 'event_type', 'channel'] as $column) {
            $value = (string) ($base[$column] ?? '');
            if ($value !== '') {
                $conditions[] = "`ae`.`{$column}` = ?";
                $bindings[] = $value;
            }
        }
        foreach (['resource_id', 'user_id'] as $column) {
            $value = $base[$column] ?? null;
            if ($value !== null) {
                $conditions[] = "`ae`.`{$column}` = ?";
                $bindings[] = (int) $value;
            }
        }
        $visitId = (string) ($base['visit_id'] ?? '');
        if ($visitId !== '') {
            $conditions[] = '`ae`.`visit_id` = ?';
            $bindings[] = $visitId;
        }
        $sourceType = (string) ($base['source_type'] ?? '');
        if ($sourceType !== '') {
            $conditions[] = '`av`.`source_type` = ?';
            $bindings[] = $sourceType;
        }
        $source = (string) ($base['source'] ?? '');
        if ($source !== '') {
            $conditions[] = '`av`.`source` = ?';
            $bindings[] = $source;
        }

        return [implode(' AND ', $conditions), $bindings];
    }

    private function eventSelectSql(): string
    {
        return 'SELECT `ae`.`event_id`, `ae`.`slot`, `ae`.`ad_type`, `ae`.`event_type`, `ae`.`channel`, '
            . '`ae`.`visit_id`, `ae`.`user_id`, `ae`.`device_id`, `ae`.`resource_id`, `ae`.`reason`, '
            . '`ae`.`occurred_at`, `av`.`source_type` AS source_type, `av`.`source` AS source, '
            . '`av`.`visit_pk` AS visit_pk ';
    }

    /**
     * @param array<int, mixed> $bindings
     * @return array<int, array<string, mixed>>
     */
    private function buildBySlot(string $whereSql, array $bindings): array
    {
        $fromSql = 'FROM `ad_event` `ae` LEFT JOIN `attribution_visit` `av` ON `av`.`visit_id` = `ae`.`visit_id` WHERE '
            . $whereSql;

        $countRows = Db::query(
            'SELECT `ae`.`slot` AS slot, `ae`.`ad_type` AS ad_type, `ae`.`event_type` AS event_type, COUNT(*) AS c '
            . $fromSql . ' GROUP BY `ae`.`slot`, `ae`.`ad_type`, `ae`.`event_type`',
            $bindings
        );
        $statRows = Db::query(
            'SELECT `ae`.`slot` AS slot, `ae`.`ad_type` AS ad_type, '
            . 'COUNT(DISTINCT CASE WHEN `ae`.`visit_id` <> \'\' THEN `ae`.`visit_id` END) AS visit_count, '
            . 'COALESCE(SUM(CASE WHEN `av`.`visit_pk` IS NULL THEN 1 ELSE 0 END), 0) AS unattributed_count '
            . $fromSql . ' GROUP BY `ae`.`slot`, `ae`.`ad_type`',
            $bindings
        );

        $rows = [];
        foreach ($statRows as $row) {
            $slot = (string) ($row['slot'] ?? '');
            $adType = (string) ($row['ad_type'] ?? '');
            $key = $slot . '|' . $adType;
            $rows[$key] = [
                'slot'               => $slot,
                'ad_type'            => $adType,
                'counts'             => $this->emptyCounts(),
                'visit_count'        => (int) ($row['visit_count'] ?? 0),
                'unattributed_count' => (int) ($row['unattributed_count'] ?? 0),
            ];
        }
        foreach ($countRows as $row) {
            $slot = (string) ($row['slot'] ?? '');
            $adType = (string) ($row['ad_type'] ?? '');
            $key = $slot . '|' . $adType;
            if (!isset($rows[$key])) {
                $rows[$key] = [
                    'slot'               => $slot,
                    'ad_type'            => $adType,
                    'counts'             => $this->emptyCounts(),
                    'visit_count'        => 0,
                    'unattributed_count' => 0,
                ];
            }
            $type = (string) ($row['event_type'] ?? '');
            if (array_key_exists($type, $rows[$key]['counts'])) {
                $rows[$key]['counts'][$type] = (int) ($row['c'] ?? 0);
            }
        }

        $order = array_flip(AdSlotCatalog::POSITIONS);
        $list = array_values($rows);
        usort($list, function (array $a, array $b) use ($order): int {
            $ia = $order[$a['slot']] ?? PHP_INT_MAX;
            $ib = $order[$b['slot']] ?? PHP_INT_MAX;
            if ($ia !== $ib) {
                return $ia <=> $ib;
            }
            $cmp = strcmp($a['slot'], $b['slot']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp($a['ad_type'], $b['ad_type']);
        });

        return $list;
    }

    /**
     * @param array<int, mixed> $bindings
     * @return array<int, array<string, mixed>>
     */
    private function buildByChannel(string $whereSql, array $bindings): array
    {
        $rows = Db::query(
            'SELECT `ae`.`channel` AS channel, `ae`.`event_type` AS event_type, COUNT(*) AS c '
            . 'FROM `ad_event` `ae` LEFT JOIN `attribution_visit` `av` ON `av`.`visit_id` = `ae`.`visit_id` WHERE '
            . $whereSql . ' GROUP BY `ae`.`channel`, `ae`.`event_type`',
            $bindings
        );

        $grouped = [];
        foreach ($rows as $row) {
            $channel = (string) ($row['channel'] ?? '');
            if (!isset($grouped[$channel])) {
                $grouped[$channel] = $this->emptyCounts();
            }
            $type = (string) ($row['event_type'] ?? '');
            if (array_key_exists($type, $grouped[$channel])) {
                $grouped[$channel][$type] = (int) ($row['c'] ?? 0);
            }
        }
        uksort($grouped, fn (string $a, string $b): int => strcmp($a, $b));

        $list = [];
        foreach ($grouped as $channel => $counts) {
            $list[] = ['channel' => (string) $channel, 'counts' => $counts];
        }

        return $list;
    }

    /**
     * @param array<int, mixed> $bindings
     * @return array<int, array<string, mixed>>
     */
    private function buildBySource(string $whereSql, array $bindings): array
    {
        $rows = Db::query(
            'SELECT `av`.`source_type` AS source_type, `av`.`source` AS source, `ae`.`event_type` AS event_type, '
            . 'COUNT(*) AS c FROM `ad_event` `ae` JOIN `attribution_visit` `av` ON `av`.`visit_id` = `ae`.`visit_id` '
            . 'WHERE ' . $whereSql . ' GROUP BY `av`.`source_type`, `av`.`source`, `ae`.`event_type`',
            $bindings
        );

        $grouped = [];
        foreach ($rows as $row) {
            $sourceType = (string) ($row['source_type'] ?? '');
            $source = (string) ($row['source'] ?? '');
            $key = $sourceType . "\0" . $source;
            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'source_type' => $sourceType,
                    'source'      => $source,
                    'counts'      => $this->emptyCounts(),
                ];
            }
            $type = (string) ($row['event_type'] ?? '');
            if (array_key_exists($type, $grouped[$key]['counts'])) {
                $grouped[$key]['counts'][$type] = (int) ($row['c'] ?? 0);
            }
        }
        $list = array_values($grouped);
        usort($list, function (array $a, array $b): int {
            $cmp = strcmp($a['source_type'], $b['source_type']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp($a['source'], $b['source']);
        });

        return $list;
    }

    /**
     * @param array<int, mixed> $bindings
     * @return array<int, array<string, mixed>>
     */
    private function buildTrend(string $whereSql, array $bindings, string $granularity): array
    {
        $periodExpr = match ($granularity) {
            'week'  => "DATE_FORMAT(DATE_SUB(`ae`.`occurred_at`, INTERVAL WEEKDAY(`ae`.`occurred_at`) DAY), '%Y-%m-%d')",
            'month' => "DATE_FORMAT(`ae`.`occurred_at`, '%Y-%m-01')",
            default => "DATE_FORMAT(`ae`.`occurred_at`, '%Y-%m-%d')",
        };
        $rows = Db::query(
            "SELECT {$periodExpr} AS period, `ae`.`event_type` AS event_type, COUNT(*) AS c "
            . 'FROM `ad_event` `ae` LEFT JOIN `attribution_visit` `av` ON `av`.`visit_id` = `ae`.`visit_id` WHERE '
            . $whereSql . ' GROUP BY period, `ae`.`event_type`',
            $bindings
        );

        $grouped = [];
        foreach ($rows as $row) {
            $period = (string) ($row['period'] ?? '');
            if (!isset($grouped[$period])) {
                $grouped[$period] = $this->emptyCounts();
            }
            $type = (string) ($row['event_type'] ?? '');
            if (array_key_exists($type, $grouped[$period])) {
                $grouped[$period][$type] = (int) ($row['c'] ?? 0);
            }
        }
        uksort($grouped, fn (string $a, string $b): int => strcmp($a, $b));

        $list = [];
        foreach ($grouped as $period => $counts) {
            $list[] = ['period' => (string) $period, 'counts' => $counts];
        }

        return $list;
    }

    /**
     * @return array<string, int>
     */
    private function emptyCounts(): array
    {
        return array_fill_keys(self::EVENT_TYPES, 0);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatEventRow(array $row): array
    {
        $attributed = ($row['visit_pk'] ?? null) !== null && $row['visit_pk'] !== '';
        $sourceType = $attributed && $row['source_type'] !== null && $row['source_type'] !== ''
            ? (string) $row['source_type']
            : null;
        $source = $attributed && $row['source'] !== null && $row['source'] !== ''
            ? (string) $row['source']
            : null;

        return [
            'event_id'         => (int) ($row['event_id'] ?? 0),
            'slot'             => (string) ($row['slot'] ?? ''),
            'ad_type'          => (string) ($row['ad_type'] ?? ''),
            'event_type'       => (string) ($row['event_type'] ?? ''),
            'channel'          => (string) ($row['channel'] ?? ''),
            'visit_id'         => (string) ($row['visit_id'] ?? ''),
            'user_id'          => $row['user_id'] !== null ? (int) $row['user_id'] : null,
            'device_id_masked' => $this->maskDeviceId((string) ($row['device_id'] ?? '')),
            'resource_id'      => (int) ($row['resource_id'] ?? 0),
            'reason'           => (string) ($row['reason'] ?? ''),
            'occurred_at'      => TimeFormat::rfc3339((string) ($row['occurred_at'] ?? '')) ?? '',
            'attributed'       => $attributed,
            'source_type'      => $sourceType,
            'source'           => $source,
        ];
    }

    private function maskDeviceId(string $deviceId): string
    {
        $deviceId = trim($deviceId);
        if ($deviceId === '') {
            return '';
        }
        $len = strlen($deviceId);
        if ($len <= 8) {
            return substr($deviceId, 0, min(4, $len)) . '****';
        }

        return substr($deviceId, 0, 4) . '****' . substr($deviceId, -4);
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
     * @param array<string, mixed> $filters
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

    private function parseGranularity(mixed $raw): string
    {
        if ($raw === null || $raw === '') {
            return 'day';
        }
        if (!is_string($raw) || !in_array($raw, self::GRANULARITIES, true)) {
            InputValidator::failField('granularity', 'granularity 枚举值非法', 40002);
        }

        return $raw;
    }

    /**
     * @param string[] $allowed
     */
    private function optionalEnum(array $filters, string $field, array $allowed): string
    {
        $value = $filters[$field] ?? null;
        if ($value === null || $value === '') {
            return '';
        }
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            InputValidator::failField($field, "{$field} 枚举值非法", 40002);
        }

        return $value;
    }

    private function optionalString(array $filters, string $field, int $maxLen): string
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

    private function optionalPositiveInt(array $filters, string $field): ?int
    {
        if (!array_key_exists($field, $filters) || $filters[$field] === null || $filters[$field] === '') {
            return null;
        }
        if (is_array($filters[$field])) {
            InputValidator::failField($field, "{$field} 必须为大于等于 1 的整数");
        }

        return InputValidator::intValue($field, $filters[$field], 1);
    }
}
