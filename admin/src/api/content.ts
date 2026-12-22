/**
 * 内容中台接口层（/content/*）
 * 契约：contracts/admin.yaml v2.1.0
 * 权限：content.documents.* / content.slices.* / content.generations.* / content.distributions.*
 */
import { request, uploadBinary, type PageResult } from './http'
import type {
  ContentDistributionListQuery,
  ContentDistributionRecord,
  ContentDocument,
  ContentDocumentListQuery,
  ContentDocumentUploadResult,
  ContentGenerationAuditRequest,
  ContentGenerationCreateRequest,
  ContentGenerationListQuery,
  ContentGenerationTask,
  ContentImportBijiRequest,
  ContentImportBijiResult,
  ContentSliceSearchData,
  ContentSliceSearchQuery,
  ContentSliceToDraftRequest,
  ContentSliceToDraftResult,
  ContentSliceTriggerChunkRequest,
  ContentSliceTriggerChunkResult,
} from '@/types'

/* ===== G1 内容文档 ===== */

/** GET /content/documents — 内容文档分页列表（排序白名单：id / created_at / updated_at） */
export function listContentDocuments(
  query: ContentDocumentListQuery = {},
): Promise<PageResult<ContentDocument>> {
  return request<PageResult<ContentDocument>>('/content/documents', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      source_type: query.source_type,
      status: query.status,
      keyword: query.keyword,
    },
  })
}

/** GET /content/documents/{document_id} — 内容文档详情（含 content_text 全文） */
export function getContentDocument(documentId: number): Promise<ContentDocument> {
  return request<ContentDocument>(`/content/documents/${documentId}`)
}

/** POST /content/documents/import-biji — 触发得到大脑导入（幂等键 source_type + source_id） */
export function importContentDocumentsFromBiji(
  payload: ContentImportBijiRequest,
): Promise<ContentImportBijiResult> {
  return request<ContentImportBijiResult>('/content/documents/import-biji', {
    method: 'POST',
    body: payload,
  })
}

/** POST /content/documents/upload — 本地上传 PDF/Word（multipart/form-data 直传文件） */
export function uploadContentDocument(
  file: File,
  options: { title?: string } = {},
): Promise<ContentDocumentUploadResult> {
  const form = new FormData()
  form.append('file', file)
  const title = options.title?.trim()
  if (title) form.append('title', title)
  return uploadBinary<ContentDocumentUploadResult>('/content/documents/upload', form, {
    method: 'POST',
    withAuth: true,
  })
}

/* ===== G2 内容切片 ===== */

/** GET /content/slices — 切片检索（keyword 必填；可选 document_id / top_n / vector） */
export function searchContentSlices(query: ContentSliceSearchQuery): Promise<ContentSliceSearchData> {
  return request<ContentSliceSearchData>('/content/slices', {
    query: {
      keyword: query.keyword,
      vector: query.vector,
      document_id: query.document_id,
      top_n: query.top_n,
    },
  })
}

/** POST /content/slices/trigger-chunk/{document_id} — 手动触发切块（200 同步 / 202 异步） */
export function triggerContentChunk(
  documentId: number,
  payload: ContentSliceTriggerChunkRequest = {},
): Promise<ContentSliceTriggerChunkResult> {
  return request<ContentSliceTriggerChunkResult>(`/content/slices/trigger-chunk/${documentId}`, {
    method: 'POST',
    body: payload,
  })
}

/** POST /content/slices/to-draft — 选中切片合成资讯草稿（source_type=content_hub） */
export function convertContentSlicesToDraft(
  payload: ContentSliceToDraftRequest,
): Promise<ContentSliceToDraftResult> {
  return request<ContentSliceToDraftResult>('/content/slices/to-draft', {
    method: 'POST',
    body: payload,
  })
}

/* ===== G3 AI 生成 ===== */

/** POST /content/generations — 创建 AI 生成任务 */
export function createContentGeneration(
  payload: ContentGenerationCreateRequest,
): Promise<ContentGenerationTask> {
  return request<ContentGenerationTask>('/content/generations', {
    method: 'POST',
    body: payload,
  })
}

/** GET /content/generations — AI 生成任务分页列表 */
export function listContentGenerations(
  query: ContentGenerationListQuery = {},
): Promise<PageResult<ContentGenerationTask>> {
  return request<PageResult<ContentGenerationTask>>('/content/generations', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      document_id: query.document_id,
      status: query.status,
      audit_status: query.audit_status,
      provider: query.provider,
      model: query.model,
    },
  })
}

/** GET /content/generations/{generation_id} — AI 生成任务详情（含 result_text 全文与 reference_slices） */
export function getContentGeneration(generationId: number): Promise<ContentGenerationTask> {
  return request<ContentGenerationTask>(`/content/generations/${generationId}`)
}

/** POST /content/generations/{generation_id}/audit — 人工审核（approve / reject / withdraw） */
export function auditContentGeneration(
  generationId: number,
  payload: ContentGenerationAuditRequest,
): Promise<ContentGenerationTask> {
  return request<ContentGenerationTask>(`/content/generations/${generationId}/audit`, {
    method: 'POST',
    body: payload,
  })
}

/* ===== G4 渠道分发 ===== */

/** GET /content/distributions — 分发记录分页列表 */
export function listContentDistributions(
  query: ContentDistributionListQuery = {},
): Promise<PageResult<ContentDistributionRecord>> {
  return request<PageResult<ContentDistributionRecord>>('/content/distributions', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      generation_task_id: query.generation_task_id,
      channel: query.channel,
      status: query.status,
    },
  })
}

/** GET /content/distributions/{distribution_id} — 分发记录详情 */
export function getContentDistribution(distributionId: number): Promise<ContentDistributionRecord> {
  return request<ContentDistributionRecord>(`/content/distributions/${distributionId}`)
}
