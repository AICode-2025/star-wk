"""埋点上报接口（公开，支持匿名）。

设计：
- 不用 `get_current_user`（它对未登录会抛异常）；改为手动、可选地从 Authorization
  解析出 user_id，匿名放行。
- **埋点失败绝不影响业务**：任何异常都吞掉并返回 accepted=0，前端 fire-and-forget。
"""
from __future__ import annotations

import logging

from fastapi import APIRouter, Depends, Header, Request
from jose.exceptions import JWTError
from sqlalchemy.ext.asyncio import AsyncSession

from app.core.dependencies import get_db
from app.core.security import (
    decode_star_wk_token,
    parse_star_wk_user_id,
    star_wk_user_uuid,
)
from app.schemas.analytics import TrackBatchIn, TrackEventIn
from app.schemas.common import success
from app.services import analytics_service

logger = logging.getLogger(__name__)
router = APIRouter(prefix="/analytics", tags=["埋点"])


def _optional_user_id(authorization: str | None) -> str | None:
    """从 star-wk token（Bearer 或裸 token）尽力解析出 UUID 化 user_id；无效则匿名。"""
    raw = (authorization or "").strip()
    if not raw:
        return None
    token = raw[7:].strip() if raw[:7].lower() == "bearer " else raw
    if not token:
        return None
    try:
        payload = decode_star_wk_token(token)
        return star_wk_user_uuid(parse_star_wk_user_id(payload))
    except (JWTError, ValueError):
        return None


def _client_ip(request: Request) -> str | None:
    xff = request.headers.get("x-forwarded-for")
    if xff:
        return xff.split(",")[0].strip()[:64]
    return request.client.host if request.client else None


async def _ingest(
    db: AsyncSession, items: list[TrackEventIn], request: Request, authorization: str | None
) -> int:
    uid = _optional_user_id(authorization)
    n = await analytics_service.record_events(
        db,
        items,
        user_id=uid,
        ip=_client_ip(request),
        user_agent=request.headers.get("user-agent"),
    )
    await db.commit()
    return n


@router.post("/track")
async def track_event(
    body: TrackEventIn,
    request: Request,
    authorization: str | None = Header(None),
    db: AsyncSession = Depends(get_db),
):
    """单条事件上报。"""
    try:
        n = await _ingest(db, [body], request, authorization)
        return success(data={"accepted": n})
    except Exception:
        await db.rollback()
        logger.warning("[analytics] track 落库失败（已忽略，不影响业务）", exc_info=True)
        return success(data={"accepted": 0})


@router.post("/track/batch")
async def track_batch(
    body: TrackBatchIn,
    request: Request,
    authorization: str | None = Header(None),
    db: AsyncSession = Depends(get_db),
):
    """批量事件上报（前端队列 flush）。"""
    try:
        n = await _ingest(db, body.events, request, authorization)
        return success(data={"accepted": n})
    except Exception:
        await db.rollback()
        logger.warning("[analytics] track/batch 落库失败（已忽略，不影响业务）", exc_info=True)
        return success(data={"accepted": 0})
