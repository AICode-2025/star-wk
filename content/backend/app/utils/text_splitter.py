"""文本分块模块。

本地零模型：不再加载 wtpsplit 本地模型，句子切分统一走正则 fallback，
语义分块 = 正则句子切分 + Markdown 标题感知 DP 合并。
"""

from __future__ import annotations

import logging
import re

from app.core.config import settings

logger = logging.getLogger(__name__)

_VERSION_LINEBREAK = re.compile(r"(\d\.)\n(\d)")
_SOFT_NEWLINE = re.compile(r"(?<![。！？.!?:\：\n])\n(?!\s*[\n•\-\*\d])")
_HEADING_RE = re.compile(r"^#{1,6}\s", re.MULTILINE)


def _normalize_text(text: str) -> str:
    """将 PDF 等排版产生的"软换行"合并为连续文本，保留真正的段落分隔和列表结构。"""
    text = _VERSION_LINEBREAK.sub(r"\1\2", text)
    return _SOFT_NEWLINE.sub("", text)


def split_text(text: str, method: str | None = None) -> list[str]:
    """将文本切分为多个分块。

    支持两种分块策略（由 CHUNK_METHOD 配置决定，默认 semantic）：
    - semantic / regex：正则句子切分 + DP 标题感知合并（不加载任何本地模型）
    - naive：固定滑动窗口切分
    """
    method = (method or settings.CHUNK_METHOD or "semantic").strip().lower()
    logger.info(
        "分块配置: method=%s, chunk_size=%d, chunk_overlap=%d, 原文长度=%d 字符",
        method,
        settings.CHUNK_SIZE,
        settings.CHUNK_OVERLAP,
        len(text),
    )

    normalized = _normalize_text(text)
    if len(normalized) != len(text):
        logger.info(
            "文本预处理: 合并软换行后 %d → %d 字符", len(text), len(normalized)
        )

    if method == "naive":
        chunks = _naive_split(normalized)
    else:
        chunks = _semantic_split(normalized)
    return _log_chunks(chunks)


def split_table_text(text: str) -> list[str]:
    """表格专用分块：按预分段的 Markdown 表格 \\n\\n 边界切分。"""
    table_chunk_size = settings.TABLE_CHUNK_SIZE
    segments = [seg.strip() for seg in re.split(r"\n{2,}", text) if seg.strip()]

    final: list[str] = []
    for seg in segments:
        if len(seg) <= table_chunk_size:
            final.append(seg)
        else:
            final.extend(_naive_split(seg, chunk_size=table_chunk_size))

    logger.info(
        "表格分块: TABLE_CHUNK_SIZE=%d, 原文=%d 字符",
        table_chunk_size,
        len(text),
    )
    return _log_chunks(final)


def _log_chunks(chunks: list[str]) -> list[str]:
    logger.info("分块结果: %d 个分块", len(chunks))
    for i, c in enumerate(chunks):
        preview = c[:80].replace("\n", "\\n")
        logger.info("  分块[%d]: %d 字符, 前80字: %s...", i, len(c), preview)
    return chunks


def _naive_split(text: str, *, chunk_size: int | None = None) -> list[str]:
    """朴素分块：固定滑动窗口。"""
    chunk_size = chunk_size or settings.CHUNK_SIZE
    overlap = settings.CHUNK_OVERLAP

    if len(text) <= chunk_size:
        return [text.strip()] if text.strip() else []

    chunks = []
    start = 0
    while start < len(text):
        end = start + chunk_size
        chunk = text[start:end].strip()
        if chunk:
            chunks.append(chunk)
        if end >= len(text):
            break
        start = end - overlap
    return chunks


# ---------------------------------------------------------------------------
# 语义分块：正则句子切分 + DP 合并 + Markdown 标题感知
# ---------------------------------------------------------------------------

def _dp_merge_sentences(
    sentences: list[str], chunk_size: int, overlap_chars: int
) -> list[str]:
    """使用动态规划将句子合并为最优分块，感知 Markdown 标题结构。

    - 鼓励在 Markdown 标题行前分割（标题开启新 chunk）
    - 避免在标题行后立即分割（标题与后续内容保持在同一 chunk）
    - 目标: 最小化分块数量，同时每 chunk 不超过 chunk_size
    """
    n = len(sentences)
    if n == 0:
        return []

    sent_lens = [len(s) for s in sentences]

    is_heading = [bool(re.match(r"^\s*#{1,6}\s", s)) for s in sentences]

    INF = float("inf")
    cost = [INF] * (n + 1)
    cost[0] = 0
    parent = [-1] * (n + 1)

    for i in range(1, n + 1):
        total = 0
        j = i
        while j >= 1:
            total += sent_lens[j - 1]
            sep_chars = i - j
            if total + sep_chars > chunk_size and j < i:
                break

            penalty = 0.0
            start_sent_idx = j - 1
            if is_heading[start_sent_idx] and j > 1:
                penalty = -0.5
            elif j > 1 and is_heading[j - 2]:
                penalty = 1.0

            new_cost = cost[j - 1] + 1 + penalty
            if new_cost < cost[i]:
                cost[i] = new_cost
                parent[i] = j - 1
            j -= 1

    boundaries: list[int] = []
    pos = n
    while pos > 0:
        boundaries.append(pos)
        pos = parent[pos]
    boundaries.reverse()

    chunks: list[str] = []
    prev_end = 0
    for end in boundaries:
        chunk_sents = sentences[prev_end:end]
        chunk_text = "\n".join(chunk_sents).strip()
        if chunk_text:
            chunks.append(chunk_text)
        prev_end = end

    # Sentence-level overlap
    if overlap_chars > 0 and len(chunks) > 1:
        overlapped: list[str] = [chunks[0]]
        groups: list[list[str]] = []
        prev_end = 0
        for end in boundaries:
            groups.append(sentences[prev_end:end])
            prev_end = end

        for i in range(1, len(groups)):
            prev_group = groups[i - 1]
            overlap_sents: list[str] = []
            overlap_len = 0
            for s in reversed(prev_group):
                if overlap_len + len(s) + 1 > overlap_chars and overlap_sents:
                    break
                overlap_sents.insert(0, s)
                overlap_len += len(s) + 1

            combined = overlap_sents + groups[i]
            chunk_text = "\n".join(combined).strip()
            if chunk_text:
                overlapped.append(chunk_text)
        chunks = overlapped

    return chunks


def _semantic_split(text: str) -> list[str]:
    """语义分块：正则句子切分 + 标题感知 DP 合并（不加载 wtpsplit 模型）。"""
    sentences = _regex_split_sentences(text)
    sentences = [s for s in sentences if s.strip()]
    logger.info("语义分块(正则句子切分): 分割得到 %d 个句子", len(sentences))

    if not sentences:
        logger.info("语义分块: 未提取到有效句子，回退到朴素分块")
        return _naive_split(text)

    chunk_size = settings.CHUNK_SIZE
    chunks = _dp_merge_sentences(sentences, chunk_size, settings.CHUNK_OVERLAP)

    final: list[str] = []
    for chunk in chunks:
        if len(chunk) <= chunk_size:
            final.append(chunk)
        else:
            final.extend(_naive_split(chunk))

    return final if final else _naive_split(text)


def _regex_split_sentences(text: str) -> list[str]:
    """Regex-based sentence splitting (no model download)."""
    paragraphs = re.split(r"\n{2,}", text)
    sentences: list[str] = []
    for para in paragraphs:
        para = para.strip()
        if not para:
            continue
        sents = re.split(r"(?<=[。！？；!?;])\s*|(?<=\.)\s+", para)
        sentences.extend(s.strip() for s in sents if s.strip())
    return sentences
