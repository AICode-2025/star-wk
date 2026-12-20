/** 专题合集公开只读接口（openapi.yaml）：
 *  GET /topics、GET /topics/{topic_id}、GET /topics/{topic_id}/items
 *  仅返回 status=published；channel=mp（微信小程序）过滤 mp_visible=false。
 */
import { get, type GetOptions, type QueryValue } from '../common/request'
import { contentChannel } from '../platform/env'
import type { TopicDetail, TopicItemPage, TopicKind, TopicPage } from '../types/topic'

export interface TopicListParams {
	page?: number
	page_size?: number
	kind?: TopicKind
}

export interface TopicItemListParams {
	page?: number
	page_size?: number
}

/** 小程序端自动附带 channel=mp；其余端不带，保持现状。 */
function attachChannel(query: Record<string, QueryValue>): Record<string, QueryValue> {
	const channel = contentChannel()
	if (channel !== '') query.channel = channel
	return query
}

/** GET /topics：已发布专题合集分页列表（默认 sort 降序、topic_id 倒序） */
export function listTopics(params: TopicListParams = {}, options?: GetOptions): Promise<TopicPage> {
	const query: Record<string, QueryValue> = {}
	if (params.page !== undefined) query.page = params.page
	if (params.page_size !== undefined) query.page_size = params.page_size
	if (params.kind !== undefined) query.kind = params.kind
	return get<TopicPage>('topics', attachChannel(query), options)
}

/** GET /topics/{topic_id}：已发布专题详情（未发布/mp 不可见/不存在 404/40401） */
export function getTopic(topicId: number, options?: GetOptions): Promise<TopicDetail> {
	return get<TopicDetail>('topics/' + encodeURIComponent(String(topicId)), attachChannel({}), options)
}

/** GET /topics/{topic_id}/items：专题关联内容分页列表（仅返回当前端可见且已发布内容） */
export function listTopicItems(topicId: number, params: TopicItemListParams = {}, options?: GetOptions): Promise<TopicItemPage> {
	const query: Record<string, QueryValue> = {}
	if (params.page !== undefined) query.page = params.page
	if (params.page_size !== undefined) query.page_size = params.page_size
	return get<TopicItemPage>('topics/' + encodeURIComponent(String(topicId)) + '/items', attachChannel(query), options)
}
