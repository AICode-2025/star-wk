<?php
declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';

use think\facade\Db;

$passed = 0;
$failed = 0;

function vAssert(bool $condition, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

/** MySQL 8.4 下 information_schema 列名大小写不稳定，统一转小写取值 */
function lowerKeys(array $row): array
{
    $out = [];
    foreach ($row as $k => $v) {
        $out[strtolower((string) $k)] = $v;
    }
    return $out;
}

$coreTables = [
    'user', 'user_auth', 'resource', 'resource_asset', 'vip_plan', 'order',
    'payment_record', 'entitlement', 'setting', 'admin_user', 'audit_log', 'publish_task',
];

try {
    $tables = array_map(
        fn ($row) => (string) lowerKeys($row)['table_name'],
        Db::query('SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE()')
    );
    $missing = array_values(array_diff($coreTables, $tables));
    vAssert($missing === [], '核心 12 表齐全', 'found=' . count(array_intersect($coreTables, $tables)) . '/12' . ($missing ? ', missing=' . implode(',', $missing) : ''));

    $systemTables = array_values(array_diff($tables, $coreTables));
    vAssert(in_array('schema_migrations', $systemTables, true), 'schema_migrations 系统表存在', '系统表: ' . (implode(',', $systemTables) ?: '无'));

    // payment_config.app_id 为支付渠道 AppID（微信/支付宝），不是多租户 app_id，排除
    $forbidden = Db::query(
        "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name FROM information_schema.columns
         WHERE table_schema = DATABASE() AND column_name IN ('app_id','tenant_id')
           AND NOT (table_name = 'payment_config' AND column_name = 'app_id')"
    );
    vAssert($forbidden === [], '不含 app_id/tenant_id 列', 'count=' . count($forbidden));

    $uniqueRows = Db::query(
        "SELECT table_name, index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols
         FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND non_unique = 0 AND table_name IN ('user','user_auth','resource','resource_asset','vip_plan','order','payment_record','entitlement','setting','admin_user','audit_log','publish_task')
         GROUP BY table_name, index_name"
    );
    $unique = [];
    foreach ($uniqueRows as $row) {
        $row = lowerKeys($row);
        $unique[$row['table_name'] . '.' . $row['index_name']] = (string) $row['cols'];
    }

    $requiredUnique = [
        'order.uk_order_no'            => 'order_no',
        'payment_record.uk_transaction_id' => 'transaction_id',
        'entitlement.uk_entitlement'   => 'user_id,resource_id,source_type,source_id',
    ];
    foreach ($requiredUnique as $key => $expectCols) {
        $actual = $unique[$key] ?? '(缺失)';
        vAssert($actual === $expectCols, "唯一键 {$key}", "cols={$actual}");
    }

    $otherUnique = [
        'user_auth.uk_platform_openid'          => 'platform,openid',
        'admin_user.uk_username'                => 'username',
        'publish_task.uk_resource_channel_platform' => 'resource_id,channel,platform',
    ];
    foreach ($otherUnique as $key => $expectCols) {
        $actual = $unique[$key] ?? '(缺失)';
        vAssert($actual === $expectCols, "唯一键 {$key}", "cols={$actual}");
    }

    $setting = Db::table('setting')->where('key', 'membership_unlocks_all')->find();
    vAssert(
        $setting !== null && (string) $setting['value'] === 'false' && (string) $setting['type'] === 'bool',
        'seed: setting.membership_unlocks_all=false (bool)',
        $setting ? "value={$setting['value']}, type={$setting['type']}, version={$setting['version']}" : '缺失'
    );

    $adminCount = Db::table('admin_user')->count();
    $username = trim((string) env('SEED_ADMIN_USERNAME', 'admin')) ?: 'admin';
    $admin = Db::table('admin_user')->where('username', $username)->find();
    $hash = $admin ? (string) $admin['password_hash'] : '';
    $hashOk = $hash !== '' && (str_starts_with($hash, '$2y$') || str_starts_with($hash, '$argon'));
    vAssert($admin !== null && $hashOk, "seed: 超管账号占位 username={$username}", "admin_user_total={$adminCount}, hash_prefix=" . substr($hash, 0, 4));

    $migrations = Db::table('schema_migrations')->order('id', 'asc')->column('version');
    $baseMigrations = [
        '20261216_0001_create_schema_migrations',
        '20261216_0003_create_core_12_tables',
        '20261216_0004_create_rbac_auth_tables',
    ];
    $missingBase = array_values(array_diff($baseMigrations, $migrations));
    $files = array_map(
        fn ($f) => pathinfo($f, PATHINFO_FILENAME),
        glob(__DIR__ . '/../../database/migrations/*.sql') ?: []
    );
    $missingFiles = array_values(array_diff($files, $migrations));
    vAssert(
        $missingBase === [] && $missingFiles === [],
        'schema_migrations 已登记全部迁移文件（含初始 3 条）',
        'registered=' . count($migrations) . ', files=' . count($files)
        . ($missingBase ? ', missing_base=' . implode(',', $missingBase) : '')
        . ($missingFiles ? ', unregistered=' . implode(',', $missingFiles) : '')
    );
} catch (Throwable $e) {
    vAssert(false, '核心 12 表校验异常', get_class($e) . ': ' . $e->getMessage());
}

echo PHP_EOL . "核心 12 表校验: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
