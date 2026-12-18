import type {
  ImportBacklog,
  ImportCancelRequest,
  ImportJobCreateRequest,
  ImportJobDetail,
  ImportJobListQuery,
  ImportItemListQuery,
  ImportRetryRequest,
  Job,
  JobItem,
} from '@/types'
import { request, type PageResult } from './http'

/** 创建资源导入任务（CSV/ZIP/batch），返回任务详情（含字段 42210 校验） */
export function createImportJob(payload: ImportJobCreateRequest): Promise<ImportJobDetail> {
  return request<ImportJobDetail>('/imports', { method: 'POST', body: payload })
}

/** 资源导入任务列表（分页、状态/格式/时间筛选） */
export function listImportJobs(query: ImportJobListQuery): Promise<PageResult<Job>> {
  return request<PageResult<Job>>('/imports', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      status: query.status,
      format: query.format,
      created_from: query.created_from,
      created_to: query.created_to,
    },
  })
}

/** 导入积压可观测 */
export function getImportBacklog(): Promise<ImportBacklog> {
  return request<ImportBacklog>('/imports/backlog')
}

/** 资源导入任务详情（摘要 + 失败原因聚合） */
export function getImportJob(jobId: number): Promise<ImportJobDetail> {
  return request<ImportJobDetail>(`/imports/${jobId}`)
}

/** 资源导入任务逐条子项（分页） */
export function listImportJobItems(
  jobId: number,
  query: ImportItemListQuery,
): Promise<PageResult<JobItem>> {
  return request<PageResult<JobItem>>(`/imports/${jobId}/items`, {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      status: query.status,
      keyword: query.keyword,
    },
  })
}

/** 重试资源导入失败项（confirm=true；可选 item_ids 限定） */
export function retryImportJobFailed(
  jobId: number,
  payload: ImportRetryRequest,
): Promise<ImportJobDetail> {
  return request<ImportJobDetail>(`/imports/${jobId}/retry-failed`, {
    method: 'POST',
    body: payload,
  })
}

/** 取消资源导入任务（confirm=true） */
export function cancelImportJob(jobId: number, payload: ImportCancelRequest): Promise<Job> {
  return request<Job>(`/imports/${jobId}/cancel`, {
    method: 'POST',
    body: payload,
  })
}
