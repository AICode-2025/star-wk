<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 第二批 A 静态契约核对（无需 PHP 框架/数据库）
 * 核对：A-16 HTTP 路由与控制器、A-17 批量改价路由/权限/job 迁移、审计动作与双权限声明。
 * 用法：php server/tests/p1fix2a/static_contract_checks.php
 */

$serverDir = dirname(__DIR__, 2);
$passed = 0;
$failed = 0;

function s2aAssert(bool $cond, string $name, string $detail = ''): void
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

$routeSource = (string) file_get_contents($serverDir . '/route/app.php');
$controllerDir = $serverDir . '/app/admin/controller';
$resourceController = is_file($controllerDir . '/Resource.php')
    ? (string) file_get_contents($controllerDir . '/Resource.php')
    : '';
$batchJobController = is_file($controllerDir . '/BatchJob.php')
    ? (string) file_get_contents($controllerDir . '/BatchJob.php')
    : '';
$permissionSource = (string) file_get_contents($serverDir . '/app/middleware/AdminPermission.php');
$resourceService = (string) file_get_contents($serverDir . '/app/service/ResourceService.php');
$batchServicePath = $serverDir . '/app/service/BatchPricingService.php';
$batchService = is_file($batchServicePath) ? (string) file_get_contents($batchServicePath) : '';

s2aAssert(
    str_contains($routeSource, "resources/<resource_id>/takedown-pending")
    && str_contains($routeSource, "resources/<resource_id>/takedown'"),
    '路由注册侵权临时下架与确认下架'
);
s2aAssert(
    str_contains($routeSource, "resources/batch-pricing")
    && str_contains($routeSource, "batch-jobs'")
    && str_contains($routeSource, "batch-jobs/<job_id>")
    && str_contains($routeSource, "retry-failed"),
    '路由注册批量改价与 batch-jobs 查询/重试'
);
s2aAssert(
    str_contains($resourceController, 'function takedownPending')
    && str_contains($resourceController, 'function takedown')
    && str_contains($resourceController, 'function batchPricing'),
    'Resource 控制器提供 takedownPending/takedown/batchPricing'
);
s2aAssert(
    str_contains($batchJobController, 'function index')
    && str_contains($batchJobController, 'function show')
    && str_contains($batchJobController, 'function retryFailed'),
    'BatchJob 控制器提供 index/show/retryFailed'
);
s2aAssert(
    str_contains($permissionSource, 'takedown-pending') && str_contains($permissionSource, 'resource.takedown'),
    '权限中间件映射侵权下架为 resource.takedown'
);
s2aAssert(
    str_contains($permissionSource, 'batch-pricing')
    && str_contains($permissionSource, 'batch-jobs')
    && str_contains($permissionSource, 'ROUTE_EXTRA_PERMISSIONS'),
    '权限中间件映射批量改价/batch-jobs 并声明附加 resource.price 权限'
);
s2aAssert(
    str_contains($resourceService, "'resource.takedown_pending'")
    && str_contains($resourceService, "'resource.takedown'")
    && str_contains($resourceService, 'revoked_entitlement_count'),
    '侵权下架服务写审计 resource.takedown_pending/resource.takedown 且返回撤销数量'
);
s2aAssert(
    $batchService !== ''
    && str_contains($batchService, "'resource.batch_price'")
    && str_contains($batchService, "'batch_resource_pricing'")
    && str_contains($batchService, "'resource.update'"),
    '批量改价服务写 resource.batch_price 与逐条 resource.update 审计'
);

$migrationPath = $serverDir . '/database/migrations/20261216_0006_create_job_tables.sql';
$migration = is_file($migrationPath) ? (string) file_get_contents($migrationPath) : '';
s2aAssert($migration !== '', '存在 job/job_item 迁移文件 20261216_0006_create_job_tables.sql');
s2aAssert(
    str_contains($migration, 'CREATE TABLE IF NOT EXISTS `job`')
    && str_contains($migration, 'CREATE TABLE IF NOT EXISTS `job_item`'),
    '迁移使用 CREATE TABLE IF NOT EXISTS 创建 job/job_item'
);
s2aAssert(
    str_contains($migration, 'uk_job_item_job_resource')
    && str_contains($migration, '`job_id`, `resource_id`')
    && str_contains($migration, 'INSERT IGNORE INTO `schema_migrations`'),
    'job_item 含唯一键 (job_id, resource_id) 并登记 schema_migrations'
);
s2aAssert(
    !str_contains($migration, '`app_id`') && !str_contains($migration, '`tenant_id`'),
    'job/job_item 迁移不含 app_id/tenant_id 列'
);

echo PHP_EOL . "p1fix2a 静态契约核对: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
