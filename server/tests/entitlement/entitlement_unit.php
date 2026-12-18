<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_entitlement 单元/集成测试（service + 数据库）
 * 覆盖：权限映射静态核对、授予、重复授予、撤销、重复撤销、参数校验、
 *      越权（self/category/all 数据范围）、审计留痕、分页筛选、membership_unlocks_all 不变。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/entitlement/entitlement_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\middleware\AdminPermission;
use app\service\CategoryService;
use app\service\EntitlementService;
use app\service\ResourceService;
use app\support\AdminSeedData;
use think\facade\Db;

$passed = 0;
$failed = 0;

function eAssert(bool $cond, string $name, string $detail = ''): void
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

function eExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        eAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        eAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        eAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function eExpectField(callable $fn, int $http, int $code, string $field, string $name): void
{
    try {
        $fn();
        eAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? null) : null;
        $hasField = is_array($fields)
            && array_key_exists($field, $fields)
            && is_array($fields[$field])
            && $fields[$field] !== [];
        eAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasField,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        eAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function eContext(int $adminId, string $scope = 'all', array $categoryIds = [], array $permissions = []): array
{
    return [
        'admin'           => [
            'admin_id'     => $adminId,
            'data_scope'   => $scope,
            'category_ids' => $categoryIds,
        ],
        'permissions'     => $permissions,
        'active_role_ids' => [],
        'data_scope'      => $scope,
        'category_ids'    => $categoryIds,
    ];
}

$suffix = bin2hex(random_bytes(4));
$resourceIds = [];
$categoryIds = [];
$userIds = [];
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$otherActorId = $actorId + 900000 + random_int(1, 9999);

$allPermissions = AdminSeedData::permissionCodes();
$superCtx = eContext($actorId, 'all', [], $allPermissions);
$selfOtherCtx = eContext($otherActorId, 'self', [], ['entitlement.manage']);
$selfOwnerCtx = eContext($actorId, 'self', [], ['entitlement.manage']);

try {
    $entitlementService = new EntitlementService();
    $resourceService = new ResourceService();
    $categoryService = new CategoryService();

    // 0. 静态核对：权限映射、路由与表前提
    $ref = new ReflectionClass(AdminPermission::class);
    $permConst = $ref->getReflectionConstant('ROUTE_PERMISSIONS');
    $routePermissions = $permConst === false ? [] : $permConst->getValue();
    $permMap = [];
    foreach ($routePermissions as [$method, $pattern, $permCode]) {
        $permMap[$method . ' ' . $pattern] = $permCode;
    }
    eAssert(
        ($permMap['GET #^adminapi/entitlements$#'] ?? '') === 'entitlement.manage',
        '权限映射：GET /entitlements → entitlement.manage'
    );
    eAssert(
        ($permMap['POST #^adminapi/entitlements$#'] ?? '') === 'entitlement.manage',
        '权限映射：POST /entitlements → entitlement.manage'
    );
    eAssert(
        ($permMap['POST #^adminapi/entitlements/\d+/revoke$#'] ?? '') === 'entitlement.manage',
        '权限映射：POST /entitlements/{id}/revoke → entitlement.manage'
    );
    $routeSource = (string) file_get_contents(dirname(__DIR__, 2) . '/route/app.php');
    eAssert(
        str_contains($routeSource, "Route::get('entitlements'")
        && str_contains($routeSource, "Route::post('entitlements'")
        && str_contains($routeSource, "Route::post('entitlements/<entitlement_id>/revoke'"),
        '路由文件注册 entitlements 列表/授予/撤销'
    );

    $tables = array_map(
        fn ($row) => (string) array_values($row)[0],
        Db::query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')
    );
    $missing = array_diff(['entitlement', 'user', 'resource', 'resource_owner', 'resource_category_rel', 'audit_log', 'setting'], $tables);
    eAssert($missing === [], '权益相关数据表已迁移', 'missing=' . implode(',', $missing));

    // 准备测试用户
    $now = date('Y-m-d H:i:s');
    $userId = (int) Db::table('user')->insertGetId([
        'nickname'   => "ent-user-{$suffix}",
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $userIds[] = $userId;
    $userId2 = (int) Db::table('user')->insertGetId([
        'nickname'   => "ent-user2-{$suffix}",
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $userIds[] = $userId2;

    // 准备分类与资源（actor 归属）
    $category = $categoryService->create([
        'name'   => "权益分类-{$suffix}",
        'slug'   => "ent-cat-{$suffix}",
        'sort'   => 10,
        'status' => 'active',
    ], $actorId);
    $categoryId = (int) $category['category_id'];
    $categoryIds[] = $categoryId;

    $res1 = $resourceService->create([
        'type'         => 'document',
        'title'        => "权益资源1-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
        'category_ids' => [$categoryId],
    ], $superCtx);
    $res1Id = (int) $res1['resource_id'];
    $resourceIds[] = $res1Id;

    $res2 = $resourceService->create([
        'type'         => 'document',
        'title'        => "权益资源2-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
    ], $superCtx);
    $res2Id = (int) $res2['resource_id'];
    $resourceIds[] = $res2Id;

    // 记录 membership_unlocks_all 当前值（后续断言不被权益接口改动）
    $settingBefore = Db::table('setting')->where('key', 'membership_unlocks_all')->find();
    $settingBeforeValue = $settingBefore !== null ? (string) $settingBefore['value'] : null;
    $settingBeforeVersion = $settingBefore !== null ? (int) $settingBefore['version'] : null;

    // 1. 列表初始：按 user_id/resource_id 筛选为空
    $emptyList = $entitlementService->list(
        ['user_id' => $userId, 'resource_id' => $res1Id],
        1,
        20,
        'entitlement_id',
        'desc',
        $superCtx
    );
    eAssert(
        ($emptyList['total'] ?? -1) === 0 && ($emptyList['list'] ?? null) === []
        && ($emptyList['page'] ?? 0) === 1 && ($emptyList['page_size'] ?? 0) === 20,
        '权益列表初始为空且分页结构完整'
    );

    // 2. 授予：参数校验
    eExpectField(
        fn () => $entitlementService->create(['user_id' => $userId, 'resource_id' => $res1Id], $superCtx),
        422,
        40001,
        'confirm',
        '缺少 confirm 422/40001 字段 confirm'
    );
    eExpectField(
        fn () => $entitlementService->create(['user_id' => $userId, 'resource_id' => $res1Id, 'confirm' => false], $superCtx),
        422,
        40001,
        'confirm',
        'confirm=false 422/40001 字段 confirm'
    );
    eExpectField(
        fn () => $entitlementService->create(['resource_id' => $res1Id, 'confirm' => true], $superCtx),
        422,
        40001,
        'user_id',
        '缺少 user_id 422/40001 字段 user_id'
    );
    eExpectField(
        fn () => $entitlementService->create(['user_id' => 0, 'resource_id' => $res1Id, 'confirm' => true], $superCtx),
        422,
        40001,
        'user_id',
        '非法 user_id 422/40001 字段 user_id'
    );
    eExpectField(
        fn () => $entitlementService->create(['user_id' => 999999999, 'resource_id' => $res1Id, 'confirm' => true], $superCtx),
        422,
        40002,
        'user_id',
        '不存在 user_id 422/40002 字段 user_id'
    );
    eExpectField(
        fn () => $entitlementService->create(['user_id' => $userId, 'resource_id' => 999999999, 'confirm' => true], $superCtx),
        422,
        40002,
        'resource_id',
        '不存在 resource_id 422/40002 字段 resource_id'
    );
    eExpectField(
        fn () => $entitlementService->create([
            'user_id' => $userId, 'resource_id' => $res1Id, 'expire_at' => 'not-a-date', 'confirm' => true,
        ], $superCtx),
        422,
        40001,
        'expire_at',
        '非法 expire_at 422/40001 字段 expire_at'
    );
    eExpectField(
        fn () => $entitlementService->create([
            'user_id' => $userId, 'resource_id' => $res1Id, 'reason' => str_repeat('因', 256), 'confirm' => true,
        ], $superCtx),
        422,
        40001,
        'reason',
        'reason 超过 255 字 422/40001 字段 reason'
    );

    // 3. 授予成功：固定字段、落库、审计
    $created = $entitlementService->create([
        'user_id'     => $userId,
        'resource_id' => $res1Id,
        'reason'      => '补偿补发',
        'confirm'     => true,
    ], $superCtx);
    $entitlementId = (int) ($created['entitlement_id'] ?? 0);
    eAssert(
        $entitlementId > 0
        && ($created['user_id'] ?? 0) === $userId
        && ($created['resource_id'] ?? 0) === $res1Id
        && ($created['source_type'] ?? '') === 'admin'
        && ($created['source_id'] ?? -1) === 0
        && ($created['status'] ?? '') === 'active'
        && ($created['version'] ?? 0) === 1
        && array_key_exists('expire_at', $created) && $created['expire_at'] === null
        && is_string($created['granted_at'] ?? null) && $created['granted_at'] !== ''
        && is_string($created['updated_at'] ?? null) && $created['updated_at'] !== '',
        '授予成功：source_type=admin/source_id=0/active/version=1/expire_at=null'
    );
    $row = Db::table('entitlement')->where('entitlement_id', $entitlementId)->find();
    eAssert(
        $row !== null && (int) $row['user_id'] === $userId && (int) $row['resource_id'] === $res1Id
        && (string) $row['source_type'] === 'admin' && (int) $row['source_id'] === 0
        && (string) $row['status'] === 'active' && (int) $row['version'] === 1,
        '授予记录已落库 entitlement 表'
    );
    $grantAudit = Db::table('audit_log')
        ->where('action', 'entitlement.grant')
        ->where('object_type', 'entitlement')
        ->where('object_id', (string) $entitlementId)
        ->order('audit_id', 'desc')
        ->find();
    $grantAfter = $grantAudit !== null ? json_decode((string) $grantAudit['after_value'], true) : null;
    eAssert(
        $grantAudit !== null
        && (int) $grantAudit['actor_id'] === $actorId
        && $grantAudit['before_value'] === null
        && ($grantAfter['status'] ?? '') === 'active'
        && ($grantAfter['user_id'] ?? 0) === $userId
        && ($grantAfter['resource_id'] ?? 0) === $res1Id
        && ($grantAfter['source_type'] ?? '') === 'admin'
        && ($grantAfter['reason'] ?? '') === '补偿补发',
        '授予写审计 entitlement.grant（before=null，after 含状态与 reason）'
    );

    // 4. 重复授予：唯一键冲突 409/40901，不新增记录
    eExpectBiz(
        fn () => $entitlementService->create([
            'user_id' => $userId, 'resource_id' => $res1Id, 'confirm' => true,
        ], $superCtx),
        409,
        40901,
        '重复授予 409/40901'
    );
    eAssert(
        (int) Db::table('entitlement')->where('user_id', $userId)->where('resource_id', $res1Id)->count() === 1,
        '重复授予未新增权益记录'
    );

    // 带 expire_at 的第二条权益（用于筛选/分页）
    $expireAt = date('Y-m-d H:i:s', time() + 86400 * 7);
    $created2 = $entitlementService->create([
        'user_id'     => $userId2,
        'resource_id' => $res2Id,
        'expire_at'   => $expireAt,
        'confirm'     => true,
    ], $superCtx);
    $entitlementId2 = (int) ($created2['entitlement_id'] ?? 0);
    eAssert(
        $entitlementId2 > 0 && $created2['expire_at'] !== null
        && strtotime((string) $created2['expire_at']) === strtotime($expireAt),
        '授予可选 expire_at 正确落库并返回'
    );

    // 5. 列表分页与筛选
    $byUser = $entitlementService->list(['user_id' => $userId], 1, 20, 'entitlement_id', 'desc', $superCtx);
    eAssert(
        ($byUser['total'] ?? 0) === 1 && (int) ($byUser['list'][0]['entitlement_id'] ?? 0) === $entitlementId,
        '列表按 user_id 筛选命中'
    );
    $byResource = $entitlementService->list(['resource_id' => $res2Id], 1, 20, 'entitlement_id', 'desc', $superCtx);
    eAssert(
        ($byResource['total'] ?? 0) === 1 && (int) ($byResource['list'][0]['entitlement_id'] ?? 0) === $entitlementId2,
        '列表按 resource_id 筛选命中'
    );
    $byType = $entitlementService->list(['source_type' => 'admin'], 1, 20, 'entitlement_id', 'desc', $superCtx);
    eAssert(($byType['total'] ?? 0) >= 2, '列表按 source_type=admin 筛选命中');
    $byStatus = $entitlementService->list(['status' => 'active', 'user_id' => $userId], 1, 20, 'entitlement_id', 'desc', $superCtx);
    eAssert(($byStatus['total'] ?? 0) === 1, '列表按 status=active 筛选命中');
    $paged = $entitlementService->list(['source_type' => 'admin'], 1, 1, 'entitlement_id', 'asc', $superCtx);
    eAssert(
        ($paged['total'] ?? 0) >= 2 && count($paged['list'] ?? []) === 1
        && ($paged['page'] ?? 0) === 1 && ($paged['page_size'] ?? 0) === 1,
        '列表分页 page_size=1 生效'
    );
    eAssert(
        ($paged['list'][0]['entitlement_id'] ?? 0) <= ($byType['list'][0]['entitlement_id'] ?? PHP_INT_MAX),
        '列表排序 entitlement_id:asc 生效'
    );
    eExpectField(
        fn () => $entitlementService->list(['status' => 'invalid'], 1, 20, 'entitlement_id', 'desc', $superCtx),
        422,
        40002,
        'status',
        '列表 status 非法枚举 422/40002 字段 status'
    );
    eExpectField(
        fn () => $entitlementService->list(['source_type' => 'invalid'], 1, 20, 'entitlement_id', 'desc', $superCtx),
        422,
        40002,
        'source_type',
        '列表 source_type 非法枚举 422/40002 字段 source_type'
    );
    eExpectField(
        fn () => $entitlementService->list(['user_id' => 'abc'], 1, 20, 'entitlement_id', 'desc', $superCtx),
        422,
        40001,
        'user_id',
        '列表 user_id 非法 422/40001 字段 user_id'
    );
    eExpectBiz(
        fn () => $entitlementService->list([], 1, 20, 'bad_field', 'desc', $superCtx),
        422,
        40001,
        '列表非法排序字段 422/40001'
    );

    // 6. 数据范围：all 全量；self 仅本人资源；category 仅指定分类；越权授予/撤销 403
    $superList = $entitlementService->list(['user_id' => $userId], 1, 20, 'entitlement_id', 'desc', $superCtx);
    eAssert(($superList['total'] ?? 0) === 1, '超管 all 范围可见全部权益');
    $selfOwnerList = $entitlementService->list(['user_id' => $userId], 1, 20, 'entitlement_id', 'desc', $selfOwnerCtx);
    eAssert(($selfOwnerList['total'] ?? 0) === 1, 'self 范围（资源归属本人）可见权益');
    $selfOtherList = $entitlementService->list(['user_id' => $userId], 1, 20, 'entitlement_id', 'desc', $selfOtherCtx);
    eAssert(($selfOtherList['total'] ?? 0) === 0, 'self 范围（资源归属他人）列表不可见');
    $catAllowedCtx = eContext($otherActorId, 'category', [$categoryId], ['entitlement.manage']);
    $catAllowedList = $entitlementService->list(['user_id' => $userId], 1, 20, 'entitlement_id', 'desc', $catAllowedCtx);
    eAssert(($catAllowedList['total'] ?? 0) === 1, 'category 范围匹配分类可见权益');
    $catDeniedCtx = eContext($otherActorId, 'category', [$categoryId + 900000], ['entitlement.manage']);
    $catDeniedList = $entitlementService->list(['user_id' => $userId], 1, 20, 'entitlement_id', 'desc', $catDeniedCtx);
    eAssert(($catDeniedList['total'] ?? 0) === 0, 'category 范围不匹配分类不可见权益');

    eExpectBiz(
        fn () => $entitlementService->create([
            'user_id' => $userId2, 'resource_id' => $res1Id, 'confirm' => true,
        ], $selfOtherCtx),
        403,
        40301,
        '越权：self 范围他人资源授予 403/40301'
    );
    eExpectBiz(
        fn () => $entitlementService->revoke($entitlementId, ['confirm' => true], $selfOtherCtx),
        403,
        40301,
        '越权：self 范围他人资源撤销 403/40301'
    );
    eExpectBiz(
        fn () => $entitlementService->create([
            'user_id' => $userId2, 'resource_id' => $res2Id, 'confirm' => true,
        ], $catDeniedCtx),
        403,
        40301,
        '越权：category 范围外资源授予 403/40301'
    );

    // 7. 撤销：参数校验与 404
    eExpectField(
        fn () => $entitlementService->revoke($entitlementId, [], $superCtx),
        422,
        40001,
        'confirm',
        '撤销缺少 confirm 422/40001 字段 confirm'
    );
    eExpectField(
        fn () => $entitlementService->revoke($entitlementId, ['confirm' => true, 'reason' => str_repeat('因', 256)], $superCtx),
        422,
        40001,
        'reason',
        '撤销 reason 超过 255 字 422/40001 字段 reason'
    );
    eExpectBiz(
        fn () => $entitlementService->revoke(999999999, ['confirm' => true], $superCtx),
        404,
        40401,
        '撤销不存在权益 404/40401'
    );

    // 8. 撤销成功：active → revoked，保留记录，version+1，写审计
    $revoked = $entitlementService->revoke($entitlementId, [
        'reason'  => '退款/人工撤销',
        'confirm' => true,
    ], $superCtx);
    eAssert(
        ($revoked['entitlement_id'] ?? 0) === $entitlementId
        && ($revoked['status'] ?? '') === 'revoked'
        && ($revoked['version'] ?? 0) === 2,
        '撤销成功：status=revoked、version=2'
    );
    $revokedRow = Db::table('entitlement')->where('entitlement_id', $entitlementId)->find();
    eAssert(
        $revokedRow !== null && (string) $revokedRow['status'] === 'revoked' && (int) $revokedRow['version'] === 2,
        '撤销保留记录（不物理删除）并更新版本'
    );
    $revokeAudit = Db::table('audit_log')
        ->where('action', 'entitlement.revoke')
        ->where('object_type', 'entitlement')
        ->where('object_id', (string) $entitlementId)
        ->order('audit_id', 'desc')
        ->find();
    $revokeBefore = $revokeAudit !== null ? json_decode((string) $revokeAudit['before_value'], true) : null;
    $revokeAfter = $revokeAudit !== null ? json_decode((string) $revokeAudit['after_value'], true) : null;
    eAssert(
        $revokeAudit !== null
        && (int) $revokeAudit['actor_id'] === $actorId
        && ($revokeBefore['status'] ?? '') === 'active'
        && ($revokeAfter['status'] ?? '') === 'revoked'
        && ($revokeAfter['version'] ?? 0) === 2
        && ($revokeAfter['reason'] ?? '') === '退款/人工撤销',
        '撤销写审计 entitlement.revoke（before/after 状态变化与 reason）'
    );

    // 9. 重复撤销 409/40902；撤销后列表 status 筛选；唯一键阻止重复授予
    eExpectBiz(
        fn () => $entitlementService->revoke($entitlementId, ['confirm' => true], $superCtx),
        409,
        40902,
        '重复撤销 409/40902'
    );
    $revokedList = $entitlementService->list(['status' => 'revoked', 'user_id' => $userId], 1, 20, 'entitlement_id', 'desc', $superCtx);
    eAssert(
        ($revokedList['total'] ?? 0) === 1 && (int) ($revokedList['list'][0]['entitlement_id'] ?? 0) === $entitlementId,
        '列表按 status=revoked 筛选命中已撤销记录'
    );
    $activeList = $entitlementService->list(['status' => 'active', 'user_id' => $userId], 1, 20, 'entitlement_id', 'desc', $superCtx);
    eAssert(($activeList['total'] ?? 0) === 0, '撤销后 status=active 不再命中');
    eExpectBiz(
        fn () => $entitlementService->create([
            'user_id' => $userId, 'resource_id' => $res1Id, 'confirm' => true,
        ], $superCtx),
        409,
        40901,
        '已撤销记录仍占唯一键，重复授予 409/40901'
    );

    // 10. membership_unlocks_all 不被权益接口改动
    $settingAfter = Db::table('setting')->where('key', 'membership_unlocks_all')->find();
    $settingAfterValue = $settingAfter !== null ? (string) $settingAfter['value'] : null;
    $settingAfterVersion = $settingAfter !== null ? (int) $settingAfter['version'] : null;
    eAssert(
        $settingBeforeValue === $settingAfterValue && $settingBeforeVersion === $settingAfterVersion,
        '权益授予/撤销不改变 membership_unlocks_all 开关与版本',
        'before=' . var_export($settingBeforeValue, true) . ' after=' . var_export($settingAfterValue, true)
    );
} catch (Throwable $e) {
    eAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    try {
        if ($userIds !== []) {
            Db::table('entitlement')->whereIn('user_id', $userIds)->delete();
        }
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
        if ($categoryIds !== []) {
            Db::table('resource_category')->whereIn('category_id', $categoryIds)->delete();
        }
        if ($userIds !== []) {
            Db::table('user')->whereIn('user_id', $userIds)->delete();
        }
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "p1a_entitlement 单元测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
