<?php
declare(strict_types=1);

/**
 * 阶段 1B · 后端第二批静态契约核对（无需 PHP 框架/数据库）
 * 覆盖：JSAPI 预支付（mock + 同单幂等）、微信支付 v3 回调验签/解密/幂等/履约/权益/审计、
 *       订单状态主动查单、pay:reconcile 对账命令与差异落库、路由鉴权与敏感信息边界。
 * 用法：php server/tests/p1b2/static_contract_checks.php
 */

$serverDir = dirname(__DIR__, 2);
$passed = 0;
$failed = 0;

function p1b2Assert(bool $cond, string $name, string $detail = ''): void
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

function p1b2Read(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

$client = p1b2Read($serverDir . '/app/payment/WechatPayClient.php');
$payment = p1b2Read($serverDir . '/app/service/PaymentService.php');
$reconcile = p1b2Read($serverDir . '/app/service/ReconcileService.php');
$controller = p1b2Read($serverDir . '/app/api/controller/Payment.php');
$command = p1b2Read($serverDir . '/app/command/PayReconcile.php');
$route = p1b2Read($serverDir . '/route/app.php');
$console = p1b2Read($serverDir . '/config/console.php');
$order = p1b2Read($serverDir . '/app/service/OrderService.php');
$env = p1b2Read($serverDir . '/.env.example');

foreach ([
    '/app/payment/WechatPayClient.php',
    '/app/service/PaymentService.php',
    '/app/service/ReconcileService.php',
    '/app/api/controller/Payment.php',
    '/app/command/PayReconcile.php',
] as $file) {
    p1b2Assert(is_file($serverDir . $file), "存在文件 {$file}");
}

p1b2Assert(
    !str_contains($route, 'api/orders/<order_id>/jsapi')
    && str_contains($route, 'api/payments/jsapi/prepay')
    && str_contains($route, 'api/orders/<order_id>/query')
    && str_contains($route, 'api/payments/wechat/notify'),
    '路由对齐契约：prepay/query/notify，移除契约外 jsapi 别名'
);
p1b2Assert(
    preg_match('/jsapi.*ApiAuth/s', $route) === 1
    && preg_match('/payments\/wechat\/notify.*?\n.*?\n/s', $route) === 1,
    'JSAPI 需 JWT，微信回调节点公开'
);

p1b2Assert(
    str_contains($client, 'WECHAT_PAY_MCHID')
    && str_contains($client, 'WECHAT_PAY_SERIAL_NO')
    && str_contains($client, 'WECHAT_PAY_PRIVATE_KEY')
    && str_contains($client, 'WECHAT_PAY_API_V3_KEY')
    && str_contains($client, 'WECHAT_PAY_APPID')
    && str_contains($client, 'WECHAT_PAY_NOTIFY_URL'),
    '读取 1B 微信支付环境变量'
);
p1b2Assert(
    str_contains($client, '/v3/pay/transactions/jsapi')
    && str_contains($client, '/v3/pay/transactions/out-trade-no/')
    && str_contains($client, '/v3/bill/tradebill')
    && str_contains($client, 'WECHATPAY2-SHA256-RSA2048'),
    '覆盖 JSAPI 下单/查单/账单与请求签名'
);
p1b2Assert(
    str_contains($client, 'Wechatpay-Signature')
    && str_contains($client, 'Wechatpay-Timestamp')
    && str_contains($client, 'Wechatpay-Nonce')
    && str_contains($client, 'Wechatpay-Serial')
    && str_contains($client, 'openssl_verify')
    && str_contains($client, 'openssl_decrypt')
    && str_contains($client, 'aes-256-gcm')
    && str_contains($client, 'TIMESTAMP_TOLERANCE = 300')
    && str_contains($client, 'substr($raw, -16)'),
    '回调验签 + 时间戳 300s + AES-256-GCM 解密'
);
p1b2Assert(
    str_contains($client, 'SecretStoreFactory'),
    '凭据可回退 payment_config + SecretStore'
);

p1b2Assert(
    str_contains($payment, 'jsapiPrepay')
    && str_contains($payment, 'handleWechatNotify')
    && str_contains($payment, 'syncOrderOnQuery')
    && str_contains($payment, 'assertPurchasable')
    && str_contains($payment, '409, 40902')
    && str_contains($payment, '422, 42206'),
    '预支付/回调/查单覆盖端限制与状态/金额错误码'
);
p1b2Assert(
    str_contains($payment, 'mock_prepay_')
    && str_contains($payment, "'mock'")
    && str_contains($payment, "jsapi_prepay:'")
    && str_contains($payment, 'Cache::store'),
    '缺凭据 mock 预支付参数 + 同单缓存幂等'
);
p1b2Assert(
    str_contains($payment, 'appId')
    && str_contains($payment, 'timeStamp')
    && str_contains($payment, 'nonceStr')
    && str_contains($payment, 'paySign'),
    'jsapi_params 对齐 wx.requestPayment'
);
p1b2Assert(
    str_contains($payment, 'transaction_id')
    && str_contains($payment, 'payment_record')
    && str_contains($payment, "'success'")
    && str_contains($payment, 'paid_at')
    && str_contains($payment, "'fulfilled'"),
    '按 transaction_id 幂等写 payment_record 并履约'
);
p1b2Assert(
    str_contains($payment, 'INSERT IGNORE INTO `entitlement`')
    && str_contains($payment, "'order'")
    && str_contains($payment, "'membership'")
    && !str_contains($payment, 'getMembershipUnlocksAll')
    && !str_contains($payment, "insertEntitlement(\$userId, 0, 'membership'")
    && str_contains($payment, "VipPlanDuration")
    && str_contains($payment, "SELECT ?, `resource_id`, 'membership'")
    && str_contains($payment, "`status` = 'published' AND `access_mode` IN ('membership', 'both')"),
    '权益发放幂等，会员按会员专区单条 INSERT IGNORE SELECT 授予并走 P0-10 周期模型'
);
p1b2Assert(
    str_contains($payment, 'payment.notify')
    && str_contains($payment, 'AuditService'),
    '回调履约写审计'
);
p1b2Assert(
    str_contains($payment, "'SUCCESS'")
    && str_contains($payment, "'CLOSED'")
    && str_contains($payment, "'closed'")
    && str_contains($client, 'ORDERNOTEXIST'),
    '主动查单同步 paid/closed 与 ORDERNOTEXIST'
);
p1b2Assert(
    str_contains($order, 'PaymentService')
    && str_contains($order, 'syncOrderOnQuery')
    && str_contains($order, "=== 'created'"),
    '订单状态接口 pending 时主动查单'
);

p1b2Assert(
    str_contains($controller, 'wechatNotify')
    && str_contains($controller, 'getInput')
    && str_contains($controller, 'Response::create')
    && !str_contains(substr($controller, (int) strpos($controller, 'function wechatNotify')), 'ApiResponse'),
    '回调控制器使用原始报文并返回微信协议（非统一 Envelope）'
);
p1b2Assert(
    str_contains($payment, "notifyAck(200, 'SUCCESS'")
    && str_contains($payment, "notifyAck(401, 'FAIL'")
    && str_contains($payment, "notifyAck(400, 'FAIL'")
    && str_contains($payment, "notifyAck(500, 'FAIL'"),
    '回调应答 200 SUCCESS / 401 400 500 FAIL'
);

p1b2Assert(
    str_contains($command, 'pay:reconcile')
    && str_contains($command, "'date'")
    && str_contains($console, 'PayReconcile::class'),
    '注册 pay:reconcile --date 命令'
);
p1b2Assert(
    str_contains($reconcile, "'missing_local'")
    && str_contains($reconcile, "'missing_provider'")
    && str_contains($reconcile, "'amount_mismatch'")
    && str_contains($reconcile, "'status_mismatch'")
    && str_contains($reconcile, 'INSERT IGNORE INTO `pay_reconcile_diff`')
    && str_contains($reconcile, 'parseBillCsv')
    && str_contains($reconcile, 'mockBillCsv'),
    '对账四类差异 + 幂等落库 + mock 账单'
);
p1b2Assert(
    str_contains($reconcile, "'diff_total'")
    && str_contains($reconcile, "'diff_inserted'")
    && str_contains($reconcile, "'by_type'")
    && str_contains($command, 'diff_inserted'),
    '对账输出统计'
);

p1b2Assert(
    str_contains($env, 'WECHAT_PAY_MCHID=')
    && str_contains($env, 'WECHAT_PAY_SERIAL_NO=')
    && str_contains($env, 'WECHAT_PAY_PRIVATE_KEY=')
    && str_contains($env, 'WECHAT_PAY_API_V3_KEY=')
    && str_contains($env, 'WECHAT_PAY_APPID=')
    && str_contains($env, 'WECHAT_PAY_NOTIFY_URL='),
    '.env.example 补齐微信支付占位键'
);
$allNew = $client . $payment . $reconcile . $controller . $command;
p1b2Assert(
    !str_contains($allNew, 'MIIE') && !str_contains($allNew, 'MIIEv'),
    '无硬编码私钥/证书内容'
);

echo PHP_EOL . "p1b2 静态契约核对: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
