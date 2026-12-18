/** 公开只读 API 客户端（仅使用 openapi.yaml 已定义端点）。
 *  web/ 不携带 JWT，不调用管理端；channel=web 走公开渠道口径。
 */
import type {
  ApiEnvelope,
  ApiErrorBody,
  ArticleDetail,
  ArticleListItem,
  CategoryTreeNode,
  PageData,
  ResourceDetail,
  ResourceListItem,
  SignedDownloadUrl,
  SignedLinkRedirect,
  Tag
} from '../shared/types'
import { emptyPage } from '../shared/format'

export class ApiRequestError extends Error {
  status: number
  code: number

  constructor(message: string, status = 0, code = 0) {
    super(message)
    this.name = 'ApiRequestError'
    this.status = status
    this.code = code
  }
}

export type QueryValue = string | number | boolean | null | undefined

function normalizeApiBase(apiBase: string): string {
  return String(apiBase || '').trim().replace(/\/+$/, '')
}

function buildUrl(apiBase: string, path: string, query?: Record<string, QueryValue>): string {
  const base = normalizeApiBase(apiBase)
  const cleanPath = String(path || '').replace(/^\/+/, '')
  let url = `${base}/${cleanPath}`
  if (query) {
    const params = new URLSearchParams()
    for (const key of Object.keys(query)) {
      const value = query[key]
      if (value === undefined || value === null || value === '') continue
      params.set(key, String(value))
    }
    const qs = params.toString()
    if (qs !== '') url += `?${qs}`
  }
  return url
}

function cleanQuery(query: Record<string, QueryValue>): Record<string, QueryValue> {
  const out: Record<string, QueryValue> = {}
  for (const key of Object.keys(query)) {
    if (query[key] !== undefined) out[key] = query[key]
  }
  return out
}

async function request<T>(apiBase: string, path: string, query?: Record<string, QueryValue>, timeoutMs = 8000): Promise<T> {
  const url = buildUrl(apiBase, path, query)
  const controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), timeoutMs)
  try {
    const res = await fetch(url, {
      method: 'GET',
      headers: { Accept: 'application/json' },
      signal: controller.signal
    })
    let body: unknown = null
    try {
      body = await res.json()
    } catch {
      body = null
    }
    if (!res.ok) {
      const errBody = body as ApiErrorBody | null
      throw new ApiRequestError(errBody?.message || `HTTP ${res.status}`, res.status, Number(errBody?.code || 0))
    }
    const envelope = body as ApiEnvelope<T> | null
    if (!envelope || envelope.code !== 0) {
      throw new ApiRequestError(envelope?.message || '请求失败', res.status, Number(envelope?.code || 0))
    }
    return envelope.data
  } catch (err) {
    if (err instanceof ApiRequestError) throw err
    if (err instanceof Error && err.name === 'AbortError') {
      throw new ApiRequestError('请求超时', 0, 0)
    }
    throw new ApiRequestError(err instanceof Error ? err.message : '网络异常', 0, 0)
  } finally {
    clearTimeout(timer)
  }
}

export interface ResourceListParams {
  page?: number
  page_size?: number
  category_id?: number
  tag_id?: number
  type?: string
  sort?: string
  slug?: string
  channel?: string
}

export function listResources(apiBase: string, params: ResourceListParams = {}): Promise<PageData<ResourceListItem>> {
  return request<PageData<ResourceListItem>>(apiBase, '/resources', cleanQuery({
    channel: 'web',
    ...params
  }))
}

export function getResource(apiBase: string, resourceId: number, channel = 'web'): Promise<ResourceDetail> {
  return request<ResourceDetail>(apiBase, `/resources/${encodeURIComponent(String(resourceId))}`, { channel })
}

export async function findResourceBySlug(apiBase: string, slug: string): Promise<ResourceListItem | null> {
  const page = await listResources(apiBase, { slug, page: 1, page_size: 1, channel: 'web' })
  return Array.isArray(page.list) && page.list.length > 0 ? page.list[0] : null
}

export interface ArticleListParams {
  page?: number
  page_size?: number
  tag?: string
  sort?: string
  slug?: string
  channel?: string
}

export function listArticles(apiBase: string, params: ArticleListParams = {}): Promise<PageData<ArticleListItem>> {
  return request<PageData<ArticleListItem>>(apiBase, '/articles', cleanQuery({
    channel: 'web',
    ...params
  }))
}

export function getArticle(apiBase: string, articleId: number, channel = 'web'): Promise<ArticleDetail> {
  return request<ArticleDetail>(apiBase, `/articles/${encodeURIComponent(String(articleId))}`, { channel })
}

export async function findArticleBySlug(apiBase: string, slug: string): Promise<ArticleListItem | null> {
  const page = await listArticles(apiBase, { slug, page: 1, page_size: 1, channel: 'web' })
  return Array.isArray(page.list) && page.list.length > 0 ? page.list[0] : null
}

export function listWeeklies(apiBase: string, params: ArticleListParams = {}): Promise<PageData<ArticleListItem>> {
  return request<PageData<ArticleListItem>>(apiBase, '/weeklies', cleanQuery({
    channel: 'web',
    ...params
  }))
}

export function getWeekly(apiBase: string, articleId: number, channel = 'web'): Promise<ArticleDetail> {
  return request<ArticleDetail>(apiBase, `/weeklies/${encodeURIComponent(String(articleId))}`, { channel })
}

export async function findWeeklyBySlug(apiBase: string, slug: string): Promise<ArticleListItem | null> {
  const page = await listWeeklies(apiBase, { slug, page: 1, page_size: 1, channel: 'web' })
  return Array.isArray(page.list) && page.list.length > 0 ? page.list[0] : null
}

export function getCategoryTree(apiBase: string): Promise<CategoryTreeNode[]> {
  return request<CategoryTreeNode[]>(apiBase, '/categories/tree')
}

export interface TagListParams {
  page?: number
  page_size?: number
  keyword?: string
  sort?: string
}

export function listTags(apiBase: string, params: TagListParams = {}): Promise<PageData<Tag>> {
  return request<PageData<Tag>>(apiBase, '/tags', cleanQuery({
    sort: 'tag_id:asc',
    ...params
  }))
}

export async function fetchAllTags(apiBase: string): Promise<Tag[]> {
  const out: Tag[] = []
  const pageSize = 100
  try {
    for (let page = 1; page <= 50; page += 1) {
      const data = await listTags(apiBase, { page, page_size: pageSize, sort: 'tag_id:asc' })
      const list = data && Array.isArray(data.list) ? data.list : []
      out.push(...list)
      const total = Number(data?.total || 0)
      if (list.length === 0 || out.length >= total || list.length < pageSize) break
    }
  } catch {
    return out
  }
  return out
}

export interface SearchParams {
  keyword: string
  page?: number
  page_size?: number
  category_id?: number
  tag_id?: number
  type?: string
  sort?: string
}

/** GET /search：契约未定义 channel 参数，不额外传。 */
export function searchResources(apiBase: string, params: SearchParams): Promise<PageData<ResourceListItem>> {
  return request<PageData<ResourceListItem>>(apiBase, '/search', cleanQuery({
    keyword: params.keyword,
    page: params.page,
    page_size: params.page_size,
    category_id: params.category_id,
    tag_id: params.tag_id,
    type: params.type,
    sort: params.sort
  }))
}

export function getResourceDownloadUrl(apiBase: string, resourceId: number): Promise<SignedDownloadUrl> {
  return request<SignedDownloadUrl>(apiBase, `/resources/${encodeURIComponent(String(resourceId))}/download-url`)
}

export function getResourceLinkUrl(apiBase: string, resourceId: number): Promise<SignedLinkRedirect> {
  return request<SignedLinkRedirect>(apiBase, `/resources/${encodeURIComponent(String(resourceId))}/link-url`)
}

/** 签名返回相对地址（/api/...）时拼 API 同源 origin；绝对地址原样返回。 */
export function resolveApiUrl(apiBase: string, url: string): string {
  const raw = String(url || '').trim()
  if (/^https?:\/\//i.test(raw)) return raw
  let origin = ''
  try {
    origin = new URL(normalizeApiBase(apiBase)).origin
  } catch {
    origin = ''
  }
  if (raw.startsWith('/')) return origin + raw
  return `${normalizeApiBase(apiBase)}/${raw}`
}

export { emptyPage }
