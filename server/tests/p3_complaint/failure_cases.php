<?php
declare(strict_types=1);

/**
 * 阶段 3 · p3_complaint 失败用例与主流程测试（版权投诉工单）。
 * 覆盖：未登录/越权、非法状态流转、二次确认、重复投诉、超长/恶意内容、证据 URL 校验、
 *       C 端公开匿名边界、IP 限流作用域、SLA 48 小时、联系方式脱敏与审计不写明文、
 *       临时下架不撤销权益、确认下架撤销 active 权益并保留记录、申诉恢复原通道快照与审计。
 * 前置：cd server && php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p3_complaint/failure_cases.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\middleware\AdminPermission;
use app\service\RateLimitService;
use app\service\RbacService;
use app\service\TakedownService;
use app\support\AdminContext;
use app\support\AdminSeedData;
use think\facade\Db;

$passed = 0;
$failed = 0;

function p3cAssert(bool $cond, string $name, string $detail = ''): void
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

function p3cExpectBusiness(callable $fn, int $http, int $code, string $name, string $field = ''): void
{
    try {
        $fn();
        p3cAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) && isset($data['fields']) && is_array($data['fields']) ? $data['fields'] : [];
        $ok = $e->getHttpStatus() === $http && $e->getBizCode() === $code;
        if ($field !== '') {
            $ok = $ok && array_key_exists($field, $fields);
        }
        p3cAssert(
            $ok,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, field={$field}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        p3cAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$adminId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($adminId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$ctx = [
    'admin'       => ['admin_id' => $adminId, 'permissions' => ['resource.takedown']],
    'permissions' => ['resource.takedown'],
    'data_scope'  => 'all',
];
$noPermCtx = [
    'admin'       => ['admin_id' => $adminId, 'permissions' => ['resource.view']],
    'permissions' => ['resource.view'],
    'data_scope'  => 'all',
];
$now = date('Y-m-d H:i:s');
$svc = new TakedownService();

$makeResource = function (string $status = 'published', array $channels = ['h5', 'mp-weixin']) use ($suffix, $now): int {
    return (int) Db::table('resource')->insertGetId([
        'type'              => 'document',
        'extra'             => json_encode(['channels' => $channels], JSON_UNESCAPED_UNICODE),
        'format'            => 'pdf',
        'title'             => 'p3_complaint_resource_' . $suffix . '_' . bin2hex(random_bytes(2)),
        'subtitle'          => '',
        'summary'           => '',
        'size_bytes'        => 0,
        'storage_kind'      => 'hosted',
        'storage_key'       => '',
        'storage_provider'  => 'local',
        'bucket'            => '',
        'region'            => '',
        'checksum_sha256'   => '',
        'preview_key'       => '',
        'metadata'          => null,
        'license_type'      => 'original',
        'license_status'    => 'valid',
        'license_expire_at' => null,
        'source_type'       => 'admin',
        'source_ref'        => '',
        'version'           => 1,
        'version_of'        => null,
        'is_paid'           => 1,
        'price'             => '10.00',
        'access_mode'       => 'single_purchase',
        'status'            => $status,
        'created_at'        => $now,
        'updated_at'        => $now,
    ]);
};

$addChannels = function (int $resourceId, array $channels) use ($now): void {
    foreach ($channels as $channel) {
        Db::table('resource_channel')->insert([
            'resource_id' => $resourceId,
            'channel'     => $channel,
            'platform'    => $channel,
            'is_visible'  => 1,
            'sort'        => 0,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }
};

$makeUser = function () use ($suffix, $now): int {
    return (int) Db::table('user')->insertGetId([
        'nickname'   => 'p3c_buyer_' . $suffix,
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
};

$validComplaint = fn (int $resourceId, string $contact = 'copyright@example.com') => [
    'resource_id'         => $resourceId,
    'complainant_name'    => '权利人甲公司',
    'complainant_contact' => $contact,
    'claim_type'          => 'copyright',
    'reason'              => '该资源未经授权转载我方享有著作权的作品',
    'evidence_urls'       => ['https://example.com/evidence/1.pdf'],
];

// 0. 权限种子与路由权限映射（越权来源）
$ref = new ReflectionClass(AdminPermission::class);
$permConst = $ref->getReflectionConstant('ROUTE_PERMISSIONS');
$routePermissions = $permConst === false ? [] : $permConst->getValue();
$permMap = [];
foreach ($routePermissions as [$method, $pattern, $permCode]) {
    $permMap[$method . ' ' . $pattern] = $permCode;
}
foreach ([
    'GET #^adminapi/takedown-requests$#',
    'POST #^adminapi/takedown-requests$#',
    'GET #^adminapi/takedown-requests/\d+$#',
    'POST #^adminapi/takedown-requests/\d+/temp-takedown$#',
    'POST #^adminapi/takedown-requests/\d+/confirm-takedown$#',
    'POST #^adminapi/takedown-requests/\d+/reject$#',
    'POST #^adminapi/takedown-requests/\d+/restore$#',
] as $key) {
    p3cAssert(($permMap[$key] ?? '') === 'resource.takedown', '权限映射：' . $key . ' 要求 resource.takedown');
}
p3cAssert(in_array('resource.takedown', AdminSeedData::permissionCodes(), true), '权限种子包含 resource.takedown');
$rbac = new RbacService();
p3cAssert($rbac->hasPermission($noPermCtx, 'resource.takedown') === false, '越权：缺少 resource.takedown 判定无权限（403/40301）');
p3cExpectBusiness(fn () => AdminContext::get(), 401, 40101, '未登录访问管理端投诉接口被拒绝（401/40101）');

try {
    // 准备资源 1/2/3/4/5
    $r1 = $makeResource();
    $addChannels($r1, ['h5', 'mp-weixin']);
    $r2 = $makeResource('published', ['h5', 'mp-weixin']);
    $addChannels($r2, ['h5', 'mp-weixin']);
    $r3 = $makeResource();
    $r4 = $makeResource();
    $r5 = $makeResource();
    $rDraft = $makeResource('draft');

    // 1. C 端公开提交：匿名（userId=0）成功、SLA 48 小时、响应不含内部字段
    $contactRaw = 'copyright_' . $suffix . '@example.com';
    $public = $svc->createFromPublic($validComplaint($r1, $contactRaw), 0, '203.0.113.10');
    p3cAssert(
        array_keys($public) === ['complaint_no', 'status', 'sla_deadline_at', 'submitted_at'],
        'C 端匿名可提交（公开入口，未登录不拦截），响应仅返回工单号/状态/SLA/提交时间'
    );
    p3cAssert(($public['status'] ?? '') === 'pending' && strlen((string) $public['complaint_no']) >= 12, 'C 端创建工单 status=pending 且 complaint_no 不透明');
    $req1Row = Db::table('takedown_request')->where('complaint_no', $public['complaint_no'])->find();
    $slaDiff = strtotime((string) $public['sla_deadline_at']) - strtotime((string) $req1Row['created_at']);
    p3cAssert($slaDiff === 48 * 3600, 'SLA 截止时间 = 提交时间 + 48 小时（SLA 48 小时）', "diff={$slaDiff}");
    p3cAssert((int) $req1Row['user_id'] === 0 && (string) $req1Row['source'] === 'c_end', '匿名提交记录 user_id=0、source=c_end');

    // 2. 重复投诉：C 端同资源同联系方式未结单幂等合并（不新增记录）
    $dup = $svc->createFromPublic($validComplaint($r1, $contactRaw), 0, '203.0.113.10');
    p3cAssert(($dup['complaint_no'] ?? '') === $public['complaint_no'], '重复投诉：C 端未结单同资源同联系方式幂等返回既有工单号（合并）');
    p3cAssert((int) Db::table('takedown_request')->where('resource_id', $r1)->where('status', 'pending')->count() === 1, '重复投诉不新增未结单工单');

    // 3. 未发布/不存在资源 404/40401
    p3cExpectBusiness(fn () => $svc->createFromPublic($validComplaint($rDraft, 'draft_' . $suffix . '@example.com'), 0, '203.0.113.11'), 404, 40401, '未发布资源投诉返回 404/40401');
    p3cExpectBusiness(fn () => $svc->createFromPublic($validComplaint(99999999, 'missing_' . $suffix . '@example.com'), 0, '203.0.113.12'), 404, 40401, '不存在资源投诉返回 404/40401');

    // 4. 字段校验：缺参/超长/恶意内容/证据 URL
    $bad = $validComplaint($r2, 'bad_' . $suffix . '@example.com');
    unset($bad['resource_id']);
    p3cExpectBusiness(fn () => $svc->createFromPublic($bad, 0, '203.0.113.13'), 422, 40001, '缺少 resource_id 被拒绝（422/40001）', 'resource_id');

    $longName = $validComplaint($r2, 'bad2_' . $suffix . '@example.com');
    $longName['complainant_name'] = str_repeat('名', 101);
    p3cExpectBusiness(fn () => $svc->createFromPublic($longName, 0, '203.0.113.13'), 422, 40001, '超长投诉人名称（>100）被拒绝', 'complainant_name');

    $shortContact = $validComplaint($r2, 'ab');
    p3cExpectBusiness(fn () => $svc->createFromPublic($shortContact, 0, '203.0.113.13'), 422, 40001, '联系方式过短（<3）被拒绝', 'complainant_contact');

    $longContact = $validComplaint($r2, str_repeat('a', 129));
    p3cExpectBusiness(fn () => $svc->createFromPublic($longContact, 0, '203.0.113.13'), 422, 40001, '超长联系方式（>128）被拒绝', 'complainant_contact');

    $badClaim = $validComplaint($r2, 'bad3_' . $suffix . '@example.com');
    $badClaim['claim_type'] = 'unknown_claim';
    p3cExpectBusiness(fn () => $svc->createFromPublic($badClaim, 0, '203.0.113.13'), 422, 40002, '非法 claim_type 被拒绝（422/40002）', 'claim_type');

    $longReason = $validComplaint($r2, 'bad4_' . $suffix . '@example.com');
    $longReason['reason'] = str_repeat('理', 2001);
    p3cExpectBusiness(fn () => $svc->createFromPublic($longReason, 0, '203.0.113.13'), 422, 40001, '超长投诉理由（>2000）被拒绝', 'reason');

    $malicious = $validComplaint($r2, 'bad5_' . $suffix . '@example.com');
    $malicious['reason'] = "恶意\x00控制字符内容";
    p3cExpectBusiness(fn () => $svc->createFromPublic($malicious, 0, '203.0.113.13'), 422, 40001, '恶意内容（含控制字符）被拒绝', 'reason');

    $evilUrl = $validComplaint($r2, 'bad6_' . $suffix . '@example.com');
    $evilUrl['evidence_urls'] = ['javascript:alert(1)'];
    p3cExpectBusiness(fn () => $svc->createFromPublic($evilUrl, 0, '203.0.113.13'), 422, 40001, '恶意证据 URL（javascript:）被拒绝', 'evidence_urls');

    $tooManyUrls = $validComplaint($r2, 'bad7_' . $suffix . '@example.com');
    $tooManyUrls['evidence_urls'] = array_fill(0, 11, 'https://example.com/e.pdf');
    p3cExpectBusiness(fn () => $svc->createFromPublic($tooManyUrls, 0, '203.0.113.13'), 422, 40001, '证据 URL 超过 10 条被拒绝', 'evidence_urls');

    $longUrl = $validComplaint($r2, 'bad8_' . $suffix . '@example.com');
    $longUrl['evidence_urls'] = ['https://example.com/' . str_repeat('a', 513)];
    p3cExpectBusiness(fn () => $svc->createFromPublic($longUrl, 0, '203.0.113.13'), 422, 40001, '证据 URL 单条超过 512 被拒绝', 'evidence_urls');

    // 5. 后台创建：越权、资源不存在、正常、重复
    $adminPayload2 = $validComplaint($r2, 'admin_' . $suffix . '@example.com');
    p3cExpectBusiness(fn () => $svc->createByAdmin($adminPayload2, $noPermCtx), 403, 40301, '越权：缺少 resource.takedown 创建工单被拒绝（403/40301）');
    $missingRes = $validComplaint(99999998, 'missing2_' . $suffix . '@example.com');
    p3cExpectBusiness(fn () => $svc->createByAdmin($missingRes, $ctx), 422, 40002, '后台创建引用不存在资源返回 422/40002', 'resource_id');
    $adminCreated = $svc->createByAdmin($adminPayload2, $ctx);
    p3cAssert(($adminCreated['status'] ?? '') === 'pending' && (int) ($adminCreated['request_id'] ?? 0) > 0, '后台代录工单成功（status=pending）');
    p3cAssert(($adminCreated['complainant_contact_masked'] ?? '') !== $adminPayload2['complainant_contact']
        && str_contains((string) ($adminCreated['complainant_contact_masked'] ?? ''), '*'),
        '联系方式脱敏：后台返回 complainant_contact_masked 含掩码且不等于明文');
    p3cAssert(!array_key_exists('complainant_contact', $adminCreated), '后台响应不返回 complainant_contact 明文字段');
    $adminDup = $validComplaint($r2, 'admin_' . $suffix . '@example.com');
    p3cExpectBusiness(fn () => $svc->createByAdmin($adminDup, $ctx), 409, 40901, '重复投诉：后台同资源同联系方式未结单返回 409/40901');

    // 6. 审计：C 端 actor_id=0；审计不写联系方式明文
    $createAudit = Db::table('audit_log')->where('action', 'takedown_request.create')->where('object_type', 'takedown_request')->where('object_id', (string) $req1Row['request_id'])->find();
    p3cAssert($createAudit !== null && (int) $createAudit['actor_id'] === 0, 'C 端投诉写审计 takedown_request.create（actor_id=0，对象 takedown_request）');
    $auditAfter = (string) ($createAudit['after_value'] ?? '');
    p3cAssert(!str_contains($auditAfter, $contactRaw) && str_contains($auditAfter, 'complainant_contact_masked'), '审计不写明文：after 不含联系方式明文，仅掩码');

    // 7. 详情不存在 404/40401；列表筛选/排序错误
    p3cExpectBusiness(fn () => $svc->detail(99999997), 404, 40401, '工单详情不存在返回 404/40401');
    p3cExpectBusiness(fn () => $svc->list(['status' => 'bogus'], 1, 20), 422, 40002, '列表 status 非法返回 422/40002', 'status');
    p3cExpectBusiness(fn () => $svc->list(['claim_type' => 'bogus'], 1, 20), 422, 40002, '列表 claim_type 非法返回 422/40002', 'claim_type');
    p3cExpectBusiness(fn () => $svc->list([], 1, 20, 'contact', 'desc'), 422, 40001, '列表排序字段不在白名单返回 422/40001');

    // 8. 临时下架：二次确认/越权/状态机/不撤销权益
    $req1Id = (int) $req1Row['request_id'];
    $buyerId = $makeUser();
    $entId = (int) Db::table('entitlement')->insertGetId([
        'user_id'     => $buyerId,
        'resource_id' => $r1,
        'source_type' => 'order',
        'source_id'   => 10001,
        'granted_at'  => $now,
        'expire_at'   => null,
        'status'      => 'active',
        'version'     => 1,
        'updated_at'  => $now,
    ]);
    p3cExpectBusiness(fn () => $svc->tempTakedown($req1Id, ['confirm' => false], $ctx), 422, 40001, '缺少 confirm=true（临时下架）被拒绝', 'confirm');
    p3cExpectBusiness(fn () => $svc->tempTakedown($req1Id, ['confirm' => true], $noPermCtx), 403, 40301, '越权：缺少 resource.takedown 临时下架被拒绝（403/40301）');
    $temp = $svc->tempTakedown($req1Id, ['confirm' => true, 'note' => '初步核实侵权'], $ctx);
    p3cAssert(($temp['status'] ?? '') === 'temp_takedown' && ($temp['temp_takedown_at'] ?? null) !== null
        && (int) ($temp['handled_by'] ?? 0) === $adminId, '临时下架：工单 pending→temp_takedown，记录 temp_takedown_at/handled_by');
    $r1AfterTemp = Db::table('resource')->where('resource_id', $r1)->find();
    $r1ExtraTemp = json_decode((string) $r1AfterTemp['extra'], true);
    p3cAssert((string) $r1AfterTemp['status'] === 'takedown_pending', '临时下架：资源 published→takedown_pending');
    p3cAssert(is_array($r1ExtraTemp) && ($r1ExtraTemp['channels'] ?? null) === [], '临时下架：清空 resource.extra.channels');
    p3cAssert((int) Db::table('resource_channel')->where('resource_id', $r1)->where('is_visible', 1)->count() === 0, '临时下架：清空通道可见性（resource_channel.is_visible=0）');
    $entAfterTemp = Db::table('entitlement')->where('entitlement_id', $entId)->find();
    p3cAssert((string) $entAfterTemp['status'] === 'active' && (int) $entAfterTemp['version'] === 1, '临时下架不撤销权益（entitlement 仍 active）');
    p3cAssert((int) Db::table('audit_log')->where('action', 'takedown_request.temp_takedown')->where('object_id', (string) $req1Id)->count() >= 1, '临时下架写审计 takedown_request.temp_takedown');
    p3cAssert((int) Db::table('audit_log')->where('action', 'resource.takedown_pending')->where('object_id', (string) $r1)->count() >= 1, '临时下架写审计 resource.takedown_pending');

    // 8b. 临时下架后重复投诉：C 端处理中 429/42901；后台 409/40901
    p3cExpectBusiness(fn () => $svc->createFromPublic($validComplaint($r1, $contactRaw), 0, '203.0.113.10'), 429, 42901, '重复投诉：C 端已有处理中（temp_takedown）工单返回 429/42901');
    p3cExpectBusiness(fn () => $svc->createByAdmin($validComplaint($r1, $contactRaw), $ctx), 409, 40901, '重复投诉：后台同资源同联系方式处理中返回 409/40901');

    // 8c. 非法状态流转：重复临时下架、temp_takedown 直接驳回
    p3cExpectBusiness(fn () => $svc->tempTakedown($req1Id, ['confirm' => true], $ctx), 409, 40902, '非法状态流转：重复临时下架被拒绝（409/40902）');
    p3cExpectBusiness(fn () => $svc->reject($req1Id, ['confirm' => true, 'reason' => '证据不足'], $ctx), 409, 40902, '非法状态流转：temp_takedown 直接驳回被拒绝（需先恢复，409/40902）');

    // 9. 确认下架：二次确认/撤权益保留记录/审计/非法跃迁
    p3cExpectBusiness(fn () => $svc->confirmTakedown($req1Id, ['confirm' => false], $ctx), 422, 40001, '缺少 confirm=true（确认下架）被拒绝', 'confirm');
    $confirmed = $svc->confirmTakedown($req1Id, ['confirm' => true, 'note' => '确认侵权'], $ctx);
    p3cAssert(($confirmed['status'] ?? '') === 'confirmed' && ($confirmed['confirmed_at'] ?? null) !== null, '确认下架：工单 temp_takedown→confirmed 并记录 confirmed_at');
    $r1AfterConfirm = Db::table('resource')->where('resource_id', $r1)->find();
    p3cAssert((string) $r1AfterConfirm['status'] === 'takedown', '确认下架：资源 takedown_pending→takedown');
    $entAfterConfirm = Db::table('entitlement')->where('entitlement_id', $entId)->find();
    p3cAssert($entAfterConfirm !== null && (string) $entAfterConfirm['status'] === 'revoked' && (int) $entAfterConfirm['version'] === 2, '确认下架撤销 active 权益为 revoked 并 version+1');
    p3cAssert((int) Db::table('entitlement')->where('entitlement_id', $entId)->count() === 1, '确认下架保留权益记录（不物理删除）');
    p3cAssert((int) Db::table('audit_log')->where('action', 'takedown_request.confirm_takedown')->where('object_id', (string) $req1Id)->count() >= 1, '确认下架写审计 takedown_request.confirm_takedown');
    p3cAssert((int) Db::table('audit_log')->where('action', 'resource.takedown')->where('object_id', (string) $r1)->count() >= 1, '确认下架写审计 resource.takedown');
    p3cAssert((int) Db::table('audit_log')->where('action', 'entitlement.revoke')->where('object_id', (string) $entId)->count() >= 1, '确认下架写审计 entitlement.revoke');
    p3cExpectBusiness(fn () => $svc->confirmTakedown($req1Id, ['confirm' => true], $ctx), 409, 40902, '非法状态流转：重复确认下架被拒绝（409/40902）');
    p3cExpectBusiness(fn () => $svc->restore($req1Id, ['confirm' => true, 'reason' => '申诉成立'], $ctx), 409, 40902, '非法状态流转：confirmed 工单不可恢复（409/40902）');

    // 10. 申诉恢复：reason 必填、恢复 published、恢复原通道快照、审计
    $admin2 = $svc->createByAdmin($validComplaint($r2, 'restore_' . $suffix . '@example.com'), $ctx);
    $req2Id = (int) $admin2['request_id'];
    $svc->tempTakedown($req2Id, ['confirm' => true, 'note' => '临时下架待申诉'], $ctx);
    p3cExpectBusiness(fn () => $svc->restore($req2Id, ['confirm' => true], $ctx), 422, 40001, '恢复缺少 reason 被拒绝（422/40001）', 'reason');
    $restored = $svc->restore($req2Id, ['confirm' => true, 'reason' => '申诉成立，授权有效'], $ctx);
    p3cAssert(($restored['status'] ?? '') === 'restored' && ($restored['restored_at'] ?? null) !== null
        && ($restored['resolution_note'] ?? '') === '申诉成立，授权有效', '申诉恢复：工单 temp_takedown→restored，记录 restored_at/resolution_note');
    $r2AfterRestore = Db::table('resource')->where('resource_id', $r2)->find();
    $r2ExtraRestore = json_decode((string) $r2AfterRestore['extra'], true);
    p3cAssert((string) $r2AfterRestore['status'] === 'published', '申诉恢复：资源 takedown_pending→published');
    p3cAssert(is_array($r2ExtraRestore) && ($r2ExtraRestore['channels'] ?? null) === ['h5', 'mp-weixin'], '申诉恢复原通道快照：resource.extra.channels 恢复为 [h5,mp-weixin]');
    p3cAssert((int) Db::table('resource_channel')->where('resource_id', $r2)->where('is_visible', 1)->count() === 2, '申诉恢复原通道快照：resource_channel 可见性恢复为 2 条');
    p3cAssert((int) Db::table('audit_log')->where('action', 'takedown_request.restore')->where('object_id', (string) $req2Id)->count() >= 1, '申诉恢复写审计 takedown_request.restore');
    p3cAssert((int) Db::table('audit_log')->where('action', 'resource.restore')->where('object_id', (string) $r2)->count() >= 1, '申诉恢复写审计 resource.restore');
    p3cExpectBusiness(fn () => $svc->restore($req2Id, ['confirm' => true, 'reason' => '重复恢复'], $ctx), 409, 40902, '非法状态流转：重复恢复被拒绝（409/40902）');

    // 11. 驳回：pending 可驳回、reason 必填、写审计、终态不可再操作
    $pub3 = $svc->createFromPublic($validComplaint($r3, 'reject_' . $suffix . '@example.com'), 0, '203.0.113.14');
    $req3Id = (int) Db::table('takedown_request')->where('complaint_no', $pub3['complaint_no'])->value('request_id');
    p3cExpectBusiness(fn () => $svc->reject($req3Id, ['confirm' => true], $ctx), 422, 40001, '驳回缺少 reason 被拒绝（422/40001）', 'reason');
    $rejected = $svc->reject($req3Id, ['confirm' => true, 'reason' => '证据不足，驳回'], $ctx);
    p3cAssert(($rejected['status'] ?? '') === 'rejected' && ($rejected['rejected_at'] ?? null) !== null
        && ($rejected['resolution_note'] ?? '') === '证据不足，驳回', '驳回：pending→rejected，记录 rejected_at/resolution_note');
    p3cAssert((int) Db::table('audit_log')->where('action', 'takedown_request.reject')->where('object_id', (string) $req3Id)->count() >= 1, '驳回写审计 takedown_request.reject');
    p3cExpectBusiness(fn () => $svc->reject($req3Id, ['confirm' => true, 'reason' => '重复驳回'], $ctx), 409, 40902, '非法状态流转：已驳回工单重复驳回被拒绝（409/40902）');

    // 12. 资源状态不符 409/40902 且事务回滚工单保持 pending
    $pub4 = $svc->createFromPublic($validComplaint($r4, 'rollback_' . $suffix . '@example.com'), 0, '203.0.113.15');
    $req4Id = (int) Db::table('takedown_request')->where('complaint_no', $pub4['complaint_no'])->value('request_id');
    Db::table('resource')->where('resource_id', $r4)->update(['status' => 'offline', 'updated_at' => $now]);
    p3cExpectBusiness(fn () => $svc->tempTakedown($req4Id, ['confirm' => true], $ctx), 409, 40902, '非法状态流转：资源非 published 时临时下架被拒绝（409/40902）');
    p3cAssert((string) Db::table('takedown_request')->where('request_id', $req4Id)->value('status') === 'pending', '资源状态不符时事务回滚，工单仍为 pending');

    // 13. 列表与详情输出脱敏/筛选/默认排序
    $list = $svc->list(['resource_id' => $r1], 1, 20, 'request_id', 'desc');
    $first = $list['list'][0] ?? [];
    p3cAssert(($list['total'] ?? 0) >= 1 && isset($first['request_id'], $first['complaint_no'], $first['complainant_contact_masked'], $first['sla_deadline_at']), '列表返回契约字段与 SLA 截止时间');
    $listJson = json_encode($list, JSON_UNESCAPED_UNICODE);
    p3cAssert(!str_contains((string) $listJson, $contactRaw) && !str_contains((string) $listJson, 'complainant_contact"'), '列表不返回投诉人联系方式明文');
    $detail = $svc->detail($req1Id);
    p3cAssert(($detail['request_id'] ?? 0) === $req1Id && !str_contains(json_encode($detail, JSON_UNESCAPED_UNICODE), $contactRaw), '详情返回工单且不含联系方式明文');

    // 14. 限流：copyright_complaint 作用域按 IP+用户固定窗口返回 blocked
    $fakeStore = new class {
        private array $data = [];
        public function get(string $key): mixed { return $this->data[$key] ?? null; }
        public function set(string $key, mixed $value, int $ttl = 0): void { $this->data[$key] = $value; }
    };
    $limiter = new RateLimitService($fakeStore, [
        'enabled' => true,
        'scopes'  => ['copyright_complaint' => ['max' => 2, 'window' => 600]],
    ]);
    $h1 = $limiter->hit('copyright_complaint', '203.0.113.10', 0);
    $h2 = $limiter->hit('copyright_complaint', '203.0.113.10', 0);
    $h3 = $limiter->hit('copyright_complaint', '203.0.113.10', 0);
    p3cAssert($h1['allowed'] === true && $h2['allowed'] === true && $h3['allowed'] === false
        && $h3['retry_after'] > 0, '限流：copyright_complaint 作用域按 IP 计数，超限 blocked（429/42901）');

    // 15. 已登录用户提交记录 user_id（匿名/登录边界）
    $logged = $svc->createFromPublic($validComplaint($r5, 'login_' . $suffix . '@example.com'), $buyerId, '203.0.113.16');
    $req5Row = Db::table('takedown_request')->where('complaint_no', $logged['complaint_no'])->find();
    p3cAssert((int) $req5Row['user_id'] === $buyerId, 'C 端登录用户提交记录 user_id（公开入口仍不强制登录）');
} catch (Throwable $e) {
    p3cAssert(false, '测试执行异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

echo "\np3_complaint 失败用例与主流程测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
