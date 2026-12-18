<?php
declare(strict_types=1);

/**
 * 阶段 2 · p2_external 验收/失败用例流程测试（service + 数据库；外部 HTTP 用 stub probe，不访问网络）
 * 覆盖：
 *  - 外链白名单：GET/PATCH service 校验（confirm/版本乐观锁/非法域名/禁用 IP 与 userinfo）、version+1、link.whitelist_update 审计；
 *  - 外链巡检：创建（scope=resources/due 失败与成功）、失败重试 2 次、连续 2 次失败判 invalid、
 *    结果写 resource.extra 与 job_item before/after、错误摘要脱敏、失败项重试与上限、审计 link.check/link.check_retry/link.status_change；
 *  - 签名跳转：管理端/ C 端签发（权限/可见性/付费权益/状态/白名单/过期失败用例）、GET /link 校验与 302 目标地址；
 *  - C 端详情 link 摘要不泄露真实外链与提取码。
 * 前置：已执行 php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p2external/external_flow.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\EntitlementService;
use app\service\LinkCheckService;
use app\service\LinkRedirectService;
use app\service\PublicResourceService;
use app\service\ResourceService;
use app\service\SettingService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function p2efAssert(bool $cond, string $name, string $detail = ''): void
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

function p2efExpectBiz(callable $fn, int $http, int $code, string $name, array $requiredFields = []): void
{
    try {
        $fn();
        p2efAssert(false, $name, '未抛出 BusinessException');
    } catch (BusinessException $e) {
        $data = $e->getData();
        $fields = is_array($data) ? ($data['fields'] ?? []) : [];
        $hasFields = true;
        foreach ($requiredFields as $field) {
            if (!is_array($fields) || !array_key_exists($field, $fields)) {
                $hasFields = false;
            }
        }
        p2efAssert(
            $e->getHttpStatus() === $http && $e->getBizCode() === $code && $hasFields,
            $name,
            "http={$e->getHttpStatus()}, code={$e->getBizCode()}, fields=" . json_encode($fields, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $e) {
        p2efAssert(false, $name, get_class($e) . ': ' . $e->getMessage());
    }
}

$suffix = bin2hex(random_bytes(4));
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

$originalWhitelist = Db::table('setting')->where('key', 'link_domain_whitelist')->find();
$settingService = new SettingService();
$createdResourceIds = [];
$createdJobIds = [];

$createLinkResource = static function (string $title, array $extra) use ($context, &$createdResourceIds, $suffix): int {
    $created = (new ResourceService())->create([
        'type'         => 'link',
        'title'        => "p2external-{$title}-{$suffix}",
        'storage_kind' => 'link_only',
        'access_mode'  => 'free',
        'extra'        => $extra,
    ], $context);
    $id = (int) $created['resource_id'];
    $createdResourceIds[] = $id;

    return $id;
};

try {
    // ================= 1. 外链白名单 =================
    p2efExpectBiz(
        fn () => $settingService->updateLinkDomainWhitelist(['domains' => ['example.com']], $context),
        422,
        40001,
        '白名单更新缺少 confirm=true 返回 422/40001',
        ['confirm']
    );
    foreach ([
        ['1.2.3.4'],
        ['user@example.com'],
        ['ftp://example.com'],
        ['*.'],
    ] as $badDomains) {
        p2efExpectBiz(
            fn () => $settingService->updateLinkDomainWhitelist([
                'domains' => $badDomains,
                'confirm' => true,
            ], $context),
            422,
            40001,
            '白名单非法域名被拒：' . json_encode($badDomains, JSON_UNESCAPED_UNICODE),
            ['domains']
        );
    }
    $beforeSetting = $settingService->getLinkDomainWhitelistSetting();
    p2efExpectBiz(
        fn () => $settingService->updateLinkDomainWhitelist([
            'domains'          => ['example.com'],
            'confirm'          => true,
            'expected_version' => (int) $beforeSetting['version'] + 99,
        ], $context),
        409,
        40902,
        'expected_version 不一致返回 409/40902'
    );
    $updatedWhitelist = $settingService->updateLinkDomainWhitelist([
        'domains'          => ['Example.com', '*.allowed.test'],
        'confirm'          => true,
        'expected_version' => (int) $beforeSetting['version'],
        'reason'           => 'p2external 测试',
    ], $context);
    p2efAssert(
        $updatedWhitelist['key'] === 'link_domain_whitelist'
        && $updatedWhitelist['domains'] === ['example.com', '*.allowed.test']
        && (int) $updatedWhitelist['version'] === (int) $beforeSetting['version'] + 1,
        '白名单全量替换成功并规范化、version+1',
        json_encode($updatedWhitelist, JSON_UNESCAPED_UNICODE)
    );
    $auditId = (int) Db::table('audit_log')
        ->where('action', 'link.whitelist_update')
        ->where('object_type', 'setting')
        ->where('object_id', 'link_domain_whitelist')
        ->order('audit_id', 'desc')
        ->value('audit_id');
    p2efAssert($auditId > 0, '白名单更新写审计 link.whitelist_update');
    $getWhitelist = $settingService->getLinkDomainWhitelistSetting();
    p2efAssert(
        $getWhitelist['domains'] === ['example.com', '*.allowed.test']
        && $getWhitelist['updated_at'] !== null,
        '读取白名单返回 domains/version/updated_at'
    );

    // ================= 2. 外链资源与巡检 =================
    $okResourceId = $createLinkResource('ok', [
        'link_url'  => 'https://example.com/s/ok',
        'link_code' => 'abcd',
    ]);
    $failResourceId = $createLinkResource('fail', [
        'link_url' => 'https://sub.allowed.test/s/fail',
    ]);
    $hostedResourceId = (int) (new ResourceService())->create([
        'type'         => 'book',
        'title'        => "p2external-hosted-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'free',
    ], $context)['resource_id'];
    $createdResourceIds[] = $hostedResourceId;

    $checkService = new LinkCheckService();

    p2efExpectBiz(
        fn () => $checkService->create(['scope' => 'resources'], $context, static fn () => ['ok' => true]),
        422,
        40001,
        'scope=resources 缺少 resource_ids 返回 422/40001',
        ['resource_ids']
    );
    p2efExpectBiz(
        fn () => $checkService->create(['scope' => 'resources', 'resource_ids' => [$hostedResourceId]], $context, static fn () => ['ok' => true]),
        422,
        40001,
        'scope=resources 非 link_only 资源返回 422/40001',
        ['resource_ids']
    );
    p2efExpectBiz(
        fn () => $checkService->create(['scope' => 'resources', 'resource_ids' => [$okResourceId, $okResourceId]], $context, static fn () => ['ok' => true]),
        422,
        40001,
        'resource_ids 重复返回 422/40001',
        ['resource_ids']
    );
    p2efExpectBiz(
        fn () => $checkService->create(['scope' => 'due', 'limit' => 501], $context, static fn () => ['ok' => true]),
        422,
        40001,
        'limit 超上限返回 422/40001',
        ['limit']
    );

    $probeCalls = 0;
    $okDetail = $checkService->create(
        ['scope' => 'resources', 'resource_ids' => [$okResourceId], 'reason' => '单元检查'],
        $context,
        static function (string $url, ?string $code) use (&$probeCalls): array {
            $probeCalls++;

            return ['ok' => true, 'http_status' => 200, 'error' => null, 'duration_ms' => 12];
        }
    );
    $okJobId = (int) $okDetail['job']['job_id'];
    $createdJobIds[] = $okJobId;
    p2efAssert(
        $probeCalls === 1 && $okDetail['job']['status'] === 'success'
        && $okDetail['job']['total_count'] === 1 && $okDetail['job']['success_count'] === 1
        && $okDetail['job']['failed_count'] === 0 && $okDetail['job']['invalid_count'] === 0,
        '巡检成功：job 汇总正确',
        json_encode($okDetail['job'], JSON_UNESCAPED_UNICODE)
    );
    $okItem = $okDetail['items'][0] ?? [];
    p2efAssert(
        ($okItem['status'] ?? '') === 'success'
        && ($okItem['after']['link_status'] ?? '') === 'valid'
        && ($okItem['after']['http_status'] ?? 0) === 200
        && ($okItem['after']['fail_count'] ?? -1) === 0,
        '巡检成功：子项 after 快照与状态正确'
    );
    $okRow = Db::table('resource')->where('resource_id', $okResourceId)->find();
    $okExtra = json_decode((string) $okRow['extra'], true);
    p2efAssert(
        ($okExtra['link_status'] ?? '') === 'valid'
        && (int) ($okExtra['fail_count'] ?? -1) === 0
        && (int) ($okExtra['last_http_status'] ?? 0) === 200
        && !empty($okExtra['last_checked_at'])
        && ($okExtra['link_url'] ?? '') === 'https://example.com/s/ok',
        'resource.extra 写入巡检结果且保留 link_url',
        json_encode($okExtra, JSON_UNESCAPED_UNICODE)
    );
    $checkAudit = (int) Db::table('audit_log')
        ->where('action', 'link.check')
        ->where('object_type', 'job')
        ->where('object_id', (string) $okJobId)
        ->count();
    p2efAssert($checkAudit > 0, '创建巡检任务写审计 link.check');

    // 连续失败 2 次判 invalid；单次检查内部失败重试 2 次（共 3 次尝试）
    $failAttempts = 0;
    $failProbe = static function (string $url, ?string $code) use (&$failAttempts): array {
        $failAttempts++;

        return ['ok' => false, 'http_status' => 500, 'error' => "HTTP 500 {$url} {$code}", 'duration_ms' => 8];
    };
    $firstFail = $checkService->create(
        ['scope' => 'resources', 'resource_ids' => [$failResourceId]],
        $context,
        $failProbe
    );
    $firstFailJobId = (int) $firstFail['job']['job_id'];
    $createdJobIds[] = $firstFailJobId;
    $firstFailItem = $firstFail['items'][0] ?? [];
    p2efAssert(
        $failAttempts === 3 && ($firstFailItem['status'] ?? '') === 'failed',
        '单次检查失败重试 2 次（3 次尝试）且子项 failed',
        "attempts={$failAttempts}"
    );
    p2efAssert(
        !str_contains((string) ($firstFailItem['error_message'] ?? ''), 'https://')
        && !str_contains((string) ($firstFailItem['error_message'] ?? ''), 'abcd')
        && str_contains((string) ($firstFailItem['error_message'] ?? ''), '[URL]'),
        '失败摘要脱敏（不含真实 URL/提取码）',
        (string) ($firstFailItem['error_message'] ?? '')
    );
    $failExtra1 = json_decode((string) Db::table('resource')->where('resource_id', $failResourceId)->value('extra'), true);
    p2efAssert(
        (int) ($failExtra1['fail_count'] ?? 0) === 1
        && ($failExtra1['link_status'] ?? null) !== 'invalid',
        '首次失败 fail_count=1 不判 invalid',
        json_encode($failExtra1, JSON_UNESCAPED_UNICODE)
    );

    $secondFail = $checkService->create(
        ['scope' => 'resources', 'resource_ids' => [$failResourceId]],
        $context,
        static fn (string $url, ?string $code): array => ['ok' => false, 'http_status' => 500, 'error' => 'HTTP 500', 'duration_ms' => 5]
    );
    $secondFailJobId = (int) $secondFail['job']['job_id'];
    $createdJobIds[] = $secondFailJobId;
    $secondFailDetail = $checkService->detail($secondFailJobId, $context);
    p2efAssert(
        $secondFailDetail['job']['invalid_count'] === 1
        && ($secondFailDetail['items'][0]['after']['link_status'] ?? '') === 'invalid',
        '连续 2 次失败判 invalid 且 invalid_count=1',
        json_encode($secondFailDetail['job'], JSON_UNESCAPED_UNICODE)
    );
    $failExtra2 = json_decode((string) Db::table('resource')->where('resource_id', $failResourceId)->value('extra'), true);
    p2efAssert(
        (int) ($failExtra2['fail_count'] ?? 0) === 2
        && ($failExtra2['link_status'] ?? '') === 'invalid',
        'resource.extra.link_status=invalid、fail_count=2'
    );
    $statusChangeAudit = (int) Db::table('audit_log')
        ->where('action', 'link.status_change')
        ->where('object_type', 'resource')
        ->where('object_id', (string) $failResourceId)
        ->count();
    p2efAssert($statusChangeAudit > 0, '状态变更写系统审计 link.status_change（actor_id=0）');

    // 巡检列表/筛选/详情失败用例
    $list = $checkService->list(
        ['status' => 'partial_failed', 'created_from' => '', 'created_to' => ''],
        1,
        20,
        'job_id',
        'desc',
        $context
    );
    p2efAssert(is_array($list['list']) && isset($list['total'], $list['page'], $list['page_size']), '巡检任务列表返回分页结构');
    p2efExpectBiz(
        fn () => $checkService->list(['status' => 'unknown'], 1, 20, 'job_id', 'desc', $context),
        422,
        40002,
        '巡检列表非法 status 枚举返回 422/40002'
    );
    p2efExpectBiz(
        fn () => $checkService->list([], 1, 20, 'status', 'desc', $context),
        422,
        40001,
        '巡检列表非法排序字段返回 422/40001'
    );
    p2efExpectBiz(
        fn () => $checkService->detail(99999999, $context),
        404,
        40401,
        '巡检任务不存在返回 404/40401'
    );

    // 失败项重试：confirm=true、仅 failed、retry_count 上限 3
    p2efExpectBiz(
        fn () => $checkService->retryFailed($secondFailJobId, [], $context),
        422,
        40001,
        '重试失败项缺少 confirm=true 返回 422/40001',
        ['confirm']
    );
    p2efExpectBiz(
        fn () => $checkService->retryFailed($secondFailJobId, [
            'confirm'  => true,
            'item_ids' => [(int) $okDetail['items'][0]['item_id']],
        ], $context),
        422,
        40001,
        '重试包含非失败子项返回 422/40001',
        ['item_ids']
    );
    $retryDetail = $checkService->retryFailed(
        $secondFailJobId,
        ['confirm' => true, 'reason' => '重试恢复'],
        $context,
        static fn (string $url, ?string $code): array => ['ok' => true, 'http_status' => 200, 'error' => null, 'duration_ms' => 6]
    );
    p2efAssert(
        $retryDetail['items'][0]['status'] === 'success'
        && $retryDetail['items'][0]['retry_count'] === 1
        && $retryDetail['job']['invalid_count'] === 0,
        '失败项重试成功回写 job_item 与 invalid_count',
        json_encode($retryDetail['items'][0], JSON_UNESCAPED_UNICODE)
    );
    $failExtra3 = json_decode((string) Db::table('resource')->where('resource_id', $failResourceId)->value('extra'), true);
    p2efAssert(
        ($failExtra3['link_status'] ?? '') === 'valid'
        && (int) ($failExtra3['fail_count'] ?? -1) === 0,
        '重试成功后 resource.extra 恢复 valid/fail_count=0'
    );
    $retryAudit = (int) Db::table('audit_log')
        ->where('action', 'link.check_retry')
        ->where('object_type', 'job')
        ->where('object_id', (string) $secondFailJobId)
        ->count();
    p2efAssert($retryAudit > 0, '重试写审计 link.check_retry');

    $secondFailItemId = (int) $retryDetail['items'][0]['item_id'];
    Db::table('job_item')->where('item_id', $secondFailItemId)->update([
        'status'      => 'failed',
        'retry_count' => 3,
        'updated_at'  => date('Y-m-d H:i:s'),
    ]);
    p2efExpectBiz(
        fn () => $checkService->retryFailed($secondFailJobId, ['confirm' => true], $context, static fn () => ['ok' => true]),
        409,
        40902,
        '重试次数达上限 3 返回 409/40902'
    );

    // ================= 3. 签名跳转 =================
    Db::table('resource')->where('resource_id', $okResourceId)->update(['status' => 'published']);
    $okExtra = json_decode((string) Db::table('resource')->where('resource_id', $okResourceId)->value('extra'), true);
    $okExtra['link_status'] = 'valid';
    Db::table('resource')->where('resource_id', $okResourceId)->update([
        'extra' => json_encode($okExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    Db::table('resource')->where('resource_id', $hostedResourceId)->update(['status' => 'published']);

    $redirectService = new LinkRedirectService();
    $adminSigned = $redirectService->adminLinkRedirectUrl($okResourceId, $context);
    p2efAssert(
        $adminSigned['resource_id'] === $okResourceId
        && $adminSigned['expires_in'] >= 60 && $adminSigned['expires_in'] <= 600
        && str_starts_with($adminSigned['url'], "/api/link/{$okResourceId}?sig=")
        && !str_contains(json_encode($adminSigned), 'example.com')
        && !str_contains(json_encode($adminSigned), 'abcd'),
        '管理端签发签名跳转地址且不泄露真实外链/提取码',
        json_encode($adminSigned, JSON_UNESCAPED_UNICODE)
    );
    p2efExpectBiz(
        fn () => $redirectService->adminLinkRedirectUrl($hostedResourceId, $context),
        422,
        42202,
        '管理端签发非 link_only 返回 422/42202'
    );
    $selfContext = $context;
    $selfContext['data_scope'] = 'self';
    $selfContext['admin']['data_scope'] = 'self';
    $selfContext['admin']['admin_id'] = $actorId + 999999;
    p2efExpectBiz(
        fn () => $redirectService->adminLinkRedirectUrl($okResourceId, $selfContext),
        403,
        40301,
        '管理端签发超出数据范围返回 403/40301'
    );

    $viewerH5 = ['platform' => 'h5', 'channel' => 'h5', 'os' => 'other', 'user_id' => null];
    $publicSigned = $redirectService->publicLinkUrl($okResourceId, $viewerH5);
    p2efAssert(
        str_starts_with($publicSigned['url'], "/api/link/{$okResourceId}?sig=")
        && $publicSigned['expires_in'] >= 60 && $publicSigned['expires_in'] <= 600,
        'C 端免费外链游客可签发',
        json_encode($publicSigned, JSON_UNESCAPED_UNICODE)
    );
    $viewerMp = ['platform' => 'mp-weixin', 'channel' => 'mp-weixin', 'os' => 'other', 'user_id' => null];
    p2efExpectBiz(
        fn () => $redirectService->publicLinkUrl($okResourceId, $viewerMp),
        404,
        40401,
        'C 端 mp-weixin 过滤 link_only 返回 404/40401'
    );
    p2efExpectBiz(
        fn () => $redirectService->publicLinkUrl($hostedResourceId, $viewerH5),
        422,
        42202,
        'C 端 hosted 资源调用 link-url 返回 422/42202'
    );

    // 付费资源：未登录 401/40101；已登录无权益 422/42201
    $paidResourceId = $createLinkResource('paid', ['link_url' => 'https://example.com/s/paid']);
    Db::table('resource')->where('resource_id', $paidResourceId)->update([
        'status'      => 'published',
        'access_mode' => 'single_purchase',
        'is_paid'     => 1,
    ]);
    $paidExtra = json_decode((string) Db::table('resource')->where('resource_id', $paidResourceId)->value('extra'), true);
    $paidExtra['link_status'] = 'valid';
    Db::table('resource')->where('resource_id', $paidResourceId)->update([
        'extra' => json_encode($paidExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    p2efExpectBiz(
        fn () => $redirectService->publicLinkUrl($paidResourceId, $viewerH5),
        401,
        40101,
        'C 端付费外链未登录返回 401/40101'
    );
    $viewerUser = $viewerH5;
    $viewerUser['user_id'] = 99999999;
    p2efExpectBiz(
        fn () => $redirectService->publicLinkUrl($paidResourceId, $viewerUser),
        422,
        42201,
        'C 端付费外链已登录无权益返回 422/42201'
    );

    // 失败/过期状态 422/42202；白名单不命中 422/42203
    $invalidResourceId = $createLinkResource('invalid', ['link_url' => 'https://example.com/s/invalid']);
    Db::table('resource')->where('resource_id', $invalidResourceId)->update(['status' => 'published']);
    $invalidExtra = json_decode((string) Db::table('resource')->where('resource_id', $invalidResourceId)->value('extra'), true);
    $invalidExtra['link_status'] = 'invalid';
    Db::table('resource')->where('resource_id', $invalidResourceId)->update([
        'extra' => json_encode($invalidExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    p2efExpectBiz(
        fn () => $redirectService->publicLinkUrl($invalidResourceId, $viewerH5),
        422,
        42202,
        'link_status=invalid 签发返回 422/42202'
    );

    // 签名跳转 follow：成功返回真实外链；篡改/过期 403/40305；不可见 404/40401
    parse_str((string) parse_url($publicSigned['url'], PHP_URL_QUERY), $signedQuery);
    $targetUrl = $redirectService->follow(
        $okResourceId,
        (string) $signedQuery['sig'],
        (int) $signedQuery['exp'],
        $viewerH5
    );
    p2efAssert($targetUrl === 'https://example.com/s/ok', 'GET /link 验签成功返回真实外链用于 302');
    p2efExpectBiz(
        fn () => $redirectService->follow($okResourceId, str_repeat('a', 32), (int) $signedQuery['exp'], $viewerH5),
        403,
        40305,
        'GET /link 签名伪造返回 403/40305'
    );
    $expiredSig2 = $redirectService->sign($okResourceId, time() - 5);
    p2efExpectBiz(
        fn () => $redirectService->follow($okResourceId, $expiredSig2, time() - 5, $viewerH5),
        403,
        40305,
        'GET /link 签名过期返回 403/40305'
    );
    Db::table('resource')->where('resource_id', $invalidResourceId)->update(['status' => 'draft']);
    p2efExpectBiz(
        fn () => $redirectService->follow($invalidResourceId, str_repeat('a', 32), time() + 60, $viewerH5),
        403,
        40305,
        'GET /link 未发布资源签名无效优先 403/40305'
    );
    $draftSig = $redirectService->sign($invalidResourceId, time() + 60);
    p2efExpectBiz(
        fn () => $redirectService->follow($invalidResourceId, $draftSig, time() + 60, $viewerH5),
        404,
        40401,
        'GET /link 未发布资源签名有效但不可见返回 404/40401'
    );

    // 白名单生效校验：空白名单签发 422/42203
    $settingService->updateLinkDomainWhitelist([
        'domains' => [],
        'confirm' => true,
    ], $context);
    p2efExpectBiz(
        fn () => $redirectService->adminLinkRedirectUrl($okResourceId, $context),
        422,
        42203,
        '空白名单 fail-closed 拒绝签发 422/42203'
    );
    $settingService->updateLinkDomainWhitelist([
        'domains' => ['example.com', '*.allowed.test'],
        'confirm' => true,
    ], $context);

    // C 端详情 link 摘要，不泄露真实外链与提取码
    $detail = (new PublicResourceService())->detail($okResourceId, $viewerH5);
    p2efAssert(
        isset($detail['link'])
        && $detail['link']['status'] === 'valid'
        && $detail['link']['available'] === true
        && $detail['link']['requires_code'] === true
        && !str_contains(json_encode($detail, JSON_UNESCAPED_UNICODE), 'example.com')
        && !str_contains(json_encode($detail, JSON_UNESCAPED_UNICODE), 'abcd'),
        'C 端资源详情返回 link 摘要且不泄露真实外链/提取码'
    );
} catch (Throwable $e) {
    p2efAssert(false, '前置异常', get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach ($createdJobIds as $jobId) {
        Db::table('job_item')->where('job_id', $jobId)->delete();
        Db::table('job')->where('job_id', $jobId)->delete();
    }
    foreach ($createdResourceIds as $rid) {
        Db::table('resource_asset')->where('resource_id', $rid)->delete();
        Db::table('resource_channel')->where('resource_id', $rid)->delete();
        Db::table('resource_owner')->where('resource_id', $rid)->delete();
        Db::table('resource_category_rel')->where('resource_id', $rid)->delete();
        Db::table('resource_tag_rel')->where('resource_id', $rid)->delete();
        Db::table('resource')->where('resource_id', $rid)->delete();
    }
    if (is_array($originalWhitelist)) {
        Db::table('setting')->where('key', 'link_domain_whitelist')->update([
            'value'      => $originalWhitelist['value'],
            'type'       => $originalWhitelist['type'],
            'version'    => (int) $originalWhitelist['version'],
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    } else {
        Db::table('setting')->where('key', 'link_domain_whitelist')->delete();
    }
}

echo PHP_EOL . "p2external 流程/失败用例测试: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
