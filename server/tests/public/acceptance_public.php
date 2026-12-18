<?php
declare(strict_types=1);

/**
 * 阶段 1A · p1a_cend_api HTTP 验收脚本（C 端公共读接口）
 * 覆盖：GET /api/resources、/api/resources/{id}、/api/search、/api/categories/tree、/api/tags；
 *       统一响应与 request_id、分页/排序/筛选/422/404、端过滤与 link_only、脱敏字段不泄露。
 * 前置：已执行 php think db:migrate && php think db:seed，且服务已启动（php think run -H 127.0.0.1 -p 8899）
 * 用法：cd server && php tests/public/acceptance_public.php [http://127.0.0.1:8899]
 */

require __DIR__ . '/../bootstrap.php';

use think\facade\Db;

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8899', '/');
$passed = 0;
$failed = 0;

function pubHttp(string $method, string $url, array $headers = []): array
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
                $respHeaders[$name] = trim(substr($line, $pos + 1));
            }
            return strlen($line);
        },
    ]);
    if ($headers !== []) {
        $pairs = [];
        foreach ($headers as $k => $v) {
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

function pubEnvelopeOk(array $r, string $name): void
{
    $json = $r['json'];
    pubAssert(
        is_array($json) && ($json['code'] ?? null) === 0 && ($json['message'] ?? null) === 'ok'
        && is_string($json['request_id'] ?? null) && $json['request_id'] !== ''
        && ($r['headers']['x-request-id'] ?? '') === ($json['request_id'] ?? ''),
        $name,
        'status=' . $r['status'] . ' body=' . substr((string) $r['body'], 0, 200)
    );
}

function pubHasForbiddenKey(mixed $data, array $forbidden): bool
{
    if (!is_array($data)) {
        return false;
    }
    foreach ($data as $key => $value) {
        if (is_string($key) && in_array($key, $forbidden, true)) {
            return true;
        }
        if (is_array($value) && pubHasForbiddenKey($value, $forbidden)) {
            return true;
        }
    }
    return false;
}

$suffix = bin2hex(random_bytes(4));
$categoryIds = [];
$tagIds = [];
$resourceIds = [];
$adminId = 0;

try {
    $now = date('Y-m-d H:i:s');
    $catRoot = (int) Db::table('resource_category')->insertGetId([
        'parent_id' => 0, 'name' => "验收根分类_{$suffix}", 'slug' => "acc-root-{$suffix}",
        'sort' => 1, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $categoryIds[] = $catRoot;
    $catChild = (int) Db::table('resource_category')->insertGetId([
        'parent_id' => $catRoot, 'name' => "验收子分类_{$suffix}", 'slug' => "acc-child-{$suffix}",
        'sort' => 2, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $categoryIds[] = $catChild;
    $catDisabled = (int) Db::table('resource_category')->insertGetId([
        'parent_id' => 0, 'name' => "验收禁用分类_{$suffix}", 'slug' => "acc-disabled-{$suffix}",
        'sort' => 0, 'status' => 0, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $categoryIds[] = $catDisabled;

    $tag = (int) Db::table('resource_tag')->insertGetId([
        'name' => "验收标签_{$suffix}", 'slug' => "acc-tag-{$suffix}", 'status' => 1,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $tagIds[] = $tag;
    $tagDisabled = (int) Db::table('resource_tag')->insertGetId([
        'name' => "验收禁用标签_{$suffix}", 'slug' => "acc-tag-disabled-{$suffix}", 'status' => 0,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $tagIds[] = $tagDisabled;

    $adminId = (int) Db::table('admin_user')->insertGetId([
        'username'      => "acc_creator_{$suffix}",
        'password_hash' => 'not-a-real-hash',
        'status'        => 1,
        'created_at'    => $now,
        'updated_at'    => $now,
    ]);
    Db::table('admin_profile')->insert([
        'admin_id' => $adminId, 'display_name' => '验收创作者', 'updated_at' => $now,
    ]);

    $insertResource = function (array $data) use ($now): int {
        $row = array_merge([
            'type' => 'document', 'extra' => null, 'format' => 'pdf',
            'title' => 'ok', 'subtitle' => '', 'summary' => null, 'size_bytes' => 0,
            'storage_kind' => 'hosted', 'storage_key' => 'secret/key.pdf', 'storage_provider' => 'cos',
            'bucket' => 'secret-bucket', 'region' => 'ap-shanghai',
            'checksum_sha256' => str_repeat('b', 64), 'preview_key' => 'secret/preview.png',
            'metadata' => null, 'license_type' => 'original', 'license_status' => 'valid',
            'source_type' => 'internal', 'source_ref' => 'secret/ref', 'version' => 1,
            'is_paid' => 0, 'price' => '0.00', 'access_mode' => 'free', 'status' => 'published',
            'created_at' => $now, 'updated_at' => $now,
        ], $data);
        if (is_array($row['extra'])) {
            $row['extra'] = json_encode($row['extra'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (is_array($row['metadata'])) {
            $row['metadata'] = json_encode($row['metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return (int) Db::table('resource')->insertGetId($row);
    };
    $setChannels = function (int $id, array $channels) use ($now): void {
        foreach ($channels as $channel) {
            Db::table('resource_channel')->insert([
                'resource_id' => $id, 'channel' => $channel,
                'platform'    => $channel === 'app' ? 'android' : $channel,
                'is_visible'  => 1, 'sort' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    };

    $rHosted = $insertResource([
        'title'      => "验收公开资源{$suffix}",
        'summary'    => "验收搜索词{$suffix}",
        'size_bytes' => 1024,
        'extra'      => ['subtype' => 'source_code', 'channels' => ['h5', 'mp-weixin', 'app'], 'external_url' => 'https://secret.example'],
        'metadata'   => ['author' => '验收作者'],
    ]);
    $resourceIds[] = $rHosted;
    $setChannels($rHosted, ['h5', 'mp-weixin', 'app']);
    Db::table('resource_owner')->insert([
        'resource_id' => $rHosted, 'created_by' => $adminId, 'created_at' => $now, 'updated_at' => $now,
    ]);
    Db::table('resource_category_rel')->insert(['resource_id' => $rHosted, 'category_id' => $catRoot, 'created_at' => $now]);
    Db::table('resource_tag_rel')->insert(['resource_id' => $rHosted, 'tag_id' => $tag, 'created_at' => $now]);

    $rLinkMp = $insertResource([
        'title' => "验收小程序外链{$suffix}", 'format' => 'url',
        'storage_kind' => 'link_only', 'storage_key' => '', 'size_bytes' => 0,
        'extra' => ['channels' => ['mp-weixin']],
    ]);
    $resourceIds[] = $rLinkMp;
    $setChannels($rLinkMp, ['mp-weixin']);
    Db::table('resource_category_rel')->insert(['resource_id' => $rLinkMp, 'category_id' => $catChild, 'created_at' => $now]);

    $rPaid = $insertResource([
        'title' => "验收付费资源{$suffix}", 'is_paid' => 1, 'price' => '9.90',
        'access_mode' => 'membership', 'extra' => ['channels' => ['h5']],
    ]);
    $resourceIds[] = $rPaid;
    $setChannels($rPaid, ['h5']);
    Db::table('resource_category_rel')->insert(['resource_id' => $rPaid, 'category_id' => $catRoot, 'created_at' => $now]);

    $rDraft = $insertResource([
        'title' => "验收草稿{$suffix}", 'status' => 'draft', 'extra' => ['channels' => ['h5']],
    ]);
    $resourceIds[] = $rDraft;
    $setChannels($rDraft, ['h5']);

    // 1. 列表
    $r = pubHttp('GET', $base . '/api/resources?category_id=' . $catRoot . '&page=1&page_size=10&sort=created_at:desc', [
        'X-Client-Platform' => 'h5',
    ]);
    pubEnvelopeOk($r, 'GET /api/resources 200 统一响应');
    $list = $r['json']['data']['list'] ?? [];
    $listIds = array_map(fn ($i) => (int) $i['resource_id'], is_array($list) ? $list : []);
    pubAssert(
        in_array($rHosted, $listIds, true) && !in_array($rPaid, $listIds, true)
        && !in_array($rDraft, $listIds, true) && !in_array($rLinkMp, $listIds, true),
        '列表仅返回 published+free+h5 可见资源',
        json_encode($listIds)
    );
    pubAssert(
        ($r['json']['data']['total'] ?? -1) === 1 && ($r['json']['data']['page'] ?? 0) === 1
        && ($r['json']['data']['page_size'] ?? 0) === 10,
        '列表分页结构正确'
    );
    $forbidden = ['storage_key', 'bucket', 'region', 'checksum_sha256', 'preview_key', 'extra', 'source_type', 'source_ref', 'created_by', 'admin_id', 'username', 'assets'];
    pubAssert(!pubHasForbiddenKey($r['json']['data'] ?? [], $forbidden), '列表响应不含敏感字段');

    $r = pubHttp('GET', $base . '/api/resources?category_id=' . $catRoot, ['X-Client-Platform' => 'mp-weixin']);
    $mpIds = array_map(fn ($i) => (int) $i['resource_id'], $r['json']['data']['list'] ?? []);
    pubAssert(in_array($rHosted, $mpIds, true) && !in_array($rLinkMp, $mpIds, true), 'mp-weixin 列表过滤 link_only');

    $r = pubHttp('GET', $base . '/api/resources?sort=bad');
    pubAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001, '非法 sort 返回 422/40001', 'status=' . $r['status']);
    $r = pubHttp('GET', $base . '/api/resources?type=bad');
    pubAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40002, '非法 type 返回 422/40002', 'status=' . $r['status']);
    $r = pubHttp('GET', $base . '/api/resources', ['X-Client-Platform' => 'bad']);
    pubAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40002, '非法 X-Client-Platform 返回 422/40002', 'status=' . $r['status']);

    // 2. 详情
    $r = pubHttp('GET', $base . '/api/resources/' . $rHosted, ['X-Client-Platform' => 'h5']);
    pubEnvelopeOk($r, 'GET /api/resources/{id} 200 统一响应');
    $detail = $r['json']['data'] ?? [];
    pubAssert(
        ($detail['resource_id'] ?? 0) === $rHosted && ($detail['title'] ?? '') === "验收公开资源{$suffix}"
        && ($detail['storage_kind'] ?? '') === 'hosted' && ($detail['requires_entitlement'] ?? null) === false
        && ($detail['price_cents'] ?? null) === 0 && ($detail['creator_display_name'] ?? null) === '验收创作者',
        '详情公开字段与 creator_display_name 正确',
        json_encode($detail, JSON_UNESCAPED_UNICODE)
    );
    pubAssert(!pubHasForbiddenKey($detail, $forbidden), '详情响应不含敏感字段');
    pubAssert(
        !str_contains((string) $r['body'], 'secret/key.pdf')
        && !str_contains((string) $r['body'], 'secret-bucket')
        && !str_contains((string) $r['body'], 'secret.example')
        && !str_contains((string) $r['body'], "acc_creator_{$suffix}"),
        '详情响应体不泄露存储/外链/管理员信息'
    );

    $r = pubHttp('GET', $base . '/api/resources/' . $rPaid, ['X-Client-Platform' => 'h5']);
    $paidDetail = $r['json']['data'] ?? [];
    pubAssert(
        ($paidDetail['requires_entitlement'] ?? null) === true && ($paidDetail['price_cents'] ?? null) === 990
        && ($paidDetail['is_paid'] ?? null) === true && ($paidDetail['access_mode'] ?? '') === 'membership',
        '付费资源详情返回 requires_entitlement=true 与 price_cents'
    );

    $r = pubHttp('GET', $base . '/api/resources/' . $rDraft);
    pubAssert($r['status'] === 404 && ($r['json']['code'] ?? 0) === 40401, 'draft 详情 404/40401', 'status=' . $r['status']);
    $r = pubHttp('GET', $base . '/api/resources/' . $rLinkMp, ['X-Client-Platform' => 'mp-weixin']);
    pubAssert($r['status'] === 404 && ($r['json']['code'] ?? 0) === 40401, 'mp-weixin link_only 详情 404/40401', 'status=' . $r['status']);
    $r = pubHttp('GET', $base . '/api/resources/999999999');
    pubAssert($r['status'] === 404 && ($r['json']['code'] ?? 0) === 40401, '不存在资源 404/40401', 'status=' . $r['status']);
    $r = pubHttp('GET', $base . '/api/resources/abc');
    pubAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001, '非法 resource_id 返回 422/40001', 'status=' . $r['status']);

    // 3. 搜索
    $r = pubHttp('GET', $base . '/api/search?keyword=' . urlencode("验收搜索词{$suffix}"));
    pubEnvelopeOk($r, 'GET /api/search 200 统一响应');
    $searchIds = array_map(fn ($i) => (int) $i['resource_id'], $r['json']['data']['list'] ?? []);
    pubAssert($searchIds === [$rHosted], '搜索命中公开资源');
    $r = pubHttp('GET', $base . '/api/search?keyword=');
    pubAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001, '搜索空 keyword 返回 422/40001', 'status=' . $r['status']);

    // 4. 分类树
    $r = pubHttp('GET', $base . '/api/categories/tree');
    pubEnvelopeOk($r, 'GET /api/categories/tree 200 统一响应');
    $treeNodes = is_array($r['json']['data'] ?? null) ? $r['json']['data'] : [];
    $findNode = function (array $nodes, int $id) use (&$findNode): ?array {
        foreach ($nodes as $node) {
            if ((int) ($node['category_id'] ?? 0) === $id) {
                return $node;
            }
            $children = is_array($node['children'] ?? null) ? $node['children'] : [];
            $found = $findNode($children, $id);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    };
    $rootNode = $findNode($treeNodes, $catRoot);
    $childNode = $findNode($treeNodes, $catChild);
    $disabledNode = $findNode($treeNodes, $catDisabled);
    pubAssert(
        $rootNode !== null && $childNode !== null && $disabledNode === null
        && is_array($rootNode['children'] ?? null) && ($rootNode['status'] ?? '') === 'active',
        '分类树仅 active 且 children 递归'
    );

    // 5. 标签
    $r = pubHttp('GET', $base . '/api/tags?keyword=' . urlencode("验收标签_{$suffix}") . '&page=1&page_size=10');
    pubEnvelopeOk($r, 'GET /api/tags 200 统一响应');
    $tags = $r['json']['data']['list'] ?? [];
    pubAssert(
        count($tags) === 1 && (int) ($tags[0]['tag_id'] ?? 0) === $tag && ($tags[0]['status'] ?? '') === 'active',
        '标签列表仅 active 且关键词生效'
    );
    $r = pubHttp('GET', $base . '/api/tags?sort=status:desc');
    pubAssert($r['status'] === 422 && ($r['json']['code'] ?? 0) === 40001, '标签非法 sort 返回 422/40001', 'status=' . $r['status']);
} catch (Throwable $e) {
    pubAssert(false, '验收执行异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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
        echo '[WARN] 清理验收数据失败: ' . $e->getMessage() . PHP_EOL;
    }
}

echo PHP_EOL . "PASSED={$passed} FAILED={$failed}" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
