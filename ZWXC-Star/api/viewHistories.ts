/** C 端浏览历史接口（openapi.yaml）：
 *  GET /view-histories、POST /view-histories、DELETE /view-histories、DELETE /view-histories/{history_id}
 *  全部需 JWT，仅本人数据；仅登录用户记录，游客不记录。
 */
import { get, postApi, deleteApi, type GetOptions, type QueryValue } from '../common/request'
import type {
	ContentType,
	DeleteRecordData,
	ViewHistoryCreateRequest,
	ViewHistoryPage
} from '../types/behavior'

export interface ViewHistoryListParams {
	page?: number
	page_size?: number
	content_type?: ContentType
}

export interface ViewHistoryWriteOptions {
	toastError?: boolean
	skipAuthRedirect?: boolean
}

function historyQuery(params: ViewHistoryListParams): Record<string, QueryValue> {
	const query: Record<string, QueryValue> = {}
	if (params.page !== undefined) query.page = params.page
	if (params.page_size !== undefined) query.page_size = params.page_size
	if (params.content_type !== undefined) query.content_type = params.content_type
	return query
}

/** GET /view-histories：我的浏览历史列表（按 viewed_at 倒序） */
export function listViewHistories(params: ViewHistoryListParams = {}, options?: GetOptions): Promise<ViewHistoryPage> {
	return get<ViewHistoryPage>('view-histories', historyQuery(params), options)
}

/** POST /view-histories：上报/更新浏览历史（服务端按 content_type + content_id 幂等 upsert） */
export function recordViewHistory(payload: ViewHistoryCreateRequest, options: ViewHistoryWriteOptions = {}): Promise<unknown> {
	const body: Record<string, unknown> = {
		content_type: payload.content_type,
		content_id: payload.content_id
	}
	return postApi<unknown>('view-histories', {
		body,
		toastError: options.toastError,
		skipAuthRedirect: options.skipAuthRedirect
	})
}

/** DELETE /view-histories：清空我的浏览历史 */
export function clearViewHistories(options: ViewHistoryWriteOptions = {}): Promise<DeleteRecordData> {
	return deleteApi<DeleteRecordData>('view-histories', options)
}

/** DELETE /view-histories/{history_id}：删除单条浏览历史 */
export function removeViewHistory(historyId: number, options: ViewHistoryWriteOptions = {}): Promise<DeleteRecordData> {
	return deleteApi<DeleteRecordData>('view-histories/' + encodeURIComponent(String(historyId)), options)
}
