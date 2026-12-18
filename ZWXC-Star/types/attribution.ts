/** 流量来源归因类型（openapi.yaml） */
export type AttributionChannel = 'pc' | 'h5' | 'mp' | 'app' | 'web'

export type AttributionSourceType = 'utm' | 'referrer' | 'scene' | 'direct'

export type AttributionReferrer = 'baidu' | 'bing' | 'doubao' | 'deepseek' | 'qwen' | 'wechat' | 'other' | 'direct'

/** POST /attribution/visits 请求体（公开匿名上报） */
export interface AttributionVisitReportRequest {
	visit_id: string
	channel: AttributionChannel
	utm_source?: string
	utm_medium?: string
	utm_campaign?: string
	referrer_host?: string
	scene?: string
	carried_visit_id?: string
}

/** POST /attribution/visits data */
export interface AttributionVisitReportData {
	visit_id: string
	channel: AttributionChannel
	source_type: AttributionSourceType
	source: string
	utm_source: string
	utm_medium: string
	utm_campaign: string
	referrer_source: AttributionReferrer
	first_seen_at: string
	last_seen_at: string
}

/** POST /attribution/bind 请求体（需登录） */
export interface AttributionBindRequest {
	visit_id: string
	carried_visit_id?: string
}

export interface AttributionTouchSnapshot {
	touch_type: 'first' | 'last'
	visit_id: string
	channel: AttributionChannel
	source_type: AttributionSourceType
	source: string
	utm_source: string
	utm_medium: string
	utm_campaign: string
	referrer_source: AttributionReferrer
	occurred_at: string
}

/** POST /attribution/bind data */
export interface AttributionBindData {
	user_id: number
	first_touch: AttributionTouchSnapshot
	last_touch: AttributionTouchSnapshot
	bound_at: string
}
