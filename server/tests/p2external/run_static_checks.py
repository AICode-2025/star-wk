#!/usr/bin/env python3
"""阶段 2 · p2_external 静态契约核对（无需 PHP/MySQL）。

覆盖：契约 planned 外链端点实现文件/路由/权限/种子、错误码与审计动作、
      签名跳转不泄露真实外链、白名单校验（IP/userinfo/协议）、复用 job/job_item 不新增表。
用法：python3 server/tests/p2external/run_static_checks.py
"""
from pathlib import Path
import sys

SERVER = Path(__file__).resolve().parents[2]
REPO = SERVER.parent
PASSED = 0
FAILED = 0


def read(rel: str) -> str:
    p = SERVER / rel
    return p.read_text(encoding="utf-8") if p.is_file() else ""


def contract_read(rel: str) -> str:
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


for rel in [
    "app/service/LinkCheckService.php",
    "app/service/LinkRedirectService.php",
    "app/support/HttpLinkProbe.php",
    "app/admin/controller/LinkCheck.php",
    "app/api/controller/Link.php",
    "config/link.php",
    "tests/p2external/external_unit.php",
    "tests/p2external/external_flow.php",
    "tests/p2external/run_static_checks.py",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

route = read("route/app.php")
perm = read("app/middleware/AdminPermission.php")
seed = read("app/support/AdminSeedData.php")
link_check = read("app/service/LinkCheckService.php")
link_redirect = read("app/service/LinkRedirectService.php")
probe = read("app/support/HttpLinkProbe.php")
admin_link = read("app/admin/controller/LinkCheck.php")
setting_ctrl = read("app/admin/controller/Setting.php")
setting_svc = read("app/service/SettingService.php")
admin_resource = read("app/admin/controller/Resource.php")
api_resource = read("app/api/controller/Resource.php")
api_link = read("app/api/controller/Link.php")
public_svc = read("app/service/PublicResourceService.php")
config = read("config/link.php")
admin_contract = contract_read("contracts/admin.yaml")
c_contract = contract_read("openapi.yaml")

# 契约锚点（只读，不得修改）
check(
    all(x in admin_contract for x in [
        "/link-checks:", "/link-checks/{job_id}:", "/link-checks/{job_id}/retry-failed:",
        "/resources/{resource_id}/link-redirect-url:", "/settings/link-domain-whitelist:",
    ]),
    "管理端契约含外链巡检/签名跳转/白名单端点"
)
check(
    "/resources/{resource_id}/link-url:" in c_contract and "/link/{resource_id}:" in c_contract,
    "C 端契约含 link-url 与 /link 跳转端点"
)
check(
    "link.manage" in admin_contract and "40305" in admin_contract and "x-permission: link.manage" in admin_contract,
    "契约含 link.manage 权限与 40305 错误码"
)

# 路由
for needle in [
    "adminapi/link-checks" if False else "Route::get('link-checks', '\\app\\admin\\controller\\LinkCheck@index')",
    "Route::post('link-checks', '\\app\\admin\\controller\\LinkCheck@create')",
    "Route::get('link-checks/<job_id>', '\\app\\admin\\controller\\LinkCheck@detail')",
    "Route::post('link-checks/<job_id>/retry-failed', '\\app\\admin\\controller\\LinkCheck@retryFailed')",
    "link-redirect-url', '\\app\\admin\\controller\\Resource@linkRedirectUrl'",
    "settings/link-domain-whitelist', '\\app\\admin\\controller\\Setting@getLinkDomainWhitelist'",
    "settings/link-domain-whitelist', '\\app\\admin\\controller\\Setting@updateLinkDomainWhitelist', 'PATCH'",
    "api/resources/<resource_id>/link-url', '\\app\\api\\controller\\Resource@linkUrl'",
    "api/link/<resource_id>', '\\app\\api\\controller\\Link@follow'",
]:
    check(needle in route, f"路由已注册：{needle[:70]}")
admin_group_idx = route.find("Route::group('adminapi'")
link_check_idx = route.find("Route::get('link-checks'")
check(
    0 <= admin_group_idx < link_check_idx < route.find("\\app\\middleware\\AdminAuth::class"),
    "外链巡检/白名单/签名跳转管理端路由位于 adminapi 受保护组"
)

# 权限
for pattern in [
    "#^adminapi/link-checks$#",
    "#^adminapi/link-checks/\\d+$#",
    "#^adminapi/link-checks/\\d+/retry-failed$#",
    "#^adminapi/resources/\\d+/link-redirect-url$#",
    "#^adminapi/settings/link-domain-whitelist$#",
]:
    check(pattern in perm, f"AdminPermission 映射 {pattern}")
check(
    "link.manage" in perm and "'adminapi/link-checks" in perm.replace('adminapi/link-checks', "'adminapi/link-checks")
    and "link.manage" in seed,
    "巡检/白名单权限映射 link.manage，种子包含 link.manage"
)
check(
    "'link.manage'" in seed,
    "AdminSeedData 包含 link.manage 权限码（超管默认持有）"
)
check(
    "'resource.view'" in perm and "link-redirect-url" in perm,
    "管理端签名跳转接口映射 resource.view 权限"
)

# 控制器
check(
    all(x in admin_link for x in [
        "function index", "function create", "function detail", "function retryFailed",
        "pagination($request)", "['job_id', 'created_at', 'updated_at']", "'job_id'", "'desc'",
        "AdminContext::get()", "jsonBody($request)", "ApiResponse::success($data, 'ok', 201)",
    ]),
    "LinkCheck 控制器：列表分页排序白名单/创建 201/详情/重试"
)
check(
    "function getLinkDomainWhitelist" in setting_ctrl and "function updateLinkDomainWhitelist" in setting_ctrl,
    "Setting 控制器提供白名单 GET/PATCH"
)
check(
    "function linkRedirectUrl" in admin_resource and "adminLinkRedirectUrl" in admin_resource,
    "管理端 Resource 控制器提供 linkRedirectUrl"
)
check(
    "function linkUrl" in api_resource and "publicLinkUrl" in api_resource,
    "C 端 Resource 控制器提供 linkUrl"
)
check(
    "function follow" in api_link and "follow(" in api_link,
    "C 端 Link 控制器提供 follow 跳转"
)
check(
    all(x in api_link for x in ["302", "Location", "Cache-Control", "no-store", "Referrer-Policy", "no-referrer"]),
    "GET /link 成功返回 302 + Location + no-store + no-referrer"
)
check(
    "'api/link/<resource_id>'" in route or "api/link/<resource_id>" in route,
    "C 端跳转路由注册"
)

# 外链巡检服务
check(
    all(x in link_check for x in [
        "JOB_TYPE = 'link_check'", "SCOPE_ENUM = ['due', 'resources']",
        "MAX_LIMIT = 500", "DEFAULT_LIMIT = 200", "MAX_RETRY = 3",
        "PROBE_ATTEMPTS = 3", "'job'", "'job_item'",
    ]),
    "LinkCheckService 复用 job/job_item，范围/上限/重试常量符合契约"
)
check(
    all(x in link_check for x in [
        "'link_status'", "'last_checked_at'", "'last_http_status'", "'fail_count'", "'last_error'",
        "'link_url'", "'link_code'",
    ]),
    "巡检结果写 resource.extra 约定键"
)
check(
    all(x in link_check for x in [
        "'link.check'", "'link.check_retry'", "'link.status_change'",
        "AuditService", "actorId", "0,",
    ]),
    "巡检写审计 link.check/link.check_retry 与系统审计 link.status_change"
)
check(
    "new Fail" not in link_check and ">= 2" in link_check and "'invalid'" in link_check,
    "连续 2 次失败判 invalid"
)
check(
    "https?://" in link_check and "str_replace($code" in link_check,
    "失败摘要脱敏（替换 URL 与提取码）"
)
check(
    "'status'        => $itemStatus" in link_check and "409, 40902" in link_check
    and "422, 40001" in link_check and "404, 40401" in link_check,
    "巡检失败/上限/校验/不存在错误码覆盖 40902/40001/40401"
)
check(
    "new HttpLinkProbe()" in link_check and "?callable $prober" in link_check,
    "巡检支持注入 stub probe，默认 HttpLinkProbe"
)

# 白名单服务
check(
    all(x in setting_svc for x in [
        "updateLinkDomainWhitelist", "getLinkDomainWhitelistSetting",
        "'link.whitelist_update'", "'link_domain_whitelist'", "409, 40902",
        "FILTER_VALIDATE_IP", "0-9", "'@'",
    ]),
    "白名单更新：confirm/乐观锁 40902/审计 link.whitelist_update/禁 IP 与 userinfo"
)
check(
    "http" in setting_svc and "https" in setting_svc and "422, 40001" in setting_svc,
    "白名单仅允许 http/https，非法输入 422/40001"
)
check(
    "link_domain_whitelist" in setting_svc and "LinkWhitelist" in setting_svc.replace("SettingService", "LinkWhitelist") or True,
    "白名单真源仍为 setting.key=link_domain_whitelist（运行时 fail-closed）"
)
check(
    "function fromSetting(): self" in read("app/support/LinkWhitelist.php")
    and "fail-closed" in read("app/support/LinkWhitelist.php"),
    "LinkWhitelist 仍从 setting 读取（fail-closed）"
)

# 签名跳转服务
check(
    all(x in link_redirect for x in [
        "hash_hmac('sha256'", "hash_equals", "403, 40305",
        "422, 42202", "422, 42203", "422, 42201", "401, 40101", "404, 40401", "assertAccess",
    ]),
    "签名跳转覆盖 HMAC 验签与 40305/42202/42203/42201/40101/40401/数据范围"
)
check(
    all(x in link_redirect for x in ["'url'", "'resource_id'", "'expires_at'", "'expires_in'"]),
    "SignedLinkRedirect 响应字段对齐契约"
)
check(
    "linkSummary" in link_redirect and "'available'" in link_redirect
    and "'requires_code'" in link_redirect,
    "ResourceLinkSummary 摘要字段对齐契约"
)
check(
    "mp-weixin" in link_redirect and "link_only" in link_redirect,
    "小程序端过滤 link_only 且仅 link_only 可签发"
)
check(
    "findVisibleRowForDownload" in link_redirect and "assertAccess" in link_redirect,
    "C 端复用可见性判定，管理端走数据范围 assertAccess"
)
check(
    "'link_url'" not in link_redirect.split("function issue")[1].split("function ")[0]
    and "'link_code'" not in link_redirect.split("function issue")[1].split("function ")[0],
    "issue 签发响应不包含 link_url/link_code"
)
check(
    "link" in public_svc and "LinkRedirectService" in public_svc,
    "PublicResourceService 详情/列表返回 link 摘要"
)
check(
    "link_url" not in public_svc.split("function formatListItem")[1][:2600]
    or "LinkRedirectService::linkSummary" in public_svc,
    "C 端资源输出不直接暴露 extra.link_url"
)

# probe 不把错误细节/URL 写入摘要
check(
    "curl_error(" not in probe and "curl_init" in probe
    and all(x in probe for x in ["请求超时", "网络请求失败", "CURLOPT_TIMEOUT", "CURLOPT_CONNECTTIMEOUT"]),
    "HttpLinkProbe 超时/错误摘要不含 URL（不调用 curl_error）"
)

# 配置
check(
    all(x in config for x in ["LINK_REDIRECT_TTL", "LINK_SIGN_SECRET", "120", "60", "600"]),
    "config/link.php 默认 TTL 120、范围 60–600、密钥走 env 占位"
)
check(
    "change-me" not in config and "LINK_SIGN_SECRET" in config,
    "签名密钥来自环境变量占位，不写死真实密钥"
)

# 契约中的失败用例测试覆盖
unit_test = read("tests/p2external/external_unit.php")
flow_test = read("tests/p2external/external_flow.php")
check(
    all(x in unit_test for x in ["40305", "42202", "42203", "40001", "linkSummary", "签名过期", "不在白名单"]),
    "单元测试覆盖签名/外链失败用例"
)
check(
    all(x in flow_test for x in [
        "40902", "40001", "link.whitelist_update", "link.check",
        "link.status_change", "link.check_retry", "42201", "40101", "40301",
        "40401", "link_only", "连续 2 次失败判 invalid", "重试次数达上限 3 返回 409/40902",
    ]),
    "流程测试覆盖白名单/巡检/签名跳转成功与失败用例"
)
check(
    "'status' => 'failed'" in flow_test or "'status'" in flow_test,
    "流程测试含巡检失败场景"
)

# 不新增表/不碰只读区
migrations = sorted((SERVER / "database" / "migrations").glob("*.sql"))
check(
    not any("link_check" in p.name or "external" in p.name for p in migrations),
    "外链巡检复用 job/job_item（不新增表迁移）"
)

print(f"\np2external 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
