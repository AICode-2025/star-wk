<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_review 单元/集成测试（service + 数据库）
 * 覆盖：提交审核/重复提交、通过/驳回、非法状态、越权数据范围、审计留痕、
 *      comment 长度与枚举/checklist 字段校验、status=pending_review 列表过滤、发布前置状态（1A 口径）。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/review/review_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\middleware\AdminPermission;
use app\service\PublishService;
use app\service\ResourceService;
use app\support\AdminSeedData;
use think\facade\Db;

$passed = 0;
$failed = 0;

function vAssert(bool $cond, string $name, string $detail = ''): void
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

function vExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        vAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        vAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        vAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function vExpectField(callable $fn, int $http, int $code, string $field, string $name): void
{
    try {
        $fn();
        vAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? null) : null;
        $hasField = is_array($fields)
            && array_key_exists($field, $fields)
            && is_array($fields[$field])
            && $fields[$field] !== [];
        vAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasField,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        vAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$resourceIds = [];
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$otherActorId = $actorId + 900000 + random_int(1, 9999);

function makeReviewContext(int $adminId, string $scope = 'all', array $permissions = []): array
{
    return [
        'admin'           => [
            'admin_id'    => $adminId,
            'data_scope'  => $scope,
        ],
        'permissions'     => $permissions,
        'active_role_ids' => [],
        'data_scope'      => $scope,
        'category_ids'    => [],
    ];
}

$allPermissions = AdminSeedData::permissionCodes();
$superCtx = makeReviewContext($actorId, 'all', $allPermissions);
$selfOwnerCtx = makeReviewContext($actorId, 'self', ['resource.view', 'resource.edit', 'resource.review']);
$selfOtherCtx = makeReviewContext($otherActorId, 'self', ['resource.view', 'resource.edit', 'resource.review']);

try {
    $resourceService = new ResourceService();
    $publishService = new PublishService();

    // 0. 权限映射静态核对（AdminPermission 路由权限表）
    $ref = new ReflectionClass(AdminPermission::class);
    $permConst = $ref->getReflectionConstant('ROUTE_PERMISSIONS');
    $routePermissions = $permConst === false ? [] : $permConst->getValue();
    $permMap = [];
    foreach ($routePermissions as [$method, $pattern, $permCode]) {
        $permMap[$method . ' ' . $pattern] = $permCode;
    }
    vAssert(
        ($permMap['POST #^adminapi/resources/\d+/submit-review$#'] ?? '') === 'resource.edit',
        '权限映射：submit-review → resource.edit'
    );
    vAssert(
        ($permMap['POST #^adminapi/resources/\d+/review$#'] ?? '') === 'resource.review',
        '权限映射：review → resource.review'
    );

    // 1. 创建测试资源（draft）
    $res1 = $resourceService->create([
        'type'         => 'document',
        'title'        => "审核流转-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $superCtx);
    $res1Id = (int) $res1['resource_id'];
    $resourceIds[] = $res1Id;
    vAssert($res1['status'] === 'draft', '创建资源初始状态 draft');

    $res2 = $resourceService->create([
        'type'         => 'document',
        'title'        => "审核驳回-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $superCtx);
    $res2Id = (int) $res2['resource_id'];
    $resourceIds[] = $res2Id;

    $beforeList = $resourceService->list(
        ['keyword' => $suffix, 'status' => 'pending_review'],
        1,
        20,
        'resource_id',
        'asc',
        $superCtx
    );
    vAssert(($beforeList['total'] ?? 0) === 0, '待审核列表初始不含 draft 资源');

    // 2. 提交审核：draft → pending_review + 审计
    $submitted = $resourceService->submitReview($res1Id, $selfOwnerCtx);
    vAssert($submitted['status'] === 'pending_review', '提交审核后状态 pending_review');
    $submitAudit = Db::table('audit_log')
        ->where('action', 'resource.submit_review')
        ->where('object_type', 'resource')
        ->where('object_id', (string) $res1Id)
        ->order('audit_id', 'desc')
        ->find();
    $submitBefore = $submitAudit !== null ? json_decode((string) $submitAudit['before_value'], true) : null;
    $submitAfter = $submitAudit !== null ? json_decode((string) $submitAudit['after_value'], true) : null;
    vAssert(
        $submitAudit !== null && (int) $submitAudit['actor_id'] === $actorId
        && ($submitAfter['status'] ?? '') === 'pending_review'
        && ($submitBefore['status'] ?? '') === 'draft',
        '提交审核写审计 resource.submit_review（前后状态）'
    );

    vExpectBiz(
        fn () => $resourceService->submitReview($res1Id, $superCtx),
        409,
        40902,
        '重复提交审核 409/40902'
    );
    vExpectBiz(
        fn () => $resourceService->submitReview(999999999, $superCtx),
        404,
        40401,
        '提交不存在资源 404/40401'
    );

    $pendingList = $resourceService->list(
        ['keyword' => $suffix, 'status' => 'pending_review'],
        1,
        20,
        'resource_id',
        'asc',
        $superCtx
    );
    vAssert(
        ($pendingList['total'] ?? 0) === 1 && (int) ($pendingList['list'][0]['resource_id'] ?? 0) === $res1Id,
        '资源列表 status=pending_review 过滤命中已提交资源'
    );

    // 3. 审核请求体校验：decision 必填/枚举、comment 长度、checklist 类型（422 data.fields）
    vExpectField(
        fn () => $resourceService->review($res1Id, [], $superCtx),
        422,
        40001,
        'decision',
        '缺少 decision 422/40001 字段 decision'
    );
    vExpectField(
        fn () => $resourceService->review($res1Id, ['decision' => 'maybe'], $superCtx),
        422,
        40002,
        'decision',
        '非法 decision 枚举 422/40002 字段 decision'
    );
    vExpectField(
        fn () => $resourceService->review($res1Id, ['decision' => 'approved', 'comment' => ['x']], $superCtx),
        422,
        40001,
        'comment',
        'comment 非字符串 422/40001 字段 comment'
    );
    vExpectField(
        fn () => $resourceService->review(
            $res1Id,
            ['decision' => 'approved', 'comment' => str_repeat('审', 1001)],
            $superCtx
        ),
        422,
        40001,
        'comment',
        'comment 超过 1000 字 422/40001 字段 comment'
    );
    vExpectField(
        fn () => $resourceService->review($res1Id, ['decision' => 'approved', 'checklist' => 'bad'], $superCtx),
        422,
        40001,
        'checklist',
        'checklist 非对象 422/40001 字段 checklist'
    );
    vExpectField(
        fn () => $resourceService->review($res1Id, ['decision' => 'approved', 'checklist' => [1, 2]], $superCtx),
        422,
        40001,
        'checklist',
        'checklist 为数组列表 422/40001 字段 checklist'
    );
    vAssert(
        (string) Db::table('resource')->where('resource_id', $res1Id)->value('status') === 'pending_review',
        '校验失败不改变资源状态'
    );

    // 4. 越权：self 数据范围他人不可提交/审核
    vExpectBiz(
        fn () => $resourceService->submitReview($res2Id, $selfOtherCtx),
        403,
        40301,
        'self 范围他人提交审核 403/40301'
    );
    vExpectBiz(
        fn () => $resourceService->review($res1Id, ['decision' => 'approved'], $selfOtherCtx),
        403,
        40301,
        'self 范围他人审核 403/40301'
    );

    // 5. 审核通过：状态保持 pending_review，审核结论写入审计
    $approved = $resourceService->review($res1Id, [
        'decision'  => 'approved',
        'comment'   => '审核通过',
        'checklist' => ['title_ok' => true, 'license_ok' => true],
    ], $superCtx);
    vAssert($approved['status'] === 'pending_review', '审核通过后状态保持 pending_review');
    $reviewAudit = Db::table('audit_log')
        ->where('action', 'resource.review')
        ->where('object_type', 'resource')
        ->where('object_id', (string) $res1Id)
        ->order('audit_id', 'desc')
        ->find();
    $reviewBefore = $reviewAudit !== null ? json_decode((string) $reviewAudit['before_value'], true) : null;
    $reviewAfter = $reviewAudit !== null ? json_decode((string) $reviewAudit['after_value'], true) : null;
    vAssert(
        $reviewAudit !== null && (int) $reviewAudit['actor_id'] === $actorId
        && ($reviewAfter['decision'] ?? '') === 'approved'
        && ($reviewAfter['comment'] ?? '') === '审核通过'
        && (($reviewAfter['checklist']['title_ok'] ?? false) === true)
        && ($reviewAfter['status'] ?? '') === 'pending_review'
        && ($reviewBefore['status'] ?? '') === 'pending_review',
        '审核通过写审计 resource.review（decision/comment/checklist）'
    );

    // 6. 发布前置状态按契约（1A 不强制审核通过，pending_review 可发布）
    $published = $publishService->publish($res1Id, ['channels' => ['h5']], $superCtx);
    vAssert(
        ($published['resource']['status'] ?? '') === 'published' && count($published['tasks'] ?? []) === 1,
        'pending_review 资源可发布（1A 不强制审核通过）'
    );
    vExpectBiz(
        fn () => $resourceService->submitReview($res1Id, $superCtx),
        409,
        40902,
        'published 状态提交审核 409/40902'
    );

    // 7. 审核驳回：回退 draft，comment 1000 字边界允许
    $resourceService->submitReview($res2Id, $superCtx);
    $comment1000 = str_repeat('审', 1000);
    $rejected = $resourceService->review($res2Id, [
        'decision'  => 'rejected',
        'comment'   => $comment1000,
        'checklist' => ['missing_license' => true],
    ], $superCtx);
    vAssert($rejected['status'] === 'draft', '审核驳回后回退 draft');
    $rejectAudit = Db::table('audit_log')
        ->where('action', 'resource.review')
        ->where('object_type', 'resource')
        ->where('object_id', (string) $res2Id)
        ->order('audit_id', 'desc')
        ->find();
    $rejectBefore = $rejectAudit !== null ? json_decode((string) $rejectAudit['before_value'], true) : null;
    $rejectAfter = $rejectAudit !== null ? json_decode((string) $rejectAudit['after_value'], true) : null;
    vAssert(
        $rejectAudit !== null
        && ($rejectAfter['decision'] ?? '') === 'rejected'
        && mb_strlen((string) ($rejectAfter['comment'] ?? '')) === 1000
        && ($rejectAfter['status'] ?? '') === 'draft'
        && ($rejectBefore['status'] ?? '') === 'pending_review',
        '审核驳回写审计 resource.review 且 comment 1000 字可接受'
    );

    $afterRejectList = $resourceService->list(
        ['keyword' => $suffix, 'status' => 'pending_review'],
        1,
        20,
        'resource_id',
        'asc',
        $superCtx
    );
    vAssert(($afterRejectList['total'] ?? 0) === 0, '驳回后列表 status=pending_review 不再命中');

    vExpectBiz(
        fn () => $resourceService->review($res2Id, ['decision' => 'approved'], $superCtx),
        409,
        40902,
        'draft 状态审核 409/40902'
    );
    vExpectBiz(
        fn () => $resourceService->review(999999999, ['decision' => 'approved'], $superCtx),
        404,
        40401,
        '审核不存在资源 404/40401'
    );

    // 8. 驳回后可复提；0.2.1 草案未强制驳回 comment 必填
    $resubmitted = $resourceService->submitReview($res2Id, $superCtx);
    vAssert($resubmitted['status'] === 'pending_review', '驳回资源可重新提交审核');
    $rejectedNoComment = $resourceService->review($res2Id, ['decision' => 'rejected'], $superCtx);
    vAssert($rejectedNoComment['status'] === 'draft', '驳回未传 comment 按 0.2.1 草案允许');
    $draftPublish = $publishService->publish($res2Id, ['channels' => ['h5']], $superCtx);
    vAssert(
        ($draftPublish['resource']['status'] ?? '') === 'published',
        'draft 资源可发布（1A 前置状态按契约）'
    );
} catch (Throwable $e) {
    vAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    try {
        if ($resourceIds !== []) {
            Db::table('publish_task')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_channel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_asset')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_category_rel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_tag_rel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_owner')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource')->whereIn('resource_id', $resourceIds)->delete();
        }
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "p1a_review 单元测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
