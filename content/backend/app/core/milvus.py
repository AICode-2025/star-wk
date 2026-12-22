from __future__ import annotations

import logging
from pathlib import Path

from pymilvus import (
    CollectionSchema,
    DataType,
    FieldSchema,
    MilvusClient,
)

from app.core.config import settings

logger = logging.getLogger(__name__)

milvus_client: MilvusClient | None = None

TEXT_COLLECTION = "text_embeddings"
IMAGE_COLLECTION = "image_embeddings"
TEXT_EMBEDDING_DIM = 1024  # BGE-M3
IMAGE_EMBEDDING_DIM = 768  # CLIP


def is_milvus_lite() -> bool:
    """是否使用内嵌 Milvus Lite（本地文件，无 etcd / MinIO / 独立进程）。"""
    return settings.MILVUS_MODE.strip().lower() in ("lite", "local", "embedded")


def init_milvus() -> MilvusClient:
    global milvus_client
    if is_milvus_lite():
        lite_path = Path(settings.MILVUS_LITE_PATH)
        lite_path.parent.mkdir(parents=True, exist_ok=True)
        uri = str(lite_path)
        milvus_client = MilvusClient(uri=uri)
        logger.info("Milvus Lite opened at %s", uri)
    else:
        uri = f"http://{settings.MILVUS_HOST}:{settings.MILVUS_PORT}"
        milvus_client = MilvusClient(uri=uri)
        logger.info("Milvus connected at %s", uri)
    _ensure_collections()
    return milvus_client


def _ensure_collections() -> None:
    assert milvus_client is not None

    # Milvus Lite 不支持 Trie 等标量索引，仅建向量索引；过滤条件仍可直接生效
    lite = is_milvus_lite()

    if not milvus_client.has_collection(TEXT_COLLECTION):
        schema = CollectionSchema(fields=[
            FieldSchema("id", DataType.VARCHAR, is_primary=True, max_length=36),
            FieldSchema("user_id", DataType.VARCHAR, max_length=36),
            FieldSchema("document_id", DataType.VARCHAR, max_length=36),
            FieldSchema("embedding", DataType.FLOAT_VECTOR, dim=TEXT_EMBEDDING_DIM),
        ])
        text_index = milvus_client.prepare_index_params()
        # Milvus Lite 仅支持 FLAT / IVF_FLAT / AUTOINDEX，不支持 HNSW
        text_index.add_index(
            field_name="embedding",
            index_type="FLAT" if lite else "HNSW",
            metric_type="COSINE",
            params={} if lite else {"M": 16, "efConstruction": 256},
        )
        if not lite:
            text_index.add_index(
                field_name="user_id",
                index_type="Trie",
            )
        milvus_client.create_collection(
            collection_name=TEXT_COLLECTION,
            schema=schema,
            index_params=text_index,
        )
        logger.info("Created Milvus collection: %s", TEXT_COLLECTION)

    if not milvus_client.has_collection(IMAGE_COLLECTION):
        schema = CollectionSchema(fields=[
            FieldSchema("id", DataType.VARCHAR, is_primary=True, max_length=36),
            FieldSchema("user_id", DataType.VARCHAR, max_length=36),
            FieldSchema("embedding", DataType.FLOAT_VECTOR, dim=IMAGE_EMBEDDING_DIM),
        ])
        img_index = milvus_client.prepare_index_params()
        img_index.add_index(
            field_name="embedding",
            index_type="FLAT" if lite else "HNSW",
            metric_type="COSINE",
            params={} if lite else {"M": 16, "efConstruction": 256},
        )
        if not lite:
            img_index.add_index(
                field_name="user_id",
                index_type="Trie",
            )
        milvus_client.create_collection(
            collection_name=IMAGE_COLLECTION,
            schema=schema,
            index_params=img_index,
        )
        logger.info("Created Milvus collection: %s", IMAGE_COLLECTION)


def get_milvus() -> MilvusClient:
    if milvus_client is None:
        raise RuntimeError("Milvus not initialised – call init_milvus() first")
    return milvus_client


def close_milvus() -> None:
    global milvus_client
    if milvus_client is not None:
        milvus_client.close()
        milvus_client = None
