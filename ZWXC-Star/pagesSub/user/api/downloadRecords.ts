/** C 端下载记录接口（openapi.yaml）：
 *  GET /download-records、DELETE /download-records、DELETE /download-records/{record_id}
 *  全部需 JWT，仅本人数据；记录由 download-url / link-url 签发成功时服务端自动写入。
 */
import { get, deleteApi, type GetOptions, type QueryValue } from '../../../common/request'
import type { DeleteRecordData, DownloadRecordPage, DownloadRecordType } from '../../../types/behavior'

export interface DownloadRecordListParams {
	page?: number
	page_size?: number
	record_type?: DownloadRecordType
	resource_id?: number
}

export interface DownloadRecordWriteOptions {
	toastError?: boolean
	skipAuthRedirect?: boolean
}

function downloadRecordQuery(params: DownloadRecordListParams): Record<string, QueryValue> {
	const query: Record<string, QueryValue> = {}
	if (params.page !== undefined) query.page = params.page
	if (params.page_size !== undefined) query.page_size = params.page_size
	if (params.record_type !== undefined) query.record_type = params.record_type
	if (params.resource_id !== undefined) query.resource_id = params.resource_id
	return query
}

/** GET /download-records：我的下载/外链跳转记录列表（按 created_at 倒序） */
export function listDownloadRecords(params: DownloadRecordListParams = {}, options?: GetOptions): Promise<DownloadRecordPage> {
	return get<DownloadRecordPage>('download-records', downloadRecordQuery(params), options)
}

/** DELETE /download-records：清空我的下载记录 */
export function clearDownloadRecords(options: DownloadRecordWriteOptions = {}): Promise<DeleteRecordData> {
	return deleteApi<DeleteRecordData>('download-records', options)
}

/** DELETE /download-records/{record_id}：删除单条下载记录 */
export function removeDownloadRecord(recordId: number, options: DownloadRecordWriteOptions = {}): Promise<DeleteRecordData> {
	return deleteApi<DeleteRecordData>('download-records/' + encodeURIComponent(String(recordId)), options)
}
