#!/usr/bin/env python3
"""阶段 2 · 20261217 会员决策静态验收核对（对齐 contracts/admin.yaml 0.6.0-stage3 / openapi.yaml 1.6.0-stage3）。

依据：D-018（MEMBER-01~07、P0-10）、决策落地清单、待决事项 3.3「参数待补」。
覆盖：
  1) VIP 套餐契约：duration_value / duration_unit / is_lifetime / price_cents；duration_days 仅废弃兼容；
  2) 会员设置契约：GET/PATCH /settings/membership 与字段 member_discount_percent / monthly_free_quota / free_quota_enabled；
  3) C 端免费额度展示字段：MembershipSummary 的 monthly_free_quota / free_quota_used / free_quota_remaining / free_quota_reset_at；
  4) membership-unlocks-all 仅作废弃兼容存在、页面不得调用；entitlement.resource_id=0 通配语义描述已移除；
  5) admin / C 端 MembershipPlan schema 字段一致性；
  6) 后端静态实现证据（迁移 0017（原 0014）、seed、8 折整数分、免费额度配置、存储/Redis 边界）。
说明：
  - 本脚本只做静态文本/结构核对，不代表 PHP/MySQL 运行验收；
  - [FAIL] 为必须修复的验收失败；[GAP] 为已确认的真实产品/契约元数据缺口（单独列出，不计入 exit 1）；
  - 不验收未定义的免费额度领取/消耗/自动抵扣流程（MEMBER-08 待决）。
用法：python3 server/tests/membership_accept/static_acceptance_check.py
退出码：存在 FAIL 时返回 1。
"""
from pathlib import Path
import re
import sys

REPO = Path(__file__).resolve().parents[3]
SERVER = REPO / "server"
PASSED = 0
FAILED = 0
GAPS = 0


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8") if path.is_file() else ""


def contract_version(row_prefix: str) -> str:
    for line in read(REPO / "contracts/README.md").splitlines():
        if line.startswith(row_prefix):
            m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", line)
            return m.group(1) if m else ""
    return ""


ADMIN_VERSION = contract_version("| `contracts/admin.yaml`")
C_VERSION = contract_version("| `../openapi.yaml`")


def check(cond: bool, name: str, detail: str = "") -> None:
    global PASSED, FAILED
    if cond:
        PASSED += 1
        print(f"[PASS] {name}" + (f" — {detail}" if detail else ""))
    else:
        FAILED += 1
        print(f"[FAIL] {name}" + (f" — {detail}" if detail else ""))


def record_gap(name: str, detail: str) -> None:
    global GAPS
    GAPS += 1
    print(f"[GAP] {name} — {detail}")


def schema_block(text: str, schema_name: str):
    """按缩进截取 components.schemas 下的单个 schema 文本（不依赖 PyYAML）。"""
    lines = text.splitlines()
    start = None
    for idx, line in enumerate(lines):
        if re.match(rf"^    {re.escape(schema_name)}:\s*$", line):
            start = idx
            break
    if start is None:
        return None
    block = []
    for line in lines[start + 1:]:
        if re.match(r"^    \S", line):
            break
        block.append(line)
    return "\n".join(block)


def schema_list(block: str, key: str):
    if not block:
        return []
    lines = block.splitlines()
    out = []
    in_key = False
    for line in lines:
        if re.match(rf"^      {re.escape(key)}:\s*$", line):
            in_key = True
            continue
        if in_key:
            if re.match(r"^      \S", line):
                break
            m = re.match(r"^\s*-\s+(\S+)\s*$", line)
            if m:
                out.append(m.group(1))
    return out


def schema_properties(block: str):
    """返回 {属性名: 属性片段文本}。"""
    if not block:
        return {}
    lines = block.splitlines()
    props = {}
    start = None
    for idx, line in enumerate(lines):
        if re.match(r"^      properties:\s*$", line):
            start = idx + 1
            break
    if start is None:
        return props
    cur = None
    buf = []
    for line in lines[start:]:
        m = re.match(r"^        (\S[^:]*):\s*$", line)
        if m:
            if cur is not None:
                props[cur] = "\n".join(buf)
            cur = m.group(1)
            buf = []
            continue
        if re.match(r"^      \S", line):
            break
        if cur is not None:
            buf.append(line)
    if cur is not None:
        props[cur] = "\n".join(buf)
    return props


def prop_type(fragment: str) -> str:
    m = re.search(r"^\s+type:\s*(.+?)\s*$", fragment, re.M)
    if not m:
        return ""
    raw = m.group(1).strip()
    if "nullable: true" in fragment:
        if raw == "string":
            return "string|null"
        if raw == "integer":
            return "integer|null"
        return f"{raw}|null"
    if raw in ("[string, 'null']", '[string, "null"]'):
        return "string|null"
    if raw in ("[integer, 'null']", '[integer, "null"]'):
        return "integer|null"
    return raw


def prop_enum(fragment: str):
    values = []
    lines = fragment.splitlines()
    in_enum = False
    for line in lines:
        if re.match(r"^\s+enum:\s*$", line):
            in_enum = True
            continue
        if in_enum:
            m = re.match(r"^\s*-\s+(.+?)\s*$", line)
            if m:
                values.append(m.group(1).strip("'\""))
            elif line.strip() and not line.strip().startswith("-"):
                if re.match(r"^\s+\w+:", line):
                    break
    return values


def prop_deprecated(fragment: str) -> bool:
    return re.search(r"^\s+deprecated:\s*true\s*$", fragment, re.M) is not None


def occurrences(text: str, needle: str):
    return [i + 1 for i, line in enumerate(text.splitlines()) if needle in line]


def line_of_pattern(text: str, pattern: str) -> int:
    m = re.search(pattern, text, re.M)
    return text[:m.start()].count("\n") + 1 if m else 0


def operation_region(text: str, path: str, method: str = None) -> str:
    lines = text.splitlines()
    start = None
    for idx, line in enumerate(lines):
        if re.match(rf"^  {re.escape(path)}:\s*$", line):
            start = idx + 1
            break
    if start is None:
        return ""
    region = []
    for line in lines[start:]:
        if re.match(r"^  \S", line):
            break
        region.append(line)
    if method is None:
        return "\n".join(region)
    method_lines = []
    in_method = False
    for line in region:
        if re.match(rf"^    {re.escape(method)}:\s*$", line):
            in_method = True
            continue
        if in_method:
            if re.match(r"^    \S", line):
                break
            method_lines.append(line)
    return "\n".join(method_lines)


def active_wildcard_lines(text: str):
    out = []
    for idx, line in enumerate(text.splitlines(), 1):
        if not any(p in line for p in ("resource_id=0", "resource_id = 0", "resource_id IN (0")):
            continue
        if not any(k in line for k in ("entitlement", "通配")):
            continue
        if any(k in line for k in ("移除", "不再", "不支持", "不适用", "不得", "禁止", "已废弃", ">0", "具体资源 ID")):
            continue
        out.append(f"{idx}:{line.strip()}")
    return out


def main() -> int:
    admin_yaml = read(REPO / "contracts/admin.yaml")
    openapi = read(REPO / "openapi.yaml")
    server_route = read(SERVER / "route/app.php")
    setting_service = read(SERVER / "app/service/SettingService.php")
    setting_ctrl = read(SERVER / "app/admin/controller/Setting.php")
    db_seed = read(SERVER / "app/command/DbSeed.php")
    membership_cfg = read(SERVER / "config/membership.php")
    membership_svc = read(SERVER / "app/service/MembershipService.php")
    membership_plan_svc = read(SERVER / "app/service/MembershipPlanService.php")
    order_svc = read(SERVER / "app/service/OrderService.php")
    payment_svc = read(SERVER / "app/service/PaymentService.php")
    entitlement_svc = read(SERVER / "app/service/EntitlementService.php")
    auth_svc = read(SERVER / "app/service/WechatAuthService.php")
    duration_php = read(SERVER / "app/support/VipPlanDuration.php")
    migration_0017 = read(SERVER / "database/migrations/20261217_0017_decisions_20261217.sql")
    admin_types_membership = read(REPO / "admin/src/types/membership.ts")
    admin_api_membership = read(REPO / "admin/src/api/membership.ts")
    admin_mock = read(REPO / "admin/src/api/mock.ts")
    c_types_trade = read(REPO / "ZWXC-Star/types/trade.ts")
    c_types_auth = read(REPO / "ZWXC-Star/types/auth.ts")
    c_common_membership = read(REPO / "ZWXC-Star/common/membership.ts")
    c_vip_page = read(REPO / "ZWXC-Star/pages/vip/index.uvue")

    print("== 0. 契约版本 ==")
    admin_ver = re.search(r"^  version:\s*(\S+)\s*$", admin_yaml, re.M)
    c_ver = re.search(r"^  version:\s*(\S+)\s*$", openapi, re.M)
    check(admin_ver is not None and admin_ver.group(1) == ADMIN_VERSION,
          f"contracts/admin.yaml 版本为 {ADMIN_VERSION}", admin_ver.group(1) if admin_ver else "缺失")
    check(c_ver is not None and c_ver.group(1) == C_VERSION,
          f"openapi.yaml 版本为 {C_VERSION}", c_ver.group(1) if c_ver else "缺失")

    print("\n== 1. VIP 套餐契约（0.6.0-stage3 / 1.6.0-stage3） ==")
    admin_plan = schema_block(admin_yaml, "MembershipPlan")
    c_plan = schema_block(openapi, "MembershipPlan")
    admin_req = schema_block(admin_yaml, "MembershipPlanCreateRequest")
    admin_upd = schema_block(admin_yaml, "MembershipPlanUpdateRequest")
    check(admin_plan is not None, "[CONTRACT] contracts/admin.yaml 存在 MembershipPlan schema")
    check(c_plan is not None, "[CONTRACT] openapi.yaml 存在 MembershipPlan schema")

    admin_props = schema_properties(admin_plan or "")
    c_props = schema_properties(c_plan or "")
    admin_req_props = schema_properties(admin_req or "")
    admin_upd_props = schema_properties(admin_upd or "")
    admin_required = schema_list(admin_plan or "", "required")
    c_required = schema_list(c_plan or "", "required")

    for field in ["duration_value", "duration_unit", "is_lifetime", "price_cents"]:
        check(field in admin_props, f"[CONTRACT] admin MembershipPlan 含 {field}")
        check(field in c_props, f"[CONTRACT] C 端 MembershipPlan 含 {field}")
    check("is_lifetime" in admin_required and "price_cents" in admin_required,
          "admin MembershipPlan 必填含 is_lifetime/price_cents", str(admin_required))
    check("is_lifetime" in c_required and "price_cents" in c_required,
          "C 端 MembershipPlan 必填含 is_lifetime/price_cents", str(c_required))
    check("duration_value" not in admin_required and "duration_unit" not in admin_required,
          "admin MembershipPlan 新周期字段可选（终身计划可为 null）")
    check("duration_value" not in c_required and "duration_unit" not in c_required,
          "C 端 MembershipPlan 新周期字段可选（终身计划可为 null）")
    check("integer" in prop_type(admin_props.get("price_cents", "")),
          "admin price_cents 为整数分", prop_type(admin_props.get("price_cents", "")))
    check("integer" in prop_type(c_props.get("price_cents", "")),
          "C 端 price_cents 为整数分", prop_type(c_props.get("price_cents", "")))
    check("boolean" in prop_type(admin_props.get("is_lifetime", ""))
          and "boolean" in prop_type(c_props.get("is_lifetime", "")),
          "admin/C 端 is_lifetime 均为 boolean")
    for label, props in [("admin", admin_props), ("C 端", c_props)]:
        enum_vals = prop_enum(props.get("duration_unit", ""))
        check(all(v in enum_vals for v in ["day", "week", "month", "year"]),
              f"{label} duration_unit 枚举含 day/week/month/year", str(enum_vals))
    check("nullable: true" in admin_props.get("duration_value", "")
          and "null" in prop_type(c_props.get("duration_value", "")),
          "admin/C 端 duration_value 支持终身计划 null")
    check("nullable: true" in admin_props.get("duration_unit", "")
          and "null" in prop_type(c_props.get("duration_unit", "")),
          "admin/C 端 duration_unit 支持终身计划 null")

    for label, props in [("admin", admin_props), ("C 端", c_props)]:
        check("duration_days" in props and prop_deprecated(props.get("duration_days", "")),
              f"{label} MembershipPlan duration_days 保留并标 deprecated: true")
    check("duration_days" not in admin_required and "duration_days" not in c_required,
          "duration_days 不再作为必填字段")

    for field in ["duration_value", "duration_unit", "is_lifetime", "price_cents"]:
        check(field in admin_req_props, f"[CONTRACT] admin MembershipPlanCreateRequest 含 {field}")
        check(field in admin_upd_props, f"[CONTRACT] admin MembershipPlanUpdateRequest 含 {field}")
    for label, props in [("CreateRequest", admin_req_props), ("UpdateRequest", admin_upd_props)]:
        check("duration_days" in props and prop_deprecated(props.get("duration_days", "")),
              f"admin MembershipPlan{label} duration_days 标 deprecated: true")

    print("\n== 2. 会员设置接口契约与后端实现 ==")
    settings_path_region = operation_region(admin_yaml, "/settings/membership")
    check(settings_path_region != "", "[CONTRACT] contracts/admin.yaml 存在 /settings/membership")
    get_region = operation_region(admin_yaml, "/settings/membership", "get")
    patch_region = operation_region(admin_yaml, "/settings/membership", "patch")
    check("operationId: getMembershipSetting" in get_region, "[CONTRACT] GET /settings/membership 已定义")
    check("operationId: updateMembershipSetting" in patch_region, "[CONTRACT] PATCH /settings/membership 已定义")
    check("x-permission: setting.manage" in get_region and "x-permission: setting.manage" in patch_region,
          "GET/PATCH /settings/membership 权限码 setting.manage")
    check("csrfHeader" in patch_region, "PATCH /settings/membership 要求 CSRF")
    check("confirm=true" in patch_region or "confirm" in patch_region,
          "[CONTRACT] PATCH /settings/membership 要求 confirm 二次确认")

    admin_setting = schema_block(admin_yaml, "MembershipSetting") or ""
    setting_props = schema_properties(admin_setting)
    setting_required = schema_list(admin_setting, "required")
    for field in ["key", "member_discount_percent", "monthly_free_quota", "free_quota_enabled", "version"]:
        check(field in setting_props, f"[CONTRACT] MembershipSetting 含 {field}")
    check(all(f in setting_required for f in ["key", "member_discount_percent", "monthly_free_quota", "free_quota_enabled", "version"]),
          "MembershipSetting 必填含三字段与版本", str(setting_required))
    check("integer" in prop_type(setting_props.get("member_discount_percent", ""))
          and "minimum: 1" in setting_props.get("member_discount_percent", "")
          and "maximum: 100" in setting_props.get("member_discount_percent", ""),
          "member_discount_percent 为 1–100 整数")
    check("integer" in prop_type(setting_props.get("monthly_free_quota", ""))
          and "minimum: 0" in setting_props.get("monthly_free_quota", ""),
          "monthly_free_quota 为 >=0 整数")
    check("boolean" in prop_type(setting_props.get("free_quota_enabled", "")),
          "free_quota_enabled 为 boolean")
    check(all("membership_unlocks_all" not in k for k in setting_props)
          and "不在本对象返回" in admin_setting,
          "MembershipSetting 不返回 membership_unlocks_all")

    admin_setting_req = schema_block(admin_yaml, "MembershipSettingUpdateRequest") or ""
    setting_req_props = schema_properties(admin_setting_req)
    for field in ["member_discount_percent", "monthly_free_quota", "free_quota_enabled", "expected_version", "reason", "confirm"]:
        check(field in setting_req_props, f"[CONTRACT] MembershipSettingUpdateRequest 含 {field}")
    check("confirm" in schema_list(admin_setting_req, "required"),
          "MembershipSettingUpdateRequest 必填 confirm")

    check(re.search(r"Route::get\('settings/membership'", server_route) is not None
          and re.search(r"Route::rule\('settings/membership',\s*'\\app\\admin\\controller\\Setting@updateMembershipSettings',\s*'PATCH'\)", server_route) is not None,
          "后端路由注册 GET/PATCH /adminapi/settings/membership")
    check("function getMembershipSettings" in setting_ctrl
          and "function updateMembershipSettings" in setting_ctrl,
          "Setting 控制器实现 get/updateMembershipSettings")
    check("const MEMBERSHIP_DISCOUNT_KEY = 'membership_discount_percent'" in setting_service
          and "const MEMBERSHIP_QUOTA_KEY = 'membership_monthly_free_quota'" in setting_service
          and "const MEMBERSHIP_FREE_QUOTA_ENABLED_KEY = 'membership_free_quota_enabled'" in setting_service,
          "SettingService 存储键为 membership_discount_percent / membership_monthly_free_quota / membership_free_quota_enabled")
    check("'member_discount_percent' => 80" in setting_service
          and "'monthly_free_quota'      => 0" in setting_service
          and "'free_quota_enabled'      => false" in setting_service,
          "SettingService 默认值 80 / 0 / false")
    check("function getMembershipSettings" in setting_service
          and "function updateMembershipSettings" in setting_service
          and "expected_version" in setting_service
          and "40902" in setting_service
          and "'setting.update'" in setting_service,
          "SettingService 实现聚合读取、confirm/expected_version(40902) 与 setting.update 审计")
    check("'membership_discount_percent'" in db_seed and "'80'" in db_seed
          and "'membership_monthly_free_quota'" in db_seed and "'0'" in db_seed
          and "'membership_free_quota_enabled'" in db_seed and "'false'" in db_seed,
          "seed 写入会员设置三键默认值 80/0/false")
    check("membership_setting_keys" in membership_cfg
          and "'discount_percent' => 'membership_discount_percent'" in membership_cfg
          and "'monthly_free_quota' => 'membership_monthly_free_quota'" in membership_cfg
          and "'free_quota_enabled' => 'membership_free_quota_enabled'" in membership_cfg,
          "config/membership.php 声明会员设置三键映射")
    check("(new SettingService())->getMembershipSettings()" in membership_svc
          and "public function settings(): array" in membership_svc
          and "'member_discount_percent' => $percent" in membership_svc
          and "'monthly_free_quota'      => max(0, (int) $setting['monthly_free_quota'])" in membership_svc
          and "'free_quota_enabled'      => (bool) $setting['free_quota_enabled']" in membership_svc,
          "MembershipService::settings() 读取 SettingService 三字段并提供 config 兜底")
    check("public function applySinglePurchaseDiscount(int $priceCents): int" in membership_svc
          and "intdiv($priceCents * $percent + 50, 100)" in membership_svc,
          "MembershipService 会员单篇 8 折整数分四舍五入")
    check("if (!$settings['free_quota_enabled'])" in membership_svc
          and "public function effectiveMonthlyFreeQuota(): int" in membership_svc
          and "public function freeQuotaSummary(int $userId = 0): array" in membership_svc,
          "免费额度开关关闭时生效额度为 0，仅提供展示摘要")

    check("'/settings/membership'" in admin_api_membership
          and "method: 'PATCH'" in admin_api_membership
          and "getMembershipSetting" in admin_api_membership
          and "updateMembershipSetting" in admin_api_membership,
          "admin API 对齐 GET/PATCH /settings/membership")
    check("getMembershipSetting" in read(REPO / "admin/src/views/membership/MembershipSettingsView.vue")
          and "updateMembershipSetting" in read(REPO / "admin/src/views/membership/MembershipSettingsView.vue")
          and "member_discount_percent" in read(REPO / "admin/src/views/membership/MembershipSettingsView.vue")
          and "monthly_free_quota" in read(REPO / "admin/src/views/membership/MembershipSettingsView.vue")
          and "free_quota_enabled" in read(REPO / "admin/src/views/membership/MembershipSettingsView.vue"),
          "管理后台会员设置页调用新接口并使用三字段")

    print("\n== 3. C 端免费额度展示字段 ==")
    c_summary = schema_block(openapi, "MembershipSummary") or ""
    c_summary_props = schema_properties(c_summary)
    for field in ["monthly_free_quota", "free_quota_used", "free_quota_remaining", "free_quota_reset_at"]:
        check(field in c_summary_props, f"[CONTRACT] MembershipSummary 含免费额度展示字段 {field}")
    check("不定义领取/消耗/自动抵扣" in c_summary
          and "MEMBER-08" in c_summary,
          "[CONTRACT] MembershipSummary 明确免费额度仅供展示、消耗规则待 MEMBER-08")
    me_get_desc_region = operation_region(openapi, "/auth/me", "get")
    check("monthly_free_quota" in me_get_desc_region, "[CONTRACT] GET /auth/me 说明会员摘要含免费额度展示字段")
    check("freeQuotaSummary" in auth_svc
          and "array_merge" in auth_svc
          and all(k in auth_svc for k in ["monthly_free_quota", "free_quota_used", "free_quota_remaining", "free_quota_reset_at"]),
          "WechatAuthService::membershipSummary 输出四个免费额度展示字段")
    check(all(k in membership_svc for k in ["'monthly_free_quota'   => $quota", "'free_quota_used'      => $used",
                                            "'free_quota_remaining' => max(0, $quota - $used)",
                                            "'free_quota_reset_at'  => $resetAt"]),
          "MembershipService::freeQuotaSummary 返回四个展示字段")
    for field in ["monthly_free_quota", "free_quota_used", "free_quota_remaining", "free_quota_reset_at"]:
        check(field in c_types_auth, f"ZWXC-Star/types/auth.ts 对齐 {field}")
    check("resolveFreeQuota" in c_common_membership
          and "resolveFreeQuota" in c_vip_page
          and "quotaVisible" in c_vip_page,
          "ZWXC-Star 会员页按接口返回展示免费额度（缺失/0 不伪造）")
    check("free_quota_enabled" not in c_summary,
          "C 端 MembershipSummary 不返回后台开关 free_quota_enabled（以生效额度 0 表达未启用）",
          "按 0.6.0-stage3 契约，free_quota_enabled 仅管理端设置字段")

    print("\n== 4. membership-unlocks-all 废弃兼容 / 页面不得调用 / resource_id=0 通配移除 ==")
    unlocks_region = operation_region(admin_yaml, "/settings/membership-unlocks-all")
    check(unlocks_region != "", "[CONTRACT] /settings/membership-unlocks-all 仅作废弃兼容保留")
    check("deprecated: true" in operation_region(admin_yaml, "/settings/membership-unlocks-all", "get")
          and "deprecated: true" in operation_region(admin_yaml, "/settings/membership-unlocks-all", "patch"),
          "[CONTRACT] GET/PATCH /settings/membership-unlocks-all 均标 deprecated: true")
    check("不再用于解锁全部" in unlocks_region, "[CONTRACT] 废弃接口说明不再用于解锁全部内容")
    check(prop_deprecated(schema_block(admin_yaml, "MembershipUnlocksAll") or ""),
          "[CONTRACT] MembershipUnlocksAll schema 标 deprecated: true")
    check("Route::get('settings/membership-unlocks-all'" in server_route
          and "settings/membership-unlocks-all" in server_route,
          "后端仅保留 membership-unlocks-all 历史兼容路由")
    check("function getMembershipUnlocksAll" in setting_ctrl
          and "function updateMembershipUnlocksAll" in setting_ctrl
          and "function getMembershipUnlocksAll" in setting_service
          and "function setMembershipUnlocksAll" in setting_service,
          "后端仅保留 membership-unlocks-all 兼容读写方法")

    compat_files = {
        (REPO / "admin/src/api/membership.ts").resolve(),
        (REPO / "admin/src/api/mock.ts").resolve(),
        (REPO / "admin/src/types/membership.ts").resolve(),
    }
    page_hits = []
    admin_src = REPO / "admin/src"
    for path in sorted(admin_src.rglob("*")):
        if path.is_file() and path.suffix in (".ts", ".vue", ".js", ".tsx", ".jsx") and path.resolve() not in compat_files:
            content = read(path)
            for token in ("membership-unlocks-all", "MembershipUnlocksAll", "getMembershipUnlocksAll", "updateMembershipUnlocksAll"):
                if token in content:
                    page_hits.append(f"{path.relative_to(REPO)}:{token}")
    check(page_hits == [], "管理后台页面/路由/组件不得调用 membership-unlocks-all", str(page_hits[:5]))
    check("membership-unlocks-all" not in admin_api_membership
          and "getMembershipUnlocksAll" not in admin_api_membership
          and "membership-unlocks-all" not in admin_mock,
          "admin 前端已移除 membership-unlocks-all 旧接口导出（后端仅保留历史兼容）")

    wildcard_admin = active_wildcard_lines(admin_yaml)
    wildcard_openapi = active_wildcard_lines(openapi)
    check(wildcard_admin == [], "[CONTRACT] admin 契约无生效的 resource_id=0 通配语义描述（仅允许「已移除/不支持」说明）",
          str(wildcard_admin[:5]))
    check(wildcard_openapi == [], "[CONTRACT] openapi 契约无生效的 resource_id=0 通配语义描述",
          str(wildcard_openapi[:5]))
    check("通配语义已移除" in admin_yaml and "通配语义已移除" in openapi,
          "admin/C 端契约明确记录 resource_id=0 通配语义已移除")

    check("'resource_id' => 0" not in payment_svc and '"resource_id" => 0' not in payment_svc,
          "PaymentService 不写 entitlement.resource_id=0 通配")
    check("hasValidUnlocksAllMembershipOrder" not in entitlement_svc
          and "resource_id = 0" not in entitlement_svc
          and "resource_id IN (0" not in entitlement_svc,
          "EntitlementService 访问判定无 resource_id=0 通配、无 unlocksAll 放宽")
    check("['membership', 'both']" in payment_svc or "'membership', 'both'" in payment_svc,
          "会员履约仅按 published AND access_mode IN (membership,both) 逐资源授予")

    print("\n== 5. admin / C 端 MembershipPlan schema 与前端类型一致性 ==")
    common = sorted(set(admin_props) & set(c_props))
    mismatched = []
    for name in common:
        if prop_type(admin_props[name]) != prop_type(c_props[name]):
            mismatched.append(f"{name}: admin={prop_type(admin_props[name])} / C={prop_type(c_props[name])}")
    check(mismatched == [], "admin 与 C 端 MembershipPlan 公共字段类型一致", str(mismatched))
    for field in ["plan_id", "name", "price_cents", "duration_value", "duration_unit",
                  "is_lifetime", "duration_days", "benefits"]:
        check(field in admin_props and field in c_props, f"admin/C 端公共字段均存在 {field}")

    for label, text in [("admin types", admin_types_membership), ("ZWXC-Star types", c_types_trade)]:
        for field in ["duration_value", "duration_unit", "is_lifetime", "price_cents"]:
            check(field in text, f"{label} 同步 VIP 套餐字段 {field}")
    for label, text in [("admin api", admin_api_membership), ("admin types", admin_types_membership)]:
        for field in ["member_discount_percent", "monthly_free_quota", "free_quota_enabled"]:
            check(field in text, f"{label} 对齐会员设置字段 {field}")

    print("\n== 6. 后端静态实现证据（迁移/周期/seed/计费/存储/Redis） ==")
    check("20261217_0017_decisions_20261217" in migration_0017
          and all(k in migration_0017 for k in ("duration_value", "duration_unit", "is_lifetime")),
          "迁移 0017 增加 vip_plan 周期三列（原 0014）")
    check("information_schema.COLUMNS" in migration_0017
          and "INSERT IGNORE INTO `schema_migrations`" in migration_0017,
          "迁移 0017 幂等（information_schema 判断）并登记 schema_migrations")
    check("DROP TABLE" not in migration_0017.upper() and "TRUNCATE" not in migration_0017.upper(),
          "迁移 0017 无 DROP/TRUNCATE")
    check("'月度会员'" in db_seed and "duration_unit' => 'month'" in db_seed
          and "'年度会员'" in db_seed and "duration_unit' => 'year'" in db_seed,
          "seed 提供月/年两档占位计划（MEMBER-01）")
    check("'price'          => '0.00'" in db_seed or "'price'           => '0.00'" in db_seed,
          "seed 会员占位价格 0.00 未写死实际定价（MEMBER-02 参数待补）")
    check("UNIT_ENUM = ['day', 'week', 'month', 'year']" in duration_php
          and "public static function isLifetime" in duration_php
          and "public static function expiryFrom" in duration_php,
          "VipPlanDuration 支持 day/week/month/year 与终身 expire_at=null")
    check("'duration_days'  => VipPlanDuration::legacyDaysOrNull($row)" in membership_plan_svc
          and "'duration_value' => VipPlanDuration::valueOrNull($row)" in membership_plan_svc
          and "'duration_unit'  => VipPlanDuration::unitOrNull($row)" in membership_plan_svc
          and "'is_lifetime'    => $isLifetime" in membership_plan_svc
          and "'price_cents'    => InputValidator::centsFromDecimal" in membership_plan_svc,
          "MembershipPlanService 响应输出 duration_value/duration_unit/is_lifetime/price_cents，duration_days 仅兼容")
    check("$membership->isActiveMember($userId)" in order_svc
          and "$membership->applySinglePurchaseDiscount($priceCents)" in order_svc,
          "OrderService 对有效会员单篇下单应用会员折扣")
    check("public function freeTrialEnabled(): bool" in membership_svc
          and "public function autoRenewEnabled(): bool" in membership_svc
          and "return false;" in membership_svc,
          "无免费试用、不自动续费（MEMBER-06/07）")

    storage_cfg = read(SERVER / "config/storage.php")
    cache_cfg = read(SERVER / "config/cache.php")
    storage_factory = read(SERVER / "app/storage/StorageFactory.php")
    upload_svc = read(SERVER / "app/service/UploadService.php")
    env_example = read(SERVER / ".env.example")
    check("$appEnv === 'production' ? 'cos' : 'local'" in storage_cfg
          and "root_path('runtime/storage')" in storage_cfg
          and "COS_SECRET_ID" in storage_cfg,
          "存储驱动：production 默认 cos、非生产默认 local 且落 runtime/storage")
    check("return $appEnv !== 'production';" in storage_factory
          and "非 local 环境不可使用 local provider" in upload_svc,
          "生产环境禁止 local 临时存储")
    env_keys = [line.split("=", 1)[0].strip() for line in env_example.splitlines()
                if line.strip() and not line.strip().startswith("#") and "=" in line]
    check(not any(k.startswith("OSS_") for k in env_keys)
          and all(k in env_keys for k in ["COS_REGION", "COS_BUCKET", "COS_SECRET_ID", "COS_SECRET_KEY"]),
          ".env.example 统一 COS_* 键名且无 OSS_* 残留")
    check("$appEnv === 'production' ? 'redis' : 'file'" in cache_cfg,
          "缓存/限流/短期锁：production 默认 redis、本地/测试默认 file")
    check("不静默降级" in cache_cfg,
          "显式配置 redis 不可用时不静默降级（需运行态验证退出/报错）")

    print("\n== 7. 真实产品/契约元数据缺口（单独列出，不计入 FAIL） ==")
    settings_status_ok = "待后端新增路由" not in get_region
    if settings_status_ok:
        check(True, "[CONTRACT] GET/PATCH /settings/membership x-todo 与实现一致")
    else:
        record_gap(
            "契约元数据过期：GET/PATCH /settings/membership x-todo 仍称「待后端新增路由」",
            f"admin.yaml:{line_of_pattern(admin_yaml, r'^      x-todo: 后端当前仅有')} / :{line_of_pattern(admin_yaml, r'^  /settings/membership:')}；"
            "实际后端 route/app.php+Setting 控制器+SettingService+管理后台 MembershipSettingsView 已实现，需契约维护方校正 x-todo",
        )

    lifetime_desc_stale = any(p in admin_yaml or p in openapi for p in (
        "现有后端实现返回 `0`",
        "现有后端实现返回 `day`",
        "现有后端实现返回 36500 兼容上限",
    ))
    lifetime_code_returns_null = ("public static function valueOrNull" in duration_php
                                  and "public static function unitOrNull" in duration_php
                                  and "public static function legacyDaysOrNull" in duration_php
                                  and duration_php.count("if (self::isLifetime($plan)) {\n            return null;") >= 3)
    if lifetime_desc_stale and lifetime_code_returns_null:
        record_gap(
            "契约周期字段说明过期：仍写「现有后端实现返回 0/day/36500 兼容上限需对齐」，实际后端终身计划返回 null/null/null",
            f"contracts/admin.yaml:7073/7082/7092、openapi.yaml:2151/2160；"
            "实际 server/app/support/VipPlanDuration.php:91-121（valueOrNull/unitOrNull/legacyDaysOrNull 对终身返回 null），功能符合契约允许值但说明需更正",
        )
    else:
        check(not lifetime_desc_stale, "契约周期字段说明与后端终身计划 null 行为一致")

    print(f"\nmembership 验收静态核对: {PASSED} passed, {FAILED} failed, {GAPS} gap(s)")
    print("边界：本脚本未运行 PHP/MySQL/Redis/HTTP，仅静态核对；"
          "免费额度消耗/领取/抵扣规则待 MEMBER-08，不在本次验收范围；"
          "运行验收见 docs/06-测试&验证标准文档/会员决策验收用例与本地验证清单-20261217.md")
    return 0 if FAILED == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
