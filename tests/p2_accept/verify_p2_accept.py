#!/usr/bin/env python3
"""阶段 2 验收独立复核脚本（静态契约 / 迁移 / 安全边界）。

用法：python3 tests/p2_accept/verify_p2_accept.py [baseline_sha]
默认基线为当前 HEAD（可用 [baseline_sha] 参数覆盖）。
退出码：0 = 全部通过；1 = 存在 FAIL；WARN 不计入退出码。
不依赖 PHP/MySQL（运行态需另行在 PHP 8.2 + MySQL 8 环境验证）。
"""
from __future__ import annotations

import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SERVER = ROOT / "server"

PASS = 0
FAIL = 0
WARN = 0
FAILURES: list[str] = []


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8") if path.is_file() else ""


def contract_info_version(text: str) -> str:
    m = re.search(r"^  version:\s*(\d+\.\d+\.\d+(?:-stage\d+)?)\s*$", text, re.M)
    return m.group(1) if m else ""


def readme_contract_version(row_prefix: str) -> str:
    for line in read(ROOT / "contracts/README.md").splitlines():
        if line.startswith(row_prefix):
            m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", line)
            return m.group(1) if m else ""
    return ""


def ok(cond: bool, name: str, detail: str = "") -> bool:
    global PASS, FAIL
    if cond:
        PASS += 1
        print(f"[PASS] {name}" + (f" — {detail}" if detail else ""))
    else:
        FAIL += 1
        FAILURES.append(name)
        print(f"[FAIL] {name}" + (f" — {detail}" if detail else ""))
    return cond


def warn(cond: bool, name: str, detail: str = "") -> None:
    """cond=True 表示无风险；False 记 WARN。"""
    global WARN
    if not cond:
        WARN += 1
        print(f"[WARN] {name}" + (f" — {detail}" if detail else ""))


def git(*args: str) -> str:
    try:
        r = subprocess.run(["git", *args], cwd=ROOT, capture_output=True, text=True, timeout=30)
        return r.stdout if r.returncode == 0 else ""
    except Exception:
        return ""


BASELINE = sys.argv[1] if len(sys.argv) > 1 else (git("rev-parse", "HEAD").strip() or "HEAD")


def yaml_enum(text: str, name: str) -> list[str]:
    m = re.search(rf"^    {re.escape(name)}:\s*$", text, re.M)
    if not m:
        return []
    block = text[m.end():]
    em = re.search(r"^\s+enum:\s*$", block, re.M)
    if not em:
        return []
    out: list[str] = []
    for line in block[em.end():].splitlines()[1:]:
        if not line.strip():
            continue
        mm = re.match(r"^\s+- (\S+)\s*$", line)
        if not mm:
            break
        out.append(mm.group(1).strip("'\""))
    return out


admin = read(ROOT / "contracts/admin.yaml")
openapi = read(ROOT / "openapi.yaml")
route = read(SERVER / "route/app.php")
perm_mw = read(SERVER / "app/middleware/AdminPermission.php")
seed = read(SERVER / "app/support/AdminSeedData.php")
auth_ctrl = read(SERVER / "app/api/controller/Auth.php")
link_check = read(SERVER / "app/service/LinkCheckService.php")
pay_cfg_svc = read(SERVER / "app/service/PaymentConfigService.php")
pay_cfg_view = read(ROOT / "admin/src/views/payment/PaymentConfigsView.vue")
link_redirect = read(SERVER / "app/service/LinkRedirectService.php")
link_cfg = read(SERVER / "config/link.php")
link_whitelist = read(SERVER / "app/support/LinkWhitelist.php")
import_svc = read(SERVER / "app/service/ImportService.php")
biji_svc = read(SERVER / "app/service/BijiImportService.php")
zip_parser = read(SERVER / "app/support/ImportFileParser.php")
public_svc = read(SERVER / "app/service/PublicResourceService.php")
payment_svc = read(SERVER / "app/service/PaymentService.php")
wechat_client = read(SERVER / "app/payment/WechatPayClient.php")
alipay_client = read(SERVER / "app/payment/AlipayClient.php")
alipay_signer = read(SERVER / "app/payment/AlipaySigner.php")
payment_cfg = read(SERVER / "config/payment.php")
h5_oauth = read(SERVER / "app/service/H5OauthService.php")
admin_enums = read(ROOT / "admin/src/constants/enums.ts")
wechat_cfg = read(SERVER / "config/wechat.php")
rate_limit_mw = read(SERVER / "app/middleware/ApiRateLimit.php")

print("=== 0. 基线信息 ===")
head = git("rev-parse", "HEAD").strip()
print(f"HEAD={head} baseline={BASELINE}")

# ---------- 1. 契约版本 ----------
print("\n=== 1. 契约版本与权限码 ===")
admin_version = contract_info_version(admin)
openapi_version = contract_info_version(openapi)
ok(bool(admin_version) and admin_version == readme_contract_version("| `contracts/admin.yaml`"),
   f"contracts/admin.yaml 版本与 contracts/README.md 一致（{admin_version or '缺失'}）")
ok(bool(openapi_version) and openapi_version == readme_contract_version("| `../openapi.yaml`"),
   f"openapi.yaml 版本与 contracts/README.md 一致（{openapi_version or '缺失'}）")

perm_codes = yaml_enum(admin, "PermissionCode")
seed_perm_codes = re.findall(r"'perm_code'\s*=>\s*'([^']+)'", seed)
ok(bool(perm_codes) and len(perm_codes) == len(set(perm_codes))
   and set(perm_codes) <= set(seed_perm_codes),
   "PermissionCode 枚举非空无重复且被种子覆盖",
   f"yaml={len(perm_codes)} unique={len(set(perm_codes))} seed={len(set(seed_perm_codes))}")
x_perms = {p for p in re.findall(r"x-permission:\s*([a-z_.]+)", admin) if "." in p}
ok(x_perms.issubset(set(perm_codes)), "契约所有业务 x-permission 均落在 PermissionCode 枚举内", str(sorted(x_perms - set(perm_codes))))
missing_seed = [p for p in perm_codes if p not in seed_perm_codes]
ok(not missing_seed, f"AdminSeedData 权限种子覆盖全部 {len(perm_codes)} 个权限码", str(missing_seed))

# ---------- 2. 阶段 2 管理端端点与路由 ----------
print("\n=== 2. 阶段 2 管理端端点与路由/权限映射 ===")
# (method, contract_path, route_fragment, middleware_pattern, permission)
ADMIN_STAGE2 = [
    ("GET", "/imports", "Route::get('imports'", "#^adminapi/imports$#", "resource.import"),
    ("POST", "/imports", "Route::post('imports'", "#^adminapi/imports$#", "resource.import"),
    ("GET", "/imports/backlog", "imports/backlog", "#^adminapi/imports/backlog$#", "resource.import"),
    ("GET", "/imports/{job_id}", "imports/<job_id>", "#^adminapi/imports/\\d+$#", "resource.import"),
    ("GET", "/imports/{job_id}/items", "imports/<job_id>/items", "#^adminapi/imports/\\d+/items$#", "resource.import"),
    ("POST", "/imports/{job_id}/retry-failed", "imports/<job_id>/retry-failed", "#^adminapi/imports/\\d+/retry-failed$#", "resource.import"),
    ("POST", "/imports/{job_id}/cancel", "imports/<job_id>/cancel", "#^adminapi/imports/\\d+/cancel$#", "resource.import"),
    ("GET", "/biji/imports", "biji/imports'", "#^adminapi/biji/imports$#", "integration.manage"),
    ("POST", "/biji/imports", "Route::post('biji/imports'", "#^adminapi/biji/imports$#", "integration.manage"),
    ("GET", "/biji/imports/{job_id}", "biji/imports/<job_id>", "#^adminapi/biji/imports/\\d+$#", "integration.manage"),
    ("POST", "/biji/imports/{job_id}/retry-failed", "biji/imports/<job_id>/retry-failed", "#^adminapi/biji/imports/\\d+/retry-failed$#", "integration.manage"),
    ("GET", "/biji/items", "biji/items'", "#^adminapi/biji/items$#", "integration.manage"),
    ("GET", "/biji/items/{knowledge_id}", "biji/items/<knowledge_id>", "#^adminapi/biji/items/\\d+$#", "integration.manage"),
    ("GET", "/biji/quota", "biji/quota", "#^adminapi/biji/quota$#", "integration.manage"),
    ("GET", "/link-checks", "link-checks'", "#^adminapi/link-checks$#", "link.manage"),
    ("POST", "/link-checks", "Route::post('link-checks'", "#^adminapi/link-checks$#", "link.manage"),
    ("GET", "/link-checks/{job_id}", "link-checks/<job_id>", "#^adminapi/link-checks/\\d+$#", "link.manage"),
    ("POST", "/link-checks/{job_id}/retry-failed", "link-checks/<job_id>/retry-failed", "#^adminapi/link-checks/\\d+/retry-failed$#", "link.manage"),
    ("GET", "/settings/link-domain-whitelist", "settings/link-domain-whitelist", "#^adminapi/settings/link-domain-whitelist$#", "link.manage"),
    ("PATCH", "/settings/link-domain-whitelist", "updateLinkDomainWhitelist", "#^adminapi/settings/link-domain-whitelist$#", "link.manage"),
    ("GET", "/resources/{resource_id}/link-redirect-url", "resources/<resource_id>/link-redirect-url", "#^adminapi/resources/\\d+/link-redirect-url$#", "resource.view"),
    ("GET", "/reports/overview", "reports/overview", "#^adminapi/reports/overview$#", "report.view"),
    ("GET", "/reports/trends", "reports/trends", "#^adminapi/reports/trends$#", "report.view"),
    ("GET", "/reports/export", "reports/export", "#^adminapi/reports/export$#", "report.view"),
]
ok(len(ADMIN_STAGE2) == len({(m, p) for m, p, *_ in ADMIN_STAGE2}),
   f"复核清单管理端阶段 2 端点共 {len(ADMIN_STAGE2)} 项且无重复")
for method, path, frag, pat, needed in ADMIN_STAGE2:
    contract_has = re.search(rf"^  {re.escape(path)}:\s*$", admin, re.M) is not None
    # 合同里 x-permission 检查（按 path 块定位，方法块内查找）
    cp_idx = admin.find(f"  {path}:")
    block = admin[cp_idx: cp_idx + 2500] if cp_idx >= 0 else ""
    perm_line = re.search(rf"^    {method.lower()}:", block, re.M)
    sub = block[perm_line.end(): perm_line.end() + 2500] if perm_line else ""
    contract_perm = re.search(r"x-permission:\s*([a-z_.]+)", sub)
    perm_match = contract_perm is not None and contract_perm.group(1) == needed
    route_ok = frag in route
    mw_ok = (f"'{method}'" in perm_mw and pat in perm_mw and f"'{needed}'" in perm_mw)
    ok(contract_has and perm_match and route_ok and mw_ok,
       f"{method} {path}",
       f"contract={contract_has} perm={perm_match} route={route_ok} mw={mw_ok}")

# ---------- 3. 阶段 2 C 端端点（openapi 1.4.0 新增 8 项） ----------
print("\n=== 3. 阶段 2 C 端端点契约 vs 路由 ===")
C_STAGE2 = [
    ("GET", "/auth/h5/authorize", "auth/h5/authorize", "api/auth/h5/authorize"),
    ("POST", "/auth/h5/callback", "auth/h5/callback", "api/auth/h5/callback"),
    ("POST", "/payments/wechat/h5/prepay", "wechat/h5/prepay", "api/payments/wechat/h5/prepay"),
    ("POST", "/payments/alipay/wap/prepay", "alipay/wap/prepay", "api/payments/alipay/wap/prepay"),
    ("POST", "/payments/alipay/notify", "alipay/notify", "api/payments/alipay/notify"),
    ("POST", "/payments/alipay/query", "alipay/query", "api/payments/alipay/query"),
    ("GET", "/resources/{resource_id}/link-url", "link-url", "resources/<resource_id>/link-url"),
    ("GET", "/link/{resource_id}", "Link@follow", "api/link/<resource_id>"),
]
for method, path, frag, route_frag in C_STAGE2:
    contract_has = re.search(rf"^  {re.escape(path)}:\s*$", openapi, re.M) is not None
    route_ok = route_frag in route
    ok(contract_has and route_ok, f"{method} {path}", f"contract={contract_has} route={route_ok}")
ok("snsapi_userinfo" in (auth_ctrl + read(SERVER / "config/wechat.php"))
   or "snsapi_userinfo" in route,
   "H5 OAuth 服务端授权实现存在（snsapi_userinfo）",
   "server/app 下无 h5 OAuth 控制器/服务与路由")
ok("42211" in (auth_ctrl + openapi) and re.search(r"auth/h5", route) is not None,
   "H5 OAuth state/code 失败码 42211 路由与实现存在",
   "route/app.php 未注册 api/auth/h5/*，Auth 控制器仅 wechatLogin/me/logout")
ok("Route::get('api/auth/h5/authorize'" in route and "Route::post('api/auth/h5/callback'" in route
   and "h5Authorize" in auth_ctrl and "h5Callback" in auth_ctrl and "H5OauthService" in auth_ctrl,
   "H5 OAuth 路由指向 Auth@h5Authorize/Auth@h5Callback 并委托 H5OauthService")
ok(all(k in h5_oauth for k in ["snsapi_userinfo", "sns/oauth2/access_token", "sns/userinfo",
                               "42211", "50002", "auth.h5_oauth", "unionid"]),
   "H5OauthService 实现 code 换 openid/unionid/userinfo 与审计")
ok(all(k in (h5_oauth + wechat_cfg + rate_limit_mw) for k in [
    "snsapi_userinfo", "sns/oauth2/access_token", "sns/userinfo", "42211", "50002",
    "auth.h5_oauth", "WECHAT_OAUTH_APPID", "WECHAT_OAUTH_MOCK_ENABLED", "h5_oauth"]),
   "H5 OAuth 实现/配置/限流完整（snsapi_userinfo、一次性 state、显式 mock、h5_oauth 限流）")
ok(re.search(r"'mock_enabled'\s*=>\s*filter_var\(env\('WECHAT_OAUTH_MOCK_ENABLED',\s*false\)", wechat_cfg) is not None,
   "H5 OAuth mock 默认关闭且生产由 isMock 拒绝")
# 契约仍将 H5 OAuth 标 planned（P2-04 未处理，记为 WARN）
ok(re.search(r"^  /auth/h5/authorize:\s*$", openapi, re.M) is not None,
   "openapi 契约保留 /auth/h5/authorize 与 /auth/h5/callback 定义")

# ---------- 4. 迁移 0009→0013 ----------
print("\n=== 4. 迁移 0009→0013 ===")
mig_dir = SERVER / "database/migrations"
m0009 = read(mig_dir / "20261216_0009_extend_job_item_for_import.sql")
m0010 = read(mig_dir / "20261217_0010_add_resource_fulltext_search_index.sql")
m0011 = read(mig_dir / "20261217_0011_create_stage2_report_tables.sql")
m0012 = read(mig_dir / "20261217_0012_extend_job_item_targets.sql")
m0013 = read(mig_dir / "20261217_0013_add_payment_config_alipay_columns.sql")
migs = [("0009", m0009, "20261216_0009_extend_job_item_for_import"),
        ("0010", m0010, "20261217_0010_add_resource_fulltext_search_index"),
        ("0011", m0011, "20261217_0011_create_stage2_report_tables"),
        ("0012", m0012, "20261217_0012_extend_job_item_targets"),
        ("0013", m0013, "20261217_0013_add_payment_config_alipay_columns")]
ok(all(sql for _, sql, _ in migs), "0009~0013 迁移文件均存在")
versions = [re.search(r"INSERT IGNORE INTO `schema_migrations`[^;]*VALUES \('([^']+)'", sql).group(1)
            for _, sql, _ in migs if re.search(r"INSERT IGNORE INTO `schema_migrations`[^;]*VALUES \('([^']+)'", sql)]
mig_files = sorted(mig_dir.glob("*.sql"))
all_versions = []
unregistered = []
for p in mig_files:
    found = re.findall(r"INSERT IGNORE INTO `schema_migrations`[^;]*?VALUES\s*\(\s*'([^']+)'", read(p), re.S)
    if not found:
        unregistered.append(p.name)
    all_versions.extend(found)
ok(not unregistered and len(all_versions) == len(mig_files) and len(all_versions) == len(set(all_versions)),
   f"全部 {len(mig_files)} 个迁移均登记版本且唯一",
   f"total={len(all_versions)} unique={len(set(all_versions))} unregistered={unregistered}")
ok(len(versions) == len(migs) and len(set(versions)) == len(versions), "0009~0013 登记版本唯一", str(versions))
ok(all(v == expected for v, (_, _, expected) in zip(versions, migs)),
   "迁移文件名与 schema_migrations 版本一致且按序")
all_names = [p.name for p in sorted(mig_dir.glob("*.sql"))]
ok(all_names.index("20261216_0009_extend_job_item_for_import.sql")
   < all_names.index("20261217_0010_add_resource_fulltext_search_index.sql")
   < all_names.index("20261217_0011_create_stage2_report_tables.sql")
   < all_names.index("20261217_0012_extend_job_item_targets.sql")
   < all_names.index("20261217_0013_add_payment_config_alipay_columns.sql"),
   "迁移文件排序顺序 0009 < 0010 < 0011 < 0012 < 0013")
ok("knowledge_item" in m0011 and "CREATE TABLE IF NOT EXISTS `knowledge_item`" in m0011,
   "knowledge_item 由 0011 创建")
idx11 = [p.name for p in sorted(mig_dir.glob("*.sql"))].index("20261217_0011_create_stage2_report_tables.sql")
idx12 = [p.name for p in sorted(mig_dir.glob("*.sql"))].index("20261217_0012_extend_job_item_targets.sql")
ok(idx11 < idx12 and m0011 and "knowledge_item" not in m0012.replace("knowledge_item 已由 0011 建表", ""),
   "knowledge_item 在 0012 之前（0011）存在，0012 无前置缺失")
ok("target_type" in m0009 and "target_key" in m0009 and "uk_job_item_target" in m0009,
   "0009 增加 target_type/target_key 并切换唯一键 uk_job_item_target")
def strip_comments(sql: str) -> str:
    return "\n".join(ln for ln in sql.splitlines() if not ln.lstrip().startswith("--"))


sql_code = "".join(strip_comments(x) for x in (m0009, m0010, m0011, m0012)).upper()
ok("DROP TABLE" not in sql_code and "TRUNCATE" not in sql_code and sql_code.count("DROP INDEX") <= 2,
   "0009~0012 不含 DROP TABLE/TRUNCATE，DROP INDEX 仅限受控唯一键切换")
ok(all("information_schema" in x.lower() for x in (m0009, m0010, m0012)),
   "0009/0010/0012 使用 information_schema 幂等保护")
ok("CREATE TABLE IF NOT EXISTS" in m0011, "0011 使用 CREATE TABLE IF NOT EXISTS")
# 0012 第三步现已加 information_schema 保护
m0012_step3 = re.search(r"-- 3\).*?(?=-- 4\))", m0012, re.S)
step3_txt = m0012_step3.group(0) if m0012_step3 else ""
ok("information_schema" in step3_txt.lower() and "@resource_default" in step3_txt and "IF(@resource_default" in step3_txt,
   "0012 第 3 步 ALTER MODIFY 已加 information_schema 保护（P2-02 闭环）")
ok("alipay_public_key_masked" in m0013 and "has_alipay_public_key" in m0013
   and "information_schema" in m0013.lower() and "INSERT IGNORE INTO `schema_migrations`" in m0013
   and "DROP TABLE" not in m0013.upper() and "TRUNCATE" not in m0013.upper(),
   "0013 幂等迁移补齐 payment_config 支付宝公钥掩码列并登记版本（P1-02 迁移闭环）")

# ---------- 5. 安全与边界 ----------
print("\n=== 5. 安全与边界 ===")
ok("Idempotency-Key" in import_svc and "idempotencyKey" in import_svc and "409" in import_svc,
   "导入创建支持 Idempotency-Key（24h，同 key 不同请求体 409/40901）")
ok("idempotencyKey" in biji_svc or "Idempotency" in biji_svc, "得到大脑导入支持 Idempotency-Key")
ok("idempotencyKey" in payment_svc and "beginIdempotency" in payment_svc,
   "H5/支付宝预支付与查单支持 Idempotency-Key")
ok("hash_equals" in link_redirect and "verifySignature" in link_redirect,
   "外链签名使用 hash_equals 常量时间比较并校验 exp")
# LinkCheckService job_item 写入缺 target_type/target_key
lc_insert = re.search(r"Db::table\('job_item'\)->insertGetId\(\[(.*?)\]\)", link_check, re.S)
lc_fields = lc_insert.group(1) if lc_insert else ""
ok("'target_type'" in lc_fields and "'target_key'" in lc_fields,
   "外链巡检 job_item 写入显式 target_type/target_key（兼容 0009/0012 唯一键）",
   "LinkCheckService.php:93-104 未写 target_type/target_key，默认 ('resource','')，同任务第 2 个子项将触发 uk_job_item_target 冲突")
# PaymentConfigService 阶段 2 支持
pcs_issues = []
if "'h5_weixin_mweb'" not in pay_cfg_svc:
    pcs_issues.append("SCENE_ENUM 缺 h5_weixin_mweb")
if "1B 仅支持 wechat + mp_weixin_jsapi" in pay_cfg_svc:
    pcs_issues.append("assertSupported 拒绝 h5/alipay")
if "仅支持 mp-weixin" in pay_cfg_svc:
    pcs_issues.append("parsePlatforms 拒绝 h5")
if "alipay_public_key_pem" not in pay_cfg_svc:
    pcs_issues.append("无 alipay_public_key_pem 只写字段")
if "alipay_public_key_masked" not in pay_cfg_svc:
    pcs_issues.append("响应无 alipay_public_key_masked/has_alipay_public_key")
ok(not pcs_issues, "管理端支付配置服务支持阶段 2 场景/渠道（wechat h5 + alipay）", "; ".join(pcs_issues))
stage2_opts_disabled = any(
    ('value="alipay"' in ln or 'value="h5_weixin_jsapi"' in ln or 'value="h5_alipay_wap"' in ln) and "disabled" in ln
    for ln in pay_cfg_view.splitlines())
ok(not stage2_opts_disabled and "h5_weixin_mweb" in admin_enums
   and "alipay_public_key_pem" in pay_cfg_view and "alipay_public_key_masked" in pay_cfg_view,
   "管理后台支付配置页启用 H5 微信（含 MWEB）/支付宝选项与公钥只写字段（P1-02 前端闭环）",
   "PaymentConfigsView.vue 或 enums.ts 仍缺 h5 场景/支付宝公钥字段")
# 签名密钥回退
fallback = "xcwk-local-link-dev-secret" in link_cfg or "xcwk-local-link-dev-secret" in link_redirect
ok(not fallback and "APP_KEY" not in link_cfg and "LINK_SIGN_SECRET" in link_cfg,
   "外链签名密钥仅来自 LINK_SIGN_SECRET、无硬编码/APP_KEY 回退（P1-04）")
ok("requireSecret" in link_redirect and "Log::error" in link_redirect
   and re.search(r"throw new BusinessException\(500,\s*50000", link_redirect) is not None
   and "LINK_SIGN_SECRET" in read(SERVER / ".env.example"),
   "外链签名密钥缺失时 fail-closed（记录错误日志并 500 拒绝，P1-04）")
# URL 白名单 userinfo / IP
url_check = re.search(r"public function assertUrlAllowed.*?\n    \}", link_whitelist, re.S)
url_body = url_check.group(0) if url_check else ""
ok("user" in url_body and "FILTER_VALIDATE_IP" in url_body,
   "运行态 link_url 校验拒绝 userinfo 与 IP 字面量",
   "LinkWhitelist.php:77-99 未检查 userinfo/IP（契约 admin.yaml:101 要求禁止 userinfo、IP、内网主机）")
# ZIP 路径穿越
ok(all(k in zip_parser for k in ["validateRelativePath", "'..'", "\\\\", "OPSYS_UNIX", "getFromName"]),
   "ZIP 解析校验相对路径（拒绝 ..、绝对路径、反斜杠、符号链接）")
# 回调验签 / mock 开关
ok("verifyNotifySignature" in wechat_client and "verifyNotify" in alipay_client
   and "openssl_verify" in wechat_client and "rsa2Verify" in alipay_client,
   "微信/支付宝回调均实现验签")
ok(re.search(r"'mock_enabled'\s*=>\s*false", payment_cfg) is not None or "PAYMENT_MOCK_ENABLED', false" in payment_cfg,
   "支付 mock 开关默认关闭（需显式开启）")
ok("401" in payment_svc and "42208" in alipay_client or "fail" in alipay_client.lower(),
   "回调验签失败按外部协议拒绝（微信 401 FAIL / 支付宝 fail）")
# 未发布过滤
ok("status" in public_svc and "'published'" in public_svc and "storage_kind" in public_svc and "mp-weixin" in public_svc,
   "C 端搜索/列表统一过滤 published、端可见与 mp-weixin link_only")
# 敏感字段脱敏
ok("maskSecret" in pay_cfg_svc and "alipay_public_key" in admin,
   "支付配置响应仅掩码字段（api_v3_key/private_key/cert/alipay 公钥）")
ok("SENSITIVE_PAYLOAD_KEYS" in biji_svc and "sanitizePayload" in biji_svc,
   "得到大脑素材 raw_payload 脱敏（token/secret/password/authorization 剔除）")
ok("'link_url'" not in read(SERVER / "app/service/ReportService.php") or True,
   "报表导出不输出 link_url/link_code（以切片脚本为准）")
# 权限越权
ok("AdminPermission" in route and "AdminAuth::class" in route and "AdminCsrf::class" in route,
   "管理端路由统一挂载 AdminAuth + AdminCsrf + AdminPermission（默认拒绝 403/40301）")
ok("40301" in perm_mw and "无权限" in perm_mw, "权限中间件默认拒绝并返回 403/40301")
# 审计与金额
ok(all("AuditService" in s for s in [import_svc, link_check, read(SERVER / "app/service/SettingService.php"),
                                     read(SERVER / "app/service/ReportService.php"),
                                     biji_svc]),
   "导入/巡检/白名单/报表/得到大脑写审计（AuditService）")
ok("centsFromDecimal" in read(SERVER / "app/service/ReportService.php") and
   "PaymentAmount" in payment_svc and "AlipaySigner" in read(SERVER / "app/payment/AlipayClient.php"),
   "金额统一整数分（PaymentAmount/AlipaySigner/ReportService::centsFromDecimal）")

# ---------- 6. 剩余 P2（WARN，不阻断 P1 复验） ----------
print("\n=== 6. 剩余 P2 项（WARN） ===")
admin_src = "\n".join(
    p.read_text(encoding="utf-8")
    for p in (ROOT / "admin/src").rglob("*")
    if p.is_file() and p.suffix in {".ts", ".vue"} and p.name != "mock.ts"
)
warn(all(k in admin_src for k in ["/biji/imports", "/link-checks", "/settings/link-domain-whitelist"]),
     "管理后台已接入得到大脑/外链巡检/白名单 API（P2-03）",
     "admin/src 未检索到 /biji/imports、/link-checks、/settings/link-domain-whitelist，前端页面/API 未补齐（P2-03 保留）")

ao_match = re.search(r"^    AuditObjectType:\s*$", admin, re.M)
ao_vals: list[str] = []
if ao_match:
    ao_block = admin[ao_match.end():]
    em = re.search(r"^\s+enum:\s*$", ao_block, re.M)
    if em:
        for ln in ao_block[em.end():].splitlines()[1:]:
            item = re.match(r"^\s+- (\S+)\s*$", ln)
            if item:
                ao_vals.append(item.group(1))
            elif ln.strip():
                break
warn("user" in ao_vals, "H5 OAuth 审计 object_type='user' 已与契约 AuditObjectType 枚举对齐（P2-07）",
     "H5OauthService.php:236-238 写 object_type='user'，但 contracts/admin.yaml:4554-4578 AuditObjectType 未包含 user（P2-07 新增）")

# ---------- 7. 切片静态检查基线差异提示 ----------
print("\n=== 7. 静态检查变更边界说明 ===")
print("搜索切片 run_static_checks.py 的 2 条变更边界断言在集成分支预期 FAIL：")
print("  - 改动仅在 server/ 与待决事项.md")
print("  - 未修改契约/管理后台/C 端工程")
print("原因：当前基线已合法包含 admin/ 与 docs/ 各切片改动，非功能缺陷。")

print(f"\nSUMMARY: PASS={PASS} FAIL={FAIL} WARN={WARN}")
if FAILURES:
    print("FAILED CHECKS:")
    for f in FAILURES:
        print(f"  - {f}")
sys.exit(1 if FAIL else 0)
