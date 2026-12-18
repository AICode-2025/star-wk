/** 浏览上报域（ViewLog 控制器）：route.php:28 公开 */
import { post } from '../common/request'

/** 浏览记录 +1（公开）：素材浏览传 sucai_id；页面级埋点传 view_page（ViewLog.php:18 两种都收） */
export function addViewLog(params: { sucai_id?: number; view_page?: string }): Promise<unknown> {
	return post<unknown>('ViewLog/add', { data: params as unknown as Record<string, unknown>, toastError: false })
}
