/** 资源公开读接口（openapi.yaml）：GET /resources、GET /resources/{id}、GET /search、GET /resources/{id}/download-url */
import { get, type GetOptions, type QueryValue } from '../common/request'
import { contentChannel } from '../platform/env'
import type {
	ResourceDetail,
	ResourcePage,
	ResourceSort,
	ResourceType,
	SignedDownloadUrl
} from '../types/resource'

export interface ResourceListParams {
	page?: number
	page_size?: number
	category_id?: number
	tag_id?: number
	type?: ResourceType
	sort?: ResourceSort
}

export interface SearchParams extends ResourceListParams {
	keyword: string
}

function resourceQuery(params: ResourceListParams): Record<string, QueryValue> {
	const query: Record<string, QueryValue> = {}
	if (params.page !== undefined) query.page = params.page
	if (params.page_size !== undefined) query.page_size = params.page_size
	if (params.category_id !== undefined) query.category_id = params.category_id
	if (params.tag_id !== undefined) query.tag_id = params.tag_id
	if (params.type !== undefined) query.type = params.type
	if (params.sort !== undefined) query.sort = params.sort
	return query
}

/** 小程序端自动附带 channel=mp；其余端不带，保持现状。仅用于挂了 ChannelParam 的端点。 */
function attachChannel(query: Record<string, QueryValue>): Record<string, QueryValue> {
	const channel = contentChannel()
	if (channel !== '') query.channel = channel
	return query
}

/** GET /resources：仅返回已发布且免费、当前端可见资源 */
export function listResources(params: ResourceListParams = {}, options?: GetOptions): Promise<ResourcePage> {
	return get<ResourcePage>('resources', attachChannel(resourceQuery(params)), options)
}

/** GET /resources/{resource_id}：已发布且当前端可见资源详情 */
export function getResource(resourceId: number, options?: GetOptions): Promise<ResourceDetail> {
	return get<ResourceDetail>('resources/' + encodeURIComponent(String(resourceId)), attachChannel({}), options)
}

/** GET /search：关键词搜索（keyword 必填非空） */
export function searchResources(params: SearchParams, options?: GetOptions): Promise<ResourcePage> {
	const query = resourceQuery(params)
	query.keyword = params.keyword
	return get<ResourcePage>('search', query, options)
}

/** GET /resources/{resource_id}/download-url：免费 hosted 资源短时签名下载地址
 *  错误：404/40401 不可见、422/42201 付费、422/42202 外链、409/40902 文件未就绪 */
export function getResourceDownloadUrl(resourceId: number, options?: GetOptions): Promise<SignedDownloadUrl> {
	return get<SignedDownloadUrl>('resources/' + encodeURIComponent(String(resourceId)) + '/download-url', {}, options)
}
