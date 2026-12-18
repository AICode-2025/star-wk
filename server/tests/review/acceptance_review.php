<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_review HTTP 验收脚本
 * 覆盖：审核权限映射（resource.edit / resource.review）、CSRF、提交/重复提交、非法状态、
 *      通过/驳回、comment/checklist 校验与 data.fields、审计查询、status=pending_review 过滤、发布前置状态。
 * 前置：已执行 php think db:migrate && php think db:seed，且服务已启动（php think run -H 127.0.0.1 -p 8899）
 * 用法：cd server && php tests/review/acceptance_review.php [http://127.0.0.1:8899]
 */

require __DIR__ . '/../bootstrap.php';

use app\service\RbacService;
use app\support\AdminSeedData;
use think\facade\Db;

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8899', '/');
$passed = 0;
$failed = 0;

function httpCall(string $method, string $url, ?array $json = null, array $headers = []): array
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

function cAssert(bool $cond, string $name, string $detail = ''): void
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

function cookieValue(array $setCookies, string $name): string
{
    foreach ($setCookies as $line) {
        if (preg_match('/^' . preg_quote($name, '/') . '=([^;]*)/', $line, $m)) {
            return $m[1];
        }
    }
    return '';
}

function loginUser(string $base, string $username, string $password): array
{
    $r = httpCall('POST', $base . '/adminapi/auth/login', [
        'username' => $username,
        'password' => $password,
    ]);
    $setCookies = $r['headers']['set-cookie'] ?? [];
    if (is_string($setCookies)) {
        $setCookies = [$setCookies];
    }
    $session = cookieValue($setCookies, 'ADMIN_SESSION');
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

try {
    $rbac = new RbacService();
    $allPerms = AdminSeedData::permissionCodes();
    $superRole = $rbac->createRole([
        'name'        => "p1a_rev_super_role_{$suffix}",
        'permissions' => $allPerms,
        'data_scope'  => 'all',
    ], 0);
    $createdRoleIds[] = (int) $superRole['role_id'];

    $editorRole = $rbac->createRole([
        'name'        => "p1a_rev_editor_role_{$suffix}",
        'permissions' => ['resource.view', 'resource.edit'],
        'data_scope'  => 'self',
    ], 0);
    $createdRoleIds[] = (int) $editorRole['role_id'];

    $reviewerRole = $rbac->createRole([
        'name'        => "p1a_rev_reviewer_role_{$suffix}",
        'permissions' => ['resource.view', 'resource.review', 'resource.publish', 'audit.view'],
        'data_scope'  => 'all',
    ], 0);
    $createdRoleIds[] = (int) $reviewerRole['role_id'];

    $superName = "p1a_rev_super_{$suffix}";
    $editorName = "p1a_rev_editor_{$suffix}";
    $reviewerName = "p1a_rev_reviewer_{$suffix}";
    $password = 'P1aRev#Pass123';

    foreach ([
        [$superName, (int) $superRole['role_id']],
        [$editorName, (int) $editorRole['role_id']],
        [$reviewerName, (int) $reviewerRole['role_id']],
    ] as [$username, $roleId]) {
        $admin = $rbac->createAdmin([
            'username' => $username,
            'password' => $password,
            'role_ids' => [$roleId],
        ], 0);
        $createdAdminIds[] = (int) $admin['admin_id'];
    }

    $superLogin = loginUser($base, $superName, $password);
    $editorLogin = loginUser($base, $editorName, $password);
    $reviewerLogin = loginUser($base, $reviewerName, $password);
    cAssert(
        $superLogin['resp']['status'] === 200 && $editorLogin['resp']['status'] === 200
        && $reviewerLogin['resp']['status'] === 200,
        '测试账号登录成功'
    );

    // 1. 编辑创建资源（draft）
    $r = httpCall('POST', $base . '/adminapi/resources', [
        'type'         => 'document',
        'title'        => "HTTP审核资源-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $editorLogin['headers']);
    $resourceId = (int) ($r['json']['data']['resource_id'] ?? 0);
    if ($resourceId > 0) {
        $resourceIds[] = $resourceId;
    }
    cAssert($r['status'] === 201 && ($r['json']['data']['status'] ?? '') === 'draft', '编辑创建资源 201 draft');

    // 2. 提交审核：缺 CSRF 403/40303；编辑有 resource.edit 可提交
    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/submit-review', null, $editorLogin['cookieOnly']);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40303, '提交审核缺 CSRF 403/40303', 'status=' . $r['status']);

    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/submit-review', null, $editorLogin['headers']);
    cAssert(
        $r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'pending_review',
        '提交审核 draft→pending_review 200',
        'status=' . $r['status']
    );

    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/submit-review', null, $editorLogin['headers']);
    cAssert($r['status'] === 409 && ($r['json']['code'] ?? 0) === 40902, '重复提交审核 409/40902', 'status=' . $r['status']);

    // 3. 越权：审核员无 resource.edit 不能提交；编辑无 resource.review 不能审核
    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/submit-review', null, $reviewerLogin['headers']);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '审核员提交审核 403/40301', 'status=' . $r['status']);

    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/review', ['decision' => 'approved'], $editorLogin['headers']);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '编辑审核资源 403/40301', 'status=' . $r['status']);

    // 4. 待审核列表过滤
    $r = httpCall(
        'GET',
        $base . '/adminapi/resources?page=1&page_size=20&status=pending_review&keyword=' . urlencode($suffix),
        null,
        ['Cookie' => $reviewerLogin['headers']['Cookie']]
    );
    cAssert(
        $r['status'] === 200 && ($r['json']['data']['total'] ?? 0) === 1
        && (int) ($r['json']['data']['list'][0]['resource_id'] ?? 0) === $resourceId,
        '资源列表 status=pending_review 过滤 200'
    );

    // 5. 审核请求校验：枚举与 comment 长度返回 data.fields
    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/review', ['decision' => 'maybe'], $reviewerLogin['headers']);
    cAssert(
        $r['status'] === 422 && ($r['json']['code'] ?? 0) === 40002
        && isset($r['json']['data']['fields']['decision']),
        '非法 decision 422/40002 data.fields.decision',
        'status=' . $r['status']
    );
    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/review', [
        'decision' => 'approved',
        'comment'  => str_repeat('审', 1001),
    ], $reviewerLogin['headers']);
    cAssert(
        $r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001
        && isset($r['json']['data']['fields']['comment']),
        'comment 超 1000 字 422/40001 data.fields.comment',
        'status=' . $r['status']
    );
    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/review', [
        'decision'  => 'approved',
        'checklist' => 'not-object',
    ], $reviewerLogin['headers']);
    cAssert(
        $r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001
        && isset($r['json']['data']['fields']['checklist']),
        'checklist 非对象 422/40001 data.fields.checklist',
        'status=' . $r['status']
    );

    // 6. 审核通过：保持 pending_review，写审计可在审计查询看到结论
    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/review', [
        'decision'  => 'approved',
        'comment'   => 'HTTP 验收通过',
        'checklist' => ['title_ok' => true],
    ], $reviewerLogin['headers']);
    cAssert(
        $r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'pending_review',
        '审核通过后状态保持 pending_review 200',
        'status=' . $r['status']
    );

    $r = httpCall(
        'GET',
        $base . '/adminapi/audit-logs?page=1&page_size=20&action=resource.submit_review&object_id=' . $resourceId,
        null,
        ['Cookie' => $reviewerLogin['headers']['Cookie']]
    );
    cAssert(
        $r['status'] === 200 && ($r['json']['data']['total'] ?? 0) >= 1
        && ($r['json']['data']['list'][0]['after']['status'] ?? '') === 'pending_review',
        '审计查询 resource.submit_review'
    );
    $r = httpCall(
        'GET',
        $base . '/adminapi/audit-logs?page=1&page_size=20&action=resource.review&object_id=' . $resourceId,
        null,
        ['Cookie' => $reviewerLogin['headers']['Cookie']]
    );
    cAssert(
        $r['status'] === 200 && ($r['json']['data']['total'] ?? 0) >= 1
        && ($r['json']['data']['list'][0]['after']['decision'] ?? '') === 'approved'
        && ($r['json']['data']['list'][0]['after']['comment'] ?? '') === 'HTTP 验收通过',
        '审计查询 resource.review（decision/comment）'
    );

    // 7. 发布前置状态按契约（1A 不强制审核通过，pending_review 可发布）
    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/publish', ['channels' => ['h5']], $reviewerLogin['headers']);
    cAssert(
        $r['status'] === 200 && ($r['json']['data']['resource']['status'] ?? '') === 'published',
        'pending_review 资源发布 200（1A 不强制审核通过）',
        'status=' . $r['status']
    );

    // 8. 驳回流程：回退 draft，draft 再次审核 409/40902，可复提
    $r = httpCall('POST', $base . '/adminapi/resources', [
        'type'         => 'document',
        'title'        => "HTTP驳回资源-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $editorLogin['headers']);
    $rejectId = (int) ($r['json']['data']['resource_id'] ?? 0);
    if ($rejectId > 0) {
        $resourceIds[] = $rejectId;
    }
    $r = httpCall('POST', $base . '/adminapi/resources/' . $rejectId . '/submit-review', null, $editorLogin['headers']);
    cAssert($r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'pending_review', '第二资源提交审核 200');
    $r = httpCall('POST', $base . '/adminapi/resources/' . $rejectId . '/review', [
        'decision'  => 'rejected',
        'comment'   => '缺少授权材料，请补充后复提',
        'checklist' => ['license_ok' => false],
    ], $reviewerLogin['headers']);
    cAssert(
        $r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'draft',
        '审核驳回回退 draft 200',
        'status=' . $r['status']
    );
    $r = httpCall('POST', $base . '/adminapi/resources/' . $rejectId . '/review', ['decision' => 'approved'], $reviewerLogin['headers']);
    cAssert($r['status'] === 409 && ($r['json']['code'] ?? 0) === 40902, 'draft 状态审核 409/40902', 'status=' . $r['status']);
    $r = httpCall('POST', $base . '/adminapi/resources/' . $rejectId . '/submit-review', null, $editorLogin['headers']);
    cAssert(
        $r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'pending_review',
        '驳回后可重新提交审核 200',
        'status=' . $r['status']
    );
} catch (Throwable $e) {
    cAssert(false, '验收脚本异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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
        if ($createdAdminIds !== []) {
            Db::table('admin_session')->whereIn('admin_id', $createdAdminIds)->delete();
            Db::table('admin_profile')->whereIn('admin_id', $createdAdminIds)->delete();
            Db::table('user_role')->whereIn('admin_id', $createdAdminIds)->delete();
        }
        Db::table('admin_login_attempt')->whereLike('username', "p1a_rev_%_{$suffix}%")->delete();
        Db::table('admin_user')->whereLike('username', "p1a_rev_%_{$suffix}%")->delete();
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

echo PHP_EOL . "p1a_review HTTP 验收: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
