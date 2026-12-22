from __future__ import annotations

import base64
import logging
import math
import time

import httpx

from app.core.config import settings
from app.core.milvus import IMAGE_COLLECTION, get_milvus

logger = logging.getLogger(__name__)

_HTTP_RESP_LOG_MAX = 500


class ClipNotConfiguredError(RuntimeError):
    """外部多模态 Embedding 服务未配置（CLIP_ENABLED=false 或缺少 base_url/api_key）。"""


class ClipRequestError(RuntimeError):
    """外部多模态 Embedding 上游调用失败。"""


def _resp_preview(text_body: str, max_len: int = _HTTP_RESP_LOG_MAX) -> str:
    if len(text_body) <= max_len:
        return text_body
    return f"{text_body[:max_len]}... (total {len(text_body)} chars)"


def is_clip_enabled() -> bool:
    return bool(
        settings.CLIP_ENABLED
        and settings.CLIP_BASE_URL.strip()
        and settings.CLIP_API_KEY.strip()
    )


def ensure_clip_available() -> None:
    if not settings.CLIP_ENABLED:
        raise ClipNotConfiguredError("CLIP_ENABLED=false")
    if not settings.CLIP_BASE_URL.strip() or not settings.CLIP_API_KEY.strip():
        raise ClipNotConfiguredError("CLIP_BASE_URL / CLIP_API_KEY 未配置")


def preload_clip() -> None:
    """启动预热：仅检查外部多模态服务配置，不再加载本地 OpenCLIP 模型。"""
    if is_clip_enabled():
        logger.info(
            "[CLIP] 外部多模态 Embedding 已配置: base_url=%s model=%s",
            settings.CLIP_BASE_URL, settings.CLIP_MODEL,
        )
    else:
        logger.warning(
            "[CLIP] 以文搜图未配置（CLIP_ENABLED=false 或缺少 CLIP_BASE_URL / CLIP_API_KEY）"
        )


def _normalize(vec: list[float]) -> list[float]:
    norm = math.sqrt(sum(float(x) * float(x) for x in vec))
    if norm <= 0:
        return [float(x) for x in vec]
    return [float(x) / norm for x in vec]


async def _embed(input_value: str, *, label: str) -> list[float]:
    """调用外部 OpenAI 兼容多模态 /embeddings 接口。

    input 形态：文本为字符串；图片为 base64 data URL。
    具体服务商的入参扩展字段可能不同，当前按 OpenAI-compatible 通用形态实现。
    """
    ensure_clip_available()
    url = settings.CLIP_BASE_URL.rstrip("/") + "/embeddings"
    payload = {"model": settings.CLIP_MODEL, "input": input_value}

    logger.info(
        "[CLIP] POST %s | model=%s | type=%s",
        url, settings.CLIP_MODEL, label,
    )
    t0 = time.perf_counter()
    try:
        async with httpx.AsyncClient(timeout=settings.CLIP_TIMEOUT) as client:
            resp = await client.post(
                url,
                headers={
                    "Authorization": f"Bearer {settings.CLIP_API_KEY}",
                    "Content-Type": "application/json",
                },
                json=payload,
            )
    except httpx.HTTPError as exc:
        logger.error("[CLIP] 请求失败 url=%s err=%s", url, exc)
        raise ClipRequestError(f"多模态 Embedding 请求失败: {exc}") from exc

    logger.info(
        "[CLIP] HTTP %s | response_body: %s",
        resp.status_code, _resp_preview(resp.text),
    )
    if resp.status_code >= 400:
        raise ClipRequestError(
            f"多模态 Embedding 上游错误 HTTP {resp.status_code}: {resp.text[:300]}"
        )

    try:
        body = resp.json()
        data = body.get("data") or []
        raw = data[0]["embedding"]
        vector = _normalize([float(x) for x in raw])
    except Exception as exc:
        raise ClipRequestError(f"多模态 Embedding 响应格式异常: {exc}") from exc

    logger.info(
        "[CLIP] %s 编码完成 耗时=%.2fs, 向量维度=%d",
        label, time.perf_counter() - t0, len(vector),
    )
    return vector


async def encode_image(image_bytes: bytes, image_id: str = "") -> list[float]:
    """Encode an image via external multimodal embedding API."""
    label = f"[图片ID={image_id}]" if image_id else ""
    logger.info("CLIP 开始编码图片 %s (大小=%.1f KB)", label, len(image_bytes) / 1024)
    b64 = base64.b64encode(image_bytes).decode("ascii")
    data_url = f"data:image/jpeg;base64,{b64}"
    return await _embed(data_url, label=f"image{label}")


async def encode_text_for_image_search(text: str) -> list[float]:
    """Encode text via external multimodal embedding API for image similarity search."""
    logger.info("CLIP 文本编码开始: query=%r", text[:80])
    return await _embed(text, label="text")


async def insert_image_embedding(image_id: str, user_id: str, embedding: list[float]) -> None:
    logger.info("Milvus 写入图片向量: image_id=%s, 集合=%s", image_id, IMAGE_COLLECTION)
    t0 = time.perf_counter()
    client = get_milvus()
    client.insert(
        collection_name=IMAGE_COLLECTION,
        data=[{"id": image_id, "user_id": user_id, "embedding": embedding}],
    )
    client.flush(collection_name=IMAGE_COLLECTION)
    logger.info("Milvus 写入完成: image_id=%s 耗时=%.2fs", image_id, time.perf_counter() - t0)


async def search_image_embeddings(query_vector: list[float], user_id: str, top_k: int = 20) -> list[dict]:
    logger.info("Milvus 图片检索开始: user_id=%s, top_k=%d", user_id, top_k)
    t0 = time.perf_counter()
    client = get_milvus()
    results = client.search(
        collection_name=IMAGE_COLLECTION,
        data=[query_vector],
        limit=top_k,
        output_fields=["id", "user_id"],
        filter=f'user_id == "{user_id}"',
    )
    hits = []
    if results:
        for hit in results[0]:
            hits.append({"id": hit["entity"]["id"], "score": hit["distance"]})
    logger.info(
        "Milvus 图片检索完成: 命中=%d 条 | 评分范围 [%.4f, %.4f], 耗时=%.2fs",
        len(hits),
        hits[-1]["score"] if hits else 0,
        hits[0]["score"] if hits else 0,
        time.perf_counter() - t0,
    )
    if settings.IMAGE_SCORE_THRESHOLD > 0 and hits:
        before = len(hits)
        hits = [h for h in hits if h["score"] >= settings.IMAGE_SCORE_THRESHOLD]
        logger.info(
            "CLIP 图片检索阈值过滤(≥%.2f): %d → %d 条",
            settings.IMAGE_SCORE_THRESHOLD,
            before,
            len(hits),
        )
    return hits


async def delete_image_embedding(image_id: str) -> None:
    logger.info("Milvus 删除图片向量: image_id=%s", image_id)
    client = get_milvus()
    client.delete(collection_name=IMAGE_COLLECTION, ids=[image_id])
    logger.info("Milvus 向量删除完成: image_id=%s", image_id)
