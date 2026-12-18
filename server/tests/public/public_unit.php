<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_cend_api 单元/集成测试（service + 数据库，C 端公共读接口）
 * 覆盖：列表过滤/分页/排序、详情可见性与脱敏、搜索、分类树、标签、404/422。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/public/public_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\CategoryService;
use app\service\PublicResourceService;
use app\service\TagService;
use think\facade\Db;

$passed = 0;
$failed = 0;

function pubAssert(bool $cond, string $name, string $detail = ''): void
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

function pubExpectBiz(callable $fn, int $http, int $code, string $name): void
{
    try {
        $fn();
        pubAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        pubAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, msg={$e->getMessage()}"
        );
    } catch (Throwable $e) {
        pubAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function pubExpectField(callable $fn, int $http, int $code, string $field, string $name): void
{
    try {
        $fn();
        pubAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? null) : null;
        $hasField = is_array($fields)
            && array_key_exists($field, $fields)
            && is_array($fields[$field])
            && $fields[$field] !== [];
        pubAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasField,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        pubAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function pubViewer(string $platform = 'h5', ?string $channel = null): array
{
    $map = ['h5' => 'h5', 'mp-weixin' => 'mp-weixin', 'ios' => 'app', 'android' => 'app', 'harmony' => 'app'];
    return ['platform' => $platform, 'channel' => $channel ?? ($map[$platform] ?? 'h5')];
}

function pubInsertResource(array $data): int
{
    $now = date('Y-m-d H:i:s');
    $defaults = [
        'type'              => 'document',
        'extra'             => null,
        'format'            => 'pdf',
        'title'             => 'resource',
        'subtitle'          => '',
        'summary'           => null,
        'size_bytes'        => 0,
        'storage_kind'      => 'hosted',
        'storage_key'       => 'secret/key.pdf',
        'storage_provider'  => 'cos',
        'bucket'            => 'secret-bucket',
        'region'            => 'ap-shanghai',
        'checksum_sha256'   => str_repeat('a', 64),
        'preview_key'       => 'secret/preview.png',
        'metadata'          => null,
        'license_type'      => 'original',
        'license_status'    => 'valid',
        'source_type'       => 'internal',
        'source_ref'        => 'secret/ref',
        'version'           => 1,
        'is_paid'           => 0,
        'price'             => '0.00',
        'access_mode'       => 'free',
        'status'            => 'published',
        'created_at'        => $now,
        'updated_at'        => $now,
    ];
    $row = array_merge($defaults, $data);
    if (is_array($row['extra'])) {
        $row['extra'] = json_encode($row['extra'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    if (is_array($row['metadata'])) {
        $row['metadata'] = json_encode($row['metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    return (int) Db::table('resource')->insertGetId($row);
}

function pubSetChannels(int $resourceId, array $channels): void
{
    $now = date('Y-m-d H:i:s');
    foreach ($channels as $channel) {
        $platform = $channel === 'app' ? 'android' : $channel;
        Db::table('resource_channel')->insert([
            'resource_id' => $resourceId,
            'channel'     => $channel,
            'platform'    => $platform,
            'is_visible'  => 1,
            'sort'        => 0,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }
}

$suffix = bin2hex(random_bytes(4));
$categoryIds = [];
$tagIds = [];
$resourceIds = [];
$adminId = 0;

try {
    $now = date('Y-m-d H:i:s');

    // 0. 测试夹具：分类（启用父子、禁用）、标签（启用/禁用）、创建者与展示名
    $catRoot = (int) Db::table('resource_category')->insertGetId([
        'parent_id' => 0, 'name' => "公开根分类_{$suffix}", 'slug' => "pub-root-{$suffix}",
        'sort' => 1, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $categoryIds[] = $catRoot;
    $catChild = (int) Db::table('resource_category')->insertGetId([
        'parent_id' => $catRoot, 'name' => "公开子分类_{$suffix}", 'slug' => "pub-child-{$suffix}",
        'sort' => 2, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $categoryIds[] = $catChild;
    $catDisabled = (int) Db::table('resource_category')->insertGetId([
        'parent_id' => 0, 'name' => "禁用分类_{$suffix}", 'slug' => "pub-disabled-{$suffix}",
        'sort' => 0, 'status' => 0, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $categoryIds[] = $catDisabled;
    $catDisabledChild = (int) Db::table('resource_category')->insertGetId([
        'parent_id' => $catDisabled, 'name' => "禁用子分类_{$suffix}", 'slug' => "pub-disabled-child-{$suffix}",
        'sort' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $categoryIds[] = $catDisabledChild;

    $tag1 = (int) Db::table('resource_tag')->insertGetId([
        'name' => "公开标签A_{$suffix}", 'slug' => "pub-tag-a-{$suffix}", 'status' => 1,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $tagIds[] = $tag1;
    $tag2 = (int) Db::table('resource_tag')->insertGetId([
        'name' => "公开标签B_{$suffix}", 'slug' => "pub-tag-b-{$suffix}", 'status' => 1,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $tagIds[] = $tag2;
    $tagDisabled = (int) Db::table('resource_tag')->insertGetId([
        'name' => "禁用标签_{$suffix}", 'slug' => "pub-tag-disabled-{$suffix}", 'status' => 0,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $tagIds[] = $tagDisabled;

    $adminId = (int) Db::table('admin_user')->insertGetId([
        'username'      => "pub_creator_{$suffix}",
        'password_hash' => 'not-a-real-hash',
        'status'        => 1,
        'created_at'    => $now,
        'updated_at'    => $now,
    ]);
    Db::table('admin_profile')->insert([
        'admin_id'     => $adminId,
        'display_name' => '创作者甲',
        'updated_at'   => $now,
    ]);

    // 1. 已发布免费 hosted（h5/mp-weixin/app 可见；含分类、标签、创建者）
    $rHosted = pubInsertResource([
        'format'      => 'pdf',
        'title'       => "星辰公开资源{$suffix}",
        'subtitle'    => '公开副标题',
        'summary'     => "公开摘要 搜索词{$suffix}",
        'size_bytes'  => 2048,
        'extra'       => ['subtype' => 'info_gap', 'channels' => ['h5', 'mp-weixin', 'app'], 'external_url' => 'https://secret.example/x'],
        'metadata'    => ['author' => '作者甲'],
        'created_at'  => '2026-01-01 10:00:00',
        'updated_at'  => '2026-01-01 10:00:00',
    ]);
    $resourceIds[] = $rHosted;
    pubSetChannels($rHosted, ['h5', 'mp-weixin', 'app']);
    Db::table('resource_owner')->insert([
        'resource_id' => $rHosted, 'created_by' => $adminId, 'created_at' => $now, 'updated_at' => $now,
    ]);
    Db::table('resource_category_rel')->insert(['resource_id' => $rHosted, 'category_id' => $catRoot, 'created_at' => $now]);
    Db::table('resource_tag_rel')->insert(['resource_id' => $rHosted, 'tag_id' => $tag1, 'created_at' => $now]);

    // 2. 已发布免费 link_only（h5/app 可见，不在 mp-weixin 展示；子分类）
    $rLink = pubInsertResource([
        'type'         => 'link',
        'format'       => 'url',
        'title'        => "外链资源{$suffix}",
        'summary'      => "外链摘要",
        'storage_kind' => 'link_only',
        'storage_key'  => '',
        'size_bytes'   => 0,
        'extra'        => ['channels' => ['h5', 'app'], 'external_url' => 'https://secret.example/link'],
        'created_at'   => '2026-01-02 10:00:00',
        'updated_at'   => '2026-01-02 10:00:00',
    ]);
    $resourceIds[] = $rLink;
    pubSetChannels($rLink, ['h5', 'app']);
    Db::table('resource_category_rel')->insert(['resource_id' => $rLink, 'category_id' => $catChild, 'created_at' => $now]);
    Db::table('resource_tag_rel')->insert(['resource_id' => $rLink, 'tag_id' => $tag2, 'created_at' => $now]);

    // 3. 已发布付费（列表不可见，详情可见并返回 requires_entitlement=true）
    $rPaid = pubInsertResource([
        'title'       => "付费资源{$suffix}",
        'is_paid'     => 1,
        'price'       => '12.34',
        'access_mode' => 'single_purchase',
        'extra'       => ['channels' => ['h5']],
        'created_at'  => '2026-01-03 10:00:00',
        'updated_at'  => '2026-01-03 10:00:00',
    ]);
    $resourceIds[] = $rPaid;
    pubSetChannels($rPaid, ['h5']);

    // 4. draft（列表/详情均不可见）
    $rDraft = pubInsertResource([
        'title'      => "草稿资源{$suffix}",
        'status'     => 'draft',
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-01-04 10:00:00',
    ]);
    $resourceIds[] = $rDraft;
    pubSetChannels($rDraft, ['h5']);

    // 5. link_only 且仅 mp-weixin 可见（即使误写通道，mp-weixin 也必须过滤）
    $rLinkMp = pubInsertResource([
        'title'        => "小程序外链{$suffix}",
        'storage_kind' => 'link_only',
        'storage_key'  => '',
        'extra'        => ['channels' => ['mp-weixin']],
        'created_at'   => '2026-01-05 10:00:00',
    ]);
    $resourceIds[] = $rLinkMp;
    pubSetChannels($rLinkMp, ['mp-weixin']);

    // 6. 仅 h5 可见（含无通道记录、无 extra.channels 的默认仅 H5 场景）
    $rH5Only = pubInsertResource([
        'title'      => "仅H5资源{$suffix}",
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-01-06 10:00:00',
    ]);
    $resourceIds[] = $rH5Only;
    pubSetChannels($rH5Only, ['h5']);
    Db::table('resource_category_rel')->insert(['resource_id' => $rH5Only, 'category_id' => $catChild, 'created_at' => $now]);

    $rDefaultH5 = pubInsertResource([
        'title'      => "默认H5资源{$suffix}",
        'extra'      => null,
        'created_at' => '2026-01-07 10:00:00',
    ]);
    $resourceIds[] = $rDefaultH5;
    Db::table('resource_category_rel')->insert(['resource_id' => $rDefaultH5, 'category_id' => $catChild, 'created_at' => $now]);

    $service = new PublicResourceService();
    $h5 = pubViewer('h5');
    $mp = pubViewer('mp-weixin');
    $ios = pubViewer('ios');

    // 7. 列表：仅 published + free + h5 可见，分页/排序/总数
    $res = $service->list(['category_id' => $catRoot], 1, 20, 'created_at:desc', $h5);
    $ids = array_map(fn ($item) => (int) $item['resource_id'], $res['list']);
    pubAssert(
        in_array($rHosted, $ids, true) && in_array($rLink, $ids, true)
        && in_array($rH5Only, $ids, true) && in_array($rDefaultH5, $ids, true),
        '列表 h5 包含已发布免费可见资源（含默认 H5）'
    );
    pubAssert(!in_array($rPaid, $ids, true), '列表不含付费资源');
    pubAssert(!in_array($rDraft, $ids, true), '列表不含 draft 资源');
    pubAssert(!in_array($rLinkMp, $ids, true), '列表不含其他端可见资源');
    pubAssert($res['total'] === 4 && $res['page'] === 1 && $res['page_size'] === 20, '列表分页结构正确', json_encode($res['total']));
    pubAssert(
        $ids[0] === $rDefaultH5 && $ids[3] === $rHosted,
        '列表默认/指定排序 created_at:desc 正确',
        json_encode($ids)
    );

    $resAsc = $service->list(['category_id' => $catRoot], 1, 20, 'created_at:asc', $h5);
    $idsAsc = array_map(fn ($item) => (int) $item['resource_id'], $resAsc['list']);
    pubAssert($idsAsc[0] === $rHosted, '列表排序 created_at:asc 正确', json_encode($idsAsc));

    $page2 = $service->list(['category_id' => $catRoot], 2, 2, 'created_at:desc', $h5);
    pubAssert(count($page2['list']) === 2 && $page2['total'] === 4, '列表分页 page/page_size 生效');

    // 8. 列表：分类（含后代）、标签、类型筛选与非法值
    $resChild = $service->list(['category_id' => $catRoot], 1, 20, 'created_at:desc', $h5);
    pubAssert(in_array($rLink, array_map(fn ($i) => (int) $i['resource_id'], $resChild['list']), true), 'category_id 筛选包含启用后代分类');
    $resTag = $service->list(['tag_id' => $tag1], 1, 20, 'created_at:desc', $h5);
    pubAssert(
        count($resTag['list']) === 1 && (int) $resTag['list'][0]['resource_id'] === $rHosted,
        'tag_id 筛选生效'
    );
    $resType = $service->list(['category_id' => $catRoot, 'type' => 'document'], 1, 5, 'created_at:desc', $h5);
    $typeIds = array_map(fn ($i) => (int) $i['resource_id'], $resType['list']);
    pubAssert(!in_array($rLink, $typeIds, true) && in_array($rHosted, $typeIds, true), 'type 筛选生效');

    pubExpectField(fn () => $service->list(['type' => 'nope'], 1, 20, 'created_at:desc', $h5), 422, 40002, 'type', '非法 type 返回 422/40002');
    pubExpectField(fn () => $service->list(['category_id' => 999999999], 1, 20, 'created_at:desc', $h5), 422, 40002, 'category_id', '不存在 category_id 返回 422/40002');
    pubExpectField(fn () => $service->list(['category_id' => 'abc'], 1, 20, 'created_at:desc', $h5), 422, 40002, 'category_id', '非法 category_id 返回 422/40002');
    pubExpectField(fn () => $service->list(['tag_id' => 999999999], 1, 20, 'created_at:desc', $h5), 422, 40002, 'tag_id', '不存在 tag_id 返回 422/40002');
    pubExpectField(fn () => $service->list([], 1, 20, 'price:asc', $h5), 422, 40001, 'sort', '非白名单排序返回 422/40001');

    // 9. 列表/搜索：端可见性与 mp-weixin 过滤 link_only
    $mpList = $service->list(['category_id' => $catRoot], 1, 20, 'created_at:desc', $mp);
    $mpIds = array_map(fn ($i) => (int) $i['resource_id'], $mpList['list']);
    pubAssert(in_array($rHosted, $mpIds, true), 'mp-weixin 可见 hosted 资源');
    pubAssert(!in_array($rLink, $mpIds, true), 'mp-weixin 过滤 link_only 资源');
    pubAssert(!in_array($rLinkMp, $mpIds, true), 'mp-weixin 即使通道可见也过滤 link_only');
    pubAssert(!in_array($rH5Only, $mpIds, true), 'mp-weixin 不可见仅 h5 资源');
    pubAssert(!in_array($rDefaultH5, $mpIds, true), '默认仅 H5 资源 mp-weixin 不可见');

    $iosList = $service->list(['category_id' => $catRoot], 1, 20, 'created_at:desc', $ios);
    $iosIds = array_map(fn ($i) => (int) $i['resource_id'], $iosList['list']);
    pubAssert(in_array($rHosted, $iosIds, true) && in_array($rLink, $iosIds, true), 'app 端映射可见 app 通道资源');

    // 10. 列表字段与脱敏
    $item = null;
    foreach ($res['list'] as $row) {
        if ((int) $row['resource_id'] === $rHosted) {
            $item = $row;
            break;
        }
    }
    pubAssert(is_array($item), '列表包含测试资源项');
    if (is_array($item)) {
        pubAssert(
            $item['subtype'] === 'info_gap' && $item['is_paid'] === false && $item['price_cents'] === 0
            && $item['requires_entitlement'] === false && $item['storage_kind'] === 'hosted'
            && $item['category_ids'] === [$catRoot] && $item['tag_ids'] === [$tag1],
            '列表公开字段与类型正确',
            json_encode($item, JSON_UNESCAPED_UNICODE)
        );
        $forbidden = ['storage_key', 'bucket', 'region', 'checksum_sha256', 'preview_key', 'extra', 'source_type', 'source_ref', 'created_by', 'admin_id', 'username', 'assets', 'metadata'];
        $leaked = array_values(array_intersect($forbidden, array_keys($item)));
        pubAssert($leaked === [], '列表不含敏感字段', json_encode($leaked));
    }

    // 11. 详情：公开字段、分类/标签、创建者展示名、脱敏；付费/外链标识
    $detail = $service->detail($rHosted, $h5);
    pubAssert(
        (int) $detail['resource_id'] === $rHosted && $detail['title'] === "星辰公开资源{$suffix}",
        '详情返回正确资源',
        json_encode($detail, JSON_UNESCAPED_UNICODE)
    );
    pubAssert(
        $detail['title'] === "星辰公开资源{$suffix}" && $detail['subtype'] === 'info_gap'
        && $detail['storage_kind'] === 'hosted' && $detail['is_paid'] === false
        && $detail['price_cents'] === 0 && $detail['access_mode'] === 'free'
        && $detail['requires_entitlement'] === false && $detail['size_bytes'] === 2048,
        '详情公开字段正确',
        json_encode($detail, JSON_UNESCAPED_UNICODE)
    );
    pubAssert(
        $detail['creator_display_name'] === '创作者甲',
        '详情 creator_display_name 来自 admin_profile.display_name'
    );
    pubAssert(
        count($detail['categories']) === 1 && $detail['categories'][0]['category_id'] === $catRoot
        && $detail['categories'][0]['name'] === "公开根分类_{$suffix}"
        && count($detail['tags']) === 1 && $detail['tags'][0]['tag_id'] === $tag1
        && $detail['tags'][0]['name'] === "公开标签A_{$suffix}",
        '详情分类/标签摘要正确'
    );
    pubAssert(
        is_array($detail['metadata']) && ($detail['metadata']['author'] ?? '') === '作者甲',
        '详情 metadata 公开对象'
    );
    $detailForbidden = ['storage_key', 'bucket', 'region', 'checksum_sha256', 'preview_key', 'extra', 'source_type', 'source_ref', 'created_by', 'admin_id', 'username', 'storage_provider', 'assets'];
    $detailLeaked = array_values(array_intersect($detailForbidden, array_keys($detail)));
    $detailJson = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    pubAssert($detailLeaked === [], '详情不含敏感字段', json_encode($detailLeaked));
    pubAssert(
        !str_contains($detailJson, 'secret/key.pdf') && !str_contains($detailJson, 'secret-bucket')
        && !str_contains($detailJson, 'secret.example') && !str_contains($detailJson, "pub_creator_{$suffix}"),
        '详情响应体不泄露存储定位/外链/管理员账号'
    );

    $paidDetail = $service->detail($rPaid, $h5);
    pubAssert(
        $paidDetail['is_paid'] === true && $paidDetail['price_cents'] === 1234
        && $paidDetail['access_mode'] === 'single_purchase' && $paidDetail['requires_entitlement'] === true,
        '付费资源详情返回价格与 requires_entitlement=true'
    );

    $linkDetail = $service->detail($rLink, $h5);
    pubAssert($linkDetail['storage_kind'] === 'link_only' && $linkDetail['size_bytes'] === 0, '详情返回 link_only 与 size_bytes=0');

    // 12. 详情可见性：draft / 非当前端 / mp-weixin link_only → 404/40401
    pubExpectBiz(fn () => $service->detail($rDraft, $h5), 404, 40401, 'draft 详情 404/40401');
    pubExpectBiz(fn () => $service->detail($rH5Only, $mp), 404, 40401, '非当前端可见资源详情 404/40401');
    pubExpectBiz(fn () => $service->detail($rLinkMp, $mp), 404, 40401, 'mp-weixin link_only 详情 404/40401');
    pubExpectBiz(fn () => $service->detail(999999999, $h5), 404, 40401, '不存在资源详情 404/40401');

    // 13. 搜索：必填校验、匹配字段、端过滤与筛选
    pubExpectField(fn () => $service->search(['keyword' => ''], 1, 20, 'created_at:desc', $h5), 422, 40001, 'keyword', '搜索 keyword 为空返回 422/40001');
    pubExpectField(fn () => $service->search([], 1, 20, 'created_at:desc', $h5), 422, 40001, 'keyword', '搜索缺少 keyword 返回 422/40001');

    $search = $service->search(['keyword' => "搜索词{$suffix}"], 1, 20, 'created_at:desc', $h5);
    pubAssert(
        count($search['list']) === 1 && (int) $search['list'][0]['resource_id'] === $rHosted,
        '搜索匹配 summary 并返回公开列表项'
    );
    $searchTitle = $service->search(['keyword' => "外链资源{$suffix}"], 1, 20, 'created_at:desc', $h5);
    pubAssert(count($searchTitle['list']) === 1 && (int) $searchTitle['list'][0]['resource_id'] === $rLink, '搜索匹配 title');
    $searchMp = $service->search(['keyword' => "外链资源{$suffix}"], 1, 20, 'created_at:desc', $mp);
    pubAssert($searchMp['list'] === [] && $searchMp['total'] === 0, '搜索遵循 mp-weixin 过滤 link_only');
    $searchPaid = $service->search(['keyword' => "付费资源{$suffix}"], 1, 20, 'created_at:desc', $h5);
    pubAssert($searchPaid['list'] === [], '搜索不返回付费资源');
    $searchFilter = $service->search(['keyword' => $suffix, 'tag_id' => $tag1], 1, 20, 'created_at:desc', $h5);
    pubAssert(count($searchFilter['list']) === 1 && (int) $searchFilter['list'][0]['resource_id'] === $rHosted, '搜索 tag_id 筛选生效');

    // 14. 分类树：仅 active、递归 children、禁用父分类下子分类不出现
    $tree = (new CategoryService())->publicTree();
    $flat = [];
    $walk = function (array $nodes) use (&$walk, &$flat): void {
        foreach ($nodes as $node) {
            $flat[(int) $node['category_id']] = $node;
            if (!empty($node['children'])) {
                $walk($node['children']);
            }
        }
    };
    $walk($tree);
    pubAssert(isset($flat[$catRoot]) && isset($flat[$catChild]), '分类树包含启用父子分类');
    pubAssert(!isset($flat[$catDisabled]) && !isset($flat[$catDisabledChild]), '分类树排除禁用分类及其子节点');
    pubAssert(
        $flat[$catRoot]['status'] === 'active' && is_array($flat[$catRoot]['children'])
        && in_array($catChild, array_map(fn ($n) => (int) $n['category_id'], $flat[$catRoot]['children']), true),
        '分类树 children 递归结构正确'
    );
    pubAssert(
        is_array($flat[$catChild]['children']) && $flat[$catChild]['children'] === [],
        '叶子节点 children 为空数组'
    );

    // 15. 标签：仅 active、分页、关键词、排序白名单
    $tagService = new TagService();
    $tags = $tagService->publicList(['keyword' => $suffix], 1, 1, 'tag_id', 'asc');
    pubAssert(
        $tags['total'] === 2 && count($tags['list']) === 1 && (int) $tags['list'][0]['tag_id'] === $tag1,
        '标签列表仅返回 active 且分页生效',
        json_encode($tags, JSON_UNESCAPED_UNICODE)
    );
    $tagsNameSort = $tagService->publicList(['keyword' => $suffix], 1, 20, 'name', 'desc');
    $names = array_map(fn ($t) => $t['name'], $tagsNameSort['list']);
    pubAssert($names === ["公开标签B_{$suffix}", "公开标签A_{$suffix}"], '标签按 name:desc 排序生效', json_encode($names, JSON_UNESCAPED_UNICODE));
    $tagItem = $tags['list'][0];
    pubAssert(
        $tagItem['status'] === 'active' && array_key_exists('slug', $tagItem)
        && array_key_exists('created_at', $tagItem) && array_key_exists('updated_at', $tagItem),
        '标签字段符合 Tag schema'
    );
    pubExpectBiz(fn () => $tagService->publicList([], 1, 20, 'status', 'desc'), 422, 40001, '标签非法排序返回 422/40001');
} catch (Throwable $e) {
    pubAssert(false, '测试执行异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    try {
        if ($resourceIds !== []) {
            Db::table('resource_channel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_owner')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_category_rel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_tag_rel')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource')->whereIn('resource_id', $resourceIds)->delete();
        }
        if ($categoryIds !== []) {
            Db::table('resource_category')->whereIn('category_id', $categoryIds)->delete();
        }
        if ($tagIds !== []) {
            Db::table('resource_tag')->whereIn('tag_id', $tagIds)->delete();
        }
        if ($adminId > 0) {
            Db::table('admin_profile')->where('admin_id', $adminId)->delete();
            Db::table('admin_user')->where('admin_id', $adminId)->delete();
        }
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "PASSED={$passed} FAILED={$failed}" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
