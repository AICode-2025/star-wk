<?php
declare(strict_types=1);

/**
 * G-6 会员权益发放重复不产生重复记录测试（PaymentService::grantEntitlements + 数据库）
 * 覆盖：单条 INSERT IGNORE ... SELECT 首次发放写入会员专区权益；重复调用返回 0 且权益行数不增加；
 *       不写 resource_id=0 通配。
 * 前置：cd server && php think db:migrate && php think db:seed
 * 用法：cd server && php tests/entitlement/entitlement_no_duplicate_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\service\PaymentService;
use app\service\PublishService;
use app\service\ResourceService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Db;

$passed = 0;
$failed = 0;

function edAssert(bool $cond, string $name, string $detail = ''): void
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

$suffix = bin2hex(random_bytes(4));
$adminId = (int) Db::table('admin_user')->order('admin_id', 'asc')->value('admin_id');
if ($adminId <= 0) {
    echo '[FATAL] 缺少种子管理员，请先执行 php think db:seed' . PHP_EOL;
    exit(1);
}
$ctx = [
    'admin'           => ['admin_id' => $adminId, 'data_scope' => 'all'],
    'permissions'     => AdminSeedData::permissionCodes(),
    'active_role_ids' => [],
    'data_scope'      => 'all',
    'category_ids'    => [],
];

try {
    $now = date('Y-m-d H:i:s');
    $userId = (int) Db::table('user')->insertGetId([
        'nickname'   => "member-idem-{$suffix}",
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $resourceService = new ResourceService(linkWhitelist: new LinkWhitelist(['example.com']));
    $publishService = new PublishService(linkWhitelist: new LinkWhitelist(['example.com']));
    $resource = $resourceService->create([
        'type'         => 'document',
        'title'        => "会员专区-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'membership',
    ], $ctx);
    $resourceId = (int) $resource['resource_id'];
    $publishService->publish($resourceId, ['channels' => ['h5']], $ctx);

    $orderId = 900000000 + random_int(1, 99999999);
    $order = [
        'user_id'  => $userId,
        'order_id' => $orderId,
        'biz_type' => 'vip',
        'biz_id'   => 999999999,
    ];

    $method = new ReflectionMethod(PaymentService::class, 'grantEntitlements');
    $method->setAccessible(true);
    $paymentService = new PaymentService();

    $first = (int) $method->invoke($paymentService, $order, $now);
    $countAfterFirst = (int) Db::table('entitlement')
        ->where('user_id', $userId)
        ->where('source_type', 'membership')
        ->where('source_id', $orderId)
        ->count();
    edAssert($first >= 1, '首次会员权益发放写入新增行', "inserted={$first}, rows={$countAfterFirst}");
    edAssert($countAfterFirst === $first, '首次发放行数与返回受影响行数一致');
    edAssert(
        (int) Db::table('entitlement')
            ->where('user_id', $userId)
            ->where('resource_id', $resourceId)
            ->where('source_type', 'membership')
            ->where('source_id', $orderId)
            ->count() === 1,
        '会员专区资源写入显式权益'
    );
    edAssert(
        (int) Db::table('entitlement')
            ->where('user_id', $userId)
            ->where('resource_id', 0)
            ->count() === 0,
        '不写 resource_id=0 全域通配'
    );

    $second = (int) $method->invoke($paymentService, $order, $now);
    $countAfterSecond = (int) Db::table('entitlement')
        ->where('user_id', $userId)
        ->where('source_type', 'membership')
        ->where('source_id', $orderId)
        ->count();
    edAssert($second === 0, '重复发放返回新增 0 行', "returned={$second}");
    edAssert(
        $countAfterSecond === $countAfterFirst,
        '重复发放不产生重复权益记录',
        "before={$countAfterFirst}, after={$countAfterSecond}"
    );
} catch (Throwable $e) {
    $failed++;
    echo '[FAIL] 测试异常: ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL;
}

echo PHP_EOL . "entitlement_no_duplicate_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
