<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_resource HTTP 验收脚本
 * 覆盖：权限/CSRF、资源 CRUD、数据范围越权、分类标签接口、发布与任务重试、审计查询。
 * 前置：已执行 php think db:migrate && php think db:seed，且服务已启动（php think run -H 127.0.0.1 -p 8899）
 * 用法：cd server && php tests/resource/acceptance_resource.php [http://127.0.0.1:8899]
 */

require __DIR__ . '/../bootstrap.php';

use app\service\CategoryService;
use app\service\RbacService;
use app\service\TagService;
use app\support\AdminSeedData;
use think\facade\Db;

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8899', '/');
$passed = 0;
$failed = 0;

function httpCall(string $method, string $url, ?array $json = null, array $headers = [], ?string $rawBody = null): array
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
    if ($rawBody !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
    } elseif ($json !== null) {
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
    ];
}

$suffix = bin2hex(random_bytes(4));
$createdAdminIds = [];
$createdRoleIds = [];
$categoryIds = [];
$tagIds = [];
$resourceIds = [];

try {
    $rbac = new RbacService();
    $categoryService = new CategoryService();
    $tagService = new TagService();

    $category = $categoryService->create([
        'name'   => "验收分类-{$suffix}",
        'slug'   => "acc-cat-{$suffix}",
        'sort'   => 1,
        'status' => 'active',
    ], 0);
    $categoryIds[] = (int) $category['category_id'];
    $categoryId = (int) $category['category_id'];

    $tag = $tagService->create([
        'name'   => "验收标签-{$suffix}",
        'slug'   => "acc-tag-{$suffix}",
        'status' => 'active',
    ], 0);
    $tagIds[] = (int) $tag['tag_id'];

    $allPerms = AdminSeedData::permissionCodes();
    $superRole = $rbac->createRole([
        'name'        => "p1a_res_super_role_{$suffix}",
        'permissions' => $allPerms,
        'data_scope'  => 'all',
    ], 0);
    $createdRoleIds[] = (int) $superRole['role_id'];

    $editorRole = $rbac->createRole([
        'name'        => "p1a_res_editor_role_{$suffix}",
        'permissions' => ['resource.view', 'resource.edit'],
        'data_scope'  => 'self',
    ], 0);
    $createdRoleIds[] = (int) $editorRole['role_id'];

    $catRole = $rbac->createRole([
        'name'         => "p1a_res_cat_role_{$suffix}",
        'permissions'  => ['resource.view', 'resource.edit'],
        'data_scope'   => 'category',
        'category_ids' => [$categoryId],
    ], 0);
    $createdRoleIds[] = (int) $catRole['role_id'];

    $reviewerRole = $rbac->createRole([
        'name'        => "p1a_res_reviewer_role_{$suffix}",
        'permissions' => ['resource.view', 'resource.publish'],
        'data_scope'  => 'all',
    ], 0);
    $createdRoleIds[] = (int) $reviewerRole['role_id'];

    $superName = "p1a_res_super_{$suffix}";
    $editorName = "p1a_res_editor_{$suffix}";
    $editor2Name = "p1a_res_editor2_{$suffix}";
    $catName = "p1a_res_cat_{$suffix}";
    $reviewerName = "p1a_res_reviewer_{$suffix}";
    $password = 'P1aRes#Pass123';

    foreach ([
        [$superName, (int) $superRole['role_id']],
        [$editorName, (int) $editorRole['role_id']],
        [$editor2Name, (int) $editorRole['role_id']],
        [$catName, (int) $catRole['role_id']],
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
    $editor2Login = loginUser($base, $editor2Name, $password);
    $catLogin = loginUser($base, $catName, $password);
    $reviewerLogin = loginUser($base, $reviewerName, $password);
    cAssert($superLogin['resp']['status'] === 200 && $editorLogin['resp']['status'] === 200, '测试账号登录成功');

    // 权限码回填校验
    $me = httpCall('GET', $base . '/adminapi/auth/me', null, ['Cookie' => $superLogin['headers']['Cookie']]);
    $adminMe = $me['json']['data'] ?? [];
    cAssert(($me['status'] ?? 0) === 200 && in_array('resource.view', $adminMe['permissions'] ?? [], true), '/auth/me 返回 resource.view');
    cAssert(array_key_exists('category_ids', $adminMe), '/auth/me 返回 CurrentAdmin.category_ids');
    $rolesOut = $adminMe['roles'] ?? [];
    cAssert(
        $rolesOut !== [] && array_key_exists('is_builtin', $rolesOut[0]) && array_key_exists('category_ids', $rolesOut[0]),
        'Role 返回 is_builtin 与 category_ids'
    );

    // 1. 创建资源：无 CSRF 403/40303；带 CSRF 201
    // P1 修复：assets 必须来自上传回调，先通过 HTTP 完成签名 -> 直传 -> 回调
    $assetContent = 'acceptance-resource-asset-' . $suffix;
    $assetSize = strlen($assetContent);
    $assetHash = hash('sha256', $assetContent);
    $assetSig = httpCall('POST', $base . '/adminapi/uploads/signature', [
        'filename'        => 'main.pdf',
        'content_type'    => 'application/pdf',
        'size_bytes'      => $assetSize,
        'checksum_sha256' => $assetHash,
        'provider'        => 'local',
    ], $editorLogin['headers']);
    $assetKey = (string) ($assetSig['json']['data']['storage_key'] ?? '');
    $assetUploadUrl = (string) ($assetSig['json']['data']['upload_url'] ?? '');
    $assetPut = httpCall('PUT', $base . $assetUploadUrl, null, array_merge($editorLogin['headers'], [
        'Content-Type' => 'application/octet-stream',
    ]), $assetContent);
    $assetCb = httpCall('POST', $base . '/adminapi/uploads/callback', [
        'storage_key'     => $assetKey,
        'size_bytes'      => $assetSize,
        'checksum_sha256' => $assetHash,
        'mime_type'       => 'application/pdf',
    ], $editorLogin['headers']);
    cAssert(
        $assetKey !== ''
        && ($assetPut['status'] ?? 0) === 200
        && ($assetCb['status'] ?? 0) === 200
        && ($assetCb['json']['data']['status'] ?? '') === 'ready',
        '资源验收前置上传回调完成',
        'key=' . $assetKey . ', put=' . ($assetPut['status'] ?? 0) . ', cb=' . ($assetCb['status'] ?? 0)
    );
    $payload = [
        'type'         => 'document',
        'title'        => "验收资源-{$suffix}",
        'summary'      => 'HTTP 验收',
        'storage_kind' => 'hosted',
        'storage_key'  => $assetKey,
        'storage_provider' => 'local',
        'size_bytes'   => $assetSize,
        'access_mode'  => 'free',
        'price_cents'  => 0,
        'category_ids' => [$categoryId],
        'tag_ids'      => [(int) $tag['tag_id']],
        'extra'        => ['subtype' => 'info_gap'],
        'assets'       => [[
            'role'             => 'main',
            'storage_key'      => $assetKey,
            'storage_provider' => 'local',
            'format'           => 'pdf',
            'size_bytes'       => $assetSize,
            'checksum_sha256'  => $assetHash,
        ]],
    ];
    $r = httpCall('POST', $base . '/adminapi/resources', $payload, ['Cookie' => $editorLogin['headers']['Cookie']]);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40303, '创建资源缺少 CSRF 403/40303', 'status=' . $r['status']);

    $r = httpCall('POST', $base . '/adminapi/resources', $payload, $editorLogin['headers']);
    $resourceId = (int) ($r['json']['data']['resource_id'] ?? 0);
    if ($resourceId > 0) {
        $resourceIds[] = $resourceId;
    }
    cAssert($r['status'] === 201 && ($r['json']['code'] ?? -1) === 0 && $resourceId > 0, '创建资源 201', 'status=' . $r['status']);
    cAssert(($r['json']['data']['status'] ?? '') === 'draft' && ($r['json']['data']['category_ids'] ?? []) === [$categoryId], '创建资源返回 draft 与分类');
    cAssert(count($r['json']['data']['assets'] ?? []) === 1, '创建资源返回资产');

    // 2. 资源详情与 self 数据范围越权
    $r = httpCall('GET', $base . '/adminapi/resources/' . $resourceId, null, ['Cookie' => $editorLogin['headers']['Cookie']]);
    cAssert($r['status'] === 200 && (int) ($r['json']['data']['resource_id'] ?? 0) === $resourceId, '资源详情 200');
    $r = httpCall('GET', $base . '/adminapi/resources/' . $resourceId, null, ['Cookie' => $editor2Login['headers']['Cookie']]);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, 'self 范围其他编辑看详情 403/40301', 'status=' . $r['status']);

    // 3. category 数据范围
    $r = httpCall('GET', $base . '/adminapi/resources/' . $resourceId, null, ['Cookie' => $catLogin['headers']['Cookie']]);
    cAssert($r['status'] === 200, 'category 范围授权分类详情 200');

    $r = httpCall('POST', $base . '/adminapi/resources', [
        'type'         => 'document',
        'title'        => "未分类资源-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $editorLogin['headers']);
    $uncategorizedId = (int) ($r['json']['data']['resource_id'] ?? 0);
    if ($uncategorizedId > 0) {
        $resourceIds[] = $uncategorizedId;
    }
    cAssert($r['status'] === 201 && $uncategorizedId > 0, '创建未分类资源 201');
    $r = httpCall('GET', $base . '/adminapi/resources/' . $uncategorizedId, null, ['Cookie' => $catLogin['headers']['Cookie']]);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, 'category 范围未授权分类详情 403/40301', 'status=' . $r['status']);

    // 4. 列表筛选与排序白名单
    $r = httpCall('GET', $base . '/adminapi/resources?page=1&page_size=20&keyword=' . urlencode($suffix) . '&sort=resource_id:asc', null, ['Cookie' => $superLogin['headers']['Cookie']]);
    cAssert($r['status'] === 200 && ($r['json']['data']['total'] ?? 0) >= 2, '资源列表分页与筛选 200');
    $r = httpCall('GET', $base . '/adminapi/resources?sort=title:asc', null, ['Cookie' => $superLogin['headers']['Cookie']]);
    cAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001, '资源列表排序白名单外 422/40001', 'status=' . $r['status']);

    // 5. 更新资源与敏感改价
    $r = httpCall('PATCH', $base . '/adminapi/resources/' . $resourceId, ['title' => "验收资源改-{$suffix}"], $editorLogin['headers']);
    cAssert($r['status'] === 200 && ($r['json']['data']['title'] ?? '') === "验收资源改-{$suffix}", '更新资源 200');
    $r = httpCall('PATCH', $base . '/adminapi/resources/' . $resourceId, ['price_cents' => 100, 'confirm' => true], $editorLogin['headers']);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '无 resource.price 改价 403/40301', 'status=' . $r['status']);
    $r = httpCall('PATCH', $base . '/adminapi/resources/' . $resourceId, ['price_cents' => 100, 'is_paid' => true], $superLogin['headers']);
    cAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001, '改价缺少 confirm=true 422/40001', 'status=' . $r['status']);
    $r = httpCall('PATCH', $base . '/adminapi/resources/' . $resourceId, ['price_cents' => 100, 'is_paid' => true, 'confirm' => true], $superLogin['headers']);
    cAssert($r['status'] === 200 && ($r['json']['data']['price_cents'] ?? -1) === 100, '带权限与 confirm 改价 200');

    // 6. 发布与发布任务
    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/publish', ['channels' => ['h5']], $editorLogin['headers']);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '无 resource.publish 发布 403/40301', 'status=' . $r['status']);

    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/publish', ['channels' => ['h5', 'mp-weixin']], $reviewerLogin['headers']);
    cAssert(
        $r['status'] === 200 && ($r['json']['data']['resource']['status'] ?? '') === 'published'
        && count($r['json']['data']['tasks'] ?? []) === 2,
        '发布资源返回 PublishResult(resource+tasks) 200',
        'status=' . $r['status']
    );
    $taskId = (int) ($r['json']['data']['tasks'][0]['task_id'] ?? 0);

    $r = httpCall('GET', $base . '/adminapi/publish-tasks?resource_id=' . $resourceId, null, ['Cookie' => $reviewerLogin['headers']['Cookie']]);
    cAssert($r['status'] === 200 && ($r['json']['data']['total'] ?? 0) === 2, '发布任务列表 200');
    $r = httpCall('POST', $base . '/adminapi/publish-tasks/' . $taskId . '/retry', null, $reviewerLogin['headers']);
    cAssert($r['status'] === 409 && ($r['json']['code'] ?? 0) === 40902, '非 failed 任务重试 409/40902', 'status=' . $r['status']);

    // 7. 分类/标签接口与分类树
    $r = httpCall('GET', $base . '/adminapi/categories?page=1&page_size=20&parent_id=0', null, ['Cookie' => $superLogin['headers']['Cookie']]);
    cAssert($r['status'] === 200 && array_key_exists('list', $r['json']['data'] ?? []), '分类分页列表 200');
    $r = httpCall('GET', $base . '/adminapi/categories/tree', null, ['Cookie' => $superLogin['headers']['Cookie']]);
    cAssert($r['status'] === 200 && is_array($r['json']['data'] ?? null), '分类树接口 200');
    $r = httpCall('POST', $base . '/adminapi/categories', ['name' => "HTTP分类-{$suffix}"], $superLogin['headers']);
    if (isset($r['json']['data']['category_id'])) {
        $categoryIds[] = (int) $r['json']['data']['category_id'];
    }
    cAssert($r['status'] === 201 && ($r['json']['data']['status'] ?? '') === 'active', '创建分类 201');
    $r = httpCall('GET', $base . '/adminapi/tags?page=1&page_size=20&keyword=' . urlencode($suffix), null, ['Cookie' => $superLogin['headers']['Cookie']]);
    cAssert($r['status'] === 200 && ($r['json']['data']['total'] ?? 0) >= 1, '标签列表 200');

    // 8. 下架与审计
    $r = httpCall('POST', $base . '/adminapi/resources/' . $resourceId . '/offline', ['reason' => 'HTTP 验收下架'], $reviewerLogin['headers']);
    cAssert($r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'offline', '资源下架 200');

    $r = httpCall('GET', $base . '/adminapi/audit-logs?page=1&page_size=20&action=resource.create&object_id=' . $resourceId, null, ['Cookie' => $superLogin['headers']['Cookie']]);
    cAssert($r['status'] === 200 && ($r['json']['data']['total'] ?? 0) >= 1, '审计查询 resource.create 200');
    $r = httpCall('GET', $base . '/adminapi/audit-logs?page=1&page_size=20&action=resource.publish&object_id=' . $resourceId, null, ['Cookie' => $superLogin['headers']['Cookie']]);
    cAssert($r['status'] === 200 && ($r['json']['data']['total'] ?? 0) >= 1, '审计查询 resource.publish 200');
    $r = httpCall('GET', $base . '/adminapi/audit-logs?action=resource.create', null, ['Cookie' => $editorLogin['headers']['Cookie']]);
    cAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '无 audit.view 查询审计 403/40301');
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
        if ($tagIds !== []) {
            Db::table('resource_tag_rel')->whereIn('tag_id', $tagIds)->delete();
            Db::table('resource_tag')->whereIn('tag_id', $tagIds)->delete();
        }
        if ($categoryIds !== []) {
            Db::table('resource_category_rel')->whereIn('category_id', $categoryIds)->delete();
            Db::table('role_category')->whereIn('category_id', $categoryIds)->delete();
            Db::table('resource_category')->whereIn('category_id', array_reverse($categoryIds))->delete();
        }
        if ($createdAdminIds !== []) {
            Db::table('admin_session')->whereIn('admin_id', $createdAdminIds)->delete();
            Db::table('admin_profile')->whereIn('admin_id', $createdAdminIds)->delete();
            Db::table('user_role')->whereIn('admin_id', $createdAdminIds)->delete();
        }
        Db::table('admin_login_attempt')->whereLike('username', "p1a_res_%_{$suffix}%")->delete();
        Db::table('admin_user')->whereLike('username', "p1a_res_%_{$suffix}%")->delete();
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

echo PHP_EOL . "p1a_resource HTTP 验收: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
