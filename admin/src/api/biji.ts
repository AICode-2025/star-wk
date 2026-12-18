/**
 * 得到大脑只读导入接口层
 * 契约：contracts/admin.yaml
 * - 导入任务/详情/重试/配额为已实现端点
 * - /biji/items/{knowledge_id}/convert 与 /biji/items/convert-batch 转换目标为 article 草稿（待实现）
 */
import { request, type PageResult } from './http'
import type {
  BijiConvertBatchRequest,
  BijiConvertBatchResult,
  BijiConvertResult,
  BijiImportJob,
  BijiImportJobCreateRequest,
  BijiImportJobDetail,
  BijiImportJobListQuery,
  BijiQuota,
  ImportRetryRequest,
  JobItemStatus,
} from '@/types'

/** GET /biji/imports — 得到大脑导入任务列表（默认 job_id:desc） */
export function listBijiImports(
  query: BijiImportJobListQuery = {},
): Promise<PageResult<BijiImportJob>> {
  return request<PageResult<BijiImportJob>>('/biji/imports', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      status: query.status,
      scope: query.scope,
    },
  })
}

/** GET /biji/imports/{job_id} — 任务详情（含单批子项 ≤200 与失败聚合） */
export function getBijiImportJob(jobId: number): Promise<BijiImportJobDetail> {
  return request<BijiImportJobDetail>(`/biji/imports/${jobId}`)
}

/** POST /biji/imports — 创建得到大脑只读导入任务 */
export function createBijiImportJob(
  payload: BijiImportJobCreateRequest,
  idempotencyKey?: string,
): Promise<BijiImportJobDetail> {
  return request<BijiImportJobDetail>('/biji/imports', {
    method: 'POST',
    body: payload,
    headers: idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : undefined,
  })
}

/** POST /biji/imports/{job_id}/retry-failed — 仅重试 failed 子项（上限 3；confirm=true 必填） */
export function retryBijiImportFailed(
  jobId: number,
  payload: ImportRetryRequest,
): Promise<BijiImportJobDetail> {
  return request<BijiImportJobDetail>(`/biji/imports/${jobId}/retry-failed`, {
    method: 'POST',
    body: payload,
  })
}

/** GET /biji/quota — 得到大脑配额只读摘要（脱敏，不返回 API Key/原始报文） */
export function getBijiQuota(): Promise<BijiQuota> {
  return request<BijiQuota>('/biji/quota')
}

/** POST /biji/items/{knowledge_id}/convert — 单条素材转资讯草稿（status=draft，不自动发布） */
export function convertBijiItem(knowledgeId: number): Promise<BijiConvertResult> {
  return request<BijiConvertResult>(`/biji/items/${knowledgeId}/convert`, {
    method: 'POST',
  })
}

/** POST /biji/items/convert-batch — 批量素材转资讯草稿（逐条独立事务，返回逐条结果） */
export function batchConvertBijiItems(
  payload: BijiConvertBatchRequest,
): Promise<BijiConvertBatchResult> {
  return request<BijiConvertBatchResult>('/biji/items/convert-batch', {
    method: 'POST',
    body: payload,
  })
}

/** 供页面判断单批是否超过上限（契约：详情单批上限 200） */
export const BIJI_DETAIL_ITEM_LIMIT = 200

export function isBijiItemRetryable(status: JobItemStatus, retryCount: number): boolean {
  return status === 'failed' && retryCount < 3
}
