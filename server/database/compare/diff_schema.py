#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""比对「仓库期望结构」与「线上实际结构」两份列级 TSV + 两份索引 TSV。

纯 Python 3 标准库；只读文件，不连接任何数据库。
输出五组差异（按严重度排列）并打印结论。
"""

from __future__ import annotations

import argparse
import sys
from pathlib import Path

COLUMN_FIELDS = 9
INDEX_FIELDS = 5


class Problems:
    def __init__(self) -> None:
        self.items: list[str] = []

    def add(self, msg: str) -> None:
        self.items.append(msg)


def short(text: str, limit: int = 140) -> str:
    t = text.replace("\t", "\\t")
    return t if len(t) <= limit else t[: limit - 3] + "..."


def load_columns(path: Path, label: str, problems: Problems) -> dict[tuple[str, str], dict]:
    records: dict[tuple[str, str], dict] = {}
    if not path.exists():
        problems.add(f"{label} 文件不存在: {path}")
        return records
    with path.open("r", encoding="utf-8") as fh:
        for lineno, raw in enumerate(fh, 1):
            line = raw.rstrip("\r\n")
            if not line.strip() or line.lstrip().startswith("#"):
                continue
            parts = line.split("\t")
            if len(parts) != COLUMN_FIELDS:
                problems.add(
                    f"{label} 第{lineno}行 列数={len(parts)}（应为{COLUMN_FIELDS}），无法解析: {short(line)}"
                )
                continue
            (
                table,
                column,
                ctype,
                nullable,
                default,
                charset,
                collation,
                extra,
                comment,
            ) = parts
            if not table or not column:
                problems.add(f"{label} 第{lineno}行 表名或列名为空: {short(line)}")
                continue
            if nullable not in ("YES", "NO"):
                problems.add(
                    f"{label} 第{lineno}行 可空值非法({nullable})，无法判断: {table}.{column}"
                )
                continue
            key = (table, column)
            if key in records:
                problems.add(f"{label} 第{lineno}行 重复列记录: {table}.{column}（保留首次出现）")
                continue
            records[key] = {
                "table": table,
                "column": column,
                "type": ctype,
                "nullable": nullable,
                "default": default,
                "charset": charset,
                "collation": collation,
                "extra": extra,
                "comment": comment,
            }
    return records


def load_indexes(path: Path, label: str, problems: Problems) -> dict[tuple[str, str], dict]:
    raw_groups: dict[tuple[str, str], dict] = {}
    if not path.exists():
        problems.add(f"{label} 文件不存在: {path}")
        return {}
    with path.open("r", encoding="utf-8") as fh:
        for lineno, raw in enumerate(fh, 1):
            line = raw.rstrip("\r\n")
            if not line.strip() or line.lstrip().startswith("#"):
                continue
            parts = line.split("\t")
            if len(parts) != INDEX_FIELDS:
                problems.add(
                    f"{label} 第{lineno}行 列数={len(parts)}（应为{INDEX_FIELDS}），无法解析: {short(line)}"
                )
                continue
            table, index, seq_s, column, non_unique = parts
            if not table or not index or not column:
                problems.add(f"{label} 第{lineno}行 索引信息不完整: {short(line)}")
                continue
            if non_unique not in ("0", "1"):
                problems.add(
                    f"{label} 第{lineno}行 non_unique 非法({non_unique}): {table}.{index}"
                )
                continue
            try:
                seq = int(seq_s)
                if seq < 1:
                    raise ValueError
            except ValueError:
                problems.add(f"{label} 第{lineno}行 seq 非法({seq_s}): {table}.{index}")
                continue
            key = (table, index)
            g = raw_groups.setdefault(key, {"non_unique": non_unique, "seqs": {}})
            if g["non_unique"] != non_unique:
                problems.add(
                    f"{label} 第{lineno}行 同一索引 non_unique 不一致({non_unique} != {g['non_unique']}): {table}.{index}"
                )
            if seq in g["seqs"]:
                problems.add(f"{label} 第{lineno}行 索引序号重复 seq={seq}: {table}.{index}")
                continue
            g["seqs"][seq] = column

    indexes: dict[tuple[str, str], dict] = {}
    for key, g in raw_groups.items():
        seqs = g["seqs"]
        ordered = sorted(seqs)
        if ordered != list(range(1, len(ordered) + 1)):
            problems.add(
                f"{label} 索引 {key[0]}.{key[1]} 的 seq 不连续: {ordered}（仍按 seq 排序比较）"
            )
        indexes[key] = {
            "non_unique": g["non_unique"],
            "columns": [seqs[s] for s in ordered],
        }
    return indexes


def fmt_unique(non_unique: str) -> str:
    return "0(唯一)" if non_unique == "0" else "1(非唯一)"


def main() -> int:
    parser = argparse.ArgumentParser(description="比对期望结构与线上结构 TSV")
    parser.add_argument("--expected-columns", required=True, help="仓库期望列级 TSV")
    parser.add_argument("--expected-indexes", required=True, help="仓库期望索引 TSV")
    parser.add_argument("--live-columns", required=True, help="线上实际列级 TSV")
    parser.add_argument("--live-indexes", required=True, help="线上实际索引 TSV")
    parser.add_argument(
        "--strict",
        action="store_true",
        help="忽略 charset/collation 差异（仍比较类型、可空、默认值、extra 与索引）",
    )
    args = parser.parse_args()

    problems = Problems()
    exp_cols = load_columns(Path(args.expected_columns), "期望列级TSV", problems)
    live_cols = load_columns(Path(args.live_columns), "线上列级TSV", problems)
    exp_idx = load_indexes(Path(args.expected_indexes), "期望索引TSV", problems)
    live_idx = load_indexes(Path(args.live_indexes), "线上索引TSV", problems)

    exp_col_tables = {t for (t, _c) in exp_cols}
    live_col_tables = {t for (t, _c) in live_cols}
    exp_idx_tables = {t for (t, _i) in exp_idx}
    live_idx_tables = {t for (t, _i) in live_idx}

    for t in sorted(exp_idx_tables - exp_col_tables):
        problems.add(f"期望索引TSV 引用了期望列级TSV 中不存在的表: {t}")
    for t in sorted(live_idx_tables - live_col_tables):
        problems.add(f"线上索引TSV 引用了线上列级TSV 中不存在的表: {t}")

    # 1. 缺表 / 多表
    group1: list[tuple[bool, str]] = []
    missing_tables = sorted(exp_col_tables - live_col_tables)
    extra_tables = sorted(live_col_tables - exp_col_tables)
    for t in missing_tables:
        group1.append((True, f"缺表 {t}（仓库期望有，线上没有）"))
    for t in extra_tables:
        group1.append((False, f"多表 {t}（线上有，仓库期望没有）"))

    common_tables = exp_col_tables & live_col_tables

    # 2. 缺列 / 多列
    group2: list[tuple[bool, str]] = []
    for t in sorted(common_tables):
        ec = {c for (tt, c) in exp_cols if tt == t}
        lc = {c for (tt, c) in live_cols if tt == t}
        for c in sorted(ec - lc):
            group2.append((True, f"缺列 {t}.{c}（仓库期望有，线上没有）"))
        for c in sorted(lc - ec):
            group2.append((False, f"多列 {t}.{c}（线上有，仓库期望没有）"))

    # 3. 列定义不符
    compare_fields = ["type", "nullable", "default", "charset", "collation", "extra"]
    if args.strict:
        ignored = {"charset", "collation"}
        compare_fields = [f for f in compare_fields if f not in ignored]
    field_labels = {
        "type": "类型",
        "nullable": "可空",
        "default": "默认值",
        "charset": "字符集",
        "collation": "排序规则",
        "extra": "extra",
    }
    group3: list[tuple[bool, str]] = []
    for key in sorted(set(exp_cols) & set(live_cols)):
        t, c = key
        if t not in common_tables:
            continue
        e = exp_cols[key]
        l = live_cols[key]
        for f in compare_fields:
            if e[f] != l[f]:
                group3.append(
                    (
                        False,
                        f"列定义不符 {t}.{c} [{field_labels[f]}]: 期望={e[f]} 实际={l[f]}",
                    )
                )

    # 4. 索引缺失 / 多余 / 列顺序 / 唯一性
    group4: list[tuple[bool, str]] = []
    exp_idx_common = {k: v for k, v in exp_idx.items() if k[0] in common_tables}
    live_idx_common = {k: v for k, v in live_idx.items() if k[0] in common_tables}
    for key in sorted(set(exp_idx_common) - set(live_idx_common)):
        t, i = key
        group4.append(
            (False, f"索引缺失 {t}.{i}（期望列: {','.join(exp_idx_common[key]['columns'])}）")
        )
    for key in sorted(set(live_idx_common) - set(exp_idx_common)):
        t, i = key
        group4.append(
            (False, f"多余索引 {t}.{i}（线上列: {','.join(live_idx_common[key]['columns'])}）")
        )
    for key in sorted(set(exp_idx_common) & set(live_idx_common)):
        t, i = key
        e = exp_idx_common[key]
        l = live_idx_common[key]
        if e["columns"] != l["columns"]:
            group4.append(
                (
                    False,
                    f"索引列顺序/列不符 {t}.{i}: 期望=({','.join(e['columns'])}) "
                    f"实际=({','.join(l['columns'])})",
                )
            )
        if e["non_unique"] != l["non_unique"]:
            group4.append(
                (
                    False,
                    f"索引唯一性不符 {t}.{i}: 期望={fmt_unique(e['non_unique'])} "
                    f"实际={fmt_unique(l['non_unique'])}",
                )
            )

    # 5. 无法判断项（解析失败或信息不足）
    group5: list[tuple[bool, str]] = [(False, p) for p in problems.items]

    groups = [
        ("1. 缺表 / 多表", group1),
        ("2. 缺列 / 多列", group2),
        ("3. 列定义不符（类型/可空/默认值/字符集/排序规则/extra）", group3),
        ("4. 索引缺失 / 多余 / 列顺序不符 / 唯一性不符", group4),
        ("5. 无法判断项（解析失败或信息不足）", group5),
    ]

    for title, items in groups:
        print(f"=== {title} ({len(items)}) ===")
        if not items:
            print("（无）")
            continue
        for blocking, msg in items:
            tag = "[阻断]" if blocking else "[非阻断]"
            print(f"{tag} {msg}")
        print()

    total = sum(len(items) for _title, items in groups)
    blocking_count = sum(1 for _t, items in groups for b, _m in items if b)
    non_blocking_count = total - blocking_count
    print("=== 结论 ===")
    print(f"差异总数: {total}")
    print(f"阻断级（缺表缺列）: {blocking_count}")
    print(f"非阻断级: {non_blocking_count}")
    if args.strict:
        print("模式: --strict（已忽略 charset/collation 差异）")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
