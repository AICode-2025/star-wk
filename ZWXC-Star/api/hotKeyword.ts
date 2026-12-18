/** 热搜词域（HotKeyword 控制器）：route.php:30 公开 */
import { post } from '../common/request'

/** HotKeyword/getTopHotKeyword（HotKeyword.php:13）：ajaxReturn 包成 {data: 行数组}，
 *  关键词字段是 `hot_keyword_name`（不是 keyword / name）。 */
export interface HotKeywordItem {
	hot_keyword_id?: number
	hot_keyword_name?: string
	hot_keyword_count?: number
}

export function getTopHotKeyword(): Promise<{ data?: HotKeywordItem[] }> {
	return post<{ data?: HotKeywordItem[] }>('HotKeyword/getTopHotKeyword')
}

/** 上报热搜词（HotKeyword.php:28）：后端取参名是 `keyword` */
export function updateHotKeyword(keyword: string): Promise<unknown> {
	return post<unknown>('HotKeyword/updateHotKeyword', { data: { keyword }, toastError: false })
}
