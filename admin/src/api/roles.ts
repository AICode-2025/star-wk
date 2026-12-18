import type { Role } from '@/types'
import type { RoleCreateRequest, RoleListQuery, RoleUpdateRequest } from '@/types'
import { request, type PageResult } from './http'

export function listRoles(query: RoleListQuery = {}): Promise<PageResult<Role>> {
  return request<PageResult<Role>>('/roles', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      keyword: query.keyword,
    },
  })
}

/** 拉取全部角色（用于管理员表单角色选择；最多 100 条/页） */
export async function listAllRoles(): Promise<Role[]> {
  const result: Role[] = []
  const pageSize = 100
  for (let page = 1; page <= 10; page += 1) {
    const data = await listRoles({ page, page_size: pageSize, sort: 'role_id:asc' })
    result.push(...data.list)
    if (result.length >= data.total || data.list.length < pageSize) break
  }
  return result
}

export function createRole(payload: RoleCreateRequest): Promise<Role> {
  return request<Role>('/roles', { method: 'POST', body: payload, silent: true })
}

export function updateRole(roleId: number, payload: RoleUpdateRequest): Promise<Role> {
  return request<Role>(`/roles/${roleId}`, { method: 'PATCH', body: payload, silent: true })
}
