/** 标签公开读接口（openapi.yaml）：GET /tags */
import { get, type GetOptions, type QueryValue } from '../common/request'
import type { TagPage, TagSort } from '../types/resource'

export interface TagListParams {
	page?: number
	page_size?: number
	keyword?: string
	sort?: TagSort
}

export function listTags(params: TagListParams = {}, options?: GetOptions): Promise<TagPage> {
	const query: Record<string, QueryValue> = {}
	if (params.page !== undefined) query.page = params.page
	if (params.page_size !== undefined) query.page_size = params.page_size
	if (params.keyword !== undefined) query.keyword = params.keyword
	if (params.sort !== undefined) query.sort = params.sort
	return get<TagPage>('tags', query, options)
}
