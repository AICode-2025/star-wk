<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_upload HTTP 验收脚本
 * 覆盖：上传签名（local/CSRF/权限/类型拒绝）、PUT /uploads/local 二进制直传、
 *       回调校验与幂等、资源 assets 关联与 created_by、hosted/link_only 规则。
 * 前置：已执行 php think db:migrate && php think db:seed，且服务已启动（php think run -H 127.0.0.1 -p 8899）
 * 用法：cd server && php tests/upload/acceptance_upload.php [http://127.0.0.1:8899]
 */

require __DIR__ . '/../bootstrap.php';

use app\service\RbacService;
use think\facade\Db;

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8899', '/');
$passed = 0;
$failed = 0;

function upCall(string $method, string $url, ?array $json = null, array $headers = [], ?string $rawBody = null): array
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
    } elseif ($rawBody !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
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

function upAssert(bool $cond, string $name, string $detail = ''): void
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

function upCookieValue(array $setCookies, string $name): string
{
    foreach ($setCookies as $line) {
        if (preg_match('/^' . preg_quote($name, '/') . '=([^;]*)/', $line, $m)) {
            return $m[1];
        }
    }
    return '';
}

function upLogin(string $base, string $username, string $password): array
{
    $r = upCall('POST', $base . '/adminapi/auth/login', [
        'username' => $username,
        'password' => $password,
    ]);
    $setCookies = $r['headers']['set-cookie'] ?? [];
    if (is_string($setCookies)) {
        $setCookies = [$setCookies];
    }
    $session = upCookieValue($setCookies, 'ADMIN_SESSION');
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
$resourceIds = [];
$localKeys = [];
$localRoot = (string) (config('upload.local_root') ?: dirname(__DIR__, 2) . '/storage/uploads');

try {
    $rbac = new RbacService();
    $uploaderRole = $rbac->createRole([
        'name'        => "p1a_upload_editor_{$suffix}",
        'permissions' => ['resource.view', 'resource.edit', 'resource.price', 'resource.publish', 'audit.view'],
        'data_scope'  => 'all',
    ], 0);
    $createdRoleIds[] = (int) $uploaderRole['role_id'];
    $viewerRole = $rbac->createRole([
        'name'        => "p1a_upload_viewer_{$suffix}",
        'permissions' => ['resource.view'],
        'data_scope'  => 'all',
    ], 0);
    $createdRoleIds[] = (int) $viewerRole['role_id'];

    $password = 'P1aUpload#Pass123';
    $uploader = $rbac->createAdmin([
        'username' => "p1a_upload_editor_{$suffix}",
        'password' => $password,
        'role_ids' => [(int) $uploaderRole['role_id']],
    ], 0);
    $uploaderId = (int) $uploader['admin_id'];
    $createdAdminIds[] = $uploaderId;
    $viewer = $rbac->createAdmin([
        'username' => "p1a_upload_viewer_{$suffix}",
        'password' => $password,
        'role_ids' => [(int) $viewerRole['role_id']],
    ], 0);
    $createdAdminIds[] = (int) $viewer['admin_id'];

    $uploaderLogin = upLogin($base, "p1a_upload_editor_{$suffix}", $password);
    $viewerLogin = upLogin($base, "p1a_upload_viewer_{$suffix}", $password);
    upAssert($uploaderLogin['resp']['status'] === 200 && $viewerLogin['resp']['status'] === 200, '测试账号登录成功');

    $content = 'acceptance upload content ' . $suffix;
    $contentSize = strlen($content);
    $contentHash = hash('sha256', $content);
    $sigPayload = [
        'filename'     => 'acceptance.txt',
        'content_type' => 'text/plain',
        'size_bytes'   => $contentSize,
        'checksum_sha256' => $contentHash,
        'provider'     => 'local',
    ];

    // 1. 签名接口：CSRF、权限、类型拒绝
    $r = upCall('POST', $base . '/adminapi/uploads/signature', $sigPayload, [
        'Cookie' => $uploaderLogin['headers']['Cookie'],
    ]);
    upAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40303, '签名缺少 CSRF 403/40303', 'status=' . $r['status']);

    $r = upCall('POST', $base . '/adminapi/uploads/signature', $sigPayload, $viewerLogin['headers']);
    upAssert($r['status'] === 403 && ($r['json']['code'] ?? 0) === 40301, '无 resource.edit 请求签名 403/40301', 'status=' . $r['status']);

    $r = upCall('POST', $base . '/adminapi/uploads/signature', [
        'filename'     => 'evil.exe',
        'content_type' => 'application/x-msdownload',
        'size_bytes'   => 10,
        'provider'     => 'local',
    ], $uploaderLogin['headers']);
    upAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001, '非法扩展名签名 422/40001', 'status=' . $r['status']);

    $r = upCall('POST', $base . '/adminapi/uploads/signature', $sigPayload, $uploaderLogin['headers']);
    $sig = $r['json']['data'] ?? [];
    $storageKey = (string) ($sig['storage_key'] ?? '');
    upAssert(
        $r['status'] === 200 && ($r['json']['code'] ?? -1) === 0
        && ($sig['provider'] ?? '') === 'local'
        && ($sig['method'] ?? '') === 'PUT'
        && str_starts_with((string) ($sig['upload_url'] ?? ''), '/adminapi/uploads/local?storage_key='),
        'local 上传签名 200 且返回直传地址',
        'status=' . $r['status'] . ', key=' . $storageKey
    );

    // 2. PUT /uploads/local 二进制直传与幂等
    $r = upCall('PUT', $base . ($sig['upload_url'] ?? ''), null, array_merge($uploaderLogin['headers'], [
        'Content-Type' => 'application/octet-stream',
    ]), $content);
    if ($storageKey !== '') {
        $localKeys[] = $storageKey;
    }
    upAssert(
        $r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'ready'
        && (int) ($r['json']['data']['size_bytes'] ?? -1) === $contentSize
        && ($r['json']['data']['checksum_sha256'] ?? '') === $contentHash
        && ($r['json']['data']['storage_key'] ?? '') === $storageKey,
        'PUT /uploads/local 返回 UploadLocalResponse',
        'status=' . $r['status']
    );

    $rAgain = upCall('PUT', $base . ($sig['upload_url'] ?? ''), null, array_merge($uploaderLogin['headers'], [
        'Content-Type' => 'application/octet-stream',
    ]), $content);
    upAssert(
        $rAgain['status'] === 200 && ($rAgain['json']['data']['checksum_sha256'] ?? '') === $contentHash,
        'PUT /uploads/local 重复上传幂等'
    );

    // 3. 回调：成功、幂等、失败错误码
    $cbPayload = [
        'storage_key'     => $storageKey,
        'size_bytes'      => $contentSize,
        'checksum_sha256' => $contentHash,
        'mime_type'       => 'text/plain',
    ];
    $r = upCall('POST', $base . '/adminapi/uploads/callback', $cbPayload, $uploaderLogin['headers']);
    upAssert(
        $r['status'] === 200 && ($r['json']['code'] ?? -1) === 0
        && ($r['json']['data']['status'] ?? '') === 'ready'
        && ($r['json']['data']['dedup_hit'] ?? null) === false
        && array_key_exists('asset_id', $r['json']['data'] ?? []) && $r['json']['data']['asset_id'] === null,
        '上传回调 200 返回 ready/dedup_hit=false/asset_id=null',
        'status=' . $r['status']
    );
    $auditCount = (int) Db::table('audit_log')
        ->where('action', 'upload.callback')
        ->where('object_type', 'upload')
        ->where('object_id', $storageKey)
        ->count();
    upAssert($auditCount === 1, '回调写审计 upload.callback', 'count=' . $auditCount);

    $r = upCall('POST', $base . '/adminapi/uploads/callback', $cbPayload, $uploaderLogin['headers']);
    $auditCount2 = (int) Db::table('audit_log')
        ->where('action', 'upload.callback')
        ->where('object_id', $storageKey)
        ->count();
    upAssert(
        $r['status'] === 200 && ($r['json']['data']['checksum_sha256'] ?? '') === $contentHash && $auditCount2 === 1,
        '重复回调幂等返回既有结果且不重复登记'
    );

    $badSig = upCall('POST', $base . '/adminapi/uploads/signature', [
        'filename'        => 'bad.txt',
        'content_type'    => 'text/plain',
        'size_bytes'      => 5,
        'checksum_sha256' => hash('sha256', '12345'),
        'provider'        => 'local',
    ], $uploaderLogin['headers']);
    $badKey = (string) ($badSig['json']['data']['storage_key'] ?? '');
    $r = upCall('POST', $base . '/adminapi/uploads/callback', [
        'storage_key'     => $badKey,
        'size_bytes'      => 5,
        'checksum_sha256' => str_repeat('e', 64),
        'mime_type'       => 'text/plain',
    ], $uploaderLogin['headers']);
    upAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001, '回调校验和不一致 422/40001', 'status=' . $r['status']);

    $r = upCall('POST', $base . '/adminapi/uploads/callback', [
        'storage_key'     => 'uploads/20261216/' . str_repeat('f', 32) . '.txt',
        'size_bytes'      => 5,
        'checksum_sha256' => str_repeat('f', 64),
    ], $uploaderLogin['headers']);
    upAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40002, '回调未签名 key 422/40002', 'status=' . $r['status']);

    // 4. 资源 assets 关联、created_by、hosted/link_only
    $r = upCall('POST', $base . '/adminapi/resources', [
        'type'         => 'document',
        'title'        => "验收资产资源-{$suffix}",
        'storage_kind' => 'hosted',
        'storage_key'  => $storageKey,
        'size_bytes'   => $contentSize,
        'access_mode'  => 'free',
        'assets'       => [[
            'role'            => 'main',
            'storage_key'     => $storageKey,
            'storage_provider' => 'local',
            'format'          => 'txt',
            'size_bytes'      => $contentSize,
            'checksum_sha256' => $contentHash,
        ]],
    ], $uploaderLogin['headers']);
    $resourceId = (int) ($r['json']['data']['resource_id'] ?? 0);
    if ($resourceId > 0) {
        $resourceIds[] = $resourceId;
    }
    upAssert(
        $r['status'] === 201 && $resourceId > 0
        && ($r['json']['data']['created_by'] ?? null) === $uploaderId
        && count($r['json']['data']['assets'] ?? []) === 1
        && ($r['json']['data']['assets'][0]['status'] ?? '') === 'ready',
        '创建资源返回 created_by 与 assets',
        'status=' . $r['status']
    );

    $r = upCall('PATCH', $base . '/adminapi/resources/' . $resourceId, [
        'assets' => [[
            'role'             => 'package',
            'storage_key'      => $storageKey,
            'storage_provider' => 'local',
            'format'           => 'txt',
            'size_bytes'       => $contentSize,
            'checksum_sha256'  => $contentHash,
        ]],
    ], $uploaderLogin['headers']);
    upAssert(
        $r['status'] === 200 && count($r['json']['data']['assets'] ?? []) === 1
        && ($r['json']['data']['assets'][0]['role'] ?? '') === 'package',
        '更新资源 assets 全量替换'
    );

    $r = upCall('POST', $base . '/adminapi/resources', [
        'type'         => 'link',
        'title'        => "验收外链-{$suffix}",
        'storage_kind' => 'link_only',
        'size_bytes'   => 10,
        'access_mode'  => 'free',
    ], $uploaderLogin['headers']);
    upAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001, 'link_only size_bytes 非 0 拒绝 422/40001', 'status=' . $r['status']);
} catch (Throwable $e) {
    upAssert(false, '验收脚本异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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
        Db::table('admin_login_attempt')->whereLike('username', "p1a_upload_%_{$suffix}%")->delete();
        Db::table('admin_user')->whereIn('admin_id', $createdAdminIds)->delete();
        if ($createdRoleIds !== []) {
            Db::table('role_category')->whereIn('role_id', $createdRoleIds)->delete();
            Db::table('role_permission')->whereIn('role_id', $createdRoleIds)->delete();
            Db::table('role')->whereIn('role_id', $createdRoleIds)->delete();
        }
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
    foreach ($localKeys as $key) {
        $file = $localRoot . '/' . $key;
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

echo PHP_EOL . "p1a_upload HTTP 验收: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
