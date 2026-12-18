<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 第三批：外链白名单 setting 真源流程测试（service + 数据库）
 * 覆盖：setting.key=link_domain_whitelist fail-closed；写入递增 version 并写 setting.update 审计；
 *       extra.link_url 精确/通配校验、仅 http/https、缺失 422/40001、非法/未命中 422/42203；
 *       创建/更新/发布统一走 setting（不再依赖 env）。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p1fix2b/link_whitelist_setting_flow.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\PublishService;
use app\service\ResourceService;
use app\service\SettingService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function lwsAssert(bool $cond, string $name, string $detail = ''): void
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

function lwsExpectBiz(callable $fn, int $http, int $code, string $name, array $requiredFields = []): void
{
    try {
        $fn();
        lwsAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? []) : [];
        $hasFields = true;
        foreach ($requiredFields as $field) {
            if (!is_array($fields) || !array_key_exists($field, $fields)) {
                $hasFields = false;
            }
        }
        lwsAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasFields,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        lwsAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
$resourceIds = [];
$actorId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($actorId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$context = [
    'admin'           => ['admin_id' => $actorId, 'data_scope' => 'all'],
    'permissions'     => AdminSeedData::permissionCodes(),
    'active_role_ids' => [],
    'data_scope'      => 'all',
    'category_ids'    => [],
];

$originalSetting = Db::table('setting')->where('key', 'link_domain_whitelist')->find();
$settingService = new SettingService();

try {
    // 1. fail-closed：空配置拒绝全部外链
    $setEmpty = $settingService->setLinkDomainWhitelist([], $context);
    lwsAssert(($setEmpty['version'] ?? 0) >= 1, '写入空白名单成功（fail-closed 基线）');
    lwsAssert((new LinkWhitelist())->rules() === [], 'setting 为空时白名单规则为空（不读取 env）');

    lwsExpectBiz(
        fn () => (new ResourceService())->create([
            'type'         => 'link',
            'title'        => "p1fix2b-空白名单-{$suffix}",
            'storage_kind' => 'link_only',
            'access_mode'  => 'free',
            'extra'        => ['link_url' => 'https://example.com/s/1'],
        ], $context),
        422,
        42203,
        '空白名单拒绝外链创建 422/42203',
        ['extra.link_url']
    );
    lwsExpectBiz(
        fn () => (new ResourceService())->create([
            'type'         => 'link',
            'title'        => "p1fix2b-缺链-{$suffix}",
            'storage_kind' => 'link_only',
            'access_mode'  => 'free',
            'extra'        => ['link_code' => 'abcd'],
        ], $context),
        422,
        40001,
        '缺少 extra.link_url 返回 422/40001',
        ['extra.link_url']
    );

    // 2. 配置白名单：version 递增 + setting.update 审计
    $beforeVersion = (int) ($setEmpty['version'] ?? 0);
    $setAllowed = $settingService->setLinkDomainWhitelist(['example.com', '*.allowed.test'], $context);
    lwsAssert(
        (int) $setAllowed['version'] === $beforeVersion + 1,
        '白名单变更递增 setting.version',
        "before={$beforeVersion}, after=" . ($setAllowed['version'] ?? 'null')
    );
    $auditId = (int) Db::table('audit_log')
        ->where('action', 'setting.update')
        ->where('object_type', 'setting')
        ->where('object_id', 'link_domain_whitelist')
        ->order('audit_id', 'desc')
        ->value('audit_id');
    lwsAssert($auditId > 0, '白名单变更写入 setting.update 审计');

    $whitelist = new LinkWhitelist();
    lwsAssert(
        $whitelist->isHostAllowed('example.com')
        && $whitelist->isHostAllowed('a.allowed.test')
        && !$whitelist->isHostAllowed('allowed.test')
        && !$whitelist->isHostAllowed('evil-example.com'),
        'LinkWhitelist 从 setting 读取并支持精确/通配（不匹配裸域/仿冒域）'
    );

    // 3. 创建/更新走 setting
    lwsExpectBiz(
        fn () => (new ResourceService())->create([
            'type'         => 'link',
            'title'        => "p1fix2b-协议-{$suffix}",
            'storage_kind' => 'link_only',
            'access_mode'  => 'free',
            'extra'        => ['link_url' => 'ftp://example.com/s/1'],
        ], $context),
        422,
        42203,
        '非 http/https 外链返回 422/42203',
        ['extra.link_url']
    );

    $ok = (new ResourceService())->create([
        'type'         => 'link',
        'title'        => "p1fix2b-外链-{$suffix}",
        'storage_kind' => 'link_only',
        'access_mode'  => 'free',
        'extra'        => ['link_url' => 'https://example.com/s/abc', 'link_code' => '1234'],
    ], $context);
    $okId = (int) $ok['resource_id'];
    $resourceIds[] = $okId;
    lwsAssert($ok['storage_kind'] === 'link_only' && $ok['size_bytes'] === 0, '命中白名单外链创建成功');

    $wild = (new ResourceService())->create([
        'type'         => 'link',
        'title'        => "p1fix2b-通配-{$suffix}",
        'storage_kind' => 'link_only',
        'access_mode'  => 'free',
        'extra'        => ['link_url' => 'https://pan.allowed.test/s/xyz'],
    ], $context);
    $resourceIds[] = (int) $wild['resource_id'];
    lwsAssert($wild['storage_kind'] === 'link_only', '通配子域名外链创建成功');

    lwsExpectBiz(
        fn () => (new ResourceService())->update($okId, [
            'extra' => ['link_url' => 'https://evil.example.net/s/abc'],
        ], $context),
        422,
        42203,
        '更新为非白名单域名返回 422/42203',
        ['extra.link_url']
    );

    // 4. 发布前按当前 setting 重校验
    $settingService->setLinkDomainWhitelist([], $context);
    lwsExpectBiz(
        fn () => (new PublishService())->publish($okId, ['channels' => ['h5']], $context),
        422,
        42203,
        '发布 link_only 时按当前 setting 重校验，空白名单返回 422/42203',
        ['extra.link_url']
    );
    lwsAssert(
        (string) Db::table('resource')->where('resource_id', $okId)->value('status') === 'draft',
        '发布被拒后资源状态保持 draft'
    );
} catch (Throwable $e) {
    lwsAssert(false, '前置异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach ($resourceIds as $rid) {
        Db::table('resource_asset')->where('resource_id', $rid)->delete();
        Db::table('resource_channel')->where('resource_id', $rid)->delete();
        Db::table('resource_owner')->where('resource_id', $rid)->delete();
        Db::table('resource_category_rel')->where('resource_id', $rid)->delete();
        Db::table('resource_tag_rel')->where('resource_id', $rid)->delete();
        Db::table('resource')->where('resource_id', $rid)->delete();
    }
    if (is_array($originalSetting)) {
        Db::table('setting')->where('key', 'link_domain_whitelist')->update([
            'value'      => $originalSetting['value'],
            'type'       => $originalSetting['type'],
            'version'    => (int) $originalSetting['version'],
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    } else {
        Db::table('setting')->where('key', 'link_domain_whitelist')->delete();
    }
}

echo PHP_EOL . "p1fix2b 外链白名单流程测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
