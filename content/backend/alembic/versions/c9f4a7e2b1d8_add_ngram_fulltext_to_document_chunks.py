"""document_chunks 建 MySQL 8 ngram FULLTEXT 索引（替代 Elasticsearch 关键词召回）

Revision ID: c9f4a7e2b1d8
Revises: b1c2d3e4f5a6
Create Date: 2026-12-22 11:40:00.000000

Elasticsearch 下线后，关键词召回改为对 document_chunks 的文本列做 MySQL 8
ngram 全文检索（见 app/core/mysql_fulltext.py）。ngram_token_size 使用 MySQL
默认值 2，适配中文二元切分。
"""
from __future__ import annotations

from typing import Sequence, Union

from alembic import op

revision: str = "c9f4a7e2b1d8"
down_revision: Union[str, Sequence[str], None] = "b1c2d3e4f5a6"
branch_labels: Union[str, Sequence[str], None] = None
depends_on: Union[str, Sequence[str], None] = None

_INDEX_NAME = "ft_document_chunks_ngram"


def upgrade() -> None:
    op.execute(
        f"CREATE FULLTEXT INDEX {_INDEX_NAME} "
        "ON document_chunks (content, heading_context) WITH PARSER ngram"
    )


def downgrade() -> None:
    op.execute(f"DROP INDEX {_INDEX_NAME} ON document_chunks")
