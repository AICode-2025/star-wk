/** 下单支付闭环：POST /orders（幂等）→ POST /payments/jsapi/prepay →
 *  platform/pay.ts 调起微信支付 → GET /orders/{id}/status 轮询。
 */
import { createOrder, getOrderStatus } from '../api/orders'
import { jsapiPrepay } from '../api/payment'
import { requestWechatPayment } from '../platform/pay'
import { ApiError } from './request'
import type { OrderBizType, OrderDetail } from '../types/trade'

const POLL_INTERVAL_MS = 1500
const POLL_MAX_ATTEMPTS = 20

export type OrderPollResult = 'success' | 'closed' | 'timeout'

/** 轮询订单状态：fulfilled 或 entitlement_granted 为成功；closed/refunded/refunding 结束 */
export function pollOrderStatus(orderId: number): Promise<OrderPollResult> {
	return new Promise<OrderPollResult>((resolve, reject) => {
		let attempts = 0
		const tick = (): void => {
			attempts += 1
			getOrderStatus(orderId, { toastError: false }).then((status) => {
				if (status.status === 'fulfilled' || status.entitlement_granted) {
					resolve('success')
					return
				}
				if (status.status === 'closed' || status.status === 'refunded' || status.status === 'refunding') {
					resolve('closed')
					return
				}
				if (attempts >= POLL_MAX_ATTEMPTS) {
					resolve('timeout')
					return
				}
				setTimeout(tick, POLL_INTERVAL_MS)
			}).catch((err: unknown) => {
				if (err instanceof ApiError && err.httpStatus > 0) {
					reject(err)
					return
				}
				if (attempts >= POLL_MAX_ATTEMPTS) {
					resolve('timeout')
					return
				}
				setTimeout(tick, POLL_INTERVAL_MS)
			})
		}
		tick()
	})
}

export interface PurchaseFlowResult {
	paid: boolean
	cancelled: boolean
	message: string
	order: OrderDetail
}

/** 创建订单并调起小程序 JSAPI 支付；API 错误原样抛出由调用方按错误码提示 */
export function purchaseOrder(bizType: OrderBizType, bizId: number): Promise<PurchaseFlowResult> {
	return createOrder({ biz_type: bizType, biz_id: bizId }).then((order) => {
		return jsapiPrepay(order.order_id).then((prepay) => {
			return requestWechatPayment(prepay.jsapi_params).then((payRes) => {
				if (!payRes.success) {
					return {
						paid: false,
						cancelled: payRes.cancelled,
						message: payRes.message !== '' ? payRes.message : (payRes.cancelled ? '已取消支付' : '支付失败'),
						order: order
					}
				}
				return pollOrderStatus(order.order_id).then((result) => {
					if (result === 'success') {
						return { paid: true, cancelled: false, message: '', order: order }
					}
					if (result === 'closed') {
						return { paid: false, cancelled: false, message: '订单已关闭，未完成支付', order: order }
					}
					return { paid: false, cancelled: false, message: '支付结果确认中，请稍后在订单中查看', order: order }
				})
			})
		})
	})
}
