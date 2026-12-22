"""star-wk JWT 校验桥接的离线单元测试（不依赖 MySQL / Redis / Milvus）。

覆盖：payload 结构、密钥/算法/签发者校验、过期与篡改、Authorization 头解析、
Bearer/裸 token 兼容、BullFlow 依赖返回 401 语义、启动不初始化本地管理员。
"""
from __future__ import annotations

import time
import uuid
from pathlib import Path

import pytest
from fastapi import Depends, FastAPI
from fastapi.testclient import TestClient
from jose import jwt

from app.admin.dependencies import get_current_admin_user
from app.core.config import settings
from app.core.dependencies import get_current_user
from app.core.exceptions import AppException, app_exception_handler
from app.core.security import (
    STAR_WK_USER_NAMESPACE,
    decode_star_wk_token,
    parse_star_wk_user_id,
    resolve_star_wk_role,
    star_wk_user_uuid,
)

TEST_SECRET = "star-wk-test-secret-0123456789abcdef"  # >= 32 字节，对齐 star-wk 约束


@pytest.fixture(autouse=True)
def _star_wk_settings(monkeypatch):
    monkeypatch.setattr(settings, "JWT_SECRET_KEY", TEST_SECRET)
    monkeypatch.setattr(settings, "JWT_ALGORITHM", "HS256")
    monkeypatch.setattr(settings, "JWT_ISSUER", "xcwk")


def star_wk_token(
    *,
    user_id: str = "42",
    secret: str = TEST_SECRET,
    alg: str = "HS256",
    exp_delta: int = 3600,
    issuer: str | None = "xcwk",
    role: str | None = None,
    drop: tuple[str, ...] = (),
) -> str:
    """按 star-wk JwtService::issue 的 payload 结构手工签 token（role=None 模拟旧 token）。"""
    now = int(time.time())
    payload: dict = {
        "iss": issuer,
        "sub": str(user_id),
        "iat": now,
        "nbf": now,
        "exp": now + exp_delta,
        "jti": uuid.uuid4().hex,
    }
    if role is not None:
        payload["role"] = role
    if issuer is None:
        payload.pop("iss", None)
    for key in drop:
        payload.pop(key, None)
    return jwt.encode(payload, secret, algorithm=alg)


def _client() -> TestClient:
    app = FastAPI()
    app.add_exception_handler(AppException, app_exception_handler)

    @app.get("/protected")
    async def protected(user=Depends(get_current_user)):
        return {"id": user.id, "star_wk_user_id": user.star_wk_user_id, "role": user.role}

    return TestClient(app)


def test_decode_valid_star_wk_token():
    payload = decode_star_wk_token(star_wk_token(user_id="42"))
    assert payload["iss"] == "xcwk"
    assert payload["sub"] == "42"
    assert {"iat", "nbf", "exp", "jti"}.issubset(payload.keys())
    assert parse_star_wk_user_id(payload) == "42"


def test_user_id_maps_to_deterministic_uuid():
    assert STAR_WK_USER_NAMESPACE == uuid.UUID("6a4c8f6e-0a2b-5c4d-8e9f-1b2c3d4e5f60")
    assert star_wk_user_uuid("42") == star_wk_user_uuid("42")
    # 不同 star-wk 用户映射到不同 UUID
    assert star_wk_user_uuid("42") != star_wk_user_uuid("43")
    # 结果必须能写入 BullFlow 的 BINARY(16) user_id 列
    assert uuid.UUID(star_wk_user_uuid("42")).version == 5


def test_tampered_token_rejected():
    token = star_wk_token()
    tampered = token[:-1] + ("a" if token[-1] != "a" else "b")
    with pytest.raises(Exception):
        decode_star_wk_token(tampered)


def test_expired_token_rejected():
    with pytest.raises(Exception) as exc:
        decode_star_wk_token(star_wk_token(exp_delta=-60))
    assert "expired" in type(exc.value).__name__.lower() or "signature" in type(exc.value).__name__.lower()


def test_wrong_secret_and_issuer_and_missing_exp_rejected():
    with pytest.raises(Exception):
        decode_star_wk_token(star_wk_token(secret="another-secret-0123456789abcdefgh"))
    with pytest.raises(Exception):
        decode_star_wk_token(star_wk_token(issuer="evil"))
    with pytest.raises(Exception):
        decode_star_wk_token(star_wk_token(issuer=None))
    with pytest.raises(Exception):
        decode_star_wk_token(star_wk_token(drop=("exp",)))


def test_parse_user_id_rejects_invalid_sub():
    for bad in (None, "", "abc", "0", "-1", "1.5", "4 2"):
        with pytest.raises(ValueError):
            parse_star_wk_user_id({"sub": bad})


def test_http_valid_token_with_bearer_and_raw_header():
    token = star_wk_token(user_id="42")
    client = _client()

    with_bearer = client.get("/protected", headers={"Authorization": f"Bearer {token}"})
    assert with_bearer.status_code == 200
    body = with_bearer.json()
    assert body["star_wk_user_id"] == "42"
    assert body["id"] == star_wk_user_uuid("42")
    assert body["role"] == "user"

    raw = client.get("/protected", headers={"Authorization": token})
    assert raw.status_code == 200
    assert raw.json()["id"] == star_wk_user_uuid("42")


def test_http_tampered_expired_missing_and_garbage_return_401():
    token = star_wk_token()
    tampered = token[:-1] + ("a" if token[-1] != "a" else "b")
    client = _client()

    assert client.get("/protected", headers={"Authorization": f"Bearer {tampered}"}).status_code == 401
    assert client.get("/protected", headers={"Authorization": f"Bearer {star_wk_token(exp_delta=-60)}"}).status_code == 401
    assert client.get("/protected").status_code == 401
    assert client.get("/protected", headers={"Authorization": "Bearer not-a-jwt"}).status_code == 401
    assert client.get("/protected", headers={"Authorization": "Bearer "}).status_code == 401


def _admin_client() -> TestClient:
    app = FastAPI()
    app.add_exception_handler(AppException, app_exception_handler)

    @app.get("/admin/protected")
    async def admin_protected(user=Depends(get_current_admin_user)):
        return {"id": user.id, "role": user.role}

    return TestClient(app)


def test_role_claim_maps_to_bullflow_roles():
    assert resolve_star_wk_role({"role": "super_admin"}) == "super_admin"
    assert resolve_star_wk_role({"role": "operator"}) == "admin"
    assert resolve_star_wk_role({"role": "admin"}) == "admin"
    assert resolve_star_wk_role({"role": "user"}) == "user"
    # 旧 token 缺 role / 非法值 / 非字符串一律兜底 user
    assert resolve_star_wk_role({}) == "user"
    assert resolve_star_wk_role({"role": None}) == "user"
    assert resolve_star_wk_role({"role": "unknown"}) == "user"
    assert resolve_star_wk_role({"role": ["super_admin"]}) == "user"

    client = _client()
    super_token = star_wk_token(user_id="7", role="super_admin")
    operator_token = star_wk_token(user_id="8", role="operator")
    assert client.get("/protected", headers={"Authorization": super_token}).json()["role"] == "super_admin"
    assert client.get("/protected", headers={"Authorization": operator_token}).json()["role"] == "admin"


def test_admin_endpoint_accepts_super_admin_and_operator_rejects_user_and_old_token():
    client = _admin_client()

    super_resp = client.get("/admin/protected", headers={"Authorization": star_wk_token(user_id="7", role="super_admin")})
    assert super_resp.status_code == 200
    assert super_resp.json()["role"] == "super_admin"

    operator_resp = client.get("/admin/protected", headers={"Authorization": star_wk_token(user_id="8", role="operator")})
    assert operator_resp.status_code == 200
    assert operator_resp.json()["role"] == "admin"

    user_resp = client.get("/admin/protected", headers={"Authorization": star_wk_token(user_id="9", role="user")})
    assert user_resp.status_code == 403

    # 旧格式 token（无 role）：不崩，按最低权限 user 兜底 → 管理端 403
    old_resp = client.get("/admin/protected", headers={"Authorization": star_wk_token(user_id="10")})
    assert old_resp.status_code == 403
    assert old_resp.json()["code"] == 40300


def test_startup_does_not_seed_local_admin_or_user_table():
    main_py = (Path(__file__).resolve().parents[1] / "app" / "main.py").read_text(encoding="utf-8")
    assert "ensure_super_admin" not in main_py
    assert "SUPER_ADMIN_" not in main_py
    assert "Default admin" not in main_py
