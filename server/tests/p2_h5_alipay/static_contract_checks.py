#!/usr/bin/env python3
"""阶段 2 · p2_h5_alipay 静态契约核对（无需 PHP/MySQL）。

契约基线：openapi.yaml、contracts/admin.yaml 当前版本。
覆盖：通道抽象、H5 微信 JSAPI/MWEB、支付宝 WAP 预支付/回调/查单、订单按 channel 分发、
      PurchaseGuidance 阶段 2 端限制、mock 开关、env 占位与密钥边界。
用法：python3 server/tests/p2_h5_alipay/static_contract_checks.py
"""
from pathlib import Path
import re
import sys

SERVER = Path(__file__).resolve().parents[2]
REPO = SERVER.parent
PASSED = 0
FAILED = 0


def read(rel: str) -> str:
    p = SERVER / rel
    return p.read_text(encoding="utf-8") if p.is_file() else ""


def read_repo(rel: str) -> str:
    p = REPO / rel
    return p.read_text(encoding="utf-8") if p.is_file() else ""


def check(cond: bool, name: str, detail: str = "") -> None:
    global PASSED, FAILED
    if cond:
        PASSED += 1
        print(f"[PASS] {name}" + (f" — {detail}" if detail else ""))
    else:
        FAILED += 1
        print(f"[FAIL] {name}" + (f" — {detail}" if detail else ""))


def has_all(src: str, needles) -> bool:
    return all(n in src for n in needles)


# ---------- 契约基线 ----------
openapi = read_repo("openapi.yaml")
admin_yaml = read_repo("contracts/admin.yaml")
readme_text = read_repo("contracts/README.md")
def contract_version(row_prefix: str) -> str:
    for line in readme_text.splitlines():
        if line.startswith(row_prefix):
            m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", line)
            return m.group(1) if m else ""
    return ""
openapi_version = contract_version("| `../openapi.yaml`")
admin_version = contract_version("| `contracts/admin.yaml`")
check(bool(openapi_version) and re.search(rf"^  version: {re.escape(openapi_version)}\s*$", openapi, re.M) is not None,
      f"openapi.yaml 基线为 {openapi_version or '缺失'}")
check(bool(admin_version) and re.search(rf"^  version: {re.escape(admin_version)}\s*$", admin_yaml, re.M) is not None,
      f"contracts/admin.yaml 基线为 {admin_version or '缺失'}")
for path in [
    "/payments/wechat/h5/prepay",
    "/payments/alipay/wap/prepay",
    "/payments/alipay/notify",
    "/payments/alipay/query",
]:
    check(path in openapi, f"openapi 包含阶段 2 支付路径 {path}")

# ---------- 文件存在 ----------
for rel in [
    "app/payment/PaymentProvider.php",
    "app/payment/PaymentAmount.php",
    "app/payment/AlipaySigner.php",
    "app/payment/AlipayClient.php",
    "app/payment/PaymentChannelFactory.php",
    "app/payment/WechatPayClient.php",
    "app/service/PaymentService.php",
    "app/api/controller/Payment.php",
    "app/service/OrderService.php",
    "app/support/PurchaseGuidance.php",
    "config/payment.php",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

# ---------- 路由与鉴权 ----------
route = read("route/app.php")
route_lines = [ln.strip() for ln in route.splitlines()]
expected_routes = {
    "wechat_h5": "Route::post('api/payments/wechat/h5/prepay', '\\app\\api\\controller\\Payment@wechatH5Prepay')",
    "alipay_wap": "Route::post('api/payments/alipay/wap/prepay', '\\app\\api\\controller\\Payment@alipayWapPrepay')",
    "alipay_query": "Route::post('api/payments/alipay/query', '\\app\\api\\controller\\Payment@alipayQuery')",
    "alipay_notify": "Route::post('api/payments/alipay/notify', '\\app\\api\\controller\\Payment@alipayNotify')",
}
for name, prefix in expected_routes.items():
    idx = next((i for i, ln in enumerate(route_lines) if ln.startswith(prefix)), -1)
    check(idx >= 0, f"注册契约路由 {prefix}")
    block = "\n".join(route_lines[idx:idx + 3]) if idx >= 0 else ""
    if name == "alipay_notify":
        check(idx >= 0 and "ApiAuth" not in block, "支付宝回调为公开路由（不挂 ApiAuth）")
    else:
        check("ApiAuth" in block and "ApiRateLimit" in block, f"{name} 路由挂 ApiRateLimit + ApiAuth")
check("api/payments/wechat/notify" in route, "保留微信回调公开路由")

# ---------- 通道抽象 ----------
provider_iface = read("app/payment/PaymentProvider.php")
check(
    has_all(provider_iface, ["interface PaymentProvider", "provider(): string", "scene(): string", "isMock(): bool", "assertConfigUsable(): void"]),
    "PaymentProvider 接口定义 provider/scene/isMock/assertConfigUsable",
)
factory = read("app/payment/PaymentChannelFactory.php")
check(
    has_all(factory, [
        "'wechat'", "'alipay'", "'mp_weixin_jsapi'", "'h5_weixin_jsapi'", "'h5_weixin_mweb'", "'h5_alipay_wap'",
        "new WechatPayClient", "new AlipayClient", "InputValidator::failField('scene'", "40002",
    ]),
    "PaymentChannelFactory 支持微信三场景 + 支付宝 WAP，非法通道 422/40002",
)
wechat = read("app/payment/WechatPayClient.php")
check(
    has_all(wechat, ["implements PaymentProvider", "public function provider()", "public function scene()"]),
    "WechatPayClient 实现 PaymentProvider 且保留既有结构",
)
alipay = read("app/payment/AlipayClient.php")
check(
    has_all(alipay, ["implements PaymentProvider", "alipay.trade.wap.pay", "alipay.trade.query", "RSA2", "verifyNotify"]),
    "AlipayClient 实现 PaymentProvider、WAP 下单、查单与 RSA2 验签",
)

# ---------- 微信 H5 场景 ----------
check(
    has_all(wechat, ["/v3/pay/transactions/jsapi", "/v3/pay/transactions/h5", "prepayMweb", "h5_info", "Wap"]),
    "微信客户端覆盖公众号 JSAPI 与 MWEB 下单",
)
# H5 AppID 不得回落到小程序 WECHAT_PAY_APPID
load_cfg = wechat[wechat.find("private function loadConfig"):wechat.find("private function resolveSerial")]
check(
    "WECHAT_PAY_H5_APPID" in load_cfg
    and load_cfg.count("WECHAT_PAY_APPID") == 1
    and re.search(r"isH5\(\)", load_cfg) is not None,
    "H5 微信使用 WECHAT_PAY_H5_APPID/payment_config 场景 AppID，禁止回落小程序 AppID",
)
check(
    has_all(wechat, ["WECHAT_PAY_H5_APPID", "WECHAT_PAY_H5_MCHID", "WECHAT_PAY_NOTIFY_URL"]),
    "微信 H5 配置项走环境变量占位",
)

# ---------- 支付宝签名/金额 ----------
amount = read("app/payment/PaymentAmount.php")
check(
    has_all(amount, ["centsFromDecimalStrict", "yuanToCents", "yuanFromCents", "MAX_CENTS", "InvalidArgumentException"]),
    "PaymentAmount 提供严格分/元换算与边界",
)
check(
    "floatval" not in amount and "(float)" not in amount and "round(" not in amount and "number_format" not in amount,
    "金额换算禁止浮点",
)
signer = read("app/payment/AlipaySigner.php")
check(
    has_all(signer, ["signContent", "rsa2Sign", "rsa2Verify", "ksort", "OPENSSL_ALGO_SHA256", "sign_type"]),
    "AlipaySigner 排序待签串（排除 sign/sign_type/空值）+ RSA2 签名验签",
)
check(
    has_all(alipay, ["ALIPAY_APP_ID", "ALIPAY_PRIVATE_KEY", "ALIPAY_PRIVATE_KEY_PATH", "ALIPAY_PUBLIC_KEY", "ALIPAY_PUBLIC_KEY_PATH", "ALIPAY_NOTIFY_URL", "ALIPAY_GATEWAY"]),
    "支付宝配置项走环境变量占位（app_id/私钥/公钥/回调/网关）",
)
check(
    has_all(alipay, ["total_amount", "PaymentAmount::yuanFromCents", "out_trade_no", "product_code", "QUICK_WAP_WAY", "biz_content"]),
    "支付宝 WAP 下单 out_trade_no=order_no，total_amount 由整数分精确换算",
)
check(
    has_all(alipay, ["mock", "isMockAllowed", "PAYMENT_MOCK_ENABLED"]) or has_all(alipay, ["mock", "isMockAllowed"]),
    "支付宝客户端支持显式 mock 开关",
)

# ---------- PaymentService：预支付/回调/查单/channel 分发 ----------
pay = read("app/service/PaymentService.php")
check(
    has_all(pay, [
        "wechatH5Prepay", "alipayWapPrepay", "handleAlipayNotify", "syncOrderOnQuery",
        "PaymentChannelFactory::make", "SCENE_H5_JSAPI", "SCENE_H5_MWEB", "SCENE_ALIPAY_WAP",
    ]),
    "PaymentService 覆盖 H5 微信/支付宝预支付、回调、查单并走通道工厂分发",
)
check(
    has_all(pay, ["PurchaseGuidance::assertH5Purchasable", "422, 42207", "42212", "422, 42209", "409, 40902", "422, 42206"]),
    "支付失败分支覆盖端限制 42207、缺公众号 openid 42212、配置 42209、状态 40902、金额 42206",
)
check(
    has_all(pay, ["user_auth", "'h5'", "openid"]) and "platform', 'h5'" in pay,
    "h5_weixin_jsapi 读取 user_auth(platform=h5) 公众号 openid，缺失 422/42212",
)
check(
    has_all(pay, ["mock_prepay_", "mock.alipay.local", "isMockAllowed"])
    and re.search(r"'mock'\s*=>\s*\$mock", pay) is not None,
    "缺凭据且显式开启 mock 开关时返回 mock 数据并标记 mock=true",
)
check(
    has_all(pay, ["Idempotency-Key", "409, 40901", "idempotency_ttl"]),
    "预支付/支付宝查单支持 Idempotency-Key 24h 幂等与冲突 409/40901",
)
check(
    has_all(pay, ["payment.alipay_notify", "payment.alipay_query_sync", "payment.alipay_notify_rejected", "payment.alipay_query_rejected", "provider"]),
    "支付宝履约/拒绝写契约审计动作并写 payment_record.provider",
)
check(
    has_all(pay, ["payment_record", "transaction_id", "fulfilled", "INSERT IGNORE INTO `entitlement`", "duplicate"]),
    "回调/查单以 payment_record.transaction_id 唯一幂等履约（重复只履约一次）",
)
check(
    has_all(pay, ["TRADE_SUCCESS", "TRADE_FINISHED", "TRADE_CLOSED", "success", "fail"]),
    "支付宝回调仅 TRADE_SUCCESS/TRADE_FINISHED 履约，纯文本 success/fail 应答",
)
check(
    has_all(pay, ["WechatPayClient", "resolveWechatScene", "h5_weixin_jsapi", "h5_weixin_mweb"]),
    "微信回调按订单支付场景解析 H5/小程序配置校验 appid/mchid",
)
check(
    "api_v3_key" not in pay and "private_key_pem" not in pay,
    "PaymentService 不在业务层接触密钥明文",
)

# ---------- 控制器与订单分发 ----------
ctrl = read("app/api/controller/Payment.php")
check(
    has_all(ctrl, ["function wechatH5Prepay", "function alipayWapPrepay", "function alipayNotify", "function alipayQuery", "function wechatNotify"]),
    "Payment 控制器暴露 5 个契约入口",
)
notify_fn = ctrl[ctrl.find("function alipayNotify"):ctrl.find("function alipayQuery")]
check(
    "ApiResponse" not in notify_fn and "getInput" in notify_fn and "post()" in notify_fn and "Response::create" in notify_fn and "text/plain" in notify_fn,
    "支付宝回调解析 x-www-form-urlencoded，返回纯文本（非统一 Envelope）",
)
order_svc = read("app/service/OrderService.php")
check(
    has_all(order_svc, ["queryForUser", "provider", "scene", "TRADE_SUCCESS", "alipayQueryForUser"]) and "provider_trade_state" in order_svc,
    "订单查单按 provider/scene 分发并返回 OrderSyncData（含 provider）",
)
order_ctrl = read("app/api/controller/Order.php")
check(
    has_all(order_ctrl, ["scene", "queryForUser"]) and "alipayQueryForUser" in ctrl,
    "订单控制器支持可选 scene，支付控制器提供支付宝查单入口",
)

# ---------- PurchaseGuidance 阶段 2 ----------
purchase = read("app/support/PurchaseGuidance.php")
check(
    has_all(purchase, ["wechat_h5", "alipay_wap", "purchase_channels", "platform_not_supported_in_stage2", "ios_mp_weixin"]),
    "PurchaseGuidance 阶段 2：H5 开放 wechat_h5/alipay_wap，App 不支持，iOS 小程序隐藏",
)
check(
    has_all(purchase, ["assertPurchasable", "assertH5Purchasable", "422, 42207", "in_array($platform, ['mp-weixin', 'h5']"]),
    "assertPurchasable 允许 H5 与 Android 小程序，拒绝 iOS 小程序/App（422/42207）",
)
check("platform_not_supported_in_stage1b" not in purchase, "移除阶段 1B 的旧不支持原因")

# ---------- 配置与 env 占位 ----------
pay_cfg = read("config/payment.php")
check(
    has_all(pay_cfg, ["'wechat'", "'alipay'", "'h5_weixin_jsapi'", "'h5_weixin_mweb'", "'h5_alipay_wap'", "PAYMENT_MOCK_ENABLED", "'mock_enabled'"]),
    "config/payment.php 启用阶段 2 渠道/场景并读取 PAYMENT_MOCK_ENABLED",
)
env = read(".env.example")
check(
    has_all(env, [
        "PAYMENT_MOCK_ENABLED=", "WECHAT_PAY_H5_APPID=", "WECHAT_PAY_H5_MCHID=",
        "ALIPAY_APP_ID=", "ALIPAY_PRIVATE_KEY=", "ALIPAY_PUBLIC_KEY=", "ALIPAY_NOTIFY_URL=", "ALIPAY_GATEWAY=",
    ]),
    ".env.example 补齐阶段 2 支付环境变量占位",
)
rate = read("app/middleware/ApiRateLimit.php")
check(
    has_all(rate, ["payments/wechat/h5/prepay", "payments/alipay/wap/prepay", "payments/alipay/query"]),
    "ApiRateLimit 覆盖 H5 预支付与支付宝查单作用域",
)

# ---------- 敏感信息边界 ----------
all_new = "\n".join([
    wechat, alipay, provider_iface, factory, amount, signer, pay, ctrl,
    read("app/service/OrderService.php"), purchase, pay_cfg,
])
check("MIIE" not in all_new and "MIIEv" not in all_new, "无硬编码私钥/证书 base64 片段")
check(
    "BEGIN PRIVATE KEY\n" not in all_new and "BEGIN RSA PRIVATE KEY\n" not in all_new,
    "无硬编码私钥内容（仅允许运行时读取）",
)
check(
    "api_v3_key" not in alipay and "ALIPAY_PRIVATE_KEY=" not in alipay and "ALIPAY_PUBLIC_KEY=" not in alipay,
    "代码不写死支付宝/微信密钥值",
)

# ---------- 契约字段对齐 ----------
check(
    has_all(pay + ctrl, ["order_id", "order_no", "provider", "scene", "expires_at", "jsapi_params", "mweb_url", "pay_url", "prepay_id"]),
    "预支付响应字段对齐 WechatH5PrepayData / AlipayWapPrepayData",
)

print(f"\np2_h5_alipay 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
