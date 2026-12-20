<?php
declare(strict_types=1);

/**
 * G-7 报表查询索引存在性测试（information_schema 断言 + schema_migrations 登记）
 * 覆盖：order.idx_order_created_at(created_at)、payment_record.idx_payment_status_paid_at(status,paid_at)；
 *       迁移 20261221_0036/0037 已登记。
 * 前置：cd server && php think db:migrate && php think db:seed
 * 用法：cd server && php tests/db/report_indexes_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use think\facade\Db;

$passed = 0;
$failed = 0;

function riAssert(bool $cond, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

function riLower(array $row): array
{
    $out = [];
    foreach ($row as $k => $v) {
        $out[strtolower((string) $k)] = $v;
    }
    return $out;
}

$expected = [
    ['order', 'idx_order_created_at', 'created_at'],
    ['payment_record', 'idx_payment_status_paid_at', 'status,paid_at'],
];
foreach ($expected as [$table, $index, $columns]) {
    $rows = Db::query(
        'SELECT INDEX_NAME AS index_name, NON_UNIQUE AS non_unique, '
        . 'GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols '
        . 'FROM information_schema.STATISTICS '
        . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? '
        . 'GROUP BY INDEX_NAME, NON_UNIQUE',
        [$table, $index]
    );
    $row = $rows !== [] ? riLower($rows[0]) : null;
    riAssert(
        $row !== null && (int) $row['non_unique'] === 1 && (string) $row['cols'] === $columns,
        "索引 {$table}.{$index}({$columns}) 存在",
        $row === null ? '缺失' : "cols={$row['cols']}, non_unique={$row['non_unique']}"
    );
}

$applied = array_map(
    'strval',
    Db::table('schema_migrations')->whereIn('version', [
        '20261221_0036_add_order_idempotency_key',
        '20261221_0037_add_report_query_indexes',
    ])->column('version')
);
riAssert(
    in_array('20261221_0036_add_order_idempotency_key', $applied, true)
    && in_array('20261221_0037_add_report_query_indexes', $applied, true),
    '迁移 0036/0037 已登记 schema_migrations',
    'registered=' . implode(',', $applied)
);

echo PHP_EOL . "report_indexes_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
