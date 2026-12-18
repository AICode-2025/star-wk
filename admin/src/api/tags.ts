import type { Tag, TagCreateRequest, TagListQuery, TagUpdateRequest } from '@/types'
import { request, type PageResult } from './http'

export function listTags(query: TagListQuery = {}): Promise<PageResult<Tag>> {
  return request<PageResult<Tag>>('/tags', {
    query: {
      page: query.page,
      page_size: query.page_size,
      keyword: query.keyword,
    },
  })
}

/** 拉取全部标签（用于资源筛选与表单选择；可选 keyword 过滤） */
export async function listAllTags(keyword?: string): Promise<Tag[]> {
  const result: Tag[] = []
  const pageSize = 100
  for (let page = 1; page <= 20; page += 1) {
    const data = await listTags({ page, page_size: pageSize, keyword })
    result.push(...data.list)
    if (result.length >= data.total || data.list.length < pageSize) break
  }
  return result
}

export function createTag(payload: TagCreateRequest): Promise<Tag> {
  return request<Tag>('/tags', { method: 'POST', body: payload })
}

export function updateTag(tagId: number, payload: TagUpdateRequest): Promise<Tag> {
  return request<Tag>(`/tags/${tagId}`, { method: 'PATCH', body: payload })
}

export function deleteTag(tagId: number): Promise<void> {
  return request<void>(`/tags/${tagId}`, { method: 'DELETE' })
}
