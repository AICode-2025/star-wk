/** 资讯与周报公开读接口（openapi.yaml）：
 *  GET /articles、GET /articles/{article_id}、GET /weeklies、GET /weeklies/{article_id}
 */
import { get, type GetOptions, type QueryValue } from '../common/request'
import { contentChannel } from '../platform/env'
import type { ArticleDetail, ArticlePage, ArticleSort, WeeklySort } from '../types/article'

export interface ArticleListParams {
	page?: number
	page_size?: number
	tag?: string
	sort?: ArticleSort
}

export interface WeeklyListParams {
	page?: number
	page_size?: number
	sort?: WeeklySort
}

function toQuery(params: ArticleListParams | WeeklyListParams): Record<string, QueryValue> {
	const query: Record<string, QueryValue> = {}
	if (params.page !== undefined) query.page = params.page
	if (params.page_size !== undefined) query.page_size = params.page_size
	if ('tag' in params && params.tag !== undefined) query.tag = params.tag
	if (params.sort !== undefined) query.sort = params.sort
	return query
}

/** 小程序端自动附带 channel=mp；其余端不带，保持现状。 */
function attachChannel(query: Record<string, QueryValue>): Record<string, QueryValue> {
	const channel = contentChannel()
	if (channel !== '') query.channel = channel
	return query
}

/** GET /articles：已发布资讯列表（默认 published_at:desc） */
export function listArticles(params: ArticleListParams = {}, options?: GetOptions): Promise<ArticlePage> {
	return get<ArticlePage>('articles', attachChannel(toQuery(params)), options)
}

/** GET /articles/{article_id}：已发布资讯详情（含 content_html） */
export function getArticle(articleId: number, options?: GetOptions): Promise<ArticleDetail> {
	return get<ArticleDetail>('articles/' + encodeURIComponent(String(articleId)), attachChannel({}), options)
}

/** GET /weeklies：已发布周报列表（默认 issue_no:desc） */
export function listWeeklies(params: WeeklyListParams = {}, options?: GetOptions): Promise<ArticlePage> {
	return get<ArticlePage>('weeklies', attachChannel(toQuery(params)), options)
}

/** GET /weeklies/{article_id}：已发布周报详情（含 content_html） */
export function getWeekly(articleId: number, options?: GetOptions): Promise<ArticleDetail> {
	return get<ArticleDetail>('weeklies/' + encodeURIComponent(String(articleId)), attachChannel({}), options)
}
