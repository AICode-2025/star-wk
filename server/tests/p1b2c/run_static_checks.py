#!/usr/bin/env python3
"""阶段 1B · 后端第三批补口静态契约核对（无需 PHP/MySQL）。

覆盖：C 端付费资源列表/详情可见性、has_entitlement/requires_entitlement、purchase（iOS 隐藏提示）、
      可选 JWT、download-url 付费权益校验（401/40101、422/42201）、会员通配/单资源/过期判定。
用法：python3 server/tests/p1b2c/run_static_checks.py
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


def has_all(src: str, needles) -> bool:
    return all(n in src for n in needles)


def check(cond: bool, name: str, detail: str = "") -> None:
    global PASSED, FAILED
    if cond:
        PASSED += 1
        print(f"[PASS] {name}" + (f" — {detail}" if detail else ""))
    else:
        FAILED += 1
        print(f"[FAIL] {name}" + (f" — {detail}" if detail else ""))


# ---------- 文件存在 ----------
for rel in [
    "app/support/UserContext.php",
    "app/api/controller/BaseController.php",
    "app/service/PublicResourceService.php",
    "app/service/EntitlementService.php",
    "app/service/DownloadService.php",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

user_ctx = read("app/support/UserContext.php")
base_ctrl = read("app/api/controller/BaseController.php")
public_svc = read("app/service/PublicResourceService.php")
ent_svc = read("app/service/EntitlementService.php")
download_svc = read("app/service/DownloadService.php")
route = read("route/app.php")
openapi = (REPO / "openapi.yaml").read_text(encoding="utf-8") if (REPO / "openapi.yaml").is_file() else ""
readme_text = (REPO / "contracts/README.md").read_text(encoding="utf-8") if (REPO / "contracts/README.md").is_file() else ""
openapi_version = ""
for _line in readme_text.splitlines():
    if _line.startswith("| `../openapi.yaml`"):
        _m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", _line)
        openapi_version = _m.group(1) if _m else ""
        break

# ---------- 路由：保持公开，不挂 ApiAuth ----------
route_lines = [ln.strip() for ln in route.splitlines()]
expect_routes = [
    "Route::get('api/resources', '\\app\\api\\controller\\Resource@index');",
    "Route::get('api/resources/<resource_id>', '\\app\\api\\controller\\Resource@show');",
    "Route::get('api/resources/<resource_id>/download-url', '\\app\\api\\controller\\Resource@downloadUrl');",
]
for expected in expect_routes:
    check(expected in route_lines, f"路由保持公开且未挂 ApiAuth: {expected}")

# ---------- 可选 JWT 与端/OS ----------
check(
    "public static function optional(Request $request): ?array" in user_ctx
    and "if (trim((string) $request->header('authorization', '')) === '')" in user_ctx
    and "return null;" in user_ctx
    and "return self::ensure($request);" in user_ctx,
    "UserContext::optional 支持可选 JWT（无 token 游客，有 token 校验，无效/过期抛 40101/40102）",
)
check(
    has_all(base_ctrl, ["PurchaseGuidance::fromRequest($request)", "UserContext::optional($request)"]),
    "BaseController::viewer 解析 X-Client-OS/purchase 与可选 JWT 用户",
)
check(
    has_all(base_ctrl, ["'platform'", "'channel'", "'os'", "'purchase'", "'user_id'"]),
    "viewer 返回 platform/channel/os/purchase/user_id",
)

# ---------- 资源列表/详情：付费可见 + 权益字段 + purchase ----------
check(
    "publicQuery($viewer, true)" not in public_svc
    and "freeOnly" not in public_svc
    and "where('access_mode', 'free')" not in public_svc,
    "列表/搜索/详情查询已移除仅免费限制（付费资源按契约可见）",
)
def method_block(src: str, start_marker: str, end_marker: str) -> str:
    i = src.find(start_marker)
    if i < 0:
        return ""
    j = src.find(end_marker, i + len(start_marker))
    return src[i:j] if j >= 0 else src[i:]


list_block = method_block(public_svc, "public function list(", "public function search(")
search_block = method_block(public_svc, "public function search(", "private function runSearch(")
run_search_block = method_block(public_svc, "private function runSearch(", "private function normalizeKeyword(")
detail_block = method_block(public_svc, "public function detail(", "public function publicItemsByIds(")
check(
    all(s in b for b, s in [
        (list_block, "$this->publicQuery($viewer)"),
        (list_block, "$this->hydrateList($rows, $viewer)"),
        (search_block, "$viewer"),
        (run_search_block, "$this->publicQuery($viewer)"),
        (run_search_block, "$this->hydrateList($rows, $viewer)"),
        (detail_block, "$this->publicQuery($viewer)"),
        (detail_block, "$this->hydrateList([$row], $viewer)[0]"),
    ]),
    "list/search/detail 均走同一公开可见性查询并按当前用户计算权益",
)
check(
    has_all(public_svc, [
        "(new EntitlementService())->entitledResourceIds($userId, $ids)",
        "array_fill_keys($entitledIds, true)",
        "isset($entitledSet[$id])",
    ]),
    "列表批量查询当前用户有效权益，避免 N+1",
)
check(
    has_all(public_svc, [
        "'requires_entitlement' => $requiresEntitlement",
        "'has_entitlement'      => $hasValidEntitlement",
        "$paidAccess = $accessMode !== 'free' || $isPaid;",
        "$requiresEntitlement = $paidAccess && !$hasValidEntitlement;",
    ]),
    "requires_entitlement 按「免费/已有权益=false，付费未解锁=true」动态计算",
)
check(
    has_all(public_svc, [
        "use app\\support\\PurchaseGuidance;",
        "$item['purchase'] = $viewer['purchase'] ?? PurchaseGuidance::forContext(",
        "(string) ($viewer['platform'] ?? 'h5')",
        "(string) ($viewer['os'] ?? 'other')",
    ]),
    "详情返回 purchase（按 X-Client-Platform + X-Client-OS，iOS 小程序隐藏购买入口）",
)
format_block = public_svc[
    public_svc.find("private function formatListItem"): public_svc.find("private function detailCategories")
]
format_return = format_block[format_block.rfind("return ["):]
check(
    not any(k in format_return for k in [
        "'storage_key'", "'bucket'", "'region'", "'checksum_sha256'", "'preview_key'",
        "'extra'", "'source_type'", "'source_ref'", "'admin_id'", "'username'",
    ]),
    "资源列表/详情输出不含存储定位/原始 extra/管理员等敏感字段",
)

# ---------- 权益查询：会员通配 + 单资源 + active + 未过期 ----------
ent_block = ent_svc[
    ent_svc.find("public function hasValidResourceEntitlement"): ent_svc.find("private function optionalDate")
]
check(
    has_all(ent_block, [
        "public function hasValidResourceEntitlement(int $userId, int $resourceId): bool",
        "public function entitledResourceIds(int $userId, array $resourceIds): array",
        "return $this->entitledResourceIds($userId, [$resourceId]) !== [];",
    ]),
    "EntitlementService 提供有效权益判定（单资源与批量）",
)
check(
    has_all(ent_block, [
        "->where('user_id', $userId)",
        "->where('status', 'active')",
        "whereRaw('(`expire_at` IS NULL OR `expire_at` > ?)', [$now])",
        "->whereIn('resource_id', $ids)",
    ]) and "`resource_id` = 0 AND `source_type` = ?" not in ent_block,
    "权益判定覆盖用户、active、未过期与显式逐资源（MEMBER-03 无全域通配）",
)
check(
    "'entitlement_id'" not in ent_block
    and "'granted_at'" not in ent_block
    and "'source_id'" not in ent_block
    and "->column('resource_id')" in ent_block,
    "权益查询只返回 resource_id/布尔结果，不泄露权益内部字段",
)

# ---------- 下载：免费保持，付费按登录+权益 ----------
download_block = download_svc[
    download_svc.find("public function publicDownloadUrl"): download_svc.find("public function adminDownloadUrl")
]
check(
    has_all(download_block, [
        "401, 40101",
        "422, 42201",
        "422, 42202",
        "404, 40401",
        "new EntitlementService())->hasValidResourceEntitlement($userId, $resourceId)",
        "(int) ($viewer['user_id'] ?? 0)",
    ]),
    "download-url 付费未登录 401/40101、已登录未解锁 422/42201、持有权益才签发",
)
check(
    download_block.find("findVisibleRowForDownload") >= 0
    and 0 <= download_block.find("42202") < download_block.find("401, 40101")
    < download_block.find("422, 42201") < download_block.find("resolveDownloadTarget"),
    "下载顺序：可见性 -> link_only 42202 -> 付费登录/权益 -> 文件就绪/签名",
)
issue_block = download_svc[download_svc.find("private function issueSignedUrl"): download_svc.find("private function resolveTtl")]
issue_return = issue_block[issue_block.rfind("return ["):]
issue_keys = set(re.findall(r"'([a-z_]+)'\s*=>", issue_return))
check(
    has_all(download_svc, [
        "409, 40902",
        "resolveDownloadTarget($row, null)",
        "where('role', 'main')",
    ]) and issue_keys == {"url", "expires_at", "expires_in"},
    "免费 hosted 签发、未就绪 409/40902 与响应字段 url/expires_at/expires_in 保持不变",
    f"keys={sorted(issue_keys)}",
)
check(
    all(k not in issue_return for k in ["'storage_key'", "'bucket'", "'region'"]),
    "签名下载响应不暴露 storage_key/bucket/region",
)

# ---------- 契约对齐（openapi 版本动态读取） ----------
check(
    bool(openapi_version)
    and re.search(rf"^  version: {re.escape(openapi_version)}\s*$", openapi, re.M) is not None,
    f"openapi.yaml 版本与 contracts/README.md 一致（{openapi_version or '缺失'}）",
)
check(
    has_all(openapi, [
        "has_entitlement:",
        "requires_entitlement:",
        "PurchaseGuidance:",
        "purchase_entry_visible",
        "ios_mp_weixin",
        "42201",
        "42202",
        "40101",
    ]),
    f"openapi {openapi_version} 含权益字段、purchase（iOS 隐藏）与 40101/42201/42202",
)
def contract_path_block(text: str, path: str) -> str:
    marker = f"\n  {path}:\n"
    start = text.find(marker)
    if start < 0:
        return ""
    body_start = start + len(marker)
    m = re.search(r"\n  /[A-Za-z0-9_{}/-]+:\n", text[body_start:])
    return text[body_start: body_start + m.start()] if m else text[body_start:]


download_op_block = contract_path_block(openapi, "/resources/{resource_id}/download-url")
check(
    "/resources:" in openapi
    and "/resources/{resource_id}:" in openapi
    and "operationId: getResourceDownloadUrl" in download_op_block
    and all(code in download_op_block for code in ["401/40101", "422/42201", "422/42202", "409/40902"]),
    "资源列表/详情/下载路径与付费/外链/未就绪错误码一致",
)

print(f"\np1b2c 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
