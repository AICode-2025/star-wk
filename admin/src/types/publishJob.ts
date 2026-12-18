/**
 * 内容手动发布任务类型
 * 契约：contracts/admin.yaml（/publish-jobs、/publish-jobs/{job_id}、
 * /publish-jobs/{job_id}/retry-failed；job_type=content_publish）
 */
import type { PageQuery } from '@/api/http'
import type { ComplianceBlockedChannel, ComplianceHit, ContentComplianceSummary } from './compliance'
import type {
  Job,
  JobItemStatus,
  JobStatus,
  PublishChannel,
  PublishPlatform,
} from './resource'

export type PublishContentType = 'resource' | 'article' | 'weekly'

export type PublishJobAction = 'publish' | 'offline'

export type PublishChannelOutcome = 'published' | 'blocked' | 'offline' | 'skipped' | 'failed'

export interface PublishJobCreateRequest {
  content_type: PublishContentType
  action?: PublishJobAction
  ids: number[]
  channels?: PublishChannel[]
  platforms?: PublishPlatform[]
  compliance_override?: { reason: string }
  reason?: string
}

export interface PublishChannelResult {
  channel: PublishChannel
  result: PublishChannelOutcome
  scan_id?: number | null
  error_code?: number | null
  reason?: string | null
  hits?: ComplianceHit[]
}

export interface PublishJobItem {
  item_id: number
  job_id: number
  content_type: PublishContentType
  target_id: number
  status: JobItemStatus
  retry_count: number
  error_code?: number | null
  error_message?: string | null
  content_status?: 'draft' | 'published' | 'offline' | null
  task_ids?: number[]
  blocked_channels?: ComplianceBlockedChannel[]
  channel_results?: PublishChannelResult[]
  mp_compliance?: ContentComplianceSummary | null
  before?: Record<string, unknown> | null
  after?: Record<string, unknown> | null
  created_at: string
  updated_at: string
}

export interface PublishJobDetail {
  job: Job
  items: PublishJobItem[]
}

export interface PublishJobListQuery extends PageQuery {
  sort?: string
  content_type?: PublishContentType | ''
  action?: PublishJobAction | ''
  status?: JobStatus | ''
}

export interface PublishJobRetryRequest {
  compliance_override?: { reason: string }
  reason?: string
}

/** 前端弹窗目标摘要（来自资源/资讯/周报列表行，用于展示与合规预提示） */
export interface PublishJobTarget {
  id: number
  title: string
  status: string
  storage_kind?: string | null
  mp_compliance?: ContentComplianceSummary | null
}
