/** 支付适配：仅微信；各端支付方式统一在 pay() 内按编译期分支收敛
 *  契约：后端下单接口返回**顶层摊平**的支付参数（业务开发蓝图-接口契约清单.md:77），
 *  没有 pay_params 包裹层。页面拿到下单返回后用 toPayParams() 转换，再调 pay()。
 */
import type { PayOrderData, PayParams, PayResult } from '../types/models'
import { mockPaySucaiOrder } from '../api/sucaiOrder'
import { mockPayVipOrder } from '../api/vipOrder'
import { mockPayTopicOrder } from '../api/topicOrder'
import { clientPlatform, clientOs } from './env'
import type { PayChannel, PurchaseGuidance } from '../types/auth'
import type { JsapiPayParams } from '../types/trade'

/** 下单接口原始返回 → 支付参数（把后端摊平字段搬进 PayParams，字段缺失即视为参数不全）
 *  mockKind：后端 `my.pay_mock=true` 时返回的参数带 mock=true 且签名是占位值，
 *  真机 requestPayment 必然失败，必须改走对应订单的模拟支付接口。 */
export function toPayParams(orderNo: string, data: PayOrderData | null | undefined, mockKind?: string): PayParams {
	const d = (data || {}) as PayOrderData
	const params: PayParams = {
		orderNo: orderNo !== '' ? orderNo : String(d.order_no || d.vip_order_no || '')
	}
	if (d.timeStamp !== undefined) params.timeStamp = String(d.timeStamp)
	if (d.nonceStr !== undefined) params.nonceStr = String(d.nonceStr)
	if (d.package !== undefined) params.package = String(d.package)
	if (d.signType !== undefined) params.signType = String(d.signType)
	if (d.paySign !== undefined) params.paySign = String(d.paySign)
	if (d.appid !== undefined) params.appid = String(d.appid)
	if (d.partnerid !== undefined) params.partnerid = String(d.partnerid)
	if (d.prepayid !== undefined) params.prepayid = String(d.prepayid)
	if (d.noncestr !== undefined) params.noncestr = String(d.noncestr)
	if (d.timestamp !== undefined) params.timestamp = String(d.timestamp)
	if (d.sign !== undefined) params.sign = String(d.sign)
	if (d.orderInfo !== undefined) params.orderInfo = String(d.orderInfo)
	if (d.mweb_url !== undefined) params.mwebUrl = String(d.mweb_url)
	if (d.mock !== undefined) params.mock = d.mock === true
	if (mockKind !== undefined && mockKind !== '') params.mockKind = mockKind
	return params
}

/** 支付统一签名：各端实现收敛在此，页面只调 pay() */
export function pay(params: PayParams): Promise<PayResult> {
	// 开发期模拟支付：后端 pay_mock 开启时返回占位签名，走模拟支付接口而非 requestPayment
	if (params.mock === true) return mockPay(params)
	// #ifdef MP-WEIXIN
	return wxMiniPay(params)
	// #endif
	// #ifdef APP-ANDROID || APP-IOS
	return appPay(params)
	// #endif
	// #ifdef APP-HARMONY
	// 鸿蒙 App 支付 SDK 可用性待验证（待定）：先显式拒绝，不落入未知端分支
	return Promise.resolve({
		success: false,
		orderNo: params.orderNo,
		msg: '鸿蒙端暂不支持支付，请到 Android 微信小程序或 H5 完成购买'
	})
	// #endif
	// #ifdef H5
	return h5Pay(params)
	// #endif
	return Promise.resolve({
		success: false,
		orderNo: params.orderNo,
		msg: '当前平台不支持微信支付，请到微信小程序或 H5 完成购买'
	})
}

/** 模拟支付：按订单类型调后端 mockPay / mockPayVip / TopicOrder::mockPay，由后端真正置为已支付 */
function mockPay(params: PayParams): Promise<PayResult> {
	const kind = String(params.mockKind || '')
	const orderNo = params.orderNo
	let task: Promise<unknown> | null = null
	if (kind === 'sucai') task = mockPaySucaiOrder(orderNo)
	else if (kind === 'vip') task = mockPayVipOrder(orderNo)
	else if (kind === 'topic') task = mockPayTopicOrder(orderNo)
	if (task === null) {
		return Promise.resolve({
			success: false,
			orderNo: orderNo,
			msg: '模拟支付暂不支持该订单类型，请关闭 pay_mock'
		})
	}
	return task.then<PayResult>(() => {
		return { success: true, orderNo: orderNo, msg: '模拟支付成功' }
	}).catch<PayResult>((e: unknown) => {
		return { success: false, orderNo: orderNo, msg: errText(e) }
	})
}

function errText(e: unknown): string {
	const m = (e as Record<string, unknown> | null)?.['msg']
	return m === undefined ? '模拟支付失败' : String(m)
}

interface PayFailInfo {
	errMsg?: string
}

function payErrMsg(err: PayFailInfo): string {
	const msg = String((err && err.errMsg) || '')
	if (msg.indexOf('cancel') >= 0) return '取消支付'
	return '支付失败'
}

/** 小程序 JSAPI：orderInfo = {timeStamp, nonceStr, package, signType, paySign} */
function wxMiniPay(params: PayParams): Promise<PayResult> {
	let info = String(params.orderInfo || '')
	if (info === '') {
		if (!params.paySign || !params.package) {
			return Promise.resolve({ success: false, orderNo: params.orderNo, msg: '支付参数缺失' })
		}
		info = JSON.stringify({
			timeStamp: String(params.timeStamp || ''),
			nonceStr: String(params.nonceStr || ''),
			package: String(params.package || ''),
			signType: String(params.signType || 'MD5'),
			paySign: String(params.paySign || '')
		})
	}
	return requestPayment(params.orderNo, info)
}

/** App 支付（Android / iOS 共用）：orderInfo = {appid, partnerid, prepayid, package, noncestr, timestamp, sign} */
function appPay(params: PayParams): Promise<PayResult> {
	let info = String(params.orderInfo || '')
	if (info === '') {
		if (!params.appid || !params.prepayid || !params.sign) {
			return Promise.resolve({ success: false, orderNo: params.orderNo, msg: '支付参数缺失' })
		}
		info = JSON.stringify({
			appid: String(params.appid || ''),
			partnerid: String(params.partnerid || ''),
			prepayid: String(params.prepayid || ''),
			package: String(params.package || 'Sign=WXPay'),
			noncestr: String(params.noncestr || ''),
			timestamp: String(params.timestamp || ''),
			sign: String(params.sign || '')
		})
	}
	return requestPayment(params.orderNo, info)
}

/** H5 浏览器 MWEB：跳转微信收银台（复用 pages/webview/index，页面层不写平台代码） */
function h5Pay(params: PayParams): Promise<PayResult> {
	const url = String(params.mwebUrl || '')
	if (url === '') {
		return Promise.resolve({ success: false, orderNo: params.orderNo, msg: '支付参数缺失' })
	}
	uni.navigateTo({ url: '/pages/webview/index?url=' + encodeURIComponent(url) })
	return Promise.resolve({ success: true, orderNo: params.orderNo, msg: '已跳转微信支付' })
}

function requestPayment(orderNo: string, orderInfo: string): Promise<PayResult> {
	return new Promise<PayResult>((resolve) => {
		uni.requestPayment({
			provider: 'wxpay',
			orderInfo: orderInfo,
			success: () => {
				resolve({ success: true, orderNo: orderNo })
			},
			fail: (err: PayFailInfo) => {
				resolve({ success: false, orderNo: orderNo, msg: payErrMsg(err) })
			}
		} as unknown as UniApp.RequestPaymentOptions)
	})
}

/** 购买入口指引：优先使用服务端返回的 PurchaseGuidance；缺失时按 platform/env 兜底计算。
 *  规则（openapi.yaml）：
 *  - 微信小程序：iOS 隐藏购买入口；Android/未知仅微信支付（wechat_jsapi）；
 *  - H5：开放微信支付 + 支付宝（wechat_h5 / alipay_wap）；
 *  - App（含鸿蒙）：不支持购买（后续开放）。
 *  页面只调用 canPurchase / availablePurchaseChannels / purchaseHiddenText，不自行写端判断。
 */
export function resolvePurchaseGuidance(raw: PurchaseGuidance | null | undefined): PurchaseGuidance {
	if (raw !== null && raw !== undefined && typeof raw.purchase_entry_visible === 'boolean') {
		return raw
	}
	const platform = clientPlatform()
	if (platform === 'mp-weixin') {
		if (clientOs() === 'ios') {
			return {
				purchase_entry_visible: false,
				purchase_channel: null,
				purchase_channels: [],
				purchase_hidden_reason: 'ios_mp_weixin'
			}
		}
		return {
			purchase_entry_visible: true,
			purchase_channel: 'wechat_jsapi',
			purchase_channels: ['wechat_jsapi'],
			purchase_hidden_reason: null
		}
	}
	if (platform === 'h5') {
		return {
			purchase_entry_visible: true,
			purchase_channel: 'wechat_h5',
			purchase_channels: ['wechat_h5', 'alipay_wap'],
			purchase_hidden_reason: null
		}
	}
	return {
		purchase_entry_visible: false,
		purchase_channel: null,
		purchase_channels: [],
		purchase_hidden_reason: 'platform_not_supported_in_stage2'
	}
}

function isPayChannel(value: unknown): boolean {
	return value === 'wechat_jsapi' || value === 'wechat_h5' || value === 'alipay_wap'
}

/** 当前端可用支付方式列表：可见入口时返回 purchase_channels；旧响应仅含 purchase_channel 时兼容单渠道 */
export function availablePurchaseChannels(raw: PurchaseGuidance | null | undefined): PayChannel[] {
	const guidance = resolvePurchaseGuidance(raw)
	if (guidance.purchase_entry_visible !== true) return []
	const out: PayChannel[] = []
	const channels = guidance.purchase_channels
	if (Array.isArray(channels)) {
		for (let i = 0; i < channels.length; i++) {
			const channel = channels[i]
			if (isPayChannel(channel) && out.indexOf(channel) < 0) out.push(channel)
		}
	}
	if (out.length === 0 && guidance.purchase_channel !== null && isPayChannel(guidance.purchase_channel)) {
		out.push(guidance.purchase_channel)
	}
	return out
}

/** 是否展示购买/开通会员入口：PurchaseGuidance 可见且至少有一种可用支付方式 */
export function canPurchase(raw: PurchaseGuidance | null | undefined): boolean {
	return availablePurchaseChannels(raw).length > 0
}

/** 当前端是否可用微信小程序 JSAPI 支付（用于决定是否可走现有小程序下单支付闭环） */
export function canUseWechatJsapi(raw: PurchaseGuidance | null | undefined): boolean {
	return availablePurchaseChannels(raw).indexOf('wechat_jsapi') >= 0
}

/** 支付方式展示文案 */
export function purchaseChannelLabel(channel: PayChannel): string {
	if (channel === 'wechat_jsapi' || channel === 'wechat_h5') return '微信支付'
	if (channel === 'alipay_wap') return '支付宝'
	return ''
}

/** 购买入口隐藏时的提示文案（iOS 微信小程序 / App / 旧端） */
export function purchaseHiddenText(raw: PurchaseGuidance | null | undefined): string {
	const guidance = resolvePurchaseGuidance(raw)
	if (guidance.purchase_entry_visible) return ''
	if (guidance.purchase_hidden_reason === 'ios_mp_weixin') {
		return '受 iOS 平台规则限制，当前小程序暂不支持购买，请在 Android 微信小程序或网页端完成购买。'
	}
	if (guidance.purchase_hidden_reason === 'platform_not_supported_in_stage2') {
		return 'App 端购买入口后续开放，当前请在 Android 微信小程序或网页端完成购买。'
	}
	if (guidance.purchase_hidden_reason === 'platform_not_supported_in_stage1b') {
		return '当前端暂不支持购买与支付，请在 Android 微信小程序中完成购买。'
	}
	return '当前端暂不支持购买或支付。'
}

export interface WechatPayResult {
	success: boolean
	cancelled: boolean
	message: string
}

/** 小程序 JSAPI：jsapi_params（appId/timeStamp/nonceStr/package/signType/paySign）
 *  严格按微信 wx.requestPayment 键名透传，由服务端签名，客户端不伪造参数。
 */
export function requestWechatPayment(params: JsapiPayParams): Promise<WechatPayResult> {
	// #ifdef MP-WEIXIN
	return new Promise<WechatPayResult>((resolve) => {
		const options = {
			provider: 'wxpay',
			appId: params.appId,
			timeStamp: params.timeStamp,
			nonceStr: params.nonceStr,
			package: params.package,
			signType: params.signType,
			paySign: params.paySign,
			success: () => {
				resolve({ success: true, cancelled: false, message: '' })
			},
			fail: (err: { errMsg?: string }) => {
				const msg = String((err && err.errMsg) || '')
				if (msg.indexOf('cancel') >= 0) {
					resolve({ success: false, cancelled: true, message: '已取消支付' })
					return
				}
				resolve({ success: false, cancelled: false, message: '支付失败，请重试' })
			}
		}
		uni.requestPayment(options as unknown as UniApp.RequestPaymentOptions)
	})
	// #endif
	return Promise.resolve({
		success: false,
		cancelled: false,
		message: '当前端不支持微信支付，请在 Android 微信小程序中完成购买'
	})
}
