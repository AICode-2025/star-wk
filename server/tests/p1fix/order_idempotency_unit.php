<?php
declare(strict_types=1);

/**
 * G-2 下单幂等唯一键回读测试（OrderService + 数据库）
 * 覆盖：首次下单写入 idempotency_key/idempotency_hash；清缓存后同 key 同请求触发唯一键冲突回读既有订单；
 *       同 key 不同请求体（visit_id 变化）返回 409/40901；两种场景均不产生重复订单。
 * 前置：cd server && php think db:migrate && php think db:seed
 * 用法：cd server && php tests/p1fix/order_idempotency_unit.php
 */

require __DIR__ . '/../bootstrap.php';

use app\exception\BusinessException;
use app\service\OrderService;
use app\service\PublishService;
use app\service\ResourceService;
use app\support\AdminSeedData;
use app\support\LinkWhitelist;
use think\facade\Cache;
use think\facade\Db;

$passed = 0;
$failed = 0;

function oiAssert(bool $cond, string $name, string $detail = ''): void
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
        'nickname'   => "idem-{$suffix}",
        'avatar'     => '',
        'status'     => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $resourceService = new ResourceService(linkWhitelist: new LinkWhitelist(['example.com']));
    $publishService = new PublishService(linkWhitelist: new LinkWhitelist(['example.com']));
    $resource = $resourceService->create([
        'type'         => 'document',
        'title'        => "幂等下单-{$suffix}",
        'storage_kind' => 'hosted',
        'access_mode'  => 'single_purchase',
        'is_paid'      => true,
        'price_cents'  => 1234,
    ], $ctx);
    $resourceId = (int) $resource['resource_id'];
    $publishService->publish($resourceId, ['channels' => ['h5']], $ctx);

    $service = new OrderService();
    $idemKey = 'idem-order-' . $suffix . '-0001';
    $payload = ['biz_type' => 'resource', 'biz_id' => $resourceId];
    $cacheKey = 'order_create:' . $userId . ':' . hash('sha256', $idemKey);

    $first = $service->create($userId, $payload, 'h5', 'other', $idemKey);
    $orderId = (int) $first['order_id'];
    oiAssert($orderId > 0, '首次下单成功并返回 order_id', "order_id={$orderId}");

    $row = Db::table('order')->where('order_id', $orderId)->find();
    oiAssert(
        $row !== null
        && (string) $row['idempotency_key'] === $idemKey
        && strlen((string) $row['idempotency_hash']) === 64,
        '订单行落库 idempotency_key 与 64 位请求哈希'
    );

    // 清缓存，强制走唯一键冲突路径（模拟并发/缓存失效）
    Cache::store()->delete($cacheKey);
    $second = $service->create($userId, $payload, 'h5', 'other', $idemKey);
    oiAssert(
        (int) $second['order_id'] === $orderId && (string) $second['order_no'] === (string) $first['order_no'],
        '清缓存后同 key 同请求唯一键冲突回读既有订单',
        "order_id={$second['order_id']}"
    );
    oiAssert(
        (int) Db::table('order')->where('user_id', $userId)->count() === 1,
        '唯一键冲突回读不产生重复订单'
    );

    // 同 key 不同请求体（visit_id 变化）→ 请求哈希不一致，409/40901
    Cache::store()->delete($cacheKey);
    $mismatchHttp = 0;
    $mismatchCode = 0;
    try {
        $service->create(
            $userId,
            ['biz_type' => 'resource', 'biz_id' => $resourceId, 'visit_id' => 'visit_idem_' . $suffix . '01'],
            'h5',
            'other',
            $idemKey
        );
    } catch (BusinessException $e) {
        $mismatchHttp = $e->getHttpStatus();
        $mismatchCode = $e->getBizCode();
    }
    oiAssert(
        $mismatchHttp === 409 && $mismatchCode === 40901,
        '同 key 不同请求哈希返回 409/40901',
        "http={$mismatchHttp}, code={$mismatchCode}"
    );
    oiAssert(
        (int) Db::table('order')->where('user_id', $userId)->count() === 1,
        '哈希冲突不产生重复订单'
    );

    // K-05：idempotency_key 为 ascii_bin，大小写不同视为不同 key，不命中既有订单回读
    $upperKey = strtoupper($idemKey);
    $upperResult = $service->create($userId, $payload, 'h5', 'other', $upperKey);
    oiAssert(
        (int) $upperResult['order_id'] !== $orderId,
        '不同大小写 key 视为不同请求并新建订单',
        "lower_order_id={$orderId}, upper_order_id={$upperResult['order_id']}"
    );
    oiAssert(
        (int) Db::table('order')->where('user_id', $userId)->count() === 2,
        '大小写不同 key 各自落库（2 条订单）'
    );
} catch (Throwable $e) {
    $failed++;
    echo '[FAIL] 测试异常: ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL;
}

echo PHP_EOL . "order_idempotency_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
