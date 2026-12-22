from __future__ import annotations

import logging

import httpx

from app.core.config import settings

logger = logging.getLogger(__name__)

_HTTP_RESP_LOG_MAX = 500


class RerankerNotConfiguredError(RuntimeError):
    """外部 Reranker 服务未配置。"""


def _resp_preview(text_body: str, max_len: int = _HTTP_RESP_LOG_MAX) -> str:
    if len(text_body) <= max_len:
        return text_body
    return f"{text_body[:max_len]}... (total {len(text_body)} chars)"


def is_reranker_configured() -> bool:
    return bool(settings.RERANKER_BASE_URL.strip() and settings.RERANKER_API_KEY.strip())


def preload_model() -> None:
    """启动预热：仅检查外部 Reranker 配置，不加载本地 CrossEncoder 模型。"""
    if settings.RERANKER_ENABLED and is_reranker_configured():
        logger.info(
            "[Reranker] 外部服务已配置: base_url=%s model=%s",
            settings.RERANKER_BASE_URL, settings.RERANKER_MODEL,
        )
    else:
        logger.info(
            "[Reranker] 未启用或未配置（RERANKER_ENABLED=%s），跳过外部重排序",
            settings.RERANKER_ENABLED,
        )


async def rerank(query: str, passages: list[str], top_k: int | None = None) -> list[dict]:
    """Rerank passages via external HTTP rerank API (Cohere/Jina/Volcengine 兼容).

    Returns list of {"index": int, "score": float} sorted by score descending.
    """
    if not passages:
        return []
    if not is_reranker_configured():
        raise RerankerNotConfiguredError(
            "RERANKER_BASE_URL / RERANKER_API_KEY 未配置"
        )

    url = settings.RERANKER_BASE_URL.rstrip("/") + "/rerank"
    payload = {
        "model": settings.RERANKER_MODEL,
        "query": query,
        "documents": passages,
        "top_n": top_k or len(passages),
    }
    logger.info(
        "[Reranker] POST %s | model=%s | passages=%d",
        url, settings.RERANKER_MODEL, len(passages),
    )
    async with httpx.AsyncClient(timeout=settings.RERANKER_TIMEOUT) as client:
        resp = await client.post(
            url,
            headers={
                "Authorization": f"Bearer {settings.RERANKER_API_KEY}",
                "Content-Type": "application/json",
            },
            json=payload,
        )
    logger.info(
        "[Reranker] HTTP %s | response_body: %s",
        resp.status_code, _resp_preview(resp.text),
    )
    if resp.status_code >= 400:
        raise RuntimeError(
            f"Reranker 上游错误 HTTP {resp.status_code}: {resp.text[:300]}"
        )

    body = resp.json()
    items = body.get("results") or body.get("data") or []
    ranked = [
        {"index": int(item["index"]), "score": float(item["relevance_score"])}
        for item in items
    ]
    ranked.sort(key=lambda x: x["score"], reverse=True)
    if top_k:
        ranked = ranked[:top_k]
    return ranked
