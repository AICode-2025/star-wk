from __future__ import annotations

from collections.abc import AsyncGenerator
from dataclasses import dataclass, field
from typing import Any

from fastapi import Depends, Header
from jose.exceptions import ExpiredSignatureError, JWTError
from sqlalchemy.ext.asyncio import AsyncSession

from app.core.database import async_session_factory
from app.core.exceptions import AuthenticationError, ForbiddenError, TokenExpiredError
from app.core.security import (
    decode_star_wk_token,
    parse_star_wk_user_id,
    star_wk_user_uuid,
)

_ALLOWED_ROLES = frozenset({"super_admin", "admin", "user", "sales", "finance"})


@dataclass
class StarWkPrincipal:
    """由 star-wk（ThinkPHP）JWT 解析出的调用者。

    BullFlow 不再查询/维护自己的用户表：`id` 是 star-wk 数字 user_id 的确定性 UUIDv5 映射，
    用于 BullFlow 既有 BINARY(16) user_id 列的数据隔离；`role` 默认 user，
    仅当 star-wk 未来在 token 里显式签发合法 role 时才采用。
    """

    id: str
    star_wk_user_id: str
    role: str = "user"
    status: str = "active"
    email: str = ""
    phone: str | None = None
    nickname: str | None = None
    avatar: str | None = None
    language: str = "zh-CN"
    has_password: bool = False
    password_hash: str = ""
    claims: dict[str, Any] = field(default_factory=dict)


async def get_db() -> AsyncGenerator[AsyncSession, None]:
    async with async_session_factory() as session:
        try:
            yield session
            await session.commit()
        except Exception:
            await session.rollback()
            raise


def extract_bearer_token(authorization: str | None) -> str:
    """解析 Authorization 头：兼容 `Bearer <token>` 与 star-wk 的裸 `<token>`。"""
    raw = (authorization or "").strip()
    if not raw:
        raise AuthenticationError("未登录")
    if raw[:7].lower() == "bearer ":
        raw = raw[7:].strip()
    if not raw:
        raise AuthenticationError("未登录")
    return raw


def authenticate_star_wk(authorization: str | None) -> StarWkPrincipal:
    """校验 star-wk JWT 并返回调用者；任何校验失败抛 401 语义异常。"""
    token = extract_bearer_token(authorization)
    try:
        payload = decode_star_wk_token(token)
    except ExpiredSignatureError:
        raise TokenExpiredError("登录已过期，请重新登录")
    except JWTError:
        raise AuthenticationError("Token 无效")
    try:
        star_user_id = parse_star_wk_user_id(payload)
    except ValueError:
        raise AuthenticationError("Token 无效")

    role = payload.get("role")
    if not isinstance(role, str) or role not in _ALLOWED_ROLES:
        role = "user"

    return StarWkPrincipal(
        id=star_wk_user_uuid(star_user_id),
        star_wk_user_id=star_user_id,
        role=role,
        claims=payload,
    )


async def get_current_user(
    authorization: str | None = Header(None, description="star-wk 签发的 JWT，可带或不带 Bearer 前缀"),
) -> StarWkPrincipal:
    """校验 star-wk JWT；不查询 BullFlow 本地 users 表，不使用本地黑名单。"""
    return authenticate_star_wk(authorization)


ROLE_HIERARCHY = {"super_admin": 3, "admin": 2, "user": 1, "sales": 1, "finance": 1}


def require_role(*allowed_roles: str):
    """Return a dependency that checks the role carried by star-wk token."""

    async def _checker(current_user: StarWkPrincipal = Depends(get_current_user)):
        if current_user.role not in allowed_roles:
            raise ForbiddenError("权限不足")
        return current_user

    return _checker
