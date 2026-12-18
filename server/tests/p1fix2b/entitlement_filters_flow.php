<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 第三批：管理端权益列表筛选/排序流程测试（service + 数据库）
 * 覆盖：source_id、granted_from/to、expire_from/to（闭区间、expire 不含 NULL）、expire_at 排序、
 *       非法日期/起止倒置 422/40001、数据范围 self 过滤。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p1fix2b/entitlement_filters_flow.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\EntitlementService;
use app\service\ResourceService;
use app\support\AdminSeedData;
use think\facade\Db;

$passed = 0;
$failed = 0;

function efAssert(bool $cond, string $name, string $detail = ''): void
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

function efExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        efAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        efAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        efAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$resourceIds = [];
$entitlementIds = [];
$userId = 0;
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$context = [
    'admin'           => ['admin_id' => $actorId, 'data_scope' => 'all'],
    'permissions'     => AdminSeedData::permissionCodes(),
    'active_role_ids' => [],
    'data_scope'      => 'all',
    'category_ids'    => [],
];

try {
    $now = date('Y-m-d H:i:s');
    $userId = (int) Db::table('user')->insertGetId([
        'nickname'   => 'p1fix2b-user-' . $suffix,
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $resourceService = new ResourceService();
    $r1 = $resourceService->create([
        'type'         => 'document',
        'title'        => "p1fix2b-权益R1-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $context);
    $r2 = $resourceService->create([
        'type'         => 'document',
        'title'        => "p1fix2b-权益R2-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $context);
    $r1Id = (int) $r1['resource_id'];
    $r2Id = (int) $r2['resource_id'];
    $resourceIds = [$r1Id, $r2Id];

    $insert = function (int $resourceId, string $sourceType, int $sourceId, string $grantedAt, ?string $expireAt) use ($userId, $now): int {
        return (int) Db::table('entitlement')->insertGetId([
            'user_id'     => $userId,
            'resource_id' => $resourceId,
            'source_type' => $sourceType,
            'source_id'   => $sourceId,
            'granted_at'  => $grantedAt,
            'expire_at'   => $expireAt,
            'status'      => 'active',
            'version'     => 1,
            'updated_at'  => $now,
        ]);
    };
    $e1 = $insert($r1Id, 'order', 101, '2026-01-01 10:00:00', '2026-06-01 00:00:00');
    $e2 = $insert($r1Id, 'order', 202, '2026-02-01 10:00:00', null);
    $e3 = $insert($r2Id, 'admin', 0, '2026-03-01 10:00:00', '2026-12-01 00:00:00');
    $entitlementIds = [$e1, $e2, $e3];

    $service = new EntitlementService();
    $base = ['user_id' => $userId];

    $res = $service->list($base + ['source_id' => 101], 1, 50, 'entitlement_id', 'desc', $context);
    efAssert(
        $res['total'] === 1 && (int) $res['list'][0]['entitlement_id'] === $e1,
        '按 source_id 精确筛选'
    );

    $res = $service->list($base + ['source_id' => 0], 1, 50, 'entitlement_id', 'desc', $context);
    efAssert(
        $res['total'] === 1 && (int) $res['list'][0]['entitlement_id'] === $e3,
        'source_id=0 筛选取后台补发权益'
    );

    $res = $service->list($base + [
        'granted_from' => '2026-02-01T00:00:00+08:00',
        'granted_to'   => '2026-02-28T23:59:59+08:00',
    ], 1, 50, 'entitlement_id', 'desc', $context);
    efAssert(
        $res['total'] === 1 && (int) $res['list'][0]['entitlement_id'] === $e2,
        'granted_from/granted_to 闭区间筛选'
    );

    $res = $service->list($base + ['expire_from' => '2026-05-01T00:00:00+08:00'], 1, 50, 'entitlement_id', 'desc', $context);
    $ids = array_map(static fn (array $row): int => (int) $row['entitlement_id'], $res['list']);
    sort($ids);
    efAssert(
        $res['total'] === 2 && $ids === [$e1, $e3],
        'expire_from 筛选不含 expire_at IS NULL'
    );

    $res = $service->list($base + ['expire_to' => '2026-07-01T00:00:00+08:00'], 1, 50, 'entitlement_id', 'desc', $context);
    efAssert(
        $res['total'] === 1 && (int) $res['list'][0]['entitlement_id'] === $e1,
        'expire_to 筛选仅命中区间内非空过期时间'
    );

    $res = $service->list($base, 1, 50, 'expire_at', 'desc', $context);
    $idsDesc = array_map(static fn (array $row): int => (int) $row['entitlement_id'], $res['list']);
    efAssert(
        $res['total'] === 3 && $idsDesc === [$e3, $e1, $e2],
        '按 expire_at 降序排序（NULL 排最后）',
        json_encode($idsDesc)
    );

    efExpectBiz(
        fn () => $service->list($base + [
            'granted_from' => '2026-03-01T00:00:00+08:00',
            'granted_to'   => '2026-02-01T00:00:00+08:00',
        ], 1, 50, 'entitlement_id', 'desc', $context),
        422,
        40001,
        'granted_from 晚于 granted_to 返回 422/40001'
    );
    efExpectBiz(
        fn () => $service->list($base + [
            'expire_from' => '2026-12-01T00:00:00+08:00',
            'expire_to'   => '2026-06-01T00:00:00+08:00',
        ], 1, 50, 'entitlement_id', 'desc', $context),
        422,
        40001,
        'expire_from 晚于 expire_to 返回 422/40001'
    );
    efExpectBiz(
        fn () => $service->list($base + ['granted_from' => 'not-a-date'], 1, 50, 'entitlement_id', 'desc', $context),
        422,
        40001,
        '非法日期返回 422/40001'
    );
    efExpectBiz(
        fn () => $service->list($base + ['source_id' => '-1'], 1, 50, 'entitlement_id', 'desc', $context),
        422,
        40001,
        '非法 source_id 返回 422/40001'
    );

    $selfContext = $context;
    $selfContext['data_scope'] = 'self';
    $selfContext['admin']['data_scope'] = 'self';
    $resSelf = $service->list($base, 1, 50, 'entitlement_id', 'desc', $selfContext);
    efAssert($resSelf['total'] === 3, '数据范围 self 返回本人资源权益');

    $otherSelf = $selfContext;
    $otherSelf['admin']['admin_id'] = $actorId + 99999;
    $resOther = $service->list($base, 1, 50, 'entitlement_id', 'desc', $otherSelf);
    efAssert($resOther['total'] === 0, '数据范围 self 过滤他人资源权益');
} catch (Throwable $e) {
    efAssert(false, '前置异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach ($entitlementIds as $eid) {
        Db::table('entitlement')->where('entitlement_id', $eid)->delete();
    }
    foreach ($resourceIds as $rid) {
        Db::table('resource_asset')->where('resource_id', $rid)->delete();
        Db::table('resource_channel')->where('resource_id', $rid)->delete();
        Db::table('publish_task')->where('resource_id', $rid)->delete();
        Db::table('resource_owner')->where('resource_id', $rid)->delete();
        Db::table('resource_category_rel')->where('resource_id', $rid)->delete();
        Db::table('resource_tag_rel')->where('resource_id', $rid)->delete();
        Db::table('resource')->where('resource_id', $rid)->delete();
    }
    if ($userId > 0) {
        Db::table('user')->where('user_id', $userId)->delete();
    }
}

echo PHP_EOL . "p1fix2b 权益筛选流程测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
