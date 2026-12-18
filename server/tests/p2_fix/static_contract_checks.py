#!/usr/bin/env python3
"""阶段 2 验收 P1/P2 缺陷修复静态用例（无需 PHP/MySQL）。

覆盖验收报告 §7：
  P1-01 LinkCheckService job_item 写 target_type/target_key（uk_job_item_target 兼容）
  P1-02 PaymentConfigService 阶段 2 渠道/场景/平台 + 支付宝公钥掩码 + 迁移 0013 + SecretStore
  P1-03 H5 微信 OAuth authorize/callback 路由、实现、env 占位与显式 mock
  P1-04 外链签名密钥 fail-closed（无硬编码回退）
  P2-01 LinkWhitelist 拒绝 userinfo 与 IP 字面量
  P2-02 0012 第 3 步先查 information_schema 再 ALTER
  P2-05 .env.example PAYMENT_MOCK_ENABLED 默认 false
  P2-06 p2_biji 静态脚本版本注释清理
用法：python3 server/tests/p2_fix/static_contract_checks.py
"""
from pathlib import Path
import re
import sys

SERVER = Path(__file__).resolve().parents[2]
ROOT = SERVER.parent
PASSED = 0
FAILED = 0


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8") if path.is_file() else ""


def rel(path: str) -> str:
    return read(SERVER / path)


def check(cond: bool, name: str, detail: str = "") -> None:
    global PASSED, FAILED
    if cond:
        PASSED += 1
        print(f"[PASS] {name}")
    else:
        FAILED += 1
        print(f"[FAIL] {name}" + (f" — {detail}" if detail else ""))


def has_all(src: str, needles) -> bool:
    return all(n in src for n in needles)


route = rel("route/app.php")
auth_ctrl = rel("app/api/controller/Auth.php")
wechat_cfg = rel("config/wechat.php")
oauth_svc = rel("app/service/H5OauthService.php")
link_check = rel("app/service/LinkCheckService.php")
pay_cfg_svc = rel("app/service/PaymentConfigService.php")
link_cfg = rel("config/link.php")
link_redirect = rel("app/service/LinkRedirectService.php")
link_whitelist = rel("app/support/LinkWhitelist.php")
env_example = rel(".env.example")
mig_0012 = rel("database/migrations/20261217_0012_extend_job_item_targets.sql")
mig_0013 = rel("database/migrations/20261217_0013_add_payment_config_alipay_columns.sql")
local_store = rel("app/payment/LocalSecretStore.php")
biji_static = rel("tests/p2_biji/static_contract_checks.py")
rate_limit_cfg = rel("config/rate_limit.php")
rate_limit_mw = rel("app/middleware/ApiRateLimit.php")

# ---------- P1-01 ----------
m = re.search(r"Db::table\('job_item'\)->insertGetId\(\[(.*?)\]\)", link_check, re.S)
fields = m.group(1) if m else ""
check(
    re.search(r"'target_type'\s*=>\s*'resource'", fields) is not None
    and re.search(r"'target_key'\s*=>\s*'resource:'\s*\.\s*\$resourceId", fields) is not None,
    "P1-01 LinkCheckService 子项显式写 target_type=resource 与 target_key=resource:<id>",
)

# ---------- P1-02 ----------
scenes = re.search(r"SCENE_ENUM = \[(.*?)\];", pay_cfg_svc, re.S)
scene_body = scenes.group(1) if scenes else ""
check(
    all(s in scene_body for s in ["mp_weixin_jsapi", "h5_weixin_jsapi", "h5_weixin_mweb", "h5_alipay_wap"]),
    "P1-02 PaymentConfigService SCENE_ENUM 含阶段 2 场景 h5_weixin_mweb",
    scene_body,
)
check(
    "1B 仅支持 wechat + mp_weixin_jsapi" not in pay_cfg_svc
    and "仅支持 mp-weixin" not in pay_cfg_svc,
    "P1-02 移除 1B 场景/平台限制提示",
)
check(
    all(x in pay_cfg_svc for x in [
        "alipay_public_key_pem", "alipay_public_key_masked", "has_alipay_public_key",
    ]),
    "P1-02 支付配置支持支付宝公钥只写字段、掩码与 has_ 标记",
)
check(
    re.search(r"'wechat'\s*=>\s*\[[^\]]*'mp_weixin_jsapi'[^\]]*'h5_weixin_jsapi'[^\]]*'h5_weixin_mweb'", pay_cfg_svc, re.S) is not None
    and re.search(r"'alipay'\s*=>\s*\[[^\]]*'h5_alipay_wap'", pay_cfg_svc, re.S) is not None
    and "assertSupported($provider, $scene)" in pay_cfg_svc,
    "P1-02 assertSupported 允许 wechat H5 与 alipay h5_alipay_wap",
)
check(
    "ACTIVE_PLATFORM_ENUM = ['mp-weixin', 'h5']" in pay_cfg_svc
    and "'阶段 2 启用端仅限 mp-weixin / h5'" in pay_cfg_svc
    and "enabled_platforms" in pay_cfg_svc,
    "P1-02 enabled_platforms 支持 h5 且拒绝阶段 3 平台（40002）",
)
check(
    "alipay_public_key_pem" in local_store,
    "P1-02 LocalSecretStore 持久化 alipay_public_key_pem",
)
check(
    mig_0013 != "" and "information_schema" in mig_0013.lower()
    and "alipay_public_key_masked" in mig_0013 and "has_alipay_public_key" in mig_0013
    and "INSERT IGNORE INTO `schema_migrations`" in mig_0013
    and "DROP TABLE" not in mig_0013.upper() and "TRUNCATE" not in mig_0013.upper(),
    "P1-02 新增幂等迁移 0013 补 payment_config 支付宝公钥列并登记版本",
)
check(
    re.search(r"INSERT IGNORE INTO `schema_migrations`[^;]*VALUES \('([^']+)'", mig_0013) is not None
    and "20261217_0013_add_payment_config_alipay_columns" in mig_0013,
    "P1-02 0013 版本号唯一且与文件名一致",
)
fmt_m = re.search(r"private function format\(.*?\n    \}", pay_cfg_svc, re.S)
fmt_body = fmt_m.group(0) if fmt_m else ""
check(
    "alipay_public_key_masked" in fmt_body and "has_alipay_public_key" in fmt_body,
    "P1-02 支付配置响应 format 返回 alipay_public_key_masked/has_alipay_public_key",
)
check(
    "alipay_public_key_pem" not in fmt_body.replace("alipay_public_key_masked", ""),
    "P1-02 format 不回显支付宝公钥明文",
)

# ---------- P1-03 ----------
check(
    "Route::get('api/auth/h5/authorize'" in route
    and "Route::post('api/auth/h5/callback'" in route,
    "P1-03 注册 GET /api/auth/h5/authorize 与 POST /api/auth/h5/callback 路由",
)
auth_lines = route.splitlines()
authorize_route = next((i for i, ln in enumerate(auth_lines) if "api/auth/h5/authorize" in ln), -1)
callback_route = next((i for i, ln in enumerate(auth_lines) if "api/auth/h5/callback" in ln), -1)
check(
    authorize_route >= 0 and callback_route >= 0
    and "ApiAuth" not in "\n".join(auth_lines[authorize_route:authorize_route + 3])
    and "ApiAuth" not in "\n".join(auth_lines[callback_route:callback_route + 3]),
    "P1-03 H5 OAuth 两个端点为公开路由（不挂 ApiAuth）",
)
check(
    "h5Authorize" in auth_ctrl and "h5Callback" in auth_ctrl and "H5OauthService" in auth_ctrl,
    "P1-03 Auth 控制器实现 h5Authorize/h5Callback 并委托 H5OauthService",
)
check(
    "snsapi_userinfo" in wechat_cfg
    and all(x in wechat_cfg for x in ["WECHAT_OAUTH_APPID", "WECHAT_OAUTH_SECRET", "WECHAT_OAUTH_REDIRECT_URI", "WECHAT_OAUTH_MOCK_ENABLED"]),
    "P1-03 config/wechat.php 使用 env 占位并包含 snsapi_userinfo",
)
check(
    re.search(r"'mock_enabled'\s*=>\s*filter_var\(env\('WECHAT_OAUTH_MOCK_ENABLED',\s*false\)", wechat_cfg) is not None,
    "P1-03 OAuth mock 开关显式且默认关闭",
)
check(
    all(x in oauth_svc for x in [
        "snsapi_userinfo", "open.weixin.qq.com/connect/oauth2/authorize",
        "sns/oauth2/access_token", "sns/userinfo", "state", "42211", "50002",
        "auth.h5_oauth", "'h5'", "unionid", "Cache::store()",
    ]),
    "P1-03 H5OauthService 实现 state 一次性缓存/code 换 openid/userinfo/账号打通/审计",
)
check(
    "WECHAT_OAUTH_MOCK_ENABLED=false" in env_example
    and "WECHAT_OAUTH_APPID=" in env_example
    and "WECHAT_OAUTH_SECRET=" in env_example
    and "WECHAT_OAUTH_REDIRECT_URI=" in env_example,
    "P1-03 .env.example 补齐 OAuth env 占位且 mock 默认 false",
)
check(
    "h5_oauth" in rate_limit_cfg and "h5_oauth" in rate_limit_mw,
    "P1-03 H5 OAuth 端点纳入限流作用域",
)

# ---------- P1-04 ----------
check(
    "xcwk-local-link-dev-secret" not in link_cfg
    and "xcwk-local-link-dev-secret" not in link_redirect,
    "P1-04 删除硬编码回退密钥",
)
check(
    "APP_KEY" not in link_cfg and "LINK_SIGN_SECRET" in link_cfg,
    "P1-04 config/link.php 签名密钥仅来自 LINK_SIGN_SECRET",
)
check(
    "DEV_SECRET" not in link_redirect
    and "Log::error" in link_redirect
    and "BusinessException(500" in link_redirect
    and "resolveSecret" in link_redirect,
    "P1-04 缺 env 时拒绝签发/验签并记错误日志（fail-closed）",
)
check(
    "LINK_SIGN_SECRET" in env_example and "fail-closed" in env_example,
    "P1-04 .env.example 说明 LINK_SIGN_SECRET 缺失时 fail-closed",
)

# ---------- P2-01 ----------
url_m = re.search(r"public function assertUrlAllowed.*?\n    \}", link_whitelist, re.S)
url_body = url_m.group(0) if url_m else ""
check(
    "FILTER_VALIDATE_IP" in url_body
    and ("isset($parts['user'])" in url_body or "array_key_exists('user'" in url_body),
    "P2-01 assertUrlAllowed 拒绝 userinfo 与 IP 字面量",
)

# ---------- P2-02 ----------
step3 = re.search(r"-- 3\).*?(?=-- 4\))", mig_0012, re.S)
step3_body = step3.group(0) if step3 else ""
check(
    "information_schema" in step3_body.lower()
    and "@resource_default" in step3_body
    and "IF(@resource_default" in step3_body,
    "P2-02 0012 第 3 步先查 information_schema 再条件 ALTER",
)

# ---------- P2-05 ----------
check(
    re.search(r"^PAYMENT_MOCK_ENABLED=false\s*$", env_example, re.M) is not None
    and re.search(r"^PAYMENT_MOCK_ENABLED=true\s*$", env_example, re.M) is None,
    "P2-05 .env.example PAYMENT_MOCK_ENABLED 默认 false",
)

# ---------- P2-06 ----------
check(
    "0009" not in biji_static and "0010" not in biji_static
    and "0011" in biji_static and "0012" in biji_static,
    "P2-06 p2_biji 静态脚本版本注释同步为 0011/0012",
)

print(f"\np2_fix 静态用例: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
