from __future__ import annotations

from fastapi import APIRouter, Depends

from app.admin.dependencies import get_current_console_user
from app.admin.schemas.auth import AdminUserBrief
from app.admin.schemas.common import success
from app.core.dependencies import StarWkPrincipal
from app.core.exceptions import ForbiddenError

router = APIRouter(prefix="/auth", tags=["认证"])


@router.post("/login")
async def admin_login():
    raise ForbiddenError("BullFlow 本地管理后台登录已关闭，请使用星辰微库统一登录签发的 Token")


@router.get("/me")
async def admin_me(admin: StarWkPrincipal = Depends(get_current_console_user)):
    return success(data=AdminUserBrief.model_validate(admin).model_dump())
