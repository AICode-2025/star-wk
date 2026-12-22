/**
 * BullFlow 内容创作接口层（/api/v1/*）
 *
 * - 后端保持 BullFlow FastAPI 原样，统一响应：{ code, message, data }（code === 0 成功）
 * - 基址默认本地 BullFlow：http://127.0.0.1:8020/api/v1，可用 VITE_CONTENT_FLOW_API_BASE 覆盖
 * - 鉴权：Authorization: Bearer <token>。优先 VITE_CONTENT_FLOW_TOKEN，其次 localStorage.content_flow_token；
 *   未配置时不带鉴权头，由后端 401 如实回传（不在页面伪造数据）
 * - 静态协议文档走 admin public/legal/*.md，同样收口在本文件，组件内不裸写 fetch
 */

const rawBase = (
  (import.meta.env.VITE_CONTENT_FLOW_API_BASE as string | undefined) ||
  'http://127.0.0.1:8020/api/v1'
)
  .trim()
  .replace(/\/+$/, '')

export const CONTENT_FLOW_BASE_URL = rawBase

export class ContentFlowError extends Error {
  readonly code: number
  readonly status: number

  constructor(message: string, code = 0, status = 0) {
    super(message)
    this.name = 'ContentFlowError'
    this.code = code
    this.status = status
  }
}

export function contentFlowErrorText(error: unknown, fallback = '操作失败，请稍后重试'): string {
  if (error instanceof ContentFlowError) {
    return error.code ? `错误码 ${error.code}：${error.message}` : error.message
  }
  if (error instanceof Error && error.message) return error.message
  return fallback
}

function resolveContentFlowToken(): string {
  const envToken = ((import.meta.env.VITE_CONTENT_FLOW_TOKEN as string | undefined) || '').trim()
  if (envToken) return envToken
  try {
    return (window.localStorage.getItem('content_flow_token') || '').trim()
  } catch {
    return ''
  }
}

type QueryValue = string | number | undefined

async function contentFlowRequest<T>(
  path: string,
  options: { method?: string; query?: Record<string, QueryValue>; body?: unknown } = {},
): Promise<T> {
  const { method = 'GET', query, body } = options
  let url = `${CONTENT_FLOW_BASE_URL}${path.startsWith('/') ? path : `/${path}`}`
  if (query) {
    const params = new URLSearchParams()
    for (const [key, value] of Object.entries(query)) {
      if (value !== undefined && value !== '') params.append(key, String(value))
    }
    const search = params.toString()
    if (search) url += `?${search}`
  }
  const headers = new Headers({ Accept: 'application/json' })
  if (body !== undefined) headers.set('Content-Type', 'application/json')
  const token = resolveContentFlowToken()
  if (token) headers.set('Authorization', `Bearer ${token}`)

  let response: Response
  try {
    response = await fetch(url, {
      method,
      headers,
      body: body === undefined ? undefined : JSON.stringify(body),
    })
  } catch {
    throw new ContentFlowError('网络异常，请检查内容创作后端是否可用', -1, 0)
  }

  let payload: { code?: number; message?: string; data?: unknown } | null = null
  try {
    const text = await response.text()
    payload = text ? (JSON.parse(text) as { code?: number; message?: string; data?: unknown }) : null
  } catch {
    payload = null
  }

  if (!response.ok) {
    throw new ContentFlowError(
      payload?.message || `请求失败（HTTP ${response.status}）`,
      payload?.code ?? response.status,
      response.status,
    )
  }
  if (!payload) {
    throw new ContentFlowError('响应解析失败', -1, response.status)
  }
  if (payload.code !== 0) {
    throw new ContentFlowError(payload.message || '请求失败', payload.code ?? -1, response.status)
  }
  return payload.data as T
}

/* ===== 通用类型（与 BullFlow backend/app/schemas 对齐） ===== */

export interface ContentFlowPaginatedData<T> {
  items: T[]
  total: number
  page: number
  page_size: number
  pages: number
}

/* ===== 企业信息（/companies） ===== */

export interface Company {
  id: string
  user_id: string
  name: string
  description: string | null
  industry: string | null
  website: string | null
  logo: string | null
  contact_email: string | null
  contact_phone: string | null
  address: string | null
  extra_info: Record<string, unknown> | null
  created_at: string
  updated_at: string
}

export interface CompanyCreatePayload {
  name: string
  description?: string
  industry?: string
  website?: string
  logo?: string
  contact_email?: string
  contact_phone?: string
  address?: string
  extra_info?: Record<string, unknown>
}

export type CompanyUpdatePayload = Partial<CompanyCreatePayload>

export function listCompanies(
  params: { page?: number; page_size?: number } = {},
): Promise<ContentFlowPaginatedData<Company>> {
  return contentFlowRequest<ContentFlowPaginatedData<Company>>('/companies', {
    query: { page: params.page, page_size: params.page_size },
  })
}

export function createCompany(payload: CompanyCreatePayload): Promise<Company> {
  return contentFlowRequest<Company>('/companies', { method: 'POST', body: payload })
}

export function updateCompany(id: string, payload: CompanyUpdatePayload): Promise<Company> {
  return contentFlowRequest<Company>(`/companies/${id}`, { method: 'PUT', body: payload })
}

export function deleteCompany(id: string): Promise<null> {
  return contentFlowRequest<null>(`/companies/${id}`, { method: 'DELETE' })
}

/* ===== 工作台（/dashboard/stats） ===== */

export interface DashboardSummary {
  documents: number
  images: number
  videos: number
  chats: number
  generations: number
  recentDocuments: RecentDocument[]
}

export interface RecentDocument {
  id: string
  title: string
  fileSize: number | null
  status: string
  createdAt: string | null
}

export function getDashboardSummary(recentLimit = 5): Promise<DashboardSummary> {
  return contentFlowRequest<DashboardSummary>('/dashboard/stats', {
    query: { recent_limit: recentLimit },
  })
}

/* ===== 积分/用量明细（/billing/credit-transactions） ===== */

export type CreditTxDirection = 'debit' | 'credit'

export type CreditTxBizType =
  | 'chat'
  | 'article'
  | 'image'
  | 'video'
  | 'distribution'
  | 'grant_subscription'
  | 'grant_addon'
  | 'admin_adjust'

export interface CreditTransaction {
  id: string
  direction: CreditTxDirection
  amount: number
  source: string
  biz_type: string
  biz_ref_type: string | null
  biz_ref_id: string | null
  model_id: string | null
  unit_price: number | null
  units: number | null
  balance_after_sub: number
  balance_after_addon: number
  remark: string | null
  created_at: string | null
}

export function listCreditTransactions(params: {
  page?: number
  page_size?: number
  biz_type?: string
  direction?: CreditTxDirection | ''
} = {}): Promise<ContentFlowPaginatedData<CreditTransaction>> {
  return contentFlowRequest<ContentFlowPaginatedData<CreditTransaction>>(
    '/billing/credit-transactions',
    {
      query: {
        page: params.page,
        page_size: params.page_size,
        biz_type: params.biz_type || undefined,
        direction: params.direction || undefined,
      },
    },
  )
}

/* ===== 协议/隐私政策静态文档（admin public/legal/） ===== */

export type LegalDocKey = 'agreement' | 'privacy'

export async function fetchLegalMarkdown(doc: LegalDocKey): Promise<string> {
  const base = doc === 'privacy' ? 'privacy-policy' : 'user-agreement'
  const url = `${import.meta.env.BASE_URL}legal/${base}.zh.md`
  let response: Response
  try {
    response = await fetch(url)
  } catch {
    throw new ContentFlowError('协议文档加载失败', -1, 0)
  }
  if (!response.ok) {
    throw new ContentFlowError(`协议文档加载失败（HTTP ${response.status}）`, response.status, response.status)
  }
  return response.text()
}
