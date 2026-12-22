from __future__ import annotations

import logging
import uuid
from typing import Any

from sqlalchemy import bindparam, text
from sqlalchemy.ext.asyncio import AsyncSession

logger = logging.getLogger(__name__)


def _uuid_bytes(value: str) -> bytes:
    return uuid.UUID(str(value)).bytes


def _uuid_str(value: Any) -> str:
    if isinstance(value, (bytes, bytearray)):
        return str(uuid.UUID(bytes=bytes(value)))
    return str(value)


async def search(
    query: str,
    user_id: str,
    top_k: int = 10,
    document_ids: list[str] | None = None,
    category: str | None = None,
    *,
    return_highlights: bool = False,
    db: AsyncSession | None = None,
) -> list[dict[str, Any]]:
    """MySQL 8 ngram 全文检索，返回结构与原 ES `_es_search()` 保持一致。

    依赖 document_chunks 上的 ngram FULLTEXT 索引
    （ft_document_chunks_ngram: content, heading_context）。
    多租户隔离：WHERE user_id = :user_id；LIMIT 限制召回数。
    highlight 退化为整段命中文本，字段名与类型保持契约不变（list[str]）。
    """
    q = (query or "").strip()
    if not q:
        return []

    if db is not None:
        return await _search_with_session(
            db, q, user_id, top_k, document_ids, category, return_highlights
        )

    from app.core.database import async_session_factory

    async with async_session_factory() as session:
        return await _search_with_session(
            session, q, user_id, top_k, document_ids, category, return_highlights
        )


async def _search_with_session(
    db: AsyncSession,
    q: str,
    user_id: str,
    top_k: int,
    document_ids: list[str] | None,
    category: str | None,
    return_highlights: bool,
) -> list[dict[str, Any]]:
    where = ["MATCH(dc.content, dc.heading_context) AGAINST (:q IN NATURAL LANGUAGE MODE)", "dc.user_id = :user_id"]
    params: dict[str, Any] = {
        "q": q,
        "user_id": _uuid_bytes(user_id),
        "limit": max(1, int(top_k)),
    }
    if document_ids:
        where.append("dc.document_id IN :document_ids")
        params["document_ids"] = [_uuid_bytes(d) for d in document_ids]
    if category:
        where.append("d.category = :category")
        params["category"] = category

    sql = text(
        f"""
        SELECT
            dc.id AS chunk_id,
            dc.document_id AS document_id,
            dc.content AS content,
            dc.heading_context AS heading_context,
            d.title AS title,
            MATCH(dc.content, dc.heading_context) AGAINST (:q IN NATURAL LANGUAGE MODE) AS score
        FROM document_chunks dc
        JOIN documents d ON d.id = dc.document_id
        WHERE {' AND '.join(where)}
        ORDER BY score DESC, dc.id ASC
        LIMIT :limit
        """
    )
    if document_ids:
        sql = sql.bindparams(bindparam("document_ids", expanding=True))

    result = await db.execute(sql, params)
    rows = result.mappings().all()

    hits: list[dict[str, Any]] = []
    for row in rows:
        hit: dict[str, Any] = {
            "chunk_id": _uuid_str(row["chunk_id"]),
            "document_id": _uuid_str(row["document_id"]),
            "score": float(row["score"] or 0.0),
            "source": "fulltext",
        }
        if return_highlights:
            content = row["content"] or ""
            hit["highlight_content"] = [content] if content else []
            title = row["title"] or ""
            hit["highlight_title"] = [title] if title else []
        hits.append(hit)

    logger.info(
        "[MySQL全文检索] query=%r user_id=%s 命中=%d 条",
        q[:80], user_id, len(hits),
    )
    return hits
