/** C 端资源公开读类型：逐项按 openapi.yaml 手写。
 *  不含敏感字段（storage_key/bucket/region/checksum_sha256/preview_key/原始 extra/
 *  source_type/source_ref/管理员 ID 等），契约本身也不会返回。
 */
import type { PurchaseGuidance } from './auth'

export type ResourceType =
	| 'book'
	| 'course'
	| 'video'
	| 'audio'
	| 'document'
	| 'image'
	| 'software'
	| 'archive'
	| 'dataset'
	| 'template'
	| 'link'
	| 'pan'

export type ResourceSubtype = 'info_gap' | 'project_teardown' | 'source_code'

export type StorageKind = 'hosted' | 'link_only'

export type AccessMode = 'free' | 'membership' | 'single_purchase' | 'both'

export type AccountStatus = 'active' | 'disabled'

export type ResourceSort = 'created_at:desc' | 'created_at:asc' | 'updated_at:desc' | 'updated_at:asc'

export type TagSort = 'tag_id:desc' | 'tag_id:asc' | 'name:asc' | 'name:desc' | 'created_at:desc' | 'created_at:asc'

/** 列表/搜索项（公开字段子集） */
export interface ResourceListItem {
	resource_id: number
	content_type?: 'resource' | 'article' | 'weekly'
	slug?: string | null
	cover_url?: string | null
	type: ResourceType
	subtype?: ResourceSubtype | null
	title: string
	subtitle?: string | null
	summary?: string | null
	format?: string | null
	storage_kind: StorageKind
	is_paid: boolean
	price_cents?: number | null
	access_mode: AccessMode
	requires_entitlement: boolean
	/** 当前登录用户是否持有有效 entitlement（游客为 false）；可选 JWT 返回 */
	has_entitlement?: boolean
	category_ids?: number[]
	tag_ids?: number[]
	created_at?: string
	updated_at?: string
}

export interface CategoryBrief {
	category_id: number
	name: string
	slug?: string | null
}

export interface TagBrief {
	tag_id: number
	name: string
	slug?: string | null
}

/** 资源详情（公开字段；返回 has_entitlement 与 purchase，不返回正文/下载地址/签名 URL） */
export interface ResourceDetail extends ResourceListItem {
	categories: CategoryBrief[]
	tags: TagBrief[]
	creator_display_name: string | null
	size_bytes?: number
	metadata?: Record<string, unknown> | null
	purchase?: PurchaseGuidance
	/** 当前登录用户是否已收藏该资源（可选 JWT 时返回） */
	is_favorited?: boolean
}

export interface ResourcePage {
	list: ResourceListItem[]
	total: number
	page: number
	page_size: number
}

/** GET /resources/{resource_id}/download-url 成功返回（openapi.yaml SignedDownloadUrl）
 *  仅短时签名 GET URL 与过期信息，不含 storage_key/bucket/region/永久 URL。 */
export interface SignedDownloadUrl {
	url: string
	/** 签名过期时间（RFC3339，Asia/Shanghai） */
	expires_at: string
	/** 有效期秒数（60–900，默认 300） */
	expires_in: number
}

export interface Category {
	category_id: number
	parent_id?: number
	name: string
	slug?: string | null
	sort?: number
	status?: AccountStatus
	created_at?: string
	updated_at?: string
}

export interface CategoryTreeNode extends Category {
	children: CategoryTreeNode[]
}

export interface Tag {
	tag_id: number
	name: string
	slug?: string | null
	status?: AccountStatus
	created_at?: string
	updated_at?: string
}

export interface TagPage {
	list: Tag[]
	total: number
	page: number
	page_size: number
}
