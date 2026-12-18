<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_auth HTTP 验收脚本（登录 Cookie/CSRF、401/403、越权、审计查询）
 * 前置：已执行 php think db:migrate && php think db:seed，且服务已启动（php think run -H 127.0.0.1 -p 8899）
 * 用法：cd server && php tests/auth/acceptance_auth.php [http://127.0.0.1:8899]
 */

require __DIR__ . '/../bootstrap.php';

use app\service\RbacService;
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
        'status' => $status,
        'headers' => $respHeaders,
        'body' => $body,
        'json' => json_decode($body, true),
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
    $setCookieText = implode("\n", $setCookies);
    return [
        'resp' => $r,
        'session' => cookieValue($setCookies, 'ADMIN_SESSION'),
        'csrf_cookie' => cookieValue($setCookies, 'csrf_token'),
        'set_cookie' => $setCookieText,
        'csrf' => (string) ($r['json']['data']['csrf_token'] ?? ''),
    ];
}

$suffix = bin2hex(random_bytes(4));
$superName = "p1a_http_super_{$suffix}";
$editorName = "p1a_http_editor_{$suffix}";
$superRoleName = "p1a_http_super_role_{$suffix}";
$editorRoleName = "p1a_http_editor_role_{$suffix}";
$createdAdminIds = [];
$createdRoleIds = [];

try {
    $rbac = new RbacService();
    $allPerms = array_column(\app\support\AdminSeedData::permissions(), 'perm_code');
    $superRole = $rbac->createRole([
        'name' => $superRoleName,
        'permissions' => $allPerms,
        'data_scope' => 'all',
    ], 0);
    $createdRoleIds[] = (int) $superRole['role_id'];
    $editorRole = $rbac->createRole([
        'name' => $editorRoleName,
        'permissions' => ['resource.edit'],
        'data_scope' => 'self',
    ], 0);
    $createdRoleIds[] = (int) $editorRole['role_id'];

    $superAdmin = $rbac->createAdmin([
        'username' => $superName,
        'password' => 'P1aHttp#Super123',
        'role_ids' => [(int) $superRole['role_id']],
    ], 0);
    $createdAdminIds[] = (int) $superAdmin['admin_id'];
    $editorAdmin = $rbac->createAdmin([
        'username' => $editorName,
        'password' => 'P1aHttp#Editor123',
        'role_ids' => [(int) $editorRole['role_id']],
    ], 0);
    $createdAdminIds[] = (int) $editorAdmin['admin_id'];

    // 1. 未登录 401
    $r = httpCall('GET', $base . '/adminapi/auth/me');
    cAssert($r['status'] === 401 && ($r['json']['code'] ?? 0) === 40101, '未登录访问 /auth/me 401/40101', 'status=' . $r['status']);

    // 2. 登录成功（超管）
    $superLogin = loginUser($base, $superName, 'P1aHttp#Super123');
    $r = $superLogin['resp'];
    cAssert($r['status'] === 200 && ($r['json']['code'] ?? -1) === 0, '超管登录成功 200/code=0', 'status=' . $r['status']);
    cAssert($superLogin['session'] !== '' && str_contains($superLogin['set_cookie'], 'HttpOnly'), 'Set-Cookie 下发 ADMIN_SESSION 且 HttpOnly');
    cAssert($superLogin['csrf'] !== '' && $superLogin['csrf_cookie'] === $superLogin['csrf'], '登录响应体 csrf_token 与 csrf_token Cookie 一致');
    cAssert(($r['json']['data']['admin']['username'] ?? '') === $superName, '登录返回当前管理员');

    $superCookie = 'ADMIN_SESSION=' . $superLogin['session'];
    $superHeaders = [
        'Cookie' => $superCookie,
        'X-CSRF-Token' => $superLogin['csrf'],
    ];

    // 3. /auth/me 已登录
    $r = httpCall('GET', $base . '/adminapi/auth/me', null, ['Cookie' => $superCookie]);
    cAssert($r['status'] === 200 && ($r['json']['data']['username'] ?? '') === $superName, '/auth/me 返回当前管理员');
    cAssert(in_array('setting.payment', $r['json']['data']['permissions'] ?? [], true), '/auth/me 返回权限码含 setting.payment');

    // 4. CSRF 缺失 403/40303
    $r = httpCall('POST', $base . '/adminapi/roles', [
        'name' => $superRoleName . '_nocsrf',
        'permissions' => ['audit.view'],
        'data_scope' => 'all',
    ], ['Cookie' => $superCookie]);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40303, '写操作缺少 CSRF 403/40303', 'status=' . $r['status']);
    cAssert(Db::table('role')->where('name', $superRoleName . '_nocsrf')->find() === null, 'CSRF 拦截后数据未变更');

    // 5. 越权 403/40301：编辑访问管理员/角色/审计
    $editorLogin = loginUser($base, $editorName, 'P1aHttp#Editor123');
    cAssert($editorLogin['resp']['status'] === 200, '内容编辑登录成功');
    $editorHeaders = [
        'Cookie' => 'ADMIN_SESSION=' . $editorLogin['session'],
        'X-CSRF-Token' => $editorLogin['csrf'],
    ];
    $r = httpCall('GET', $base . '/adminapi/admins', null, $editorHeaders);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '内容编辑访问管理员列表 403/40301', 'status=' . $r['status']);
    $r = httpCall('GET', $base . '/adminapi/roles', null, $editorHeaders);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '内容编辑访问角色列表 403/40301', 'status=' . $r['status']);
    $r = httpCall('GET', $base . '/adminapi/audit-logs', null, $editorHeaders);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '内容编辑访问审计日志 403/40301', 'status=' . $r['status']);
    $r = httpCall('POST', $base . '/adminapi/roles', [
        'name' => $editorRoleName . '_denied',
        'permissions' => ['resource.edit'],
        'data_scope' => 'self',
    ], $editorHeaders);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '内容编辑创建角色越权 403/40301');

    // 6. 超管带 CSRF 创建角色成功 + 审计落库
    $newRoleName = $superRoleName . '_ok';
    $r = httpCall('POST', $base . '/adminapi/roles', [
        'name' => $newRoleName,
        'permissions' => ['audit.view'],
        'data_scope' => 'all',
    ], $superHeaders);
    cAssert($r['status'] === 201 && ($r['json']['code'] ?? -1) === 0, '超管带 CSRF 创建角色 201', 'status=' . $r['status']);
    if (isset($r['json']['data']['role_id'])) {
        $createdRoleIds[] = (int) $r['json']['data']['role_id'];
    }
    $roleAudit = Db::table('audit_log')->where('action', 'role.create')->where('object_type', 'role')->order('audit_id', 'desc')->find();
    cAssert($roleAudit !== null && (int) $roleAudit['actor_id'] === (int) $superAdmin['admin_id'], '角色创建写审计（含超管 actor_id）');

    // 7. 审计查询与脱敏
    $r = httpCall('GET', $base . '/adminapi/audit-logs?page=1&page_size=20&action=role.create', null, ['Cookie' => $superCookie]);
    cAssert($r['status'] === 200 && ($r['json']['data']['total'] ?? 0) >= 1, '审计查询接口 200 返回列表');
    cAssert(!str_contains($r['body'], 'P1aHttp#Super123'), '审计查询响应不含明文密码');

    // 8. 登录失败与锁定
    for ($i = 0; $i < 5; $i++) {
        $fail = httpCall('POST', $base . '/adminapi/auth/login', ['username' => $editorName, 'password' => 'wrong']);
        if ($i === 0) {
            cAssert($fail['status'] === 401 && ($fail['json']['code'] ?? 0) === 40101, '错误密码 401/40101', 'status=' . $fail['status']);
        }
    }
    $locked = httpCall('POST', $base . '/adminapi/auth/login', ['username' => $editorName, 'password' => 'P1aHttp#Editor123']);
    cAssert($locked['status'] === 429 && ($locked['json']['code'] ?? 0) === 42901, '连续失败锁定 429/42901', 'status=' . $locked['status']);

    // 9. 登出需 CSRF，登出后 401
    $r = httpCall('POST', $base . '/adminapi/auth/logout', null, ['Cookie' => $superCookie]);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40303, '登出缺少 CSRF 403/40303');
    $r = httpCall('POST', $base . '/adminapi/auth/logout', null, $superHeaders);
    cAssert($r['status'] === 200 && ($r['json']['code'] ?? -1) === 0 && array_key_exists('data', $r['json']) && $r['json']['data'] === null, '登出成功 data=null');
    $r = httpCall('GET', $base . '/adminapi/auth/me', null, ['Cookie' => $superCookie]);
    cAssert($r['status'] === 401 && ($r['json']['code'] ?? 0) === 40101, '登出后 Session 失效 401/40101');
} catch (Throwable $e) {
    cAssert(false, '验收脚本异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    // 清理测试数据（审计只追加保留）
    try {
        if ($createdAdminIds !== []) {
            Db::table('admin_session')->whereIn('admin_id', $createdAdminIds)->delete();
            Db::table('admin_profile')->whereIn('admin_id', $createdAdminIds)->delete();
            Db::table('user_role')->whereIn('admin_id', $createdAdminIds)->delete();
        }
        Db::table('admin_login_attempt')->whereLike('username', "p1a_http_%_{$suffix}%")->delete();
        Db::table('admin_user')->whereLike('username', "p1a_http_%_{$suffix}%")->delete();
        if ($createdRoleIds !== []) {
            Db::table('role_category')->whereIn('role_id', $createdRoleIds)->delete();
            Db::table('role_permission')->whereIn('role_id', $createdRoleIds)->delete();
            Db::table('user_role')->whereIn('role_id', $createdRoleIds)->delete();
        }
        $extraRoles = Db::table('role')->whereLike('name', "p1a_http_%_{$suffix}%")->column('role_id');
        if ($extraRoles !== []) {
            Db::table('role_permission')->whereIn('role_id', $extraRoles)->delete();
            Db::table('role')->whereIn('role_id', $extraRoles)->delete();
        }
        // 兜底清理脚本内异常提前生成的角色
        Db::table('role')->whereLike('name', "p1a_http_%_{$suffix}%")->delete();
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "p1a_auth HTTP 验收: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
