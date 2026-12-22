from __future__ import annotations

from fastapi import Depends, Header

from app.core.dependencies import StarWkPrincipal, authenticate_star_wk
from app.core.exceptions import ForbiddenError

_ADMIN_ROLES = frozenset({"super_admin", "admin"})


async def get_current_admin_user(
    authorization: str | None = Header(None, description="star-wk 签发的 JWT，可带或不带 Bearer 前缀"),
) -> StarWkPrincipal:
    """校验 star-wk JWT 并校验管理员角色；不再查询 BullFlow 本地 users 表。"""
    user = authenticate_star_wk(authorization)
    if user.role not in _ADMIN_ROLES:
        raise ForbiddenError("需要管理员角色")
    return user


async def get_current_super_admin(user: StarWkPrincipal = Depends(get_current_admin_user)) -> StarWkPrincipal:
    """仅允许 super_admin 修改计费总配置等高敏操作。"""
    if user.role != "super_admin":
        raise ForbiddenError("需要超级管理员")
    return user


_CONSOLE_ROLES = frozenset({"super_admin", "admin", "sales", "finance"})


async def get_current_console_user(
    authorization: str | None = Header(None, description="star-wk 签发的 JWT，可带或不带 Bearer 前缀"),
) -> StarWkPrincipal:
    """可登录后台控制台的用户：管理员 + 销售（销售仅能访问自己的看板接口）。"""
    user = authenticate_star_wk(authorization)
    if user.role not in _CONSOLE_ROLES:
        raise ForbiddenError("无权访问管理后台")
    return user


async def get_current_sales_user(user: StarWkPrincipal = Depends(get_current_console_user)) -> StarWkPrincipal:
    """仅销售本人：用于销售自助看板接口。"""
    if user.role != "sales":
        raise ForbiddenError("需要销售角色")
    return user


_FINANCE_ROLES = frozenset({"super_admin", "admin", "finance"})


async def get_current_finance_user(user: StarWkPrincipal = Depends(get_current_console_user)) -> StarWkPrincipal:
    """订单核销 + 财务报表：财务 / 管理员可访问。"""
    if user.role not in _FINANCE_ROLES:
        raise ForbiddenError("需要财务或管理员角色")
    return user
