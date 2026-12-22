/**
 * 内容中台类型，字段口径对齐 contracts/admin.yaml v2.1.0（/content/* 系列）
 * 相关路径：/content/documents、/content/documents/{document_id}、/content/documents/import-biji、
 *          /content/documents/upload、/content/slices、/content/slices/trigger-chunk/{document_id}、
 *          /content/slices/to-draft、/content/generations、/content/generations/{generation_id}、
 *          /content/generations/{generation_id}/audit、/content/distributions、/content/distributions/{distribution_id}
 * 相关权限：content.documents.* / content.slices.* / content.generations.* / content.distributions.*
 */

import type { PageQuery } from '@/api/http'

/* ===== G1 内容文档 ===== */

export type ContentSourceType = 'biji' | 'feishu' | 'local_upload' | 'manual'

export type ContentDocumentStatus =
  | 'draft'
  | 'slicing'
  | 'sliced'
  | 'generating'
  | 'generated'
  | 'archived'

export type ContentMediaType = 'text' | 'image' | 'pdf' | 'word'

export interface ContentDocument {
  id: number
  source_type: ContentSourceType
  source_id: string
  source_url?: string | null
  title: string
  summary: string
  content_text: string
  media_type: ContentMediaType
  word_count: number
  extra?: Record<string, unknown> | null
  status: ContentDocumentStatus
  created_at: string
  updated_at: string
}

/** GET /content/documents 查询参数（排序白名单：id / created_at / updated_at） */
export interface ContentDocumentListQuery extends PageQuery {
  sort?: string
  source_type?: ContentSourceType | ''
  status?: ContentDocumentStatus | ''
  keyword?: string
}

export type ContentImportBijiScope = 'knowledge_base' | 'directory' | 'note_ids'

/** POST /content/documents/import-biji 请求体（契约 ContentImportBijiRequest） */
export interface ContentImportBijiRequest {
  scope: ContentImportBijiScope
  scope_ref?: string
  note_ids?: string[]
  limit?: number
}

/** POST /content/documents/import-biji 响应数据 */
export interface ContentImportBijiResult {
  imported_count?: number
  duplicated_count?: number
  failed_count?: number
  job_id?: string | null
}

/** POST /content/documents/upload 响应数据 */
export interface ContentDocumentUploadResult {
  document_id?: number
  media_type?: ContentMediaType
  word_count?: number
}

/* ===== G2 内容切片 ===== */

/** GET /content/slices 检索结果项（契约 ContentSliceSearchResult） */
export interface ContentSliceSearchResult {
  slice_id: number
  document_id: number
  chunk_seq: number
  text_excerpt: string
  offset_start: number
  offset_end: number
  score: number
  score_fulltext?: number | null
  score_vector?: number | null
  document_title: string
}

/** GET /content/slices 响应数据 */
export interface ContentSliceSearchData {
  keyword: string
  total: number
  results: ContentSliceSearchResult[]
}

/** GET /content/slices 查询参数 */
export interface ContentSliceSearchQuery {
  keyword: string
  vector?: string
  document_id?: number
  top_n?: number
}

/** POST /content/slices/trigger-chunk/{document_id} 请求体（契约 ContentSliceTriggerChunkRequest） */
export interface ContentSliceTriggerChunkRequest {
  chunk_strategy?: string
  max_chars?: number
  overlap_chars?: number
}

/** POST /content/slices/trigger-chunk/{document_id} 响应数据（异步 202 时可能仅返回 job_id） */
export interface ContentSliceTriggerChunkResult {
  document_id?: number
  slice_count?: number
  chunk_strategy?: string
  job_id?: string
}

export type ContentSliceMergeStrategy = 'as_is' | 'strip_duplicate_whitespace' | 'paragraph_only'

/** POST /content/slices/to-draft 请求体（契约 ContentSliceToDraftRequest） */
export interface ContentSliceToDraftRequest {
  document_id: number
  slice_ids: number[]
  draft_title?: string
  merge_strategy?: ContentSliceMergeStrategy
}

/** POST /content/slices/to-draft 响应数据 */
export interface ContentSliceToDraftResult {
  article_id: number
  slice_count: number
}

/* ===== G3 AI 生成 ===== */

export type ContentGenerationStatus = 'pending' | 'running' | 'succeeded' | 'failed'

export type ContentAuditStatus = 'pending' | 'approved' | 'rejected' | 'withdrawn'

export type ContentGenerationProvider = 'bailian' | 'deepseek' | 'doubao'

/** 生成任务记录（契约 ContentGenerationTask） */
export interface ContentGenerationTask {
  id: number
  document_id: number
  provider: ContentGenerationProvider
  model: string
  prompt_version: string
  prompt_text_preview: string
  slice_ids: number[]
  reference_slices?: number[] | null
  status: ContentGenerationStatus
  audit_status: ContentAuditStatus
  result_text?: string | null
  result_meta?: Record<string, unknown> | null
  duration_ms?: number | null
  retry_count: number
  error_code?: string | null
  error_message?: string | null
  created_at: string
  updated_at: string
}

/** GET /content/generations 查询参数（排序白名单：id / created_at / updated_at） */
export interface ContentGenerationListQuery extends PageQuery {
  sort?: string
  document_id?: number
  status?: ContentGenerationStatus | ''
  audit_status?: ContentAuditStatus | ''
  provider?: ContentGenerationProvider | ''
  model?: string
}

/** POST /content/generations 请求体（契约 ContentGenerationCreateRequest） */
export interface ContentGenerationCreateRequest {
  document_id: number
  provider: ContentGenerationProvider
  model: string
  prompt_version?: string
  slice_ids?: number[]
  temperature?: number
}

export type ContentGenerationAuditAction = 'approve' | 'reject' | 'withdraw'

/** POST /content/generations/{generation_id}/audit 请求体（契约 ContentGenerationAuditRequest） */
export interface ContentGenerationAuditRequest {
  action: ContentGenerationAuditAction
  reason?: string
}

/* ===== G4 渠道分发 ===== */

export type ContentDistributionChannel =
  | 'h5'
  | 'wechat_miniapp'
  | 'app'
  | 'weibo'
  | 'third_party_gateway'

export type ContentDistributionStatus = 'pending' | 'published' | 'failed' | 'revoked'

/** 分发记录（契约 ContentDistributionRecord） */
export interface ContentDistributionRecord {
  id: number
  generation_task_id: number
  channel: ContentDistributionChannel
  external_platform: string
  external_id: string
  external_url: string
  status: ContentDistributionStatus
  error_code?: string | null
  error_message?: string | null
  retry_count: number
  published_at?: string | null
  revoked_at?: string | null
  created_at: string
  updated_at: string
}

/** GET /content/distributions 查询参数（排序白名单：id / created_at / published_at / revoked_at） */
export interface ContentDistributionListQuery extends PageQuery {
  sort?: string
  generation_task_id?: number
  channel?: ContentDistributionChannel | ''
  status?: ContentDistributionStatus | ''
}
