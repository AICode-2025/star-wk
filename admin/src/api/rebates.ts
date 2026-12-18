import type { RebateListQuery, RebateRecord } from '@/types'
import { request, type PageResult } from './http'

/** GET /adminapi/rebates（权限 withdraw.approve） */
export function listRebates(query: RebateListQuery): Promise<PageResult<RebateRecord>> {
  return request<PageResult<RebateRecord>>('/rebates', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      order_id: query.order_id,
      order_no: query.order_no,
      beneficiary_user_id: query.beneficiary_user_id,
      beneficiary_type: query.beneficiary_type,
      direction: query.direction,
      status: query.status,
    },
  })
}