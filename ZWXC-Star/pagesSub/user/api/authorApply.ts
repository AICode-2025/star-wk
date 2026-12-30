/** 创作者申请域（AuthorApply 控制器）：route.php:75 需登录 */
import { post } from '../../../common/request'
import type { ApplyRow } from '../../../types/models'

/** 创作者申请（AuthorApply.php）：realname / mobilephone / wechat */
export function applyAuthor(params: { realname: string; mobilephone: string; wechat: string }): Promise<unknown> {
	return post<unknown>('AuthorApply/apply', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 我的创作者申请（AuthorApply.php:52）：同 SpreadApply，返回申请行本身或 null */
export function findAuthorApply(): Promise<ApplyRow | null> {
	return post<ApplyRow | null>('AuthorApply/findByUserId', { needAuth: true })
}
