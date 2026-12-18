/**
 * 内容手动发布/下线批量任务接口层
 * 契约：contracts/admin.yaml
 */
import type {
  Job,
  PublishJobCreateRequest,
  PublishJobDetail,
  PublishJobListQuery,
  PublishJobRetryRequest,
} from '@/types'
import { request, type PageResult } from './http'

/** GET /publish-jobs — content_publish 任务列表 */
export function listPublishJobs(query: PublishJobListQuery = {}): Promise<PageResult<Job>> {
  return request<PageResult<Job>>('/publish-jobs', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      content_type: query.content_type,
      action: query.action,
      status: query.status,
    },
  })
}

/** POST /publish-jobs — 创建并同步逐条执行内容发布/下线任务（支持 Idempotency-Key） */
export function createPublishJob(
  payload: PublishJobCreateRequest,
  idempotencyKey: string,
): Promise<PublishJobDetail> {
  return request<PublishJobDetail>('/publish-jobs', {
    method: 'POST',
    body: payload,
    headers: { 'Idempotency-Key': idempotencyKey },
  })
}

/** GET /publish-jobs/{job_id} — 任务详情与逐条结果 */
export function getPublishJob(jobId: number): Promise<PublishJobDetail> {
  return request<PublishJobDetail>(`/publish-jobs/${jobId}`)
}

/** POST /publish-jobs/{job_id}/retry-failed — 重试失败项（上限 3 次） */
export function retryPublishJobFailed(
  jobId: number,
  payload: PublishJobRetryRequest = {},
): Promise<PublishJobDetail> {
  return request<PublishJobDetail>(`/publish-jobs/${jobId}/retry-failed`, {
    method: 'POST',
    body: payload,
  })
}
