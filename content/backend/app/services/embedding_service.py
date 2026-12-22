from __future__ import annotations

import asyncio
import logging
import math
from typing import Any

import httpx

from app.core.config import settings
from app.core.milvus import TEXT_COLLECTION, get_milvus

logger = logging.getLogger(__name__)

_HTTP_RESP_LOG_MAX = 500

# 兼容旧调用点：外部化后不再有本地模型实例
_model = None


class EmbeddingNotConfiguredError(RuntimeError):
    """Embedding 外部服务未配置（无 base_url / api_key）。"""


class EmbeddingRequestError(RuntimeError):
    """Embedding 上游调用失败或返回异常。"""


def _resp_preview(text_body: str, max_len: int = _HTTP_RESP_LOG_MAX) -> str:
    if len(text_body) <= max_len:
        return text_body
    return f"{text_body[:max_len]}... (total {len(text_body)} chars)"


def is_embedding_configured() -> bool:
    return bool(settings.EMBEDDING_BASE_URL.strip() and settings.EMBEDDING_API_KEY.strip())


def preload_model() -> None:
    """启动预热：仅检查/打印外部 Embedding 配置，不下载也不加载本地模型。"""
    if is_embedding_configured():
        logger.info(
            "[Embedding] 外部服务已配置: base_url=%s model=%s dimensions=%d",
            settings.EMBEDDING_BASE_URL, settings.EMBEDDING_MODEL, settings.EMBEDDING_DIMENSIONS,
        )
    else:
        logger.warning(
            "[Embedding] embedding 未配置（EMBEDDING_BASE_URL / EMBEDDING_API_KEY 为空），"
            "检索将自动降级为纯 MySQL 全文检索"
        )


def _normalize(vec: list[float]) -> list[float]:
    norm = math.sqrt(sum(float(x) * float(x) for x in vec))
    if norm <= 0:
        return [float(x) for x in vec]
    return [float(x) / norm for x in vec]


async def encode_texts(texts: list[str]) -> list[list[float]]:
    """调用外部 OpenAI 兼容 /embeddings 接口编码文本（保留原上层签名）。"""
    if not texts:
        return []
    if not is_embedding_configured():
        raise EmbeddingNotConfiguredError(
            "EMBEDDING_BASE_URL / EMBEDDING_API_KEY 未配置"
        )

    url = settings.EMBEDDING_BASE_URL.rstrip("/") + "/embeddings"
    model = settings.EMBEDDING_MODEL
    payload: dict[str, Any] = {"model": model, "input": texts}
    if settings.EMBEDDING_DIMENSIONS > 0:
        payload["dimensions"] = settings.EMBEDDING_DIMENSIONS

    logger.info(
        "[Embedding] POST %s | model=%s | input_count=%d | dimensions=%s",
        url, model, len(texts), settings.EMBEDDING_DIMENSIONS,
    )
    try:
        async with httpx.AsyncClient(timeout=settings.EMBEDDING_TIMEOUT) as client:
            resp = await client.post(
                url,
                headers={
                    "Authorization": f"Bearer {settings.EMBEDDING_API_KEY}",
                    "Content-Type": "application/json",
                },
                json=payload,
            )
    except httpx.HTTPError as exc:
        logger.error("[Embedding] 请求失败 url=%s model=%s err=%s", url, model, exc)
        raise EmbeddingRequestError(f"Embedding 请求失败: {exc}") from exc

    logger.info(
        "[Embedding] HTTP %s | model=%s | response_body: %s",
        resp.status_code, model, _resp_preview(resp.text),
    )
    if resp.status_code >= 400:
        raise EmbeddingRequestError(
            f"Embedding 上游错误 HTTP {resp.status_code}: {resp.text[:300]}"
        )

    try:
        body = resp.json()
        items = sorted(body.get("data") or [], key=lambda item: item.get("index", 0))
        vectors = [[float(x) for x in item["embedding"]] for item in items]
    except Exception as exc:
        raise EmbeddingRequestError(f"Embedding 响应格式异常: {exc}") from exc

    if len(vectors) != len(texts):
        raise EmbeddingRequestError(
            f"Embedding 返回条数不匹配: 期望 {len(texts)} 实际 {len(vectors)}"
        )
    if vectors and settings.EMBEDDING_DIMENSIONS > 0 and len(vectors[0]) != settings.EMBEDDING_DIMENSIONS:
        logger.warning(
            "[Embedding] 返回维度 %d 与配置 EMBEDDING_DIMENSIONS=%d 不一致",
            len(vectors[0]), settings.EMBEDDING_DIMENSIONS,
        )
    return [_normalize(v) for v in vectors]


async def insert_text_embeddings(
    ids: list[str],
    user_ids: list[str],
    document_ids: list[str],
    embeddings: list[list[float]],
) -> None:
    """Insert text embeddings into Milvus in batches."""
    client = get_milvus()
    batch_size = 50
    for i in range(0, len(ids), batch_size):
        batch = [
            {
                "id": ids[j],
                "user_id": user_ids[j],
                "document_id": document_ids[j],
                "embedding": embeddings[j],
            }
            for j in range(i, min(i + batch_size, len(ids)))
        ]
        client.insert(collection_name=TEXT_COLLECTION, data=batch)
    client.flush(collection_name=TEXT_COLLECTION)


async def search_text_embeddings(
    query_vector: list[float],
    user_id: str,
    top_k: int = 10,
    document_ids: list[str] | None = None,
) -> list[dict[str, Any]]:
    """Search text embeddings with user_id filter."""
    client = get_milvus()
    filter_expr = f'user_id == "{user_id}"'
    if document_ids:
        doc_ids_str = ", ".join(f'"{d}"' for d in document_ids)
        filter_expr += f" and document_id in [{doc_ids_str}]"

    results = client.search(
        collection_name=TEXT_COLLECTION,
        data=[query_vector],
        limit=top_k,
        output_fields=["id", "user_id", "document_id"],
        filter=filter_expr,
    )
    hits = []
    if results:
        for hit in results[0]:
            hits.append({
                "id": hit["entity"]["id"],
                "document_id": hit["entity"]["document_id"],
                "score": hit["distance"],
            })
    return hits


async def delete_text_embeddings(ids: list[str]) -> None:
    """Delete vectors by IDs."""
    if not ids:
        return
    client = get_milvus()
    client.delete(collection_name=TEXT_COLLECTION, ids=ids)
