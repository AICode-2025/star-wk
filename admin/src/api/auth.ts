import type { CurrentAdmin, LoginData, LoginRequest } from '@/types'
import { clearCsrfToken, request, setCsrfToken } from './http'

/** 后台登录：POST /adminapi/auth/login（Session Cookie + csrf_token） */
export async function login(payload: LoginRequest): Promise<LoginData> {
  const data = await request<LoginData>('/auth/login', {
    method: 'POST',
    body: payload,
    silent: true,
  })
  setCsrfToken(data.csrf_token)
  return data
}

/** 当前登录管理员：GET /adminapi/auth/me */
export function fetchMe(): Promise<CurrentAdmin> {
  return request<CurrentAdmin>('/auth/me', { silent: true })
}

/** 后台登出：POST /adminapi/auth/logout（需 CSRF 头） */
export async function logout(): Promise<void> {
  try {
    await request<null>('/auth/logout', { method: 'POST', silent: true })
  } finally {
    clearCsrfToken()
  }
}
