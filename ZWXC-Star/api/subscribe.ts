/** 关注关系域（Subscribe 控制器）：route.php:65-66 需登录。
 *  注意与小程序订阅消息（SubscribeMsg）区分，两者不是同一控制器。 */
import { post } from '../common/request'

export function findSubscribeList(params: { page?: number; limit?: number } = {}): Promise<{ data?: Array<{ user_id: number; nickname?: string; headimg?: string }>; total?: number }> {
	return post<{ data?: Array<{ user_id: number; nickname?: string; headimg?: string }>; total?: number }>('Subscribe/findList', {
		data: params as unknown as Record<string, unknown>,
		needAuth: true
	})
}

/** 关注（Subscribe.php）：参数名 subscribe_user_id */
export function subscribeUser(subscribeUserId: number): Promise<unknown> {
	return post<unknown>('Subscribe/subscribe', { data: { subscribe_user_id: subscribeUserId }, needAuth: true })
}

export function cancelSubscribe(subscribeUserId: number): Promise<unknown> {
	return post<unknown>('Subscribe/cancel', { data: { subscribe_user_id: subscribeUserId }, needAuth: true })
}

/** 是否已关注（需登录）：后端 `ok($is ? 1 : 0)` 直接返回标量 1/0（Subscribe.php:91） */
export function isSubscribe(subscribeUserId: number): Promise<number> {
	return post<number>('Subscribe/isSubscribe', {
		data: { subscribe_user_id: subscribeUserId },
		needAuth: true
	})
}

/** 我关注的用户 ID 列表（Subscribe.php:76-82）：后端返回逗号字符串，空为 ''，需自行 split */
export function getSubscribeIds(): Promise<string> {
	return post<string>('Subscribe/getSubscribeIds', { needAuth: true })
}
