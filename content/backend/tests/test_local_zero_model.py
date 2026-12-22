"""本地零模型改造的离线单元测试（不依赖外部网络 / MySQL / Milvus）。"""
from __future__ import annotations

import asyncio

import pytest

from app.core.config import settings
from app.services import clip_service, embedding_service, llm_service


def test_provider_enum_contains_deepseek_and_unsupported():
    assert llm_service.LLMProvider.DEEPSEEK.value == "deepseek"
    assert llm_service.LLMProvider.CLAUDE.value == "claude"
    assert llm_service.LLMProvider.GEMINI.value == "gemini"


def test_claude_gemini_unsupported_error():
    svc = llm_service.LLMService()
    for p in ("claude", "gemini"):
        with pytest.raises(Exception) as exc:
            svc.get_client(p)
        assert "暂不支持" in str(exc.value)


def test_deepseek_client_uses_configured_base_url():
    svc = llm_service.LLMService()
    old = (settings.DEEPSEEK_BASE_URL, settings.DEEPSEEK_API_KEY)
    settings.DEEPSEEK_BASE_URL = "https://api.deepseek.com/v1"
    settings.DEEPSEEK_API_KEY = "sk-test"
    try:
        client = svc.get_client("deepseek")
        assert str(client.base_url).rstrip("/") == "https://api.deepseek.com/v1"
        assert client.api_key == "sk-test"
        assert svc._default_model_for("deepseek") == settings.DEEPSEEK_MODELS.split(",")[0]
    finally:
        settings.DEEPSEEK_BASE_URL, settings.DEEPSEEK_API_KEY = old


def test_embedding_not_configured_raises():
    old = (settings.EMBEDDING_BASE_URL, settings.EMBEDDING_API_KEY)
    settings.EMBEDDING_BASE_URL = ""
    settings.EMBEDDING_API_KEY = ""
    try:
        with pytest.raises(embedding_service.EmbeddingNotConfiguredError):
            asyncio.run(embedding_service.encode_texts(["hello"]))
    finally:
        settings.EMBEDDING_BASE_URL, settings.EMBEDDING_API_KEY = old


def test_clip_disabled_raises_clear_error():
    old = settings.CLIP_ENABLED
    settings.CLIP_ENABLED = False
    try:
        with pytest.raises(clip_service.ClipNotConfiguredError):
            clip_service.ensure_clip_available()
    finally:
        settings.CLIP_ENABLED = old


def test_text_splitter_no_local_model_download():
    from app.utils.text_splitter import split_text

    text = "# 标题\n\n第一段内容。第二句内容。\n\n第二段也有内容。"
    chunks = split_text(text)
    assert chunks
    assert all(isinstance(c, str) for c in chunks)
    src = open("app/utils/text_splitter.py", encoding="utf-8").read()
    assert "from wtpsplit" not in src and "import wtpsplit" not in src
    assert "from sentence_transformers" not in src
