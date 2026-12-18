/** 收藏域（UserFav 控制器）：route.php:64 需登录 */
import { post } from '../common/request'
import type { SucaiItem } from '../types/models'

export function findFavList(params: { page?: number; limit?: number } = {}): Promise<{ data?: SucaiItem[]; total?: number }> {
	return post<{ data?: SucaiItem[]; total?: number }>('UserFav/findList', {
		data: params as unknown as Record<string, unknown>,
		needAuth: true
	})
}

export function addFav(sucaiId: number): Promise<unknown> {
	return post<unknown>('UserFav/addFav', { data: { sucai_id: sucaiId }, needAuth: true })
}

export function deleteFav(sucaiId: number): Promise<unknown> {
	return post<unknown>('UserFav/deleteFav', { data: { sucai_id: sucaiId }, needAuth: true })
}

/** 是否已收藏（需登录）：后端 `ok($is ? 1 : 0)` 直接返回标量 1/0（UserFav.php:98），不套对象 */
export function findFav(sucaiId: number): Promise<number> {
	return post<number>('UserFav/find', { data: { sucai_id: sucaiId }, needAuth: true })
}
