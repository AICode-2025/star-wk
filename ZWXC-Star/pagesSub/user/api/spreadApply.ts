/** 推广员申请域（SpreadApply 控制器）：route.php:74 需登录 */
import { post } from '../../../common/request'
import type { ApplyRow } from '../../../types/models'

/** 推广员申请（SpreadApply.php）：realname / mobilephone / wechat */
export function applySpread(params: { realname: string; mobilephone: string; wechat: string }): Promise<unknown> {
	return post<unknown>('SpreadApply/apply', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 我的推广申请（SpreadApply.php:52）：后端返回申请行本身，未申请返回 null（不套 data） */
export function findSpreadApply(): Promise<ApplyRow | null> {
	return post<ApplyRow | null>('SpreadApply/findByUserId', { needAuth: true })
}
