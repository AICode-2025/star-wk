/** 专题订单域（TopicOrder 控制器）：route.php:55-56 需登录 */
import { post } from '../common/request'
import type { PayOrderData } from '../types/models'

/** 专题订单详情（TopicOrder.php:147-162）：返回扁平订单行 + 自引用 `order`；无订单返回 data:null */
export interface TopicOrderRow {
	topic_order_id?: number
	topic_order_no?: string
	user_id?: number
	sucai_topic_id?: number
	price?: string | number
	pay_status?: number
	pay_type?: string
	create_time?: number
	pay_time?: number
	order?: TopicOrderRow | null
}

export function findTopicOrder(sucaiTopicId: number): Promise<TopicOrderRow | null> {
	return post<TopicOrderRow | null>('TopicOrder/find', {
		data: { sucai_topic_id: sucaiTopicId },
		needAuth: true
	})
}

/** 专题解锁状态（TopicOrder.php getTopicOrderStatus）：未解锁后端返回 data:null */
export function getTopicOrderStatus(sucaiTopicId: number): Promise<Record<string, unknown> | null> {
	return post<Record<string, unknown> | null>('TopicOrder/getTopicOrderStatus', {
		data: { sucai_topic_id: sucaiTopicId },
		needAuth: true
	})
}

/** 专题微信下单（TopicOrder.php wechatPay）：参数 sucai_topic_id */
export function wechatPayTopic(sucaiTopicId: number): Promise<PayOrderData> {
	return post<PayOrderData>('TopicOrder/wechatPay', {
		data: { sucai_topic_id: sucaiTopicId },
		needAuth: true
	})
}

/** 专题积分兑换（TopicOrder.php createTopicScoreOrder）：参数 sucai_topic_id */
export function createTopicScoreOrder(sucaiTopicId: number): Promise<unknown> {
	return post<unknown>('TopicOrder/createTopicScoreOrder', {
		data: { sucai_topic_id: sucaiTopicId },
		needAuth: true
	})
}

/** 模拟专题订单支付成功（TopicOrder.php mockPay）：同样受 `my.pay_mock` 控制。 */
export function mockPayTopicOrder(orderNo: string): Promise<{ order_no?: string; is_unlock?: number }> {
	return post<{ order_no?: string; is_unlock?: number }>('TopicOrder/mockPay', {
		data: { order_no: orderNo },
		needAuth: true
	})
}
