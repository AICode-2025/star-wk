/** 素材分类域（SucaiCat 控制器）：route.php:16 公开 */
import { post } from '../common/request'

/** SucaiCat（SucaiCat.php:35 findList / :61 getCatTree）：字段经 mapCat 映射为 sucai_cat_name / sucai_cat_icon */
export interface SucaiCatItem {
	sucai_cat_id: number
	sucai_cat_name: string
	sucai_cat_icon?: string
	pid?: number
	sort?: number
	child?: SucaiCatItem[]
	children?: SucaiCatItem[]
}

export interface CatListParams {
	pid?: number
	limit?: number
	sucai_cat_status?: number
}

/** 分类详情（SucaiCat.php:17-32）：返回**扁平**分类行 + 自引用 `cat` 字段，非 {data:...} */
export function findCat(sucaiCatId: number): Promise<SucaiCatItem & { cat?: SucaiCatItem }> {
	return post<SucaiCatItem & { cat?: SucaiCatItem }>('SucaiCat/find', { data: { sucai_cat_id: sucaiCatId } })
}

export function findCatList(params: CatListParams = {}): Promise<{ data?: SucaiCatItem[]; total?: number }> {
	return post<{ data?: SucaiCatItem[]; total?: number }>('SucaiCat/findList', { data: params as unknown as Record<string, unknown> })
}

export function getCatTree(): Promise<{ data?: SucaiCatItem[] }> {
	return post<{ data?: SucaiCatItem[] }>('SucaiCat/getCatTree')
}
