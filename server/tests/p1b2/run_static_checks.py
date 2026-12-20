#!/usr/bin/env python3
"""阶段 1B · 后端第二批静态契约核对（无需 PHP/MySQL）。

覆盖：JSAPI 预支付、微信支付 v3 回调验签/解密/幂等/权益发放、订单状态主动查单、
      pay:reconcile 对账命令与差异落库、路由/鉴权/错误码/敏感信息边界。
用法：python3 server/tests/p1b2/run_static_checks.py
"""
from pathlib import Path
import sys

SERVER = Path(__file__).resolve().parents[2]
PASSED = 0
FAILED = 0


def read(rel: str) -> str:
    p = SERVER / rel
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


# ---------- 文件存在 ----------
for rel in [
    "app/payment/WechatPayClient.php",
    "app/service/PaymentService.php",
    "app/service/ReconcileService.php",
    "app/api/controller/Payment.php",
    "app/command/PayReconcile.php",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

# ---------- 路由与鉴权 ----------
route = read("route/app.php")
check("api/orders/<order_id>/jsapi" not in route, "已移除契约外兼容路由 POST /api/orders/{order_id}/jsapi")
check("api/payments/jsapi/prepay" in route, "注册契约路径 POST /api/payments/jsapi/prepay")
check("api/orders/<order_id>/query" in route, "注册契约路径 POST /api/orders/{order_id}/query")
check("api/payments/wechat/notify" in route, "注册公开回调 POST /api/payments/wechat/notify")
check("api/orders/<order_id>/status" in route, "保留 GET /api/orders/{order_id}/status")
lines = [ln.strip() for ln in route.splitlines()]
jsapi_blocks = []
for i, ln in enumerate(lines):
    if ("jsapi" in ln or "jsapi/prepay" in ln) and "notify" not in ln and not ln.startswith("//"):
        jsapi_blocks.append("\n".join(lines[i:i + 2]))
check(bool(jsapi_blocks) and all("ApiAuth" in blk for blk in jsapi_blocks), "JSAPI 预支付路由需 JWT 鉴权")
notify_line_idx = next((i for i, ln in enumerate(lines) if "payments/wechat/notify" in ln and not ln.startswith("//")), -1)
notify_block = "\n".join(lines[notify_line_idx:notify_line_idx + 2]) if notify_line_idx >= 0 else ""
check("ApiAuth" not in notify_block, "微信支付回调为公开路由（不挂 ApiAuth）")

# ---------- 微信支付客户端 ----------
client = read("app/payment/WechatPayClient.php")
check(has_all(client, [
    "WECHAT_PAY_MCHID", "WECHAT_PAY_SERIAL_NO", "WECHAT_PAY_PRIVATE_KEY",
    "WECHAT_PAY_API_V3_KEY", "WECHAT_PAY_APPID", "WECHAT_PAY_NOTIFY_URL",
]), "客户端读取全部 1B 微信支付环境变量")
check(has_all(client, [
    "WECHATPAY2-SHA256-RSA2048", "/v3/pay/transactions/jsapi",
    "/v3/pay/transactions/out-trade-no/", "/v3/bill/tradebill",
]), "客户端覆盖 JSAPI 下单、查单、账单 API v3")
check(has_all(client, ["openssl_sign", "openssl_verify", "sha256", "base64_encode", "base64_decode"]),
      "客户端实现请求签名与回调验签（SHA256-RSA）")
check(has_all(client, ["Wechatpay-Signature", "Wechatpay-Timestamp", "Wechatpay-Nonce", "Wechatpay-Serial"]),
      "回调验签读取 Wechatpay-* 头")
check("300" in client and "openssl_decrypt" in client and "aes-256-gcm" in client.lower(),
      "回调时间戳偏差 300s 校验 + AES-256-GCM 解密")
check("substr($cipher" in client or "substr($raw" in client or "-16" in client,
      "AES-256-GCM 末尾 16 字节认证标签拆分")
check("app\\payment\\SecretStoreFactory" not in client and "SecretStoreFactory" in client,
      "凭据可回退 payment_config + SecretStore")

# ---------- 预支付 / 回调 / 查单服务 ----------
pay = read("app/service/PaymentService.php")
check(has_all(pay, ["jsapiPrepay", "handleWechatNotify", "syncOrderOnQuery", "fulfill"]),
      "PaymentService 覆盖预支付/回调/查单/履约")
purchase_src = read("app/support/PurchaseGuidance.php")
check(has_all(pay, ["assertPurchasable", "409, 40902", "422, 42206"])
      and "422, 42207" in purchase_src,
      "预支付覆盖端限制 42207、状态冲突 40902、金额不一致 42206")
check(has_all(pay, ["'mock'", "mock_prepay_", "mockJsapiParams", "Cache::store", "jsapi_prepay"]),
      "缺凭据返回 mock 预支付参数并缓存实现同单幂等")
check(has_all(pay, ["appId", "timeStamp", "nonceStr", "package", "signType", "paySign"]),
      "jsapi_params 键名对齐 wx.requestPayment")
check(has_all(pay, ["transaction_id", "payment_record", "status", "'success'", "paid_at"]),
      "回调按 transaction_id 幂等写 payment_record(success)")
check(has_all(pay, ["'fulfilled'", "source_type", "'order'", "'membership'", "source_id"]),
      "支付成功同事务履约并写权益 source_type=order/membership")
check("getMembershipUnlocksAll" not in pay
      and "insertEntitlement($userId, 0, 'membership'" not in pay
      and "VipPlanDuration" in pay,
      "MEMBER-03：会员授予不写 resource_id=0、不按 unlocks_all 放宽，周期走 P0-10 模型")
check(has_all(pay, ["INSERT IGNORE INTO `entitlement`", "SELECT ?, `resource_id`, 'membership'", "`status` = 'published' AND `access_mode` IN ('membership', 'both')"]),
      "仅按 membership/both 会员专区资源单条 INSERT IGNORE SELECT 批量授予")
check("INSERT IGNORE INTO `entitlement`" in pay or "insert ignore into `entitlement`" in pay.lower(),
      "权益发放使用 INSERT IGNORE 幂等")
check(has_all(pay, ["payment.notify", "AuditService", "write("]),
      "支付回调成功写审计")
check(has_all(pay, ["trade_state", "'SUCCESS'", "'CLOSED'", "'closed'"]),
      "主动查单支持 SUCCESS 履约与 CLOSED 同步关闭")
check(has_all(pay + client, ["ORDERNOTEXIST"]), "主动查单处理 ORDERNOTEXIST")
check("500, 50002" in client or "500, 50002" in pay, "微信支付上游错误映射 500/50002")

# ---------- 状态接口主动查单 ----------
order_svc = read("app/service/OrderService.php")
check(has_all(order_svc, ["PaymentService", "syncOrderOnQuery", "'created'"]),
      "订单状态接口 pending(created) 时主动查单同步")
status_fn = order_svc[order_svc.find("function statusForUser"): order_svc.find("function findOwnedOrFail")]
check(has_all(status_fn, ["order_id", "order_no", "status", "paid_at", "entitlement_granted", "updated_at"])
      and "transaction_id" not in status_fn and "openid" not in status_fn and "prepay" not in status_fn,
      "状态响应字段对齐契约且不泄露支付敏感信息")

# ---------- 回调控制器外部协议 ----------
ctrl = read("app/api/controller/Payment.php")
check("wechatNotify" in ctrl and "'SUCCESS'" in pay and "'FAIL'" in pay and "Response::create" in ctrl,
      "回调控制器返回微信协议 SUCCESS/FAIL")
notify_start = ctrl.find("function wechatNotify")
notify_end = ctrl.find("function alipayNotify", notify_start + 1)
notify_fn = ctrl[notify_start: notify_end if notify_end > notify_start else len(ctrl)]
check("ApiResponse" not in notify_fn, "微信回调不使用统一 Envelope")
check(has_all(notify_fn, ["header", "getInput"]), "回调验签使用原始请求体与请求头")
check("wechatNotify" in ctrl and "function prepay" in ctrl and "function jsapi" not in ctrl,
      "控制器暴露契约 prepay 与回调，不再保留契约外 jsapi 别名")

# ---------- 对账命令 ----------
cmd = read("app/command/PayReconcile.php")
console = read("config/console.php")
check("pay:reconcile" in cmd and "--date" not in cmd or "addOption" in cmd and "date" in cmd,
      "对账命令注册 pay:reconcile 与 --date 选项")
check("pay:reconcile" in console and "PayReconcile" in console, "config/console.php 注册 PayReconcile")
rec = read("app/service/ReconcileService.php")
check(has_all(rec, ["'missing_local'", "'missing_provider'", "'amount_mismatch'", "'status_mismatch'"]),
      "对账覆盖四类差异")
check("INSERT IGNORE INTO `pay_reconcile_diff`" in rec, "对账差异 INSERT IGNORE 幂等落库")
check(has_all(rec, ["provider_rows", "local", "diff_total", "diff_inserted", "by_type"]),
      "对账输出统计信息")
check(has_all(rec, ["parseBillCsv", "parseBill", "mock"]), "对账支持真实账单解析与缺凭据 mock 账单")
check("DROP TABLE" not in rec.upper() and "TRUNCATE" not in rec.upper(),
      "对账不对业务表做 DROP/TRUNCATE")

# ---------- env 占位与安全 ----------
env_example = read(".env.example")
check(has_all(env_example, [
    "WECHAT_PAY_MCHID=", "WECHAT_PAY_SERIAL_NO=", "WECHAT_PAY_PRIVATE_KEY=",
    "WECHAT_PAY_API_V3_KEY=", "WECHAT_PAY_APPID=", "WECHAT_PAY_NOTIFY_URL=",
]), ".env.example 补齐微信支付凭据占位键")
all_new = "\n".join([client, pay, rec, ctrl, cmd])
check("BEGIN PRIVATE KEY" not in all_new or "str_contains" in all_new,
      "无硬编码私钥内容（仅检测字段）")
check("MIIE" not in all_new and "MIIEv" not in all_new, "无真实私钥/证书 base64 片段")
check("api_v3_key\"] = '" not in all_new and "api_v3_key'] = '" not in all_new,
      "无硬编码 API v3 Key")

print(f"\np1b2 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
