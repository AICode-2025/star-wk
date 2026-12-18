import type {
  TakedownActionRequest,
  TakedownReasonRequest,
  TakedownRequest,
  TakedownRequestCreateRequest,
  TakedownRequestListQuery,
} from '@/types'
import { request, type PageResult } from './http'

/** GET /adminapi/takedown-requests（权限 resource.takedown） */
export function listTakedownRequests(
  query: TakedownRequestListQuery,
): Promise<PageResult<TakedownRequest>> {
  return request<PageResult<TakedownRequest>>('/takedown-requests', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      status: query.status,
      resource_id: query.resource_id,
      claim_type: query.claim_type,
      created_from: query.created_from,
      created_to: query.created_to,
    },
  })
}

/** GET /adminapi/takedown-requests/{request_id} */
export function getTakedownRequest(requestId: number): Promise<TakedownRequest> {
  return request<TakedownRequest>(`/takedown-requests/${requestId}`)
}

/** POST /adminapi/takedown-requests（后台代录，permission resource.takedown + CSRF） */
export function createTakedownRequest(
  payload: TakedownRequestCreateRequest,
): Promise<TakedownRequest> {
  return request<TakedownRequest>('/takedown-requests', { method: 'POST', body: payload })
}

/** POST /adminapi/takedown-requests/{request_id}/temp-takedown（pending → temp_takedown） */
export function tempTakedownRequest(
  requestId: number,
  payload: TakedownActionRequest,
): Promise<TakedownRequest> {
  return request<TakedownRequest>(`/takedown-requests/${requestId}/temp-takedown`, {
    method: 'POST',
    body: payload,
  })
}

/** POST /adminapi/takedown-requests/{request_id}/confirm-takedown（temp_takedown → confirmed） */
export function confirmTakedownRequest(
  requestId: number,
  payload: TakedownActionRequest,
): Promise<TakedownRequest> {
  return request<TakedownRequest>(`/takedown-requests/${requestId}/confirm-takedown`, {
    method: 'POST',
    body: payload,
  })
}

/** POST /adminapi/takedown-requests/{request_id}/reject（pending → rejected，reason 必填） */
export function rejectTakedownRequest(
  requestId: number,
  payload: TakedownReasonRequest,
): Promise<TakedownRequest> {
  return request<TakedownRequest>(`/takedown-requests/${requestId}/reject`, {
    method: 'POST',
    body: payload,
  })
}

/** POST /adminapi/takedown-requests/{request_id}/restore（temp_takedown → restored，reason 必填） */
export function restoreTakedownRequest(
  requestId: number,
  payload: TakedownReasonRequest,
): Promise<TakedownRequest> {
  return request<TakedownRequest>(`/takedown-requests/${requestId}/restore`, {
    method: 'POST',
    body: payload,
  })
}