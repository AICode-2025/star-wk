<?php
declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/lib.php';

use app\model\AdminUser;
use think\facade\Db;

$suffix = bin2hex(random_bytes(4));

try {
    $version = Db::query('SELECT VERSION() AS v')[0]['v'] ?? 'unknown';
    echo "数据库版本: {$version}" . PHP_EOL;

    $username = "poc-orm-{$suffix}";
    $item = AdminUser::create(['username' => $username, 'password_hash' => 'poc-placeholder-hash', 'status' => 1]);
    pocAssert(($item->admin_id ?? 0) > 0, 'ORM create 成功', 'admin_id=' . ($item->admin_id ?? 0));

    $found = AdminUser::where('username', $username)->find();
    pocAssert($found !== null && (int) $found->status === 1, 'ORM 查询成功');
    $found->status = 0;
    $found->save();
    $found2 = AdminUser::find($found->admin_id);
    pocAssert($found2 !== null && (int) $found2->status === 0, 'ORM 更新成功');

    // 事务回滚：第二条触发 uk_username 唯一键冲突
    $rollbackName = "poc-rollback-{$suffix}";
    $caught = false;
    Db::startTrans();
    try {
        Db::table('admin_user')->insert(['username' => $rollbackName, 'password_hash' => 'tx-a', 'status' => 1]);
        Db::table('admin_user')->insert(['username' => $rollbackName, 'password_hash' => 'tx-b', 'status' => 1]);
        Db::commit();
    } catch (Throwable $e) {
        Db::rollback();
        $caught = true;
    }
    $count = Db::table('admin_user')->where('username', $rollbackName)->count();
    pocAssert($caught && $count === 0, '事务回滚后无残留', 'caught=' . ($caught ? 'yes' : 'no') . ", count={$count}");

    // 事务提交
    $commitA = "poc-commit-a-{$suffix}";
    $commitB = "poc-commit-b-{$suffix}";
    Db::startTrans();
    try {
        Db::table('admin_user')->insert(['username' => $commitA, 'password_hash' => 'tx-1', 'status' => 1]);
        Db::table('admin_user')->insert(['username' => $commitB, 'password_hash' => 'tx-2', 'status' => 1]);
        Db::commit();
    } catch (Throwable $e) {
        Db::rollback();
        throw $e;
    }
    $committed = Db::table('admin_user')->whereIn('username', [$commitA, $commitB])->count();
    pocAssert($committed === 2, '事务提交后 2 条可见', "count={$committed}");

    // 清理
    Db::table('admin_user')->whereLike('username', "poc-%-{$suffix}")->delete();
    $left = Db::table('admin_user')->whereLike('username', "poc-%-{$suffix}")->count();
    pocAssert($left === 0, 'POC 数据清理完成');
} catch (Throwable $e) {
    pocAssert(false, 'ORM / 事务 POC 异常', get_class($e) . ': ' . $e->getMessage());
}

pocSummary('ORM + 事务 POC');
