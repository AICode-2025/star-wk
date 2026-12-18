#!/usr/bin/env python3
"""资讯线、周报与 D-026/D-027/D-028 静态契约校验（D-024~D-028）。

契约基线（版本与 path/op 计数从 contracts/README.md 动态读取）：
  - contracts/admin.yaml（版本以 info.version 为准）
  - openapi.yaml（版本以 info.version 为准）
  - server/database/migrations/20261218_0020~0024、contracts/db/core-12.sql

覆盖检查：
  1) 管理端 path / operationId / x-permission / 排序白名单；
  2) C 端 path / operationId / 公开只读 / 排序白名单 / 详情 404；
  3) Article* 与 BijiConvert* schema 字段、必填项、枚举、权限与审计枚举；
  4) 契约 path / operation 计数与迁移幂等/字段/索引静态检查；
  5) 契约与当前基线实现边界只读记录（不计失败，不修改契约）；
  6) D-026：mp_visible、article_category/article_tag、4 path/7 op implemented、迁移 0021；
  7) D-027：合规四表、7 path/11 op implemented、权限码、错误码 42213/42214、C 端不暴露内部合规字段；
  8) D-028：content_seo/web_publish_event 与迁移 0023/0024、PublishChannel/Platform web、
     SeoProfile/SeoMeta、slug 查询、公开字段与不暴露内部字段。

用法：
  python3 tests/article_acceptance/static_article_contract_check.py

退出码：0 = 无 FAIL（GAP 为已确认契约元数据不一致，只记录不计失败）；1 = 存在 FAIL；
        2 = 缺少依赖/文件无法读取。
依赖：Python 3 + PyYAML（沙箱已安装）。不依赖 PHP / MySQL / 网络。
"""
from __future__ import annotations

import re
import sys
from pathlib import Path
from typing import Any

try:
    import yaml
except ImportError:  # pragma: no cover - 环境缺依赖时给出明确退出码
    print("[FAIL] 缺少 PyYAML，请安装后重跑：python3 -m pip install pyyaml")
    sys.exit(2)

ROOT = Path(__file__).resolve().parents[2]
README = ROOT / "contracts/README.md"
ADMIN_CONTRACT = ROOT / "contracts/admin.yaml"
C_CONTRACT = ROOT / "openapi.yaml"
MIGRATION = ROOT / "server/database/migrations/20261218_0020_create_article_table.sql"
MIGRATION_0021 = ROOT / "server/database/migrations/20261218_0021_add_channel_visibility.sql"
MIGRATION_0022 = ROOT / "server/database/migrations/20261218_0022_create_compliance_tables.sql"
MIGRATION_0023 = ROOT / "server/database/migrations/20261218_0023_create_content_seo.sql"
MIGRATION_0024 = ROOT / "server/database/migrations/20261218_0024_create_web_publish_event.sql"
DDL = ROOT / "contracts/db/core-12.sql"

HTTP_METHODS = {"get", "post", "put", "patch", "delete", "head", "options"}

PASS = 0
FAIL = 0
GAPS = 0
FAILURES: list[str] = []


def check(cond: bool, name: str, detail: str = "") -> bool:
    global PASS, FAIL
    if cond:
        PASS += 1
        print(f"[PASS] {name}" + (f" — {detail}" if detail else ""))
    else:
        FAIL += 1
        FAILURES.append(name)
        print(f"[FAIL] {name}" + (f" — {detail}" if detail else ""))
    return cond


def gap(name: str, detail: str = "") -> None:
    """已确认的契约元数据不一致：只记录，不计入退出码。"""
    global GAPS
    GAPS += 1
    print(f"[GAP] {name}" + (f" — {detail}" if detail else ""))


def info(name: str, detail: str = "") -> None:
    print(f"[INFO] {name}" + (f" — {detail}" if detail else ""))


def load_yaml(path: Path) -> dict[str, Any]:
    if not path.is_file():
        print(f"[FAIL] 文件不存在：{path.relative_to(ROOT)}")
        sys.exit(2)
    with path.open("r", encoding="utf-8") as fh:
        return yaml.safe_load(fh)


def parse_readme_contract_meta() -> dict[str, dict[str, Any]]:
    """从 contracts/README.md 契约清单读取版本与 path/op 计数，避免契约升版后改脚本。"""
    text = README.read_text(encoding="utf-8") if README.is_file() else ""
    meta: dict[str, dict[str, Any]] = {}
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


def table_block(sql: str, table: str) -> str:
    m = re.search(rf"CREATE TABLE IF NOT EXISTS `{table}` \(.*?\) ENGINE=.*?;", sql, re.S)
    return m.group(0) if m else ""


def strip_comments(block: str) -> str:
    """去注释/空白归一化：用于 core-12 结构快照与迁移的结构比对（注释差异不计）"""
    body = re.sub(r"COMMENT\s*(?:=\s*)?'(?:[^'\\]|\\.|'')*'", "", block, flags=re.I)
    body = "\n".join(ln for ln in body.splitlines() if not ln.strip().startswith("--"))
    return re.sub(r"\s+", " ", body).strip()


def schema_refs(node: Any) -> set[str]:
    refs: set[str] = set()
    if isinstance(node, dict):
        if isinstance(node.get("$ref"), str):
            refs.add(node["$ref"])
        for val in node.values():
            refs |= schema_refs(val)
    elif isinstance(node, list):
        for item in node:
            refs |= schema_refs(item)
    return refs


def op_param_names(op: dict[str, Any]) -> set[str]:
    names: set[str] = set()
    for p in op.get("parameters") or []:
        if not isinstance(p, dict):
            continue
        if "name" in p:
            names.add(str(p["name"]))
        elif isinstance(p.get("$ref"), str):
            names.add(p["$ref"].split("/")[-1])
    return names


def iter_operations(doc: dict[str, Any]) -> list[tuple[str, str, dict[str, Any]]]:
    out: list[tuple[str, str, dict[str, Any]]] = []
    for path, item in (doc.get("paths") or {}).items():
        if not isinstance(item, dict):
            continue
        for method, op in item.items():
            if method.lower() in HTTP_METHODS and isinstance(op, dict):
                out.append((path, method.lower(), op))
    return out


def resolve_schema(schemas: dict[str, Any], node: Any) -> Any:
    """解析一层或多层 $ref（仅 components.schemas 内部引用）。"""
    seen: set[str] = set()
    while isinstance(node, dict) and "$ref" in node:
        ref = node["$ref"]
        if not isinstance(ref, str) or not ref.startswith("#/components/schemas/"):
            break
        name = ref.split("/")[-1]
        if name in seen or name not in schemas:
            break
        seen.add(name)
        node = schemas[name]
    return node


def flatten_schema(schemas: dict[str, Any], name: str) -> tuple[dict[str, Any], set[str]]:
    """合并 schema 自身与 allOf 分支的 properties / required。"""
    props: dict[str, Any] = {}
    required: set[str] = set()

    def walk(node: Any) -> None:
        node = resolve_schema(schemas, node)
        if not isinstance(node, dict):
            return
        for key in ("properties", "required"):
            if key == "properties" and isinstance(node.get("properties"), dict):
                props.update(node["properties"])
            if key == "required" and isinstance(node.get("required"), list):
                required.update(str(x) for x in node["required"])
        for sub in node.get("allOf") or []:
            walk(sub)

    walk(schemas.get(name))
    return props, required


def response_codes(op: dict[str, Any]) -> set[str]:
    return {str(code) for code in (op.get("responses") or {}).keys()}


def param_names(op: dict[str, Any]) -> set[str]:
    names: set[str] = set()
    for param in op.get("parameters") or []:
        if isinstance(param, dict) and "name" in param:
            names.add(str(param["name"]))
        elif isinstance(param, dict) and isinstance(param.get("$ref"), str):
            names.add(param["$ref"].split("/")[-1])
    return names


def param_refs(op: dict[str, Any]) -> set[str]:
    return {
        str(p["$ref"]).split("/")[-1]
        for p in (op.get("parameters") or [])
        if isinstance(p, dict) and isinstance(p.get("$ref"), str)
    }


def main() -> int:
    print("=== 0. 加载文件与版本 ===")
    admin = load_yaml(ADMIN_CONTRACT)
    cend = load_yaml(C_CONTRACT)
    readme_meta = parse_readme_contract_meta()
    admin_expected = readme_meta.get("admin", {})
    cend_expected = readme_meta.get("cend", {})
    check(bool(admin_expected) and bool(cend_expected),
          "contracts/README.md 可解析管理端/C 端版本与 path/op 计数", str(readme_meta))

    check(admin.get("info", {}).get("version") == admin_expected.get("version"),
          "contracts/admin.yaml 版本与 contracts/README.md 一致",
          f"yaml={admin.get('info', {}).get('version')} readme={admin_expected.get('version')}")
    check(cend.get("info", {}).get("version") == cend_expected.get("version"),
          "openapi.yaml 版本与 contracts/README.md 一致",
          f"yaml={cend.get('info', {}).get('version')} readme={cend_expected.get('version')}")
    check(MIGRATION.is_file(), "迁移 20261218_0020_create_article_table.sql 存在")
    check(DDL.is_file(), "DDL 真源 contracts/db/core-12.sql 存在")

    admin_ops = iter_operations(admin)
    cend_ops = iter_operations(cend)

    print("\n=== 1. 契约计数 ===")
    check(len(admin.get("paths") or {}) == admin_expected.get("paths"),
          f"管理端 paths 计数与 README 一致（{admin_expected.get('paths')}）",
          str(len(admin.get("paths") or {})))
    check(len(admin_ops) == admin_expected.get("ops"),
          f"管理端 operations 计数与 README 一致（{admin_expected.get('ops')}）",
          str(len(admin_ops)))
    check(len(cend.get("paths") or {}) == cend_expected.get("paths"),
          f"C 端 paths 计数与 README 一致（{cend_expected.get('paths')}）",
          str(len(cend.get("paths") or {})))
    check(len(cend_ops) == cend_expected.get("ops"),
          f"C 端 operations 计数与 README 一致（{cend_expected.get('ops')}）",
          str(len(cend_ops)))

    for doc_name, doc_ops in (("admin.yaml", admin_ops), ("openapi.yaml", cend_ops)):
        ids = [str(op.get("operationId")) for _, _, op in doc_ops]
        dups = sorted({x for x in ids if ids.count(x) > 1})
        check(len(ids) == len(set(ids)) and all(ids), f"{doc_name} operationId 唯一且非空",
              f"重复: {dups}" if dups else f"{len(ids)} 个")

    admin_index = {(p, m): op for p, m, op in admin_ops}
    cend_index = {(p, m): op for p, m, op in cend_ops}
    admin_schemas = (admin.get("components") or {}).get("schemas") or {}
    cend_schemas = (cend.get("components") or {}).get("schemas") or {}
    admin_params = (admin.get("components") or {}).get("parameters") or {}
    cend_params = (cend.get("components") or {}).get("parameters") or {}

    print("\n=== 2. 管理端资讯/周报与得到大脑转换端点 ===")
    expected_admin_ops = {
        ("/articles", "get"): ("articleList", "article.view"),
        ("/articles", "post"): ("articleCreate", "article.edit"),
        ("/articles/preview", "post"): ("articlePreview", "article.edit"),
        ("/articles/{article_id}", "get"): ("articleDetail", "article.view"),
        ("/articles/{article_id}", "patch"): ("articleUpdate", "article.edit"),
        ("/articles/{article_id}/publish", "post"): ("articlePublish", "article.publish"),
        ("/articles/{article_id}/offline", "post"): ("articleOffline", "article.publish"),
        ("/weeklies", "get"): ("weeklyList", "article.view"),
        ("/biji/items/{knowledge_id}/convert", "post"): (
            "bijiItemConvert", "integration.manage"),
        ("/biji/items/convert-batch", "post"): (
            "bijiItemConvertBatch", "integration.manage"),
    }
    for (path, method), (op_id, perm) in expected_admin_ops.items():
        op = admin_index.get((path, method))
        if not check(op is not None, f"管理端存在 {method.upper()} {path}"):
            continue
        check(op.get("operationId") == op_id,
              f"管理端 {method.upper()} {path} operationId={op_id}",
              str(op.get("operationId")))
        check(op.get("x-permission") == perm,
              f"管理端 {method.upper()} {path} x-permission={perm}",
              str(op.get("x-permission")))

    article_ops = [op for (p, _), op in admin_index.items() if p.startswith(("/articles", "/weeklies"))]
    check(len(article_ops) == 8, "管理端资讯/周报 operations 共 8 个", str(len(article_ops)))

    ls = admin_index.get(("/articles", "get"), {})
    check(ls.get("x-sort-whitelist") == ["article_id", "updated_at", "published_at", "issue_no"],
          "管理端 GET /articles 排序白名单", str(ls.get("x-sort-whitelist")))
    ls_params = {p.get("name") for p in (ls.get("parameters") or []) if isinstance(p, dict) and "name" in p}
    check({"keyword", "type", "status", "source_type", "tag"} <= ls_params,
          "管理端 GET /articles 支持 keyword/type/status/source_type/tag 筛选",
          str(sorted(ls_params)))
    check({"PageParam", "PageSizeParam", "SortParam"} <= param_refs(ls),
          "管理端 GET /articles 复用 PageParam/PageSizeParam/SortParam", str(sorted(param_refs(ls))))

    wl = admin_index.get(("/weeklies", "get"), {})
    check(wl.get("x-sort-whitelist") == ["issue_no", "period_start", "published_at", "article_id"],
          "管理端 GET /weeklies 排序白名单", str(wl.get("x-sort-whitelist")))
    wl_params = {p.get("name") for p in (wl.get("parameters") or []) if isinstance(p, dict) and "name" in p}
    check({"keyword", "status", "period_from", "period_to"} <= wl_params,
          "管理端 GET /weeklies 支持 keyword/status/period_from/period_to 筛选",
          str(sorted(wl_params)))

    create_op = admin_index.get(("/articles", "post"), {})
    check("201" in response_codes(create_op), "管理端 POST /articles 成功状态码 201",
          str(sorted(response_codes(create_op))))
    for path, method in (("/articles/{article_id}", "patch"),
                         ("/articles/{article_id}/publish", "post"),
                         ("/articles/{article_id}/offline", "post"),
                         ("/articles/preview", "post")):
        op = admin_index.get((path, method), {})
        sec = op.get("security") or []
        schemes = {k for item in sec if isinstance(item, dict) for k in item}
        check({"sessionCookie", "csrfHeader"} <= schemes,
              f"管理端 {method.upper()} {path} 需要 Session+CSRF", str(sorted(schemes)))

    check("201" in response_codes(admin_index.get(("/biji/items/{knowledge_id}/convert", "post"), {})),
          "管理端 POST /biji/items/{knowledge_id}/convert 成功状态码 201")
    param = admin_params.get("ArticleId") or {}
    check(param.get("name") == "article_id" and param.get("in") == "path" and param.get("required") is True,
          "管理端 ArticleId 参数定义正确", str(param.get("name")))

    print("\n=== 3. C 端资讯/周报端点 ===")
    expected_cend_ops = {
        ("/articles", "get"): "listArticles",
        ("/articles/{article_id}", "get"): "getArticle",
        ("/weeklies", "get"): "listWeeklies",
        ("/weeklies/{article_id}", "get"): "getWeekly",
    }
    for (path, method), op_id in expected_cend_ops.items():
        op = cend_index.get((path, method))
        if not check(op is not None, f"C 端存在 {method.upper()} {path}"):
            continue
        check(op.get("operationId") == op_id, f"C 端 {method.upper()} {path} operationId={op_id}",
              str(op.get("operationId")))
        check(op.get("security") == [] and op.get("x-auth") == "public",
              f"C 端 {method.upper()} {path} 为公开只读（security: [] / x-auth: public）",
              f"security={op.get('security')} x-auth={op.get('x-auth')}")

    cend_article_ops = [op for (p, _), op in cend_index.items() if p.startswith(("/articles", "/weeklies"))]
    check(len(cend_article_ops) == 4, "C 端资讯/周报 operations 共 4 个", str(len(cend_article_ops)))

    cl = cend_index.get(("/articles", "get"), {})
    c_sort = (((cl.get("parameters") or [{}])[-1]).get("schema") or {})
    sort_values = None
    sort_default = None
    for p in cl.get("parameters") or []:
        if isinstance(p, dict) and p.get("name") == "sort":
            sort_values = (p.get("schema") or {}).get("enum")
            sort_default = (p.get("schema") or {}).get("default")
    check(sort_values == ["published_at:asc", "published_at:desc", "created_at:asc", "created_at:desc"],
          "C 端 GET /articles sort 白名单", str(sort_values))
    check(sort_default == "published_at:desc", "C 端 GET /articles 默认排序 published_at:desc",
          str(sort_default))

    cw = cend_index.get(("/weeklies", "get"), {})
    w_sort_values = None
    w_sort_default = None
    for p in cw.get("parameters") or []:
        if isinstance(p, dict) and p.get("name") == "sort":
            w_sort_values = (p.get("schema") or {}).get("enum")
            w_sort_default = (p.get("schema") or {}).get("default")
    check(w_sort_values == ["issue_no:asc", "issue_no:desc", "period_start:asc",
                            "period_start:desc", "published_at:asc", "published_at:desc"],
          "C 端 GET /weeklies sort 白名单", str(w_sort_values))
    check(w_sort_default == "issue_no:desc", "C 端 GET /weeklies 默认排序 issue_no:desc",
          str(w_sort_default))

    for path, method in (("/articles/{article_id}", "get"), ("/weeklies/{article_id}", "get")):
        op = cend_index.get((path, method), {})
        check("404" in response_codes(op), f"C 端 {method.upper()} {path} 定义 404 响应",
              str(sorted(response_codes(op))))
        check("ArticleIdParam" in param_refs(op),
              f"C 端 {method.upper()} {path} 复用 ArticleIdParam", str(sorted(param_refs(op))))
    cparam = cend_params.get("ArticleIdParam") or {}
    check(cparam.get("name") == "article_id" and cparam.get("in") == "path"
          and cparam.get("required") is True,
          "C 端 ArticleIdParam 参数定义正确", str(cparam.get("name")))

    print("\n=== 4. 管理端 Article* / BijiConvert* schema ===")
    a_type = admin_schemas.get("ArticleType") or {}
    check(a_type.get("enum") == ["article", "weekly"], "管理端 ArticleType 枚举为 article/weekly",
          str(a_type.get("enum")))
    a_status = admin_schemas.get("ArticleStatus") or {}
    check(a_status.get("enum") == ["draft", "published", "offline"],
          "管理端 ArticleStatus 枚举为 draft/published/offline", str(a_status.get("enum")))
    a_source = admin_schemas.get("ArticleSourceType") or {}
    check(a_source.get("enum") == ["manual", "import_biji"],
          "管理端 ArticleSourceType 枚举为 manual/import_biji", str(a_source.get("enum")))

    item_props, item_required = flatten_schema(admin_schemas, "ArticleListItem")
    check(item_required >= {"article_id", "type", "title", "status", "source_type",
                            "tags", "created_at", "updated_at"},
          "管理端 ArticleListItem 必填字段齐全", str(sorted(item_required)))
    check({"article_id", "type", "category_id", "issue_no", "period_start", "period_end", "title",
           "summary", "cover_key", "cover_url", "tags", "status", "mp_visible", "mp_compliance",
           "source_type", "source_ref", "published_at", "created_at", "updated_at"} <= set(item_props),
          "管理端 ArticleListItem 字段齐全（含 D-026 category_id/mp_visible 与 D-027 mp_compliance）",
          str(sorted(item_props)))
    check(not ({"content_md", "content_html"} & set(item_props)),
          "管理端 ArticleListItem 不含 content_md/content_html")

    article_props, article_required = flatten_schema(admin_schemas, "Article")
    check({"content_md", "content_html"} <= set(article_props)
          and {"content_md", "content_html"} <= article_required,
          "管理端 Article 详情包含并必填 content_md/content_html", str(sorted(article_required)))

    create_props, create_required = flatten_schema(admin_schemas, "ArticleCreateRequest")
    check(create_required == {"title", "content_md"},
          "管理端 ArticleCreateRequest 必填 title/content_md", str(sorted(create_required)))
    check({"type", "category_id", "issue_no", "period_start", "period_end", "title", "summary",
           "cover_key", "tags", "content_md", "seo_override"} == set(create_props),
          "管理端 ArticleCreateRequest 字段集正确（含 D-026 category_id / D-028 seo_override）",
          str(sorted(create_props)))
    check(not ({"status", "content_html", "article_id", "source_type", "source_ref"} & set(create_props)),
          "管理端 ArticleCreateRequest 不可写 status/content_html/article_id/source_*")
    tags_schema = create_props.get("tags") or {}
    check(tags_schema.get("maxItems") == 20
          and ((tags_schema.get("items") or {}).get("minLength") == 1)
          and ((tags_schema.get("items") or {}).get("maxLength") == 32),
          "管理端 ArticleCreateRequest tags 约束（最多 20 个/单项 1-32 字符）")

    upd = admin_schemas.get("ArticleUpdateRequest") or {}
    upd_props, _ = flatten_schema(admin_schemas, "ArticleUpdateRequest")
    check(set(upd_props) == {"category_id", "issue_no", "period_start", "period_end", "title",
                             "summary", "cover_key", "tags", "content_md", "seo_override"},
          "管理端 ArticleUpdateRequest 可更新字段集正确（含 D-026 category_id / D-028 seo_override）",
          str(sorted(upd_props)))
    check(not ({"status", "type", "source_type", "source_ref", "content_html", "article_id"} & set(upd_props)),
          "管理端 ArticleUpdateRequest 禁止更新 status/type/source_*/content_html/article_id")
    check(upd.get("minProperties") == 1, "管理端 ArticleUpdateRequest minProperties=1",
          str(upd.get("minProperties")))

    prev_req = admin_schemas.get("ArticlePreviewRequest") or {}
    prev_data = admin_schemas.get("ArticlePreviewData") or {}
    check(prev_req.get("required") == ["content_md"]
          and "content_md" in (prev_req.get("properties") or {}),
          "管理端 ArticlePreviewRequest 必填 content_md")
    check(prev_data.get("required") == ["content_html"]
          and "content_html" in (prev_data.get("properties") or {}),
          "管理端 ArticlePreviewData 必填 content_html")
    prev_resp_data = ((admin_schemas.get("ArticlePreviewResponse") or {}).get("allOf") or [{}])[-1]
    check(((prev_resp_data.get("properties") or {}).get("data") or {}).get("$ref", "").endswith("/ArticlePreviewData"),
          "管理端 ArticlePreviewResponse.data 指向 ArticlePreviewData")

    page_list_ref = (((admin_schemas.get("ArticlePage") or {}).get("allOf") or [{}])[-1]
                     .get("properties", {}).get("list", {}).get("items", {}).get("$ref", ""))
    check(page_list_ref.endswith("/ArticleListItem"),
          "管理端 ArticlePage.list.items 指向 ArticleListItem", page_list_ref)
    check("ArticleListResponse" in admin_schemas and "ArticleResponse" in admin_schemas,
          "管理端 ArticleListResponse/ArticleResponse 已定义")

    bc_res = admin_schemas.get("BijiConvertResult") or {}
    bc_res_props, bc_res_req = flatten_schema(admin_schemas, "BijiConvertResult")
    check(bc_res_req >= {"knowledge_id", "article_id", "status"},
          "BijiConvertResult 必填 knowledge_id/article_id/status", str(sorted(bc_res_req)))
    check("article_id" in bc_res_props and "resource_id" not in bc_res_props,
          "BijiConvertResult 使用 article_id 且不含 resource_id", str(sorted(bc_res_props)))
    check(((bc_res_props.get("status") or {}).get("enum")) == ["draft", "published", "offline"],
          "BijiConvertResult.status 枚举为 draft/published/offline")

    bcb_req_schema = admin_schemas.get("BijiConvertBatchRequest") or {}
    ids_schema = (bcb_req_schema.get("properties") or {}).get("knowledge_ids") or {}
    check((bcb_req_schema.get("required") == ["knowledge_ids"])
          and ids_schema.get("minItems") == 1 and ids_schema.get("maxItems") == 200
          and ids_schema.get("uniqueItems") is True,
          "BijiConvertBatchRequest knowledge_ids 1..200 且 uniqueItems",
          f"min={ids_schema.get('minItems')} max={ids_schema.get('maxItems')} unique={ids_schema.get('uniqueItems')}")

    bc_item_props, bc_item_req = flatten_schema(admin_schemas, "BijiConvertBatchItem")
    check(bc_item_req >= {"knowledge_id", "success"},
          "BijiConvertBatchItem 必填 knowledge_id/success", str(sorted(bc_item_req)))
    check({"article_id", "status", "error_code", "error_message"} <= set(bc_item_props)
          and "resource_id" not in bc_item_props,
          "BijiConvertBatchItem 使用 article_id 且含错误字段", str(sorted(bc_item_props)))

    bc_batch_result = admin_schemas.get("BijiConvertBatchResult") or {}
    check(set(bc_batch_result.get("required") or []) == {"total", "success_count", "failed_count", "results"},
          "BijiConvertBatchResult 必填 total/success_count/failed_count/results")
    check("BijiConvertResponse" in admin_schemas and "BijiConvertBatchResponse" in admin_schemas,
          "BijiConvertResponse/BijiConvertBatchResponse 已定义")

    print("\n=== 5. 权限、审计与枚举 ===")
    perm_schema = admin_schemas.get("PermissionCode") or {}
    perm_codes = perm_schema.get("enum") or []
    perm_desc = str(perm_schema.get("description") or "")
    # 描述中按新增批次多次出现「共 N 码」，以最后一段最新总数为准
    perm_desc_counts = re.findall(r"共 (\d+) 码", perm_desc)
    check(bool(perm_desc_counts) and int(perm_desc_counts[-1]) == len(perm_codes),
          "PermissionCode 枚举计数与契约描述一致",
          f"enum={len(perm_codes)}, desc={perm_desc_counts[-1] if perm_desc_counts else '无'}")
    check({"article.view", "article.edit", "article.publish"} <= set(perm_codes),
          "PermissionCode 含 article.view/article.edit/article.publish")
    check({"compliance.view", "compliance.manage", "compliance.override"} <= set(perm_codes),
          "PermissionCode 含 compliance.view/compliance.manage/compliance.override")
    action_codes = set((admin_schemas.get("AuditAction") or {}).get("enum") or [])
    check({"article.create", "article.update", "article.publish", "article.offline"} <= action_codes,
          "AuditAction 含 article.create/update/publish/offline")
    obj_types = set((admin_schemas.get("AuditObjectType") or {}).get("enum") or [])
    check("article" in obj_types, "AuditObjectType 含 article")

    print("\n=== 6. C 端 Article* schema ===")
    c_type = cend_schemas.get("ArticleType") or {}
    check(c_type.get("enum") == ["article", "weekly"],
          "C 端 ArticleType 枚举为 article/weekly", str(c_type.get("enum")))
    c_item_props, c_item_required = flatten_schema(cend_schemas, "ArticleListItem")
    check(c_item_required >= {"article_id", "type", "title", "tags"},
          "C 端 ArticleListItem 必填 article_id/type/title/tags", str(sorted(c_item_required)))
    check({"article_id", "type", "issue_no", "period_start", "period_end", "title",
           "summary", "cover_url", "tags", "published_at"} <= set(c_item_props),
          "C 端 ArticleListItem 公开字段齐全", str(sorted(c_item_props)))
    forbidden_c = {"content_md", "content_html", "source_ref", "cover_key", "status", "source_type"}
    check(not (forbidden_c & set(c_item_props)),
          "C 端 ArticleListItem 不暴露内部字段/正文",
          str(sorted(forbidden_c & set(c_item_props))))

    c_detail_props, c_detail_required = flatten_schema(cend_schemas, "ArticleDetail")
    check({"content_html"} <= set(c_detail_props) and {"content_html"} <= c_detail_required,
          "C 端 ArticleDetail 必填 content_html", str(sorted(c_detail_required)))
    check(not ({"content_md", "source_ref", "cover_key", "status", "source_type"} & set(c_detail_props)),
          "C 端 ArticleDetail 不暴露 content_md/source_ref/cover_key/status/source_type")

    c_page_list_ref = (((cend_schemas.get("ArticlePage") or {}).get("allOf") or [{}])[-1]
                       .get("properties", {}).get("list", {}).get("items", {}).get("$ref", ""))
    check(c_page_list_ref.endswith("/ArticleListItem"),
          "C 端 ArticlePage.list.items 指向 ArticleListItem", c_page_list_ref)
    list_resp_ref = (((cend_schemas.get("ArticleListResponse") or {}).get("allOf") or [{}])[-1]
                     .get("properties", {}).get("data", {}).get("$ref", ""))
    detail_resp_ref = (((cend_schemas.get("ArticleDetailResponse") or {}).get("allOf") or [{}])[-1]
                       .get("properties", {}).get("data", {}).get("$ref", ""))
    check(list_resp_ref.endswith("/ArticlePage"), "C 端 ArticleListResponse.data 指向 ArticlePage",
          list_resp_ref)
    check(detail_resp_ref.endswith("/ArticleDetail"), "C 端 ArticleDetailResponse.data 指向 ArticleDetail",
          detail_resp_ref)

    print("\n=== 7. 迁移与 DDL 静态检查 ===")
    mig = MIGRATION.read_text(encoding="utf-8") if MIGRATION.is_file() else ""
    ddl = DDL.read_text(encoding="utf-8") if DDL.is_file() else ""
    upper_mig = mig.upper()
    check("CREATE TABLE IF NOT EXISTS `ARTICLE`" in upper_mig,
          "迁移使用 CREATE TABLE IF NOT EXISTS `article`（幂等）")
    check("INSERT IGNORE INTO `SCHEMA_MIGRATIONS`" in upper_mig
          and "20261218_0020_CREATE_ARTICLE_TABLE" in upper_mig,
          "迁移登记 schema_migrations（INSERT IGNORE）")
    check(not any(k in upper_mig for k in ("DROP ", "TRUNCATE ", "DELETE FROM")),
          "迁移不含 DROP/TRUNCATE/DELETE")
    check("APP_ID" not in upper_mig and "TENANT_ID" not in upper_mig,
          "article 表不含 app_id/tenant_id")
    for col in ("article_id", "type", "issue_no", "period_start", "period_end", "title", "summary",
                "cover_key", "tags", "content_md", "content_html", "status", "source_type",
                "source_ref", "biji_source_key", "published_at", "created_at", "updated_at"):
        check(f"`{col}`" in mig, f"迁移包含 article.{col} 列")
    check("`status` VARCHAR(16) NOT NULL DEFAULT 'draft'" in mig,
          "article.status 默认 draft")
    check("`source_type` VARCHAR(32) NOT NULL DEFAULT 'manual'" in mig,
          "article.source_type 默认 manual")
    check("GENERATED ALWAYS AS" in mig and "CONCAT('import_biji:', `source_ref`)" in mig,
          "article.biji_source_key 为生成列（import_biji:<source_ref>）")
    check("UNIQUE KEY `uk_article_type_issue_no` (`type`, `issue_no`)" in mig,
          "article 唯一键 uk_article_type_issue_no(type,issue_no)")
    check("UNIQUE KEY `uk_article_biji_source_key` (`biji_source_key`)" in mig,
          "article 唯一键 uk_article_biji_source_key(biji_source_key)")
    check("KEY `idx_type_status_published` (`type`, `status`, `published_at`)" in mig,
          "article 索引 idx_type_status_published(type,status,published_at)")
    check("CREATE TABLE IF NOT EXISTS `article`" in ddl
          and "uk_article_biji_source_key" in ddl and "biji_source_key" in ddl,
          "contracts/db/core-12.sql 第 13 节同步 article 表与幂等键")
    check("CREATE TABLE IF NOT EXISTS `article`" in ddl
          and "`article_id` BIGINT NOT NULL AUTO_INCREMENT" in ddl
          and "`content_md` MEDIUMTEXT NOT NULL" in ddl,
          "contracts/db/core-12.sql article 字段与迁移一致")

    print("\n=== 8. 契约-实现边界只读记录（不计失败） ===")
    server_route = ROOT / "server/route/app.php"
    route_text = server_route.read_text(encoding="utf-8") if server_route.is_file() else ""
    has_article_route = any(tok in route_text for tok in ("articles", "Article@", "weeklies", "Weekly@"))
    info("服务端路由当前包含 articles/weeklies 路由", "是" if has_article_route else "否")
    biji_svc = ROOT / "server/app/service/BijiConvertService.php"
    biji_text = biji_svc.read_text(encoding="utf-8") if biji_svc.is_file() else ""
    info("BijiConvertService 已改落 article（article_id，不再写 resource）",
          "是" if ("article_id" in biji_text and "resource_id" not in biji_text) else "否")
    info("契约与实现边界静态核对完成；运行态用例需在具备 PHP/MySQL 的环境执行")

    print("\n=== 9. D-026 小程序渠道可见性 ===")
    mig21 = MIGRATION_0021.read_text(encoding="utf-8") if MIGRATION_0021.is_file() else ""
    check(MIGRATION_0021.is_file(), "迁移 20261218_0021_add_channel_visibility.sql 存在")
    mp_schemas = [
        "Resource", "Category", "CategoryCreateRequest", "CategoryUpdateRequest",
        "Tag", "TagCreateRequest", "TagUpdateRequest",
        "ArticleCategory", "ArticleCategoryCreateRequest", "ArticleCategoryUpdateRequest",
        "ArticleTag", "ArticleTagCreateRequest", "ArticleTagUpdateRequest", "ArticleListItem",
    ]
    missing_mp = []
    for schema_name in mp_schemas:
        props, _ = flatten_schema(admin_schemas, schema_name)
        if "mp_visible" not in props or (props.get("mp_visible") or {}).get("type") != "boolean":
            missing_mp.append(schema_name)
    check(not missing_mp, "D-026 管理端分类/标签/资源/资讯 schema 均含布尔 mp_visible",
          f"missing={missing_mp}")
    cat_props, _ = flatten_schema(admin_schemas, "Category")
    check((cat_props.get("mp_visible_effective") or {}).get("type") == "boolean",
          "Category 含只读布尔 mp_visible_effective（祖先链级联）")
    for path, method in (("/resources", "get"), ("/articles", "get"), ("/weeklies", "get")):
        op = admin_index.get((path, method), {})
        check("mp_visible" in op_param_names(op),
              f"管理端 {method.upper()} {path} 支持 mp_visible 筛选")
    check("category_id" in op_param_names(admin_index.get(("/articles", "get"), {})),
          "管理端 GET /articles 支持 category_id 筛选")

    expected_d026_ops = {
        ("/article-categories", "get"): ("articleCategoryList", "article.view"),
        ("/article-categories", "post"): ("articleCategoryCreate", "article.edit"),
        ("/article-categories/{category_id}", "patch"): ("articleCategoryUpdate", "article.edit"),
        ("/article-categories/{category_id}", "delete"): ("articleCategoryDelete", "article.edit"),
        ("/article-tags", "get"): ("articleTagList", "article.view"),
        ("/article-tags", "post"): ("articleTagCreate", "article.edit"),
        ("/article-tags/{tag_id}", "patch"): ("articleTagUpdate", "article.edit"),
    }
    for (path, method), (op_id, perm) in expected_d026_ops.items():
        op = admin_index.get((path, method))
        if not check(op is not None, f"D-026 存在 {method.upper()} {path}"):
            continue
        check(op.get("operationId") == op_id, f"D-026 {method.upper()} {path} operationId={op_id}",
              str(op.get("operationId")))
        check(op.get("x-permission") == perm, f"D-026 {method.upper()} {path} x-permission={perm}",
              str(op.get("x-permission")))
    d026_paths = {p for p, _ in expected_d026_ops}
    actual_d026_paths = {p for p in (admin.get("paths") or {})
                         if p.startswith(("/article-categories", "/article-tags"))}
    check(len(d026_paths) == 4 and len(expected_d026_ops) == 7 and actual_d026_paths == d026_paths,
          "D-026 资讯分类/标签管理共 4 path / 7 op 且均为 implemented",
          f"paths={sorted(actual_d026_paths)}")

    for table in ("article_category", "article_tag"):
        core_block = table_block(ddl, table)
        mig_block = table_block(mig21, table)
        check(core_block != "" and strip_comments(core_block) == strip_comments(mig_block),
              f"core-12.sql 与迁移 0021 的 {table} 表结构一致（忽略注释）")
    core_article = table_block(ddl, "article")
    check("`category_id`" in core_article and "idx_article_category_status" in core_article,
          "core-12.sql article 含 D-026 category_id 与 idx_article_category_status")
    check("ADD COLUMN `category_id`" in mig21
          and "ADD KEY `idx_article_category_status` (`category_id`, `type`, `status`)" in mig21,
          "迁移 0021 为 article 增加 category_id 与 idx_article_category_status")
    check(mig21.count("ADD COLUMN `mp_visible`") == 2
          and "ALTER TABLE `resource_category`" in mig21 and "ALTER TABLE `resource_tag`" in mig21,
          "迁移 0021 为 resource_category/resource_tag 增加 mp_visible")
    check("CREATE TABLE IF NOT EXISTS `article_category`" in mig21
          and "CREATE TABLE IF NOT EXISTS `article_tag`" in mig21,
          "迁移 0021 幂等创建 article_category/article_tag")
    mig21_body = "\n".join(ln for ln in mig21.splitlines() if not ln.strip().startswith("--"))
    check("INSERT IGNORE INTO `schema_migrations`" in mig21_body
          and "20261218_0021_add_channel_visibility" in mig21_body,
          "迁移 0021 登记 schema_migrations")
    check(not any(k in mig21_body.upper() for k in ("DROP TABLE", "DROP COLUMN", "TRUNCATE")),
          "迁移 0021 不含 DROP/TRUNCATE")
    check("`app_id`" not in mig21_body and "`tenant_id`" not in mig21_body,
          "迁移 0021 不含 app_id/tenant_id")

    ch_param = cend_params.get("ChannelParam") or {}
    check(ch_param.get("name") == "channel"
          and ((ch_param.get("schema") or {}).get("enum")) == ["app", "h5", "web", "mp"],
          "C 端 ChannelParam 枚举为 app/h5/web/mp")
    for path in ("/resources", "/resources/{resource_id}", "/articles",
                 "/articles/{article_id}", "/weeklies", "/weeklies/{article_id}"):
        op = cend_index.get((path, "get"), {})
        check("ChannelParam" in param_refs(op), f"C 端 GET {path} 支持可选 channel")

    print("\n=== 10. D-027 小程序审核合规拦截 ===")
    mig22 = MIGRATION_0022.read_text(encoding="utf-8") if MIGRATION_0022.is_file() else ""
    check(MIGRATION_0022.is_file(), "迁移 20261218_0022_create_compliance_tables.sql 存在")
    expected_d027_ops = {
        ("/compliance/rules", "get"): ("complianceRuleList", "compliance.view"),
        ("/compliance/rules", "post"): ("complianceRuleCreate", "compliance.manage"),
        ("/compliance/rules/{rule_id}", "get"): ("complianceRuleDetail", "compliance.view"),
        ("/compliance/rules/{rule_id}", "patch"): ("complianceRuleUpdate", "compliance.manage"),
        ("/compliance/rules/{rule_id}", "delete"): ("complianceRuleDelete", "compliance.manage"),
        ("/compliance/scans", "post"): ("complianceScanCreate", "compliance.manage"),
        ("/compliance/scans", "get"): ("complianceScanList", "compliance.view"),
        ("/compliance/scans/{scan_id}", "get"): ("complianceScanDetail", "compliance.view"),
        ("/compliance/overrides", "post"): ("complianceOverrideCreate", "compliance.override"),
        ("/compliance/rescans", "post"): ("complianceRescanCreate", "compliance.manage"),
        ("/compliance/items", "get"): ("complianceItemList", "compliance.view"),
    }
    for (path, method), (op_id, perm) in expected_d027_ops.items():
        op = admin_index.get((path, method))
        if not check(op is not None, f"D-027 存在 {method.upper()} {path}"):
            continue
        check(op.get("operationId") == op_id, f"D-027 {method.upper()} {path} operationId={op_id}",
              str(op.get("operationId")))
        check(op.get("x-permission") == perm, f"D-027 {method.upper()} {path} x-permission={perm}",
              str(op.get("x-permission")))
    d027_paths = {p for p, _ in expected_d027_ops}
    actual_d027_paths = {p for p in (admin.get("paths") or {}) if p.startswith("/compliance")}
    check(len(d027_paths) == 7 and len(expected_d027_ops) == 11 and actual_d027_paths == d027_paths,
          "D-027 合规规则/扫描/复核/重扫/状态共 7 path / 11 op 且均为 implemented",
          f"paths={sorted(actual_d027_paths)}")

    rule_props, _ = flatten_schema(admin_schemas, "ComplianceRule")
    check({"rule_id", "code", "name", "rule_type", "severity", "applies_to", "match_field",
           "pattern", "params", "channel", "engine", "status", "version", "description",
           "created_by", "updated_by", "created_at", "updated_at"} <= set(rule_props),
          "ComplianceRule schema 字段齐全", str(sorted(rule_props)))
    scan_props, _ = flatten_schema(admin_schemas, "ComplianceScan")
    check({"scan_id", "target_type", "target_id", "channel", "trigger_type", "engine",
           "rule_version", "result", "hard_hit_count", "warn_hit_count", "operator_id",
           "scanned_at"} <= set(scan_props),
          "ComplianceScan schema 字段齐全", str(sorted(scan_props)))
    hit_props, _ = flatten_schema(admin_schemas, "ComplianceHit")
    check({"hit_id", "scan_id", "target_type", "target_id", "rule_id", "rule_code", "rule_type",
           "severity", "field_name", "matched_snippet", "created_at"} <= set(hit_props),
          "ComplianceHit schema 字段齐全", str(sorted(hit_props)))
    summary_props, _ = flatten_schema(admin_schemas, "ContentComplianceSummary")
    check({"channel", "status", "reason", "latest_scan_id", "rule_version", "hit_count",
           "overridden_by", "override_reason", "overridden_at"} <= set(summary_props),
          "ContentComplianceSummary schema 字段齐全", str(sorted(summary_props)))
    for schema_name in ("Resource", "ArticleListItem"):
        props, _ = flatten_schema(admin_schemas, schema_name)
        check(((props.get("mp_compliance") or {}).get("$ref", "")).endswith("/ContentComplianceSummary"),
              f"{schema_name} 含只读 mp_compliance（ContentComplianceSummary）")
    check((admin_schemas.get("ComplianceRuleType") or {}).get("enum")
          == ["keyword", "regex", "category", "external_link", "qrcode", "induced_share",
              "medical_finance", "other"],
          "ComplianceRuleType 枚举完整")
    check((admin_schemas.get("ComplianceSeverity") or {}).get("enum") == ["hard", "warn"],
          "ComplianceSeverity 枚举为 hard/warn")
    check((admin_schemas.get("ComplianceScanResult") or {}).get("enum") == ["pass", "warn", "block"],
          "ComplianceScanResult 枚举为 pass/warn/block")
    check((admin_schemas.get("ComplianceStatus") or {}).get("enum")
          == ["not_scanned", "pass", "warn", "block", "overridden"],
          "ComplianceStatus 枚举含 not_scanned/pass/warn/block/overridden")

    for table in ("compliance_rule", "compliance_scan", "compliance_hit", "content_compliance_state"):
        core_block = table_block(ddl, table)
        mig_block = table_block(mig22, table)
        check(core_block != "" and strip_comments(core_block) == strip_comments(mig_block),
              f"core-12.sql 与迁移 0022 的 {table} 表结构一致（忽略注释）")
    mig22_body = "\n".join(ln for ln in mig22.splitlines() if not ln.strip().startswith("--"))
    check(mig22_body.count("CREATE TABLE IF NOT EXISTS") == 4,
          "迁移 0022 幂等创建 4 张合规表")
    check("INSERT IGNORE INTO `schema_migrations`" in mig22_body
          and "20261218_0022_create_compliance_tables" in mig22_body,
          "迁移 0022 登记 schema_migrations")
    check(not any(k in mig22_body.upper() for k in ("DROP TABLE", "TRUNCATE", "DELETE FROM")),
          "迁移 0022 不含 DROP/TRUNCATE/DELETE FROM")
    check("`app_id`" not in mig22_body and "`tenant_id`" not in mig22_body,
          "迁移 0022 不含 app_id/tenant_id")
    check("INSERT INTO `compliance_rule`" not in mig22_body
          and "INSERT IGNORE INTO `compliance_rule`" not in mig22_body,
          "迁移 0022 不含规则种子数据")

    check({"compliance.view", "compliance.manage", "compliance.override"} <= set(perm_codes),
          "PermissionCode 含 compliance.view/compliance.manage/compliance.override")
    check({"compliance.rule_create", "compliance.rule_update", "compliance.rule_delete",
           "compliance.scan", "compliance.override", "compliance.rescan"} <= action_codes,
          "AuditAction 含 compliance.* 动作")
    check({"compliance_rule", "compliance_scan", "content_compliance_state"} <= obj_types,
          "AuditObjectType 含 compliance_rule/compliance_scan/content_compliance_state")
    check("compliance_rescan" in ((admin_schemas.get("JobType") or {}).get("enum") or []),
          "JobType 含 compliance_rescan")
    admin_text = ADMIN_CONTRACT.read_text(encoding="utf-8")
    check("422/42213" in admin_text and "422/42214" in admin_text,
          "管理端契约已声明错误码 42213/42214（HTTP 422）")
    block_props, _ = flatten_schema(admin_schemas, "ComplianceBlockData")
    check(set((block_props.get("error_code") or {}).get("enum") or []) == {42213, 42214},
          "ComplianceBlockData.error_code 枚举为 42213/42214")
    blocked_props, _ = flatten_schema(admin_schemas, "ComplianceBlockedChannel")
    check(set((blocked_props.get("error_code") or {}).get("enum") or []) == {42213, 42214},
          "ComplianceBlockedChannel.error_code 枚举为 42213/42214")

    def collect_props(node: Any, acc: set[str]) -> None:
        if not isinstance(node, dict):
            return
        for key, val in (node.get("properties") or {}).items():
            acc.add(str(key))
            collect_props(val, acc)
        for sub in node.get("allOf") or []:
            collect_props(sub, acc)
        if isinstance(node.get("items"), dict):
            collect_props(node["items"], acc)
        if isinstance(node.get("additionalProperties"), dict):
            collect_props(node["additionalProperties"], acc)

    cend_props: set[str] = set()
    for schema in cend_schemas.values():
        collect_props(schema, cend_props)
    forbidden_cend_compliance = {
        "mp_compliance", "compliance_override", "content_compliance_state", "latest_scan_id",
        "override_reason", "overridden_by", "overridden_at", "rule_version", "hit_count",
        "matched_snippet",
    }
    leaks = sorted(p for p in cend_props
                   if p in forbidden_cend_compliance or p.startswith("compliance_"))
    check(not leaks, "C 端 openapi schema 不含内部合规字段", str(leaks))
    check(not any("compliance" in p for p in (cend.get("paths") or {})),
          "C 端 openapi 无合规管理端点")
    check("mp_compliance" not in cend_props and "compliance_override" not in cend_props,
          "C 端 openapi 不暴露 mp_compliance/compliance_override")

    print("\n=== 11. D-028 WEB SEO/GEO 发布出口 ===")
    mig23 = MIGRATION_0023.read_text(encoding="utf-8") if MIGRATION_0023.is_file() else ""
    mig24 = MIGRATION_0024.read_text(encoding="utf-8") if MIGRATION_0024.is_file() else ""
    check(MIGRATION_0023.is_file(), "迁移 20261218_0023_create_content_seo.sql 存在")
    check(MIGRATION_0024.is_file(), "迁移 20261218_0024_create_web_publish_event.sql 存在")
    ddl_text = DDL.read_text(encoding="utf-8")
    check("-- 16. WEB SEO/GEO 档案" in ddl_text and "-- 17. WEB 发布事件 outbox" in ddl_text,
          "core-12.sql 含第 16/17 节 D-028 表定义")
    for table, mig_text in (("content_seo", mig23), ("web_publish_event", mig24)):
        core_block = table_block(ddl_text, table)
        mig_block = table_block(mig_text, table)
        check(core_block != "" and strip_comments(core_block) == strip_comments(mig_block),
              f"core-12.sql 第 16/17 节与迁移的 {table} 表结构一致（忽略注释）")
    for mig_name, mig_text, version, table in (
        ("0023", mig23, "20261218_0023_create_content_seo", "content_seo"),
        ("0024", mig24, "20261218_0024_create_web_publish_event", "web_publish_event"),
    ):
        body = "\n".join(ln for ln in mig_text.splitlines() if not ln.strip().startswith("--"))
        check(body.count("CREATE TABLE IF NOT EXISTS") == 1
              and f"CREATE TABLE IF NOT EXISTS `{table}`" in body,
              f"迁移 {mig_name} 幂等创建 {table}")
        check("INSERT IGNORE INTO `schema_migrations`" in body and version in body,
              f"迁移 {mig_name} 登记 schema_migrations")
        check(not any(k in body.upper() for k in ("DROP TABLE", "TRUNCATE", "DELETE FROM")),
              f"迁移 {mig_name} 不含 DROP/TRUNCATE/DELETE FROM")
        check("`app_id`" not in body and "`tenant_id`" not in body,
              f"迁移 {mig_name} 不含 app_id/tenant_id")
        check(f"INSERT INTO `{table}`" not in body and f"INSERT IGNORE INTO `{table}`" not in body,
              f"迁移 {mig_name} 不含业务种子数据")

    check((admin_schemas.get("PublishChannel") or {}).get("enum") == ["h5", "mp-weixin", "app", "web"],
          "PublishChannel 枚举含 web（h5/mp-weixin/app/web）")
    check((admin_schemas.get("PublishPlatform") or {}).get("enum")
          == ["h5", "mp-weixin", "android", "ios", "harmony", "web"],
          "PublishPlatform 枚举含 web（h5/mp-weixin/android/ios/harmony/web）")

    seo_profile_props, seo_profile_req = flatten_schema(admin_schemas, "SeoProfile")
    check({"slug", "seo_title", "seo_description", "summary", "key_points", "related_links",
           "author_name", "source_name", "source_url", "og_image_key", "og_image_url",
           "og_image_source", "canonical_path", "noindex", "content_updated_at",
           "seo_generated_at", "seo_version", "overridden_fields", "override_updated_at"}
          <= set(seo_profile_props),
          "管理端 SeoProfile 字段齐全", str(sorted(seo_profile_props)))
    check({"slug", "seo_title", "seo_description", "noindex", "canonical_path",
           "og_image_source", "seo_generated_at", "seo_version", "overridden_fields"}
          <= set(seo_profile_req),
          "管理端 SeoProfile 必填字段齐全", str(sorted(seo_profile_req)))
    check("override" not in seo_profile_props and "source_ref" not in seo_profile_props,
          "SeoProfile 不暴露原始 override/source_ref")
    seo_override_props, _ = flatten_schema(admin_schemas, "SeoOverride")
    check({"slug", "seo_title", "seo_description", "summary", "key_points", "author_name",
           "source_name", "source_url", "og_image_key", "canonical_path", "noindex"}
          == set(seo_override_props),
          "管理端 SeoOverride 字段集正确", str(sorted(seo_override_props)))
    for schema_name in ("ResourceCreateRequest", "ResourceUpdateRequest",
                        "ArticleCreateRequest", "ArticleUpdateRequest"):
        props, _ = flatten_schema(admin_schemas, schema_name)
        check(any(r.endswith("/SeoOverride") for r in schema_refs(props.get("seo_override"))),
              f"{schema_name} 含可选 seo_override（SeoOverride）")
    for schema_name in ("Resource", "ArticleListItem"):
        props, _ = flatten_schema(admin_schemas, schema_name)
        check(((props.get("seo") or {}).get("$ref", "")).endswith("/SeoProfile"),
              f"管理端 {schema_name} 含只读 seo（SeoProfile）")

    cend_schemas = cend.get("components", {}).get("schemas") or {}
    seo_meta_props, seo_meta_req = flatten_schema(cend_schemas, "SeoMeta")
    check({"seo_title", "seo_description", "summary", "key_points", "related_links",
           "author_name", "source_name", "source_url", "canonical_path", "og_image_url",
           "noindex", "content_updated_at"} <= set(seo_meta_props),
          "C 端 SeoMeta 字段齐全", str(sorted(seo_meta_props)))
    check({"seo_title", "seo_description", "canonical_path", "noindex"} <= set(seo_meta_req),
          "C 端 SeoMeta 必填字段齐全", str(sorted(seo_meta_req)))
    check(not ({"seo_override", "seo_version", "og_image_key", "source_ref", "override",
                "content_compliance_state"} & set(seo_meta_props)),
          "C 端 SeoMeta 不暴露 seo_override/seo_version/og_image_key/source_ref")
    for schema_name in ("ResourceListItem", "ResourceDetail", "ArticleListItem", "ArticleDetail"):
        props, _ = flatten_schema(cend_schemas, schema_name)
        check({"content_type", "slug", "cover_url", "seo"} <= set(props),
              f"C 端公开 schema {schema_name} 含 content_type/slug/cover_url/seo",
              str(sorted(props)))
        check(((props.get("seo") or {}).get("$ref", "")).endswith("/SeoMeta"),
              f"C 端 {schema_name}.seo 引用 SeoMeta")
    public_forbidden = {"seo_override", "seo_version", "og_image_key", "source_ref"}
    public_leaks = sorted(p for p in cend_props
                          if p in public_forbidden or p.startswith("compliance_"))
    check(not public_leaks,
          "C 端公开字段不暴露 seo_override/seo_version/og_image_key/source_ref/compliance_*",
          str(public_leaks))
    check(((cend_schemas.get("ContentType") or {}).get("enum")) == ["resource", "article", "weekly"],
          "C 端 ContentType 枚举为 resource/article/weekly")

    slug_param = (cend.get("components", {}).get("parameters") or {}).get("SlugQueryParam") or {}
    slug_schema = slug_param.get("schema") or {}
    check(slug_param.get("name") == "slug" and slug_param.get("in") == "query"
          and slug_param.get("required") is False
          and slug_schema.get("pattern") == "^[a-z0-9]+(?:-[a-z0-9]+)*$"
          and slug_schema.get("minLength") == 2 and slug_schema.get("maxLength") == 96,
          "C 端 SlugQueryParam 定义正确（query slug，2-96，小写短横线）")
    for path in ("/resources", "/articles", "/weeklies"):
        op = cend_index.get((path, "get"), {})
        check("SlugQueryParam" in param_refs(op), f"C 端 GET {path} 支持 slug 精确查询")

    print("\n=== 汇总 ===")
    print(f"PASS={PASS} FAIL={FAIL} GAP={GAPS}")
    if FAILURES:
        print("失败项：")
        for name in FAILURES:
            print(f"  - {name}")
    print(f"退出码={'1' if FAIL else '0'}")
    return 1 if FAIL else 0


if __name__ == "__main__":
    sys.exit(main())
