from __future__ import annotations

from fastapi import APIRouter

from app.core.exceptions import ForbiddenError

router = APIRouter(prefix="/auth", tags=["认证"])

_DISABLED_MESSAGE = "BullFlow 本地账号入口已关闭，请使用星辰微库统一登录签发的 Token"


def _disabled() -> None:
    raise ForbiddenError(_DISABLED_MESSAGE)


@router.post("/login")
async def login():
    _disabled()


@router.post("/send-sms-code")
async def send_sms_code():
    _disabled()


@router.post("/register")
async def register():
    _disabled()


@router.post("/login-by-phone-password")
async def login_by_phone_password():
    _disabled()


@router.post("/login-by-sms")
async def login_by_sms():
    _disabled()


@router.post("/reset-password")
async def reset_password():
    _disabled()


@router.post("/forgot-password")
async def forgot_password():
    _disabled()


@router.post("/refresh")
async def refresh_token():
    _disabled()


@router.post("/logout")
async def logout():
    _disabled()


@router.get("/me")
async def get_me():
    _disabled()


@router.put("/me")
async def update_me():
    _disabled()


@router.post("/change-password")
async def change_password():
    _disabled()


@router.put("/me/phone")
async def update_my_phone():
    _disabled()
