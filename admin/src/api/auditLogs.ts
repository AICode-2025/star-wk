import type { AuditLog, AuditLogListQuery } from '@/types'
import { request, type PageResult } from './http'

export function listAuditLogs(query: AuditLogListQuery): Promise<PageResult<AuditLog>> {
  return request<PageResult<AuditLog>>('/audit-logs', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      actor_id: query.actor_id,
      action: query.action,
      object_type: query.object_type,
      object_id: query.object_id,
      request_id: query.request_id,
      created_from: query.created_from,
      created_to: query.created_to,
    },
  })
}
