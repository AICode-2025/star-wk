/** 会员订单域（VipOrder 控制器）：route.php:60 需登录 */
import { post } from '../common/request'
import type { PayOrderData } from '../types/models'

/** 会员下单（VipOrder.php:18）：只创建待支付订单，返回订单号 / 价格 / 套餐名；
 *  支付参数由后续 wechatPayVip(vip_order_no) 下发，故不是 PayOrderData。 */
export interface VipOrderCreated {
	vip_order_no: string
	price?: number
	vip_name?: string
	is_paid?: number
}

export function createVipOrder(vipId: number): Promise<VipOrderCreated> {
	return post<VipOrderCreated>('VipOrder/createVipOrder', {
		data: { vip_id: vipId },
		needAuth: true
	})
}

export function payVipOrder(vipOrderNo: string): Promise<PayOrderData> {
	return post<PayOrderData>('VipOrder/wechatPayVip', {
		data: { vip_order_no: vipOrderNo },
		needAuth: true
	})
}

/** 模拟会员订单支付成功（VipOrder.php mockPayVip）：需后端 `my.pay_mock=true`。 */
export function mockPayVipOrder(vipOrderNo: string): Promise<{ is_paid?: number }> {
	return post<{ is_paid?: number }>('VipOrder/mockPayVip', {
		data: { vip_order_no: vipOrderNo },
		needAuth: true
	})
}
