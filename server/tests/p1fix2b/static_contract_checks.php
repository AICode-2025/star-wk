<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 第三批静态契约核对（无需 PHP 框架/数据库）
 * 覆盖：签名下载路由/错误码/TTL、本地 mock 签名、upload_record 迁移与回调、资产 422/42204、
 *       setting 白名单 fail-closed/42203/审计、权益筛选与排序。
 * 用法：php server/tests/p1fix2b/static_contract_checks.php
 */

$serverDir = dirname(__DIR__, 2);
$passed = 0;
$failed = 0;

function s2bAssert(bool $cond, string $name, string $detail = ''): void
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

function s2bRead(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

$route = s2bRead($serverDir . '/route/app.php');
$perm = s2bRead($serverDir . '/app/middleware/AdminPermission.php');
$apiResource = s2bRead($serverDir . '/app/api/controller/Resource.php');
$apiDownload = s2bRead($serverDir . '/app/api/controller/Download.php');
$adminResource = s2bRead($serverDir . '/app/admin/controller/Resource.php');
$downloadService = s2bRead($serverDir . '/app/service/DownloadService.php');
$localStorage = s2bRead($serverDir . '/app/storage/LocalStorage.php');
$downloadConfig = s2bRead($serverDir . '/config/download.php');
$uploadService = s2bRead($serverDir . '/app/service/UploadService.php');
$resourceService = s2bRead($serverDir . '/app/service/ResourceService.php');
$publishService = s2bRead($serverDir . '/app/service/PublishService.php');
$linkWhitelist = s2bRead($serverDir . '/app/support/LinkWhitelist.php');
$settingService = s2bRead($serverDir . '/app/service/SettingService.php');
$entitlementController = s2bRead($serverDir . '/app/admin/controller/Entitlement.php');
$entitlementService = s2bRead($serverDir . '/app/service/EntitlementService.php');
$dbSeed = s2bRead($serverDir . '/app/command/DbSeed.php');

s2bAssert(
    str_contains($route, "api/resources/<resource_id>/download-url")
    && str_contains($route, "api/downloads/local")
    && str_contains($route, "resources/<resource_id>/download-url"),
    '路由注册 C 端下载、本地 mock 下载与管理端下载'
);
s2bAssert(
    str_contains($perm, 'adminapi/resources/\\d+/download-url')
    && str_contains($perm, "'resource.view'"),
    '管理端下载路由映射 resource.view 权限'
);
s2bAssert(
    str_contains($apiResource, 'function downloadUrl') && str_contains($adminResource, 'function downloadUrl'),
    'C 端与管理端 Resource 控制器提供 downloadUrl'
);
s2bAssert(
    str_contains($apiDownload, 'function local') && str_contains($apiDownload, 'application/octet-stream'),
    '本地 mock 下载控制器返回二进制流'
);

s2bAssert(
    str_contains($downloadService, '422, 42201') && str_contains($downloadService, '422, 42202')
    && str_contains($downloadService, '409, 40902') && str_contains($downloadService, '404, 40401'),
    '下载服务覆盖 42201/42202/40902/40401 错误码'
);
s2bAssert(
    str_contains($downloadService, '403, 40304') && str_contains($downloadService, '403, 40301'),
    '本地 mock 下载覆盖 40304（非法/过期）与 40301（非本地）'
);
s2bAssert(
    str_contains($downloadService, "'upload_record'")
    && str_contains($downloadService, "where('role', 'main')")
    && str_contains($downloadService, "'asset_id'"),
    '下载服务按 upload_record ready + role=main 资产判定就绪并支持 asset_id'
);
s2bAssert(
    str_contains($downloadConfig, 'DOWNLOAD_URL_TTL')
    && str_contains($downloadConfig, '60') && str_contains($downloadConfig, '900') && str_contains($downloadConfig, '300'),
    '下载配置默认 300s 且范围 60–900s'
);
s2bAssert(
    str_contains($localStorage, 'validateToken')
    && str_contains($localStorage, '/api/downloads/local?token=')
    && !str_contains($localStorage, "return rtrim(\$this->urlPrefix, '/') . '/' . ltrim(\$key, '/');"),
    'LocalStorage::url 改为短期签名并校验，不再直接返回存储路径'
);

$migration = s2bRead($serverDir . '/database/migrations/20261216_0007_create_upload_record.sql');
s2bAssert($migration !== '', '存在 upload_record 幂等迁移 0007');
s2bAssert(
    str_contains($migration, 'CREATE TABLE IF NOT EXISTS `upload_record`')
    && str_contains($migration, 'uk_upload_record_storage_key')
    && str_contains($migration, 'idx_upload_record_checksum_status')
    && str_contains($migration, 'idx_upload_record_uploaded_by'),
    'upload_record 表含唯一键与约定索引'
);
s2bAssert(
    str_contains($migration, 'callback_at') && str_contains($migration, 'storage_provider')
    && str_contains($migration, 'original_name') && str_contains($migration, 'uploaded_by')
    && str_contains($migration, 'INSERT IGNORE INTO `schema_migrations`'),
    'upload_record 字段按 data dictionary 第 27 节并登记 schema_migrations'
);
s2bAssert(
    !str_contains($migration, '`app_id`') && !str_contains($migration, '`tenant_id`'),
    'upload_record 迁移不含 app_id/tenant_id'
);

s2bAssert(
    str_contains($uploadService, "'upload_record'")
    && str_contains($uploadService, "'upload_id'")
    && str_contains($uploadService, '409, 40901')
    && str_contains($uploadService, 'findUploadRecord'),
    '上传回调写 upload_record(status=ready) 返回 upload_id，同 key 同内容幂等、不同内容 409'
);
s2bAssert(
    str_contains($uploadService, 'function getVerifiedUpload') && str_contains($uploadService, 'findUploadRecord'),
    'getVerifiedUpload 以 upload_record ready 记录为准'
);
s2bAssert(
    str_contains($resourceService, '42204')
    && str_contains($resourceService, "failField('assets'")
    && str_contains($resourceService, "failField('assets.status'"),
    '资源 assets 校验失败返回 422/42204（fields.assets），拒绝内联 status'
);

s2bAssert(
    str_contains($linkWhitelist, 'SettingService')
    && str_contains($linkWhitelist, '422, 42203')
    && str_contains($linkWhitelist, '422, 40001')
    && str_contains($linkWhitelist, 'link_url')
    && !str_contains($linkWhitelist, "config('link.domain_whitelist'"),
    '外链白名单以 setting 为真源（fail-closed），错误码 42203/40001 且校验 extra.link_url'
);
s2bAssert(
    str_contains($settingService, 'link_domain_whitelist')
    && str_contains($settingService, "'setting.update'")
    && str_contains($settingService, "+ 1"),
    'setting 白名单配置递增 version 并写 setting.update 审计'
);
s2bAssert(
    str_contains($dbSeed, 'link_domain_whitelist') && str_contains($dbSeed, "'json'"),
    'db:seed 可按幂等只补缺写入 link_domain_whitelist（JSON 数组）'
);
s2bAssert(
    str_contains($publishService, 'LinkWhitelist::fromSetting()')
    && str_contains($resourceService, 'LinkWhitelist::fromSetting()'),
    '创建/更新/发布统一走 setting 白名单'
);

s2bAssert(
    str_contains($entitlementController, "'source_id'")
    && str_contains($entitlementController, "'granted_from'") && str_contains($entitlementController, "'granted_to'")
    && str_contains($entitlementController, "'expire_from'") && str_contains($entitlementController, "'expire_to'")
    && str_contains($entitlementController, "'expire_at'"),
    '权益控制器补齐 source_id/时间范围筛选与 expire_at 排序白名单'
);
s2bAssert(
    str_contains($entitlementService, "where('source_id'")
    && str_contains($entitlementService, "where('granted_at'")
    && str_contains($entitlementService, "where('expire_at'")
    && str_contains($entitlementService, "'expire_at'      => 'expire_at'"),
    '权益服务实现 source_id/时间范围筛选与 expire_at 排序'
);

echo PHP_EOL . "p1fix2b 静态契约核对: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
