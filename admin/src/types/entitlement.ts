import type { PageQuery } from '@/api/http'

/** 权益来源类型，对齐 contracts/admin.yaml */
export type EntitlementSourceType = 'membership' | 'order' | 'admin'

/** 权益状态，对齐 contracts/admin.yaml */
export type EntitlementStatus = 'active' | 'expired' | 'revoked'

export interface Entitlement {
  entitlement_id: number
  user_id: number
  resource_id: number
  source_type: EntitlementSourceType
  source_id: number
  granted_at: string
  expire_at?: string | null
  status: EntitlementStatus
  version: number
  updated_at: string
  /** 新增只读字段（按订单发放时返回） */
  order_id?: number | null
  order_no?: string | null
  order_biz_type?: string | null
  order_status?: string | null
}

export interface EntitlementListQuery extends PageQuery {
  sort?: string
  user_id?: number
  resource_id?: number
  source_type?: EntitlementSourceType | ''
  status?: EntitlementStatus | ''
}

export interface EntitlementCreateRequest {
  user_id: number
  resource_id: number
  expire_at?: string | null
  reason?: string
  confirm: boolean
}

export interface EntitlementRevokeRequest {
  reason?: string
  confirm: boolean
}
