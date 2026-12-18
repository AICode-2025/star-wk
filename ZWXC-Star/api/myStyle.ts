/** 主题样式域（MyStyle 控制器）：route.php:31 公开 */
import { post } from '../common/request'

/** MyStyle/findDefault（MyStyle.php:14）：my_style_content 是 JSON 字符串 */
export interface MyStyleRow {
	my_style_id?: number
	name?: string
	my_style_content?: string
	content?: string
	is_current_style?: number
}

export function findMyStyle(): Promise<MyStyleRow> {
	return post<MyStyleRow>('MyStyle/findDefault')
}
