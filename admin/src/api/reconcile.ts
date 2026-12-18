import type {
  ReconcileDiff,
  ReconcileDiffListQuery,
  ReconcileResolveRequest,
} from '@/types'
import { request, type PageResult } from './http'

/** GET /adminapi/reconcile-diffs（权限 reconcile.manage） */
export function listReconcileDiffs(
  query: ReconcileDiffListQuery,
): Promise<PageResult<ReconcileDiff>> {
  return request<PageResult<ReconcileDiff>>('/reconcile-diffs', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      provider: query.provider,
      biz_date: query.biz_date,
      diff_type: query.diff_type,
      status: query.status,
      order_no: query.order_no,
    },
  })
}

/** GET /adminapi/reconcile-diffs/{diff_id} */
export function getReconcileDiff(diffId: number): Promise<ReconcileDiff> {
  return request<ReconcileDiff>(`/reconcile-diffs/${diffId}`)
}

/** POST /adminapi/reconcile-diffs/{diff_id}/resolve（仅 pending 可操作） */
export function resolveReconcileDiff(
  diffId: number,
  payload: ReconcileResolveRequest,
): Promise<ReconcileDiff> {
  return request<ReconcileDiff>(`/reconcile-diffs/${diffId}/resolve`, {
    method: 'POST',
    body: payload,
  })
}
