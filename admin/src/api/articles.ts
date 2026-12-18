/**
 * 资讯与周报接口层
 * 契约：contracts/admin.yaml
 */
import { request, type PageResult } from './http'
import type {
  Article,
  ArticleCreateRequest,
  ArticleListQuery,
  ArticleListItem,
  ArticlePreviewData,
  ArticlePreviewRequest,
  ArticlePublishRequest,
  ArticleUpdateRequest,
  WeeklyListQuery,
} from '@/types'

/** GET /articles — 资讯文章列表（含周报，支持 type/status/source_type/tag/category_id/mp_visible 等筛选） */
export function listArticles(query: ArticleListQuery = {}): Promise<PageResult<ArticleListItem>> {
  return request<PageResult<ArticleListItem>>('/articles', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      keyword: query.keyword,
      type: query.type,
      status: query.status,
      source_type: query.source_type,
      tag: query.tag,
      category_id: query.category_id,
      mp_visible: query.mp_visible,
    },
  })
}

/** POST /articles — 创建资讯/周报草稿（初始 status=draft） */
export function createArticle(payload: ArticleCreateRequest): Promise<Article> {
  return request<Article>('/articles', { method: 'POST', body: payload })
}

/** POST /articles/preview — Markdown 正文预览（服务端统一渲染，不落库） */
export function previewArticle(payload: ArticlePreviewRequest): Promise<ArticlePreviewData> {
  return request<ArticlePreviewData>('/articles/preview', { method: 'POST', body: payload })
}

/** GET /articles/{article_id} — 资讯/周报详情（含 content_md 与服务端渲染 content_html） */
export function getArticle(articleId: number): Promise<Article> {
  return request<Article>(`/articles/${articleId}`)
}

/** PATCH /articles/{article_id} — 局部更新资讯/周报 */
export function updateArticle(articleId: number, payload: ArticleUpdateRequest): Promise<Article> {
  return request<Article>(`/articles/${articleId}`, { method: 'PATCH', body: payload })
}

/** POST /articles/{article_id}/publish — 发布资讯/周报（直接生效；可带 compliance_override 灰区放行） */
export function publishArticle(articleId: number, payload?: ArticlePublishRequest): Promise<Article> {
  return request<Article>(`/articles/${articleId}/publish`, {
    method: 'POST',
    body: payload,
  })
}

/** POST /articles/{article_id}/offline — 下线资讯/周报（published → offline） */
export function offlineArticle(articleId: number): Promise<Article> {
  return request<Article>(`/articles/${articleId}/offline`, { method: 'POST' })
}

/** GET /weeklies — 周报列表（type=weekly，默认 issue_no:desc） */
export function listWeeklies(query: WeeklyListQuery = {}): Promise<PageResult<ArticleListItem>> {
  return request<PageResult<ArticleListItem>>('/weeklies', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      keyword: query.keyword,
      status: query.status,
      period_from: query.period_from,
      period_to: query.period_to,
      mp_visible: query.mp_visible,
    },
  })
}
