<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 第二批 A（A-16）侵权下架 HTTP 路由 + 服务闭环测试（service + 数据库）
 * 覆盖：路由/权限静态映射；takedown-pending 必填 reason/ticket_no 校验、published -> takedown_pending、
 *       清通道可见性、保留 publish_task 与权益、审计 resource.takedown_pending；
 *       takedown 需 confirm=true 与 reason、takedown_pending -> takedown、同事务撤销 active 权益并保留记录、
 *       返回 revoked_entitlement_count、审计 resource.takedown（after 含 reason/ticket_no/revoked_entitlement_count）；
 *       权限 resource.takedown、状态机拒绝。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p1fix2a/a16_takedown_http.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\middleware\AdminPermission;
use app\service\EntitlementService;
use app\service\PublishService;
use app\service\ResourceService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function t2aAssert(bool $cond, string $name, string $detail = ''): void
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

function t2aExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        t2aAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        t2aAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        t2aAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function t2aExpectField(callable $fn, int $http, int $code, string $field, string $name): void
{
    try {
        $fn();
        t2aAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? null) : null;
        $hasField = is_array($fields)
            && array_key_exists($field, $fields)
            && is_array($fields[$field])
            && $fields[$field] !== [];
        t2aAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasField,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        t2aAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function t2aContext(int $adminId, array $permissions): array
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
$superCtx = t2aContext($actorId, $allPermissions);
$noTakedownCtx = t2aContext($actorId, ['resource.edit', 'resource.view', 'resource.publish']);

try {
    // 0. 静态核对：HTTP 路由、权限映射、控制器入口
    $ref = new ReflectionClass(AdminPermission::class);
    $permConst = $ref->getReflectionConstant('ROUTE_PERMISSIONS');
    $routePermissions = $permConst === false ? [] : $permConst->getValue();
    $permMap = [];
    foreach ($routePermissions as [$method, $pattern, $permCode]) {
        $permMap[$method . ' ' . $pattern] = $permCode;
    }
    t2aAssert(
        ($permMap['POST #^adminapi/resources/\d+/takedown-pending$#'] ?? '') === 'resource.takedown',
        '权限映射：POST /resources/{id}/takedown-pending → resource.takedown'
    );
    t2aAssert(
        ($permMap['POST #^adminapi/resources/\d+/takedown$#'] ?? '') === 'resource.takedown',
        '权限映射：POST /resources/{id}/takedown → resource.takedown'
    );
    $routeSource = (string) file_get_contents(dirname(__DIR__, 2) . '/route/app.php');
    t2aAssert(
        str_contains($routeSource, "resources/<resource_id>/takedown-pending")
        && str_contains($routeSource, "resources/<resource_id>/takedown'"),
        '路由文件注册 takedown-pending / takedown'
    );
    $controllerSource = (string) file_get_contents(dirname(__DIR__, 2) . '/app/admin/controller/Resource.php');
    t2aAssert(
        str_contains($controllerSource, 'function takedownPending')
        && str_contains($controllerSource, 'function takedown('),
        'Resource 控制器存在 takedownPending / takedown 方法'
    );

    $resourceService = new ResourceService(linkWhitelist: new LinkWhitelist(['example.com']));
    $publishService = new PublishService(linkWhitelist: new LinkWhitelist(['example.com']));
    $entitlementService = new EntitlementService();

    $now = date('Y-m-d H:i:s');
    $userIdActive = (int) Db::table('user')->insertGetId([
        'nickname'   => "td2-active-{$suffix}",
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $userIds[] = $userIdActive;
    $userIdExpired = (int) Db::table('user')->insertGetId([
        'nickname'   => "td2-expired-{$suffix}",
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $userIds[] = $userIdExpired;

    // 准备已发布资源 1（含 active + expired 权益）
    $resource1 = $resourceService->create([
        'type'         => 'document',
        'title'        => "侵权下架A-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
    ], $superCtx);
    $r1Id = (int) $resource1['resource_id'];
    $resourceIds[] = $r1Id;
    $publishService->publish($r1Id, ['channels' => ['h5']], $superCtx);

    $entActive = $entitlementService->create([
        'user_id'     => $userIdActive,
        'resource_id' => $r1Id,
        'reason'      => '测试授予',
        'confirm'     => true,
    ], $superCtx);
    $entExpired = $entitlementService->create([
        'user_id'     => $userIdExpired,
        'resource_id' => $r1Id,
        'reason'      => '测试授予-过期',
        'confirm'     => true,
    ], $superCtx);
    Db::table('entitlement')->where('entitlement_id', (int) $entExpired['entitlement_id'])->update([
        'status'     => 'expired',
        'updated_at' => $now,
    ]);

    // 准备已发布资源 2（校验错误路径）
    $resource2 = $resourceService->create([
        'type'         => 'document',
        'title'        => "侵权下架B-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $superCtx);
    $r2Id = (int) $resource2['resource_id'];
    $resourceIds[] = $r2Id;
    $publishService->publish($r2Id, ['channels' => ['h5']], $superCtx);

    $publishTaskBefore = Db::table('publish_task')->where('resource_id', $r1Id)->order('task_id', 'asc')->select()->toArray();

    // 1. 权限校验：缺少 resource.takedown 拒绝
    t2aExpectBiz(
        fn () => $resourceService->startTakedown($r1Id, ['reason' => '侵权投诉'], $noTakedownCtx),
        403,
        40301,
        'startTakedown 缺少 resource.takedown 权限 403/40301'
    );
    t2aAssert(
        (string) Db::table('resource')->where('resource_id', $r1Id)->value('status') === 'published',
        '无权限时资源状态不变'
    );

    // 2. 参数校验：reason 必填、ticket_no 长度
    t2aExpectField(
        fn () => $resourceService->startTakedown($r2Id, [], $superCtx),
        422,
        40001,
        'reason',
        'takedown-pending 缺 reason 返回 422/40001 data.fields.reason'
    );
    t2aExpectField(
        fn () => $resourceService->startTakedown($r2Id, ['reason' => '投诉', 'ticket_no' => str_repeat('a', 65)], $superCtx),
        422,
        40001,
        'ticket_no',
        'takedown-pending ticket_no 超 64 字符返回 422 data.fields.ticket_no'
    );

    // 3. 资源 2：临时下架成功 -> 确认下架参数校验 -> 确认下架（无权益）
    $pending2 = $resourceService->startTakedown($r2Id, [
        'reason'    => '资源2投诉待确认',
        'ticket_no' => 'TK-2A-0001',
    ], $superCtx);
    t2aAssert($pending2['status'] === 'takedown_pending', '资源2 startTakedown 后状态 takedown_pending');
    t2aAssert(($pending2['extra']['channels'] ?? null) === [], '临时下架清空 resource.extra.channels');

    t2aExpectField(
        fn () => $resourceService->confirmTakedown($r2Id, ['reason' => '确认下架'], $superCtx),
        422,
        40001,
        'confirm',
        'takedown 缺 confirm 返回 422/40001 data.fields.confirm'
    );
    t2aExpectField(
        fn () => $resourceService->confirmTakedown($r2Id, ['reason' => '确认下架', 'confirm' => false], $superCtx),
        422,
        40001,
        'confirm',
        'takedown confirm=false 返回 422/40001 data.fields.confirm'
    );
    t2aExpectField(
        fn () => $resourceService->confirmTakedown($r2Id, ['confirm' => true], $superCtx),
        422,
        40001,
        'reason',
        'takedown 缺 reason 返回 422/40001 data.fields.reason'
    );

    $taken2 = $resourceService->confirmTakedown($r2Id, [
        'reason'    => '资源2确认下架',
        'ticket_no' => 'TK-2A-0002',
        'confirm'   => true,
    ], $superCtx);
    t2aAssert(
        is_array($taken2) && ($taken2['resource']['status'] ?? '') === 'takedown'
        && ($taken2['revoked_entitlement_count'] ?? null) === 0,
        '资源2 确认下架返回 {resource, revoked_entitlement_count=0}'
    );

    // 4. 资源 1：临时下架，通道隐藏、publish_task 保留、权益暂不撤销、审计 action
    $pending = $resourceService->startTakedown($r1Id, [
        'reason'    => '侵权投诉待确认',
        'ticket_no' => 'TK-2A-1001',
    ], $superCtx);
    t2aAssert($pending['status'] === 'takedown_pending', '资源1 startTakedown 后状态 takedown_pending');
    t2aAssert(($pending['extra']['channels'] ?? null) === [], '资源1 临时下架清空 extra.channels');
    t2aAssert(
        (int) Db::table('resource_channel')->where('resource_id', $r1Id)->where('is_visible', 1)->count() === 0,
        '资源1 临时下架将 resource_channel.is_visible 置 0'
    );
    t2aAssert(
        (string) Db::table('entitlement')->where('entitlement_id', (int) $entActive['entitlement_id'])->value('status') === 'active',
        '临时下架阶段 active 权益保留'
    );
    $publishTaskAfterPending = Db::table('publish_task')->where('resource_id', $r1Id)->order('task_id', 'asc')->select()->toArray();
    t2aAssert(
        count($publishTaskAfterPending) === count($publishTaskBefore)
        && ($publishTaskAfterPending[0]['status'] ?? '') === ($publishTaskBefore[0]['status'] ?? ''),
        '临时下架不修改既有 publish_task'
    );
    $pendingAudit = Db::table('audit_log')
        ->where('action', 'resource.takedown_pending')
        ->where('object_type', 'resource')
        ->where('object_id', (string) $r1Id)
        ->order('audit_id', 'desc')
        ->find();
    $pendingAfter = $pendingAudit !== null ? json_decode((string) $pendingAudit['after_value'], true) : null;
    t2aAssert(
        is_array($pendingAfter)
        && ($pendingAfter['reason'] ?? '') === '侵权投诉待确认'
        && ($pendingAfter['ticket_no'] ?? '') === 'TK-2A-1001',
        '临时下架写审计 resource.takedown_pending，after 含 reason/ticket_no'
    );
    t2aAssert(
        (int) Db::table('audit_log')
            ->where('action', 'resource.takedown')
            ->where('object_type', 'resource')
            ->where('object_id', (string) $r1Id)
            ->count() === 0,
        '临时下架阶段不写 resource.takedown 审计'
    );

    // 5. 临时下架期间禁止发布
    t2aExpectBiz(
        fn () => $publishService->publish($r1Id, ['channels' => ['h5']], $superCtx),
        409,
        40902,
        'takedown_pending 状态禁止发布 409/40902'
    );

    // 6. 确认下架：takedown_pending -> takedown，同事务撤销 active 权益
    $taken = $resourceService->confirmTakedown($r1Id, [
        'reason'    => '侵权成立',
        'ticket_no' => 'TK-2A-1002',
        'confirm'   => true,
    ], $superCtx);
    t2aAssert(
        is_array($taken)
        && ($taken['resource']['status'] ?? '') === 'takedown'
        && ($taken['revoked_entitlement_count'] ?? null) === 1,
        '资源1 确认下架返回 {resource(status=takedown), revoked_entitlement_count=1}'
    );
    t2aAssert(
        ($taken['resource']['extra']['channels'] ?? null) === [],
        '确认下架响应清空 extra.channels'
    );
    $activeRow = Db::table('entitlement')->where('entitlement_id', (int) $entActive['entitlement_id'])->find();
    t2aAssert(
        $activeRow !== null && (string) $activeRow['status'] === 'revoked'
        && (int) $activeRow['version'] === (int) $entActive['version'] + 1,
        '确认下架后 active 权益置 revoked 且 version+1（记录保留）'
    );
    $expiredRow = Db::table('entitlement')->where('entitlement_id', (int) $entExpired['entitlement_id'])->find();
    t2aAssert(
        $expiredRow !== null && (string) $expiredRow['status'] === 'expired'
        && (int) $expiredRow['version'] === (int) $entExpired['version'],
        '确认下架不改动已 expired 权益'
    );
    t2aAssert(
        (int) Db::table('entitlement')->where('resource_id', $r1Id)->count() === 2,
        '确认下架不物理删除权益记录'
    );
    t2aAssert(
        (int) Db::table('resource_channel')->where('resource_id', $r1Id)->where('is_visible', 1)->count() === 0,
        '确认下架保持 resource_channel.is_visible=0'
    );
    $publishTaskAfterConfirm = Db::table('publish_task')->where('resource_id', $r1Id)->order('task_id', 'asc')->select()->toArray();
    t2aAssert(
        count($publishTaskAfterConfirm) === count($publishTaskBefore)
        && ($publishTaskAfterConfirm[0]['status'] ?? '') === ($publishTaskBefore[0]['status'] ?? ''),
        '确认下架不修改既有 publish_task'
    );
    $confirmAudit = Db::table('audit_log')
        ->where('action', 'resource.takedown')
        ->where('object_type', 'resource')
        ->where('object_id', (string) $r1Id)
        ->order('audit_id', 'desc')
        ->find();
    $confirmAfter = $confirmAudit !== null ? json_decode((string) $confirmAudit['after_value'], true) : null;
    t2aAssert(
        is_array($confirmAfter)
        && ($confirmAfter['reason'] ?? '') === '侵权成立'
        && ($confirmAfter['ticket_no'] ?? '') === 'TK-2A-1002'
        && ($confirmAfter['revoked_entitlement_count'] ?? null) === 1,
        '确认下架写审计 resource.takedown，after 含 reason/ticket_no/revoked_entitlement_count'
    );
    t2aAssert(
        (int) Db::table('audit_log')
            ->where('action', 'entitlement.revoke')
            ->where('object_type', 'entitlement')
            ->where('object_id', (string) $entActive['entitlement_id'])
            ->count() === 1,
        '确认下架写 entitlement.revoke 审计（仅 active 权益）'
    );

    // 7. 状态机与不可逆校验
    t2aExpectBiz(
        fn () => $resourceService->confirmTakedown($r1Id, ['reason' => '重复确认', 'confirm' => true], $superCtx),
        409,
        40902,
        '非 takedown_pending 状态确认下架 409/40902'
    );
    t2aExpectBiz(
        fn () => $resourceService->startTakedown($r1Id, ['reason' => '重复临时下架'], $superCtx),
        409,
        40902,
        '非 published 状态进入临时下架 409/40902'
    );
    t2aExpectBiz(
        fn () => $publishService->publish($r1Id, ['channels' => ['h5']], $superCtx),
        409,
        40902,
        'takedown 状态禁止发布 409/40902'
    );
} catch (Throwable $e) {
    t2aAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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

echo PHP_EOL . "p1fix2a A-16 侵权下架 HTTP 测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
