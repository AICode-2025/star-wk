/**
 * 资讯分类/栏目（article_category）接口层
 * 契约：contracts/admin.yaml
 */
import { request, type PageResult } from './http'
import type {
  ArticleCategory,
  ArticleCategoryCreateRequest,
  ArticleCategoryListQuery,
  ArticleCategoryUpdateRequest,
} from '@/types'

export function listArticleCategories(
  query: ArticleCategoryListQuery = {},
): Promise<PageResult<ArticleCategory>> {
  return request<PageResult<ArticleCategory>>('/article-categories', {
    query: {
      page: query.page,
      page_size: query.page_size,
      keyword: query.keyword,
      status: query.status,
    },
  })
}

/** 拉取全部资讯分类（用于筛选与资讯表单选择；按契约分页，单页最大 100） */
export async function listAllArticleCategories(): Promise<ArticleCategory[]> {
  const result: ArticleCategory[] = []
  const pageSize = 100
  for (let page = 1; page <= 20; page += 1) {
    const data = await listArticleCategories({ page, page_size: pageSize })
    result.push(...data.list)
    if (result.length >= data.total || data.list.length < pageSize) break
  }
  return result
}

export function createArticleCategory(payload: ArticleCategoryCreateRequest): Promise<ArticleCategory> {
  return request<ArticleCategory>('/article-categories', { method: 'POST', body: payload })
}

export function updateArticleCategory(
  categoryId: number,
  payload: ArticleCategoryUpdateRequest,
): Promise<ArticleCategory> {
  return request<ArticleCategory>(`/article-categories/${categoryId}`, { method: 'PATCH', body: payload })
}

export function deleteArticleCategory(categoryId: number): Promise<void> {
  return request<void>(`/article-categories/${categoryId}`, { method: 'DELETE' })
}
