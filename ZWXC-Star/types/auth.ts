/** 登录/账号/购买入口指引类型（逐项按 openapi.yaml 手写） */

export type ClientOs = 'ios' | 'android' | 'other'

/** 可用支付方式：小程序 JSAPI / H5 微信（公众号 JSAPI/MWEB）/ 支付宝 WAP */
export type PayChannel = 'wechat_jsapi' | 'wechat_h5' | 'alipay_wap'

export type PurchaseChannel = PayChannel | null

export type PurchaseHiddenReason =
	| 'ios_mp_weixin'
	| 'platform_not_supported_in_stage1b'
	| 'platform_not_supported_in_stage2'
	| null

/** PurchaseGuidance：购买入口可见性与支付方式（页面只消费该结构，不自行写端判断） */
export interface PurchaseGuidance {
	purchase_entry_visible: boolean
	purchase_channel: PurchaseChannel
	purchase_channels?: PayChannel[]
	purchase_hidden_reason: PurchaseHiddenReason
}

export interface UserProfile {
	user_id: number
	nickname: string
	avatar: string
	status: 'active' | 'disabled'
	created_at: string
}

export interface MembershipSummary {
	is_member: boolean
	plan_id?: number | null
	plan_name?: string | null
	expire_at?: string | null
	/** 以下为契约基线可选字段（后端未合并时可能缺省；缺省不伪造，有数据才展示） */
	member_discount_percent?: number | null
	monthly_free_quota?: number | null
	free_quota_used?: number | null
	free_quota_remaining?: number | null
	free_quota_reset_at?: string | null
}

/** POST /auth/wechat-login data（WechatLoginData） */
export interface WechatLoginData {
	token: string
	expires_at: string
	expires_in: number
	user: UserProfile
	is_new_user: boolean
	purchase: PurchaseGuidance
}

/** GET /auth/h5/authorize data（H5OauthAuthorizeData，openapi.yaml） */
export interface H5OauthAuthorizeData {
	authorize_url: string
	state: string
	scope: 'snsapi_userinfo'
	expires_at: string
	expires_in: number
}

/** GET /auth/me data（MeData） */
export interface MeData {
	user: UserProfile
	membership: MembershipSummary
	purchase: PurchaseGuidance
}
