/** C 端专题合集公开读类型：逐项按 openapi.yaml Topic* Schema 手写。
 *  仅公开字段（不含 cover_key / created_by / 内部状态审计字段与付费权益字段）。
 */
import type { ResourceListItem } from './resource'
import type { ArticleListItem } from './article'
import type { ContentType } from './behavior'

/** openapi.yaml TopicKind */
export type TopicKind = 'topic' | 'collection'

export interface TopicListItem {
	topic_id: number
	kind: TopicKind
	title: string
	subtitle?: string | null
	summary?: string | null
	cover_url?: string | null
	item_count: number
	published_at?: string | null
}

export interface TopicDetail extends TopicListItem {
	description: string | null
}

export interface TopicPage {
	list: TopicListItem[]
	total: number
	page: number
	page_size: number
}

export interface TopicItem {
	content_type: ContentType
	content_id: number
	sort: number
	resource?: ResourceListItem | null
	article?: ArticleListItem | null
}

export interface TopicItemPage {
	list: TopicItem[]
	total: number
	page: number
	page_size: number
}
