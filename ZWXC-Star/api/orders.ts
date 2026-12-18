/** 订单接口（openapi.yaml）：创建/列表/详情/状态轮询，仅本人数据 */
import { get, postApi, type GetOptions, type QueryValue } from '../common/request'
import { getStoredVisitId, isValidVisitId } from '../platform/attribution'
import type {
	OrderBizType,
	OrderCreateRequest,
	OrderDetail,
	OrderPage,
	OrderStatus,
	OrderStatusData
} from '../types/trade'

export interface MyOrdersParams {
	page?: number
	page_size?: number
	status?: OrderStatus
	biz_type?: OrderBizType
}

/** 生成 8-64 字符幂等键（服务端按用户+路由+key 保存 24h） */
export function createIdempotencyKey(): string {
	const rand = Math.random().toString(36).slice(2, 10)
	const rand2 = Math.random().toString(36).slice(2, 10)
	return 'p1b-' + Date.now().toString(36) + '-' + rand + rand2
}

/** POST /orders：显式 biz_type 分派（resource/vip）；携带 Idempotency-Key 与归因 visit_id（有则带、无则不带） */
export function createOrder(payload: OrderCreateRequest, idempotencyKey?: string): Promise<OrderDetail> {
	const key: string = idempotencyKey !== undefined && idempotencyKey.trim().length >= 8
		? idempotencyKey.trim()
		: createIdempotencyKey()
	const body: Record<string, unknown> = { biz_type: payload.biz_type, biz_id: payload.biz_id }
	const explicitVisitId = payload.visit_id !== undefined ? payload.visit_id.trim() : ''
	const visitId = isValidVisitId(explicitVisitId) ? explicitVisitId : getStoredVisitId()
	if (visitId !== '') body.visit_id = visitId
	return postApi<OrderDetail>('orders', {
		body,
		headers: { 'Idempotency-Key': key },
		toastError: false
	})
}

/** GET /orders：我的订单分页 */
export function listMyOrders(params: MyOrdersParams = {}, options?: GetOptions): Promise<OrderPage> {
	const query: Record<string, QueryValue> = {}
	if (params.page !== undefined) query.page = params.page
	if (params.page_size !== undefined) query.page_size = params.page_size
	if (params.status !== undefined) query.status = params.status
	if (params.biz_type !== undefined) query.biz_type = params.biz_type
	return get<OrderPage>('orders', query, options)
}

/** GET /orders/{order_id}：本人订单详情（非本人 404/40401） */
export function getOrder(orderId: number, options?: GetOptions): Promise<OrderDetail> {
	return get<OrderDetail>('orders/' + encodeURIComponent(String(orderId)), undefined, options)
}

/** GET /orders/{order_id}/status：轻量状态轮询 */
export function getOrderStatus(orderId: number, options?: GetOptions): Promise<OrderStatusData> {
	return get<OrderStatusData>(
		'orders/' + encodeURIComponent(String(orderId)) + '/status',
		undefined,
		options
	)
}
