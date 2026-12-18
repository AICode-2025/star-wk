/**
 * 管理后台统一请求层。
 * 依据 contracts/admin.yaml 与 docs/05-开发文档/开发规范与接口约定.md
 * - 统一响应：{ code, message, data, request_id }，code === 0 为成功
 * - 分页：请求 page（从 1 开始）/ page_size（默认 20，最大 100）；响应 data.{list,total,page,page_size}
 * - 鉴权：Session Cookie（credentials: include）+ CSRF 头 X-CSRF-Token（值来自 csrf_token Cookie 或登录响应）
 */

import { ElMessage } from 'element-plus'

export interface ApiResponse<T = unknown> {
  code: number
  message: string
  data: T
  request_id: string
}

export interface PageQuery {
  page?: number
  page_size?: number
}

export interface PageResult<T> {
  list: T[]
  total: number
  page: number
  page_size: number
}

export class ApiError extends Error {
  readonly code: number
  readonly requestId: string
  readonly status: number
  readonly data: unknown

  constructor(code: number, message: string, requestId = '', status = 0, data: unknown = null) {
    super(message)
    this.name = 'ApiError'
    this.code = code
    this.requestId = requestId
    this.status = status
    this.data = data
  }
}

export interface UnauthorizedContext {
  path: string
  error: ApiError
}

type UnauthorizedHandler = (context: UnauthorizedContext) => void

let unauthorizedHandler: UnauthorizedHandler | null = null

/** 由应用入口注册 401 处理（清会话并跳转登录页） */
export function setUnauthorizedHandler(handler: UnauthorizedHandler): void {
  unauthorizedHandler = handler
}

export type QueryValue = string | number | boolean | null | undefined

export interface RequestOptions extends Omit<RequestInit, 'body'> {
  body?: unknown
  query?: Record<string, QueryValue>
  /** 为 true 时不弹出统一错误提示（由调用方自行处理） */
  silent?: boolean
}

const rawBase = (
  import.meta.env.VITE_API_BASE ||
  import.meta.env.VITE_API_BASE_URL ||
  'http://127.0.0.1:8899'
)
  .trim()
  .replace(/\/+$/, '')

/** 管理接口基址，默认 http://127.0.0.1:8899/adminapi */
export const API_BASE_URL = rawBase.endsWith('/adminapi') ? rawBase : `${rawBase}/adminapi`

const CSRF_COOKIE_NAME = 'csrf_token'
const CSRF_HEADER_NAME = 'X-CSRF-Token'

let csrfTokenCache = ''

/** 登录响应返回的 csrf_token 作为 Cookie 不可读时的后备 */
export function setCsrfToken(token: string): void {
  csrfTokenCache = token
}

export function clearCsrfToken(): void {
  csrfTokenCache = ''
}

function readCookie(name: string): string {
  const prefix = `${name}=`
  const parts = document.cookie ? document.cookie.split('; ') : []
  for (const part of parts) {
    if (part.startsWith(prefix)) {
      return decodeURIComponent(part.slice(prefix.length))
    }
  }
  return ''
}

function resolveCsrfToken(): string {
  return readCookie(CSRF_COOKIE_NAME) || csrfTokenCache
}

function buildUrl(path: string, query?: Record<string, QueryValue>): string {
  const normalizedPath = path.startsWith('/') ? path : `/${path}`
  const url = `${API_BASE_URL}${normalizedPath}`
  if (!query) return url
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(query)) {
    if (value !== undefined && value !== null && value !== '') {
      params.append(key, String(value))
    }
  }
  const search = params.toString()
  return search ? `${url}?${search}` : url
}

async function parsePayload<T>(response: Response): Promise<Partial<ApiResponse<T>> | null> {
  try {
    const text = await response.text()
    if (!text) return null
    return JSON.parse(text) as Partial<ApiResponse<T>>
  } catch {
    return null
  }
}

function fail(error: ApiError, silent: boolean, path: string, notifyUnauthorized: boolean): never {
  if (!silent) {
    ElMessage.error(error.message)
  }
  if (error.status === 401 && notifyUnauthorized) {
    unauthorizedHandler?.({ path, error })
  }
  throw error
}

/** 无后端预览开关：仅 VITE_USE_MOCK=true 时启用内存 mock，默认走真实 API */
async function runMock<T>(
  path: string,
  method: string,
  body: unknown,
  query: Record<string, QueryValue> | undefined,
  silent: boolean,
): Promise<T> {
  try {
    const { mockRequest } = await import('./mock')
    return await mockRequest<T>(path, method, body, query)
  } catch (error) {
    const apiError =
      error instanceof ApiError ? error : new ApiError(-1, errorMessage(error, 'Mock 请求失败'))
    if (!silent) {
      ElMessage.error(apiError.message)
    }
    if (apiError.status === 401) {
      unauthorizedHandler?.({ path, error: apiError })
    }
    throw apiError
  }
}

export async function request<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const { body, query, headers: customHeaders, silent = false, ...init } = options
  const method = (init.method ?? 'GET').toUpperCase()
  if (import.meta.env.VITE_USE_MOCK === 'true') {
    return runMock<T>(path, method, body, query, silent)
  }
  const headers = new Headers(customHeaders)
  headers.set('Accept', 'application/json')
  if (body !== undefined) {
    headers.set('Content-Type', 'application/json')
  }
  const csrfToken = resolveCsrfToken()
  if (csrfToken) {
    headers.set(CSRF_HEADER_NAME, csrfToken)
  }

  let response: Response
  try {
    response = await fetch(buildUrl(path, query), {
      ...init,
      method,
      headers,
      credentials: 'include',
      body: body === undefined ? undefined : JSON.stringify(body),
    })
  } catch {
    return fail(new ApiError(-1, '网络异常，请检查后端服务是否可用'), silent, path, false)
  }

  if (response.status === 204) {
    return undefined as T
  }

  const payload = await parsePayload<T>(response)

  if (response.status === 401) {
    const error = new ApiError(
      payload?.code ?? 401,
      payload?.message || '登录已过期，请重新登录',
      payload?.request_id ?? '',
      401,
      payload?.data ?? null,
    )
    return fail(error, silent, path, true)
  }

  if (!response.ok) {
    const error = new ApiError(
      payload?.code ?? response.status,
      payload?.message || `请求失败（HTTP ${response.status}）`,
      payload?.request_id ?? '',
      response.status,
      payload?.data ?? null,
    )
    return fail(error, silent, path, false)
  }

  if (!payload) {
    return fail(new ApiError(-1, '响应解析失败', '', response.status), silent, path, false)
  }

  if (payload.code !== 0) {
    const error = new ApiError(
      payload.code ?? -1,
      payload.message || '请求失败',
      payload.request_id ?? '',
      response.status,
      payload.data ?? null,
    )
    return fail(error, silent, path, false)
  }

  return payload.data as T
}

export function errorMessage(error: unknown, fallback = '操作失败，请稍后重试'): string {
  if (error instanceof ApiError) return error.message
  if (error instanceof Error && error.message) return error.message
  return fallback
}

/** 将契约返回的相对上传地址解析为可请求地址（如 /adminapi/uploads/local?...） */
export function resolveUploadUrl(url: string): string {
  if (/^https?:\/\//i.test(url)) return url
  if (url.startsWith('/adminapi')) return `${API_BASE_URL}${url.slice('/adminapi'.length)}`
  if (url.startsWith('/')) return `${API_BASE_URL}${url}`
  return `${API_BASE_URL}/${url}`
}

export interface BinaryUploadOptions {
  method?: string
  headers?: Record<string, string>
  /** 携带后台 Session Cookie 与 X-CSRF-Token（local mock 直传需要；COS 预签名直传不需要） */
  withAuth?: boolean
  silent?: boolean
}

/** 二进制上传请求（PUT /uploads/local 等），响应仍按统一 Envelope 解析 */
export async function uploadBinary<T>(url: string, body: Blob | FormData, options: BinaryUploadOptions = {}): Promise<T> {
  const { method = 'PUT', headers: customHeaders, withAuth = false, silent = false } = options
  const headers = new Headers(customHeaders)
  if (withAuth) {
    headers.set('Accept', 'application/json')
    const csrfToken = resolveCsrfToken()
    if (csrfToken) headers.set(CSRF_HEADER_NAME, csrfToken)
  }
  let response: Response
  try {
    response = await fetch(resolveUploadUrl(url), {
      method,
      headers,
      credentials: withAuth ? 'include' : 'omit',
      body,
    })
  } catch {
    return fail(new ApiError(-1, '网络异常，请检查后端服务是否可用'), silent, url, false)
  }
  const payload = await parsePayload<T>(response)
  if (response.status === 401) {
    const error = new ApiError(
      payload?.code ?? 401,
      payload?.message || '登录已过期，请重新登录',
      payload?.request_id ?? '',
      401,
      payload?.data ?? null,
    )
    return fail(error, silent, url, true)
  }
  if (!response.ok) {
    const error = new ApiError(
      payload?.code ?? response.status,
      payload?.message || `上传失败（HTTP ${response.status}）`,
      payload?.request_id ?? '',
      response.status,
      payload?.data ?? null,
    )
    return fail(error, silent, url, false)
  }
  if (!payload) {
    return fail(new ApiError(-1, '响应解析失败', '', response.status), silent, url, false)
  }
  if (payload.code !== 0) {
    const error = new ApiError(
      payload.code ?? -1,
      payload.message || '上传失败',
      payload.request_id ?? '',
      response.status,
      payload.data ?? null,
    )
    return fail(error, silent, url, false)
  }
  return payload.data as T
}
