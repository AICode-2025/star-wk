import type {
  BatchJobDetail,
  BatchJobListQuery,
  BatchJobRetryRequest,
  BatchPricingRequest,
  Job,
} from '@/types'
import { request, type PageResult } from './http'

/** 批量设置付费策略/价格：同步逐条执行，返回 job + items */
export function createBatchPricing(payload: BatchPricingRequest): Promise<BatchJobDetail> {
  return request<BatchJobDetail>('/resources/batch-pricing', { method: 'POST', body: payload })
}

/** 批量任务列表 */
export function listBatchJobs(query: BatchJobListQuery): Promise<PageResult<Job>> {
  return request<PageResult<Job>>('/batch-jobs', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      job_type: query.job_type,
      status: query.status,
    },
  })
}

/** 批量任务详情（含逐条结果） */
export function getBatchJob(jobId: number): Promise<BatchJobDetail> {
  return request<BatchJobDetail>(`/batch-jobs/${jobId}`)
}

/** 重试批量任务失败项（上限 3 次） */
export function retryBatchJobFailed(
  jobId: number,
  payload: BatchJobRetryRequest,
): Promise<BatchJobDetail> {
  return request<BatchJobDetail>(`/batch-jobs/${jobId}/retry-failed`, {
    method: 'POST',
    body: payload,
  })
}
