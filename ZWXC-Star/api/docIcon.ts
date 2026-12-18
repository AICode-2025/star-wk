/** 文档类型图标域（DocIcon 控制器）：route.php:31 公开 */
import { post } from '../common/request'

/** DocIcon/findList：文档类型图标 */
export interface DocIconItem {
	doc_icon_id: number
	doc_icon_name?: string
	doc_icon?: string
	ext?: string
}

export function findDocIconList(): Promise<{ data?: DocIconItem[] }> {
	return post<{ data?: DocIconItem[] }>('DocIcon/findList')
}
