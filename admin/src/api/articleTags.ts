/**
 * 资讯标签词典（article_tag）接口层
 * 契约：contracts/admin.yaml（无 DELETE 端点，重命名不回写 article.tags）
 */
import { request, type PageResult } from './http'
import type {
  ArticleTag,
  ArticleTagCreateRequest,
  ArticleTagListQuery,
  ArticleTagUpdateRequest,
} from '@/types'

export function listArticleTags(query: ArticleTagListQuery = {}): Promise<PageResult<ArticleTag>> {
  return request<PageResult<ArticleTag>>('/article-tags', {
    query: {
      page: query.page,
      page_size: query.page_size,
      keyword: query.keyword,
      status: query.status,
    },
  })
}

export function createArticleTag(payload: ArticleTagCreateRequest): Promise<ArticleTag> {
  return request<ArticleTag>('/article-tags', { method: 'POST', body: payload })
}

export function updateArticleTag(tagId: number, payload: ArticleTagUpdateRequest): Promise<ArticleTag> {
  return request<ArticleTag>(`/article-tags/${tagId}`, { method: 'PATCH', body: payload })
}
