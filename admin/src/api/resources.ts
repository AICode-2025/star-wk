import type {
  PublishResult,
  Resource,
  ResourceCreateRequest,
  ResourceListQuery,
  ResourceOfflineRequest,
  ResourcePublishRequest,
  ResourceTakedownConfirmRequest,
  ResourceTakedownPendingRequest,
  ResourceTakedownResult,
  ResourceUpdateRequest,
} from '@/types'
import { request, type PageResult } from './http'

export function listResources(query: ResourceListQuery): Promise<PageResult<Resource>> {
  return request<PageResult<Resource>>('/resources', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      keyword: query.keyword,
      type: query.type,
      status: query.status,
      storage_kind: query.storage_kind,
      access_mode: query.access_mode,
      source_type: query.source_type,
      category_id: query.category_id,
      tag_id: query.tag_id,
      mp_visible: query.mp_visible,
    },
  })
}

export function getResource(resourceId: number): Promise<Resource> {
  return request<Resource>(`/resources/${resourceId}`)
}

export function createResource(payload: ResourceCreateRequest): Promise<Resource> {
  return request<Resource>('/resources', { method: 'POST', body: payload })
}

export function updateResource(resourceId: number, payload: ResourceUpdateRequest): Promise<Resource> {
  return request<Resource>(`/resources/${resourceId}`, { method: 'PATCH', body: payload })
}

export function deleteResource(resourceId: number): Promise<void> {
  return request<void>(`/resources/${resourceId}`, { method: 'DELETE' })
}

export function publishResource(resourceId: number, payload: ResourcePublishRequest): Promise<PublishResult> {
  return request<PublishResult>(`/resources/${resourceId}/publish`, { method: 'POST', body: payload })
}

export function offlineResource(resourceId: number, payload: ResourceOfflineRequest): Promise<Resource> {
  return request<Resource>(`/resources/${resourceId}/offline`, { method: 'POST', body: payload })
}

/** 标记侵权待下架：published → takedown_pending */
export function takedownPendingResource(
  resourceId: number,
  payload: ResourceTakedownPendingRequest,
): Promise<Resource> {
  return request<Resource>(`/resources/${resourceId}/takedown-pending`, { method: 'POST', body: payload })
}

/** 确认侵权下架：takedown_pending → takedown，同事务撤销 active 权益 */
export function takedownResource(
  resourceId: number,
  payload: ResourceTakedownConfirmRequest,
): Promise<ResourceTakedownResult> {
  return request<ResourceTakedownResult>(`/resources/${resourceId}/takedown`, { method: 'POST', body: payload })
}
