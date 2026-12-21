#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""从 server/database/migrations/*.sql 累积解析出最终期望结构（纯 Python 3 标准库）。

输出两份 TSV（无表头）：
1) 列级 TSV：table, column, type, nullable, default, charset, collation, extra, comment
2) 索引 TSV：table, index, seq, column, non_unique

设计目标是与 live_schema.sql 从 information_schema.COLUMNS / STATISTICS
导出的 TSV 完全同格式，供 diff_schema.py 比对。
"""

from __future__ import annotations

import argparse
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]

CHAR_TYPES = {
    "char",
    "varchar",
    "tinytext",
    "text",
    "mediumtext",
    "longtext",
    "enum",
    "set",
}

DDL_STRING_RE = re.compile(
    r"^\s*(ALTER\s+TABLE|CREATE\s+TABLE|CREATE\s+(?:UNIQUE\s+)?INDEX|DROP\s+INDEX)\b",
    re.IGNORECASE,
)


def remove_comments(sql: str) -> str:
    """去掉 -- / # 行注释与 /* */ 块注释，保留字符串与反引号内容。"""
    out: list[str] = []
    i = 0
    n = len(sql)
    quote: str | None = None
    while i < n:
        ch = sql[i]
        if quote:
            out.append(ch)
            if ch == "\\" and quote in ("'", '"'):
                if i + 1 < n:
                    out.append(sql[i + 1])
                    i += 2
                    continue
            elif ch == quote:
                if i + 1 < n and sql[i + 1] == quote:
                    out.append(sql[i + 1])
                    i += 2
                    continue
                quote = None
            i += 1
            continue
        if ch in ("'", '"', "`"):
            quote = ch
            out.append(ch)
            i += 1
            continue
        if ch == "-" and i + 1 < n and sql[i + 1] == "-" and (
            i + 2 >= n or sql[i + 2] in " \t\r\n"
        ):
            while i < n and sql[i] != "\n":
                i += 1
            continue
        if ch == "#":
            while i < n and sql[i] != "\n":
                i += 1
            continue
        if ch == "/" and i + 1 < n and sql[i + 1] == "*":
            i += 2
            while i + 1 < n and not (sql[i] == "*" and sql[i + 1] == "/"):
                i += 1
            i += 2
            continue
        out.append(ch)
        i += 1
    return "".join(out)


def split_statements(sql: str) -> list[str]:
    stmts: list[str] = []
    buf: list[str] = []
    i = 0
    n = len(sql)
    quote: str | None = None
    while i < n:
        ch = sql[i]
        if quote:
            buf.append(ch)
            if ch == "\\" and quote in ("'", '"'):
                if i + 1 < n:
                    buf.append(sql[i + 1])
                    i += 2
                    continue
            elif ch == quote:
                if i + 1 < n and sql[i + 1] == quote:
                    buf.append(sql[i + 1])
                    i += 2
                    continue
                quote = None
            i += 1
            continue
        if ch in ("'", '"', "`"):
            quote = ch
            buf.append(ch)
            i += 1
            continue
        if ch == ";":
            s = "".join(buf).strip()
            if s:
                stmts.append(s)
            buf = []
            i += 1
            continue
        buf.append(ch)
        i += 1
    s = "".join(buf).strip()
    if s:
        stmts.append(s)
    return stmts


def split_top_level(s: str, sep: str = ",") -> list[str]:
    parts: list[str] = []
    buf: list[str] = []
    depth = 0
    quote: str | None = None
    i = 0
    n = len(s)
    while i < n:
        ch = s[i]
        if quote:
            buf.append(ch)
            if ch == "\\" and quote in ("'", '"'):
                if i + 1 < n:
                    buf.append(s[i + 1])
                    i += 2
                    continue
            elif ch == quote:
                if i + 1 < n and s[i + 1] == quote:
                    buf.append(s[i + 1])
                    i += 2
                    continue
                quote = None
            i += 1
            continue
        if ch in ("'", '"', "`"):
            quote = ch
            buf.append(ch)
            i += 1
            continue
        if ch == "(":
            depth += 1
            buf.append(ch)
            i += 1
            continue
        if ch == ")":
            depth -= 1
            buf.append(ch)
            i += 1
            continue
        if ch == sep and depth == 0:
            part = "".join(buf).strip()
            if part:
                parts.append(part)
            buf = []
            i += 1
            continue
        buf.append(ch)
        i += 1
    part = "".join(buf).strip()
    if part:
        parts.append(part)
    return parts


def read_quoted(s: str, pos: int) -> tuple[str, int]:
    """读取单引号字符串，支持 '' 与反斜杠转义，返回 (解码值, 新位置)。"""
    if pos >= len(s) or s[pos] != "'":
        raise ValueError("expected single quote")
    pos += 1
    out: list[str] = []
    n = len(s)
    while pos < n:
        ch = s[pos]
        if ch == "\\" and pos + 1 < n:
            nxt = s[pos + 1]
            mapping = {"n": "\n", "t": "\t", "r": "\r", "0": "\0"}
            out.append(mapping.get(nxt, nxt))
            pos += 2
            continue
        if ch == "'":
            if pos + 1 < n and s[pos + 1] == "'":
                out.append("'")
                pos += 2
                continue
            return "".join(out), pos + 1
        out.append(ch)
        pos += 1
    return "".join(out), pos


def extract_string_literals(s: str) -> list[str]:
    lits: list[str] = []
    i = 0
    n = len(s)
    quote: str | None = None
    while i < n:
        ch = s[i]
        if quote:
            if ch == "\\" and quote == "'":
                i += 2
                continue
            if ch == quote:
                if i + 1 < n and s[i + 1] == quote:
                    i += 2
                    continue
                quote = None
            i += 1
            continue
        if ch == "'":
            val, new_pos = read_quoted(s, i)
            lits.append(val)
            i = new_pos
            continue
        if ch in ('"', "`"):
            quote = ch
        i += 1
    return lits


def find_matching_paren(s: str, open_pos: int) -> int:
    """给定 s[open_pos] == '('，返回匹配的 ')' 下标（尊重引号/反引号）。"""
    depth = 0
    i = open_pos
    n = len(s)
    quote: str | None = None
    while i < n:
        ch = s[i]
        if quote:
            if ch == "\\" and quote in ("'", '"'):
                i += 2
                continue
            if ch == quote:
                if i + 1 < n and s[i + 1] == quote:
                    i += 2
                    continue
                quote = None
            i += 1
            continue
        if ch in ("'", '"', "`"):
            quote = ch
            i += 1
            continue
        if ch == "(":
            depth += 1
        elif ch == ")":
            depth -= 1
            if depth == 0:
                return i
        i += 1
    raise ValueError("unbalanced parentheses")


def normalize_type(raw: str) -> str:
    t = re.sub(r"\s+", " ", raw.strip().lower())
    t = re.sub(r"\s*([(),])\s*", r"\1", t)
    return t


def canonical_generated_expr(expr: str) -> str:
    s = expr.lower()
    s = s.replace("`", "")
    s = s.replace("_utf8mb4", "").replace("_ascii", "")
    s = re.sub(r"\s+", "", s)
    s = s.replace("(", "").replace(")", "")
    return s


def parse_index_columns(text: str) -> list[str]:
    start = text.find("(")
    if start < 0:
        raise ValueError(f"index has no column list: {text}")
    end = find_matching_paren(text, start)
    inner = text[start + 1 : end]
    cols: list[str] = []
    for part in split_top_level(inner):
        p = part.strip()
        m = re.match(r"^`([^`]+)`", p)
        if m:
            cols.append(m.group(1))
            continue
        m = re.match(r"^([A-Za-z0-9_]+)", p)
        if m:
            cols.append(m.group(1))
    if not cols:
        raise ValueError(f"index has empty column list: {text}")
    return cols


def parse_index_name(text: str, default: str | None = None) -> str:
    # 去掉前导类型关键字后抓取反引号或标识符
    stripped = re.sub(
        r"^(?:UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?(?:KEY|INDEX)\s+", "", text.strip(), flags=re.I
    )
    if stripped != text.strip():
        m = re.match(r"^`([^`]+)`", stripped)
        if m:
            return m.group(1)
        m = re.match(r"^([A-Za-z0-9_]+)", stripped)
        if m:
            return m.group(1)
    if default is not None:
        return default
    m = re.search(r"`([^`]+)`", text)
    if m:
        return m.group(1)
    raise ValueError(f"cannot parse index name: {text}")


class SchemaBuilder:
    def __init__(self) -> None:
        self.tables: dict[str, dict] = {}
        self.unparsed: list[tuple[str, str]] = []
        self.current_file = "<memory>"

    def warn(self, msg: str, snippet: str = "") -> None:
        one_line = re.sub(r"\s+", " ", snippet).strip()
        if len(one_line) > 160:
            one_line = one_line[:157] + "..."
        self.unparsed.append((self.current_file, f"{msg}: {one_line}" if one_line else msg))

    def new_column(
        self,
        table: str,
        name: str,
        type_raw: str,
        rest: str,
        table_charset: str,
        table_collation: str,
    ) -> dict:
        ctype = normalize_type(type_raw)
        nullable = True
        default_specified = False
        default_val = "-"
        charset: str | None = None
        collation: str | None = None
        auto_increment = False
        on_update: str | None = None
        has_ct_default = False
        generated_extra: str | None = None
        comment = ""
        pos = 0
        n = len(rest)
        while pos < n:
            while pos < n and rest[pos].isspace():
                pos += 1
            if pos >= n:
                break
            segment = rest[pos:]
            m = re.match(r"NOT\s+NULL\b", segment, re.I)
            if m:
                nullable = False
                pos += m.end()
                continue
            m = re.match(r"NULL\b", segment, re.I)
            if m:
                nullable = True
                pos += m.end()
                continue
            m = re.match(r"DEFAULT\b\s*", segment, re.I)
            if m:
                pos += m.end()
                default_specified = True
                if pos < n and rest[pos] == "'":
                    val, pos = read_quoted(rest, pos)
                    default_val = "''" if val == "" else val
                else:
                    tail = rest[pos:]
                    m2 = re.match(r"\([^)]*\)", tail)
                    if m2:
                        default_val = m2.group(0)
                        pos += m2.end()
                        continue
                    m2 = re.match(r"CURRENT_TIMESTAMP(?:\(\d+\))?", tail, re.I)
                    if m2:
                        default_val = m2.group(0).upper()
                        has_ct_default = True
                        pos += m2.end()
                        continue
                    m2 = re.match(r"[+-]?\d+(?:\.\d+)?", tail)
                    if m2:
                        default_val = m2.group(0)
                        pos += m2.end()
                        continue
                    m2 = re.match(r"[A-Za-z0-9_]+(?:\([^)]*\))?", tail)
                    if m2:
                        token = m2.group(0)
                        default_val = "NULL" if token.upper() == "NULL" else token
                        pos += m2.end()
                        continue
                    default_val = "''"
                continue
            m = re.match(r"CHARACTER\s+SET\s+([A-Za-z0-9_]+)", segment, re.I)
            if m:
                charset = m.group(1).lower()
                pos += m.end()
                continue
            m = re.match(r"COLLATE\s+([A-Za-z0-9_]+)", segment, re.I)
            if m:
                collation = m.group(1).lower()
                pos += m.end()
                continue
            m = re.match(r"AUTO_INCREMENT\b", segment, re.I)
            if m:
                auto_increment = True
                pos += m.end()
                continue
            m = re.match(r"COMMENT\s*", segment, re.I)
            if m:
                pos += m.end()
                if pos < n and rest[pos] == "'":
                    comment, pos = read_quoted(rest, pos)
                continue
            m = re.match(r"ON\s+UPDATE\s+(CURRENT_TIMESTAMP(?:\(\d+\))?)", segment, re.I)
            if m:
                on_update = "on update " + m.group(1).upper()
                pos += m.end()
                continue
            m = re.match(r"GENERATED\s+ALWAYS\s+AS\s*\(", segment, re.I)
            if m:
                open_pos = pos + m.end() - 1
                close_pos = find_matching_paren(rest, open_pos)
                expr = rest[open_pos + 1 : close_pos]
                pos = close_pos + 1
                kind = "VIRTUAL"
                m2 = re.match(r"\s*(STORED|VIRTUAL)\b", rest[pos:], re.I)
                if m2:
                    kind = m2.group(1).upper()
                    pos += m2.end()
                generated_extra = f"{kind} GENERATED:{canonical_generated_expr(expr)}"
                continue
            m = re.match(r"AFTER\s+`?[A-Za-z0-9_]+`?", segment, re.I)
            if m:
                pos += m.end()
                continue
            m = re.match(r"FIRST\b", segment, re.I)
            if m:
                pos += m.end()
                continue
            m = re.match(r"PRIMARY\s+KEY\b", segment, re.I)
            if m:
                pos += m.end()
                continue
            m = re.match(r"UNIQUE(?:\s+KEY)?\b", segment, re.I)
            if m:
                pos += m.end()
                continue
            m = re.match(r"CHECK\s*\(", segment, re.I)
            if m:
                open_pos = pos + m.end() - 1
                close_pos = find_matching_paren(rest, open_pos)
                pos = close_pos + 1
                continue
            m = re.match(r"COLUMN_FORMAT\s+\w+", segment, re.I)
            if m:
                pos += m.end()
                continue
            m = re.match(r"STORAGE\s+\w+", segment, re.I)
            if m:
                pos += m.end()
                continue
            # 未识别 token：跳过，避免死循环
            m = re.match(r"\S+", segment)
            if m:
                pos += m.end()
                continue
            break

        if not default_specified:
            if nullable:
                default_val = "NULL"
            else:
                default_val = "-"

        base_type = re.split(r"[\s(]", ctype, maxsplit=1)[0]
        if charset is None and collation is None:
            if base_type in CHAR_TYPES:
                charset = table_charset
                collation = table_collation
            else:
                charset = "-"
                collation = "-"
        else:
            if charset is None:
                charset = table_charset if base_type in CHAR_TYPES else "-"
            if collation is None:
                collation = table_collation if base_type in CHAR_TYPES else "-"

        extra_parts: list[str] = []
        if generated_extra is not None:
            extra_parts.append(generated_extra)
        else:
            if has_ct_default:
                extra_parts.append("DEFAULT_GENERATED")
            if auto_increment:
                extra_parts.append("auto_increment")
            if on_update:
                extra_parts.append(on_update)
        extra = " ".join(extra_parts) if extra_parts else "-"

        return {
            "table": table,
            "column": name,
            "type": ctype,
            "nullable": "YES" if nullable else "NO",
            "default": default_val,
            "charset": charset,
            "collation": collation,
            "extra": extra,
            "comment": comment if comment != "" else "-",
        }

    def parse_column_item(self, item: str, table: str) -> dict:
        m = re.match(r"^`([^`]+)`\s+(.*)$", item, re.S)
        if not m:
            raise ValueError(f"column definition missing backticked name: {item[:80]}")
        name = m.group(1)
        rest = m.group(2).strip()
        mt = re.match(
            r"^([A-Za-z]+(?:\s+(?:UNSIGNED|ZEROFILL))*\s*(?:\([^)]*\))?)", rest, re.I
        )
        if not mt:
            raise ValueError(f"cannot parse column type: {item[:80]}")
        type_raw = mt.group(1)
        remainder = rest[mt.end() :].strip()
        t = self.tables[table]
        return self.new_column(
            table,
            name,
            type_raw,
            remainder,
            t["charset"],
            t["collation"],
        )

    def add_index(self, table: str, name: str, cols: list[str], non_unique: int) -> None:
        self.tables[table]["indexes"][name] = {
            "non_unique": non_unique,
            "columns": cols,
        }

    def process_create_table(self, stmt: str) -> None:
        m = re.match(
            r"^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?\s*\(",
            stmt,
            re.I | re.S,
        )
        if not m:
            self.warn("无法解析 CREATE TABLE", stmt)
            return
        table = m.group(1)
        open_pos = stmt.find("(", m.start())
        close_pos = find_matching_paren(stmt, open_pos)
        body = stmt[open_pos + 1 : close_pos]
        tail = stmt[close_pos + 1 :]
        if table in self.tables:
            # CREATE TABLE IF NOT EXISTS：已存在则不改
            return
        m_cs = re.search(
            r"(?:DEFAULT\s+)?(?:CHARACTER\s+SET|CHARSET)\s*=\s*([A-Za-z0-9_]+)", tail, re.I
        )
        m_co = re.search(r"(?:DEFAULT\s+)?COLLATE\s*=\s*([A-Za-z0-9_]+)", tail, re.I)
        table_charset = m_cs.group(1).lower() if m_cs else "-"
        table_collation = m_co.group(1).lower() if m_co else "-"
        self.tables[table] = {
            "charset": table_charset,
            "collation": table_collation,
            "columns": {},
            "indexes": {},
        }
        for item in split_top_level(body):
            up = item.lstrip().upper()
            if up.startswith("CONSTRAINT "):
                inner = item.lstrip()[len("CONSTRAINT") :].strip()
                # CONSTRAINT `fk` FOREIGN KEY(...) / CHECK(...)，不参与索引比对
                continue
            if up.startswith("FOREIGN KEY") or up.startswith("CHECK"):
                continue
            if up.startswith("PRIMARY KEY"):
                cols = parse_index_columns(item)
                self.add_index(table, "PRIMARY", cols, 0)
                continue
            if up.startswith("UNIQUE "):
                name = parse_index_name(item)
                cols = parse_index_columns(item)
                self.add_index(table, name, cols, 0)
                continue
            if up.startswith("FULLTEXT "):
                name = parse_index_name(item)
                cols = parse_index_columns(item)
                self.add_index(table, name, cols, 1)
                continue
            if up.startswith("KEY ") or up.startswith("INDEX "):
                name = parse_index_name(item)
                cols = parse_index_columns(item)
                self.add_index(table, name, cols, 1)
                continue
            try:
                col = self.parse_column_item(item, table)
                self.tables[table]["columns"][col["column"]] = col
            except Exception as exc:  # noqa: BLE001
                self.warn(f"无法解析列定义（{exc}）", item)

    def process_alter_table(self, stmt: str) -> None:
        m = re.match(
            r"^ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s+(.*)$", stmt, re.I | re.S
        )
        if not m:
            self.warn("无法解析 ALTER TABLE", stmt)
            return
        table = m.group(1)
        if table not in self.tables:
            self.warn(f"ALTER TABLE 目标表不存在: {table}", stmt)
            return
        body = m.group(2).strip()
        for spec in split_top_level(body):
            self.process_alter_spec(table, spec)

    def process_alter_spec(self, table: str, spec: str) -> None:
        t = self.tables[table]
        s = spec.strip()
        up = s.upper()
        try:
            if up.startswith("ADD CONSTRAINT") or up.startswith("ADD FOREIGN KEY") or up.startswith(
                "ADD CHECK"
            ):
                return
            if up.startswith("ADD FULLTEXT"):
                name = parse_index_name(s)
                cols = parse_index_columns(s)
                if name not in t["indexes"]:
                    self.add_index(table, name, cols, 1)
                return
            if up.startswith("ADD UNIQUE"):
                name = parse_index_name(s)
                cols = parse_index_columns(s)
                if name not in t["indexes"]:
                    self.add_index(table, name, cols, 0)
                return
            if up.startswith("ADD PRIMARY KEY"):
                if "PRIMARY" not in t["indexes"]:
                    self.add_index(table, "PRIMARY", parse_index_columns(s), 0)
                return
            if up.startswith("ADD KEY ") or up.startswith("ADD INDEX "):
                name = parse_index_name(s)
                cols = parse_index_columns(s)
                if name not in t["indexes"]:
                    self.add_index(table, name, cols, 1)
                return
            if up.startswith("ADD COLUMN"):
                coldef = s[len("ADD COLUMN") :].strip()
                self.alter_add_column(table, coldef)
                return
            if up.startswith("ADD "):
                coldef = s[len("ADD") :].strip()
                if coldef.startswith("`"):
                    self.alter_add_column(table, coldef)
                    return
            if up.startswith("MODIFY COLUMN"):
                coldef = s[len("MODIFY COLUMN") :].strip()
                self.alter_modify_column(table, coldef)
                return
            if up.startswith("MODIFY "):
                coldef = s[len("MODIFY") :].strip()
                self.alter_modify_column(table, coldef)
                return
            if up.startswith("DROP INDEX") or up.startswith("DROP KEY"):
                name = parse_index_name("KEY " + s.split(None, 2)[2]) if len(s.split(None, 2)) >= 3 else ""
                if name:
                    t["indexes"].pop(name, None)
                return
            if up.startswith("DROP PRIMARY KEY"):
                t["indexes"].pop("PRIMARY", None)
                return
            if up.startswith("DROP COLUMN"):
                name = s[len("DROP COLUMN") :].strip().strip("`")
                t["columns"].pop(name, None)
                return
            self.warn("跳过未识别 ALTER 子句", s)
        except Exception as exc:  # noqa: BLE001
            self.warn(f"处理 ALTER 子句失败（{exc}）", s)

    def alter_add_column(self, table: str, coldef: str) -> None:
        col = self.parse_column_item(coldef, table)
        t = self.tables[table]
        if col["column"] not in t["columns"]:
            t["columns"][col["column"]] = col

    def alter_modify_column(self, table: str, coldef: str) -> None:
        col = self.parse_column_item(coldef, table)
        self.tables[table]["columns"][col["column"]] = col

    def process_statement(self, stmt: str) -> None:
        head = stmt.lstrip().upper()
        if head.startswith("CREATE TABLE"):
            self.process_create_table(stmt)
            return
        if head.startswith("ALTER TABLE"):
            self.process_alter_table(stmt)
            return
        if head.startswith("SET "):
            for lit in extract_string_literals(stmt):
                if DDL_STRING_RE.match(lit):
                    sub = lit.strip()
                    if sub.upper().startswith("CREATE TABLE"):
                        self.process_create_table(sub)
                    elif sub.upper().startswith("ALTER TABLE"):
                        self.process_alter_table(sub)
                    else:
                        self.warn("跳过未支持的动态 DDL", sub)
            return

    def process_file(self, path: Path) -> None:
        self.current_file = path.name
        text = path.read_text(encoding="utf-8")
        for stmt in split_statements(remove_comments(text)):
            if not stmt.strip():
                continue
            self.process_statement(stmt)

    def column_rows(self) -> list[dict]:
        rows: list[dict] = []
        for table in sorted(self.tables):
            for col in sorted(self.tables[table]["columns"]):
                rows.append(self.tables[table]["columns"][col])
        return rows

    def index_rows(self) -> list[tuple]:
        rows: list[tuple] = []
        for table in sorted(self.tables):
            for iname in sorted(self.tables[table]["indexes"]):
                idx = self.tables[table]["indexes"][iname]
                for seq, col in enumerate(idx["columns"], 1):
                    rows.append((table, iname, seq, col, idx["non_unique"]))
        return rows


def extract_data_dictionary_tables(path: Path) -> list[str]:
    text = path.read_text(encoding="utf-8")
    return re.findall(r"^###\s+\d+\.\s+`([^`]+)`", text, re.M)


def main() -> int:
    parser = argparse.ArgumentParser(description="解析 migrations 生成期望结构 TSV")
    parser.add_argument(
        "--migrations",
        default=str(ROOT / "server" / "database" / "migrations"),
        help="迁移 SQL 目录（按文件名字典序累积）",
    )
    parser.add_argument(
        "--data-dict",
        default=str(ROOT / "docs" / "04-架构&技术设计文档" / "数据字典.md"),
        help="数据字典路径，用于校验表集合",
    )
    parser.add_argument(
        "--columns-out",
        default="expected_columns.tsv",
        help="列级 TSV 输出路径",
    )
    parser.add_argument(
        "--indexes-out",
        default="expected_indexes.tsv",
        help="索引 TSV 输出路径",
    )
    args = parser.parse_args()

    mig_dir = Path(args.migrations)
    files = sorted(p for p in mig_dir.glob("*.sql"))
    if not files:
        print(f"ERROR: no .sql files under {mig_dir}", file=sys.stderr)
        return 2

    builder = SchemaBuilder()
    for f in files:
        builder.process_file(f)

    col_rows = builder.column_rows()
    idx_rows = builder.index_rows()

    cols_path = Path(args.columns_out)
    idx_path = Path(args.indexes_out)
    cols_path.parent.mkdir(parents=True, exist_ok=True)
    idx_path.parent.mkdir(parents=True, exist_ok=True)

    field_names = [
        "table",
        "column",
        "type",
        "nullable",
        "default",
        "charset",
        "collation",
        "extra",
        "comment",
    ]
    with cols_path.open("w", encoding="utf-8", newline="\n") as fh:
        for row in col_rows:
            vals = [str(row[k]).replace("\t", " ").replace("\n", " ") for k in field_names]
            fh.write("\t".join(vals) + "\n")

    with idx_path.open("w", encoding="utf-8", newline="\n") as fh:
        for t, iname, seq, col, non_unique in idx_rows:
            fh.write(f"{t}\t{iname}\t{seq}\t{col}\t{non_unique}\n")

    tables = set(builder.tables)
    dd_path = Path(args.data_dict)
    if dd_path.exists():
        dd_tables = extract_data_dictionary_tables(dd_path)
        dd_set = set(dd_tables)
        if len(dd_tables) != len(dd_set):
            print(
                f"WARN: 数据字典存在重复小节: {len(dd_tables)} 个标题 / {len(dd_set)} 张表",
                file=sys.stderr,
            )
        missing = sorted(dd_set - tables)
        extra = sorted(tables - dd_set)
        if missing or extra:
            print(
                f"ERROR: 期望表集合与数据字典不一致；字典有而解析缺: {missing}；解析多出: {extra}",
                file=sys.stderr,
            )
            return 1
        print(f"data_dictionary_tables={len(dd_set)}")
        print("table_set_match=OK")
    else:
        print(f"WARN: 数据字典不存在，跳过表集合校验: {dd_path}", file=sys.stderr)

    distinct_indexes = sum(len(t["indexes"]) for t in builder.tables.values())
    print(f"tables={len(builder.tables)}")
    print(f"columns={len(col_rows)}")
    print(f"indexes={distinct_indexes}")
    print(f"index_rows={len(idx_rows)}")
    print(f"unparsed={len(builder.unparsed)}")
    for filename, msg in builder.unparsed:
        print(f"[UNPARSED] {filename}: {msg}", file=sys.stderr)

    print(f"columns_tsv={cols_path.resolve()}")
    print(f"indexes_tsv={idx_path.resolve()}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
