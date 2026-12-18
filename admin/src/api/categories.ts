import type {
  Category,
  CategoryCreateRequest,
  CategoryListQuery,
  CategoryUpdateRequest,
} from '@/types'
import { request, type PageResult } from './http'

export function listCategories(query: CategoryListQuery = {}): Promise<PageResult<Category>> {
  return request<PageResult<Category>>('/categories', {
    query: {
      page: query.page,
      page_size: query.page_size,
      parent_id: query.parent_id,
    },
  })
}

/** 拉取全部分类（用于筛选与树形展示；按契约平铺分页，单页最大 100） */
export async function listAllCategories(): Promise<Category[]> {
  const result: Category[] = []
  const pageSize = 100
  for (let page = 1; page <= 20; page += 1) {
    const data = await listCategories({ page, page_size: pageSize })
    result.push(...data.list)
    if (result.length >= data.total || data.list.length < pageSize) break
  }
  return result
}

export function createCategory(payload: CategoryCreateRequest): Promise<Category> {
  return request<Category>('/categories', { method: 'POST', body: payload })
}

export function updateCategory(categoryId: number, payload: CategoryUpdateRequest): Promise<Category> {
  return request<Category>(`/categories/${categoryId}`, { method: 'PATCH', body: payload })
}

export function deleteCategory(categoryId: number): Promise<void> {
  return request<void>(`/categories/${categoryId}`, { method: 'DELETE' })
}
