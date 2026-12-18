import type {
  Entitlement,
  EntitlementCreateRequest,
  EntitlementListQuery,
  EntitlementRevokeRequest,
} from '@/types'
import { request, type PageResult } from './http'

/** GET /adminapi/entitlements（权限 entitlement.manage） */
export function listEntitlements(query: EntitlementListQuery): Promise<PageResult<Entitlement>> {
  return request<PageResult<Entitlement>>('/entitlements', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      user_id: query.user_id,
      resource_id: query.resource_id,
      source_type: query.source_type,
      status: query.status,
    },
  })
}

/** POST /adminapi/entitlements（手工授予，固定 source_type=admin/source_id=0） */
export function createEntitlement(payload: EntitlementCreateRequest): Promise<Entitlement> {
  return request<Entitlement>('/entitlements', { method: 'POST', body: payload })
}

/** POST /adminapi/entitlements/{entitlement_id}/revoke（仅 active 可撤销） */
export function revokeEntitlement(
  entitlementId: number,
  payload: EntitlementRevokeRequest,
): Promise<Entitlement> {
  return request<Entitlement>(`/entitlements/${entitlementId}/revoke`, {
    method: 'POST',
    body: payload,
  })
}
