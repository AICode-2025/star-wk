#!/usr/bin/env python3
"""阶段 1B 出口验收（B-01~B-33）静态核对脚本（无需 PHP/MySQL/微信凭据/HBuilderX）。

覆盖（契约版本与计数从 contracts/README.md 动态读取，阶段 3 集成基线）：
  1) 契约版本与 path/operation 数量（与 contracts/README.md 一致）
  2) 路由 ↔ 契约 path/operation 映射（全部契约 operation 均有路由；jsapi 业务路由已移除）
  3) 权限码与种子/管理端中间件映射（契约权限码与种子/中间件一致）
  4) 迁移版本唯一有序（数量与序号从 server/database/migrations 实际文件读取）/ 幂等 /
     无 DROP·TRUNCATE / 无 tenant_id / 登记 schema_migrations
  5) 1B 关键静态实现证据（登录/JWT、会员/订单、JSAPI 预支付、回调验签解密幂等、
     主动查单、iOS 隐藏购买、退款、会员开关与会员订单通配、对账、下载权益、
     支付配置掩码、AES-256-GCM 密钥存储、C 端限流）
说明：
  - [ENV] 为环境/外部条件（开发期 env=dev、AppID 待用户提供、真机/商户/编译），不计 FAIL；
  - [OPEN-P2] 为已知未闭合 P2 缺口（不满足当前实现但非 P0/P1），单独统计不计 FAIL，报告中列明。
用法：python3 server/tests/p1b_accept/static_acceptance_check.py
退出码：存在 FAIL（P0/P1/契约/阻断级静态项）时返回 1。
"""
from pathlib import Path
import importlib.util
import re
import sys

REPO = Path(__file__).resolve().parents[3]
SERVER = REPO / "server"
ADMIN = REPO / "admin"
PASSED = 0
FAILED = 0
OPEN_P2 = 0
ENV_BOUNDARY = 0
KNOWN_GAPS = []


def load_route_audit():
    """复用主干 contract_route_audit.py 的契约↔路由分类结果（不在本脚本维护白名单）。"""
    path = SERVER / "tests" / "contract_route_audit.py"
    spec = importlib.util.spec_from_file_location("contract_route_audit", path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod.audit(REPO, REPO / "contracts/admin.yaml", REPO / "openapi.yaml", SERVER / "route/app.php")


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8") if path.is_file() else ""


def readme_contract_meta() -> dict:
    """从 contracts/README.md 契约清单读取版本与 path/op 计数。"""
    text = read(REPO / "contracts/README.md")
    meta = {}
    for line in text.splitlines():
        if line.startswith("| `contracts/admin.yaml`"):
            key = "admin"
        elif line.startswith("| `../openapi.yaml`"):
            key = "cend"
        else:
            continue
        vm = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", line)
        cm = re.search(r"(\d+) path / (\d+) (?:ops|operations?)", line)
        if vm and cm:
            meta[key] = {
                "version": vm.group(1),
                "paths": int(cm.group(1)),
                "ops": int(cm.group(2)),
            }
    return meta


def check(cond: bool, name: str, detail: str = "") -> None:
    global PASSED, FAILED
    if cond:
        PASSED += 1
        print(f"[PASS] {name}" + (f" — {detail}" if detail else ""))
    else:
        FAILED += 1
        print(f"[FAIL] {name}" + (f" — {detail}" if detail else ""))


def check_open_p2(cond: bool, name: str, detail: str = "") -> None:
    """已知 P2 缺口检查：已实现计 PASS，未实现计 OPEN-P2（不阻塞静态退出码）。"""
    global PASSED, OPEN_P2
    if cond:
        PASSED += 1
        print(f"[PASS] {name}" + (f" — {detail}" if detail else ""))
    else:
        OPEN_P2 += 1
        print(f"[OPEN-P2] {name}" + (f" — {detail}" if detail else ""))


def note_env(cond: bool, name: str, detail: str = "") -> None:
    """环境/外部条件说明：不计入 PASS/FAIL，仅留痕。"""
    global ENV_BOUNDARY
    ENV_BOUNDARY += 1
    label = "已就绪" if cond else "待外部/上线条件"
    print(f"[ENV] {label} {name}" + (f" — {detail}" if detail else ""))


def yaml_operations(path: Path):
    """仅解析 paths 下的 method/operation 字段（不依赖 PyYAML）。"""
    lines = read(path).splitlines()
    ops = []
    in_paths = False
    cur_path = None
    cur_method = None
    for line in lines:
        if re.match(r"^paths:\s*$", line):
            in_paths = True
            continue
        if in_paths and re.match(r"^[A-Za-z]", line):
            in_paths = False
        if not in_paths:
            continue
        m = re.match(r"^  (/[^:]+):\s*$", line)
        if m:
            cur_path = m.group(1)
            cur_method = None
            continue
        m = re.match(r"^    (get|post|put|patch|delete):\s*$", line)
        if m and cur_path:
            cur_method = m.group(1).upper()
            ops.append({
                "method": cur_method,
                "path": cur_path,
                "op": "",
                "perm": "",
                "deprecated": False,
            })
            continue
        if cur_method and ops and ops[-1]["path"] == cur_path and ops[-1]["method"] == cur_method:
            m = re.match(r"^      operationId:\s*(\S+)\s*$", line)
            if m:
                ops[-1]["op"] = m.group(1)
            m = re.match(r"^      x-permission:\s*(\S+)\s*$", line)
            if m:
                ops[-1]["perm"] = m.group(1)
            if re.match(r"^      deprecated:\s*true\s*$", line):
                ops[-1]["deprecated"] = True
    return ops


def parse_routes():
    lines = read(SERVER / "route/app.php").splitlines()
    routes = []
    in_group = False
    for raw in lines:
        line = raw.strip()
        if line.startswith("Route::group('adminapi'"):
            in_group = True
            continue
        if in_group and line.startswith("})->middleware"):
            in_group = False
            continue
        m = re.match(r"Route::(get|post|put|patch|delete|rule)\('([^']+)'", line)
        if not m:
            continue
        method = m.group(1)
        if method == "rule":
            extra = re.search(r",\s*'(GET|POST|PUT|PATCH|DELETE)'\s*\)", line)
            method = extra.group(1) if extra else "RULE"
        path = ("adminapi/" if in_group else "") + m.group(2)
        routes.append(f"{method.upper()} /{path}")
    return routes


def norm(path: str) -> str:
    return re.sub(r"<(\w+)>", r"{\1}", path).rstrip("/")


def main() -> int:
    admin_yaml = REPO / "contracts/admin.yaml"
    openapi = REPO / "openapi.yaml"
    admin_ops = yaml_operations(admin_yaml)
    c_ops = yaml_operations(openapi)
    admin_ver = re.search(r"^  version:\s*(\S+)", read(admin_yaml), re.M)
    c_ver = re.search(r"^  version:\s*(\S+)", read(openapi), re.M)
    meta = readme_contract_meta()
    admin_meta = meta.get("admin", {})
    c_meta = meta.get("cend", {})

    print("== 1. 契约版本与规模 ==")
    check(bool(admin_meta) and bool(c_meta),
          "contracts/README.md 可解析管理端/C 端版本与计数", str(meta))
    check(admin_ver is not None and admin_ver.group(1) == admin_meta.get("version"),
          f"contracts/admin.yaml 版本与 README 一致（{admin_meta.get('version')}）",
          admin_ver.group(1) if admin_ver else "missing")
    check(c_ver is not None and c_ver.group(1) == c_meta.get("version"),
          f"openapi.yaml 版本与 README 一致（{c_meta.get('version')}）",
          c_ver.group(1) if c_ver else "missing")
    admin_paths = len({o["path"] for o in admin_ops})
    c_paths = len({o["path"] for o in c_ops})
    check(admin_paths == admin_meta.get("paths"),
          f"管理端 path 数与 README 一致（{admin_meta.get('paths')}）", str(admin_paths))
    check(len(admin_ops) == admin_meta.get("ops"),
          f"管理端 operation 数与 README 一致（{admin_meta.get('ops')}）", str(len(admin_ops)))
    check(c_paths == c_meta.get("paths"),
          f"C 端 path 数与 README 一致（{c_meta.get('paths')}）", str(c_paths))
    c_active = [o for o in c_ops if not o["deprecated"]]
    c_deprecated = [o for o in c_ops if o["deprecated"]]
    check(len(c_ops) == c_meta.get("ops")
          and len(c_active) == len(c_ops) - len(c_deprecated),
          f"C 端 operation 数与 README 一致（{c_meta.get('ops')} = {len(c_active)} 业务 + {len(c_deprecated)} deprecated 别名）",
          f"total={len(c_ops)} active={len(c_active)} deprecated={len(c_deprecated)}")
    check(any(o["op"] == "jsapiPrepayAlias" and o["path"] == "/orders/{order_id}/jsapi"
              for o in c_deprecated),
          f"openapi {c_meta.get('version')} 仅保留 jsapiPrepayAlias deprecated 别名")
    check(any(o["op"] == "queryOrder" and o["path"] == "/orders/{order_id}/query" and not o["deprecated"]
              for o in c_active),
          f"openapi {c_meta.get('version')} 有效 operation 包含 queryOrder（POST /orders/{{order_id}}/query）")

    print("\n== 2. 路由 ↔ 契约 ==")
    routes = parse_routes()
    route_set = {norm(r) for r in routes}
    try:
        audit_result = load_route_audit()
        KNOWN_GAPS.extend(audit_result.get("contract_only", []))
        audit_ok = True
    except Exception as exc:  # noqa: BLE001
        audit_result = None
        audit_ok = False
        audit_error = str(exc)
    check(audit_ok, "复用 contract_route_audit.py 生成契约↔路由分类",
          "" if audit_ok else f"加载/执行失败: {audit_error}")
    d026_d027_ops = [
        ("GET", "/article-categories", "articleCategoryList", "article.view"),
        ("POST", "/article-categories", "articleCategoryCreate", "article.edit"),
        ("PATCH", "/article-categories/{category_id}", "articleCategoryUpdate", "article.edit"),
        ("DELETE", "/article-categories/{category_id}", "articleCategoryDelete", "article.edit"),
        ("GET", "/article-tags", "articleTagList", "article.view"),
        ("POST", "/article-tags", "articleTagCreate", "article.edit"),
        ("PATCH", "/article-tags/{tag_id}", "articleTagUpdate", "article.edit"),
        ("GET", "/compliance/rules", "complianceRuleList", "compliance.view"),
        ("POST", "/compliance/rules", "complianceRuleCreate", "compliance.manage"),
        ("GET", "/compliance/rules/{rule_id}", "complianceRuleDetail", "compliance.view"),
        ("PATCH", "/compliance/rules/{rule_id}", "complianceRuleUpdate", "compliance.manage"),
        ("DELETE", "/compliance/rules/{rule_id}", "complianceRuleDelete", "compliance.manage"),
        ("POST", "/compliance/scans", "complianceScanCreate", "compliance.manage"),
        ("GET", "/compliance/scans", "complianceScanList", "compliance.view"),
        ("GET", "/compliance/scans/{scan_id}", "complianceScanDetail", "compliance.view"),
        ("POST", "/compliance/overrides", "complianceOverrideCreate", "compliance.override"),
        ("POST", "/compliance/rescans", "complianceRescanCreate", "compliance.manage"),
        ("GET", "/compliance/items", "complianceItemList", "compliance.view"),
    ]
    d026_d027_route_missing = [
        f"{m} /adminapi{p} ({oid})"
        for m, p, oid, _ in d026_d027_ops
        if norm(f"{m} /adminapi{p}") not in route_set
    ]
    d026_path_count = len({p for _, p, _, _ in d026_d027_ops})
    check(not d026_d027_route_missing,
          f"D-026/D-027 共 {d026_path_count} path / {len(d026_d027_ops)} op 均已在 server 路由注册",
          f"missing={d026_d027_route_missing}")
    admin_api_dir = ADMIN / "src" / "api"
    admin_api_src = "\n".join(
        read(p) for p in sorted(admin_api_dir.glob("*.ts"))
    ) if admin_api_dir.is_dir() else ""
    d026_d027_bases = sorted({"/" + p.strip("/").split("/{")[0] for _, p, _, _ in d026_d027_ops})
    admin_api_missing = [
        base for base in d026_d027_bases
        if f"'{base}" not in admin_api_src and f"`{base}" not in admin_api_src
    ]
    check(not admin_api_missing,
          f"D-026/D-027 共 {d026_path_count} path / {len(d026_d027_ops)} op 均已在 admin API 层定义",
          f"missing={admin_api_missing}")
    c_contract_set = {norm(f"{o['method']} /api{o['path']}") for o in c_ops}
    extra_c = [r for r in routes if r.startswith("/api/") and norm(r) not in c_contract_set]
    check("POST /api/orders/{order_id}/jsapi" not in route_set,
          "C 端无 jsapi 业务路由（POST /api/orders/{order_id}/jsapi 已移除）")
    check(not extra_c, "C 端无契约外业务路由", ",".join(extra_c))
    for needle in [
        "POST /api/auth/wechat-login", "GET /api/auth/me", "POST /api/auth/logout",
        "GET /api/membership-plans", "POST /api/orders", "GET /api/orders",
        "GET /api/orders/{order_id}", "GET /api/orders/{order_id}/status",
        "POST /api/orders/{order_id}/query", "POST /api/payments/jsapi/prepay",
        "GET /api/resources/{resource_id}/download-url",
        "GET /adminapi/reconcile-diffs", "GET /adminapi/reconcile-diffs/{diff_id}",
        "POST /adminapi/reconcile-diffs/{diff_id}/resolve",
    ]:
        check(norm(needle) in route_set, f"路由存在 {needle}")

    print("\n== KNOWN_GAPS（契约有、路由无；来自 contract_route_audit.py，不计 FAIL） ==")
    if not KNOWN_GAPS:
        print("（无）")
    for gap in KNOWN_GAPS:
        print(f"[KNOWN-GAP] [{gap['source']}] {gap['method']} {gap['path']}"
              f" ({gap['operation_id'] or '-'})")
    print(f"KNOWN_GAPS 合计: {len(KNOWN_GAPS)}")

    print("\n== 3. 权限码与种子 ==")
    admin_text = read(admin_yaml)
    block = admin_text.split("    PermissionCode:\n", 1)[1].split("\n    AuditAction:", 1)[0] if "    PermissionCode:\n" in admin_text else ""
    yaml_codes = re.findall(r"^\s*-\s*(\S+)\s*$", block, re.M)
    seed_text = read(SERVER / "app/support/AdminSeedData.php")
    seed_codes = re.findall(r"'perm_code' => '([^']+)'", seed_text)
    contract_biz_perms = sorted({o["perm"] for o in admin_ops
                                 if o["perm"] and o["perm"] not in ("public", "session")})
    check(bool(yaml_codes) and len(yaml_codes) == len(set(yaml_codes))
          and all(re.match(r"^[a-z_]+\.[a-z_]+$", code) for code in yaml_codes),
          "契约 PermissionCode 枚举非空、无重复且格式合法",
          f"yaml={len(yaml_codes)}")
    check(len(seed_codes) == len(yaml_codes),
          f"种子权限码 {len(seed_codes)} 个 = 契约 {len(yaml_codes)} 个",
          f"yaml={len(yaml_codes)} seed={len(seed_codes)}")
    check(set(seed_codes) == set(yaml_codes),
          "契约与种子权限码一致",
          f"missing_in_seed={sorted(set(yaml_codes) - set(seed_codes))} extra={sorted(set(seed_codes) - set(yaml_codes))}")
    perm_text = read(SERVER / "app/middleware/AdminPermission.php")
    mw_codes = sorted(set(re.findall(r"'([a-z_]+(?:\.[a-z_]+)+)'", perm_text.split("ROUTE_EXTRA_PERMISSIONS")[0])))
    check(contract_biz_perms == mw_codes, "AdminPermission 业务权限码与契约端点一致",
          f"contract={len(contract_biz_perms)} middleware={len(mw_codes)} diff={sorted(set(contract_biz_perms) ^ set(mw_codes))}")
    compliance_codes = {"compliance.view", "compliance.manage", "compliance.override"}
    check(compliance_codes <= set(yaml_codes)
          and compliance_codes <= set(seed_codes)
          and compliance_codes <= set(mw_codes),
          "compliance.view/manage/override 已入契约、种子权限与 AdminPermission 中间件",
          f"yaml={sorted(compliance_codes - set(yaml_codes))} "
          f"seed={sorted(compliance_codes - set(seed_codes))} "
          f"middleware={sorted(compliance_codes - set(mw_codes))}")
    check("membership_plan.manage" in perm_text and "setting.payment" in perm_text
          and "reconcile.manage" in perm_text and "refund.approve" in perm_text,
          "1B 权限码已映射到管理端中间件")

    print("\n== 4. 迁移静态核对 ==")
    mig_dir = SERVER / "database/migrations"
    mig_files = sorted(mig_dir.glob("*.sql"))
    mig_versions = []
    unparsed_migrations = []
    for p in mig_files:
        mm = re.match(r"^\d{8}_(\d{4})_", p.name)
        if mm:
            mig_versions.append(mm.group(1))
        else:
            unparsed_migrations.append(p.name)
    check(bool(mig_files) and not unparsed_migrations
          and len(mig_versions) == len(set(mig_versions))
          and mig_versions == sorted(mig_versions),
          f"迁移文件名版本唯一且按序（实际 {len(mig_files)} 个文件）",
          f"versions={mig_versions} unparsed={unparsed_migrations}")
    for f in mig_files:
        text = read(f)
        body = "\n".join(ln for ln in text.splitlines() if not ln.strip().startswith("--"))
        check("CREATE TABLE IF NOT EXISTS" in body or "ALTER TABLE" in body,
              f"{f.name} 使用幂等 DDL（CREATE TABLE IF NOT EXISTS/条件 ALTER）")
        forbidden_ddl = [
            kw for kw in ["DROP TABLE", "DROP COLUMN", "TRUNCATE"]
            if re.search(rf"\b{kw}\b", body, re.I)
        ]
        check(forbidden_ddl == [], f"{f.name} 无 DROP TABLE/DROP COLUMN/TRUNCATE 语句",
              str(forbidden_ddl))
        check("tenant_id" not in body, f"{f.name} 无 tenant_id")
        app_id_hits = re.findall(r"`app_id`", body)
        if f.name.endswith("0008_create_stage1b_tables.sql"):
            check(len(app_id_hits) == 1 and "payment_config" in body,
                  f"{f.name} 仅 payment_config.app_id（微信小程序 AppID，非多租户列）")
        else:
            check(len(app_id_hits) == 0, f"{f.name} 无 app_id 列")
        check("INSERT IGNORE INTO `schema_migrations`" in body and f.stem in body,
              f"{f.name} 登记 schema_migrations 版本自身")
    mig8 = read(mig_dir / "20261216_0008_create_stage1b_tables.sql")
    for uk in ["uk_payment_config_provider_scene", "uk_pay_reconcile_diff", "idx_refund_record_order_status"]:
        check(uk in mig8, f"迁移 0008 含 {uk}")
    core = read(mig_dir / "20261216_0003_create_core_12_tables.sql")
    for uk in ["uk_order_no", "uk_transaction_id", "uk_entitlement", "uk_resource_channel_platform"]:
        check(uk in core, f"核心迁移含唯一键 {uk}")

    print("\n== 5. 1B 关键静态实现 ==")
    login = read(SERVER / "app/service/WechatAuthService.php")
    jwt = read(SERVER / "app/service/JwtService.php")
    jwt_cfg = read(SERVER / "config/jwt.php")
    mini = read(SERVER / "app/service/WechatMiniService.php")
    check("jscode2session" in mini and "mock_mp_weixin_openid" in mini and "'mock'" in mini,
          "微信 code2Session + mock 降级标记")
    check("unionid" in login and "openid" in login and "user_auth" in login and "JwtService" in login,
          "微信登录 unionid 优先 / openid 分端 / 签发 JWT")
    check("2592000" in jwt_cfg or "2592000" in jwt, "JWT 默认 TTL 2592000s（30 天）")
    uctx = read(SERVER / "app/support/UserContext.php")
    check("401, 40101" in uctx and "401, 40102" in uctx and "Authorization" in uctx,
          "C 端鉴权 401/40101 与过期 401/40102")

    purchase = read(SERVER / "app/support/PurchaseGuidance.php")
    check("ios_mp_weixin" in purchase and "422, 42207" in purchase and "platform_not_supported_in_stage2" in purchase,
          "iOS 小程序隐藏购买入口 + 服务端 42207 兜底（阶段 2 端限制口径）")
    order = read(SERVER / "app/service/OrderService.php")
    check("biz_type" in order and "Idempotency-Key" in order and "409, 40902" in order and "generateOrderNo" in order,
          "创建订单 biz_type / 幂等键 / 已购拦截 / order_no 生成")
    check("PurchaseGuidance::assertPurchasable" in order, "创建订单服务端购买端兜底")
    pay = read(SERVER / "app/service/PaymentService.php")
    wx = read(SERVER / "app/payment/WechatPayClient.php")
    check("verifyNotifySignature" in pay and "decryptNotifyResource" in pay, "回调验签 + 解密入口")
    check("TIMESTAMP_TOLERANCE = 300" in wx and "openssl_verify" in wx and "TIMESTAMP\\n" in wx,
          "回调用 300s 时间窗 + openssl_verify 验签")
    check("AEAD_AES_256_GCM" in wx and "aes-256-gcm" in wx, "回调解密 AEAD_AES_256_GCM")
    check("existingByTxn" in pay and "duplicate" in pay and "INSERT IGNORE INTO `entitlement`" in pay,
          "回调幂等：transaction_id 唯一 + 权益 INSERT IGNORE")
    check("applyPaidTransaction" in pay and "status' => 'fulfilled'" in pay and "grantEntitlements" in pay,
          "履约事务：payment_record + order fulfilled + entitlement")
    check("queryByOutTradeNo" in pay and "syncOrderOnQuery" in pay and "out-trade-no" in wx,
          "主动查单按 out_trade_no + 补单履约")
    check("recordRejected" in pay and "422, 42206" in pay, "金额/币种不一致拒绝履约 42206 + 告警日志")
    check("str_contains($order['status'], 'created')" not in pay, "无占位判断")

    admin_order = read(SERVER / "app/service/AdminOrderService.php")
    check("refundApply" in admin_order and "refundComplete" in admin_order
          and "'refunded'" in admin_order and "'revoked'" in admin_order,
          "人工退款两阶段：refunding/refunded + 权益 revoked 保留记录")
    check("source_type', ['order', 'membership']" in admin_order.replace('"', "'") or
          "whereIn('source_type', ['order', 'membership'])" in admin_order,
          "退款撤销范围限定本订单 order/membership 权益")

    setting = read(SERVER / "app/service/SettingService.php")
    check("membership_unlocks_all" in setting and "version" in setting and "'setting.update'" in setting,
          "membership_unlocks_all 版本递增 + setting.update 审计")
    ent = read(SERVER / "app/service/EntitlementService.php")
    check(
        "getMembershipUnlocksAll" not in pay
        and "insertEntitlement($userId, 0, 'membership'" not in pay
        and "isForeignKeyError" not in pay
        and "VipPlanDuration" in pay
        and "INSERT IGNORE INTO `entitlement`" in pay
        and "SELECT ?, `resource_id`, 'membership'" in pay
        and "`status` = 'published' AND `access_mode` IN ('membership', 'both')" in pay,
        "MEMBER-03/P0-10：会员履约不写 resource_id=0、不按 unlocks_all 放宽，单条 INSERT IGNORE SELECT 发会员专区权益并按新周期计算",
    )
    check(
        "hasValidUnlocksAllMembershipOrder" not in ent
        and "getMembershipUnlocksAll" not in ent,
        "会员不解锁全部付费内容（移除全域通配判定，不再要求保留决策编号注释）",
    )
    ent_block = ent[ent.find("public function hasValidResourceEntitlement"):ent.find("private function optionalDate")]
    check(
        all(s in ent_block for s in [
            "public function hasValidResourceEntitlement(int $userId, int $resourceId): bool",
            "return $this->entitledResourceIds($userId, [$resourceId]) !== [];",
            "->whereIn('resource_id', $ids)",
            "return array_values(array_filter($ids, static fn (int $id): bool => isset($owned[$id])));",
        ]) and "`resource_id` = 0" not in ent_block,
        "entitledResourceIds 仅按显式逐资源有效权益判定，无 resource_id=0 通配",
    )

    pconf = read(SERVER / "app/service/PaymentConfigService.php")
    check("setting.payment" in read(SERVER / "app/middleware/AdminPermission.php"), "支付配置仅超管权限映射")
    check("secret_ref" in pconf and "api_v3_key_masked" in pconf and "private_key_masked" in pconf
          and "cert_masked" in pconf and "has_api_v3_key" in pconf,
          "支付配置返回 secret_ref + 掩码 + has_*")
    fmt = pconf.split("private function format")[1].split("private function parsePlatforms")[0]
    check(not re.search(r"'(api_v3_key|private_key_pem|cert_pem)'\s*=>", fmt),
          "支付配置 format 响应不回显明文密钥/证书字段")
    local_secret = read(SERVER / "app/payment/LocalSecretStore.php")
    factory = read(SERVER / "app/payment/SecretStoreFactory.php")
    pay_cfg = read(SERVER / "config/payment.php")
    env_example = read(SERVER / ".env.example")
    check(
        all(s in local_secret for s in [
            "private const CIPHER = 'aes-256-gcm';",
            "private const NONCE_LEN = 12;",
            "private const TAG_LEN = 16;",
            "SECRET_STORE_KEY",
            "strlen($raw) !== 32",
            "random_bytes(self::NONCE_LEN)",
            "openssl_encrypt(",
            "OPENSSL_RAW_DATA",
            "openssl_decrypt(",
            "$encoded = $nonce . $tag . $ciphertext;",
            "file_put_contents($tmp, $encoded, LOCK_EX)",
            "chmod($tmp, 0600)",
            "chmod($path, 0600)",
            "旧版文件",
            "substr($raw, 0, self::NONCE_LEN)",
            "substr($raw, self::NONCE_LEN, self::TAG_LEN)",
            "substr($raw, self::NONCE_LEN + self::TAG_LEN)",
        ])
        and "file_put_contents($tmp, $plain" not in local_secret
        and "file_put_contents($tmp, $json" not in local_secret,
        "SecretStore 满足 B-21 AES-256-GCM：32B key / 12B nonce / 16B tag / 密文文件 0600 / 旧明文 fail-closed",
    )
    check(
        all(s in factory for s in ["new LocalSecretStore($dir, $key)", "config('payment.secret_store_key'", "env('SECRET_STORE_KEY', '')"])
        and "secret_store_key" in pay_cfg and "SECRET_STORE_KEY" in pay_cfg,
        "SecretStoreFactory/config 读取 SECRET_STORE_KEY（32 字节）",
    )
    env_key_line = next((ln for ln in env_example.splitlines() if ln.startswith("SECRET_STORE_KEY=")), "")
    env_key_val = env_key_line.split("=", 1)[1].strip() if "=" in env_key_line else ""
    check(env_key_line != "" and len(env_key_val) == 32,
          ".env.example 提供 32 字节 SECRET_STORE_KEY 占位（非真实密钥）", f"len={len(env_key_val)}")
    note_env(False, "生产 Vault 驱动（P1B-27）", "SecretStoreFactory 当前仅 local 开发驱动，非 local 抛异常；生产上线前接 Vault")

    reconcile = read(SERVER / "app/service/ReconcileService.php")
    rec_admin = read(SERVER / "app/service/AdminReconcileService.php")
    rec_cmd = read(SERVER / "app/command/PayReconcile.php")
    check("INSERT IGNORE INTO `pay_reconcile_diff`" in reconcile
          and "parseBillCsv" in reconcile and "missing_local" in reconcile and "amount_mismatch" in reconcile,
          "每日对账：账单解析 + 四类差异 + INSERT IGNORE 幂等")
    check("pay:reconcile" in rec_cmd and "PayReconcile::class" in read(SERVER / "config/console.php"),
          "对账命令已注册 pay:reconcile")
    check("resolve" in rec_admin and "'reconcile.resolve'" in rec_admin and "'pending'" in rec_admin,
          "对账差异标记 resolved/ignored + 审计（仅 pending）")

    dl = read(SERVER / "app/service/DownloadService.php")
    check("hasValidResourceEntitlement" in dl and "422, 42201" in dl and "401, 40101" in dl,
          "付费下载：未登录 40101 / 无权益 42201 / 有权益签名下载")
    pub = read(SERVER / "app/service/PublicResourceService.php")
    check("storage_kind', '<>', 'link_only'" in pub, "mp-weixin 列表过滤 link_only")
    check("has_entitlement" in pub and "requires_entitlement" in pub and "purchase" in pub,
          "C 端列表/详情返回 requires_entitlement/has_entitlement/purchase")

    pay_ts = read(REPO / "ZWXC-Star/platform/pay.ts")
    check("purchase_entry_visible" in pay_ts and "wechat_jsapi" in pay_ts and "canPurchase" in pay_ts,
          "C 端 platform/pay.ts 消费 PurchaseGuidance（页面不写端判断）")
    env_ts = read(REPO / "ZWXC-Star/common/env.ts")
    env_line = re.search(r"const ENV[^\n]*", env_ts).group(0) if re.search(r"const ENV[^\n]*", env_ts) else "missing"
    note_env(False, "C 端编译期环境（开发期统一 dev 为项目约定，1B 真机/上线前切 prod）", env_line)
    manifest = read(REPO / "ZWXC-Star/manifest.json")
    appid_ok = bool(re.search(r'"mp-weixin"\s*:\s*\{[^}]*"appid"\s*:\s*"[^"]+"', manifest, re.S))
    note_env(appid_ok, "manifest.json mp-weixin appid（待用户提供正式 AppID）", "未配置" if not appid_ok else "已配置")

    # 限流：C 端登录/预支付/查单/状态 429/42901
    rate_svc = read(SERVER / "app/service/RateLimitService.php")
    rate_mw = read(SERVER / "app/middleware/ApiRateLimit.php")
    rate_cfg = read(SERVER / "config/rate_limit.php")
    cors = read(SERVER / "app/middleware/Cors.php")
    check(
        all(s in rate_cfg for s in [
            "RATE_LIMIT_ENABLED", "RATE_LIMIT_CACHE_STORE",
            "RATE_LIMIT_LOGIN_MAX", "RATE_LIMIT_LOGIN_WINDOW",
            "RATE_LIMIT_PREPAY_MAX", "RATE_LIMIT_PREPAY_WINDOW",
            "RATE_LIMIT_QUERY_MAX", "RATE_LIMIT_QUERY_WINDOW",
            "'wechat_login'", "'jsapi_prepay'", "'order_query'",
        ])
        and all(s in env_example for s in [
            "RATE_LIMIT_ENABLED=", "RATE_LIMIT_LOGIN_MAX=", "RATE_LIMIT_PREPAY_MAX=", "RATE_LIMIT_QUERY_MAX=",
        ]),
        "config/rate_limit.php 三作用域阈值/窗口 env 可配 + .env.example 占位",
    )
    check(
        all(s in rate_svc for s in [
            "class RateLimitService",
            "use think\\facade\\Cache;",
            "public function hit(string $scope, string $ip, int $userId): array",
            "'rate_limit:' . $scope . ':' . $digest",
            "hash('sha256', $normalizedIp . '|' . $userPart)",
            "$userPart = $userId > 0 ? 'user:' . $userId : 'guest';",
            "'X-RateLimit-Limit'", "'X-RateLimit-Remaining'", "'X-RateLimit-Reset'",
            "'allowed'", "'retry_after'",
        ]),
        "RateLimitService 按作用域+IP+用户计数并输出限流响应头",
    )
    check(
        all(s in rate_mw for s in [
            "class ApiRateLimit",
            "new RateLimitService()",
            "$limiter->hit($scope, (string) $request->ip(), $this->resolveUserId($request))",
            "$path === 'api/auth/wechat-login'",
            "return 'wechat_login';",
            "$path === 'api/payments/jsapi/prepay'",
            "return 'jsapi_prepay';",
            r"preg_match('#^api/orders/\d+/(query|status)$#', $path) === 1",
            "return 'order_query';",
            "$headers['Retry-After'] = (string) $result['retry_after'];",
            "ApiResponse::error(42901, '请求过于频繁', 429, null, $headers)",
            "$response->header($headers);",
        ]),
        "ApiRateLimit 中间件映射三作用域，超限 429/42901 + Retry-After/X-RateLimit-*",
    )
    route_text = read(SERVER / "route/app.php")
    login_idx = route_text.find("api/auth/wechat-login")
    check(login_idx >= 0 and "ApiRateLimit::class" in route_text[login_idx:login_idx + 180],
          "POST /api/auth/wechat-login 挂限流中间件")
    for path_needle in [
        "api/orders/<order_id>/query",
        "api/orders/<order_id>/status",
        "api/payments/jsapi/prepay",
    ]:
        idx = route_text.find(path_needle)
        block = route_text[idx:idx + 320] if idx >= 0 else ""
        check(idx >= 0 and "ApiRateLimit::class" in block and "ApiAuth::class" in block,
              f"{path_needle} 路由挂限流 + JWT 鉴权")
    check(all(h in cors for h in ["Retry-After", "X-RateLimit-Limit", "X-RateLimit-Remaining", "X-RateLimit-Reset"]),
          "CORS 暴露限流响应头")
    openapi_text = read(openapi)
    check("42901" in openapi_text and "429" in openapi_text and "TooManyRequests" in openapi_text,
          f"openapi {c_meta.get('version', '')} 定义 429/42901 与 TooManyRequests")

    # 下载记录：无下载日志/记录表（B-20 / P2-1 已知缺口）
    dl_log = "download_record" in "".join(read(p) for p in mig_dir.glob("*.sql")) or \
             any("download_record" in read(p) for p in (SERVER / "app").rglob("*.php"))
    check_open_p2(dl_log, "下载记录保留实现（B-20 / P2-1）", "未发现下载记录表/写入逻辑")

    # 导入积压告警（B-33 / P2-2 已知缺口）
    backlog = any(k in read(p) for p in (SERVER / "app").rglob("*.php") for k in ("积压", "backlog", "alert("))
    check_open_p2(backlog, "导入积压可观测与 >500 告警实现（B-33 / P2-2）", "未发现导入队列积压告警代码")

    print(f"\n阶段 1B 静态验收核对: {PASSED} passed, {FAILED} failed, {OPEN_P2} open-p2, "
          f"{ENV_BOUNDARY} env-boundary, {len(KNOWN_GAPS)} known-gaps")
    return 0 if FAILED == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
