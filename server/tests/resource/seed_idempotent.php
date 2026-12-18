<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_resource 迁移与种子幂等测试
 * 覆盖：资源相关表存在、权限码 22 个（1A 18 + 1B 4）、内置角色默认权限、分类/标签种子、db:seed 连续两次幂等。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/resource/seed_idempotent.php
 */

require __DIR__ . '/../bootstrap.php';

use app\support\AdminSeedData;
use app\support\ResourceSeedData;
use think\facade\Db;

$passed = 0;
$failed = 0;

function sAssert(bool $cond, string $name, string $detail = ''): void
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

try {
    // 1. 迁移表与登记
    $tables = array_map(
        fn ($row) => (string) array_values($row)[0],
        Db::query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')
    );
    $required = [
        'resource', 'resource_asset', 'resource_channel', 'publish_task',
        'resource_category', 'resource_tag', 'resource_category_rel',
        'resource_tag_rel', 'resource_owner', 'role_category',
    ];
    sAssert(array_diff($required, $tables) === [], '资源相关表齐全', 'missing=' . implode(',', array_diff($required, $tables)));
    $migration = Db::table('schema_migrations')->where('version', '20261216_0005_create_resource_tables')->find();
    sAssert($migration !== null, '迁移 20261216_0005 已登记 schema_migrations');

    // 2. 权限码与内置角色默认权限
    $codes = AdminSeedData::permissionCodes();
    sAssert(count($codes) === 24, '权限码清单共 24 个（1A 18 + 1B 4 + 阶段 2 2）', 'count=' . count($codes));
    foreach (['resource.view', 'entitlement.manage', 'resource.edit', 'resource.publish'] as $code) {
        sAssert(in_array($code, $codes, true), "权限码 {$code} 已定义");
    }
    $inDb = array_map('strval', Db::table('permission')->column('perm_code'));
    foreach ($codes as $code) {
        if (!in_array($code, $inDb, true)) {
            sAssert(false, "权限码 {$code} 已落库");
        }
    }
    sAssert(array_diff($codes, $inDb) === [], '权限码清单全部落库');

    $editorRole = Db::table('role')->where('name', AdminSeedData::ROLE_EDITOR)->find();
    $reviewerRole = Db::table('role')->where('name', AdminSeedData::ROLE_REVIEWER)->find();
    sAssert($editorRole !== null && (int) $editorRole['is_builtin'] === 1, '内置内容编辑角色存在');
    sAssert($reviewerRole !== null && (int) $reviewerRole['is_builtin'] === 1, '内置审核员角色存在');
    if ($editorRole !== null) {
        $editorPermIds = array_map('intval', Db::table('role_permission')->where('role_id', (int) $editorRole['role_id'])->column('permission_id'));
        $editorPerms = $editorPermIds === [] ? [] : Db::table('permission')->whereIn('permission_id', $editorPermIds)->column('perm_code');
        sAssert(in_array('resource.view', $editorPerms, true), '内容编辑默认含 resource.view');
    }
    if ($reviewerRole !== null) {
        $reviewerPermIds = array_map('intval', Db::table('role_permission')->where('role_id', (int) $reviewerRole['role_id'])->column('permission_id'));
        $reviewerPerms = $reviewerPermIds === [] ? [] : Db::table('permission')->whereIn('permission_id', $reviewerPermIds)->column('perm_code');
        sAssert(in_array('resource.view', $reviewerPerms, true), '审核员默认含 resource.view');
    }

    // 3. 分类/标签最小种子
    sAssert(ResourceSeedData::categories() !== [] && ResourceSeedData::tags() !== [], '分类/标签种子定义非空');
    sAssert(Db::table('resource_category')->count() >= count(ResourceSeedData::categories()), '分类种子已落库');
    sAssert(Db::table('resource_tag')->count() >= count(ResourceSeedData::tags()), '标签种子已落库');
    sAssert(Db::table('resource_category')->where('status', 1)->count() >= 1, '分类种子状态 active');

    // 4. ds:seed 连续执行两次幂等（行数与种子内容不变）
    $trackedTables = [
        'permission', 'role', 'role_permission', 'resource_category', 'resource_tag', 'setting',
    ];
    $countsBefore = [];
    foreach ($trackedTables as $table) {
        $countsBefore[$table] = (int) Db::table($table)->count();
    }
    $catSnapshotBefore = Db::table('resource_category')->order('category_id', 'asc')->select()->toArray();
    $tagSnapshotBefore = Db::table('resource_tag')->order('tag_id', 'asc')->select()->toArray();

    $serverRoot = dirname(__DIR__, 2);
    $cmd = 'cd ' . escapeshellarg($serverRoot) . ' && ' . escapeshellarg(PHP_BINARY) . ' think db:seed 2>&1';
    $out1 = [];
    $rc1 = 0;
    exec($cmd, $out1, $rc1);
    $out2 = [];
    $rc2 = 0;
    exec($cmd, $out2, $rc2);

    $countsAfter = [];
    foreach ($trackedTables as $table) {
        $countsAfter[$table] = (int) Db::table($table)->count();
    }
    $catSnapshotAfter = Db::table('resource_category')->order('category_id', 'asc')->select()->toArray();
    $tagSnapshotAfter = Db::table('resource_tag')->order('tag_id', 'asc')->select()->toArray();

    sAssert($rc1 === 0 && $rc2 === 0, 'db:seed 连续两次退出码 0', "rc1={$rc1}, rc2={$rc2}");
    sAssert($countsBefore === $countsAfter, 'db:seed 幂等（表行数不变）', json_encode($countsAfter, JSON_UNESCAPED_UNICODE));
    sAssert($catSnapshotBefore === $catSnapshotAfter, '分类种子数据不被覆盖/重复');
    sAssert($tagSnapshotBefore === $tagSnapshotAfter, '标签种子数据不被覆盖/重复');
    sAssert(str_contains(implode("\n", $out2), '[skip]'), 'db:seed 第二次输出 [skip]');
} catch (Throwable $e) {
    sAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

echo PHP_EOL . "p1a_resource 种子幂等测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
