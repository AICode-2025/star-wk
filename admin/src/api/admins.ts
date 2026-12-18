import type { AdminCreateRequest, AdminListQuery, AdminUpdateRequest, AdminUser } from '@/types'
import { request, type PageResult } from './http'

export function listAdmins(query: AdminListQuery): Promise<PageResult<AdminUser>> {
  return request<PageResult<AdminUser>>('/admins', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      keyword: query.keyword,
      status: query.status,
    },
  })
}

export function createAdmin(payload: AdminCreateRequest): Promise<AdminUser> {
  return request<AdminUser>('/admins', { method: 'POST', body: payload, silent: true })
}

export function updateAdmin(adminId: number, payload: AdminUpdateRequest): Promise<AdminUser> {
  return request<AdminUser>(`/admins/${adminId}`, { method: 'PATCH', body: payload, silent: true })
}
