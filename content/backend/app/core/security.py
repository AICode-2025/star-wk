from __future__ import annotations

import re
import uuid
from typing import Any

import bcrypt
from jose import jwt
from jose.exceptions import JWTClaimsError, JWTError

from app.core.config import settings

_BCRYPT_MAX_BYTES = 72
_STAR_WK_SUB_PATTERN = re.compile(r"^[1-9]\d*$")

# star-wk token 的 role 声明 → BullFlow 角色映射。
# 旧 token 缺失 role、role 非字符串或不在表内时统一兜底 user（最低权限）。
DEFAULT_STAR_WK_ROLE = "user"
_STAR_WK_ROLE_MAP = {
    "super_admin": "super_admin",  # star-wk 内置「超管」
    "operator": "admin",           # star-wk 内置「运营」→ BullFlow 管理端 admin
    "admin": "admin",              # 兼容直接签发 admin 的 token
    "user": "user",
    "sales": "sales",
    "finance": "finance",
}

# star-wk 的 user 表主键为 BIGINT 自增；BullFlow 历史表 user_id 为 BINARY(16) UUID。
# 用固定命名空间把 star-wk user_id 确定性映射成 UUIDv5，保证 BullFlow 侧隔离键稳定且可入库。
STAR_WK_USER_NAMESPACE = uuid.UUID("6a4c8f6e-0a2b-5c4d-8e9f-1b2c3d4e5f60")


def _password_bytes(password: str) -> bytes:
    return password.encode("utf-8")[:_BCRYPT_MAX_BYTES]


# ---- Password hashing（仅保留给历史业务模块使用，本地账号登录入口已关闭）----

def hash_password(password: str) -> str:
    return bcrypt.hashpw(_password_bytes(password), bcrypt.gensalt()).decode("utf-8")


def verify_password(plain_password: str, hashed_password: str) -> bool:
    try:
        return bcrypt.checkpw(
            _password_bytes(plain_password),
            hashed_password.encode("utf-8"),
        )
    except (ValueError, TypeError):
        return False


# ---- JWT：只校验 star-wk（ThinkPHP）签发的 C 端 token，不再签发本地 token ----

def decode_star_wk_token(token: str) -> dict[str, Any]:
    """校验 star-wk 签发的 JWT（HS256 + 共享密钥 + iss=xcwk）。

    失败抛 jose.JWTError 子类；成功返回 payload。
    star-wk payload 字段：iss / sub / iat / nbf / exp / jti / role（旧 token 无 role，按 user 兜底）。
    """
    if not token or not isinstance(token, str):
        raise JWTError("empty token")
    secret = settings.JWT_SECRET_KEY
    if len(secret) < 32:
        # 与 star-wk JwtService 一致：密钥长度不足 32 字节一律拒绝（fail-closed）
        raise JWTError("JWT_SECRET_KEY 未配置或长度不足 32 字节")

    payload = jwt.decode(
        token,
        secret,
        algorithms=[settings.JWT_ALGORITHM],
        issuer=settings.JWT_ISSUER,
    )
    if payload.get("iss") != settings.JWT_ISSUER:
        raise JWTClaimsError("Invalid issuer")
    if "exp" not in payload:
        raise JWTClaimsError("missing exp")
    return payload


def parse_star_wk_user_id(payload: dict[str, Any]) -> str:
    """从 star-wk payload 取 user_id（sub 为数字字符串），非法抛 ValueError。"""
    sub = payload.get("sub")
    if isinstance(sub, bool):
        raise ValueError("invalid sub")
    if isinstance(sub, int):
        sub = str(sub)
    if not isinstance(sub, str):
        raise ValueError("invalid sub")
    if _STAR_WK_SUB_PATTERN.fullmatch(sub) is None:
        raise ValueError("invalid sub")
    return sub


def star_wk_user_uuid(star_wk_user_id: str) -> str:
    """把 star-wk 数字 user_id 确定性映射为 UUIDv5（用于 BullFlow 的 user_id 列）。"""
    return str(uuid.uuid5(STAR_WK_USER_NAMESPACE, f"star-wk:user:{star_wk_user_id}"))


def resolve_star_wk_role(payload: dict[str, Any]) -> str:
    """读取 star-wk token 的 role 声明并映射为 BullFlow 角色。

    兜底策略：缺失 role（已签发的旧 token）、非字符串、未知值一律返回 user（最低权限）。
    """
    raw = payload.get("role")
    if not isinstance(raw, str):
        return DEFAULT_STAR_WK_ROLE
    return _STAR_WK_ROLE_MAP.get(raw.strip().lower(), DEFAULT_STAR_WK_ROLE)
