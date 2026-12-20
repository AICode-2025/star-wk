#!/usr/bin/env python3
"""阶段 1B · P1 后端修复静态核对（无需 PHP/MySQL）。

覆盖：
  P1-1 查单路由 POST /api/orders/{order_id}/query 与契约 1.3.1 对齐（保留 GET status；jsapi 业务路由按 P1B-29 移除，契约仅保留 deprecated 别名）
  P1-3 LocalSecretStore AES-256-GCM（env SECRET_STORE_KEY 32 字节、nonce+tag+ciphertext、0600、旧明文文件拒绝）
  P1-4 EntitlementService 已履约 vip 订单通配判定（unlocks_all + 未过期）且不依赖 resource_id=0 外键
  P1-5 登录/预支付/查单（含状态）按 IP+用户限流 429/42901 与限流响应头、env 可配
用法：python3 server/tests/p1b_p1fix/run_static_checks.py
"""
from pathlib import Path
import importlib.util
import re
import sys

SERVER = Path(__file__).resolve().parents[2]
REPO = SERVER.parent
PASSED = 0
FAILED = 0
KNOWN_GAPS = []


def load_route_audit():
    """复用主干 contract_route_audit.py 的契约↔路由分类结果（不在本脚本维护白名单）。"""
    path = SERVER / "tests" / "contract_route_audit.py"
    spec = importlib.util.spec_from_file_location("contract_route_audit", path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod.audit(REPO, REPO / "contracts/admin.yaml", REPO / "openapi.yaml", SERVER / "route/app.php")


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
    "app/api/controller/Order.php",
    "app/service/OrderService.php",
    "app/service/PaymentService.php",
    "app/service/EntitlementService.php",
    "app/service/RateLimitService.php",
    "app/middleware/ApiRateLimit.php",
    "config/rate_limit.php",
    "config/payment.php",
    "app/payment/LocalSecretStore.php",
    "app/payment/SecretStoreFactory.php",
    "tests/p1b_p1fix/secret_store_unit.php",
    "tests/p1b_p1fix/rate_limit_unit.php",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

route = read("route/app.php")
order_ctrl = read("app/api/controller/Order.php")
order_svc = read("app/service/OrderService.php")
pay_svc = read("app/service/PaymentService.php")
ent_svc = read("app/service/EntitlementService.php")
rate_svc = read("app/service/RateLimitService.php")
rate_mw = read("app/middleware/ApiRateLimit.php")
rate_cfg = read("config/rate_limit.php")
pay_cfg = read("config/payment.php")
secret = read("app/payment/LocalSecretStore.php")
factory = read("app/payment/SecretStoreFactory.php")
cors = read("app/middleware/Cors.php")
env_example = read(".env.example")
openapi = (REPO / "openapi.yaml").read_text(encoding="utf-8") if (REPO / "openapi.yaml").is_file() else ""
readme_text = (REPO / "contracts/README.md").read_text(encoding="utf-8") if (REPO / "contracts/README.md").is_file() else ""
c_contract_version = ""
c_contract_ops = None
for _line in readme_text.splitlines():
    if _line.startswith("| `../openapi.yaml`"):
        _vm = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", _line)
        _cm = re.search(r"(\d+) path / (\d+) (?:ops|operations?)", _line)
        c_contract_version = _vm.group(1) if _vm else ""
        c_contract_ops = int(_cm.group(2)) if _cm else None
        break

# ---------- P1-1 查单路由/控制器/服务/契约对齐 ----------
check(
    "Route::post('api/orders/<order_id>/query', '\\app\\api\\controller\\Order@query')" in route,
    "注册契约查单路由 POST /api/orders/{order_id}/query",
)
query_route_block = route[route.find("api/orders/<order_id>/query") - 1: route.find("api/orders/<order_id>/query") + 260]
check(
    "pattern(['order_id' => '\\d+'])" in query_route_block
    and "ApiRateLimit::class" in query_route_block
    and "ApiAuth::class" in query_route_block,
    "查单路由限定数字 order_id，挂限流 + JWT 鉴权",
)
check(
    "Route::get('api/orders/<order_id>/status'" in route,
    "保留 GET /api/orders/{order_id}/status",
)
check(
    "api/orders/<order_id>/jsapi" not in route,
    "移除 jsapi 业务路由 POST /api/orders/{order_id}/jsapi（P1B-29：契约为 deprecated 别名）",
)
check(
    "Route::post('api/payments/jsapi/prepay'" in route,
    "保留契约预支付路由 POST /api/payments/jsapi/prepay",
)
check(
    has_all(order_ctrl, [
        "public function query(Request $request): Response",
        "queryForUser(",
        "(int) $context['user_id']",
        "OrderService::WECHAT_QUERY_SCENES",
    ]),
    "Order::query 控制器调用 OrderService::queryForUser",
)
check(
    has_all(order_svc, [
        "public const TRADE_STATE_ENUM = [",
        "'SUCCESS'", "'REFUND'", "'NOTPAY'", "'CLOSED'", "'REVOKED'", "'USERPAYING'", "'PAYERROR'",
        "public function queryForUser(",
        "int $userId,",
        "int $orderId,",
        "$this->findOwnedOrFail($userId, $orderId);",
        "(new PaymentService())->syncOrderOnQuery($orderId, $provider, $scene)",
        "'order'                => $this->formatDetail($row)",
        "'provider_trade_state' => $tradeState",
        "'synced_at'            => date('c')",
    ]),
    "queryForUser 先校验归属，复用 syncOrderOnQuery，响应含 order/provider_trade_state/entitlement_granted/synced_at",
)
query_fn = order_svc[order_svc.find("public function queryForUser"):order_svc.find("private function findOwnedOrFail")]
check(
    query_fn.find("$this->findOwnedOrFail($userId, $orderId);") < query_fn.find("(new PaymentService())->syncOrderOnQuery($orderId, $provider, $scene)")
    and "->where('user_id', $userId)" in order_svc[order_svc.find("private function findOwnedOrFail"):],
    "查单先做本人订单校验（越权/不存在 404/40401）再触发上游查单",
)
check(
    "function queryForUser" in order_svc
    and "transaction_id" not in order_svc[order_svc.find("public function queryForUser"):order_svc.find("private function findOwnedOrFail")],
    "查单响应不泄露支付交易号等敏感字段",
)
check(
    "/orders/{order_id}/query:" in openapi and "operationId: queryOrder" in openapi,
    f"openapi {c_contract_version or '缺失'} 契约存在 POST /orders/{{order_id}}/query（只读核对）",
)

# 路由↔契约（C 端契约 operation 数从 contracts/README.md 动态读取；业务路由全部命中且无契约外 /api 业务路由）
c_ops = []
in_paths = False
cur_path = None
cur_op = None
for line in openapi.splitlines():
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
        cur_op = None
        continue
    m = re.match(r"^    (get|post|put|patch|delete):\s*$", line)
    if m and cur_path:
        cur_op = {
            "op": f"{m.group(1).upper()} /api{cur_path}",
            "operationId": "",
            "deprecated": False,
        }
        c_ops.append(cur_op)
        continue
    if cur_op is not None:
        m = re.match(r"^      operationId:\s*(\S+)\s*$", line)
        if m:
            cur_op["operationId"] = m.group(1)
        if re.match(r"^      deprecated:\s*true\s*$", line):
            cur_op["deprecated"] = True

route_list = []
in_admin_group = False
for raw in route.splitlines():
    line = raw.strip()
    if line.startswith("Route::group('adminapi'"):
        in_admin_group = True
        continue
    if in_admin_group and line.startswith("})->middleware"):
        in_admin_group = False
        continue
    m = re.match(r"Route::(get|post|put|patch|delete|rule)\('([^']+)'", line)
    if not m:
        continue
    method = m.group(1)
    if method == "rule":
        extra = re.search(r",\s*'(GET|POST|PUT|PATCH|DELETE)'\s*\)", line)
        method = extra.group(1) if extra else "RULE"
    path = ("adminapi/" if in_admin_group else "") + m.group(2)
    route_list.append(f"{method.upper()} /{path}")


def norm(p: str) -> str:
    return re.sub(r"<(\w+)>", r"{\1}", p).rstrip("/")


route_set = {norm(r) for r in route_list}
c_active_ops = [o for o in c_ops if not o["deprecated"]]
c_deprecated_ops = [o for o in c_ops if o["deprecated"]]
c_contract_set = {norm(o["op"]) for o in c_ops}
baseline_dev_routes = {"GET /api/ping", "POST /api/demo/validate", "GET /api/demo/boom"}
extra_c = [
    r for r in route_set
    if r.startswith(("GET /api/", "POST /api/", "PUT /api/", "PATCH /api/", "DELETE /api/"))
    and norm(r) not in c_contract_set
    and r not in baseline_dev_routes
]
try:
    audit_result = load_route_audit()
    KNOWN_GAPS.extend(audit_result.get("contract_only", []))
    audit_ok = True
except Exception as exc:  # noqa: BLE001
    audit_ok = False
    audit_error = str(exc)
check(audit_ok, "复用 contract_route_audit.py 生成契约↔路由分类",
      "" if audit_ok else f"加载/执行失败: {audit_error}")
check(not extra_c, "C 端无契约外业务路由", f"extra={extra_c}")
check(
    c_contract_ops is not None and len(c_ops) == c_contract_ops
    and len(c_active_ops) + len(c_deprecated_ops) == len(c_ops),
    f"C 端契约 operation 数与 README 一致（总 {c_contract_ops} = {len(c_active_ops)} 业务 + {len(c_deprecated_ops)} deprecated 别名）",
    f"total={len(c_ops)}, active={len(c_active_ops)}, deprecated={len(c_deprecated_ops)}",
)
check(
    any(o["op"] == "POST /api/orders/{order_id}/jsapi"
        and o["operationId"] == "jsapiPrepayAlias"
        and o["deprecated"]
        for o in c_deprecated_ops),
    "契约保留 deprecated 别名 POST /api/orders/{order_id}/jsapi（jsapiPrepayAlias）",
)

print("\n== KNOWN_GAPS（契约有、路由无；来自 contract_route_audit.py，不计 FAIL） ==")
if not KNOWN_GAPS:
    print("（无）")
for gap in KNOWN_GAPS:
    print(f"[KNOWN-GAP] [{gap['source']}] {gap['method']} {gap['path']}"
          f" ({gap['operation_id'] or '-'})")
print(f"KNOWN_GAPS 合计: {len(KNOWN_GAPS)}")

# ---------- P1-5 限流 ----------
check(
    has_all(rate_cfg, [
        "RATE_LIMIT_ENABLED", "RATE_LIMIT_CACHE_STORE",
        "RATE_LIMIT_LOGIN_MAX", "RATE_LIMIT_LOGIN_WINDOW",
        "RATE_LIMIT_PREPAY_MAX", "RATE_LIMIT_PREPAY_WINDOW",
        "RATE_LIMIT_QUERY_MAX", "RATE_LIMIT_QUERY_WINDOW",
        "'wechat_login'", "'jsapi_prepay'", "'order_query'",
    ]),
    "config/rate_limit.php 三作用域阈值/窗口均 env 可配",
)
check(
    has_all(env_example, [
        "RATE_LIMIT_ENABLED=", "RATE_LIMIT_CACHE_STORE=",
        "RATE_LIMIT_LOGIN_MAX=", "RATE_LIMIT_LOGIN_WINDOW=",
        "RATE_LIMIT_PREPAY_MAX=", "RATE_LIMIT_PREPAY_WINDOW=",
        "RATE_LIMIT_QUERY_MAX=", "RATE_LIMIT_QUERY_WINDOW=",
    ]),
    ".env.example 提供限流配置占位",
)
check(
    has_all(rate_svc, [
        "class RateLimitService",
        "use think\\facade\\Cache;",
        "public function hit(string $scope, string $ip, int $userId): array",
        "'rate_limit:' . $scope . ':' . $digest",
        "hash('sha256', $normalizedIp . '|' . $userPart)",
        "$userPart = $userId > 0 ? 'user:' . $userId : 'guest';",
        "'X-RateLimit-Limit'", "'X-RateLimit-Remaining'", "'X-RateLimit-Reset'",
        "'allowed'", "'retry_after'",
    ]),
    "RateLimitService 按 作用域+IP+用户 缓存计数并输出限流指标",
)
check(
    has_all(rate_mw, [
        "class ApiRateLimit",
        "new RateLimitService()",
        "$limiter->hit($scope, (string) $request->ip(), $this->resolveUserId($request))",
        "$path === 'api/auth/wechat-login'",
        "return 'wechat_login';",
        "$path === 'api/payments/jsapi/prepay'",
        "return 'jsapi_prepay';",
        "preg_match('#^api/orders/\\d+/(query|status)$#', $path) === 1",
        "return 'order_query';",
        "$headers['Retry-After'] = (string) $result['retry_after'];",
        "ApiResponse::error(42901, '请求过于频繁', 429, null, $headers)",
        "$response->header($headers);",
        "UserContext::optional($request)",
    ]),
    "ApiRateLimit 中间件映射三作用域，超限返回 429/42901 + Retry-After/X-RateLimit-*",
)
login_idx = route.find("api/auth/wechat-login")
check(
    "ApiRateLimit::class" in route[login_idx:login_idx + 160],
    "wechat-login 路由挂限流中间件",
)
for path_needle in ["api/orders/<order_id>/status", "api/orders/<order_id>/query", "api/payments/jsapi/prepay"]:
    idx = route.find(path_needle)
    block = route[idx:idx + 300]
    check(
        idx >= 0 and "ApiRateLimit::class" in block and "ApiAuth::class" in block,
        f"{path_needle} 路由挂限流 + JWT 鉴权",
    )
check(
    "Retry-After" in cors and "X-RateLimit-Limit" in cors and "X-RateLimit-Remaining" in cors and "X-RateLimit-Reset" in cors,
    "CORS 暴露限流响应头（Retry-After/X-RateLimit-*）",
)
check(
    "42901" in openapi and "429" in openapi and "TooManyRequests" in openapi,
    "契约 429/42901 错误码与响应定义存在",
)

# ---------- P1-3 密钥 AES-256-GCM ----------
check(
    has_all(secret, [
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
    ]),
    "LocalSecretStore 使用 AES-256-GCM（32 字节 key、12B nonce、16B tag），文件只存 nonce+tag+ciphertext 且 0600",
)
check(
    "json_encode" in secret and "file_put_contents($tmp, $encoded" in secret
    and "file_put_contents($tmp, $plain" not in secret
    and "file_put_contents($tmp, $json" not in secret,
    "LocalSecretStore 无明文 JSON 落盘（仅密文写入临时文件后原子 rename）",
)
check(
    has_all(secret, [
        "密钥存储为未加密旧版文件",
        "密钥存储解密失败（SECRET_STORE_KEY 不匹配或文件损坏）",
        "密钥存储内容损坏",
        "throw new \\RuntimeException",
    ]),
    "旧版明文文件/错误 key/损坏文件均有明确失败口径（fail-closed）",
)
check(
    has_all(factory, ["new LocalSecretStore($dir, $key)", "config('payment.secret_store_key'", "env('SECRET_STORE_KEY', '')"]),
    "SecretStoreFactory 读取 SECRET_STORE_KEY 并传入 LocalSecretStore",
)
check(
    "secret_store_key" in pay_cfg and "SECRET_STORE_KEY" in pay_cfg,
    "config/payment.php 暴露 secret_store_key（env SECRET_STORE_KEY）",
)
env_key_line = next((ln for ln in env_example.splitlines() if ln.startswith("SECRET_STORE_KEY=")), "")
env_key_val = env_key_line.split("=", 1)[1].strip() if "=" in env_key_line else ""
check(
    env_key_line != "" and len(env_key_val) == 32,
    ".env.example 提供 32 字节 SECRET_STORE_KEY 占位（非真实密钥）",
    f"len={len(env_key_val)}",
)

# ---------- MEMBER-03：会员不解锁全部付费内容（移除全域通配） ----------
check(
    "hasValidUnlocksAllMembershipOrder" not in ent_svc
    and "planUnlocksAll" not in ent_svc
    and "getMembershipUnlocksAll" not in ent_svc,
    "EntitlementService 移除会员全域通配/已履约订单现算（不再要求保留决策编号注释）",
)
ent_block = ent_svc[ent_svc.find("public function hasValidResourceEntitlement"):ent_svc.find("private function optionalDate")]
check(
    has_all(ent_block, [
        "public function hasValidResourceEntitlement(int $userId, int $resourceId): bool",
        "return $this->entitledResourceIds($userId, [$resourceId]) !== [];",
        "->whereIn('resource_id', $ids)",
        "return array_values(array_filter($ids, static fn (int $id): bool => isset($owned[$id])));",
    ]) and "`resource_id` = 0" not in ent_block,
    "entitledResourceIds 仅按显式逐资源有效权益判定，无 resource_id=0 通配",
)
check(
    "insertEntitlement($userId, 0, 'membership'" not in pay_svc,
    "PaymentService 不写 resource_id=0",
)
check(
    "isForeignKeyError" not in pay_svc and "resource_id=0 blocked" not in pay_svc,
    "PaymentService 无外键冲突降级分支",
)
grant_block = pay_svc[pay_svc.find("private function grantEntitlements"):pay_svc.find("private function insertEntitlement")]
check(
    has_all(grant_block, [
        "VipPlanDuration",
        "INSERT IGNORE INTO `entitlement`",
        "SELECT ?, `resource_id`, 'membership'",
        "`status` = 'published' AND `access_mode` IN ('membership', 'both')",
    ]) and "getMembershipUnlocksAll" not in grant_block,
    "会员履约单条 INSERT IGNORE SELECT 仅发 membership/both 会员专区权益，周期按 P0-10 计算，不按 unlocks_all 放宽",
)

print(f"\np1b_p1fix 静态核对: {PASSED} passed, {FAILED} failed, {len(KNOWN_GAPS)} known-gaps")
sys.exit(0 if FAILED == 0 else 1)
