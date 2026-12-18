<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 修复（A-16）侵权下架状态流转与权益处理测试（service + 数据库）
 * 覆盖：发布资源 -> takedown_pending -> takedown；takedown 确认后 active 权益 revoked（记录保留），
 *       expired 权益不变；通道隐藏；权限 resource.takedown 校验；审计 resource.takedown / entitlement.revoke；
 *       普通 offline 按契约 0.2.1 不自动撤销权益（现状核对）。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p1fix/a16_takedown_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\EntitlementService;
use app\service\PublishService;
use app\service\ResourceService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function tdAssert(bool $cond, string $name, string $detail = ''): void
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

function tdExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        tdAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        tdAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        tdAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function tdContext(int $adminId, array $permissions): array
{
    return [
        'admin'           => [
            'admin_id'   => $adminId,
            'data_scope' => 'all',
        ],
        'permissions'     => $permissions,
        'active_role_ids' => [],
        'data_scope'      => 'all',
        'category_ids'    => [],
    ];
}

$suffix = bin2hex(random_bytes(4));
$resourceIds = [];
$userIds = [];
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$allPermissions = AdminSeedData::permissionCodes();
$superCtx = tdContext($actorId, $allPermissions);
$noTakedownCtx = tdContext($actorId, ['resource.edit', 'resource.view', 'resource.publish']);

try {
    $resourceService = new ResourceService(linkWhitelist: new LinkWhitelist(['example.com']));
    $publishService = new PublishService(linkWhitelist: new LinkWhitelist(['example.com']));
    $entitlementService = new EntitlementService();

    $now = date('Y-m-d H:i:s');
    $userIdActive = (int) Db::table('user')->insertGetId([
        'nickname'   => "td-active-{$suffix}",
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $userIds[] = $userIdActive;
    $userIdExpired = (int) Db::table('user')->insertGetId([
        'nickname'   => "td-expired-{$suffix}",
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $userIds[] = $userIdExpired;

    // 准备已发布资源与权益
    $resource = $resourceService->create([
        'type'         => 'document',
        'title'        => "侵权下架-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
    ], $superCtx);
    $resourceId = (int) $resource['resource_id'];
    $resourceIds[] = $resourceId;
    $publishService->publish($resourceId, ['channels' => ['h5']], $superCtx);

    $entActive = $entitlementService->create([
        'user_id'     => $userIdActive,
        'resource_id' => $resourceId,
        'reason'      => '测试授予',
        'confirm'     => true,
    ], $superCtx);
    $entExpired = $entitlementService->create([
        'user_id'     => $userIdExpired,
        'resource_id' => $resourceId,
        'reason'      => '测试授予-过期',
        'confirm'     => true,
    ], $superCtx);
    Db::table('entitlement')->where('entitlement_id', (int) $entExpired['entitlement_id'])->update([
        'status'     => 'expired',
        'updated_at' => $now,
    ]);

    // 1. 权限校验：缺少 resource.takedown 拒绝
    tdExpectBiz(
        fn () => $resourceService->startTakedown($resourceId, ['reason' => '投诉'], $noTakedownCtx),
        403,
        40301,
        'startTakedown 缺少 resource.takedown 权限 403/40301'
    );
    tdAssert(
        (string) Db::table('resource')->where('resource_id', $resourceId)->value('status') === 'published',
        '无权限时资源状态不变'
    );

    // 2. 发布状态 -> takedown_pending（临时下架）：通道隐藏，权益暂不撤销
    $pending = $resourceService->startTakedown($resourceId, ['reason' => '侵权投诉待确认'], $superCtx);
    tdAssert($pending['status'] === 'takedown_pending', 'startTakedown 后状态 takedown_pending');
    tdAssert(($pending['extra']['channels'] ?? null) === [], '临时下架清空 resource.extra.channels');
    tdAssert(
        (int) Db::table('resource_channel')->where('resource_id', $resourceId)->where('is_visible', 1)->count() === 0,
        '临时下架将 resource_channel.is_visible 置 0'
    );
    tdAssert(
        (string) Db::table('entitlement')->where('entitlement_id', (int) $entActive['entitlement_id'])->value('status') === 'active',
        '临时下架阶段权益保持 active'
    );
    tdAssert(
        (int) Db::table('audit_log')
            ->where('action', 'resource.takedown_pending')
            ->where('object_type', 'resource')
            ->where('object_id', (string) $resourceId)
            ->count() === 1,
        'startTakedown 写审计 resource.takedown_pending（契约 0.2.2）'
    );

    // 3. 临时下架期间禁止发布
    tdExpectBiz(
        fn () => $publishService->publish($resourceId, ['channels' => ['h5']], $superCtx),
        409,
        40902,
        'takedown_pending 状态禁止发布 409/40902'
    );

    // 4. 确认下架：takedown_pending -> takedown，active 权益 revoked，expired 保持
    $takenDown = $resourceService->confirmTakedown(
        $resourceId,
        ['reason' => '侵权成立', 'confirm' => true],
        $superCtx
    );
    tdAssert(
        ($takenDown['resource']['status'] ?? '') === 'takedown'
        && ($takenDown['revoked_entitlement_count'] ?? -1) === 1,
        'confirmTakedown 后状态 takedown 且返回 revoked_entitlement_count=1'
    );
    $activeRow = Db::table('entitlement')->where('entitlement_id', (int) $entActive['entitlement_id'])->find();
    tdAssert(
        $activeRow !== null && (string) $activeRow['status'] === 'revoked' && (int) $activeRow['version'] === (int) $entActive['version'] + 1,
        '确认下架后 active 权益置 revoked 且 version+1（记录保留）'
    );
    $expiredRow = Db::table('entitlement')->where('entitlement_id', (int) $entExpired['entitlement_id'])->find();
    tdAssert(
        $expiredRow !== null && (string) $expiredRow['status'] === 'expired' && (int) $expiredRow['version'] === (int) $entExpired['version'],
        '确认下架不改动已 expired 权益'
    );
    tdAssert(
        (int) Db::table('entitlement')->where('resource_id', $resourceId)->count() === 2,
        '确认下架不物理删除权益记录'
    );
    tdAssert(
        (int) Db::table('audit_log')
            ->where('action', 'entitlement.revoke')
            ->where('object_type', 'entitlement')
            ->where('object_id', (string) $entActive['entitlement_id'])
            ->count() === 1,
        '确认下架写 entitlement.revoke 审计（仅 active 权益）'
    );
    tdAssert(
        (int) Db::table('audit_log')
            ->where('action', 'resource.takedown')
            ->where('object_type', 'resource')
            ->where('object_id', (string) $resourceId)
            ->count() === 1,
        'confirmTakedown 写审计 resource.takedown'
    );

    // 5. 状态机与不可逆校验
    tdExpectBiz(
        fn () => $resourceService->confirmTakedown($resourceId, ['reason' => '重复确认', 'confirm' => true], $superCtx),
        409,
        40902,
        '非 takedown_pending 状态确认下架 409/40902'
    );
    tdExpectBiz(
        fn () => $resourceService->startTakedown($resourceId, ['reason' => '重复临时下架'], $superCtx),
        409,
        40902,
        '非 published 状态进入临时下架 409/40902'
    );
    tdExpectBiz(
        fn () => $publishService->publish($resourceId, ['channels' => ['h5']], $superCtx),
        409,
        40902,
        'takedown 状态禁止发布 409/40902'
    );

    // 6. 普通 offline 契约现状核对：不自动撤销权益
    $resource2 = $resourceService->create([
        'type'         => 'document',
        'title'        => "普通下架-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $superCtx);
    $resource2Id = (int) $resource2['resource_id'];
    $resourceIds[] = $resource2Id;
    $publishService->publish($resource2Id, ['channels' => ['h5']], $superCtx);
    $ent2 = $entitlementService->create([
        'user_id'     => $userIdActive,
        'resource_id' => $resource2Id,
        'reason'      => '普通下架测试授予',
        'confirm'     => true,
    ], $superCtx);
    $resourceService->offline($resource2Id, ['reason' => '普通下架'], $superCtx);
    tdAssert(
        (string) Db::table('entitlement')->where('entitlement_id', (int) $ent2['entitlement_id'])->value('status') === 'active',
        '普通 offline 按契约 0.2.1 不自动撤销权益（待 P1A-24 拍板）'
    );
} catch (Throwable $e) {
    tdAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    try {
        if ($resourceIds !== []) {
            Db::table('entitlement')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('publish_task')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_channel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_asset')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_category_rel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_tag_rel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_owner')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource')->whereIn('resource_id', $resourceIds)->delete();
        }
        if ($userIds !== []) {
            Db::table('user')->whereIn('user_id', $userIds)->delete();
        }
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "p1fix A-16 侵权下架测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
