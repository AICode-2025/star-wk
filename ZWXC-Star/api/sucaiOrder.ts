/** 素材订单域（SucaiOrder 控制器）：旧支付发起接口，订单读取链路已迁至 api/orders.ts（/orders） */
import { post } from '../common/request'
import type { PayOrderData } from '../types/models'

/** 下单（SucaiOrder.php wechatPay）：参数名 sucai_id
 *  返回顶层摊平支付参数（见 业务开发蓝图-接口契约清单.md:77），无 pay_params 包裹层 */
export function createSucaiOrder(sucaiId: number): Promise<PayOrderData> {
	return post<PayOrderData>('SucaiOrder/wechatPay', {
		data: { sucai_id: sucaiId },
		needAuth: true
	})
}

export function getSucaiStatus(sucaiId: number): Promise<{ pay_status?: number; is_unlock?: number; access_type?: string; tips?: string }> {
	return post<{ pay_status?: number; is_unlock?: number; access_type?: string; tips?: string }>('SucaiOrder/getSucaiStatus', { data: { sucai_id: sucaiId }, needAuth: true })
}

/** 创作者订单数（SucaiOrder.php:116-137）：后端 `ok($count)` 直接返回标量，不返回金额 */
export function getAuthorOrderCount(params: { user_id?: number } = {}): Promise<number> {
	return post<number>('SucaiOrder/getAuthorOrderCount', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 模拟素材订单支付成功（SucaiOrder.php mockPay）：需后端 `my.pay_mock=true`，
 *  否则抛「模拟支付未开启」。已支付时 msg 为「订单已支付」。 */
export function mockPaySucaiOrder(orderNo: string): Promise<{ order_no?: string; is_unlock?: number }> {
	return post<{ order_no?: string; is_unlock?: number }>('SucaiOrder/mockPay', {
		data: { order_no: orderNo },
		needAuth: true
	})
}
