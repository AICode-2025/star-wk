<?php
declare(strict_types=1);

/**
 * 阶段 2 · p2_search 单元/集成测试（service + 数据库）
 * 覆盖：keyword 清洗与失败用例（空/超长/非字符串/非法 UTF-8/控制字符）、LIKE 降级与 1 字符回落、
 *       FULLTEXT ngram 路径（索引存在时）、relevance/created_at/updated_at 排序、分类/标签/类型筛选、
 *       page/page_size 分页、端可见性与付费权益、脱敏字段、SQL 注入与 XSS 不回显。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p2_search/search_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\PublicResourceService;
use think\facade\Db;

$passed = 0;
$failed = 0;

function psAssert(bool $cond, string $name, string $detail = ''): void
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

function psExpectField(callable $fn, int $http, int $code, string $field, string $name): void
{
    try {
        $fn();
        psAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? null) : null;
        $hasField = is_array($fields)
            && array_key_exists($field, $fields)
            && is_array($fields[$field])
            && $fields[$field] !== [];
        psAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasField,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        psAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

function psIds(array $result): array
{
    return array_map(fn ($item) => (int) $item['resource_id'], $result['list']);
}

function psViewer(string $platform = 'h5', ?int $userId = null): array
{
    $map = ['h5' => 'h5', 'mp-weixin' => 'mp-weixin', 'ios' => 'app', 'android' => 'app', 'harmony' => 'app'];
    return ['platform' => $platform, 'channel' => $map[$platform] ?? 'h5', 'user_id' => $userId];
}

function psInsertResource(array $data): int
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

function psSetChannels(int $resourceId, array $channels): void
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
$userId = 0;

try {
    $now = date('Y-m-d H:i:s');

    // 0. 测试夹具：启用父子分类、禁用分类、启用标签
    $catRoot = (int) Db::table('resource_category')->insertGetId([
        'parent_id' => 0, 'name' => "搜索根分类_{$suffix}", 'slug' => "search-root-{$suffix}",
        'sort' => 1, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $categoryIds[] = $catRoot;
    $catChild = (int) Db::table('resource_category')->insertGetId([
        'parent_id' => $catRoot, 'name' => "搜索子分类_{$suffix}", 'slug' => "search-child-{$suffix}",
        'sort' => 2, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $categoryIds[] = $catChild;

    $tag1 = (int) Db::table('resource_tag')->insertGetId([
        'name' => "搜索标签A_{$suffix}", 'slug' => "search-tag-a-{$suffix}", 'status' => 1,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $tagIds[] = $tag1;
    $tag2 = (int) Db::table('resource_tag')->insertGetId([
        'name' => "搜索标签B_{$suffix}", 'slug' => "search-tag-b-{$suffix}", 'status' => 1,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $tagIds[] = $tag2;
    $tagDisabled = (int) Db::table('resource_tag')->insertGetId([
        'name' => "搜索禁用标签_{$suffix}", 'slug' => "search-tag-off-{$suffix}", 'status' => 0,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $tagIds[] = $tagDisabled;

    $linkCats = function (int $resourceId, int $categoryId, ?int $tagId = null) use ($now): void {
        Db::table('resource_category_rel')->insert([
            'resource_id' => $resourceId, 'category_id' => $categoryId, 'created_at' => $now,
        ]);
        if ($tagId !== null) {
            Db::table('resource_tag_rel')->insert([
                'resource_id' => $resourceId, 'tag_id' => $tagId, 'created_at' => $now,
            ]);
        }
    };

    // 1. 排序/筛选/相关度夹具（共享关键字「相关词」分别位于 title/subtitle/summary）
    $rTitle = psInsertResource([
        'title'      => "相关词甲标题{$suffix}",
        'subtitle'   => '乙副标题',
        'summary'    => '丙摘要',
        'type'       => 'document',
        'extra'      => ['channels' => ['h5', 'mp-weixin', 'app']],
        'created_at' => '2026-02-01 10:00:00',
        'updated_at' => '2026-03-03 10:00:00',
    ]);
    $resourceIds[] = $rTitle;
    psSetChannels($rTitle, ['h5', 'mp-weixin', 'app']);
    $linkCats($rTitle, $catRoot, $tag1);

    $rSubtitle = psInsertResource([
        'title'      => "普通标题二{$suffix}",
        'subtitle'   => '相关词丁副标题',
        'summary'    => '普通摘要二',
        'type'       => 'template',
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-02-02 10:00:00',
        'updated_at' => '2026-03-01 10:00:00',
    ]);
    $resourceIds[] = $rSubtitle;
    psSetChannels($rSubtitle, ['h5']);
    $linkCats($rSubtitle, $catRoot);

    $rSummary = psInsertResource([
        'title'      => "普通标题三{$suffix}",
        'subtitle'   => '普通副标题三',
        'summary'    => '戊相关词摘要',
        'type'       => 'document',
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-02-03 10:00:00',
        'updated_at' => '2026-03-02 10:00:00',
    ]);
    $resourceIds[] = $rSummary;
    psSetChannels($rSummary, ['h5']);
    $linkCats($rSummary, $catChild, $tag2);

    // 2. LIKE 转义与 50 字符边界夹具
    $rSpecial = psInsertResource([
        'title'      => "特殊%_!字符{$suffix}",
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-02-04 10:00:00',
        'updated_at' => '2026-02-04 10:00:00',
    ]);
    $resourceIds[] = $rSpecial;
    psSetChannels($rSpecial, ['h5']);
    $linkCats($rSpecial, $catRoot);

    $kw50 = '关' . $suffix . str_repeat('键', 41);
    $rKw50 = psInsertResource([
        'title'      => $kw50,
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-02-05 10:00:00',
        'updated_at' => '2026-02-05 10:00:00',
    ]);
    $resourceIds[] = $rKw50;
    psSetChannels($rKw50, ['h5']);
    $linkCats($rKw50, $catRoot);

    // 3. 可见性/付费/外链夹具（共享关键字「可见性测试」，不含 suffix 以避免 FULLTEXT 按后缀误匹配其它夹具）
    $visKw = '可见性测试';
    $rVisibleHosted = psInsertResource([
        'title'      => "{$visKw} 免费主资源",
        'extra'      => ['channels' => ['h5', 'mp-weixin', 'app']],
        'created_at' => '2026-02-10 10:00:00',
        'updated_at' => '2026-02-10 10:00:00',
    ]);
    $resourceIds[] = $rVisibleHosted;
    psSetChannels($rVisibleHosted, ['h5', 'mp-weixin', 'app']);
    $linkCats($rVisibleHosted, $catRoot);

    $rPaid = psInsertResource([
        'title'       => "{$visKw} 付费资源",
        'is_paid'     => 1,
        'price'       => '12.34',
        'access_mode' => 'single_purchase',
        'extra'       => ['channels' => ['h5', 'mp-weixin']],
        'created_at'  => '2026-02-11 10:00:00',
        'updated_at'  => '2026-02-11 10:00:00',
    ]);
    $resourceIds[] = $rPaid;
    psSetChannels($rPaid, ['h5', 'mp-weixin']);
    $linkCats($rPaid, $catRoot);

    $rLink = psInsertResource([
        'title'        => "{$visKw} 外链资源",
        'type'         => 'link',
        'format'       => 'url',
        'storage_kind' => 'link_only',
        'storage_key'  => '',
        'extra'        => [
            'channels'     => ['h5', 'app'],
            'external_url' => 'https://secret.example/visible',
            'extract_code' => 'ABCD',
        ],
        'created_at'   => '2026-02-12 10:00:00',
        'updated_at'   => '2026-02-12 10:00:00',
    ]);
    $resourceIds[] = $rLink;
    psSetChannels($rLink, ['h5', 'app']);
    $linkCats($rLink, $catRoot);

    $rH5Only = psInsertResource([
        'title'      => "{$visKw} 仅H5",
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-02-13 10:00:00',
        'updated_at' => '2026-02-13 10:00:00',
    ]);
    $resourceIds[] = $rH5Only;
    psSetChannels($rH5Only, ['h5']);
    $linkCats($rH5Only, $catRoot);

    $rMpOnly = psInsertResource([
        'title'      => "{$visKw} 仅小程序",
        'extra'      => ['channels' => ['mp-weixin']],
        'created_at' => '2026-02-14 10:00:00',
        'updated_at' => '2026-02-14 10:00:00',
    ]);
    $resourceIds[] = $rMpOnly;
    psSetChannels($rMpOnly, ['mp-weixin']);
    $linkCats($rMpOnly, $catRoot);

    $rLinkMp = psInsertResource([
        'title'        => "{$visKw} 小程序外链",
        'storage_kind' => 'link_only',
        'storage_key'  => '',
        'extra'        => ['channels' => ['mp-weixin']],
        'created_at'   => '2026-02-15 10:00:00',
        'updated_at'   => '2026-02-15 10:00:00',
    ]);
    $resourceIds[] = $rLinkMp;
    psSetChannels($rLinkMp, ['mp-weixin']);
    $linkCats($rLinkMp, $catRoot);

    $rDraft = psInsertResource([
        'title'      => "{$visKw} 草稿",
        'status'     => 'draft',
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-02-16 10:00:00',
        'updated_at' => '2026-02-16 10:00:00',
    ]);
    $resourceIds[] = $rDraft;
    psSetChannels($rDraft, ['h5']);
    $linkCats($rDraft, $catRoot);

    $rOffline = psInsertResource([
        'title'      => "{$visKw} 下架",
        'status'     => 'offline',
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-02-17 10:00:00',
    ]);
    $resourceIds[] = $rOffline;
    psSetChannels($rOffline, ['h5']);
    $linkCats($rOffline, $catRoot);

    $rBlocked = psInsertResource([
        'title'      => "{$visKw} 拦截",
        'status'     => 'blocked',
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-02-18 10:00:00',
    ]);
    $resourceIds[] = $rBlocked;
    psSetChannels($rBlocked, ['h5']);
    $linkCats($rBlocked, $catRoot);

    $rPending = psInsertResource([
        'title'      => "{$visKw} 待审核",
        'status'     => 'pending_review',
        'extra'      => ['channels' => ['h5']],
        'created_at' => '2026-02-19 10:00:00',
    ]);
    $resourceIds[] = $rPending;
    psSetChannels($rPending, ['h5']);
    $linkCats($rPending, $catRoot);

    $service = new PublicResourceService();
    $likeService = new PublicResourceService(false);
    $h5 = psViewer('h5');
    $mp = psViewer('mp-weixin');
    $ios = psViewer('ios');

    // 4. keyword 清洗与失败用例
    psExpectField(fn () => $service->search([], 1, 20, '', $h5), 422, 40001, 'keyword', '缺少 keyword 返回 422/40001');
    psExpectField(fn () => $service->search(['keyword' => ''], 1, 20, '', $h5), 422, 40001, 'keyword', '空 keyword 返回 422/40001');
    psExpectField(fn () => $service->search(['keyword' => " \t\n "], 1, 20, '', $h5), 422, 40001, 'keyword', '纯空白 keyword 返回 422/40001');
    psExpectField(fn () => $service->search(['keyword' => "　　"], 1, 20, '', $h5), 422, 40001, 'keyword', '全角空白 keyword 返回 422/40001');
    psExpectField(fn () => $service->search(['keyword' => "\0"], 1, 20, '', $h5), 422, 40001, 'keyword', '仅控制字符 keyword 返回 422/40001');
    psExpectField(
        fn () => $service->search(['keyword' => str_repeat('a', 51)], 1, 20, '', $h5),
        422,
        40001,
        'keyword',
        'keyword 超过 50 字符返回 422/40001'
    );
    psExpectField(
        fn () => $service->search(['keyword' => ['x']], 1, 20, '', $h5),
        422,
        40001,
        'keyword',
        '非字符串 keyword 返回 422/40001'
    );
    psExpectField(
        fn () => $service->search(['keyword' => "\xFF\xFE"], 1, 20, '', $h5),
        422,
        40001,
        'keyword',
        '非法 UTF-8 keyword 返回 422/40001'
    );
    $leakKeyword = str_repeat('<script>', 8);
    try {
        $service->search(['keyword' => $leakKeyword], 1, 20, '', $h5);
        psAssert(false, '超长 XSS 关键字错误信息不回显关键字');
    } catch (BusinessException $e) {
        psAssert(
            $e->getHttpStatus() === 422 && $e->getBizCode() === 40001
            && !str_contains($e->getMessage(), '<script>') && !str_contains($e->getMessage(), $leakKeyword),
            '超长 XSS 关键字错误信息不回显关键字',
            $e->getMessage()
        );
    }

    // 5. 1 字符回落 LIKE：命中 title/subtitle/summary
    $oneTitle = $service->search(['keyword' => '甲', 'category_id' => $catRoot], 1, 20, 'created_at:desc', $h5);
    psAssert(psIds($oneTitle) === [$rTitle] && $oneTitle['total'] === 1, '1 字符关键字 LIKE 命中 title');
    $oneSubtitle = $service->search(['keyword' => '丁', 'category_id' => $catRoot], 1, 20, 'created_at:desc', $h5);
    psAssert(psIds($oneSubtitle) === [$rSubtitle], '1 字符关键字 LIKE 命中 subtitle');
    $oneSummary = $service->search(['keyword' => '戊', 'category_id' => $catRoot], 1, 20, 'created_at:desc', $h5);
    psAssert(psIds($oneSummary) === [$rSummary], '1 字符关键字 LIKE 命中 summary');

    // 6. 强制 LIKE 降级路径：多字符命中 + 通配符转义
    $fallback = $likeService->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 20, 'created_at:desc', $h5);
    psAssert(
        $fallback['total'] === 3
        && in_array($rTitle, psIds($fallback), true)
        && in_array($rSubtitle, psIds($fallback), true)
        && in_array($rSummary, psIds($fallback), true),
        '强制 LIKE 降级路径可用且匹配 3 条'
    );
    foreach (['%', '_', '!'] as $wildcard) {
        $res = $service->search(['keyword' => $wildcard, 'category_id' => $catRoot], 1, 20, 'created_at:desc', $h5);
        psAssert(
            psIds($res) === [$rSpecial] && $res['total'] === 1,
            "LIKE 通配符 {$wildcard} 按字面匹配",
            json_encode(psIds($res))
        );
    }
    $fallbackWild = $likeService->search(['keyword' => '%_', 'category_id' => $catRoot], 1, 20, 'created_at:desc', $h5);
    psAssert(psIds($fallbackWild) === [$rSpecial], '强制 LIKE 降级下通配符组合按字面匹配');

    // 7. 50 字符边界；控制字符清洗不报错
    $kw50Result = $service->search(['keyword' => $kw50, 'category_id' => $catRoot], 1, 20, 'created_at:desc', $h5);
    psAssert(in_array($rKw50, psIds($kw50Result), true), '50 字符关键字允许并命中');
    psExpectField(
        fn () => $service->search(['keyword' => $kw50 . '超', 'category_id' => $catRoot], 1, 20, '', $h5),
        422,
        40001,
        'keyword',
        '51 字符关键字返回 422/40001'
    );
    $nulCleaned = $likeService->search(['keyword' => "相关词\0", 'category_id' => $catRoot], 1, 20, 'created_at:desc', $h5);
    psAssert($nulCleaned['total'] === 3, '控制字符清洗后按去空白关键字搜索');

    // 8. 排序白名单：默认 created_at:desc、updated_at、relevance（LIKE 降级权重可预期）
    $def = $service->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 20, '', $h5);
    psAssert(psIds($def) === [$rSummary, $rSubtitle, $rTitle], '默认排序 created_at:desc 正确', json_encode(psIds($def)));
    $asc = $service->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 20, 'created_at:asc', $h5);
    psAssert(psIds($asc) === [$rTitle, $rSubtitle, $rSummary], 'created_at:asc 正确');
    $upd = $service->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 20, 'updated_at:desc', $h5);
    psAssert(psIds($upd) === [$rTitle, $rSummary, $rSubtitle], 'updated_at:desc 正确');

    $relDesc = $likeService->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 20, 'relevance:desc', $h5);
    psAssert(
        psIds($relDesc) === [$rTitle, $rSubtitle, $rSummary],
        '降级 relevance:desc 按 title>subtitle>summary 权重排序',
        json_encode(psIds($relDesc))
    );
    $relAsc = $likeService->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 20, 'relevance:asc', $h5);
    psAssert(psIds($relAsc) === [$rSummary, $rSubtitle, $rTitle], '降级 relevance:asc 权重倒序正确');
    $relServiceDesc = $service->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 20, 'relevance:desc', $h5);
    $relServiceAsc = $service->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 20, 'relevance:asc', $h5);
    psAssert(
        $relServiceDesc['total'] === 3 && $relServiceAsc['total'] === 3,
        '默认服务 relevance:desc/asc 排序可用'
    );

    psExpectField(
        fn () => $service->search(['keyword' => '相关词'], 1, 20, 'price:asc', $h5),
        422,
        40001,
        'sort',
        '搜索非法排序 price:asc 返回 422/40001'
    );
    psExpectField(
        fn () => $service->search(['keyword' => '相关词'], 1, 20, 'relevance:up', $h5),
        422,
        40001,
        'sort',
        '搜索非法排序 relevance:up 返回 422/40001'
    );
    psExpectField(
        fn () => $service->list(['category_id' => $catRoot], 1, 20, 'relevance:desc', $h5),
        422,
        40001,
        'sort',
        '列表仍不接受 relevance 排序'
    );

    // 9. 分页 page/page_size
    $page1 = $service->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 2, 'created_at:desc', $h5);
    psAssert(
        $page1['total'] === 3 && count($page1['list']) === 2 && $page1['page'] === 1 && $page1['page_size'] === 2
        && psIds($page1) === [$rSummary, $rSubtitle],
        '搜索分页第 1 页正确'
    );
    $page2 = $service->search(['keyword' => '相关词', 'category_id' => $catRoot], 2, 2, 'created_at:desc', $h5);
    psAssert(
        $page2['total'] === 3 && psIds($page2) === [$rTitle],
        '搜索分页第 2 页正确'
    );

    // 10. 筛选：分类（含启用后代）/标签/类型 + 非法值
    $byChild = $service->search(['keyword' => '相关词', 'category_id' => $catChild], 1, 20, '', $h5);
    psAssert(psIds($byChild) === [$rSummary], 'category_id 筛选包含启用后代并隔离其它分类');
    $byRoot = $service->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 20, '', $h5);
    psAssert($byRoot['total'] === 3, 'category_id 根分类包含启用后代资源');
    $byTag1 = $service->search(['keyword' => '相关词', 'tag_id' => $tag1], 1, 20, '', $h5);
    psAssert(psIds($byTag1) === [$rTitle], 'tag_id 筛选生效');
    $byType = $service->search(['keyword' => '相关词', 'type' => 'template'], 1, 20, '', $h5);
    psAssert(psIds($byType) === [$rSubtitle], 'type 筛选生效');
    $byCombined = $service->search(
        ['keyword' => '相关词', 'category_id' => $catRoot, 'tag_id' => $tag2, 'type' => 'document'],
        1,
        20,
        '',
        $h5
    );
    psAssert(psIds($byCombined) === [$rSummary], '分类+标签+类型组合筛选生效');

    psExpectField(
        fn () => $service->search(['keyword' => '相关词', 'type' => 'nope'], 1, 20, '', $h5),
        422,
        40002,
        'type',
        '搜索非法 type 返回 422/40002'
    );
    psExpectField(
        fn () => $service->search(['keyword' => '相关词', 'category_id' => 999999999], 1, 20, '', $h5),
        422,
        40002,
        'category_id',
        '搜索不存在 category_id 返回 422/40002'
    );
    psExpectField(
        fn () => $service->search(['keyword' => '相关词', 'category_id' => 'abc'], 1, 20, '', $h5),
        422,
        40002,
        'category_id',
        '搜索非法 category_id 返回 422/40002'
    );
    psExpectField(
        fn () => $service->search(['keyword' => '相关词', 'tag_id' => 999999999], 1, 20, '', $h5),
        422,
        40002,
        'tag_id',
        '搜索不存在 tag_id 返回 422/40002'
    );
    psExpectField(
        fn () => $service->search(['keyword' => '相关词', 'tag_id' => 'abc'], 1, 20, '', $h5),
        422,
        40002,
        'tag_id',
        '搜索非法 tag_id 返回 422/40002'
    );

    // 11. 可见性：仅 published + 当前端可见；mp-weixin 过滤 link_only；付费包含但标记权益要求
    $h5Vis = $service->search(['keyword' => $visKw, 'category_id' => $catRoot], 1, 100, 'created_at:desc', $h5);
    $h5VisIds = psIds($h5Vis);
    psAssert(
        $h5Vis['total'] === 4
        && in_array($rVisibleHosted, $h5VisIds, true)
        && in_array($rPaid, $h5VisIds, true)
        && in_array($rLink, $h5VisIds, true)
        && in_array($rH5Only, $h5VisIds, true),
        'h5 搜索返回 published 且当前端可见资源（含付费/外链）',
        json_encode($h5VisIds)
    );
    psAssert(
        !in_array($rDraft, $h5VisIds, true) && !in_array($rOffline, $h5VisIds, true)
        && !in_array($rBlocked, $h5VisIds, true) && !in_array($rPending, $h5VisIds, true)
        && !in_array($rMpOnly, $h5VisIds, true) && !in_array($rLinkMp, $h5VisIds, true),
        'h5 搜索排除未发布/非当前端可见资源'
    );

    $mpVis = $service->search(['keyword' => $visKw, 'category_id' => $catRoot], 1, 100, 'created_at:desc', $mp);
    $mpVisIds = psIds($mpVis);
    psAssert(
        $mpVis['total'] === 3
        && in_array($rVisibleHosted, $mpVisIds, true)
        && in_array($rPaid, $mpVisIds, true)
        && in_array($rMpOnly, $mpVisIds, true),
        'mp-weixin 搜索返回当前端可见资源',
        json_encode($mpVisIds)
    );
    psAssert(
        !in_array($rLink, $mpVisIds, true) && !in_array($rLinkMp, $mpVisIds, true)
        && !in_array($rH5Only, $mpVisIds, true),
        'mp-weixin 搜索过滤 link_only 与非当前端资源'
    );

    $iosVis = $service->search(['keyword' => $visKw, 'category_id' => $catRoot], 1, 100, 'created_at:desc', $ios);
    $iosVisIds = psIds($iosVis);
    psAssert(
        in_array($rVisibleHosted, $iosVisIds, true) && in_array($rLink, $iosVisIds, true)
        && !in_array($rPaid, $iosVisIds, true) && !in_array($rH5Only, $iosVisIds, true),
        'app 端（ios）搜索按 app 通道过滤'
    );

    $paidItem = null;
    foreach ($h5Vis['list'] as $item) {
        if ((int) $item['resource_id'] === $rPaid) {
            $paidItem = $item;
            break;
        }
    }
    psAssert(
        is_array($paidItem) && $paidItem['is_paid'] === true && $paidItem['price_cents'] === 1234
        && $paidItem['access_mode'] === 'single_purchase'
        && $paidItem['requires_entitlement'] === true && $paidItem['has_entitlement'] === false,
        '游客搜索付费资源返回价格与 requires_entitlement=true'
    );

    // 登录且有权益：has_entitlement=true, requires_entitlement=false
    $userId = (int) Db::table('user')->insertGetId([
        'nickname' => "搜索用户_{$suffix}", 'avatar' => '', 'status' => 1,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    Db::table('entitlement')->insert([
        'user_id' => $userId, 'resource_id' => $rPaid, 'source_type' => 'admin', 'source_id' => 1,
        'granted_at' => $now, 'expire_at' => null, 'status' => 'active', 'version' => 1, 'updated_at' => $now,
    ]);
    $h5User = psViewer('h5', $userId);
    $userVis = $service->search(['keyword' => $visKw, 'category_id' => $catRoot], 1, 100, 'created_at:desc', $h5User);
    $paidUserItem = null;
    foreach ($userVis['list'] as $item) {
        if ((int) $item['resource_id'] === $rPaid) {
            $paidUserItem = $item;
            break;
        }
    }
    psAssert(
        is_array($paidUserItem) && $paidUserItem['has_entitlement'] === true
        && $paidUserItem['requires_entitlement'] === false,
        '有有效权益用户搜索付费资源 has_entitlement=true'
    );

    // 12. 响应字段与脱敏：不返回存储定位/原始 extra/外链 URL/提取码/管理员字段
    $itemKeys = $h5Vis['list'] === [] ? [] : array_keys($h5Vis['list'][0]);
    $requiredKeys = [
        'resource_id', 'type', 'title', 'storage_kind', 'is_paid', 'access_mode',
        'requires_entitlement', 'price_cents', 'has_entitlement', 'category_ids',
        'tag_ids', 'created_at', 'updated_at',
    ];
    $missingKeys = array_values(array_diff($requiredKeys, $itemKeys));
    psAssert($missingKeys === [], '搜索列表项包含契约必需字段', json_encode($missingKeys));
    $forbidden = [
        'storage_key', 'bucket', 'region', 'checksum_sha256', 'preview_key', 'extra',
        'source_type', 'source_ref', 'created_by', 'admin_id', 'username', 'metadata',
    ];
    $leaked = [];
    foreach ($h5Vis['list'] as $item) {
        $leaked = array_merge($leaked, array_values(array_intersect($forbidden, array_keys($item))));
    }
    psAssert($leaked === [], '搜索结果不含敏感字段', json_encode(array_values(array_unique($leaked))));
    $visJson = json_encode($h5Vis, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    psAssert(
        !str_contains((string) $visJson, 'secret.example')
        && !str_contains((string) $visJson, 'secret/key.pdf')
        && !str_contains((string) $visJson, 'secret-bucket')
        && !str_contains((string) $visJson, 'ABCD'),
        '搜索结果不泄露真实外链 URL/提取码/存储定位'
    );

    // 13. SQL 注入与 XSS：参数绑定、错误/响应不回显关键字
    $injections = [
        "' OR '1'='1",
        "x' OR 1=1 -- ",
        "1; DROP TABLE resource; --",
        '" OR ""="',
        "') OR ('1'='1",
    ];
    foreach ($injections as $injection) {
        $res = $service->search(['keyword' => $injection, 'category_id' => $catRoot], 1, 50, 'created_at:desc', $h5);
        psAssert(
            $res['total'] === 0 && $res['list'] === [],
            'SQL 注入关键字按字面参数处理且不扩大结果集',
            $injection
        );
    }
    $xssKeywords = ['<script>alert(1)</script>', '"><img src=x onerror=alert(1)>'];
    foreach ($xssKeywords as $xss) {
        $res = $service->search(['keyword' => $xss, 'category_id' => $catRoot], 1, 50, 'created_at:desc', $h5);
        $json = json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        psAssert(
            $res['total'] === 0 && !str_contains((string) $json, $xss)
            && !str_contains((string) $json, '<script>') && !str_contains((string) $json, 'onerror'),
            'XSS 关键字不回显到响应',
            $xss
        );
    }

    // 14. FULLTEXT 索引存在时的全文路径验证（无索引环境自动走 LIKE，上面已覆盖）
    $idxRows = Db::query(
        "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resource' AND INDEX_NAME = 'ft_resource_search' LIMIT 1"
    );
    $hasIndex = is_array($idxRows) && $idxRows !== [];
    echo '[INFO] ft_resource_search ' . ($hasIndex ? 'available (FULLTEXT path)' : 'missing (LIKE fallback)') . PHP_EOL;
    if ($hasIndex) {
        $ft = $service->search(['keyword' => '相关词', 'category_id' => $catRoot], 1, 20, 'relevance:desc', $h5);
        psAssert(
            $ft['total'] === 3 && in_array($rTitle, psIds($ft), true)
            && in_array($rSubtitle, psIds($ft), true) && in_array($rSummary, psIds($ft), true),
            'FULLTEXT 路径匹配 title/subtitle/summary 并支持 relevance 排序'
        );
    }
} catch (Throwable $e) {
    psAssert(false, '测试执行异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    try {
        if ($userId > 0) {
            Db::table('entitlement')->where('user_id', $userId)->delete();
            Db::table('user')->where('user_id', $userId)->delete();
        }
        if ($resourceIds !== []) {
            Db::table('entitlement')->whereIn('resource_id', $resourceIds)->delete();
            Db::table('resource_channel')->whereIn('resource_id', $resourceIds)->delete();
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
    } catch (Throwable $e) {
        echo '[WARN] 清理测试数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "PASSED={$passed} FAILED={$failed}" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
