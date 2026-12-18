<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_entitlement HTTP 验收脚本
 * 覆盖：权限码 entitlement.manage、CSRF、授予/重复授予、撤销/重复撤销、参数校验 data.fields、
 *      越权（无权限与数据范围）、列表分页筛选、审计查询、membership_unlocks_all 不变。
 * 前置：已执行 php think db:migrate && php think db:seed，且服务已启动（php think run -H 127.0.0.1 -p 8899）
 * 用法：cd server && php tests/entitlement/acceptance_entitlement.php [http://127.0.0.1:8899]
 */

require __DIR__ . '/../bootstrap.php';

use app\service\RbacService;
use app\support\AdminSeedData;
use think\facade\Db;

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8899', '/');
$passed = 0;
$failed = 0;

function eHttpCall(string $method, string $url, ?array $json = null, array $headers = []): array
{
    $ch = curl_init($url);
    $respHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $name = strtolower(trim(substr($line, 0, $pos)));
                $value = trim(substr($line, $pos + 1));
                if ($name === 'set-cookie') {
                    $respHeaders['set-cookie'][] = $value;
                } else {
                    $respHeaders[$name] = $value;
                }
            }
            return strlen($line);
        },
    ]);
    $reqHeaders = $headers;
    if ($json !== null) {
        $reqHeaders['Content-Type'] = 'application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE));
    }
    if ($reqHeaders !== []) {
        $pairs = [];
        foreach ($reqHeaders as $k => $v) {
            $pairs[] = $k . ': ' . $v;
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $pairs);
    }
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) {
        throw new RuntimeException("curl error: {$err}");
    }
    return [
        'status'  => $status,
        'headers' => $respHeaders,
        'body'    => $body,
        'json'    => json_decode($body, true),
    ];
}

function eCheck(bool $cond, string $name, string $detail = ''): void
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

function eCookieValue(array $setCookies, string $name): string
{
    foreach ($setCookies as $line) {
        if (preg_match('/^' . preg_quote($name, '/') . '=([^;]*)/', $line, $m)) {
            return $m[1];
        }
    }
    return '';
}

function eLogin(string $base, string $username, string $password): array
{
    $r = eHttpCall('POST', $base . '/adminapi/auth/login', [
        'username' => $username,
        'password' => $password,
    ]);
    $setCookies = $r['headers']['set-cookie'] ?? [];
    if (is_string($setCookies)) {
        $setCookies = [$setCookies];
    }
    $session = eCookieValue($setCookies, 'ADMIN_SESSION');
    $csrf = (string) ($r['json']['data']['csrf_token'] ?? '');
    return [
        'resp'    => $r,
        'session' => $session,
        'csrf'    => $csrf,
        'headers' => [
            'Cookie'       => 'ADMIN_SESSION=' . $session,
            'X-CSRF-Token' => $csrf,
        ],
        'cookieOnly' => ['Cookie' => 'ADMIN_SESSION=' . $session],
    ];
}

$suffix = bin2hex(random_bytes(4));
$createdAdminIds = [];
$createdRoleIds = [];
$resourceIds = [];
$userIds = [];

try {
    $rbac = new RbacService();
    $allPerms = AdminSeedData::permissionCodes();
    $superRole = $rbac->createRole([
        'name'        => "p1a_ent_super_role_{$suffix}",
        'permissions' => $allPerms,
        'data_scope'  => 'all',
    ], 0);
    $createdRoleIds[] = (int) $superRole['role_id'];

    $editorRole = $rbac->createRole([
        'name'        => "p1a_ent_editor_role_{$suffix}",
        'permissions' => ['resource.view', 'resource.edit'],
        'data_scope'  => 'self',
    ], 0);
    $createdRoleIds[] = (int) $editorRole['role_id'];

    $mgrRole = $rbac->createRole([
        'name'        => "p1a_ent_mgr_role_{$suffix}",
        'permissions' => ['resource.view', 'entitlement.manage'],
        'data_scope'  => 'self',
    ], 0);
    $createdRoleIds[] = (int) $mgrRole['role_id'];

    $superName = "p1a_ent_super_{$suffix}";
    $editorName = "p1a_ent_editor_{$suffix}";
    $mgrName = "p1a_ent_mgr_{$suffix}";
    $password = 'P1aEnt#Pass123';

    foreach ([
        [$superName, (int) $superRole['role_id']],
        [$editorName, (int) $editorRole['role_id']],
        [$mgrName, (int) $mgrRole['role_id']],
    ] as [$username, $roleId]) {
        $admin = $rbac->createAdmin([
            'username' => $username,
            'password' => $password,
            'role_ids' => [$roleId],
        ], 0);
        $createdAdminIds[] = (int) $admin['admin_id'];
    }

    $superLogin = eLogin($base, $superName, $password);
    $editorLogin = eLogin($base, $editorName, $password);
    $mgrLogin = eLogin($base, $mgrName, $password);
    eCheck(
        $superLogin['resp']['status'] === 200 && $editorLogin['resp']['status'] === 200
        && $mgrLogin['resp']['status'] === 200,
        '测试账号登录成功'
    );

    // 准备 C 端用户（无注册接口，测试直接落库）与资源（编辑创建，归属编辑）
    $now = date('Y-m-d H:i:s');
    $userId = (int) Db::table('user')->insertGetId([
        'nickname'   => "p1a-ent-user-{$suffix}",
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $userIds[] = $userId;

    $r = eHttpCall('POST', $base . '/adminapi/resources', [
        'type'         => 'document',
        'title'        => "HTTP权益资源-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
    ], $editorLogin['headers']);
    $resourceId = (int) ($r['json']['data']['resource_id'] ?? 0);
    if ($resourceId > 0) {
        $resourceIds[] = $resourceId;
    }
    eCheck($r['status'] === 201 && $resourceId > 0, '编辑创建测试资源 201');

    $settingBefore = Db::table('setting')->where('key', 'membership_unlocks_all')->find();
    $settingBeforeValue = $settingBefore !== null ? (string) $settingBefore['value'] : null;

    // 1. 权限：无 entitlement.manage 列表/授予均 403/40301；未登录 401/40101
    $r = eHttpCall('GET', $base . '/adminapi/entitlements', null, ['Cookie' => $editorLogin['headers']['Cookie']]);
    eCheck($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '编辑访问权益列表 403/40301', 'status=' . $r['status']);

    $r = eHttpCall('POST', $base . '/adminapi/entitlements', [
        'user_id' => $userId, 'resource_id' => $resourceId, 'confirm' => true,
    ], $editorLogin['headers']);
    eCheck($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '编辑授予权益 403/40301', 'status=' . $r['status']);

    $r = eHttpCall('GET', $base . '/adminapi/entitlements');
    eCheck($r['status'] === 401 && ($r['json']['code'] ?? 0) === 40101, '未登录访问权益列表 401/40101', 'status=' . $r['status']);

    // 2. 列表：超管可访问，分页结构完整，初始筛选为空
    $r = eHttpCall(
        'GET',
        $base . '/adminapi/entitlements?page=1&page_size=20&user_id=' . $userId . '&resource_id=' . $resourceId,
        null,
        ['Cookie' => $superLogin['headers']['Cookie']]
    );
    eCheck(
        $r['status'] === 200 && ($r['json']['data']['total'] ?? -1) === 0
        && ($r['json']['data']['list'] ?? null) === []
        && ($r['json']['data']['page'] ?? 0) === 1 && ($r['json']['data']['page_size'] ?? 0) === 20,
        '权益列表初始为空且分页结构完整 200',
        'status=' . $r['status']
    );

    // 3. 授予校验：CSRF、confirm、用户/资源不存在、枚举/字段错误 data.fields
    $r = eHttpCall('POST', $base . '/adminapi/entitlements', [
        'user_id' => $userId, 'resource_id' => $resourceId, 'confirm' => true,
    ], $editorLogin['cookieOnly']);
    eCheck($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40303, '授予缺 CSRF 403/40303', 'status=' . $r['status']);

    $r = eHttpCall('POST', $base . '/adminapi/entitlements', [
        'user_id' => $userId, 'resource_id' => $resourceId,
    ], $superLogin['headers']);
    eCheck(
        $r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001
        && isset($r['json']['data']['fields']['confirm']),
        '授予缺少 confirm 422/40001 data.fields.confirm',
        'status=' . $r['status']
    );

    $r = eHttpCall('POST', $base . '/adminapi/entitlements', [
        'user_id' => 999999999, 'resource_id' => $resourceId, 'confirm' => true,
    ], $superLogin['headers']);
    eCheck(
        $r['status'] === 422 && ($r['json']['code'] ?? 0) === 40002
        && isset($r['json']['data']['fields']['user_id']),
        '授予不存在用户 422/40002 data.fields.user_id',
        'status=' . $r['status']
    );

    $r = eHttpCall('POST', $base . '/adminapi/entitlements', [
        'user_id' => $userId, 'resource_id' => 999999999, 'confirm' => true,
    ], $superLogin['headers']);
    eCheck(
        $r['status'] === 422 && ($r['json']['code'] ?? 0) === 40002
        && isset($r['json']['data']['fields']['resource_id']),
        '授予不存在资源 422/40002 data.fields.resource_id',
        'status=' . $r['status']
    );

    $r = eHttpCall('POST', $base . '/adminapi/entitlements', [
        'user_id' => $userId, 'resource_id' => $resourceId, 'expire_at' => 'bad-date', 'confirm' => true,
    ], $superLogin['headers']);
    eCheck(
        $r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001
        && isset($r['json']['data']['fields']['expire_at']),
        '授予非法 expire_at 422/40001 data.fields.expire_at',
        'status=' . $r['status']
    );

    // 4. 授予成功 201，固定字段；重复授予 409/40901
    $r = eHttpCall('POST', $base . '/adminapi/entitlements', [
        'user_id'     => $userId,
        'resource_id' => $resourceId,
        'reason'      => '后台补偿补发',
        'confirm'     => true,
    ], $superLogin['headers']);
    $entitlementId = (int) ($r['json']['data']['entitlement_id'] ?? 0);
    eCheck(
        $r['status'] === 201 && $entitlementId > 0
        && ($r['json']['data']['user_id'] ?? 0) === $userId
        && ($r['json']['data']['resource_id'] ?? 0) === $resourceId
        && ($r['json']['data']['source_type'] ?? '') === 'admin'
        && ($r['json']['data']['source_id'] ?? -1) === 0
        && ($r['json']['data']['status'] ?? '') === 'active'
        && ($r['json']['data']['version'] ?? 0) === 1
        && array_key_exists('expire_at', $r['json']['data']) && $r['json']['data']['expire_at'] === null,
        '授予权益成功 201 且字段符合契约',
        'status=' . $r['status'] . ', id=' . $entitlementId
    );

    $r = eHttpCall('POST', $base . '/adminapi/entitlements', [
        'user_id' => $userId, 'resource_id' => $resourceId, 'confirm' => true,
    ], $superLogin['headers']);
    eCheck($r['status'] === 409 && ($r['json']['code'] ?? 0) === 40901, '重复授予 409/40901', 'status=' . $r['status']);

    // 5. 列表分页与筛选
    $r = eHttpCall(
        'GET',
        $base . '/adminapi/entitlements?page=1&page_size=1&user_id=' . $userId
        . '&resource_id=' . $resourceId . '&source_type=admin&status=active&sort=entitlement_id:desc',
        null,
        ['Cookie' => $superLogin['headers']['Cookie']]
    );
    eCheck(
        $r['status'] === 200 && ($r['json']['data']['total'] ?? 0) === 1
        && count($r['json']['data']['list'] ?? []) === 1
        && (int) ($r['json']['data']['list'][0]['entitlement_id'] ?? 0) === $entitlementId
        && ($r['json']['data']['list'][0]['status'] ?? '') === 'active',
        '权益列表按 user_id/resource_id/source_type/status 筛选与分页 200',
        'status=' . $r['status']
    );
    $r = eHttpCall(
        'GET',
        $base . '/adminapi/entitlements?status=bad',
        null,
        ['Cookie' => $superLogin['headers']['Cookie']]
    );
    eCheck(
        $r['status'] === 422 && ($r['json']['code'] ?? 0) === 40002
        && isset($r['json']['data']['fields']['status']),
        '列表非法 status 422/40002 data.fields.status',
        'status=' . $r['status']
    );
    $r = eHttpCall(
        'GET',
        $base . '/adminapi/entitlements?sort=bad:asc',
        null,
        ['Cookie' => $superLogin['headers']['Cookie']]
    );
    eCheck($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001, '列表非法排序字段 422/40001', 'status=' . $r['status']);

    // 6. 越权（数据范围 self）：有 entitlement.manage 但非资源归属人，列表不可见且撤销 403
    $r = eHttpCall(
        'GET',
        $base . '/adminapi/entitlements?user_id=' . $userId . '&resource_id=' . $resourceId,
        null,
        ['Cookie' => $mgrLogin['headers']['Cookie']]
    );
    eCheck(
        $r['status'] === 200 && ($r['json']['data']['total'] ?? -1) === 0,
        'self 范围管理员列表不可见他人资源权益 200 total=0',
        'status=' . $r['status']
    );
    $r = eHttpCall(
        'POST',
        $base . '/adminapi/entitlements/' . $entitlementId . '/revoke',
        ['confirm' => true],
        $mgrLogin['headers']
    );
    eCheck($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, 'self 范围管理员撤销他人资源权益 403/40301', 'status=' . $r['status']);

    // 7. 撤销校验：CSRF、confirm、不存在 404
    $r = eHttpCall(
        'POST',
        $base . '/adminapi/entitlements/' . $entitlementId . '/revoke',
        ['confirm' => true],
        $superLogin['cookieOnly']
    );
    eCheck($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40303, '撤销缺 CSRF 403/40303', 'status=' . $r['status']);

    $r = eHttpCall(
        'POST',
        $base . '/adminapi/entitlements/' . $entitlementId . '/revoke',
        [],
        $superLogin['headers']
    );
    eCheck(
        $r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001
        && isset($r['json']['data']['fields']['confirm']),
        '撤销缺少 confirm 422/40001 data.fields.confirm',
        'status=' . $r['status']
    );

    $r = eHttpCall(
        'POST',
        $base . '/adminapi/entitlements/999999999/revoke',
        ['confirm' => true],
        $superLogin['headers']
    );
    eCheck($r['status'] === 404 && ($r['json']['code'] ?? 0) === 40401, '撤销不存在权益 404/40401', 'status=' . $r['status']);

    // 8. 撤销成功 200，重复撤销 409/40902
    $r = eHttpCall(
        'POST',
        $base . '/adminapi/entitlements/' . $entitlementId . '/revoke',
        ['reason' => '后台人工撤销', 'confirm' => true],
        $superLogin['headers']
    );
    eCheck(
        $r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'revoked'
        && ($r['json']['data']['version'] ?? 0) === 2
        && ($r['json']['data']['entitlement_id'] ?? 0) === $entitlementId,
        '撤销权益成功 200（status=revoked, version=2）',
        'status=' . $r['status']
    );
    $r = eHttpCall(
        'POST',
        $base . '/adminapi/entitlements/' . $entitlementId . '/revoke',
        ['confirm' => true],
        $superLogin['headers']
    );
    eCheck($r['status'] === 409 && ($r['json']['code'] ?? 0) === 40902, '重复撤销 409/40902', 'status=' . $r['status']);

    // 9. 撤销后列表状态筛选
    $r = eHttpCall(
        'GET',
        $base . '/adminapi/entitlements?status=revoked&user_id=' . $userId,
        null,
        ['Cookie' => $superLogin['headers']['Cookie']]
    );
    eCheck(
        $r['status'] === 200 && ($r['json']['data']['total'] ?? 0) === 1
        && ($r['json']['data']['list'][0]['status'] ?? '') === 'revoked',
        '列表按 status=revoked 筛选命中 200',
        'status=' . $r['status']
    );

    // 10. 审计查询：entitlement.grant / entitlement.revoke
    $r = eHttpCall(
        'GET',
        $base . '/adminapi/audit-logs?page=1&page_size=20&action=entitlement.grant&object_id=' . $entitlementId,
        null,
        ['Cookie' => $superLogin['headers']['Cookie']]
    );
    eCheck(
        $r['status'] === 200 && ($r['json']['data']['total'] ?? 0) >= 1
        && ($r['json']['data']['list'][0]['object_type'] ?? '') === 'entitlement'
        && ($r['json']['data']['list'][0]['after']['status'] ?? '') === 'active'
        && ($r['json']['data']['list'][0]['after']['reason'] ?? '') === '后台补偿补发',
        '审计查询 entitlement.grant',
        'status=' . $r['status']
    );
    $r = eHttpCall(
        'GET',
        $base . '/adminapi/audit-logs?page=1&page_size=20&action=entitlement.revoke&object_id=' . $entitlementId,
        null,
        ['Cookie' => $superLogin['headers']['Cookie']]
    );
    eCheck(
        $r['status'] === 200 && ($r['json']['data']['total'] ?? 0) >= 1
        && ($r['json']['data']['list'][0]['before']['status'] ?? '') === 'active'
        && ($r['json']['data']['list'][0]['after']['status'] ?? '') === 'revoked'
        && ($r['json']['data']['list'][0]['after']['reason'] ?? '') === '后台人工撤销',
        '审计查询 entitlement.revoke（before/after 状态变化）',
        'status=' . $r['status']
    );

    // 11. membership_unlocks_all 未被权益接口改动
    $settingAfter = Db::table('setting')->where('key', 'membership_unlocks_all')->find();
    $settingAfterValue = $settingAfter !== null ? (string) $settingAfter['value'] : null;
    eCheck(
        $settingBeforeValue === $settingAfterValue,
        '权益接口不改变 membership_unlocks_all 开关',
        'before=' . var_export($settingBeforeValue, true) . ' after=' . var_export($settingAfterValue, true)
    );
} catch (Throwable $e) {
    eCheck(false, '验收脚本异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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
        if ($userIds !== []) {
            Db::table('user')->whereIn('user_id', $userIds)->delete();
        }
        if ($createdAdminIds !== []) {
            Db::table('admin_session')->whereIn('admin_id', $createdAdminIds)->delete();
            Db::table('admin_profile')->whereIn('admin_id', $createdAdminIds)->delete();
            Db::table('user_role')->whereIn('admin_id', $createdAdminIds)->delete();
        }
        Db::table('admin_login_attempt')->whereLike('username', "p1a_ent_%_{$suffix}%")->delete();
        Db::table('admin_user')->whereLike('username', "p1a_ent_%_{$suffix}%")->delete();
        if ($createdRoleIds !== []) {
            Db::table('role_category')->whereIn('role_id', $createdRoleIds)->delete();
            Db::table('role_permission')->whereIn('role_id', $createdRoleIds)->delete();
            Db::table('user_role')->whereIn('role_id', $createdRoleIds)->delete();
            Db::table('role')->whereIn('role_id', $createdRoleIds)->delete();
        }
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "p1a_entitlement HTTP 验收: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
