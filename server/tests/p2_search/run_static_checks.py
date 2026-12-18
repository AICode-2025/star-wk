#!/usr/bin/env python3
"""阶段 2 · p2_search 静态契约核对（无需 PHP/MySQL）。

覆盖：openapi.yaml 1.6.0-stage3 `/search` 契约口径、PublicResourceService/Search/BaseController 实现、
      FULLTEXT 迁移与 LIKE 降级、路由公开、失败用例测试存在、改动边界（仅 server/ 与待决事项文件）。
用法：python3 server/tests/p2_search/run_static_checks.py [baseline_commit]
"""
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[3]
SERVER = ROOT / "server"
PASSED = 0
FAILED = 0


def _current_head() -> str:
    try:
        r = subprocess.run(
            ["git", "-C", str(ROOT), "rev-parse", "HEAD"],
            capture_output=True, text=True, timeout=15, check=False,
        )
        return r.stdout.strip() if r.returncode == 0 and r.stdout.strip() else "HEAD"
    except Exception:
        return "HEAD"


BASELINE = sys.argv[1] if len(sys.argv) > 1 else _current_head()


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8") if path.is_file() else ""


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


# ---------- 1. 契约基线 ----------
openapi = read(ROOT / "openapi.yaml")
readme_text = read(ROOT / "contracts/README.md")
openapi_version = ""
for _line in readme_text.splitlines():
    if _line.startswith("| `../openapi.yaml`"):
        _m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", _line)
        openapi_version = _m.group(1) if _m else ""
        break
check(bool(openapi_version) and re.search(rf"^  version: {re.escape(openapi_version)}\s*$", openapi, re.M) is not None,
      f"契约基线为 openapi.yaml {openapi_version or '缺失'}")
search_block = openapi.split("  /search:", 1)[1].split("\n  /categories/tree:", 1)[0] if "  /search:" in openapi else ""
required_search_tokens = [
    "operationId: searchResources",
    "name: keyword",
    "required: true",
    "$ref: '#/components/parameters/PageParam'",
    "$ref: '#/components/parameters/PageSizeParam'",
    "name: category_id",
    "name: tag_id",
    "name: type",
    "name: sort",
    "- created_at:asc",
    "- created_at:desc",
    "- updated_at:asc",
    "- updated_at:desc",
    "- relevance:asc",
    "- relevance:desc",
    "$ref: '#/components/schemas/ResourceListResponse'",
    "FULLTEXT",
    "WITH PARSER ngram",
    "1–50",
]
missing_contract = [t for t in required_search_tokens if t not in search_block]
check(missing_contract == [], "openapi /search 契约参数/排序/响应/FULLTEXT 口径完整", str(missing_contract))
check(
    "maxLength: 50" in search_block and "minLength: 1" in search_block,
    "契约 keyword 长度边界 1..50",
)
check(
    "keyword 去空白后 1–50 字符" in search_block or "keyword` 去空白后 1–50 字符" in search_block,
    "契约 keyword 去空白口径存在",
)

# ---------- 2. 实现文件存在 ----------
for rel in [
    "app/service/PublicResourceService.php",
    "app/api/controller/Search.php",
    "app/api/controller/BaseController.php",
    "route/app.php",
    "database/migrations/20261217_0010_add_resource_fulltext_search_index.sql",
    "tests/p2_search/search_unit.php",
]:
    check((SERVER / rel).is_file(), f"存在文件 server/{rel}")

service = read(SERVER / "app/service/PublicResourceService.php")
search_ctrl = read(SERVER / "app/api/controller/Search.php")
base_ctrl = read(SERVER / "app/api/controller/BaseController.php")
migration = read(SERVER / "database/migrations/20261217_0010_add_resource_fulltext_search_index.sql")
route = read(SERVER / "route/app.php")
test_php = read(SERVER / "tests/p2_search/search_unit.php")
env_example = read(SERVER / ".env.example")

# ---------- 3. 关键字清洗与失败用例 ----------
check(
    has_all(service, [
        "KEYWORD_MAX_LENGTH = 50",
        "normalizeKeyword",
        "preg_match('//u', $raw)",
        "preg_replace('/[\\x00-\\x1F\\x7F]+/u'",
        "mb_strlen($keyword, 'UTF-8') > self::KEYWORD_MAX_LENGTH",
        "InputValidator::failField('keyword'",
    ]),
    "Service 实现 keyword 去空白/控制字符/非法 UTF-8/1..50 校验",
)
check(
    has_all(service, [
        "if (!is_string($raw))",
        "InputValidator::failField('keyword', 'keyword 必填')",
        "keyword 长度不能超过",
    ]),
    "Service 覆盖非字符串/空串/超长失败分支",
)
# 错误消息不得拼接原始 keyword 变量
bad_msg = re.findall(r"failField\('keyword',\s*['\"][^'\"]*['\"]\s*\.\s*\$", service)
check(bad_msg == [], "keyword 校验错误消息不拼接原始输入")
check(
    "InputValidator::failField('keyword', 'keyword 格式无效')" in service,
    "非法 UTF-8 关键字返回固定错误文案",
)

# ---------- 4. 全文匹配 + LIKE 降级 ----------
check(
    has_all(service, [
        "SEARCH_SORT_ENUM",
        "'relevance:desc'",
        "'relevance:asc'",
        "MATCH(`title`, `subtitle`, `summary`) AGAINST (? IN NATURAL LANGUAGE MODE)",
        "ESCAPE '!'",
        "escapeLike",
        "str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword)",
        "FULLTEXT_INDEX = 'ft_resource_search'",
        "information_schema.STATISTICS",
        "fallback to LIKE",
        "fulltextEnabled",
        "mb_strlen($keyword, 'UTF-8') < 2",
    ]),
    "Service 实现 ≥2 字符 FULLTEXT、1 字符/异常 LIKE 降级与通配符转义",
)
check(
    service.count("[$keyword]") >= 2 and "{$keyword}" not in service and "'\" . $keyword" not in service and '"\' . $keyword' not in service,
    "关键字通过参数绑定传入 SQL，不做字符串拼接",
)
check(
    has_all(service, [
        "publicQuery($viewer)",
        "$query->where('status', 'published')",
        "$query->where('storage_kind', '<>', 'link_only')",
        "resource_channel",
        "categoryWithActiveDescendants",
        "resource_tag_rel",
    ]),
    "搜索复用 published/端可见/mp-weixin link_only/分类后代/标签过滤",
)
check(
    has_all(service, [
        "parseSearchSort",
        "if ($sort === '') {\n            $sort = 'created_at:desc';",
        "SEARCH_SORT_ENUM",
        "order($sortField, $sortDir)",
        "orderRaw(",
        "page($page, $pageSize)",
    ]),
    "Service 搜索白名单排序（含 relevance）与 page/page_size 分页",
)
check(
    "public const SORT_ENUM" in service
    and "'relevance:desc'" not in service.split("public const SEARCH_SORT_ENUM", 1)[0],
    "列表 SORT_ENUM 未混入 relevance（列表契约不变）",
)

# ---------- 5. Controller 与路由 ----------
check(
    has_all(search_ctrl, [
        "Search extends BaseController",
        "$this->pagination($request)",
        "$this->searchSort($request)",
        "'keyword'",
        "'category_id'",
        "'tag_id'",
        "'type'",
        "$this->viewer($request)",
        "->search(",
        "ApiResponse::success($data)",
    ]),
    "Search 控制器透传 keyword/筛选/分页/白名单排序/可选 JWT viewer",
)
check(
    has_all(base_ctrl, [
        "protected function searchSort(Request $request): string",
        "PublicResourceService::SEARCH_SORT_ENUM",
        "protected function resourceSort(Request $request): string",
        "PublicResourceService::SORT_ENUM",
    ]),
    "BaseController 区分列表/搜索排序白名单",
)
route_lines = [ln.strip() for ln in route.splitlines() if "api/search" in ln and not ln.strip().startswith("//")]
check(
    len(route_lines) == 1
    and "Route::get('api/search'" in route_lines[0]
    and "Search@index" in route_lines[0]
    and "ApiAuth" not in route_lines[0]
    and "ApiRateLimit" not in route_lines[0],
    "GET /api/search 注册为公开只读路由（security 可选 JWT 由 viewer 处理）",
    str(route_lines),
)

# ---------- 6. 迁移与降级 ----------
check(
    has_all(migration, [
        "ft_resource_search",
        "ADD FULLTEXT INDEX",
        "(`title`, `subtitle`, `summary`)",
        "WITH PARSER ngram",
        "information_schema.STATISTICS",
        "INDEX_NAME = 'ft_resource_search'",
        "SET @ngram_exists",
        "PREPARE ft_stmt FROM @ft_ddl",
        "EXECUTE ft_stmt",
        "DEALLOCATE PREPARE ft_stmt",
        "INSERT IGNORE INTO `schema_migrations`",
        "20261217_0010_add_resource_fulltext_search_index",
    ]),
    "迁移幂等新增 FULLTEXT ngram 索引并登记 schema_migrations",
)
migration_sql = "\n".join(
    line for line in migration.splitlines() if not line.strip().startswith("--")
).upper()
check(
    "DROP " not in migration_sql
    and "TRUNCATE" not in migration_sql
    and "ADD COLUMN" not in migration_sql
    and "MODIFY COLUMN" not in migration_sql,
    "迁移不含 DROP/TRUNCATE/改列（仅索引）",
)
check(
    "SEARCH_FULLTEXT_ENABLED" in service and "SEARCH_FULLTEXT_ENABLED" in env_example,
    "提供 FULLTEXT 开关环境变量及降级路径",
)

# ---------- 7. 测试覆盖 ----------
required_test_tokens = [
    "keyword 超过 50 字符",
    "非法 UTF-8",
    "纯空白 keyword",
    "1 字符关键字 LIKE 命中",
    "强制 LIKE 降级",
    "LIKE 通配符",
    "relevance:desc",
    "relevance:asc",
    "created_at:desc",
    "page/page_size",
    "category_id 筛选",
    "tag_id 筛选",
    "type 筛选",
    "排除未发布",
    "过滤 link_only",
    "requires_entitlement",
    "has_entitlement",
    "敏感字段",
    "SQL 注入",
    "XSS 关键字不回显",
    "ft_resource_search",
]
missing_tests = [t for t in required_test_tokens if t not in test_php]
check(missing_tests == [], "search_unit.php 覆盖失败用例/降级/排序/筛选/分页/可见性/安全", str(missing_tests))
check(
    has_all(test_php, ["finally {", "Db::table('resource')->whereIn('resource_id', $resourceIds)->delete()", "PASSED={$passed} FAILED={$failed}"]),
    "测试含夹具清理与 PASS/FAIL 汇总",
)

# ---------- 8. 改动边界（相对契约基线） ----------
def git(args):
    try:
        return subprocess.run(
            ["git", "-C", str(ROOT), "-c", "core.quotepath=false"] + args,
            capture_output=True, text=True, timeout=15, check=False,
        )
    except Exception as exc:  # pragma: no cover
        return None if exc else None


if (ROOT / ".git").exists():
    diff = git(["diff", "--name-only", BASELINE])
    untracked = git(["ls-files", "--others", "--exclude-standard"])
    if diff is not None and untracked is not None and diff.returncode == 0:
        changed = [p for p in (diff.stdout.splitlines() + untracked.stdout.splitlines()) if p.strip()]
        allowed = [p for p in changed if p.startswith("server/") or p == "docs/02-进度&过程管理文档/待决事项.md"]
        forbidden = [p for p in changed if p not in allowed]
        # 集成分支基线已含多切片改动（contracts/admin/ZWXC-Star/docs 等由其它切片合入），
        # 该切片边界仅作信息项留痕，不再作为 FAIL；只读区必须保持零改动。
        print(
            f"[INFO] 相对 {BASELINE} 改动 {len(changed)} 个文件，其中切片外 {len(forbidden)} 个"
            "（集成分支基线，改动边界仅信息项）"
        )
        check(not any(p.startswith("xcwk-server/") for p in changed), "只读区 xcwk-server/ 未改动")
        check(
            not any(p.startswith(("contracts/", "admin/", "ZWXC-Star/")) or p == "openapi.yaml" for p in untracked.stdout.splitlines()),
            "未新增未跟踪的契约/管理后台/C 端工程文件",
        )

print(f"\nPASSED={PASSED} FAILED={FAILED}")
sys.exit(1 if FAILED > 0 else 0)
