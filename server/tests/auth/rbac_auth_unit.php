<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_auth 单元/集成测试（直接调用 service + 数据库）
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/auth/rbac_auth_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\AuditService;
use app\service\AuthService;
use app\service\RbacService;
use app\support\AdminSeedData;
use think\facade\Db;

$passed = 0;
$failed = 0;

function tAssert(bool $cond, string $name, string $detail = ''): void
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

function expectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        tAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        tAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        tAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$username = "p1a_unit_{$suffix}";
$lockUser = "p1a_lock_{$suffix}";
$roleName = "p1a_role_{$suffix}";
$adminId = 0;
$roleId = 0;

try {
    $authService = new AuthService();
    $rbacService = new RbacService();
    $auditService = new AuditService();

    // 0. 迁移与种子前提
    $requiredTables = ['role', 'permission', 'role_permission', 'user_role', 'admin_session', 'admin_login_attempt', 'admin_profile', 'role_category'];
    $tables = array_map(
        fn ($row) => (string) array_values($row)[0],
        Db::query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')
    );
    tAssert(array_diff($requiredTables, $tables) === [], 'RBAC/会话表已迁移', 'missing=' . implode(',', array_diff($requiredTables, $tables)));
    tAssert(count(AdminSeedData::permissions()) > 0 && Db::table('permission')->count() >= count(AdminSeedData::permissions()), '权限种子存在');
    tAssert(Db::table('role')->where('name', AdminSeedData::ROLE_SUPER)->find() !== null, '内置超管角色种子存在');
    $permissionCodes = array_column(AdminSeedData::permissions(), 'perm_code');
    tAssert(in_array('setting.payment', $permissionCodes, true), 'setting.payment 权限点已定义');

    // 1. 角色创建与权限校验（含非法权限码）
    $role = $rbacService->createRole([
        'name' => $roleName,
        'description' => 'p1a_auth test role',
        'permissions' => ['admin.manage', 'role.manage', 'audit.view'],
        'data_scope' => 'all',
    ], 0);
    $roleId = (int) $role['role_id'];
    tAssert($roleId > 0 && $role['name'] === $roleName && $role['data_scope'] === 'all', '创建角色成功');
    tAssert($role['permissions'] === ['admin.manage', 'audit.view', 'role.manage'], '角色权限码回显', implode(',', $role['permissions']));

    expectBiz(
        fn () => $rbacService->createRole([
            'name' => $roleName . '_bad',
            'permissions' => ['not.exist'],
            'data_scope' => 'all',
        ], 0),
        422,
        40002,
        '创建角色非法权限码 422/40002'
    );

    // 2. 创建管理员
    $admin = $rbacService->createAdmin([
        'username' => $username,
        'password' => 'P1aAuth#Pass123',
        'display_name' => 'P1A 测试员',
        'role_ids' => [$roleId],
    ], 0);
    $adminId = (int) $admin['admin_id'];
    tAssert($adminId > 0 && $admin['username'] === $username, '创建管理员成功', "admin_id={$adminId}");
    tAssert($admin['role_ids'] === [$roleId], '管理员角色绑定正确');
    tAssert(!array_key_exists('password_hash', $admin) && !array_key_exists('password', $admin), '管理员响应不含密码/哈希');

    // 3. 登录成功
    $login = $authService->login($username, 'P1aAuth#Pass123', '127.0.0.1', 'p1a-auth-test');
    tAssert(strlen($login['token']) === 64 && strlen($login['csrf_token']) === 64, '登录签发 session 与 csrf token');
    tAssert(($login['admin']['admin_id'] ?? 0) === $adminId, '登录响应 admin 正确');
    tAssert(in_array('admin.manage', $login['admin']['permissions'] ?? [], true), '登录响应包含角色权限码');
    tAssert(($login['admin']['display_name'] ?? null) === 'P1A 测试员', '登录响应包含 display_name');

    // 4. Session 校验
    $ctx = $authService->authenticate($login['token'], '127.0.0.1', 'p1a-auth-test');
    tAssert(($ctx['admin']['admin_id'] ?? 0) === $adminId && $ctx['csrf_token'] === $login['csrf_token'], 'Session 校验成功');
    tAssert(($ctx['data_scope'] ?? '') === 'all', '数据范围 all 正确');

    expectBiz(fn () => $authService->authenticate('', '127.0.0.1', 'test'), 401, 40101, '无 Session 401/40101');
    expectBiz(fn () => $authService->authenticate(str_repeat('a', 64), '127.0.0.1', 'test'), 401, 40101, '伪造 Session 401/40101');

    // 过期 Session -> 40102
    $expiredToken = bin2hex(random_bytes(32));
    Db::table('admin_session')->insert([
        'session_id' => hash('sha256', $expiredToken),
        'admin_id' => $adminId,
        'csrf_token' => bin2hex(random_bytes(32)),
        'expires_at' => date('Y-m-d H:i:s', time() - 60),
    ]);
    expectBiz(fn () => $authService->authenticate($expiredToken, '127.0.0.1', 'test'), 401, 40102, '过期 Session 401/40102');

    // 5. 登录失败（不泄露账号存在）与锁定
    expectBiz(fn () => $authService->login($username, 'wrong-password', '127.0.0.1', 'test'), 401, 40101, '错误密码 401/40101');
    expectBiz(fn () => $authService->login("unknown_{$suffix}", 'wrong-password', '127.0.0.1', 'test'), 401, 40101, '不存在账号同样 401/40101');

    // 为锁定测试准备独立账号
    $lockAdmin = $rbacService->createAdmin([
        'username' => $lockUser,
        'password' => 'P1aLock#Pass123',
        'role_ids' => [$roleId],
    ], 0);
    $lockAdminId = (int) $lockAdmin['admin_id'];
    $newSessions = Db::table('admin_session')->where('admin_id', $lockAdminId)->count();

    for ($i = 0; $i < 5; $i++) {
        try {
            $authService->login($lockUser, 'bad-password', '127.0.0.2', 'test');
        } catch (BusinessException $e) {
            // 前 5 次均为 401
        }
    }
    expectBiz(fn () => $authService->login($lockUser, 'P1aLock#Pass123', '127.0.0.2', 'test'), 429, 42901, '连续失败 5 次后锁定 429/42901');
    $afterLockSessions = Db::table('admin_session')->where('admin_id', $lockAdminId)->count();
    tAssert($afterLockSessions === $newSessions, '锁定期间正确密码也不建立 Session');

    // 6. 权限与数据范围
    tAssert($rbacService->hasPermission($ctx, 'admin.manage') === true, 'hasPermission 命中');
    tAssert($rbacService->hasPermission($ctx, 'setting.payment') === false, 'hasPermission 未命中');
    tAssert($rbacService->canAccessCategory($ctx, 123) === true, '数据范围 all 可访问任意分类');

    $catRowId = (int) Db::table('resource_category')->insertGetId([
        'parent_id'  => 0,
        'name'       => "p1a_unit_cat_{$suffix}",
        'slug'       => "p1a-unit-cat-{$suffix}",
        'sort'       => 0,
        'status'     => 1,
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
    $catRole = $rbacService->createRole([
        'name' => $roleName . '_cat',
        'permissions' => ['resource.edit'],
        'data_scope' => 'category',
        'category_ids' => [$catRowId],
    ], 0);
    $catRoleId = (int) $catRole['role_id'];
    tAssert($catRole['category_ids'] === [$catRowId] && $catRole['is_builtin'] === false, '角色返回 category_ids/is_builtin');
    $catAdmin = $rbacService->createAdmin([
        'username' => $username . '_cat',
        'password' => 'P1aCat#Pass123',
        'role_ids' => [$catRoleId],
    ], 0);
    $catLogin = $authService->login($username . '_cat', 'P1aCat#Pass123', '127.0.0.1', 'test');
    tAssert($catLogin['admin']['data_scope'] === 'category', '数据范围 category 正确');
    tAssert($catLogin['admin']['category_ids'] === [$catRowId], 'CurrentAdmin 返回 category_ids');
    tAssert($rbacService->canAccessCategory($catLogin['admin'], $catRowId) === true, '指定分类命中');
    tAssert($rbacService->canAccessCategory($catLogin['admin'], $catRowId + 1) === false, '指定分类未命中拒绝');

    // 7. 审计落库与脱敏
    $auditService->write($adminId, 'test.sensitive', 'admin_user', '999', [
        'password' => 'PlainSecret#1',
        'phone' => '13800138000',
        'nested' => ['api_v3_key' => 'secret-key', 'keep' => 'ok'],
    ], [
        'password' => 'PlainSecret#2',
        'mobile' => '13900139000',
        'keep' => 'value',
    ], '127.0.0.1', 'p1a-test', 'req_test_p1a');
    $auditRow = Db::table('audit_log')->where('request_id', 'req_test_p1a')->find();
    tAssert($auditRow !== null && $auditRow['action'] === 'test.sensitive', '审计写入成功');
    $rawBefore = (string) ($auditRow['before_value'] ?? '');
    $rawAfter = (string) ($auditRow['after_value'] ?? '');
    tAssert(!str_contains($rawBefore, 'PlainSecret#1') && !str_contains($rawBefore, '13800138000') && !str_contains($rawBefore, 'secret-key'), '审计 before 敏感字段脱敏');
    tAssert(!str_contains($rawAfter, 'PlainSecret#2') && !str_contains($rawAfter, '13900139000') && str_contains($rawAfter, 'value'), '审计 after 敏感字段脱敏');

    $actions = Db::table('audit_log')->where('actor_id', $adminId)->column('action');
    tAssert(in_array('auth.login', $actions, true) && in_array('auth.login_failed', $actions, true), '登录/失败登录已写审计');

    $loginAudit = Db::table('audit_log')->where('actor_id', $adminId)->where('action', 'auth.login')->order('audit_id', 'desc')->find();
    tAssert($loginAudit !== null && !str_contains(json_encode($loginAudit, JSON_UNESCAPED_UNICODE), 'P1aAuth#Pass123'), '登录审计不含明文密码');

    $auditPage = $auditService->list(['actor_id' => $adminId, 'action' => 'auth.login'], 1, 20);
    tAssert(($auditPage['total'] ?? 0) >= 1 && count($auditPage['list']) >= 1, '审计查询接口返回数据');
    tAssert(array_key_exists('log_id', $auditPage['list'][0]) && array_key_exists('before', $auditPage['list'][0]), '审计查询字段映射 log_id/before');

    // 8. 登出
    $authService->logout(hash('sha256', $login['token']), $adminId);
    expectBiz(fn () => $authService->authenticate($login['token'], '127.0.0.1', 'test'), 401, 40101, '登出后 Session 失效 401/40101');
    $logoutAudit = Db::table('audit_log')->where('actor_id', $adminId)->where('action', 'auth.logout')->find();
    tAssert($logoutAudit !== null, '登出写审计');

    // 9. 种子幂等：连续执行两次 db:seed，行数与超管密码哈希不变
    $seedAdminUsername = trim((string) env('SEED_ADMIN_USERNAME', 'admin')) ?: 'admin';
    $hashBefore = (string) (Db::table('admin_user')->where('username', $seedAdminUsername)->value('password_hash') ?? '');
    $countsBefore = [
        'admin_user' => Db::table('admin_user')->count(),
        'role' => Db::table('role')->count(),
        'permission' => Db::table('permission')->count(),
        'role_permission' => Db::table('role_permission')->count(),
        'user_role' => Db::table('user_role')->count(),
    ];
    $serverRoot = dirname(__DIR__, 2);
    $cmd = 'cd ' . escapeshellarg($serverRoot) . ' && ' . escapeshellarg(PHP_BINARY) . ' think db:seed 2>&1';
    $out1 = [];
    $rc1 = 0;
    exec($cmd, $out1, $rc1);
    $out2 = [];
    $rc2 = 0;
    exec($cmd, $out2, $rc2);
    $countsAfter = [
        'admin_user' => Db::table('admin_user')->count(),
        'role' => Db::table('role')->count(),
        'permission' => Db::table('permission')->count(),
        'role_permission' => Db::table('role_permission')->count(),
        'user_role' => Db::table('user_role')->count(),
    ];
    $hashAfter = (string) (Db::table('admin_user')->where('username', $seedAdminUsername)->value('password_hash') ?? '');
    tAssert($rc1 === 0 && $rc2 === 0, 'db:seed 连续两次退出码 0', "rc1={$rc1}, rc2={$rc2}");
    tAssert($countsBefore === $countsAfter, 'db:seed 幂等（行数不变）', json_encode($countsAfter, JSON_UNESCAPED_UNICODE));
    tAssert($hashBefore !== '' && $hashBefore === $hashAfter, 'db:seed 不重置超管密码哈希');
    tAssert(str_contains(implode("\n", $out2), '[skip]'), 'db:seed 第二次输出 [skip]');

    // 10. 清理测试数据（审计只追加，保留）
    $cleanupAdmin = Db::table('admin_user')->whereLike('username', "p1a_%_{$suffix}%")->column('admin_id');
    if ($cleanupAdmin !== []) {
        Db::table('admin_session')->whereIn('admin_id', $cleanupAdmin)->delete();
        Db::table('admin_profile')->whereIn('admin_id', $cleanupAdmin)->delete();
        Db::table('user_role')->whereIn('admin_id', $cleanupAdmin)->delete();
    }
    Db::table('admin_login_attempt')->whereLike('username', "p1a_%_{$suffix}%")->delete();
    Db::table('admin_user')->whereLike('username', "p1a_%_{$suffix}%")->delete();
    $cleanupRoles = Db::table('role')->whereLike('name', "p1a_role_{$suffix}%")->column('role_id');
    if ($cleanupRoles !== []) {
        Db::table('role_category')->whereIn('role_id', $cleanupRoles)->delete();
        Db::table('role_permission')->whereIn('role_id', $cleanupRoles)->delete();
        Db::table('user_role')->whereIn('role_id', $cleanupRoles)->delete();
        Db::table('role')->whereIn('role_id', $cleanupRoles)->delete();
    }
    if (isset($catRowId) && $catRowId > 0) {
        Db::table('role_category')->where('category_id', $catRowId)->delete();
        Db::table('resource_category_rel')->where('category_id', $catRowId)->delete();
        Db::table('resource_category')->where('category_id', $catRowId)->delete();
    }
} catch (Throwable $e) {
    tAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

echo PHP_EOL . "p1a_auth 单元测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
