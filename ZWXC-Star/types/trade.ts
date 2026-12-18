/** 会员计划/订单/支付类型（逐项按 openapi.yaml 手写） */
import type { PurchaseGuidance } from './auth'

export type MembershipDurationUnit = 'day' | 'week' | 'month' | 'year'

/** GET /membership-plans 列表项（vip_plan 公开字段；金额整数分 price_cents） */
export interface MembershipPlan {
	plan_id: number
	name: string
	level?: string
	price_cents: number
	duration_days: number
	/** 周期模型：月/年/终身等；后端未合并时可选缺省，缺省回退 duration_days 展示 */
	duration_value?: number | null
	duration_unit?: MembershipDurationUnit | string | null
	is_lifetime?: boolean | number | null
	/** 会员单篇折扣（百分比，80 = 8 折）；可选，契约基线字段 */
	member_discount_percent?: number | null
	benefits?: string | null
}

export interface MembershipPlanListData {
	list: MembershipPlan[]
	total: number
	page: number
	page_size: number
	purchase: PurchaseGuidance
	/** 以下为契约基线可选字段，后端未合并时缺省即不展示 */
	member_discount_percent?: number | null
	monthly_free_quota?: number | null
	free_quota_used?: number | null
	free_quota_remaining?: number | null
	free_quota_reset_at?: string | null
}

export type OrderBizType = 'resource' | 'vip'

export type OrderStatus = 'created' | 'paid' | 'fulfilled' | 'closed' | 'refunding' | 'refunded'

export interface OrderCreateRequest {
	biz_type: OrderBizType
	biz_id: number
	/** 归因匿名访问标识（openapi.yaml 可选）；缺省由 api 层取本地 visit_id，没有则不带 */
	visit_id?: string
}

export interface PaymentBrief {
	provider: 'wechat' | 'alipay'
	status: 'pending' | 'success' | 'failed' | 'closed'
	paid_at?: string | null
}

/** 订单摘要（金额整数分 amount_cents） */
export interface Order {
	order_id: number
	order_no: string
	biz_type: OrderBizType
	biz_id: number
	biz_title?: string | null
	amount_cents: number
	status: OrderStatus
	created_at: string
	updated_at: string
	paid_at?: string | null
	expires_at?: string | null
}

export interface OrderDetail extends Order {
	payment?: PaymentBrief | null
	entitlement_granted: boolean
	entitlement_expire_at?: string | null
}

export interface OrderPage {
	list: Order[]
	total: number
	page: number
	page_size: number
}

export interface OrderStatusData {
	order_id: number
	order_no: string
	status: OrderStatus
	paid_at?: string | null
	entitlement_granted: boolean
	updated_at: string
}

/** POST /payments/jsapi/prepay data（jsapi_params 字段名与 wx.requestPayment 一致） */
export interface JsapiPayParams {
	appId: string
	timeStamp: string
	nonceStr: string
	package: string
	signType: 'RSA'
	paySign: string
}

export interface JsapiPrepayData {
	order_id: number
	order_no: string
	provider: 'wechat'
	scene: 'mp_weixin_jsapi'
	prepay_id: string
	jsapi_params: JsapiPayParams
	expires_at: string
}
