/** C 端资讯与周报公开读类型：逐项按 openapi.yaml Article Schema 手写。
 *  仅公开字段（不返回 content_md / source_ref / 内部字段）。
 */

export type ArticleType = 'article' | 'weekly'

export type ArticleSort =
	| 'published_at:desc'
	| 'published_at:asc'
	| 'created_at:desc'
	| 'created_at:asc'

export type WeeklySort =
	| 'issue_no:desc'
	| 'issue_no:asc'
	| 'period_start:desc'
	| 'period_start:asc'
	| 'published_at:desc'
	| 'published_at:asc'

export interface ArticleListItem {
	article_id: number
	content_type?: 'article' | 'weekly'
	slug?: string | null
	type: ArticleType
	/** 周报期号（type=weekly，如 2026-W51；type=article 为 null） */
	issue_no?: string | null
	period_start?: string | null
	period_end?: string | null
	title: string
	summary?: string | null
	cover_url?: string | null
	tags: string[]
	published_at?: string | null
}

export interface ArticleDetail extends ArticleListItem {
	/** 服务端由 Markdown 渲染的 HTML 正文 */
	content_html: string | null
	/** 当前登录用户是否已收藏该资讯/周报（可选 JWT 时返回） */
	is_favorited?: boolean
}

export interface ArticlePage {
	list: ArticleListItem[]
	total: number
	page: number
	page_size: number
}
