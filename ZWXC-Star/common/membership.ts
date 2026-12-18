/** 会员展示服务层（纯函数，无请求依赖）
 *  字段按契约基线：price_cents / duration_value / duration_unit / is_lifetime /
 *  member_discount_percent / monthly_free_quota / free_quota_used / free_quota_remaining /
 *  free_quota_reset_at。后端未合并字段时全部按可选处理，缺失不伪造。
 */
import { formatDateOnly } from './resourceMeta'
import type { MembershipPlan, MembershipPlanListData } from '../types/trade'
import type { MembershipSummary } from '../types/auth'

/** 业务口径固定 8 折；仅当接口未返回有效 member_discount_percent 时兜底 */
export const DEFAULT_MEMBER_DISCOUNT_PERCENT = 80

export interface MembershipPeriodView {
	key: string
	/** 周期标签：月付 / 年付 / 终身 / N 天 */
	tag: string
	/** 简称：月 / 年 / 终身 / 天 */
	short: string
	/** 明细：1 个月 / 1 年 / 长期有效 / 30 天 */
	detail: string
}

export interface FreeQuotaView {
	monthly_free_quota: number
	free_quota_used: number | null
	free_quota_remaining: number | null
	free_quota_reset_at: string
}

function numberOrNull(raw: unknown): number | null {
	if (raw === null || raw === undefined || raw === '') return null
	const value = Number(raw)
	if (isNaN(value)) return null
	return value
}

function boolOf(raw: unknown): boolean {
	return raw === true || raw === 1 || raw === '1' || raw === 'true'
}

export function normalizeDurationUnit(raw: unknown): string {
	if (raw === null || raw === undefined) return ''
	const lower = String(raw).trim().toLowerCase()
	if (lower === 'days') return 'day'
	if (lower === 'weeks') return 'week'
	if (lower === 'months') return 'month'
	if (lower === 'years') return 'year'
	return lower
}

export function isLifetimePlan(plan: MembershipPlan): boolean {
	return boolOf(plan.is_lifetime)
}

/** 列表接口字段归一化：保留后端原始字段，仅补齐周期模型兼容字段 */
export function normalizeMembershipPlan(raw: MembershipPlan): MembershipPlan {
	const lifetime = boolOf(raw.is_lifetime)
	const value = numberOrNull(raw.duration_value)
	const unit = normalizeDurationUnit(raw.duration_unit)
	const plan: MembershipPlan = {
		...raw,
		is_lifetime: lifetime
	}
	if (lifetime) {
		plan.duration_value = 0
		plan.duration_unit = 'day'
	} else if (unit !== '' && value !== null && value > 0) {
		plan.duration_value = value
		plan.duration_unit = unit
	}
	// 仅返回旧字段 duration_days 时保留缺省，由 resolveMembershipPeriod 按天回退展示（不伪造月/年）
	return plan
}

/** 周期标签与明细：月/年/终身优先；缺 duration_value/unit 时回退 duration_days */
export function resolveMembershipPeriod(plan: MembershipPlan): MembershipPeriodView {
	if (isLifetimePlan(plan)) {
		return { key: 'lifetime', tag: '终身', short: '终身', detail: '长期有效' }
	}
	const unit = normalizeDurationUnit(plan.duration_unit)
	const rawValue = numberOrNull(plan.duration_value)
	const days = numberOrNull(plan.duration_days)
	if (rawValue !== null && rawValue > 0 && (unit === 'day' || unit === 'week' || unit === 'month' || unit === 'year')) {
		if (unit === 'month') {
			return {
				key: 'month',
				tag: rawValue === 1 ? '月付' : rawValue + ' 个月',
				short: '月',
				detail: rawValue === 1 ? '1 个月' : rawValue + ' 个月'
			}
		}
		if (unit === 'year') {
			return {
				key: 'year',
				tag: rawValue === 1 ? '年付' : rawValue + ' 年',
				short: '年',
				detail: rawValue === 1 ? '1 年' : rawValue + ' 年'
			}
		}
		if (unit === 'week') {
			return {
				key: 'week',
				tag: rawValue === 1 ? '周付' : rawValue + ' 周',
				short: '周',
				detail: rawValue + ' 周'
			}
		}
		return {
			key: 'day',
			tag: rawValue === 1 ? '日卡' : rawValue + ' 天',
			short: '天',
			detail: rawValue + ' 天'
		}
	}
	if (days !== null && days > 0) {
		if (days === 30) return { key: 'month', tag: '月付', short: '月', detail: '1 个月' }
		if (days === 365) return { key: 'year', tag: '年付', short: '年', detail: '1 年' }
		return { key: 'day', tag: days + ' 天', short: '天', detail: days + ' 天' }
	}
	return { key: 'other', tag: '套餐', short: '期', detail: '' }
}

/** 计划展示排序：月付 -> 年付 -> 终身 -> 其他（同组保持后端顺序） */
export function sortMembershipPlans(plans: MembershipPlan[]): MembershipPlan[] {
	const rank = (plan: MembershipPlan): number => {
		const period = resolveMembershipPeriod(plan)
		if (period.key === 'month') return 1
		if (period.key === 'year') return 2
		if (period.key === 'lifetime') return 3
		return 4
	}
	return plans.slice().sort((a, b) => rank(a) - rank(b))
}

function validDiscountPercent(raw: unknown): number | null {
	const value = numberOrNull(raw)
	if (value === null) return null
	const rounded = Math.round(value)
	if (rounded < 1 || rounded > 100) return null
	return rounded
}

/** 会员单篇折扣百分比：优先列表级字段，其次计划字段、会员摘要字段，缺失按业务固定 8 折 */
export function resolveMemberDiscountPercent(
	plans: MembershipPlan[],
	listData?: MembershipPlanListData | null,
	membership?: MembershipSummary | null
): number {
	const fromList = listData ? validDiscountPercent(listData.member_discount_percent) : null
	if (fromList !== null) return fromList
	for (let i = 0; i < plans.length; i++) {
		const fromPlan = validDiscountPercent(plans[i].member_discount_percent)
		if (fromPlan !== null) return fromPlan
	}
	const fromMember = membership ? validDiscountPercent(membership.member_discount_percent) : null
	if (fromMember !== null) return fromMember
	return DEFAULT_MEMBER_DISCOUNT_PERCENT
}

/** 80 -> "会员购单篇 8 折"；85 -> "会员购单篇 8.5 折"；100 折（无折扣）返回空串 */
export function memberDiscountLabel(percent: number): string {
	if (percent >= 100) return ''
	const whole = Math.floor(percent / 10)
	const tail = percent % 10
	const text = tail === 0 ? String(whole) : String(whole) + '.' + String(tail)
	return '会员购单篇 ' + text + ' 折'
}

function firstNumber(values: Array<number | null | undefined>): number | null {
	for (let i = 0; i < values.length; i++) {
		const raw = values[i]
		if (raw === null || raw === undefined) continue
		const value = Number(raw)
		if (!isNaN(value)) return value
	}
	return null
}

function firstText(values: Array<string | null | undefined>): string {
	for (let i = 0; i < values.length; i++) {
		const raw = values[i]
		if (raw === null || raw === undefined) continue
		const text = String(raw).trim()
		if (text !== '') return text
	}
	return ''
}

/** 免费额度：仅当接口明确返回 monthly_free_quota > 0 时展示；缺失/0 返回 null（不伪造） */
export function resolveFreeQuota(
	membership?: MembershipSummary | null,
	listData?: MembershipPlanListData | null
): FreeQuotaView | null {
	const total = firstNumber([
		membership ? membership.monthly_free_quota : null,
		listData ? listData.monthly_free_quota : null
	])
	if (total === null || total <= 0) return null
	const used = firstNumber([
		membership ? membership.free_quota_used : null,
		listData ? listData.free_quota_used : null
	])
	const remaining = firstNumber([
		membership ? membership.free_quota_remaining : null,
		listData ? listData.free_quota_remaining : null
	])
	const resetRaw = firstText([
		membership ? membership.free_quota_reset_at : null,
		listData ? listData.free_quota_reset_at : null
	])
	return {
		monthly_free_quota: Math.round(total),
		free_quota_used: used === null ? null : Math.round(used),
		free_quota_remaining: remaining === null ? null : Math.round(remaining),
		free_quota_reset_at: resetRaw !== '' ? formatDateOnly(resetRaw) : ''
	}
}
