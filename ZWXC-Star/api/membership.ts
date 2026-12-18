/** 会员计划接口（openapi.yaml 基线，字段兼容）：GET /membership-plans（公开）
 *  服务层归一化周期模型字段（duration_value / duration_unit / is_lifetime）并透传可选折扣与免费额度字段。
 */
import { get, type GetOptions, type QueryValue } from '../common/request'
import { normalizeMembershipPlan, sortMembershipPlans } from '../common/membership'
import type { MembershipPlanListData } from '../types/trade'

export interface MembershipPlanListParams {
	page?: number
	page_size?: number
}

export function listMembershipPlans(
	params: MembershipPlanListParams = {},
	options?: GetOptions
): Promise<MembershipPlanListData> {
	const query: Record<string, QueryValue> = {}
	if (params.page !== undefined) query.page = params.page
	if (params.page_size !== undefined) query.page_size = params.page_size
	return get<MembershipPlanListData>('membership-plans', query, options).then((res) => {
		const rawList = Array.isArray(res.list) ? res.list : []
		const list = sortMembershipPlans(rawList.map(normalizeMembershipPlan))
		return { ...res, list }
	})
}
