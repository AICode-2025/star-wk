/** C 端用户行为记录类型（收藏 / 浏览历史 / 下载记录）：逐项按 openapi.yaml 手写。
 *  不包含正文、下载地址、签名 URL、外链真实 URL 或他人数据。
 */
import type { ResourceListItem } from './resource'
import type { ArticleListItem } from './article'

/** openapi.yaml ContentType：资源 / 资讯 / 周报 */
export type ContentType = 'resource' | 'article' | 'weekly'

/** openapi.yaml DownloadRecordType：文件签名下载 / 外链跳转 */
export type DownloadRecordType = 'download' | 'link'

export interface Favorite {
	favorite_id: number
	content_type: ContentType
	content_id: number
	title_snapshot: string
	available: boolean
	resource?: ResourceListItem | null
	article?: ArticleListItem | null
	created_at: string
}

export interface FavoritePage {
	list: Favorite[]
	total: number
	page: number
	page_size: number
}

export interface FavoriteCreateRequest {
	content_type: ContentType
	content_id: number
}

export interface FavoriteCreateData {
	favorite: Favorite
	/** 本次是否新建；重复收藏幂等返回 false */
	created: boolean
}

export interface ViewHistory {
	history_id: number
	content_type: ContentType
	content_id: number
	title_snapshot: string
	view_count: number
	viewed_at: string
	available: boolean
	resource?: ResourceListItem | null
	article?: ArticleListItem | null
}

export interface ViewHistoryPage {
	list: ViewHistory[]
	total: number
	page: number
	page_size: number
}

export interface ViewHistoryCreateRequest {
	content_type: ContentType
	content_id: number
}

export interface DownloadRecord {
	record_id: number
	resource_id: number
	record_type: DownloadRecordType
	asset_id: number
	channel: string
	visit_id?: string
	title_snapshot: string
	available: boolean
	resource?: ResourceListItem | null
	created_at: string
}

export interface DownloadRecordPage {
	list: DownloadRecord[]
	total: number
	page: number
	page_size: number
}

export interface DeleteRecordData {
	deleted_count: number
}
