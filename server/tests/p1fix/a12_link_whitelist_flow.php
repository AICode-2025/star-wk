<?php
declare(strict_types=1);

/**
 * 阶段 1A · P1 修复（A-12）外链域名白名单流程测试（service + 数据库；对齐契约 0.2.2）
 * 覆盖：link_only 创建/更新/发布校验 extra.link_url 的 host；
 *       非法/未命中白名单 422/42203，缺失 link_url 422/40001（字段 extra.link_url）；
 *       失败不落库/不改状态；link_only 发布小程序仍为 422/40002（字段 channels）。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p1fix/a12_link_whitelist_flow.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\PublishService;
use app\service\ResourceService;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function lfAssert(bool $cond, string $name, string $detail = ''): void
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

function lfExpectBiz(callable $fn, int $http, int $code, string $name, array $requiredFields = []): void
{
    try {
        $fn();
        lfAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? []) : [];
        $hasFields = true;
        foreach ($requiredFields as $field) {
            if (!is_array($fields) || !array_key_exists($field, $fields)) {
                $hasFields = false;
            }
        }
        lfAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasFields,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        lfAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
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
    'admin'           => [
        'admin_id'   => $actorId,
        'data_scope' => 'all',
    ],
    'permissions'     => ['resource.edit', 'resource.publish', 'resource.price'],
    'active_role_ids' => [],
    'data_scope'      => 'all',
    'category_ids'    => [],
];

try {
    $whitelist = new LinkWhitelist(['example.com', '*.allowed.test']);
    $resourceService = new ResourceService(linkWhitelist: $whitelist);
    $publishService = new PublishService(linkWhitelist: $whitelist);

    // 1. 创建：非白名单拒绝且不落库
    $badTitle = "非白名单外链-{$suffix}";
    lfExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'link',
            'title'        => $badTitle,
            'storage_kind' => 'link_only',
            'access_mode'  => 'free',
            'extra'        => ['link_url' => 'https://evil.example.net/share/1'],
        ], $context),
        422,
        42203,
        '创建 link_only 非白名单域名拒绝 422/42203',
        ['extra.link_url']
    );
    lfAssert(
        (int) Db::table('resource')->where('title', $badTitle)->count() === 0,
        '非白名单外链创建失败不落库'
    );

    // 2. 创建：缺少 URL 拒绝 422/40001
    lfExpectBiz(
        fn () => $resourceService->create([
            'type'         => 'link',
            'title'        => "缺 URL 外链-{$suffix}",
            'storage_kind' => 'link_only',
            'access_mode'  => 'free',
            'extra'        => ['link_code' => 'abcd'],
        ], $context),
        422,
        40001,
        '创建 link_only 缺少 extra.link_url 拒绝 422/40001',
        ['extra.link_url']
    );

    // 3. 创建：白名单精确域名与通配子域名成功
    $link = $resourceService->create([
        'type'         => 'link',
        'title'        => "白名单外链-{$suffix}",
        'storage_kind' => 'link_only',
        'access_mode'  => 'free',
        'extra'        => ['link_url' => 'https://example.com/s/abc', 'link_code' => '1234'],
    ], $context);
    $linkId = (int) $link['resource_id'];
    $resourceIds[] = $linkId;
    lfAssert($link['storage_kind'] === 'link_only' && $link['size_bytes'] === 0, '白名单外链创建成功');
    lfAssert((string) Db::table('resource')->where('resource_id', $linkId)->value('storage_key') === '', 'link_only 强制 storage_key 为空');

    $wildcard = $resourceService->create([
        'type'         => 'link',
        'title'        => "通配外链-{$suffix}",
        'storage_kind' => 'link_only',
        'access_mode'  => 'free',
        'extra'        => ['link_url' => 'https://pan.allowed.test/s/xyz'],
    ], $context);
    $resourceIds[] = (int) $wildcard['resource_id'];
    lfAssert($wildcard['storage_kind'] === 'link_only', '通配子域名外链创建成功');

    // 4. 更新：改为非白名单/清空 URL 均拒绝且原值保留
    lfExpectBiz(
        fn () => $resourceService->update($linkId, [
            'extra' => ['link_url' => 'https://evil.example.net/s/abc'],
        ], $context),
        422,
        42203,
        '更新 link_only 为非白名单域名拒绝 422/42203',
        ['extra.link_url']
    );
    $rowAfterBadUpdate = Db::table('resource')->where('resource_id', $linkId)->find();
    $extraAfterBadUpdate = json_decode((string) ($rowAfterBadUpdate['extra'] ?? ''), true);
    lfAssert(
        is_array($extraAfterBadUpdate) && ($extraAfterBadUpdate['link_url'] ?? '') === 'https://example.com/s/abc',
        '更新被拒后 extra.link_url 保持原值'
    );
    lfExpectBiz(
        fn () => $resourceService->update($linkId, ['extra' => null], $context),
        422,
        40001,
        '更新 link_only 清空 extra 后缺 URL 拒绝 422/40001',
        ['extra.link_url']
    );

    // 5. 更新：hosted 切 link_only 且无 URL 拒绝 422/40001
    $hosted = $resourceService->create([
        'type'         => 'document',
        'title'        => "托管切外链-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $context);
    $hostedId = (int) $hosted['resource_id'];
    $resourceIds[] = $hostedId;
    lfExpectBiz(
        fn () => $resourceService->update($hostedId, [
            'storage_kind' => 'link_only',
            'size_bytes'   => 0,
        ], $context),
        422,
        40001,
        'hosted 切换 link_only 缺少 link_url 拒绝 422/40001',
        ['extra.link_url']
    );
    $switched = $resourceService->update($hostedId, [
        'storage_kind' => 'link_only',
        'size_bytes'   => 0,
        'extra'        => ['link_url' => 'https://example.com/switch'],
    ], $context);
    lfAssert($switched['storage_kind'] === 'link_only' && $switched['storage_key'] === '', 'hosted 携带白名单 URL 切换 link_only 成功');

    // 6. 发布：非法 URL（模拟绕过创建/更新入库的历史数据）拒绝且状态不变
    $tamperedUrl = 'https://evil.example.net/tamper';
    $tamperedExtra = ['link_url' => $tamperedUrl];
    Db::table('resource')->where('resource_id', $linkId)->update([
        'extra' => json_encode($tamperedExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    lfExpectBiz(
        fn () => $publishService->publish($linkId, ['channels' => ['h5']], $context),
        422,
        42203,
        '发布 link_only 非白名单域名拒绝 422/42203',
        ['extra.link_url']
    );
    $statusAfterBadPublish = (string) Db::table('resource')->where('resource_id', $linkId)->value('status');
    lfAssert($statusAfterBadPublish === 'draft', '发布被拒后资源状态保持 draft', $statusAfterBadPublish);
    lfAssert(
        (int) Db::table('publish_task')->where('resource_id', $linkId)->count() === 0,
        '发布被拒后不生成 publish_task'
    );

    // 7. 发布：白名单外链仍按原规则过滤小程序并允许 H5 发布
    Db::table('resource')->where('resource_id', $linkId)->update([
        'extra' => json_encode(['link_url' => 'https://example.com/s/abc'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    lfExpectBiz(
        fn () => $publishService->publish($linkId, ['channels' => ['mp-weixin']], $context),
        422,
        40002,
        '白名单 link_only 仍禁止发布到小程序 422/40002',
        ['channels']
    );
    $published = $publishService->publish($linkId, ['channels' => ['h5']], $context);
    lfAssert(($published['resource']['status'] ?? '') === 'published', '白名单 link_only 可发布 H5');
} catch (Throwable $e) {
    lfAssert(false, '测试异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "p1fix A-12 外链白名单流程测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
