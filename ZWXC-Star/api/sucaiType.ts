/** 素材类型域（SucaiType 控制器）：route.php:24 公开
 *  后端返回外层再包一层 data（SucaiType.php:29-32 / :51），即列表在 body.data.data。 */
import { post } from '../common/request'
import type { SucaiTypeItem } from '../types/models'

export function findSucaiTypeList(): Promise<{ data?: SucaiTypeItem[]; total?: number }> {
	return post<{ data?: SucaiTypeItem[]; total?: number }>('SucaiType/findList')
}

export function findSucaiType(sucaiTypeId: number): Promise<{ data?: SucaiTypeItem }> {
	return post<{ data?: SucaiTypeItem }>('SucaiType/find', { data: { sucai_type_id: sucaiTypeId } })
}
