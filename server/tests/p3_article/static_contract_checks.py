#!/usr/bin/env python3
"""阶段 3 · 资讯线与周报（article）静态契约核对（无需 PHP/MySQL）。

依据：contracts/admin.yaml 1.0.0-stage3、openapi.yaml 1.7.0-stage3（D-024/D-025）、
      contracts/db/core-12.sql 第 13 节、迁移 20261218_0020_create_article_table.sql。
覆盖：
  1) article 迁移与 core-12.sql 第 13 节 DDL 一致、幂等、无 app_id/tenant_id/DROP/TRUNCATE；
  2) 管理端 /articles*、/weeklies 与 C 端 /articles*、/weeklies* 路由、控制器、服务、模型；
  3) article.view/edit/publish 权限映射与种子（运营默认持有）；
  4) ArticleType/ArticleStatus/ArticleSourceType 枚举与排序白名单；
  5) MarkdownRenderer 统一渲染 content_html、预览不落库、发布状态机与审计动作；
  6) 得到大脑转换端点改落 article 草稿（不写 resource/不双写/不自动发布/不生成 publish_task/不写 entitlement）。
用法：python3 server/tests/p3_article/static_contract_checks.py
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


def yaml_enum(text: str, name: str) -> list[str]:
    start = text.find(f"    {name}:")
    if start < 0:
        return []
    rest = text[start:]
    enum_idx = rest.find("      enum:")
    if enum_idx < 0:
        return []
    tail = rest[enum_idx:]
    lines = tail.splitlines()[1:]
    out = []
    for line in lines:
        if not line.strip():
            continue
        if not line.startswith("        - "):
            break
        out.append(line.strip()[2:].strip())
    return out


def php_const_list(src: str, name: str) -> list[str]:
    m = re.search(rf"public const {name} = \[(.*?)\];", src, re.S)
    if not m:
        return []
    return re.findall(r"'([^']+)'", m.group(1))


def create_table_block(sql: str, table: str) -> str:
    m = re.search(
        rf"CREATE TABLE IF NOT EXISTS `{table}` \(.*?\) ENGINE=.*?;",
        sql,
        re.S,
    )
    return m.group(0) if m else ""


def normalize_ddl(block: str) -> str:
    """忽略 COMMENT 文案与空白差异，只比较 DDL 结构。"""
    block = re.sub(r"\s+COMMENT\s+'(?:[^']|'')*'", "", block)
    return re.sub(r"\s+", " ", block).strip()


def contract_path_block(text: str, path: str) -> str:
    marker = f"\n  {path}:\n"
    start = text.find(marker)
    if start < 0:
        return ""
    body_start = start + len(marker)
    m = re.search(r"\n  /[A-Za-z0-9_{}/-]+:\n", text[body_start:])
    return text[body_start: body_start + m.start()] if m else text[body_start:]


def contract_sort_whitelist(contract: str, path: str):
    block = contract_path_block(contract, path)
    inline = re.search(r"^\s+x-sort-whitelist:\s*\[(.*?)\]\s*$", block, re.M)
    if inline:
        return [x.strip().strip("'\"") for x in inline.group(1).split(",") if x.strip()]
    blk = re.search(r"^[ \t]+x-sort-whitelist:[ \t]*\n((?:[ \t]+-[ \t]+\S+[ \t]*\n?)+)", block, re.M)
    return re.findall(r"-\s+(\S+)", blk.group(1)) if blk else []


def contract_query_enum(contract: str, path: str, param_name: str):
    block = contract_path_block(contract, path)
    pm = re.search(rf"^[ \t]+-\s+name:\s*{re.escape(param_name)}\s*$", block, re.M)
    if not pm:
        return []
    tail = block[pm.end():]
    em = re.search(r"^[ \t]+enum:\s*$", tail, re.M)
    if not em:
        return []
    out = []
    for line in tail[em.end():].splitlines()[1:]:
        if not line.strip():
            continue
        mm = re.match(r"^[ \t]+-\s+(\S+)\s*$", line)
        if not mm:
            break
        out.append(mm.group(1).strip("'\""))
    return out


contract = read(ROOT / "contracts/admin.yaml")
openapi = read(ROOT / "openapi.yaml")
readme_text = read(ROOT / "contracts/README.md")
def contract_version(row_prefix: str) -> str:
    for line in readme_text.splitlines():
        if line.startswith(row_prefix):
            m = re.search(r"`(\d+\.\d+\.\d+(?:-stage\d+)?)`", line)
            return m.group(1) if m else ""
    return ""
admin_version = contract_version("| `contracts/admin.yaml`")
openapi_version = contract_version("| `../openapi.yaml`")
core_sql = read(ROOT / "contracts/db/core-12.sql")
route = read(SERVER / "route/app.php")
perm = read(SERVER / "app/middleware/AdminPermission.php")
seed_data = read(SERVER / "app/support/AdminSeedData.php")
service = read(SERVER / "app/service/ArticleService.php")
admin_ctrl = read(SERVER / "app/admin/controller/Article.php")
api_ctrl = read(SERVER / "app/api/controller/Article.php")
model = read(SERVER / "app/model/Article.php")
markdown = read(SERVER / "app/support/MarkdownRenderer.php")
convert_svc = read(SERVER / "app/service/BijiConvertService.php")
migration = read(SERVER / "database/migrations/20261218_0020_create_article_table.sql")
composer = read(SERVER / "composer.json")

# ---------- 1. 文件存在 ----------
for rel in [
    "app/model/Article.php",
    "app/service/ArticleService.php",
    "app/admin/controller/Article.php",
    "app/api/controller/Article.php",
    "app/support/MarkdownRenderer.php",
    "app/service/BijiConvertService.php",
    "database/migrations/20261218_0020_create_article_table.sql",
    "tests/p3_article/static_contract_checks.py",
]:
    check((SERVER / rel).is_file(), f"存在文件 {rel}")

# ---------- 2. 契约基线 ----------
check(bool(admin_version) and re.search(rf"^  version: {re.escape(admin_version)}\s*$", contract, re.M) is not None,
      f"管理端契约 contracts/admin.yaml 为 {admin_version or '缺失'}")
check(bool(openapi_version) and re.search(rf"^  version: {re.escape(openapi_version)}\s*$", openapi, re.M) is not None,
      f"C 端契约 openapi.yaml 为 {openapi_version or '缺失'}")
check(has_all(contract, [
    "  /articles:", "  /articles/preview:", "  /articles/{article_id}:",
    "  /articles/{article_id}/publish:", "  /articles/{article_id}/offline:",
    "  /weeklies:",
    "operationId: articleList", "operationId: articleCreate", "operationId: articlePreview",
    "operationId: articleDetail", "operationId: articleUpdate", "operationId: articlePublish",
    "operationId: articleOffline", "operationId: weeklyList",
]), "管理端契约含资讯/周报全部端点")
check(has_all(openapi, [
    "  /articles:", "  /articles/{article_id}:", "  /weeklies:", "  /weeklies/{article_id}:",
    "operationId: listArticles", "operationId: getArticle",
    "operationId: listWeeklies", "operationId: getWeekly",
]), "C 端契约含资讯/周报只读端点")
for path in [
    "/articles:", "/articles/preview:", "/articles/{article_id}:",
    "/articles/{article_id}/publish:", "/articles/{article_id}/offline:", "/weeklies:",
]:
    idx = contract.find(f"  {path}")
    block = contract[idx: idx + 1600] if idx >= 0 else ""
    check("article.view" in block or "article.edit" in block or "article.publish" in block,
          f"管理端 {path} 声明 article.* 权限")

# ---------- 3. 迁移与 DDL 真源一致 ----------
migration_0021 = read(SERVER / "database/migrations/20261218_0021_add_channel_visibility.sql")
core_article = create_table_block(core_sql, "article")
base_article = create_table_block(migration, "article")

def strip_d026_article(block: str) -> str:
    """去掉 D-026 由迁移 0021 增量添加的 category_id 列与索引，便于与 0020 建表对比。"""
    lines = [ln for ln in block.splitlines()
             if "`category_id`" not in ln and "idx_article_category_status" not in ln]
    for i, ln in enumerate(lines):
        if ln.startswith(") ENGINE") and i > 0 and lines[i - 1].rstrip().endswith(","):
            lines[i - 1] = lines[i - 1].rstrip()[:-1]
    return "\n".join(lines)

check(core_article != "", "core-12.sql 含 article 表 DDL")
check(normalize_ddl(strip_d026_article(core_article)) == normalize_ddl(base_article),
      "article 0020 迁移 DDL 结构与 core-12.sql 第 13 节基础部分一致（忽略 COMMENT 文案与 D-026 增量）",
      f"core_len={len(core_article)} migration_len={len(base_article)}")
check("`category_id`" in core_article and "idx_article_category_status" in core_article
      and "ADD COLUMN `category_id`" in migration_0021
      and "ADD KEY `idx_article_category_status` (`category_id`, `type`, `status`)" in migration_0021,
      "core-12.sql article 的 D-026 category_id/索引与迁移 0021 一致")
check(has_all(migration, [
    "CREATE TABLE IF NOT EXISTS `article`",
    "`biji_source_key` VARCHAR(560) GENERATED ALWAYS AS",
    "UNIQUE KEY `uk_article_type_issue_no` (`type`, `issue_no`)",
    "UNIQUE KEY `uk_article_biji_source_key` (`biji_source_key`)",
    "KEY `idx_type_status_published` (`type`, `status`, `published_at`)",
    "INSERT IGNORE INTO `schema_migrations`",
    "20261218_0020_create_article_table",
]), "article 迁移含幂等建表、生成列、唯一键与 schema_migrations 登记")
check("`app_id`" not in migration and "`tenant_id`" not in migration,
      "article 迁移不含 app_id/tenant_id")
migration_body = "\n".join(ln for ln in migration.splitlines() if not ln.strip().startswith("--"))
check("DROP TABLE" not in migration_body.upper() and "TRUNCATE" not in migration_body.upper(),
      "article 迁移不含 DROP TABLE/TRUNCATE")

# ---------- 4. 路由与控制器 ----------
check(has_all(route, [
    "Route::get('api/articles'", "Article@index",
    "Route::get('api/articles/<article_id>'", "Article@show",
    "Route::get('api/weeklies'", "Article@weeklies",
    "Route::get('api/weeklies/<article_id>'", "Article@weeklyShow",
]), "route/app.php 注册 C 端资讯/周报路由并指向 api Article 控制器")
check(has_all(route, [
    "Route::get('articles'", "Article@index",
    "Route::post('articles'", "Article@create",
    "Route::post('articles/preview'", "Article@preview",
    "Route::get('articles/<article_id>'", "Article@show",
    "Route::rule('articles/<article_id>'", "Article@update', 'PATCH'",
    "Route::post('articles/<article_id>/publish'", "Article@publish",
    "Route::post('articles/<article_id>/offline'", "Article@offline",
    "Route::get('weeklies'", "Article@weeklies",
]), "route/app.php 注册管理端资讯/周报全部路由")
check(has_all(admin_ctrl, [
    "public function index", "public function weeklies", "public function show",
    "public function create", "public function preview", "public function update",
    "public function publish", "public function offline",
]), "管理端 Article 控制器覆盖列表/周报/详情/创建/预览/更新/发布/下线")
check("ApiResponse::success($data, 'ok', 201)" in admin_ctrl, "管理端创建草稿返回 201")
check(has_all(api_ctrl, [
    "public function index", "public function show",
    "public function weeklies", "public function weeklyShow",
]), "C 端 Article 控制器覆盖资讯列表/详情与周报列表/详情")
check("protected $table = 'article'" in model and "protected $pk = 'article_id'" in model,
      "Article 模型映射 article 表与 article_id 主键")

# ---------- 5. 权限与种子 ----------
for method, pattern, code in [
    ("GET", r"#^adminapi/articles$#", "article.view"),
    ("POST", r"#^adminapi/articles$#", "article.edit"),
    ("POST", r"#^adminapi/articles/preview$#", "article.edit"),
    ("GET", r"#^adminapi/articles/\d+$#", "article.view"),
    ("PATCH", r"#^adminapi/articles/\d+$#", "article.edit"),
    ("POST", r"#^adminapi/articles/\d+/publish$#", "article.publish"),
    ("POST", r"#^adminapi/articles/\d+/offline$#", "article.publish"),
    ("GET", r"#^adminapi/weeklies$#", "article.view"),
]:
    pat = rf"\['{method}',\s*'{re.escape(pattern)}',\s*'{re.escape(code)}'\]"
    check(re.search(pat, perm) is not None, f"AdminPermission 映射 {method} {pattern} → {code}")
for code in ["article.view", "article.edit", "article.publish"]:
    check(f"'perm_code' => '{code}'" in seed_data, f"AdminSeedData 含权限码 {code}")
roles_pos = seed_data.find("public static function roles")
operator_pos = seed_data.find("'name'        => self::ROLE_OPERATOR", roles_pos)
operator_block = seed_data[operator_pos:] if roles_pos >= 0 and operator_pos >= 0 else ""
check(all(code in operator_block for code in ["article.view", "article.edit", "article.publish"]),
      "运营内置角色默认持有 article.view/edit/publish（D-024）")

# ---------- 6. 枚举、渲染与审计 ----------
for schema_name, const_name in [
    ("ArticleType", "TYPE_ENUM"),
    ("ArticleStatus", "STATUS_ENUM"),
    ("ArticleSourceType", "SOURCE_TYPE_ENUM"),
]:
    admin_vals = yaml_enum(contract, schema_name)
    c_vals = yaml_enum(openapi, schema_name)
    impl_vals = php_const_list(service, const_name)
    check(bool(impl_vals) and admin_vals == impl_vals and (not c_vals or c_vals == impl_vals),
          f"{schema_name} 枚举值集合与 ArticleService::{const_name} 一致",
          f"admin={admin_vals} cend={c_vals} impl={impl_vals}")
admin_article_sorts = contract_sort_whitelist(contract, "/articles")
admin_weekly_sorts = contract_sort_whitelist(contract, "/weeklies")
check(bool(admin_article_sorts) and php_const_list(service, "SORT_FIELDS") == admin_article_sorts,
      "管理端资讯排序白名单与契约 x-sort-whitelist 一致",
      f"contract={admin_article_sorts}")
check(bool(admin_weekly_sorts) and php_const_list(service, "WEEKLY_SORT_FIELDS") == admin_weekly_sorts,
      "管理端周报排序白名单与契约 x-sort-whitelist 一致",
      f"contract={admin_weekly_sorts}")
public_article_sorts = contract_query_enum(openapi, "/articles", "sort")
public_weekly_sorts = contract_query_enum(openapi, "/weeklies", "sort")
check(bool(public_article_sorts) and php_const_list(service, "PUBLIC_ARTICLE_SORTS") == public_article_sorts,
      "C 端资讯排序枚举与契约一致",
      f"contract={public_article_sorts}")
check(bool(public_weekly_sorts) and php_const_list(service, "PUBLIC_WEEKLY_SORTS") == public_weekly_sorts,
      "C 端周报排序枚举与契约一致",
      f"contract={public_weekly_sorts}")

check(has_all(markdown, [
    "final class MarkdownRenderer", "public static function render",
    "htmlspecialchars", "<h", "<pre><code", "<ul>", "<ol>", "<blockquote>",
]), "MarkdownRenderer 为服务端统一轻量渲染器并转义原始 HTML")
check(has_all(service, [
    "MarkdownRenderer::render($contentMd)",
    "'content_html' => MarkdownRenderer::render($contentMd)",
    "'article.create'", "'article.update'", "'article.publish'", "'article.offline'",
    "writeAudit", "'article'",
]), "ArticleService 统一渲染 content_html 并写 article.* 审计（对象 article）")
check("Db::table('publish_task')" not in service and "Db::table('entitlement')" not in service,
      "ArticleService 不生成 publish_task、不写 entitlement")
check(has_all(service, [
    "public function preview(array $data)",
    "public function offline(int $articleId, array $context)",
    "仅已发布内容允许下线", "'published_at' => $now",
]) and re.search(
    r"public function publish\(\s*int \$articleId,\s*array \$context(?:\s*,\s*array \$data\s*=\s*\[\])?\s*\)",
    service,
) is not None, "ArticleService 预览不落库、发布写 published_at、下线仅允许 published→offline")
check("content_md" not in service.split("private const LIST_FIELDS = [")[1].split("];")[0]
      and "content_html" not in service.split("private const LIST_FIELDS = [")[1].split("];")[0],
      "管理端列表字段不含 content_md/content_html")
public_fmt = service[service.find("private function formatPublicListItem"):service.find("private function nullableString")]
check("'content_md' =>" not in public_fmt and "'source_ref' =>" not in public_fmt
      and "'cover_key' =>" not in public_fmt and "'status' =>" not in public_fmt
      and "'source_type' =>" not in public_fmt,
      "C 端公开输出不返回 content_md/source_ref/cover_key/status 等内部字段")
check("'status', 'published'" in service and "'type', 'article'" in service and "'type', 'weekly'" in service,
      "C 端列表/详情仅查询 published 且按 type 区分资讯/周报")

# ---------- 7. 得到大脑转换改落 article ----------
check(has_all(convert_svc, [
    "Db::table('article')",
    "'article_id'",
    "'article.create'",
    "'article'",
    "biji_source_key",
    "MarkdownRenderer::render",
    "'status'       => 'draft'",
    "'source_type'  => self::SOURCE_TYPE",
    "'source_ref'   => (string) $knowledgeId",
]), "BijiConvertService 写 article 草稿、幂等键 article.biji_source_key、响应 article_id")
check("Db::table('resource')" not in convert_svc and "Db::table('resource_owner')" not in convert_svc
      and "Db::table('publish_task')" not in convert_svc and "Db::table('entitlement')" not in convert_svc
      and "'resource_id'" not in convert_svc,
      "BijiConvertService 不写 resource/不双写、不生成 publish_task、不写 entitlement")
check("Db::table('article')->insertGetId" in convert_svc
      and "'published_at' => null" in convert_svc,
      "得到大脑转换仅创建 draft（published_at=null，不自动发布）")
check("markdown" not in composer.lower() or "commonmark" not in composer.lower(),
      "未新增第三方 Markdown composer 依赖（使用内置 MarkdownRenderer）")

print(f"\np3_article 静态契约核对: {PASSED} passed, {FAILED} failed")
sys.exit(0 if FAILED == 0 else 1)
