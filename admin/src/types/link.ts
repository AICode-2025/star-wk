/**
 * 外链巡检 / 白名单类型，字段口径对齐 contracts/admin.yaml
 * 相关路径：/link-checks、/link-checks/{job_id}、/link-checks/{job_id}/retry-failed、
 *          /settings/link-domain-whitelist
 * 相关权限：link.manage
 */

import type { PageQuery } from '@/api/http'
import type { JobItemStatus, JobStatus } from './resource'

/** 外链状态（resource.extra.link_status） */
export type LinkStatus = 'valid' | 'invalid' | 'expired' | 'removed'

/** 巡检范围：due 按 last_checked_at 轮转取到期外链（默认）；resources 显式指定 resource_ids */
export type LinkCheckScope = 'due' | 'resources'

/** 巡检前后外链状态快照（脱敏，不含真实 URL/提取码） */
export interface LinkCheckSnapshot {
  link_status?: LinkStatus
  http_status?: number | null
  fail_count?: number
  checked_at?: string | null
  duration_ms?: number | null
  error?: string | null
}

/** 外链巡检任务（契约 components.schemas.LinkCheckJob） */
export interface LinkCheckJob {
  job_id: number
  job_type: 'link_check'
  scope: LinkCheckScope
  status: JobStatus
  total_count: number
  success_count: number
  failed_count: number
  invalid_count?: number
  created_by: number
  created_at: string
  updated_at: string
}

/** 外链巡检子项（契约 components.schemas.LinkCheckItem） */
export interface LinkCheckItem {
  item_id: number
  job_id: number
  resource_id: number
  status: JobItemStatus
  retry_count: number
  error_code?: number | null
  error_message?: string | null
  before?: LinkCheckSnapshot | null
  after?: LinkCheckSnapshot | null
  created_at: string
  updated_at: string
}

/** 外链巡检任务详情（契约 components.schemas.LinkCheckJobDetail） */
export interface LinkCheckJobDetail {
  job: LinkCheckJob
  items: LinkCheckItem[]
}

/** 触发外链巡检任务请求（契约 components.schemas.LinkCheckJobCreateRequest） */
export interface LinkCheckJobCreateRequest {
  scope?: LinkCheckScope
  /** scope=resources 必填；1..200 唯一 */
  resource_ids?: number[]
  /** scope=due 单次最多巡检条数，1..500，默认 200 */
  limit?: number
  reason?: string
}

/** GET /link-checks 查询参数 */
export interface LinkCheckJobListQuery extends PageQuery {
  sort?: string
  status?: JobStatus | ''
  created_from?: string
  created_to?: string
}

/** 外链域名白名单（契约 components.schemas.LinkDomainWhitelist） */
export interface LinkDomainWhitelist {
  key: 'link_domain_whitelist'
  domains: string[]
  version: number
  updated_at?: string | null
}

/** 更新外链域名白名单请求（契约 components.schemas.LinkDomainWhitelistUpdateRequest） */
export interface LinkDomainWhitelistUpdateRequest {
  domains: string[]
  confirm: boolean
  expected_version?: number
  reason?: string
}

/** 外链短时签名跳转地址（契约 components.schemas.SignedLinkRedirect） */
export interface SignedLinkRedirect {
  url: string
  resource_id: number
  expires_at: string
  expires_in: number
}
