/**
 * 网盘检测接口层
 * 契约：contracts/admin.yaml（6 个端点均待实现，全部走真实 request()，不使用 Mock）
 * 权限：link.manage
 */
import { request, type PageResult } from './http'
import type {
  NetdiskCheckResult,
  NetdiskCheckResultListQuery,
  NetdiskCheckResultMarkRequest,
  NetdiskCheckTask,
  NetdiskCheckTaskCreateRequest,
  NetdiskCheckTaskDetail,
  NetdiskCheckTaskListQuery,
} from '@/types'

/** GET /netdisk-checks — 网盘检测任务列表（默认 job_id:desc） */
export function listNetdiskCheckTasks(
  query: NetdiskCheckTaskListQuery = {},
): Promise<PageResult<NetdiskCheckTask>> {
  return request<PageResult<NetdiskCheckTask>>('/netdisk-checks', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      status: query.status,
      created_from: query.created_from,
      created_to: query.created_to,
    },
  })
}

/** POST /netdisk-checks — 创建网盘检测任务（202 异步执行；可选 Idempotency-Key） */
export function createNetdiskCheckTask(
  payload: NetdiskCheckTaskCreateRequest,
  idempotencyKey?: string,
): Promise<NetdiskCheckTask> {
  const key = idempotencyKey?.trim()
  return request<NetdiskCheckTask>('/netdisk-checks', {
    method: 'POST',
    body: payload,
    headers: key ? { 'Idempotency-Key': key } : undefined,
  })
}

/** GET /netdisk-checks/{job_id} — 网盘检测任务详情（含逐资源子项，单批上限 500） */
export function getNetdiskCheckTask(jobId: number): Promise<NetdiskCheckTaskDetail> {
  return request<NetdiskCheckTaskDetail>(`/netdisk-checks/${jobId}`)
}

/** GET /netdisk-checks/results — 网盘检测结果列表与筛选 */
export function listNetdiskCheckResults(
  query: NetdiskCheckResultListQuery = {},
): Promise<PageResult<NetdiskCheckResult>> {
  return request<PageResult<NetdiskCheckResult>>('/netdisk-checks/results', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      status: query.status,
      platform: query.platform,
      handle_status: query.handle_status,
      resource_id: query.resource_id,
      keyword: query.keyword,
      last_checked_from: query.last_checked_from,
      last_checked_to: query.last_checked_to,
    },
  })
}

/** POST /netdisk-checks/results/{result_id}/recheck — 单条同步重检 */
export function recheckNetdiskCheckResult(resultId: number): Promise<NetdiskCheckResult> {
  return request<NetdiskCheckResult>(`/netdisk-checks/results/${resultId}/recheck`, {
    method: 'POST',
  })
}

/** POST /netdisk-checks/results/{result_id}/mark — 标记处理 invalid 结果（下线或忽略，confirm=true） */
export function markNetdiskCheckResult(
  resultId: number,
  payload: NetdiskCheckResultMarkRequest,
): Promise<NetdiskCheckResult> {
  return request<NetdiskCheckResult>(`/netdisk-checks/results/${resultId}/mark`, {
    method: 'POST',
    body: payload,
  })
}
