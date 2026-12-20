/**
 * 外链巡检 / 域名白名单接口层
 * 契约：contracts/admin.yaml
 * 路径：/link-checks、/link-checks/{job_id}、/link-checks/{job_id}/retry-failed、
 *       /settings/link-domain-whitelist
 */
import { request, type PageResult } from './http'
import type {
  ImportRetryRequest,
  JobItemStatus,
  LinkCheckJob,
  LinkCheckJobCreateRequest,
  LinkCheckJobDetail,
  LinkCheckJobListQuery,
  LinkDomainWhitelist,
  LinkDomainWhitelistUpdateRequest,
} from '@/types'

/** GET /link-checks — 外链巡检任务列表（默认 job_id:desc） */
export function listLinkCheckJobs(
  query: LinkCheckJobListQuery = {},
): Promise<PageResult<LinkCheckJob>> {
  return request<PageResult<LinkCheckJob>>('/link-checks', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      status: query.status || undefined,
      created_from: query.created_from,
      created_to: query.created_to,
    },
  })
}

/** POST /link-checks — 触发外链巡检任务 */
export function createLinkCheckJob(
  payload: LinkCheckJobCreateRequest,
): Promise<LinkCheckJobDetail> {
  return request<LinkCheckJobDetail>('/link-checks', {
    method: 'POST',
    body: payload,
  })
}

/** GET /link-checks/{job_id} — 巡检任务详情（含结果子项 ≤500） */
export function getLinkCheckJob(jobId: number): Promise<LinkCheckJobDetail> {
  return request<LinkCheckJobDetail>(`/link-checks/${jobId}`)
}

/** POST /link-checks/{job_id}/retry-failed — 仅重试 failed 子项（上限 3；confirm=true 必填） */
export function retryLinkCheckFailed(
  jobId: number,
  payload: ImportRetryRequest,
): Promise<LinkCheckJobDetail> {
  return request<LinkCheckJobDetail>(`/link-checks/${jobId}/retry-failed`, {
    method: 'POST',
    body: payload,
  })
}

/** GET /settings/link-domain-whitelist — 读取外链域名白名单 */
export function getLinkDomainWhitelist(): Promise<LinkDomainWhitelist> {
  return request<LinkDomainWhitelist>('/settings/link-domain-whitelist')
}

/** PATCH /settings/link-domain-whitelist — 全量替换（二次确认 + 乐观锁 + version 递增） */
export function updateLinkDomainWhitelist(
  payload: LinkDomainWhitelistUpdateRequest,
): Promise<LinkDomainWhitelist> {
  return request<LinkDomainWhitelist>('/settings/link-domain-whitelist', {
    method: 'PATCH',
    body: payload,
  })
}

export function isLinkCheckItemRetryable(status: JobItemStatus, retryCount: number): boolean {
  return status === 'failed' && retryCount < 3
}
