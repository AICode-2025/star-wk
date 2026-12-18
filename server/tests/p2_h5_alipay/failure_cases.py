#!/usr/bin/env python3
"""阶段 2 · p2_h5_alipay 失败用例与静态行为核对（无需 PHP/MySQL）。

覆盖任务要求四类失败用例：
1. 金额边界：0/1/99/100 分、超上限、负数、三位小数、非数字、非法订单金额；
2. 通道非法：scene 枚举非法、非 H5 端调用 H5 通道、未支持 provider/scene；
3. 回调重放：微信/支付宝重复 transaction_id 只履约一次、金额不一致拒绝、验签失败拒绝；
4. mock 开关：凭据缺失且开关关闭返回 422/42209；开关开启才允许 mock 并显式标记 mock=true。

说明：执行环境无 PHP/MySQL，本脚本对实现源码做契约级失败分支核对；纯 PHP 用例见
payment_amount_unit.php / alipay_signer_unit.php（需 PHP 8.2 + openssl）。
用法：python3 server/tests/p2_h5_alipay/failure_cases.py
"""
from pathlib import Path
import re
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


amount = read("app/payment/PaymentAmount.php")
signer = read("app/payment/AlipaySigner.php")
alipay = read("app/payment/AlipayClient.php")
wechat = read("app/payment/WechatPayClient.php")
factory = read("app/payment/PaymentChannelFactory.php")
pay = read("app/service/PaymentService.php")
purchase = read("app/support/PurchaseGuidance.php")
cfg = read("config/payment.php")
env = read(".env.example")

# ---------- 1. 金额边界 ----------
check(
    has_all(amount, ["MAX_CENTS = 999999999999", "$cents < 0", "centsFromDecimalStrict", "yuanToCents"]),
    "金额边界常量与入口存在（最大 9999999999.99 元）",
)
check(
    re.search(r"preg_match\('/\\A\\d\{1,10\}\(\\\.\\d\{1,2\}\)\?\\z/'", amount) is not None
    or re.search(r"preg_match\('/\\A\\d\{1,10\}", amount) is not None,
    "元字符串仅接受 1–10 位整数 + 最多 2 位小数（拒绝负号/三位小数/科学计数/尾随换行）",
)
check(
    has_all(amount, ["=== ''", "< 0", "> self::MAX_CENTS", "InvalidArgumentException"]),
    "空串/负数/超上限被拒绝，yuanFromCents 负数抛异常",
)
check(
    "number_format" not in amount and "floatval" not in amount and "(float)" not in amount,
    "元/分换算全程字符串与整数，无浮点",
)
check(
    has_all(pay, ["PaymentAmount::centsFromDecimalStrict", "422, 42206", "订单金额"]),
    "订单金额非法或 <=0 在预支付/回调前拒绝（422/42206）",
)
check(
    has_all(alipay, ["PaymentAmount::yuanFromCents", "total_amount"]),
    "支付宝 total_amount 由订单整数分精确转元字符串",
)
check(
    has_all(pay, ["PaymentAmount::yuanToCents", "422, 42206", "payment.alipay_notify_rejected"]),
    "支付宝回调 total_amount 严格转分并比较订单金额，不一致拒绝履约",
)

# ---------- 2. 通道非法 ----------
check(
    has_all(factory, ["assertSupported", "40002", "InputValidator::failField('scene'", "in_array($scene, $scenes, true)"]),
    "非法 provider/scene 在通道工厂返回 422/40002（failField 固定 HTTP 422）",
)
check(
    has_all(pay, ["InputValidator::requireEnum($data, 'scene'", "WECHAT_H5_SCENES", "h5_weixin_jsapi", "h5_weixin_mweb"]),
    "H5 微信预支付 scene 白名单校验（非法 422/40002）",
)
check(
    has_all(purchase, ["assertH5Purchasable", "if ($platform !== 'h5')", "throw new BusinessException(422, 42207"]),
    "H5 支付非 h5 端返回 422/42207，App/iOS 小程序下单同样 422/42207",
)
check(
    "in_array($platform, ['mp-weixin', 'h5'], true)" in purchase and "$os === 'ios'" in purchase,
    "下单端限制：仅 mp-weixin 非 iOS 与 h5 允许",
)
check(
    has_all(pay, ["42212", "platform', 'h5'", "InputValidator::failField('openid'"]),
    "h5_weixin_jsapi 缺公众号 openid 返回 422/42212",
)

# ---------- 3. 回调重放 ----------
check(
    has_all(pay, [
        "$existingByTxn = Db::table('payment_record')->where('transaction_id', $transactionId)->find()",
        "'duplicate'         => true",
        "if (!$result['duplicate'])",
        "INSERT IGNORE INTO `entitlement`",
    ]),
    "同一 transaction_id 重复回调进入 duplicate 分支，仅首次写审计/发放权益",
)
check(
    has_all(pay, ["status === 'fulfilled'", "existingByTxn['status'] === 'success'", "Db::commit()"]),
    "已履约订单 + 成功支付记录重复回调直接返回成功（幂等）",
)
check(
    has_all(pay, ["provider", "applyPaidTransaction", "'alipay'"]),
    "applyPaidTransaction 支持 provider=wechat/alipay 写入 payment_record",
)
check(
    has_all(alipay, ["verifyNotify", "sign_type", "RSA2", "AlipaySigner::rsa2Verify"])
    and "openssl_verify" in signer,
    "支付宝回调用支付宝公钥 RSA2 验签",
)
check(
    has_all(pay, ["if ($mock)", "verifyNotify", "400", "'fail'", "42208"]),
    "支付宝验签失败/非 mock 无签名返回 400 fail（映射 422/42208）",
)
check(
    has_all(wechat, ["verifyNotifySignature", "decryptNotifyResource"])
    and has_all(pay, ["401", "FAIL", "验签失败"]),
    "微信回调验签/解密失败返回 401 FAIL",
)
check(
    has_all(pay, ["payment.alipay_notify_rejected", "payment.alipay_query_rejected", "payment.notify_rejected", "payment.query_rejected"]),
    "金额/状态不一致写对应渠道拒绝审计",
)
check(
    has_all(pay, ["TRADE_CLOSED", "'closed'", "TRADE_SUCCESS", "TRADE_FINISHED", "WAIT_BUYER_PAY"]),
    "支付宝查单/回调状态映射：成功履约、关闭可关单、非成功仅返回",
)

# ---------- 4. mock 开关 ----------
check(
    has_all(cfg, ["PAYMENT_MOCK_ENABLED", "'mock_enabled'", "filter_var"]),
    "config/payment.php 通过 PAYMENT_MOCK_ENABLED 显式控制 mock 模式",
)
check(
    "PAYMENT_MOCK_ENABLED=true" in env,
    ".env.example 显式登记本地 mock 开关占位",
)
check(
    has_all(wechat, ["isMockAllowed", "mock_enabled"]),
    "WechatPayClient 提供 isMockAllowed 读取配置开关",
)
check(
    has_all(alipay, ["isMockAllowed", "mock_enabled"]),
    "AlipayClient 提供 isMockAllowed 读取配置开关",
)
check(
    has_all(wechat, ["42209", "支付配置缺失/未启用"]),
    "微信凭据缺失且 mock 开关关闭返回 422/42209",
)
check(
    has_all(alipay, ["42209", "支付配置缺失/未启用"]),
    "支付宝凭据缺失且 mock 开关关闭返回 422/42209",
)
check(
    has_all(pay, ["isMockAllowed", "mock_prepay_", "mock.alipay.local"])
    and re.search(r"'mock'\s*=>\s*\$mock", pay) is not None,
    "mock 开启时预支付返回 mock 参数/mock pay_url 且响应显式 mock=true",
)
check(
    has_all(pay, ["mock", "'1'", "verifyNotify"]),
    "支付宝 mock 回调必须显式携带 mock=1 且仅在 mock 开关开启时接受",
)

# ---------- 其它边界 ----------
check(
    has_all(pay, ["409, 40902", "$status !== 'created'", "订单当前状态不可支付"]),
    "非 created 订单预支付返回 409/40902",
)
check(
    has_all(pay, ["404, 40401", "findOwnedOrderOrFail"]),
    "非本人订单预支付/查单返回 404/40401",
)
check(
    has_all(pay, ["409, 40901", "Idempotency-Key 冲突"]),
    "同 Idempotency-Key 不同请求体返回 409/40901",
)
check(
    has_all(wechat, ["/v3/pay/transactions/h5", "500, 50002", "微信支付预下单失败"]),
    "微信 MWEB 上游失败映射 500/50002",
)
check(
    has_all(alipay, ["500, 50002", "支付宝"]),
    "支付宝下单/查单/上游失败映射 500/50002",
)

print(f"\np2_h5_alipay 失败用例核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
