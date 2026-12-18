/** 微信支付 JSAPI 预支付接口（openapi.yaml）
 *  契约路径：POST /payments/jsapi/prepay（请求体 { order_id }）；返回 jsapi_params 由 platform/pay.ts 透传。
 */
import { postApi } from '../common/request'
import { createIdempotencyKey } from './orders'
import type { JsapiPrepayData } from '../types/trade'

export function jsapiPrepay(orderId: number, idempotencyKey?: string): Promise<JsapiPrepayData> {
	const key: string = idempotencyKey !== undefined && idempotencyKey.trim().length >= 8
		? idempotencyKey.trim()
		: createIdempotencyKey()
	return postApi<JsapiPrepayData>('payments/jsapi/prepay', {
		body: { order_id: orderId },
		headers: { 'Idempotency-Key': key },
		toastError: false
	})
}
