/** 邀请助力域（InviteRecord 控制器）：route.php:79 需登录 */
import { post } from '../common/request'

/** 今日已助力别人次数（InviteRecord.php getUserDayHelpCount）：后端返回标量数字 */
export function getUserDayHelpCount(): Promise<number> {
	return post<number>('InviteRecord/getUserDayHelpCount', { needAuth: true })
}

/** 邀请好友助力（InviteRecord.php createInviteRecord）：user_id 是被助力者 */
export function createInviteRecord(params: { user_id: number; sucai_id: number }): Promise<unknown> {
	return post<unknown>('InviteRecord/createInviteRecord', { data: params as unknown as Record<string, unknown>, needAuth: true })
}
