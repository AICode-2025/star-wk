/** C 端收藏接口（openapi.yaml）：
 *  GET /favorites、POST /favorites、DELETE /favorites、DELETE /favorites/{favorite_id}
 *  全部需 JWT，仅本人数据；重复收藏幂等返回 created=false。
 */
import { get, postApi, deleteApi, type GetOptions, type QueryValue } from '../common/request'
import type {
	ContentType,
	DeleteRecordData,
	FavoriteCreateData,
	FavoriteCreateRequest,
	FavoritePage
} from '../types/behavior'

export interface FavoriteListParams {
	page?: number
	page_size?: number
	content_type?: ContentType
}

export interface FavoriteWriteOptions {
	toastError?: boolean
	skipAuthRedirect?: boolean
}

function favoriteQuery(params: FavoriteListParams): Record<string, QueryValue> {
	const query: Record<string, QueryValue> = {}
	if (params.page !== undefined) query.page = params.page
	if (params.page_size !== undefined) query.page_size = params.page_size
	if (params.content_type !== undefined) query.content_type = params.content_type
	return query
}

/** GET /favorites：我的收藏列表（按 created_at 倒序） */
export function listFavorites(params: FavoriteListParams = {}, options?: GetOptions): Promise<FavoritePage> {
	return get<FavoritePage>('favorites', favoriteQuery(params), options)
}

/** POST /favorites：添加收藏（幂等；created=false 表示已收藏） */
export function addFavorite(payload: FavoriteCreateRequest, options: FavoriteWriteOptions = {}): Promise<FavoriteCreateData> {
	const body: Record<string, unknown> = {
		content_type: payload.content_type,
		content_id: payload.content_id
	}
	return postApi<FavoriteCreateData>('favorites', {
		body,
		toastError: options.toastError,
		skipAuthRedirect: options.skipAuthRedirect
	})
}

/** DELETE /favorites：清空我的收藏 */
export function clearFavorites(options: FavoriteWriteOptions = {}): Promise<DeleteRecordData> {
	return deleteApi<DeleteRecordData>('favorites', options)
}

/** DELETE /favorites/{favorite_id}：删除单条收藏 */
export function removeFavorite(favoriteId: number, options: FavoriteWriteOptions = {}): Promise<DeleteRecordData> {
	return deleteApi<DeleteRecordData>('favorites/' + encodeURIComponent(String(favoriteId)), options)
}
