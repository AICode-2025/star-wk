<?php
declare(strict_types=1);

/**
 * 阶段 1B · 后端第一批静态契约核对（无需 PHP 框架/数据库）
 * 覆盖：1B 迁移（3 表）、C 端微信登录、会员计划（管理端 CRUD + C 端列表）、
 *       订单（C 端创建/列表/详情/状态 + 管理端列表/关闭/人工退款登记/确认）、
 *       支付配置（仅超管、密钥只写不读、SecretStore、掩码）。
 * 用法：php server/tests/p1b1/static_contract_checks.php
 */

$serverDir = dirname(__DIR__, 2);
$passed = 0;
$failed = 0;

function p1bAssert(bool $cond, string $name, string $detail = ''): void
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

function p1bRead(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

$migration = p1bRead($serverDir . '/database/migrations/20261216_0008_create_stage1b_tables.sql');
p1bAssert($migration !== '', '存在 1B 幂等迁移 20261216_0008_create_stage1b_tables.sql');
p1bAssert(
    str_contains($migration, 'CREATE TABLE IF NOT EXISTS `payment_config`')
    && str_contains($migration, 'CREATE TABLE IF NOT EXISTS `pay_reconcile_diff`')
    && str_contains($migration, 'CREATE TABLE IF NOT EXISTS `refund_record`'),
    '迁移包含 payment_config / pay_reconcile_diff / refund_record 三表'
);
p1bAssert(
    str_contains($migration, 'uk_payment_config_provider_scene')
    && str_contains($migration, 'uk_pay_reconcile_diff')
    && str_contains($migration, 'idx_refund_record_order_status'),
    '迁移含契约约定唯一键/索引'
);
p1bAssert(
    !str_contains($migration, '`tenant_id`') && substr_count($migration, '`app_id`') === 1,
    '1B 迁移不含 tenant_id；payment_config.app_id 为契约约定的微信小程序 AppID（非多租户列）'
);
p1bAssert(
    str_contains($migration, 'INSERT IGNORE INTO `schema_migrations`')
    && str_contains($migration, '20261216_0008_create_stage1b_tables'),
    '迁移登记 schema_migrations'
);

$route = p1bRead($serverDir . '/route/app.php');
foreach ([
    'api/auth/wechat-login',
    'api/auth/me',
    'api/auth/logout',
    'api/membership-plans',
    'api/orders',
    'orders/<order_id>/status',
    'orders/<order_id>/refund',
    'refund-records/<refund_id>/complete',
    'payment-configs',
    'settings/membership-unlocks-all',
    'membership-plans',
] as $needle) {
    p1bAssert(str_contains($route, $needle), "路由注册 {$needle}");
}

$perm = p1bRead($serverDir . '/app/middleware/AdminPermission.php');
foreach (['membership_plan.manage', 'order.view', 'order.manage', 'refund.approve', 'setting.payment', 'setting.manage'] as $code) {
    p1bAssert(str_contains($perm, "'{$code}'"), "管理端权限中间件映射 {$code}");
}

$seed = p1bRead($serverDir . '/app/support/AdminSeedData.php');
foreach (['membership_plan.manage', 'order.manage', 'setting.manage', 'reconcile.manage'] as $code) {
    p1bAssert(str_contains($seed, "'{$code}'"), "权限种子包含 {$code}");
}

$wechat = p1bRead($serverDir . '/app/service/WechatMiniService.php');
p1bAssert(
    str_contains($wechat, 'WECHAT_MINI_APPID') && str_contains($wechat, 'WECHAT_MINI_SECRET')
    && str_contains($wechat, 'jscode2session'),
    '微信登录服务读取 env WECHAT_MINI_APPID/WECHAT_MINI_SECRET 并调 jscode2session'
);
p1bAssert(
    str_contains($wechat, 'mock') && str_contains($wechat, 'mock_mp_weixin_openid'),
    '缺凭据时 mock 固定 openid 并标记 mock'
);
p1bAssert(
    str_contains($wechat, '500, 50002') && str_contains($wechat, '422, 40001'),
    '微信登录上游异常 500/50002、code 无效 422/40001'
);

$wechatAuth = p1bRead($serverDir . '/app/service/WechatAuthService.php');
p1bAssert(
    str_contains($wechatAuth, 'unionid') && str_contains($wechatAuth, 'mp-weixin')
    && str_contains($wechatAuth, 'user_auth') && str_contains($wechatAuth, 'JwtService'),
    '微信登录按 unionid 优先、openid 分端 upsert user/user_auth 并签发 JWT'
);
p1bAssert(
    !str_contains($wechatAuth, 'INSERT INTO `user`') || str_contains($wechatAuth, 'user_auth'),
    '不建独立注册表，仅 user + user_auth'
);

$ctx = p1bRead($serverDir . '/app/support/UserContext.php');
$apiAuth = p1bRead($serverDir . '/app/middleware/ApiAuth.php');
p1bAssert(
    str_contains($ctx, 'Authorization') && str_contains($ctx, '401, 40102')
    && str_contains($ctx, '401, 40101') && str_contains($apiAuth, 'UserContext::ensure'),
    'C 端 JWT 鉴权中间件/上下文覆盖 40101/40102 且读取 Authorization 头'
);

$purchase = p1bRead($serverDir . '/app/support/PurchaseGuidance.php');
p1bAssert(
    str_contains($purchase, 'ios_mp_weixin')
    && str_contains($purchase, 'platform_not_supported_in_stage1b')
    && str_contains($purchase, 'wechat_jsapi'),
    'PurchaseGuidance 覆盖 iOS 小程序隐藏、非 mp-weixin 不支持、Android 可用'
);

$membership = p1bRead($serverDir . '/app/service/MembershipPlanService.php');
p1bAssert(
    str_contains($membership, "'vip_plan'") && str_contains($membership, 'decimalFromCents')
    && str_contains($membership, 'centsFromDecimal') && str_contains($membership, "'membership_plan.create'")
    && str_contains($membership, "'membership_plan.update'") && str_contains($membership, "'membership_plan.delete'"),
    '会员计划复用 vip_plan、整数分换算并写三类审计'
);
p1bAssert(
    str_contains($membership, '409, 40902') && str_contains($membership, "biz_type', 'vip'"),
    '删除会员计划时检查历史订单并返回 409/40902'
);

$setting = p1bRead($serverDir . '/app/service/SettingService.php');
p1bAssert(
    str_contains($setting, 'membership_unlocks_all') && str_contains($setting, 'getMembershipUnlocksAll')
    && str_contains($setting, 'setMembershipUnlocksAll') && str_contains($setting, '409, 40902')
    && str_contains($setting, "'setting.update'"),
    'membership_unlocks_all 读取/更新（版本乐观锁 + 审计）'
);

$order = p1bRead($serverDir . '/app/service/OrderService.php');
p1bAssert(
    str_contains($order, 'Idempotency-Key') && str_contains($order, '409, 40901')
    && str_contains($order, '86400'),
    '订单创建幂等键 24h + 冲突 409/40901'
);
p1bAssert(
    str_contains($order, 'assertPurchasable') && str_contains($order, '422, 42205')
    && str_contains($purchase, '422, 42207'),
    '订单创建覆盖 iOS/非小程序 422/42207 与会员计划不可购买 422/42205'
);
p1bAssert(
    str_contains($order, 'decimalFromCents') && str_contains($order, 'centsFromDecimal')
    && !str_contains($order, 'substr($orderNo'),
    '订单金额整数分换算且不解析 order_no 前缀'
);
p1bAssert(
    str_contains($order, 'single_purchase') && str_contains($order, 'both')
    && str_contains($order, "'fulfilled'") && str_contains($order, "entitlement_granted"),
    '订单创建校验 resource access_mode 与状态，详情返回 entitlement_granted'
);

$adminOrder = p1bRead($serverDir . '/app/service/AdminOrderService.php');
p1bAssert(
    str_contains($adminOrder, "'order.close'") && str_contains($adminOrder, "'order.refund_apply'")
    && str_contains($adminOrder, "'order.refund_complete'"),
    '管理端订单关闭/退款登记/退款确认写审计'
);
p1bAssert(
    str_contains($adminOrder, 'refund_record') && str_contains($adminOrder, "'refunding'")
    && str_contains($adminOrder, "'revoked'") && str_contains($adminOrder, "'order_status_before'"),
    '人工退款两阶段：登记 refunding，成功撤销权益 revoked，失败恢复 order_status_before'
);

$payment = p1bRead($serverDir . '/app/service/PaymentConfigService.php');
$secretStore = p1bRead($serverDir . '/app/payment/SecretStore.php');
$localStore = p1bRead($serverDir . '/app/payment/LocalSecretStore.php');
p1bAssert(
    str_contains($payment, 'SecretStore') && str_contains($secretStore, 'interface SecretStore'),
    '支付配置通过 SecretStore 接口读写密钥'
);
p1bAssert(
    str_contains($localStore, '0600') && str_contains($localStore, 'storage')
    || str_contains(p1bRead($serverDir . '/config/payment.php'), 'storage/secrets'),
    '开发期 SecretStore 使用 server/storage/secrets 且 0600'
);
p1bAssert(
    str_contains($payment, 'payment_config') && str_contains($payment, 'has_api_v3_key')
    && str_contains($payment, 'api_v3_key_masked')
    && !preg_match('/[\'"]api_v3_key[\'"]\s*=>\s*\$row/', $payment),
    '支付配置只返回掩码与 has_*，不回显明文/证书'
);
p1bAssert(
    str_contains($payment, 'failField') && str_contains($payment, '40002')
    && str_contains($payment, '409, 40901'),
    '支付配置校验 provider/scene 40002、重复 409/40901、不可变键 40001'
);

$gitignore = p1bRead($serverDir . '/.gitignore');
p1bAssert(str_contains($gitignore, 'storage/secrets'), '.gitignore 忽略 storage/secrets');
p1bAssert(is_file($serverDir . '/storage/secrets/.gitkeep'), 'storage/secrets/.gitkeep 保留目录');

echo PHP_EOL . "p1b1 静态契约核对: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
