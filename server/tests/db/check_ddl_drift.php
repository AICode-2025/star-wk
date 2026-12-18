<?php
declare(strict_types=1);

/**
 * DB-03 DDL 结构漂移只读检查（DB-01 A / DB-02 A 配套）
 *
 * 口径：`server/database/migrations/` 为唯一结构真源；`contracts/db/core-12.sql` 为派生结构快照。
 * 本脚本对比 core-12.sql 中声明的表结构与当前库实际结构，忽略注释差异：
 *  - 比对：表、列（类型/可空/默认值）、主键/唯一键/普通索引、外键、引擎与字符集
 *  - core-12.sql 未声明的库表仅作信息提示，不计失败（快照不保证覆盖全部增量表）
 *  - 有任何结构差异时退出码非 0，可接入发版前检查（不阻塞日常合并）
 *
 * 用法：php server/tests/db/check_ddl_drift.php
 */

require __DIR__ . '/../bootstrap.php';

use think\facade\Db;

function lowerKeys(array $row): array
{
    $out = [];
    foreach ($row as $k => $v) {
        $out[strtolower((string) $k)] = $v;
    }
    return $out;
}

function normalizeDefault(?string $default): ?string
{
    if ($default === null) {
        return null;
    }
    $d = trim($default);
    if (strtoupper($d) === 'NULL') {
        return null;
    }
    if (preg_match('/^current_timestamp(\(\d*\))?$/i', $d)) {
        return 'current_timestamp';
    }
    if (preg_match("/^'(.*)'$/s", $d, $m)) {
        $d = $m[1];
    }
    if (preg_match('/^-?\d+(\.\d+)?$/', $d)) {
        return rtrim(rtrim(number_format((float) $d, 6, '.', ''), '0'), '.');
    }
    return strtolower($d);
}

function parseSqlStructure(string $sql): array
{
    $tables = [];
    preg_match_all(
        '/CREATE TABLE IF NOT EXISTS `([^`]+)`\s*\((.*?)\n\)\s*ENGINE=([^ ;]+)[^;]*DEFAULT CHARSET=([^ ;]+)[^;]*;/s',
        $sql,
        $matches,
        PREG_SET_ORDER
    );

    foreach ($matches as $m) {
        $table = $m[1];
        $body = $m[2];
        $columns = [];
        $indexes = [];
        $fks = [];

        foreach (preg_split('/\r?\n/', $body) as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '--')) {
                continue;
            }
            if (preg_match('/^`([^`]+)`\s+([A-Za-z0-9]+(?:\([^)]*\))?)(.*)$/', $line, $cm)) {
                $name = $cm[1];
                $type = strtolower($cm[2]);
                $rest = $cm[3];
                $nullable = stripos($rest, 'NOT NULL') === false;
                $default = null;
                if (preg_match('/\bDEFAULT\s+(\'(?:[^\']|\'\')*\'|NULL|CURRENT_TIMESTAMP(?:\(\d*\))?|[^\s,]+)/i', $rest, $dm)) {
                    $default = normalizeDefault($dm[1]);
                }
                $columns[$name] = ['type' => $type, 'nullable' => $nullable, 'default' => $default];
                continue;
            }
            if (preg_match('/^PRIMARY KEY\s*\(([^)]+)\)/i', $line, $im)) {
                $cols = array_map(fn ($c) => trim($c, " `"), explode(',', $im[1]));
                $indexes['PRIMARY'] = ['unique' => true, 'cols' => $cols];
                continue;
            }
            if (preg_match('/^UNIQUE KEY\s+`([^`]+)`\s*\(([^)]+)\)/i', $line, $im)) {
                $cols = array_map(fn ($c) => trim($c, " `"), explode(',', $im[2]));
                $indexes[$im[1]] = ['unique' => true, 'cols' => $cols];
                continue;
            }
            if (preg_match('/^(?:FULLTEXT\s+|SPATIAL\s+)?(?:KEY|INDEX)\s+`([^`]+)`\s*\(([^)]+)\)/i', $line, $im)) {
                $cols = array_map(fn ($c) => trim($c, " `"), explode(',', $im[2]));
                $indexes[$im[1]] = ['unique' => false, 'cols' => $cols];
                continue;
            }
            if (preg_match('/^CONSTRAINT\s+`([^`]+)`\s+FOREIGN KEY\s*\(([^)]+)\)\s+REFERENCES\s+`([^`]+)`\s*\(([^)]+)\)/i', $line, $fm)) {
                $cols = array_map(fn ($c) => trim($c, " `"), explode(',', $fm[2]));
                $refCols = array_map(fn ($c) => trim($c, " `"), explode(',', $fm[4]));
                $fks[$fm[1]] = ['table' => $fm[3], 'cols' => $cols, 'ref_cols' => $refCols];
            }
        }

        $tables[$table] = [
            'columns' => $columns,
            'indexes' => $indexes,
            'fks' => $fks,
            'engine' => strtolower($m[3]),
            'charset' => strtolower($m[4]),
        ];
    }

    return $tables;
}

function fetchDbStructure(string $table): ?array
{
    $tbl = Db::query(
        'SELECT ENGINE AS engine, TABLE_COLLATION AS table_collation FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table]
    );
    if ($tbl === []) {
        return null;
    }
    $tbl = lowerKeys($tbl[0]);
    $charset = explode('_', (string) $tbl['table_collation'])[0];

    $colRows = Db::query(
        'SELECT COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default
         FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
        [$table]
    );
    $columns = [];
    foreach ($colRows as $r) {
        $r = lowerKeys($r);
        $columns[$r['column_name']] = [
            'type' => strtolower((string) $r['column_type']),
            'nullable' => strtoupper((string) $r['is_nullable']) === 'YES',
            'default' => normalizeDefault($r['column_default'] === null ? null : (string) $r['column_default']),
        ];
    }

    $idxRows = Db::query(
        'SELECT INDEX_NAME AS index_name, NON_UNIQUE AS non_unique, COLUMN_NAME AS column_name
         FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
         ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        [$table]
    );
    $indexes = [];
    foreach ($idxRows as $r) {
        $r = lowerKeys($r);
        $name = $r['index_name'];
        if (!isset($indexes[$name])) {
            $indexes[$name] = ['unique' => (int) $r['non_unique'] === 0, 'cols' => []];
        }
        $indexes[$name]['cols'][] = $r['column_name'];
    }

    $fkRows = Db::query(
        'SELECT CONSTRAINT_NAME AS constraint_name, COLUMN_NAME AS column_name, REFERENCED_TABLE_NAME AS referenced_table_name, REFERENCED_COLUMN_NAME AS referenced_column_name
         FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL
         ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION',
        [$table]
    );
    $fks = [];
    foreach ($fkRows as $r) {
        $r = lowerKeys($r);
        $name = $r['constraint_name'];
        if (!isset($fks[$name])) {
            $fks[$name] = ['table' => $r['referenced_table_name'], 'cols' => [], 'ref_cols' => []];
        }
        $fks[$name]['cols'][] = $r['column_name'];
        $fks[$name]['ref_cols'][] = $r['referenced_column_name'];
    }

    return [
        'columns' => $columns,
        'indexes' => $indexes,
        'fks' => $fks,
        'engine' => strtolower((string) $tbl['engine']),
        'charset' => $charset,
    ];
}

$sqlPath = dirname(__DIR__, 3) . '/contracts/db/core-12.sql';
$sql = (string) file_get_contents($sqlPath);
$fileTables = parseSqlStructure($sql);

if ($fileTables === []) {
    echo "[FAIL] 未能解析 core-12.sql 的任何 CREATE TABLE\n";
    exit(1);
}

$diffs = [];
$dbOnlyTables = [];

$dbTables = array_map(
    fn ($r) => (string) array_values(lowerKeys($r))[0],
    Db::query("SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")
);
$dbTables = array_values($dbTables);
foreach ($dbTables as $t) {
    if (!isset($fileTables[$t])) {
        $dbOnlyTables[] = $t;
    }
}

foreach ($fileTables as $table => $expect) {
    $actual = fetchDbStructure($table);
    if ($actual === null) {
        $diffs[] = "缺失表: {$table}";
        continue;
    }

    foreach ($expect['columns'] as $col => $def) {
        if (!isset($actual['columns'][$col])) {
            $diffs[] = "缺失列: {$table}.{$col}（{$def['type']}）";
            continue;
        }
        $a = $actual['columns'][$col];
        if ($a['type'] !== $def['type']) {
            $diffs[] = "类型不一致: {$table}.{$col} file={$def['type']} db={$a['type']}";
        }
        if ($a['nullable'] !== $def['nullable']) {
            $diffs[] = "可空不一致: {$table}.{$col} file=" . ($def['nullable'] ? 'NULL' : 'NOT NULL') . ' db=' . ($a['nullable'] ? 'NULL' : 'NOT NULL');
        }
        if ($a['default'] !== $def['default']) {
            $diffs[] = "默认值不一致: {$table}.{$col} file=" . var_export($def['default'], true) . ' db=' . var_export($a['default'], true);
        }
    }
    foreach ($actual['columns'] as $col => $a) {
        if (!isset($expect['columns'][$col])) {
            $diffs[] = "库多出列: {$table}.{$col}（{$a['type']}）";
        }
    }

    foreach ($expect['indexes'] as $name => $idx) {
        if (!isset($actual['indexes'][$name])) {
            $diffs[] = "缺失索引: {$table}.{$name}(" . implode(',', $idx['cols']) . ')';
            continue;
        }
        $ai = $actual['indexes'][$name];
        if ($ai['unique'] !== $idx['unique']) {
            $diffs[] = "索引唯一性不一致: {$table}.{$name} file=" . ($idx['unique'] ? 'UNIQUE' : 'INDEX') . ' db=' . ($ai['unique'] ? 'UNIQUE' : 'INDEX');
        }
        if ($ai['cols'] !== $idx['cols']) {
            $diffs[] = "索引列不一致: {$table}.{$name} file=(" . implode(',', $idx['cols']) . ') db=(' . implode(',', $ai['cols']) . ')';
        }
    }
    foreach ($actual['indexes'] as $name => $ai) {
        if (!isset($expect['indexes'][$name])) {
            $diffs[] = "库多出索引: {$table}.{$name}(" . implode(',', $ai['cols']) . ')';
        }
    }

    foreach ($expect['fks'] as $name => $fk) {
        if (!isset($actual['fks'][$name])) {
            $diffs[] = "缺失外键: {$table}.{$name}";
            continue;
        }
        $afk = $actual['fks'][$name];
        if ($afk['table'] !== $fk['table'] || $afk['cols'] !== $fk['cols'] || $afk['ref_cols'] !== $fk['ref_cols']) {
            $diffs[] = "外键定义不一致: {$table}.{$name} file={$fk['table']}(" . implode(',', $fk['cols']) . ') db=' . $afk['table'] . '(' . implode(',', $afk['cols']) . ')';
        }
    }
    foreach ($actual['fks'] as $name => $afk) {
        if (!isset($expect['fks'][$name])) {
            $diffs[] = "库多出外键: {$table}.{$name}";
        }
    }

    if ($actual['engine'] !== $expect['engine']) {
        $diffs[] = "引擎不一致: {$table} file={$expect['engine']} db={$actual['engine']}";
    }
    if ($actual['charset'] !== $expect['charset']) {
        $diffs[] = "字符集不一致: {$table} file={$expect['charset']} db={$actual['charset']}";
    }
}

echo 'core-12.sql 声明表数: ' . count($fileTables) . PHP_EOL;
echo '库中表数: ' . count($dbTables) . PHP_EOL;
echo 'core-12.sql 未覆盖的库表（信息提示，不计失败）: ' . count($dbOnlyTables) . PHP_EOL;
echo '结构差异条数: ' . count($diffs) . PHP_EOL;
foreach ($diffs as $d) {
    echo '  [DIFF] ' . $d . PHP_EOL;
}

exit($diffs === [] ? 0 : 1);
