/** 积分兑换域（ScoreOrder 控制器）：route.php:70 需登录 */
import { post } from '../common/request'

/** 积分兑换素材（ScoreOrder.php:16 createScoreOrder）：参数 sucai_id；msg「兑换成功」「已兑换」「已解锁」 */
export function createScoreOrder(sucaiId: number): Promise<unknown> {
	return post<unknown>('ScoreOrder/createScoreOrder', { data: { sucai_id: sucaiId }, needAuth: true })
}

/** 查询是否已积分解锁（ScoreOrder.php:61 findByUser）：code===200 表示已兑换 */
export function findScoreOrderByUser(sucaiId: number): Promise<{ code?: number; is_exchange?: number; order?: Record<string, unknown> }> {
	return post<{ code?: number; is_exchange?: number; order?: Record<string, unknown> }>('ScoreOrder/findByUser', {
		data: { sucai_id: sucaiId },
		needAuth: true
	})
}
