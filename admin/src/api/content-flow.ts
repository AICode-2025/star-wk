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

const TOKEN_STORAGE_KEY = 'content_flow_token'

export function getContentFlowToken(): string {
  const envToken = ((import.meta.env.VITE_CONTENT_FLOW_TOKEN as string | undefined) || '').trim()
  if (envToken) return envToken
  try {
    return (window.localStorage.getItem(TOKEN_STORAGE_KEY) || '').trim()
  } catch {
    return ''
  }
}

export function setContentFlowToken(token: string): void {
  try {
    if (token) window.localStorage.setItem(TOKEN_STORAGE_KEY, token)
    else window.localStorage.removeItem(TOKEN_STORAGE_KEY)
  } catch {
    /* 存储不可用时忽略 */
  }
}

export function clearContentFlowToken(): void {
  setContentFlowToken('')
}

type QueryValue = string | number | boolean | undefined
type RequestBody = unknown

interface RequestOptions {
  method?: string
  query?: Record<string, QueryValue>
  body?: RequestBody
  /** multipart 表单，设置后忽略 body 的 JSON 序列化 */
  formData?: FormData
  /** 期望二进制响应 */
  blob?: boolean
  /** 是否自动附带 Bearer token，默认 true */
  auth?: boolean
}

function buildUrl(path: string, query?: Record<string, QueryValue>): string {
  let url = `${CONTENT_FLOW_BASE_URL}${path.startsWith('/') ? path : `/${path}`}`
  if (query) {
    const params = new URLSearchParams()
    for (const [key, value] of Object.entries(query)) {
      if (value !== undefined && value !== '') params.append(key, String(value))
    }
    const search = params.toString()
    if (search) url += `?${search}`
  }
  return url
}

function buildHeaders(options: RequestOptions): Headers {
  const headers = new Headers({ Accept: 'application/json' })
  if (options.body !== undefined && !options.formData) headers.set('Content-Type', 'application/json')
  if (options.auth !== false) {
    const token = getContentFlowToken()
    if (token) headers.set('Authorization', `Bearer ${token}`)
  }
  return headers
}

async function contentFlowRequest<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const { method = 'GET', query, body, formData, blob } = options
  const headers = buildHeaders(options)

  let response: Response
  try {
    response = await fetch(buildUrl(path, query), {
      method,
      headers,
      body: formData ?? (body === undefined ? undefined : JSON.stringify(body)),
    })
  } catch {
    throw new ContentFlowError('网络异常，请检查内容创作后端是否可用', -1, 0)
  }

  if (!response.ok) {
    let message = `请求失败（HTTP ${response.status}）`
    let code = response.status
    try {
      const text = await response.text()
      const payload = text ? (JSON.parse(text) as { code?: number; message?: string }) : null
      if (payload?.message) message = payload.message
      if (payload?.code !== undefined) code = payload.code
    } catch {
      /* 非 JSON 错误体，使用默认文案 */
    }
    throw new ContentFlowError(message, code, response.status)
  }

  if (blob) {
    return (await response.blob()) as T
  }

  let payload: { code?: number; message?: string; data?: unknown } | null = null
  try {
    const text = await response.text()
    payload = text ? (JSON.parse(text) as { code?: number; message?: string; data?: unknown }) : null
  } catch {
    payload = null
  }
  if (!payload) {
    throw new ContentFlowError('响应解析失败', -1, response.status)
  }
  if (payload.code !== 0) {
    throw new ContentFlowError(payload.message || '请求失败', payload.code ?? -1, response.status)
  }
  return payload.data as T
}

/** 供 SSE / 流式接口复用的原始 fetch（附带鉴权与基址） */
export async function contentFlowFetchStream(
  path: string,
  init: { method?: string; body?: unknown; signal?: AbortSignal } = {},
): Promise<Response> {
  const headers = buildHeaders({ body: init.body })
  headers.set('Accept', 'text/event-stream')
  try {
    return await fetch(buildUrl(path), {
      method: init.method ?? 'POST',
      headers,
      body: init.body === undefined ? undefined : JSON.stringify(init.body),
      signal: init.signal,
    })
  } catch (err) {
    if (err instanceof DOMException && err.name === 'AbortError') throw err
    throw new ContentFlowError('网络异常，请检查内容创作后端是否可用', -1, 0)
  }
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

/* ===== 品牌管理（/brands） ===== */

export interface Brand {
  id: string
  user_id: string
  company_id: string | null
  name: string
  description: string | null
  logo_url: string | null
  brand_color: string | null
  slogan: string | null
  tags: string[] | null
  guidelines: string | null
  is_locked: boolean
  created_at: string
  updated_at: string
}

export interface BrandCreatePayload {
  company_id?: string
  name: string
  description?: string
  logo_url?: string
  brand_color?: string
  slogan?: string
  tags?: string[]
  guidelines?: string
}

export type BrandUpdatePayload = Partial<BrandCreatePayload> & { is_locked?: boolean }

export function listBrands(
  params: { page?: number; page_size?: number } = {},
): Promise<ContentFlowPaginatedData<Brand>> {
  return contentFlowRequest<ContentFlowPaginatedData<Brand>>('/brands', {
    query: { page: params.page, page_size: params.page_size },
  })
}

export function createBrand(payload: BrandCreatePayload): Promise<Brand> {
  return contentFlowRequest<Brand>('/brands', { method: 'POST', body: payload })
}

export function updateBrand(id: string, payload: BrandUpdatePayload): Promise<Brand> {
  return contentFlowRequest<Brand>(`/brands/${id}`, { method: 'PUT', body: payload })
}

export function deleteBrand(id: string): Promise<null> {
  return contentFlowRequest<null>(`/brands/${id}`, { method: 'DELETE' })
}

/* ===== 产品管理（/products） ===== */

export interface Product {
  id: string
  user_id: string
  company_id: string | null
  brand_id: string | null
  name: string
  description: string | null
  category: string | null
  features: string[] | null
  specifications: Record<string, unknown> | null
  cover_image: string | null
  price_info: string | null
  tags: string[] | null
  created_at: string
  updated_at: string
}

export interface ProductCreatePayload {
  name: string
  description?: string | null
  category?: string | null
  features?: string[] | null
  specifications?: Record<string, unknown> | null
  cover_image?: string | null
  brand_id?: string | null
  tags?: string[] | null
}

export type ProductUpdatePayload = Partial<ProductCreatePayload>

export function listProducts(
  params: { page?: number; page_size?: number; brand_id?: string } = {},
): Promise<ContentFlowPaginatedData<Product>> {
  return contentFlowRequest<ContentFlowPaginatedData<Product>>('/products', {
    query: { page: params.page, page_size: params.page_size, brand_id: params.brand_id },
  })
}

export function createProduct(payload: ProductCreatePayload): Promise<Product> {
  return contentFlowRequest<Product>('/products', { method: 'POST', body: payload })
}

export function updateProduct(id: string, payload: ProductUpdatePayload): Promise<Product> {
  return contentFlowRequest<Product>(`/products/${id}`, { method: 'PUT', body: payload })
}

export function deleteProduct(id: string): Promise<null> {
  return contentFlowRequest<null>(`/products/${id}`, { method: 'DELETE' })
}

/* ===== 目标客户（/customers） ===== */

export interface Customer {
  id: string
  user_id: string
  name: string
  company_name: string | null
  industry: string | null
  region: string | null
  contact_email: string | null
  contact_phone: string | null
  description: string | null
  contact_info: Record<string, unknown> | null
  preferences: Record<string, unknown> | null
  tags: string[] | null
  created_at: string
  updated_at: string
}

export interface CustomerCreatePayload {
  name: string
  company_name?: string | null
  industry?: string | null
  region?: string | null
  contact_email?: string | null
  contact_phone?: string | null
  description?: string | null
  tags?: string[] | null
}

export type CustomerUpdatePayload = Partial<CustomerCreatePayload>

export function listCustomers(
  params: { page?: number; page_size?: number; search?: string } = {},
): Promise<ContentFlowPaginatedData<Customer>> {
  return contentFlowRequest<ContentFlowPaginatedData<Customer>>('/customers', {
    query: { page: params.page, page_size: params.page_size, search: params.search },
  })
}

export function createCustomer(payload: CustomerCreatePayload): Promise<Customer> {
  return contentFlowRequest<Customer>('/customers', { method: 'POST', body: payload })
}

export function updateCustomer(id: string, payload: CustomerUpdatePayload): Promise<Customer> {
  return contentFlowRequest<Customer>(`/customers/${id}`, { method: 'PUT', body: payload })
}

export function deleteCustomer(id: string): Promise<null> {
  return contentFlowRequest<null>(`/customers/${id}`, { method: 'DELETE' })
}

/* ===== 案例库（/cases） ===== */

export interface KnowledgeCase {
  id: string
  user_id: string
  title: string
  description: string | null
  content: string | null
  summary: string | null
  category: string | null
  industry: string | null
  brand_id: string | null
  product_id: string | null
  tags: string[] | null
  cover_image: string | null
  attachments: Record<string, unknown>[] | null
  created_at: string
  updated_at: string
}

export interface KnowledgeCaseCreatePayload {
  title: string
  description?: string | null
  content?: string | null
  summary?: string | null
  category?: string | null
  industry?: string | null
  brand_id?: string | null
  product_id?: string | null
  tags?: string[] | null
  cover_image?: string | null
  attachments?: Record<string, unknown>[] | null
}

export type KnowledgeCaseUpdatePayload = Partial<KnowledgeCaseCreatePayload>

export function listCases(
  params: { page?: number; page_size?: number } = {},
): Promise<ContentFlowPaginatedData<KnowledgeCase>> {
  return contentFlowRequest<ContentFlowPaginatedData<KnowledgeCase>>('/cases', {
    query: { page: params.page, page_size: params.page_size },
  })
}

export function createCase(payload: KnowledgeCaseCreatePayload): Promise<KnowledgeCase> {
  return contentFlowRequest<KnowledgeCase>('/cases', { method: 'POST', body: payload })
}

export function updateCase(id: string, payload: KnowledgeCaseUpdatePayload): Promise<KnowledgeCase> {
  return contentFlowRequest<KnowledgeCase>(`/cases/${id}`, { method: 'PUT', body: payload })
}

export function deleteCase(id: string): Promise<null> {
  return contentFlowRequest<null>(`/cases/${id}`, { method: 'DELETE' })
}

/* ===== 知识检索（/knowledge/search*） ===== */

export interface KnowledgeSearchFilters {
  category?: string
  document_ids?: string[]
}

export interface KnowledgeSearchRequest {
  query: string
  top_k?: number
  filters?: KnowledgeSearchFilters
  use_reranker?: boolean
}

export interface KnowledgeSearchResult {
  chunk_id: string
  document_id: string
  document_title: string
  file_name: string
  file_type: string
  content: string
  score: number
  source: string
  metadata: Record<string, unknown>
  highlight_content?: string[]
  highlight_title?: string[]
}

export interface KnowledgeSearchResponse {
  results: KnowledgeSearchResult[]
  total: number
}

export function searchKnowledge(payload: KnowledgeSearchRequest): Promise<KnowledgeSearchResponse> {
  return contentFlowRequest<KnowledgeSearchResponse>('/knowledge/search', {
    method: 'POST',
    body: payload,
  })
}

export function searchKnowledgeText(payload: {
  query: string
  top_k?: number
  document_ids?: string[]
  category?: string
}): Promise<KnowledgeSearchResponse> {
  return contentFlowRequest<KnowledgeSearchResponse>('/knowledge/search/text', {
    method: 'POST',
    body: payload,
  })
}

export function searchKnowledgeVector(payload: {
  query: string
  top_k?: number
  document_ids?: string[]
}): Promise<KnowledgeSearchResponse> {
  return contentFlowRequest<KnowledgeSearchResponse>('/knowledge/search/vector', {
    method: 'POST',
    body: payload,
  })
}

export function searchKnowledgeImage(payload: {
  query: string
  top_k?: number
}): Promise<{ results: { image_id: string; score: number }[]; total: number }> {
  return contentFlowRequest('/knowledge/search/image', { method: 'POST', body: payload })
}

/* ===== 统一检索（/search/unified） ===== */

export interface UnifiedDocResult {
  id: string
  chunk_id: string
  title: string
  file_name: string
  file_type: string
  content: string
  score: number
  source: string
  highlight_content: string[]
}

export interface UnifiedImageResult {
  id: string
  title: string
  url: string
  score: number
  created_at: string
}

export interface UnifiedAudioResult {
  id: string
  title: string
  url: string
  snippet: string
  transcript: string
  created_at: string
}

export interface UnifiedVideoResult {
  id: string
  title: string
  url: string
  cover_url: string | null
  created_at: string
}

export interface UnifiedSearchResponse {
  documents: UnifiedDocResult[]
  images: UnifiedImageResult[]
  audios: UnifiedAudioResult[]
  videos: UnifiedVideoResult[]
  total: number
}

export function searchUnified(payload: {
  query: string
  top_k?: number
}): Promise<UnifiedSearchResponse> {
  return contentFlowRequest<UnifiedSearchResponse>('/search/unified', {
    method: 'POST',
    body: payload,
  })
}

/* ===== 文档（/documents） ===== */

export type DocumentStatus = 'pending' | 'processing' | 'completed' | 'failed'

export interface ContentDocument {
  id: string
  user_id: string
  title: string
  file_name: string
  file_type: string
  file_path: string
  file_size: number
  status: DocumentStatus
  chunk_count: number | null
  category: string | null
  tags: string[] | null
  error_message: string | null
  created_at: string
  updated_at: string
}

export interface DocumentChunk {
  id: string
  document_id: string
  chunk_index: number
  content: string
  token_count: number | null
  metadata: Record<string, unknown> | null
}

export function listDocuments(params: {
  page?: number
  page_size?: number
  status?: string
  q?: string
} = {}): Promise<ContentFlowPaginatedData<ContentDocument>> {
  return contentFlowRequest<ContentFlowPaginatedData<ContentDocument>>('/documents', {
    query: {
      page: params.page,
      page_size: params.page_size,
      status: params.status || undefined,
      q: params.q || undefined,
    },
  })
}

export function uploadDocument(file: File, data?: Record<string, string>): Promise<ContentDocument> {
  const formData = new FormData()
  formData.append('file', file)
  if (data) {
    for (const [key, value] of Object.entries(data)) formData.append(key, value)
  }
  return contentFlowRequest<ContentDocument>('/documents/upload', { method: 'POST', formData })
}

export function getDocument(id: string): Promise<ContentDocument> {
  return contentFlowRequest<ContentDocument>(`/documents/${id}`)
}

export function listDocumentChunks(
  id: string,
  params: { page?: number; page_size?: number } = {},
): Promise<ContentFlowPaginatedData<DocumentChunk>> {
  return contentFlowRequest<ContentFlowPaginatedData<DocumentChunk>>(`/documents/${id}/chunks`, {
    query: { page: params.page, page_size: params.page_size },
  })
}

export function downloadDocument(id: string): Promise<{ url: string }> {
  return contentFlowRequest<{ url: string }>(`/documents/${id}/download`)
}

export function updateDocument(
  id: string,
  payload: { title?: string; category?: string | null; tags?: string[] | null },
): Promise<ContentDocument> {
  return contentFlowRequest<ContentDocument>(`/documents/${id}`, { method: 'PUT', body: payload })
}

export function deleteDocument(id: string): Promise<null> {
  return contentFlowRequest<null>(`/documents/${id}`, { method: 'DELETE' })
}

export function reprocessDocument(id: string): Promise<unknown> {
  return contentFlowRequest(`/documents/${id}/reprocess`, { method: 'POST' })
}

/* ===== 图片（/images） ===== */

export interface ImageItem {
  id: string
  title?: string | null
  file_name?: string | null
  file_path: string
  thumbnail_path?: string | null
  file_size?: number | null
  width?: number | null
  height?: number | null
  source: string
  status: string
  error_message?: string | null
  created_at: string
  score?: number
}

export function listImages(params: {
  page?: number
  page_size?: number
  source?: string
} = {}): Promise<ContentFlowPaginatedData<ImageItem>> {
  return contentFlowRequest<ContentFlowPaginatedData<ImageItem>>('/images', {
    query: { page: params.page, page_size: params.page_size, source: params.source },
  })
}

export function uploadImageAsset(file: File, data?: Record<string, string>): Promise<ImageItem> {
  const formData = new FormData()
  formData.append('file', file)
  if (data) {
    for (const [key, value] of Object.entries(data)) formData.append(key, value)
  }
  return contentFlowRequest<ImageItem>('/images/upload', { method: 'POST', formData })
}

export function getImageAsset(id: string): Promise<ImageItem> {
  return contentFlowRequest<ImageItem>(`/images/${id}`)
}

export function deleteImageAsset(id: string): Promise<null> {
  return contentFlowRequest<null>(`/images/${id}`, { method: 'DELETE' })
}

export function searchImages(payload: {
  query: string
  top_k?: number
}): Promise<{ results: ImageItem[]; total: number }> {
  return contentFlowRequest('/images/search', { method: 'POST', body: payload })
}

/* ===== 视频（/videos） ===== */

export interface VideoItem {
  id: string
  title?: string | null
  file_name?: string | null
  file_path: string
  cover_path?: string | null
  duration?: number | null
  resolution?: string | null
  file_size?: number | null
  mime_type?: string | null
  source: string
  status: string
  error_message?: string | null
  created_at: string
}

export function listVideos(params: {
  page?: number
  page_size?: number
} = {}): Promise<ContentFlowPaginatedData<VideoItem>> {
  return contentFlowRequest<ContentFlowPaginatedData<VideoItem>>('/videos', {
    query: { page: params.page, page_size: params.page_size },
  })
}

export function uploadVideoAsset(file: File, data?: Record<string, string>): Promise<VideoItem> {
  const formData = new FormData()
  formData.append('file', file)
  if (data) {
    for (const [key, value] of Object.entries(data)) formData.append(key, value)
  }
  return contentFlowRequest<VideoItem>('/videos/upload', { method: 'POST', formData })
}

export function getVideoAsset(id: string): Promise<VideoItem> {
  return contentFlowRequest<VideoItem>(`/videos/${id}`)
}

export function deleteVideoAsset(id: string): Promise<null> {
  return contentFlowRequest<null>(`/videos/${id}`, { method: 'DELETE' })
}

/* ===== 音频（/audios） ===== */

export interface AudioSegment {
  id?: number
  start: number
  end: number
  text: string
}

export interface AudioItem {
  id: string
  title?: string | null
  file_name?: string | null
  file_path: string
  file_size?: number | null
  mime_type?: string | null
  duration?: number | null
  language?: string | null
  transcript?: string | null
  segments?: AudioSegment[] | null
  source: string
  status: string
  error_message?: string | null
  document_id?: string | null
  created_at: string
}

export function listAudios(params: {
  page?: number
  page_size?: number
} = {}): Promise<ContentFlowPaginatedData<AudioItem>> {
  return contentFlowRequest<ContentFlowPaginatedData<AudioItem>>('/audios', {
    query: { page: params.page, page_size: params.page_size },
  })
}

export function uploadAudioAsset(
  file: File,
  extra?: { title?: string; category?: string; language?: string },
): Promise<AudioItem> {
  const formData = new FormData()
  formData.append('file', file)
  if (extra?.title) formData.append('title', extra.title)
  if (extra?.category) formData.append('category', extra.category)
  if (extra?.language) formData.append('language', extra.language)
  return contentFlowRequest<AudioItem>('/audios/upload', { method: 'POST', formData })
}

export function deleteAudioAsset(id: string): Promise<null> {
  return contentFlowRequest<null>(`/audios/${id}`, { method: 'DELETE' })
}

/* ===== 图片上传（/uploads/image） ===== */

export interface UploadImageResult {
  file_path: string
  url: string
}

export function uploadContentImage(file: File): Promise<UploadImageResult> {
  const formData = new FormData()
  formData.append('file', file)
  return contentFlowRequest<UploadImageResult>('/uploads/image', { method: 'POST', formData })
}

/* ===== 技能（/skills） ===== */

export interface SkillItem {
  id: string
  slug: string
  name: string
  description?: string | null
  content_types: string[]
  platforms: string[]
  category?: string | null
  icon?: string | null
  source_url?: string | null
  recommended?: boolean
}

export function listSkills(params?: {
  content_type?: string
  platform?: string
}): Promise<{ items: SkillItem[] }> {
  return contentFlowRequest<{ items: SkillItem[] }>('/skills', {
    query: { content_type: params?.content_type, platform: params?.platform },
  })
}

export function getSkill(id: string): Promise<SkillItem & { prompt?: string }> {
  return contentFlowRequest<SkillItem & { prompt?: string }>(`/skills/${id}`)
}

/* ===== 对话（/chat） ===== */

export interface ModelInfo {
  provider: string
  model: string
}

export interface ChatSession {
  id: string
  user_id: string
  title: string | null
  model_provider: string | null
  model_name: string | null
  system_prompt: string | null
  created_at: string
  updated_at: string
}

export interface GenerationResult {
  generation_id: string
  type: 'article' | 'image' | 'video'
  status: 'pending' | 'generating' | 'completed' | 'failed'
  title?: string
  preview_info?: {
    content?: string
    file_url?: string
    thumbnail_url?: string
    media_urls?: string[]
    layout?: 'mixed' | 'dynamic' | null
  }
}

export interface ExportResult {
  generation_id: string
  format: 'pdf' | 'docx'
  download_url: string
  title: string
}

export interface UploadResult {
  file_category: 'document' | 'image' | 'video' | 'audio'
  file_name: string
  file_id: string
  file_url: string
  thumbnail_url?: string
  status: string
  error_message?: string
}

export interface ContextChunk {
  chunk_id: string
  document_id?: string
  document_title: string
  file_name?: string
  file_type?: string
  score: number
  content?: string
}

export interface ChatMessage {
  id: string
  session_id: string
  user_id: string
  role: 'user' | 'assistant' | 'system'
  content: string
  content_type: 'text' | 'image' | 'video' | 'mixed'
  attachments: unknown[] | null
  token_count: number | null
  context_chunks: ContextChunk[] | null
  tts_audio_url: string | null
  generation_results: GenerationResult[] | null
  export_results: ExportResult[] | null
  upload_results: UploadResult[] | null
  created_at: string
}

export function listChatModels(): Promise<ModelInfo[]> {
  return contentFlowRequest<ModelInfo[]>('/chat/models')
}

export function listChatSessions(params: {
  page?: number
  page_size?: number
} = {}): Promise<ContentFlowPaginatedData<ChatSession>> {
  return contentFlowRequest<ContentFlowPaginatedData<ChatSession>>('/chat/sessions', {
    query: { page: params.page, page_size: params.page_size },
  })
}

export function createChatSession(payload: {
  title?: string
  model_provider?: string
  model_name?: string
  system_prompt?: string
}): Promise<ChatSession> {
  return contentFlowRequest<ChatSession>('/chat/sessions', { method: 'POST', body: payload })
}

export function deleteChatSession(id: string): Promise<null> {
  return contentFlowRequest<null>(`/chat/sessions/${id}`, { method: 'DELETE' })
}

export function listChatMessages(sessionId: string): Promise<ChatMessage[]> {
  return contentFlowRequest<ChatMessage[]>(`/chat/sessions/${sessionId}/messages`)
}

export function generateTts(messageId: string): Promise<{ tts_audio_url: string }> {
  return contentFlowRequest<{ tts_audio_url: string }>(`/chat/messages/${messageId}/tts`, {
    method: 'POST',
  })
}

export function transcribeAudio(
  blob: Blob,
  fileName = 'recording.webm',
): Promise<{ text: string }> {
  const formData = new FormData()
  formData.append('file', blob, fileName)
  return contentFlowRequest<{ text: string }>('/chat/transcribe', { method: 'POST', formData })
}

export function uploadChatFile(sessionId: string, file: File): Promise<ChatMessage> {
  const formData = new FormData()
  formData.append('file', file, file.name)
  return contentFlowRequest<ChatMessage>(`/chat/sessions/${sessionId}/upload`, {
    method: 'POST',
    formData,
  })
}

export interface ChatCompletionRequest {
  session_id: string
  message: string
  provider?: string
  model?: string
  stream?: boolean
  use_knowledge?: boolean
  references?: Record<string, unknown>[]
  skill_id?: string | null
}

/* ===== 生成（/generation） ===== */

export type ContentType = 'article' | 'image' | 'video'
export type GenerationStatus = 'pending' | 'generating' | 'completed' | 'failed'
export type PublishStatus = 'draft' | 'ready' | 'published'
export type ContentLayout = 'mixed' | 'dynamic'

export interface GeneratedContent {
  id: string
  user_id: string
  type: ContentType
  title: string | null
  content: string | null
  description?: string | null
  tags?: string[] | null
  file_path: string | null
  media_urls?: string[] | null
  layout?: ContentLayout | null
  thumbnail_path: string | null
  prompt: string | null
  model_provider: string | null
  model_name: string | null
  parameters: Record<string, unknown> | null
  status: GenerationStatus
  publish_status: PublishStatus
  error_message: string | null
  created_at: string
  updated_at: string
}

export interface ReferenceConfig {
  mode: 'auto' | 'custom' | 'none'
  company_ids?: string[]
  brand_ids?: string[]
  product_ids?: string[]
  customer_ids?: string[]
  case_ids?: string[]
  document_ids?: string[]
}

export interface ArticleGenRequest {
  prompt: string
  provider?: string
  model?: string
  brand_info?: string
  reference?: ReferenceConfig
  skill_id?: string | null
  template_label?: string
  stream?: boolean
  mixed?: boolean
}

export interface ImageGenRequest {
  prompt: string
  provider?: string
  size?: string
  image_url?: string
  image_urls?: string[]
  brand_info?: string
  reference?: ReferenceConfig
  skill_id?: string | null
  template_label?: string
  title?: string
  count?: number
  as_dynamic?: boolean
}

export interface VideoGenRequest {
  prompt: string
  provider?: string
  resolution?: string
  duration?: number
  enable_audio?: boolean
  image_url?: string
  last_image_url?: string
  brand_info?: string
  reference?: ReferenceConfig
  skill_id?: string | null
  template_label?: string
  title?: string
}

export function generateArticle(
  payload: ArticleGenRequest,
): Promise<{ id: string; status: string }> {
  return contentFlowRequest<{ id: string; status: string }>('/generation/article', {
    method: 'POST',
    body: { ...payload, stream: false },
  })
}

export function generateImage(payload: ImageGenRequest): Promise<Record<string, unknown>> {
  return contentFlowRequest<Record<string, unknown>>('/generation/image', {
    method: 'POST',
    body: payload,
  })
}

export function generateVideo(payload: VideoGenRequest): Promise<{ id: string; status: string }> {
  return contentFlowRequest<{ id: string; status: string }>('/generation/video', {
    method: 'POST',
    body: payload,
  })
}

export function listGenerations(params: {
  page?: number
  page_size?: number
  type?: string
} = {}): Promise<ContentFlowPaginatedData<GeneratedContent>> {
  return contentFlowRequest<ContentFlowPaginatedData<GeneratedContent>>('/generation', {
    query: { page: params.page, page_size: params.page_size, type: params.type || undefined },
  })
}

export function getGeneration(id: string): Promise<GeneratedContent> {
  return contentFlowRequest<GeneratedContent>(`/generation/${id}`)
}

export function deleteGeneration(id: string): Promise<null> {
  return contentFlowRequest<null>(`/generation/${id}`, { method: 'DELETE' })
}

export function exportGeneration(
  id: string,
  format: 'docx' | 'pdf',
): Promise<Blob> {
  return contentFlowRequest<Blob>(`/generation/${id}/export`, {
    query: { format },
    blob: true,
  })
}

/* ===== 自动生成调度（/generation/schedules） ===== */

export type ScheduleContentType = 'article' | 'image' | 'video'

export interface DistributeConfig {
  platforms: string[]
  accounts: Record<string, string[]>
  extras: Record<string, Record<string, unknown>>
  ui?: {
    isPublic: boolean
    original: boolean
    ai: boolean
    category: Record<string, { l1: unknown; l2: unknown }>
  }
}

export interface GenerationSchedule {
  id: string
  user_id: string
  name: string
  type: ScheduleContentType
  is_active: boolean
  cron_hour: number
  cron_minute: number
  cron_days_of_week: string | null
  timezone: string
  gen_config: Record<string, unknown> | null
  auto_distribute_enabled: boolean
  distribute_platform_code: string | null
  distribute_account_ids: string[] | null
  distribute_config: DistributeConfig | null
  last_run_at: string | null
  next_run_at: string | null
  run_count: number
  last_status: 'success' | 'failed' | 'running' | null
  last_error: string | null
  created_at: string
  updated_at: string
}

export interface ScheduleRequest {
  name: string
  type: ScheduleContentType
  cron_hour: number
  cron_minute: number
  cron_days_of_week?: string | null
  timezone?: string
  gen_config: Record<string, unknown>
  auto_distribute_enabled?: boolean
  distribute_platform_code?: string | null
  distribute_account_ids?: string[] | null
  distribute_config?: DistributeConfig | null
}

export function listSchedules(params: {
  page?: number
  page_size?: number
  type?: string
} = {}): Promise<ContentFlowPaginatedData<GenerationSchedule>> {
  return contentFlowRequest<ContentFlowPaginatedData<GenerationSchedule>>(
    '/generation/schedules',
    { query: { page: params.page, page_size: params.page_size, type: params.type } },
  )
}

export function getSchedule(id: string): Promise<GenerationSchedule> {
  return contentFlowRequest<GenerationSchedule>(`/generation/schedules/${id}`)
}

export function createSchedule(payload: ScheduleRequest): Promise<GenerationSchedule> {
  return contentFlowRequest<GenerationSchedule>('/generation/schedules', {
    method: 'POST',
    body: payload,
  })
}

export function updateSchedule(
  id: string,
  payload: ScheduleRequest,
): Promise<GenerationSchedule> {
  return contentFlowRequest<GenerationSchedule>(`/generation/schedules/${id}`, {
    method: 'PUT',
    body: payload,
  })
}

export function deleteSchedule(id: string): Promise<null> {
  return contentFlowRequest<null>(`/generation/schedules/${id}`, { method: 'DELETE' })
}

export function toggleSchedule(id: string): Promise<GenerationSchedule> {
  return contentFlowRequest<GenerationSchedule>(`/generation/schedules/${id}/toggle`, {
    method: 'PATCH',
  })
}

export function runScheduleNow(id: string): Promise<{ message: string }> {
  return contentFlowRequest<{ message: string }>(`/generation/schedules/${id}/run-now`, {
    method: 'POST',
  })
}

/* ===== 任务（/tasks） ===== */

export type TaskStatus = 'pending' | 'running' | 'completed' | 'failed' | 'cancelled'

export interface ContentTask {
  id: string
  user_id: string
  type: string
  status: TaskStatus
  params: Record<string, unknown> | null
  result: Record<string, unknown> | null
  error_message: string | null
  progress: number | null
  created_at: string
  updated_at: string
}

export function getContentTask(id: string): Promise<ContentTask> {
  return contentFlowRequest<ContentTask>(`/tasks/${id}`)
}

export function cancelContentTask(id: string): Promise<unknown> {
  return contentFlowRequest(`/tasks/${id}/cancel`, { method: 'POST' })
}

/* ===== 国内分发（/tlf） ===== */

export type TlfAccountStatus = 'active' | 'expired' | 'revoked'

export interface TlfAccount {
  id: string
  tlf_account_id: string
  platform_code: string
  platform_user_id: string
  platform_user_name: string | null
  platform_avatar: string | null
  platform_home_url: string | null
  home_url_is_profile: boolean | null
  status: TlfAccountStatus
  last_authed_at: string | null
  last_sync_at: string | null
  created_at: string
  updated_at: string
  login_check?: 'active' | 'expired' | 'error' | null
}

export interface RiskCheckMethod {
  type: string
  name?: string
}

export interface RiskStatus {
  risk_status: boolean
  check_methods: RiskCheckMethod[]
}

export interface StartAuthorizationRequest {
  platform_code: string
  password?: string
  region?: string
}

export interface TlfProxyRegionsResponse {
  regions: string[]
  last_selected_region: string | null
}

export interface StartAuthorizationResponse {
  operation_id: string
  qr_code: string | null
  scheme: string | null
  session_id: string | null
  redirect_url: string | null
}

export type AuthOpStatus = 'pending' | 'scanned' | 'success' | 'failed'

export interface AuthOpStatusResponse {
  status: AuthOpStatus
  errorMessage?: string
  errorCode?: number
  platformCode?: string
  platformUserName?: string | null
  platformAvatar?: string | null
  accountId?: string
}

export type TlfTaskStatus = 'pending' | 'publishing' | 'success' | 'partial' | 'failed' | 'cancelled'

export interface TlfAccountSnapshot {
  id: string
  tlfAccountId?: string
  subTaskId?: string
  platformUserId: string
  platformUserName: string | null
  platformAvatar: string | null
  platformHomeUrl?: string | null
  platformHomeUrlIsProfile?: boolean | null
}

export interface TlfProgressInfo {
  stage?: string
  stageStatus?: string
  totalParts?: number
  uploadedParts?: number
  errorMessage?: string
}

export interface TlfAuditInfo {
  stage?: string
  stageStatus?: string
  openUrl?: string
  openUrls?: { title?: string; cover?: string; documentId?: string; openUrl?: string }[]
  errorMessage?: string
}

export interface TlfResultItem {
  subTaskId?: string
  accountId?: string
  tlfAccountId?: string
  status: 'success' | 'failed' | 'publishing' | string
  publishId?: string
  workId?: string
  errorMessage?: string
  progress?: TlfProgressInfo
  audit?: TlfAuditInfo
  openUrl?: string
}

export interface TlfTask {
  id: string
  content_id: string | null
  content_snapshot: Record<string, unknown> | null
  tlf_operation_id: string | null
  platform_code: string
  target_account_ids: string[]
  account_snapshot: TlfAccountSnapshot[] | null
  status: TlfTaskStatus
  total_count: number
  success_count: number
  failed_count: number
  result_summary: TlfResultItem[] | null
  error_message: string | null
  pre_pub_time: number | null
  created_at: string
  updated_at: string
}

export interface TlfCategoryNode {
  yixiaoerId: string
  yixiaoerName: string
  raw?: unknown
  child?: TlfCategoryNode[]
}

export interface TlfPrefillWarning {
  field: 'title' | 'desc' | 'content' | 'images' | 'covers' | 'video'
  originalSize: number
  truncatedTo: number
  message: string
}

export interface TlfPrefillResult {
  title: string
  body: string
  images: string[]
  covers: string[]
  videoUrl: string | null
  tags: string[]
  warnings: TlfPrefillWarning[]
}

export interface TlfPublishRequest {
  content_id?: string
  platform_code: string
  account_ids: string[]
  publish_kind?: 'video' | 'article' | 'dynamic'
  title?: string
  body?: string
  video_url?: string
  cover_urls?: string[]
  media_urls?: string[]
  html_content?: string
  visible_type?: number | string
  statement?: number | string
  pre_pub_time?: number
  topics?: string[]
  tags?: string[]
  location?: Record<string, unknown>
  create_type?: number
  category?: TlfCategoryNode
  sub_category?: TlfCategoryNode
  extra?: Record<string, unknown>
}

export function listTlfAccounts(params?: {
  platform_code?: string
  status?: string
}): Promise<TlfAccount[]> {
  return contentFlowRequest<TlfAccount[]>('/tlf/accounts', {
    query: { platform_code: params?.platform_code, status: params?.status },
  })
}

export function startTlfAuthorization(
  payload: StartAuthorizationRequest,
): Promise<StartAuthorizationResponse> {
  return contentFlowRequest<StartAuthorizationResponse>('/tlf/accounts/authorize', {
    method: 'POST',
    body: payload,
  })
}

export function getTlfProxyRegions(): Promise<TlfProxyRegionsResponse> {
  return contentFlowRequest<TlfProxyRegionsResponse>('/tlf/proxy-regions')
}

export function syncTlfAccount(id: string): Promise<TlfAccount> {
  return contentFlowRequest<TlfAccount>(`/tlf/accounts/${id}/sync`, { method: 'POST' })
}

export function syncTlfAccountsBatch(accountIds: string[]): Promise<TlfAccount[]> {
  return contentFlowRequest<TlfAccount[]>('/tlf/accounts/sync-batch', {
    method: 'POST',
    body: { account_ids: accountIds },
  })
}

export function probeTlfAccounts(params?: { platform_code?: string }): Promise<TlfAccount[]> {
  return contentFlowRequest<TlfAccount[]>('/tlf/accounts/probe', {
    method: 'POST',
    query: { platform_code: params?.platform_code },
  })
}

export function getTlfAuthStatus(operationId: string): Promise<AuthOpStatusResponse> {
  return contentFlowRequest<AuthOpStatusResponse>(
    `/tlf/accounts/auth-status/${encodeURIComponent(operationId)}`,
  )
}

export function revokeTlfAccount(id: string): Promise<null> {
  return contentFlowRequest<null>(`/tlf/accounts/${id}`, { method: 'DELETE' })
}

export function getTlfCategories(
  accountId: string,
  publishKind: string,
): Promise<TlfCategoryNode[]> {
  return contentFlowRequest<TlfCategoryNode[]>(`/tlf/accounts/${accountId}/categories`, {
    query: { publish_kind: publishKind },
  })
}

export function prefillTlf(payload: {
  content_id: string
  platform_codes: string[]
  kind: string
}): Promise<TlfPrefillResult> {
  return contentFlowRequest<TlfPrefillResult>('/tlf/prefill', {
    method: 'POST',
    body: payload,
  })
}

export function publishTlf(payload: TlfPublishRequest): Promise<TlfTask> {
  return contentFlowRequest<TlfTask>('/tlf/publish', { method: 'POST', body: payload })
}

export function listTlfTasks(params: {
  page?: number
  page_size?: number
  status?: string
  platform_code?: string
} = {}): Promise<ContentFlowPaginatedData<TlfTask>> {
  return contentFlowRequest<ContentFlowPaginatedData<TlfTask>>('/tlf/tasks', {
    query: {
      page: params.page,
      page_size: params.page_size,
      status: params.status || undefined,
      platform_code: params.platform_code || undefined,
    },
  })
}

export function getTlfTask(id: string): Promise<TlfTask> {
  return contentFlowRequest<TlfTask>(`/tlf/tasks/${id}`)
}

export function cancelTlfTask(id: string): Promise<unknown> {
  return contentFlowRequest(`/tlf/tasks/${id}/cancel`, { method: 'POST' })
}

export function deleteTlfTask(id: string): Promise<null> {
  return contentFlowRequest<null>(`/tlf/tasks/${id}`, { method: 'DELETE' })
}

export function getTlfRiskStatus(accountId: string): Promise<RiskStatus> {
  return contentFlowRequest<RiskStatus>(`/tlf/accounts/${accountId}/risk-status`)
}

export function sendTlfRiskSms(accountId: string): Promise<{ mobile?: string }> {
  return contentFlowRequest<{ mobile?: string }>(`/tlf/accounts/${accountId}/risk-sms`, {
    method: 'POST',
  })
}

export function confirmTlfRisk(
  accountId: string,
  payload: { method: 'password' | 'smscode'; password?: string; code?: string },
): Promise<{ mobile?: string }> {
  return contentFlowRequest<{ mobile?: string }>(`/tlf/accounts/${accountId}/risk-confirm`, {
    method: 'POST',
    body: payload,
  })
}

/* ===== 数据复盘（/dashboard/analytics） ===== */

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

export interface DashboardTotals {
  documents: number
  images: number
  videos: number
  audios: number
  uploads: number
  generations: number
  chats: number
  messages: number
  publishTasks: number
  socialAccounts: number
  storageBytes: number
}

export interface UploadTrendPoint {
  date: string
  documents: number
  images: number
  videos: number
  audios: number
}

export interface ActivityTrendPoint {
  date: string
  generations: number
  messages: number
  publishes: number
}

export interface KeyCount {
  key: string
  count: number
}

export interface PublishPlatformStat {
  platform: string
  tasks: number
  success: number
  failed: number
}

export interface AccountPlatformStat {
  platform: string
  count: number
}

export interface DashboardAnalytics {
  days: number
  totals: DashboardTotals
  uploadTrend: UploadTrendPoint[]
  activityTrend: ActivityTrendPoint[]
  generationByType: KeyCount[]
  generationByStatus: KeyCount[]
  publishByPlatform: PublishPlatformStat[]
  accountsByPlatform: AccountPlatformStat[]
}

export function getDashboardSummary(recentLimit = 5): Promise<DashboardSummary> {
  return contentFlowRequest<DashboardSummary>('/dashboard/stats', {
    query: { recent_limit: recentLimit },
  })
}

export function getDashboardAnalytics(days = 30): Promise<DashboardAnalytics> {
  return contentFlowRequest<DashboardAnalytics>('/dashboard/analytics', { query: { days } })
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

/* ===== 订阅与账单 ===== */

export type PlanPeriod = 'month' | 'quarter' | 'year'
export type PlanStatus = 'active' | 'inactive'
export type OrderStatus = 'pending' | 'reviewing' | 'paid' | 'cancelled' | 'refunded'
export type SubscriptionStatus = 'active' | 'expired' | 'cancelled'
export type PayMethod = 'alipay' | 'wechat' | 'transfer'
export type QuoteAction = 'new' | 'upgrade' | 'downgrade' | 'renew'

export interface Plan {
  id: string
  slug: string
  name: string
  monthly_price_cents: number
  quarterly_price_cents: number | null
  yearly_price_cents: number | null
  status: PlanStatus
  tier: number
  points_quota: number
  storage_gb: number
  domestic_accounts: number
  overseas_accounts: number
  features: string[]
}

export type AddonType = 'points' | 'storage' | 'domestic_account' | 'overseas_account'

export interface Addon {
  id: string
  slug: string
  name: string
  addon_type: AddonType
  unit_label: string
  price_cents: number
  quota_amount: number
}

export interface Quote {
  target_plan_slug: string
  target_price_cents: number
  current_plan_slug: string | null
  current_price_cents: number
  remaining_days: number
  remaining_value_cents: number
  payable_cents: number
  action: QuoteAction
  note: string | null
}

export interface OrderCreateResult {
  order_no: string
  plan_slug?: string | null
  addon_slug?: string | null
  quantity?: number | null
  amount_cents: number
  pay_method: PayMethod
  pay_type_code: string
  qrcode_url: string | null
  expires_at: string
  status: OrderStatus
  auto_activated: boolean
}

export interface BillingOrder {
  order_no: string
  plan_slug: string | null
  addon_slug?: string | null
  order_type: 'subscription' | 'recharge' | 'value_added'
  amount_cents: number
  pay_method: string
  pay_channel: string | null
  pay_type_code: string | null
  status: OrderStatus
  qrcode_url: string | null
  voucher_url: string | null
  remark: string | null
  description: string | null
  expires_at: string | null
  paid_at: string | null
  created_at: string
}

export interface TransferConfig {
  enabled: boolean
  company_name: string
  account_name: string
  account_number: string
  bank_name: string
  bank_branch: string
  remark_tip: string
}

export type InvoiceStatus = 'pending' | 'issued' | 'rejected' | 'voided'
export type InvoiceTitleType = 'personal' | 'company'
export type InvoiceKind = 'normal' | 'special'

export interface Invoice {
  id: string
  order_no: string
  status: InvoiceStatus
  title_type: InvoiceTitleType
  title: string
  tax_no: string | null
  invoice_kind: InvoiceKind
  reg_address: string | null
  reg_phone: string | null
  bank_name: string | null
  bank_account: string | null
  email: string | null
  amount_cents: number
  invoice_no: string | null
  invoice_file_url: string | null
  issued_at: string | null
  reject_reason: string | null
  created_at: string
}

export interface InvoiceApplyPayload {
  title_type: InvoiceTitleType
  title: string
  tax_no?: string | null
  invoice_kind: InvoiceKind
  reg_address?: string | null
  reg_phone?: string | null
  bank_name?: string | null
  bank_account?: string | null
  email?: string | null
}

export interface QuotaUsage {
  quota: number
  used: number
  remaining: number
  percent: number
}

export interface Subscription {
  plan_slug: string
  plan_name: string
  period: PlanPeriod
  status: SubscriptionStatus
  started_at: string
  expires_at: string
  remaining_days: number
  features: string[]
  points: QuotaUsage
  addon_points: number
  storage_bytes_used: number
  storage_gb_quota: number
  storage_percent: number
  domestic_accounts: QuotaUsage
  overseas_accounts: QuotaUsage
  addon_storage_gb: number
  addon_domestic_accounts: number
  addon_overseas_accounts: number
}

export function listPlans(): Promise<Plan[]> {
  return contentFlowRequest<Plan[]>('/billing/plans')
}

export function quotePlan(slug: string, period: PlanPeriod = 'month'): Promise<Quote> {
  return contentFlowRequest<Quote>(`/billing/plans/${slug}/quote`, { query: { period } })
}

export function createBillingOrder(payload: {
  plan_slug: string
  billing_period: PlanPeriod
  pay_method: PayMethod
}): Promise<OrderCreateResult> {
  return contentFlowRequest<OrderCreateResult>('/billing/orders', {
    method: 'POST',
    body: payload,
  })
}

export function listAddons(): Promise<Addon[]> {
  return contentFlowRequest<Addon[]>('/billing/addons')
}

export function createAddonOrder(payload: {
  addon_slug: string
  quantity: number
  pay_method: PayMethod
}): Promise<OrderCreateResult> {
  return contentFlowRequest<OrderCreateResult>('/billing/addon-orders', {
    method: 'POST',
    body: payload,
  })
}

export function getTransferConfig(): Promise<TransferConfig> {
  return contentFlowRequest<TransferConfig>('/billing/transfer-config')
}

export function submitTransfer(
  orderNo: string,
  payload: { voucher_url?: string | null; remark?: string | null },
): Promise<BillingOrder> {
  return contentFlowRequest<BillingOrder>(`/billing/orders/${orderNo}/submit-transfer`, {
    method: 'POST',
    body: payload,
  })
}

export function getBillingOrder(orderNo: string): Promise<BillingOrder> {
  return contentFlowRequest<BillingOrder>(`/billing/orders/${orderNo}`)
}

export function cancelBillingOrder(orderNo: string): Promise<BillingOrder> {
  return contentFlowRequest<BillingOrder>(`/billing/orders/${orderNo}/cancel`, {
    method: 'POST',
  })
}

export function listBillingOrders(
  page = 1,
  pageSize = 20,
): Promise<ContentFlowPaginatedData<BillingOrder>> {
  return contentFlowRequest<ContentFlowPaginatedData<BillingOrder>>('/billing/orders', {
    query: { page, page_size: pageSize },
  })
}

export function applyInvoice(
  orderNo: string,
  payload: InvoiceApplyPayload,
): Promise<Invoice> {
  return contentFlowRequest<Invoice>(`/billing/orders/${orderNo}/invoice`, {
    method: 'POST',
    body: payload,
  })
}

export function listInvoices(): Promise<Invoice[]> {
  return contentFlowRequest<Invoice[]>('/billing/invoices')
}

export function getSubscriptionMe(): Promise<Subscription> {
  return contentFlowRequest<Subscription>('/subscription/me')
}

/* ===== 消息通知 ===== */

export interface ContentNotification {
  id: string
  type: string
  title: string
  message: string | null
  linkUrl: string | null
  extra: Record<string, unknown> | null
  readAt: string | null
  createdAt: string
}

export function listNotifications(params: {
  page?: number
  pageSize?: number
  type?: string
  onlyUnread?: boolean
} = {}): Promise<{
  items: ContentNotification[]
  total: number
  page: number
  page_size: number
}> {
  return contentFlowRequest('/notifications', {
    query: {
      page: params.page ?? 1,
      page_size: params.pageSize ?? 20,
      type: params.type || undefined,
      only_unread: params.onlyUnread ? 'true' : undefined,
    },
  })
}

export function getUnreadNotificationCount(): Promise<{ count: number }> {
  return contentFlowRequest<{ count: number }>('/notifications/unread-count')
}

export function markNotificationRead(id: string): Promise<{ id: string }> {
  return contentFlowRequest<{ id: string }>(`/notifications/${encodeURIComponent(id)}/read`, {
    method: 'PATCH',
  })
}

export function markAllNotificationsRead(): Promise<{ updated: number }> {
  return contentFlowRequest<{ updated: number }>('/notifications/mark-all-read', {
    method: 'POST',
  })
}

export function deleteNotification(id: string): Promise<{ id: string }> {
  return contentFlowRequest<{ id: string }>(`/notifications/${encodeURIComponent(id)}`, {
    method: 'DELETE',
  })
}

/* ===== 意见反馈 ===== */

export type FeedbackCategory = 'suggestion' | 'bug' | 'other'

export interface FeedbackItem {
  id: string
  category: FeedbackCategory
  content: string
  images: string[] | null
  contact: string | null
  status: 'pending' | 'resolved'
  reply: string | null
  replied_at: string | null
  created_at: string
  updated_at: string
}

export function submitFeedback(payload: {
  category: FeedbackCategory
  content: string
  images?: string[]
  contact?: string
}): Promise<FeedbackItem> {
  return contentFlowRequest<FeedbackItem>('/feedbacks', { method: 'POST', body: payload })
}

export function listFeedbacks(
  page = 1,
  pageSize = 20,
): Promise<ContentFlowPaginatedData<FeedbackItem>> {
  return contentFlowRequest<ContentFlowPaginatedData<FeedbackItem>>('/feedbacks', {
    query: { page, page_size: pageSize },
  })
}

/* ===== 邀请有礼 ===== */

export interface ReferralReward {
  name: string
  points: number
}

export interface ReferralOverview {
  invitation_code: string
  register_reward: ReferralReward | null
  recharge_reward: ReferralReward | null
  stats: { invited_count: number; rewarded_count: number }
}

export interface ReferralListItem {
  id: string
  nickname: string | null
  identity: string | null
  created_at: string | null
  register_granted: boolean
  register_points: number | null
  recharge_granted: boolean
  recharge_points: number | null
}

export function getReferralMe(): Promise<ReferralOverview> {
  return contentFlowRequest<ReferralOverview>('/referral/me')
}

export function listReferrals(
  page = 1,
  pageSize = 20,
): Promise<ContentFlowPaginatedData<ReferralListItem>> {
  return contentFlowRequest<ContentFlowPaginatedData<ReferralListItem>>('/referral/list', {
    query: { page, page_size: pageSize },
  })
}

/* ===== 账号设置 / 登录（/auth/*） ===== */

export interface ContentUserBrief {
  id: string
  email: string
  phone?: string | null
  nickname: string | null
  avatar?: string | null
  role: string
  has_password?: boolean
}

export interface ContentUser {
  id: string
  email: string
  phone?: string | null
  nickname: string | null
  avatar: string | null
  role: string
  status: string
  language: string
  has_password?: boolean
  created_at: string
  updated_at: string
}

export interface TokenResponse {
  access_token: string
  refresh_token: string
  token_type: string
  expires_in: number
  user: ContentUserBrief
}

export interface SendSmsCodePayload {
  phone: string
  purpose: 'register' | 'login' | 'reset_password' | 'change_phone'
  captcha_ticket?: string
}

export function contentLogin(payload: {
  email: string
  password: string
  captcha_ticket?: string
}): Promise<TokenResponse> {
  return contentFlowRequest<TokenResponse>('/auth/login', {
    method: 'POST',
    body: payload,
    auth: false,
  })
}

export function contentLoginByPhonePassword(payload: {
  phone: string
  password: string
  captcha_ticket?: string
}): Promise<TokenResponse> {
  return contentFlowRequest<TokenResponse>('/auth/login-by-phone-password', {
    method: 'POST',
    body: payload,
    auth: false,
  })
}

export function contentLoginBySms(payload: {
  phone: string
  code: string
  invitation_code?: string | null
}): Promise<TokenResponse & { registered?: boolean }> {
  return contentFlowRequest<TokenResponse & { registered?: boolean }>('/auth/login-by-sms', {
    method: 'POST',
    body: payload,
    auth: false,
  })
}

export function contentRegister(payload: {
  phone: string
  code: string
  invitation_code?: string | null
}): Promise<TokenResponse> {
  return contentFlowRequest<TokenResponse>('/auth/register', {
    method: 'POST',
    body: payload,
    auth: false,
  })
}

export function contentSendSmsCode(
  payload: SendSmsCodePayload,
): Promise<{ ttl: number }> {
  return contentFlowRequest<{ ttl: number }>('/auth/send-sms-code', {
    method: 'POST',
    body: payload,
    auth: false,
  })
}

export function contentResetPassword(payload: {
  phone: string
  code: string
  new_password: string
}): Promise<{ user_id: string }> {
  return contentFlowRequest<{ user_id: string }>('/auth/reset-password', {
    method: 'POST',
    body: payload,
    auth: false,
  })
}

export function contentGetMe(): Promise<ContentUser> {
  return contentFlowRequest<ContentUser>('/auth/me')
}

export function contentUpdateMe(payload: {
  nickname?: string
  avatar?: string
  language?: string
}): Promise<ContentUser> {
  return contentFlowRequest<ContentUser>('/auth/me', { method: 'PUT', body: payload })
}

export function contentChangePhone(payload: {
  phone: string
  code: string
}): Promise<ContentUser> {
  return contentFlowRequest<ContentUser>('/auth/me/phone', { method: 'PUT', body: payload })
}

export function contentChangePassword(payload: {
  new_password: string
  current_password?: string
  code?: string
}): Promise<ContentUser> {
  return contentFlowRequest<ContentUser>('/auth/change-password', {
    method: 'POST',
    body: payload,
  })
}

/* ===== 滑块验证码（/captcha） ===== */

export interface SliderData {
  captchaId: string
  bg: string
  puzzle: string
  y: number
  pieceSize: number
  width: number
  height: number
}

export function getSliderCaptcha(): Promise<SliderData> {
  return contentFlowRequest<SliderData>('/captcha/slider', { auth: false })
}

export function verifySliderCaptcha(payload: {
  captchaId: string
  x: number
}): Promise<{ ticket: string }> {
  return contentFlowRequest<{ ticket: string }>('/captcha/verify', {
    method: 'POST',
    body: payload,
    auth: false,
  })
}

/* ===== 埋点（/analytics/track/batch） ===== */

export interface TrackEventPayload {
  event_name: string
  visitor_id: string
  session_id?: string
  page_url?: string
  referrer?: string
  properties?: Record<string, unknown>
  ts?: string
}

export function trackContentAnalytics(events: TrackEventPayload[]): Promise<unknown> {
  return contentFlowRequest('/analytics/track/batch', { method: 'POST', body: { events } })
}

/* ===== 外部签名 URL 文本 / 二进制读取（预览与下载统一收口，组件不裸写 fetch） ===== */

export async function fetchContentText(url: string): Promise<string> {
  let response: Response
  try {
    response = await fetch(url)
  } catch {
    throw new ContentFlowError('文件加载失败，请检查文件是否可访问', -1, 0)
  }
  if (!response.ok) {
    throw new ContentFlowError(`文件加载失败（HTTP ${response.status}）`, response.status, response.status)
  }
  return response.text()
}

export async function fetchContentBlob(url: string): Promise<Blob> {
  let response: Response
  try {
    response = await fetch(url)
  } catch {
    throw new ContentFlowError('文件下载失败，请检查网络或稍后重试', -1, 0)
  }
  if (!response.ok) {
    throw new ContentFlowError(`文件下载失败（HTTP ${response.status}）`, response.status, response.status)
  }
  return response.blob()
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
