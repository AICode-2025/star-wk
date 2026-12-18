#!/usr/bin/env python3
"""契约 ↔ 路由对账脚本（不依赖 PyYAML / PHP / 网络，仅用 Python 3 标准库）。

用途：作为删除契约 `x-status` 元数据的前置工具，按「HTTP 方法 + 归一化路径」
比较两份契约与 `server/route/app.php` 的实际路由声明，输出三类结果：
  1) contract_only ：契约有、路由无
  2) route_only    ：路由有、契约无
  3) matched       ：两侧都有

输入：
  - contracts/admin.yaml（管理端契约，路径前缀取 servers[0].url，即 /adminapi）
  - openapi.yaml（C 端契约，路径前缀取 servers[0].url，即 /api）
  - server/route/app.php（ThinkPHP 路由声明）

归一化规则：
  - 路径参数：契约 `{id}`、路由 `<id>`、` :id` 均归一为 `{}` 后比较；
    展示路径统一转为 `{name}` 形式。
  - 前缀：契约按 servers[0].url 补前缀；路由按 `Route::group('...')` 补分组前缀。
  - 方法：统一大写；`Route::rule(..., 'PATCH')` 取第三个参数。
  - 尾部斜杠去除（根路径除外）。

辅助检查（不改变三类归属）：
  - 解析路由 handler（如 `\\app\\api\\controller\\Resource@show`），检查对应
    控制器文件与方法是否存在；缺失计入 controller_missing 并使退出码非 0。

退出码：
  0 = 无缺口（contract_only、route_only、controller_missing 均为空）
  1 = 存在缺口
  2 = 输入/解析错误

用法：
  python3 server/tests/contract_route_audit.py                 # 默认输出 JSON
  python3 server/tests/contract_route_audit.py --format text   # 人类可读摘要
  详细说明见 server/tests/README.md。
"""
from __future__ import annotations

import argparse
import json
import re
import sys
from pathlib import Path
from urllib.parse import urlsplit

CONTRACT_METHODS = ("get", "put", "post", "delete", "options", "head", "patch", "trace")
ROUTE_METHOD_CALLS = {"get", "put", "post", "delete", "options", "head", "patch", "any", "rule"}

PLACEHOLDER_DISPLAY_RE = re.compile(r"<([^/<>]+)>|(?<=/):([A-Za-z_][A-Za-z0-9_]*)")
PLACEHOLDER_MATCH_RE = re.compile(r"\{[^/{}]+\}|<[^/<>]+>|(?<=/):[A-Za-z_][A-Za-z0-9_]*")


def read_text(path: Path) -> str:
    return path.read_text(encoding="utf-8")


def clean_scalar(raw: str) -> str:
    """去掉行内注释与首尾引号（仅用于 info.version / servers.url / operation 字段）。"""
    value = raw.strip()
    if value and value[0] in ("'", '"'):
        quote = value[0]
        end = value.find(quote, 1)
        if end != -1:
            return value[1:end]
    value = re.split(r"\s+#", value, maxsplit=1)[0].strip()
    if len(value) >= 2 and value[0] == value[-1] and value[0] in ("'", '"'):
        value = value[1:-1]
    return value


def normalize_prefix(raw: str) -> str:
    value = (raw or "").strip()
    if value.startswith(("http://", "https://")):
        value = urlsplit(value).path
    value = "/" + value.strip("/") if value.strip("/") else ""
    return value


def ensure_leading_slash(path: str) -> str:
    value = path.strip()
    if not value.startswith("/"):
        value = "/" + value
    return value


def strip_trailing_slash(path: str) -> str:
    return path.rstrip("/") or "/"


def display_path(path: str) -> str:
    """统一参数占位符写法为 `{name}`，并处理首尾斜杠。"""
    value = ensure_leading_slash(path)
    value = PLACEHOLDER_DISPLAY_RE.sub(lambda m: "{" + (m.group(1) or m.group(2)) + "}", value)
    return strip_trailing_slash(value)


def match_path(path: str) -> str:
    """忽略参数名、只保留路径形状的匹配键。"""
    value = display_path(path)
    return PLACEHOLDER_MATCH_RE.sub("{}", value)


def join_contract_path(prefix: str, path: str) -> str:
    path = display_path(path)
    if not prefix or prefix == "/":
        return path
    if path == "/":
        return prefix
    return strip_trailing_slash(prefix + path)


def join_route_path(prefix: str, path: str) -> str:
    parts = []
    for chunk in (prefix, path):
        cleaned = chunk.strip().strip("/")
        if cleaned:
            parts.append(cleaned)
    return "/" + "/".join(parts)


def parse_contract(path: Path) -> dict:
    """解析契约中对账所需的字段：info.version、servers[0].url、paths/operations。"""
    lines = read_text(path).splitlines()

    version = ""
    in_info = False
    for line in lines:
        if line.startswith("info:"):
            in_info = True
            continue
        if in_info and line and not line.startswith(" "):
            break
        if in_info:
            m = re.match(r"^  version:\s*(.+?)\s*$", line)
            if m:
                version = clean_scalar(m.group(1))
                break

    prefix_raw = ""
    in_servers = False
    for line in lines:
        if line.startswith("servers:"):
            in_servers = True
            continue
        if in_servers and line and not line.startswith(" "):
            break
        if in_servers:
            m = re.match(r"^\s*-\s+url:\s*(.+?)\s*$", line)
            if m:
                prefix_raw = clean_scalar(m.group(1))
                break
    prefix = normalize_prefix(prefix_raw)

    operations = []
    path_count = 0
    in_paths = False
    cur_path = None
    cur_op = None
    path_re = re.compile(r"""^  (['"]?)(/[^'"]*)\1:\s*(?:#.*)?$""")
    method_re = re.compile(
        r"^    (" + "|".join(CONTRACT_METHODS) + r"):\s*(?:#.*)?$", re.IGNORECASE
    )
    opid_re = re.compile(r"^      operationId:\s*(.+?)\s*$")
    status_re = re.compile(r"^      x-status:\s*(.+?)\s*$")

    for line in lines:
        if not in_paths:
            if re.match(r"^paths:\s*(?:#.*)?$", line):
                in_paths = True
            continue

        stripped = line.strip()
        if line and not line.startswith(" ") and not stripped.startswith("#"):
            break
        if not stripped or stripped.startswith("#"):
            continue

        m = path_re.match(line)
        if m:
            cur_path = m.group(2)
            path_count += 1
            cur_op = None
            continue

        # 路径项下 4 空格缩进的键：方法或路径级字段
        if line.startswith("    ") and not line.startswith("     "):
            m = method_re.match(line)
            if m and cur_path is not None:
                cur_op = {
                    "method": m.group(1).upper(),
                    "contract_path": cur_path,
                    "full_path": join_contract_path(prefix, cur_path),
                    "match_path": match_path(join_contract_path(prefix, cur_path)),
                    "operation_id": "",
                    "x_status": None,
                }
                operations.append(cur_op)
            else:
                cur_op = None
            continue

        if cur_op is not None and line.startswith("      ") and not line.startswith("       "):
            m = opid_re.match(line)
            if m:
                cur_op["operation_id"] = clean_scalar(m.group(1))
                continue
            m = status_re.match(line)
            if m:
                cur_op["x_status"] = clean_scalar(m.group(1))

    return {
        "path": str(path),
        "version": version,
        "prefix": prefix,
        "path_count": path_count,
        "operations": operations,
    }


def strip_php_comments(text: str) -> str:
    text = re.sub(r"/\*.*?\*/", "", text, flags=re.S)
    text = re.sub(r"(?m)//.*$", "", text)
    return text


def find_matching(text: str, start: int, open_ch: str, close_ch: str) -> int:
    depth = 0
    for idx in range(start, len(text)):
        char = text[idx]
        if char == open_ch:
            depth += 1
        elif char == close_ch:
            depth -= 1
            if depth == 0:
                return idx
    raise ValueError(f"未找到匹配的 {open_ch}{close_ch}（起始位置 {start}）")


def split_top_level_args(call: str) -> list[str]:
    args: list[str] = []
    buf: list[str] = []
    depth = 0
    quote = None
    i = 0
    while i < len(call):
        char = call[i]
        if quote:
            buf.append(char)
            if char == "\\" and i + 1 < len(call):
                buf.append(call[i + 1])
                i += 2
                continue
            if char == quote:
                quote = None
        else:
            if char in ("'", '"'):
                quote = char
                buf.append(char)
            elif char in "([{":
                depth += 1
                buf.append(char)
            elif char in ")]}":
                depth -= 1
                buf.append(char)
            elif char == "," and depth == 0:
                args.append("".join(buf).strip())
                buf = []
            else:
                buf.append(char)
        i += 1
    if buf or args:
        args.append("".join(buf).strip())
    return args


def unquote_literal(arg: str):
    arg = arg.strip()
    if len(arg) >= 2 and arg[0] in ("'", '"') and arg[-1] == arg[0]:
        return arg[1:-1]
    return None


def parse_route_file(path: Path) -> list[dict]:
    text = strip_php_comments(read_text(path))
    routes: list[dict] = []
    route_call_re = re.compile(r"Route::([A-Za-z_][A-Za-z0-9_]*)\s*\(")
    group_re = re.compile(
        r"\s*['\"]([^'\"]+)['\"]\s*,\s*(?:static\s+)?function\s*\([^)]*\)\s*"
        r"(?:use\s*\([^)]*\)\s*)?\{",
        re.S,
    )

    def scan(chunk: str, prefix: str) -> None:
        pos = 0
        while True:
            m = route_call_re.search(chunk, pos)
            if not m:
                break
            name = m.group(1)
            name_lower = name.lower()
            paren_open = m.end() - 1
            paren_close = find_matching(chunk, paren_open, "(", ")")
            call = chunk[paren_open + 1 : paren_close]

            if name_lower == "group":
                gm = group_re.match(call)
                if gm:
                    brace_open = paren_open + 1 + gm.end() - 1
                    brace_close = find_matching(chunk, brace_open, "{", "}")
                    inner = chunk[brace_open + 1 : brace_close]
                    inner_prefix = (prefix + "/" + gm.group(1)) if prefix else gm.group(1)
                    scan(inner, inner_prefix)
                    pos = brace_close + 1
                    continue
            elif name_lower in ROUTE_METHOD_CALLS:
                args = split_top_level_args(call)
                if len(args) >= 2:
                    raw_path = unquote_literal(args[0])
                    handler = unquote_literal(args[1])
                    if raw_path is not None and handler is not None:
                        methods: list[str] = []
                        if name_lower == "rule":
                            if len(args) >= 3:
                                for literal in re.findall(r"['\"]([^'\"]+)['\"]", args[2]):
                                    for part in re.split(r"[|,]", literal):
                                        if part.strip():
                                            methods.append(part.strip().upper())
                        elif name_lower == "any":
                            methods = ["GET", "POST", "PUT", "PATCH", "DELETE", "OPTIONS", "HEAD"]
                        else:
                            methods = [name_lower.upper()]

                        full_path = display_path(join_route_path(prefix, raw_path))
                        for method in methods:
                            routes.append(
                                {
                                    "method": method,
                                    "route_path": raw_path,
                                    "full_path": full_path,
                                    "match_path": match_path(full_path),
                                    "handler": handler,
                                }
                            )
            pos = paren_close + 1

    scan(text, "")
    return routes


def check_controller(handler: str, repo: Path) -> tuple[bool, str, str]:
    """检查 handler 指向的控制器文件与方法是否存在。返回 (ok, 相对文件路径, 原因)。"""
    if "@" not in handler:
        return False, "", "handler 非 Controller@method 形式"
    class_part, method = handler.rsplit("@", 1)
    namespace = class_part.lstrip("\\")
    if not namespace or not method:
        return False, "", "handler 无法解析类或方法名"
    file_path = repo / "server" / (namespace.replace("\\", "/") + ".php")
    try:
        rel_path = str(file_path.relative_to(repo))
    except ValueError:
        rel_path = str(file_path)
    if not file_path.is_file():
        return False, rel_path, "控制器文件不存在"
    file_text = read_text(file_path)
    pattern = re.compile(r"\bfunction\s+" + re.escape(method) + r"\s*\(", re.IGNORECASE)
    if not pattern.search(file_text):
        return False, rel_path, f"方法 {method} 未在控制器文件中定义"
    return True, rel_path, ""


def build_route_entries(routes: list[dict], repo: Path) -> list[dict]:
    entries = []
    for route in routes:
        ok, controller_file, reason = check_controller(route["handler"], repo)
        entry = dict(route)
        entry["controller_file"] = controller_file
        entry["controller_ok"] = ok
        entry["controller_reason"] = reason
        entries.append(entry)
    return entries


def count_x_status(operations: list[dict]) -> dict:
    counts = {"present": 0, "implemented": 0, "planned": 0, "other": 0, "missing": 0}
    for op in operations:
        status = op.get("x_status")
        if status is None:
            counts["missing"] += 1
            continue
        counts["present"] += 1
        if status in ("implemented", "planned"):
            counts[status] += 1
        else:
            counts["other"] += 1
    return counts


def audit(repo: Path, admin_contract_path: Path, c_contract_path: Path, route_path: Path) -> dict:
    admin = parse_contract(admin_contract_path)
    cend = parse_contract(c_contract_path)
    for op in admin["operations"]:
        op["source"] = "admin"
    for op in cend["operations"]:
        op["source"] = "cend"

    contract_ops = admin["operations"] + cend["operations"]
    route_entries = build_route_entries(parse_route_file(route_path), repo)

    contract_by_key: dict[str, list[dict]] = {}
    for op in contract_ops:
        key = f"{op['method']} {op['match_path']}"
        contract_by_key.setdefault(key, []).append(op)

    route_by_key: dict[str, list[dict]] = {}
    for entry in route_entries:
        key = f"{entry['method']} {entry['match_path']}"
        route_by_key.setdefault(key, []).append(entry)

    contract_only = []
    matched = []
    route_only = []
    controller_missing = []

    for key, ops in contract_by_key.items():
        routes_for_key = route_by_key.get(key)
        if not routes_for_key:
            for op in ops:
                contract_only.append(
                    {
                        "source": op["source"],
                        "method": op["method"],
                        "path": op["full_path"],
                        "contract_path": op["contract_path"],
                        "operation_id": op["operation_id"],
                        "x_status": op["x_status"],
                    }
                )
            continue
        route = routes_for_key[0]
        for op in ops:
            entry = {
                "source": op["source"],
                "method": op["method"],
                "path": op["full_path"],
                "contract_path": op["contract_path"],
                "route_path": route["full_path"],
                "operation_id": op["operation_id"],
                "x_status": op["x_status"],
                "handler": route["handler"],
                "controller_file": route["controller_file"],
                "controller_ok": route["controller_ok"],
            }
            matched.append(entry)
            if not route["controller_ok"]:
                controller_missing.append(
                    {
                        "source": op["source"],
                        "method": op["method"],
                        "path": op["full_path"],
                        "operation_id": op["operation_id"],
                        "handler": route["handler"],
                        "controller_file": route["controller_file"],
                        "reason": route["controller_reason"],
                    }
                )

    for key, entries in route_by_key.items():
        if key in contract_by_key:
            # 重复路由仍检查控制器方法；仅第一条参与 matched 展示
            for duplicate in entries[1:]:
                if not duplicate["controller_ok"]:
                    controller_missing.append(
                        {
                            "source": "",
                            "method": duplicate["method"],
                            "path": duplicate["full_path"],
                            "operation_id": "",
                            "handler": duplicate["handler"],
                            "controller_file": duplicate["controller_file"],
                            "reason": duplicate["controller_reason"],
                        }
                    )
            continue
        for entry in entries:
            route_only.append(
                {
                    "method": entry["method"],
                    "path": entry["full_path"],
                    "route_path": entry["route_path"],
                    "handler": entry["handler"],
                    "controller_file": entry["controller_file"],
                    "controller_ok": entry["controller_ok"],
                }
            )
            if not entry["controller_ok"]:
                controller_missing.append(
                    {
                        "source": "",
                        "method": entry["method"],
                        "path": entry["full_path"],
                        "operation_id": "",
                        "handler": entry["handler"],
                        "controller_file": entry["controller_file"],
                        "reason": entry["controller_reason"],
                    }
                )

    contract_only.sort(key=lambda x: (x["source"], x["method"], x["path"]))
    route_only.sort(key=lambda x: (x["method"], x["path"]))
    matched.sort(key=lambda x: (x["source"], x["method"], x["path"]))
    controller_missing.sort(key=lambda x: (x["method"], x["path"]))

    duplicate_routes = [
        {
            "method": entries[0]["method"],
            "path": entries[0]["full_path"],
            "count": len(entries),
        }
        for entries in route_by_key.values()
        if len(entries) > 1
    ]
    duplicate_contract = [
        {
            "key": key,
            "operations": [
                {"source": op["source"], "operation_id": op["operation_id"]} for op in ops
            ],
        }
        for key, ops in contract_by_key.items()
        if len(ops) > 1
    ]

    per_source = {}
    for source, contract in (("admin", admin), ("cend", cend)):
        source_ops = [op for op in contract_ops if op["source"] == source]
        per_source[source] = {
            "contract": str(contract["path"]),
            "version": contract["version"],
            "prefix": contract["prefix"],
            "paths": contract["path_count"],
            "operations": len(source_ops),
            "x_status_counts": count_x_status(source_ops),
            "matched": sum(1 for item in matched if item["source"] == source),
            "contract_only": sum(1 for item in contract_only if item["source"] == source),
        }

    gaps_total = len(contract_only) + len(route_only) + len(controller_missing)
    return {
        "inputs": {
            "repo": str(repo),
            "admin_contract": str(admin_contract_path),
            "c_contract": str(c_contract_path),
            "routes": str(route_path),
        },
        "per_source": per_source,
        "summary": {
            "contract_operations": len(contract_ops),
            "route_operations": len(route_entries),
            "matched": len(matched),
            "contract_only": len(contract_only),
            "route_only": len(route_only),
            "controller_missing": len(controller_missing),
            "duplicate_routes": len(duplicate_routes),
            "duplicate_contract": len(duplicate_contract),
            "gaps_total": gaps_total,
        },
        "contract_only": contract_only,
        "route_only": route_only,
        "matched": matched,
        "controller_missing": controller_missing,
        "duplicate_routes": duplicate_routes,
        "duplicate_contract": duplicate_contract,
    }


def format_text(result: dict) -> str:
    lines = ["== 契约与路由对账 =="]
    for source, label in (("admin", "管理端"), ("cend", "C 端")):
        info = result["per_source"][source]
        xc = info["x_status_counts"]
        lines.append(
            f"{label}: {info['paths']} path / {info['operations']} op"
            f"（版本 {info['version'] or '-'}，前缀 {info['prefix'] or '-'}，"
            f"x-status implemented={xc['implemented']} / planned={xc['planned']}）"
        )
    s = result["summary"]
    lines.append(
        f"路由: {s['route_operations']} 条 | 匹配: {s['matched']} | "
        f"契约有路由无: {s['contract_only']} | 路由有契约无: {s['route_only']} | "
        f"控制器方法缺失: {s['controller_missing']}"
    )

    def section(title: str, rows: list[dict], formatter) -> None:
        lines.append("")
        lines.append(f"-- {title}（{len(rows)}）--")
        if not rows:
            lines.append("（无）")
            return
        for row in rows:
            lines.append(formatter(row))

    section(
        "1. 契约有、路由无",
        result["contract_only"],
        lambda r: (
            f"[{r['source']}] {r['method']} {r['path']} "
            f"({r['operation_id'] or '-'}, x-status={r['x_status'] or '-'})"
        ),
    )
    section(
        "2. 路由有、契约无",
        result["route_only"],
        lambda r: (
            f"{r['method']} {r['path']} -> {r['handler']}"
            + ("" if r["controller_ok"] else f" [控制器缺失: {r['controller_file']}]")
        ),
    )
    section(
        "3. 控制器方法缺失",
        result["controller_missing"],
        lambda r: f"{r['method']} {r['path']} -> {r['handler']}（{r['reason']}）",
    )
    return "\n".join(lines)


def main(argv: list[str] | None = None) -> int:
    default_repo = Path(__file__).resolve().parents[2]
    parser = argparse.ArgumentParser(
        description="契约与 server/route/app.php 路由对账（x-status 删除后仍可独立判断缺口）"
    )
    parser.add_argument("--repo", type=Path, default=default_repo, help="仓库根目录")
    parser.add_argument(
        "--admin-contract",
        type=Path,
        default=None,
        help="管理端契约路径（默认 contracts/admin.yaml）",
    )
    parser.add_argument(
        "--c-contract", type=Path, default=None, help="C 端契约路径（默认 openapi.yaml）"
    )
    parser.add_argument(
        "--routes", type=Path, default=None, help="路由文件（默认 server/route/app.php）"
    )
    parser.add_argument(
        "--format", choices=("json", "text"), default="json", help="输出格式（默认 json）"
    )
    args = parser.parse_args(argv)

    repo = args.repo.resolve()
    admin_contract = (
        args.admin_contract.resolve()
        if args.admin_contract
        else (repo / "contracts" / "admin.yaml")
    )
    c_contract = args.c_contract.resolve() if args.c_contract else (repo / "openapi.yaml")
    route_path = args.routes.resolve() if args.routes else (repo / "server/route/app.php")

    missing = [str(p) for p in (admin_contract, c_contract, route_path) if not p.is_file()]
    if missing:
        print(f"输入文件不存在: {', '.join(missing)}", file=sys.stderr)
        return 2

    try:
        result = audit(repo, admin_contract, c_contract, route_path)
    except Exception as exc:  # 解析/匹配异常统一按输入错误处理
        print(f"对账失败: {exc}", file=sys.stderr)
        return 2

    if args.format == "json":
        print(json.dumps(result, ensure_ascii=False, indent=2))
    else:
        print(format_text(result))
    return 1 if result["summary"]["gaps_total"] > 0 else 0


if __name__ == "__main__":
    sys.exit(main())
