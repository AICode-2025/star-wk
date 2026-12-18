<?php
declare(strict_types=1);

/**
 * 阶段 1B · 后端第三批补口静态契约核对（无需 PHP 框架/数据库）
 * 覆盖：付费资源列表/详情可见性、has_entitlement/requires_entitlement、purchase（iOS 隐藏提示）、
 *       可选 JWT、download-url 付费权益校验（401/40101、422/42201）、会员通配/单资源/过期判定。
 * 用法：php server/tests/p1b2c/static_contract_checks.php
 */

$serverDir = dirname(__DIR__, 2);
$repoDir = dirname($serverDir, 1);
$passed = 0;
$failed = 0;

function p1b2cAssert(bool $cond, string $name, string $detail = ''): void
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

function p1b2cRead(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

function p1b2cHasAll(string $src, array $needles): bool
{
    foreach ($needles as $needle) {
        if (!str_contains($src, $needle)) {
            return false;
        }
    }

    return true;
}

foreach ([
    '/app/support/UserContext.php',
    '/app/api/controller/BaseController.php',
    '/app/service/PublicResourceService.php',
    '/app/service/EntitlementService.php',
    '/app/service/DownloadService.php',
] as $file) {
    p1b2cAssert(is_file($serverDir . $file), "存在文件 {$file}");
}

$userCtx = p1b2cRead($serverDir . '/app/support/UserContext.php');
$baseCtrl = p1b2cRead($serverDir . '/app/api/controller/BaseController.php');
$publicSvc = p1b2cRead($serverDir . '/app/service/PublicResourceService.php');
$entSvc = p1b2cRead($serverDir . '/app/service/EntitlementService.php');
$downloadSvc = p1b2cRead($serverDir . '/app/service/DownloadService.php');
$route = p1b2cRead($serverDir . '/route/app.php');
$openapi = p1b2cRead($repoDir . '/openapi.yaml');
$readme = p1b2cRead($repoDir . '/contracts/README.md');
$openapiVersion = '';
if (preg_match('/^  version:\s*(\d+\.\d+\.\d+(?:-stage\d+)?)\s*$/m', $openapi, $versionMatch) === 1) {
    $openapiVersion = $versionMatch[1];
}
$readmeOpenapiVersion = '';
foreach (explode("\n", $readme) as $readmeLine) {
    if (str_starts_with($readmeLine, '| `../openapi.yaml`')) {
        if (preg_match('/`(\d+\.\d+\.\d+(?:-stage\d+)?)`/', $readmeLine, $readmeMatch) === 1) {
            $readmeOpenapiVersion = $readmeMatch[1];
        }
        break;
    }
}
p1b2cAssert(
    $openapiVersion !== '' && $openapiVersion === $readmeOpenapiVersion,
    'openapi.yaml 版本与 contracts/README.md 一致',
    $openapiVersion !== '' ? $openapiVersion : '缺失'
);

$routeLines = array_map('trim', explode("\n", $route));
foreach ([
    "Route::get('api/resources', '\\app\\api\\controller\\Resource@index');",
    "Route::get('api/resources/<resource_id>', '\\app\\api\\controller\\Resource@show');",
    "Route::get('api/resources/<resource_id>/download-url', '\\app\\api\\controller\\Resource@downloadUrl');",
] as $expected) {
    p1b2cAssert(in_array($expected, $routeLines, true), "路由保持公开且未挂 ApiAuth: {$expected}");
}

p1b2cAssert(
    str_contains($userCtx, 'public static function optional(Request $request): ?array')
    && str_contains($userCtx, "if (trim((string) \$request->header('authorization', '')) === '')")
    && str_contains($userCtx, 'return null;')
    && str_contains($userCtx, 'return self::ensure($request);'),
    'UserContext::optional 支持可选 JWT'
);
p1b2cAssert(
    p1b2cHasAll($baseCtrl, ['PurchaseGuidance::fromRequest($request)', 'UserContext::optional($request)'])
    && p1b2cHasAll($baseCtrl, ["'platform'", "'channel'", "'os'", "'purchase'", "'user_id'"]),
    'BaseController::viewer 解析端/OS/purchase 与可选 JWT 用户'
);

p1b2cAssert(
    !str_contains($publicSvc, 'publicQuery($viewer, true)')
    && !str_contains($publicSvc, 'freeOnly')
    && !str_contains($publicSvc, "where('access_mode', 'free')"),
    '资源查询已移除仅免费限制（付费资源按契约可见）'
);
p1b2cAssert(
    substr_count($publicSvc, '$this->publicQuery($viewer)') >= 3
    && substr_count($publicSvc, '->hydrateList($rows, $viewer)') === 2
    && str_contains($publicSvc, '->hydrateList([$row], $viewer)[0]'),
    'list/search/detail 均走付费可见查询并按当前用户计算权益'
);
p1b2cAssert(
    p1b2cHasAll($publicSvc, [
        '(new EntitlementService())->entitledResourceIds($userId, $ids)',
        'array_fill_keys($entitledIds, true)',
        'isset($entitledSet[$id])',
    ]),
    '列表批量查询有效权益'
);
p1b2cAssert(
    p1b2cHasAll($publicSvc, [
        "'requires_entitlement' => \$requiresEntitlement",
        "'has_entitlement'      => \$hasValidEntitlement",
        "\$paidAccess = \$accessMode !== 'free' || \$isPaid;",
        '$requiresEntitlement = $paidAccess && !$hasValidEntitlement;',
    ]),
    'requires_entitlement/has_entitlement 动态计算'
);
p1b2cAssert(
    p1b2cHasAll($publicSvc, [
        'use app\\support\\PurchaseGuidance;',
        "\$item['purchase'] = \$viewer['purchase'] ?? PurchaseGuidance::forContext(",
    ]),
    '详情返回 purchase（含 iOS 小程序隐藏提示）'
);

$formatBlock = substr(
    $publicSvc,
    (int) strpos($publicSvc, 'private function formatListItem'),
    (int) strpos($publicSvc, 'private function detailCategories') - (int) strpos($publicSvc, 'private function formatListItem')
);
$formatReturn = substr($formatBlock, (int) strrpos($formatBlock, 'return ['));
$forbiddenOutput = true;
foreach (["'storage_key'", "'bucket'", "'region'", "'checksum_sha256'", "'preview_key'", "'extra'", "'source_type'", "'source_ref'", "'admin_id'", "'username'"] as $key) {
    if (str_contains($formatReturn, $key)) {
        $forbiddenOutput = false;
    }
}
p1b2cAssert($forbiddenOutput, '资源列表/详情输出不含敏感字段');

$entBlock = substr(
    $entSvc,
    (int) strpos($entSvc, 'public function hasValidResourceEntitlement'),
    (int) strpos($entSvc, 'private function optionalDate') - (int) strpos($entSvc, 'public function hasValidResourceEntitlement')
);
p1b2cAssert(
    p1b2cHasAll($entBlock, [
        'public function hasValidResourceEntitlement(int $userId, int $resourceId): bool',
        'public function entitledResourceIds(int $userId, array $resourceIds): array',
        'return $this->entitledResourceIds($userId, [$resourceId]) !== [];',
    ]),
    'EntitlementService 提供有效权益判定'
);
p1b2cAssert(
    p1b2cHasAll($entBlock, [
        "->where('user_id', \$userId)",
        "->where('status', 'active')",
        "whereRaw('(`expire_at` IS NULL OR `expire_at` > ?)', [\$now])",
        "->whereIn('resource_id', \$ids)",
    ]) && !str_contains($entBlock, '`resource_id` = 0 AND `source_type` = ?'),
    '权益判定覆盖 active/未过期/显式逐资源（MEMBER-03 无全域通配）'
);
p1b2cAssert(
    !str_contains($entBlock, "'entitlement_id'")
    && !str_contains($entBlock, "'granted_at'")
    && !str_contains($entBlock, "'source_id'")
    && str_contains($entBlock, "->column('resource_id')"),
    '权益查询只返回资源 ID/布尔结果，不泄露内部字段'
);

$downloadBlock = substr(
    $downloadSvc,
    (int) strpos($downloadSvc, 'public function publicDownloadUrl'),
    (int) strpos($downloadSvc, 'public function adminDownloadUrl') - (int) strpos($downloadSvc, 'public function publicDownloadUrl')
);
p1b2cAssert(
    p1b2cHasAll($downloadBlock, [
        '401, 40101',
        '422, 42201',
        '422, 42202',
        '404, 40401',
        'new EntitlementService())->hasValidResourceEntitlement($userId, $resourceId)',
        "(int) (\$viewer['user_id'] ?? 0)",
    ]),
    'download-url 付费未登录 401/40101、无权益 422/42201、有权益才签发'
);
p1b2cAssert(
    strpos($downloadBlock, '42202') < strpos($downloadBlock, '401, 40101')
    && strpos($downloadBlock, '401, 40101') < strpos($downloadBlock, '422, 42201')
    && strpos($downloadBlock, '422, 42201') < strpos($downloadBlock, 'resolveStorageKey'),
    '下载顺序：可见性 -> link_only -> 付费登录/权益 -> 文件就绪/签名'
);
p1b2cAssert(
    str_contains($downloadSvc, '409, 40902')
    && str_contains($downloadSvc, 'resolveStorageKey($row, null)')
    && str_contains($downloadSvc, "'expires_in' => \$ttl"),
    '免费 hosted、未就绪 409/40902、响应字段保持不变'
);
$issueBlock = substr(
    $downloadSvc,
    (int) strpos($downloadSvc, 'private function issueSignedUrl'),
    (int) strpos($downloadSvc, 'private function resolveTtl') - (int) strpos($downloadSvc, 'private function issueSignedUrl')
);
$issueReturn = substr($issueBlock, (int) strpos($issueBlock, 'return ['));
p1b2cAssert(
    !str_contains($issueReturn, "'storage_key'")
    && !str_contains($issueReturn, "'bucket'")
    && !str_contains($issueReturn, "'region'"),
    '签名下载响应不暴露 storage_key/bucket/region'
);

p1b2cAssert(
    p1b2cHasAll($openapi, [
        'version: ' . $openapiVersion,
        'has_entitlement:',
        'requires_entitlement:',
        'PurchaseGuidance:',
        'purchase_entry_visible',
        'ios_mp_weixin',
        '42201',
        '42202',
        '40101',
        '付费资源（`access_mode` 为 `membership`/`single_purchase`/`both`）：未登录返回 `401/40101`',
    ]),
    "openapi {$openapiVersion} 与实现口径一致"
);

echo PHP_EOL . "p1b2c 静态契约核对: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
