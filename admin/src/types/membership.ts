import type { PageQuery } from '@/api/http'

/** 会员周期单位（duration_value + duration_unit + is_lifetime） */
export type VipDurationUnit = 'day' | 'week' | 'month' | 'year'

/** VIP 套餐（MembershipPlan），对齐 contracts/admin.yaml */
export interface MembershipPlan {
  plan_id: number
  name: string
  level?: string
  price_cents: number
  /** 终身计划可为 null 或 0（兼容现有后端实现） */
  duration_value: number | null
  /** 终身计划可为 null 或 day（兼容现有后端实现） */
  duration_unit: VipDurationUnit | null
  is_lifetime: boolean
  /** @deprecated 仅兼容读取，不参与到期计算与排序 */
  duration_days?: number | null
  benefits?: string | null
  is_on_sale: boolean
  created_at: string
  updated_at: string
}

export interface MembershipPlanListQuery extends PageQuery {
  sort?: string
  keyword?: string
  is_on_sale?: boolean
}

export interface MembershipPlanCreateRequest {
  name: string
  level?: string
  price_cents: number
  /** is_lifetime=true 时可省略 */
  duration_value?: number
  /** is_lifetime=true 时可省略 */
  duration_unit?: VipDurationUnit
  is_lifetime: boolean
  benefits?: string | null
  is_on_sale?: boolean
  reason?: string
  confirm: boolean
}

export interface MembershipPlanUpdateRequest {
  name?: string
  level?: string
  price_cents?: number
  duration_value?: number
  duration_unit?: VipDurationUnit
  is_lifetime?: boolean
  benefits?: string | null
  is_on_sale?: boolean
  reason?: string
  confirm: boolean
}

/** 会员设置（MembershipSetting，对齐 contracts/admin.yaml） */
export interface MembershipSetting {
  key: 'membership'
  member_discount_percent: number
  monthly_free_quota: number
  free_quota_enabled: boolean
  version: number
  updated_at?: string | null
}

export interface MembershipSettingUpdateRequest {
  member_discount_percent?: number
  monthly_free_quota?: number
  free_quota_enabled?: boolean
  expected_version?: number
  reason?: string
  confirm: boolean
}
