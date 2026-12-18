import type { PageQuery } from '@/api/http'
import type { AccountStatus, DataScope, PermissionCode } from './common'

export interface RoleListQuery extends PageQuery {
  sort?: string
  keyword?: string
}

export interface RoleCreateRequest {
  name: string
  description?: string
  permissions: PermissionCode[]
  data_scope: DataScope
  category_ids?: number[]
  status?: AccountStatus
}

export interface RoleUpdateRequest {
  name?: string
  description?: string
  permissions?: PermissionCode[]
  data_scope?: DataScope
  category_ids?: number[]
  status?: AccountStatus
}

export type AuditAction =
  | 'auth.login'
  | 'auth.logout'
  | 'auth.login_failed'
  | 'auth.login_locked'
  | 'admin.create'
  | 'admin.update'
  | 'role.create'
  | 'role.update'
  | 'resource.create'
  | 'resource.update'
  | 'resource.delete'
  | 'resource.publish'
  | 'resource.publish_retry'
  | 'resource.offline'
  | 'resource.takedown'
  | 'resource.takedown_pending'
  | 'resource.batch_price'
  | 'category.create'
  | 'category.update'
  | 'category.delete'
  | 'tag.create'
  | 'tag.update'
  | 'tag.delete'
  | 'entitlement.grant'
  | 'entitlement.revoke'
  | 'upload.callback'
  | 'setting.update'
  | 'membership_plan.create'
  | 'membership_plan.update'
  | 'membership_plan.delete'
  | 'order.close'
  | 'order.refund_apply'
  | 'order.refund_complete'
  | 'payment_config.create'
  | 'payment_config.update'
  | 'payment_config.test'
  | 'reconcile.resolve'
  | 'article.create'
  | 'article.update'
  | 'article.publish'
  | 'article.offline'
  | 'compliance.rule_create'
  | 'compliance.rule_update'
  | 'compliance.rule_delete'
  | 'compliance.scan'
  | 'compliance.override'
  | 'compliance.rescan'
  | 'publish.batch'

export type AuditObjectType =
  | 'admin_user'
  | 'role'
  | 'resource'
  | 'resource_asset'
  | 'resource_category'
  | 'resource_tag'
  | 'entitlement'
  | 'publish_task'
  | 'job'
  | 'setting'
  | 'payment_config'
  | 'upload'
  | 'membership_plan'
  | 'order'
  | 'refund_record'
  | 'pay_reconcile_diff'
  | 'system'
  | 'article'
  | 'article_category'
  | 'article_tag'
  | 'compliance_rule'
  | 'compliance_scan'
  | 'content_compliance_state'

export interface AuditLog {
  log_id: number
  actor_id: number
  actor_name?: string | null
  action: AuditAction
  object_type: AuditObjectType
  object_id: string
  before?: Record<string, unknown> | null
  after?: Record<string, unknown> | null
  ip?: string
  user_agent?: string
  request_id: string
  created_at: string
}

export interface AuditLogListQuery extends PageQuery {
  sort?: string
  actor_id?: number
  action?: AuditAction | ''
  object_type?: AuditObjectType | ''
  object_id?: string
  request_id?: string
  created_from?: string
  created_to?: string
}
