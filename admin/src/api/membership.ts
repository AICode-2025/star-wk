import type {
  MembershipPlan,
  MembershipPlanCreateRequest,
  MembershipPlanListQuery,
  MembershipPlanUpdateRequest,
  MembershipSetting,
  MembershipSettingUpdateRequest,
} from '@/types'
import { request, type PageResult } from './http'

/** GET /adminapi/membership-plans（权限 membership_plan.manage） */
export function listMembershipPlans(
  query: MembershipPlanListQuery,
): Promise<PageResult<MembershipPlan>> {
  return request<PageResult<MembershipPlan>>('/membership-plans', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      keyword: query.keyword,
      is_on_sale: query.is_on_sale,
    },
  })
}

/** POST /adminapi/membership-plans（confirm=true 必填） */
export function createMembershipPlan(
  payload: MembershipPlanCreateRequest,
): Promise<MembershipPlan> {
  return request<MembershipPlan>('/membership-plans', { method: 'POST', body: payload })
}

/** GET /adminapi/membership-plans/{plan_id} */
export function getMembershipPlan(planId: number): Promise<MembershipPlan> {
  return request<MembershipPlan>(`/membership-plans/${planId}`)
}

/** PATCH /adminapi/membership-plans/{plan_id}（confirm=true 必填） */
export function updateMembershipPlan(
  planId: number,
  payload: MembershipPlanUpdateRequest,
): Promise<MembershipPlan> {
  return request<MembershipPlan>(`/membership-plans/${planId}`, {
    method: 'PATCH',
    body: payload,
  })
}

/** DELETE /adminapi/membership-plans/{plan_id} */
export function deleteMembershipPlan(planId: number): Promise<null> {
  return request<null>(`/membership-plans/${planId}`, { method: 'DELETE' })
}

/** GET /adminapi/settings/membership（权限 setting.manage；contracts/admin.yaml） */
export function getMembershipSetting(): Promise<MembershipSetting> {
  return request<MembershipSetting>('/settings/membership')
}

/**
 * PATCH /adminapi/settings/membership（权限 setting.manage；confirm=true 必填，expected_version 可选）
 * 字段：member_discount_percent / monthly_free_quota / free_quota_enabled
 */
export function updateMembershipSetting(
  payload: MembershipSettingUpdateRequest,
): Promise<MembershipSetting> {
  return request<MembershipSetting>('/settings/membership', {
    method: 'PATCH',
    body: payload,
  })
}
