import type { PageQuery } from '@/api/http'
import type {
  ComplianceBlockedChannel,
  ContentComplianceSummary,
} from './compliance'

export type ResourceType =
  | 'book'
  | 'course'
  | 'video'
  | 'audio'
  | 'document'
  | 'image'
  | 'software'
  | 'archive'
  | 'dataset'
  | 'template'
  | 'link'
  | 'pan'

export type StorageKind = 'hosted' | 'link_only'

export type AccessMode = 'free' | 'membership' | 'single_purchase' | 'both'

export type ResourceStatus =
  | 'draft'
  | 'published'
  | 'offline'
  | 'takedown_pending'
  | 'takedown'
  | 'blocked'

export type StorageProvider = 'cos' | 'local' | 'oss' | 'qiniu'

export type LicenseType = 'original' | 'authorized' | 'cc' | 'public_domain' | 'external_unverified'

export type LicenseStatus = 'valid' | 'expired' | 'pending' | 'unknown'

export interface ResourceAsset {
  asset_id: number
  resource_id: number
  role?: 'main' | 'preview' | 'attachment' | 'package'
  kind?: 'thumb' | 'sample' | 'transcode' | 'ocr' | 'source_zip'
  storage_key?: string
  storage_provider?: StorageProvider
  bucket?: string
  region?: string
  format?: string
  size_bytes?: number
  checksum_sha256?: string
  status?: 'uploading' | 'ready' | 'failed'
  sort?: number
}

export interface ResourceAssetInput {
  asset_id?: number
  role?: 'main' | 'preview' | 'attachment' | 'package'
  kind?: 'thumb' | 'sample' | 'transcode' | 'ocr' | 'source_zip'
  storage_key?: string
  storage_provider?: StorageProvider
  bucket?: string
  region?: string
  format?: string
  size_bytes?: number
  checksum_sha256?: string
  sort?: number
}

export interface Resource {
  resource_id: number
  type: ResourceType
  title: string
  subtitle?: string | null
  summary?: string | null
  format?: string | null
  size_bytes?: number
  storage_kind: StorageKind
  storage_key?: string | null
  storage_provider?: StorageProvider | null
  bucket?: string | null
  region?: string | null
  checksum_sha256?: string | null
  preview_key?: string | null
  metadata?: Record<string, unknown> | null
  license_type?: LicenseType | null
  license_status?: LicenseStatus | null
  license_expire_at?: string | null
  source_type?: string | null
  source_ref?: string | null
  version?: number
  version_of?: number | null
  is_paid?: boolean
  price_cents?: number | null
  access_mode?: AccessMode
  status: ResourceStatus
  category_ids?: number[]
  tag_ids?: number[]
  mp_visible?: boolean
  mp_compliance?: ContentComplianceSummary
  assets?: ResourceAsset[]
  extra?: Record<string, unknown> | null
  created_at?: string
  updated_at?: string
}

export interface ResourceListQuery extends PageQuery {
  sort?: string
  keyword?: string
  type?: ResourceType | ''
  status?: ResourceStatus | ''
  storage_kind?: StorageKind | ''
  access_mode?: AccessMode | ''
  source_type?: string
  category_id?: number
  tag_id?: number
  mp_visible?: boolean
}

export interface ResourceCreateRequest {
  type: ResourceType
  title: string
  subtitle?: string
  summary?: string
  format?: string
  storage_kind: StorageKind
  size_bytes?: number
  storage_key?: string
  storage_provider?: StorageProvider
  bucket?: string
  region?: string
  checksum_sha256?: string
  preview_key?: string
  metadata?: Record<string, unknown>
  license_type?: LicenseType
  license_status?: LicenseStatus
  license_expire_at?: string
  source_type?: string
  source_ref?: string
  is_paid?: boolean
  price_cents?: number
  access_mode: AccessMode
  category_ids?: number[]
  tag_ids?: number[]
  assets?: ResourceAssetInput[]
  extra?: Record<string, unknown>
}

export interface ResourceUpdateRequest {
  title?: string
  subtitle?: string
  summary?: string
  type?: ResourceType
  format?: string
  storage_kind?: StorageKind
  size_bytes?: number
  storage_key?: string
  storage_provider?: StorageProvider
  bucket?: string
  region?: string
  checksum_sha256?: string
  preview_key?: string
  metadata?: Record<string, unknown>
  license_type?: LicenseType
  license_status?: LicenseStatus
  license_expire_at?: string
  source_type?: string
  source_ref?: string
  is_paid?: boolean
  price_cents?: number
  access_mode?: AccessMode
  category_ids?: number[]
  tag_ids?: number[]
  assets?: ResourceAssetInput[]
  extra?: Record<string, unknown>
  version?: number
}

export type PublishChannel = 'h5' | 'mp-weixin' | 'app' | 'web'

export type PublishPlatform = 'h5' | 'mp-weixin' | 'android' | 'ios' | 'harmony' | 'web'

export type PublishTaskStatus = 'pending' | 'running' | 'success' | 'failed'

export interface ComplianceOverrideReason {
  reason: string
}

export interface ResourcePublishRequest {
  channels: PublishChannel[]
  platforms?: PublishPlatform[]
  acknowledge_confirm?: boolean
  compliance_override?: ComplianceOverrideReason
}

export interface ResourceOfflineRequest {
  reason?: string
  confirm?: boolean
}

export interface PublishTask {
  task_id: number
  resource_id: number
  channel: PublishChannel
  platform: PublishPlatform
  status: PublishTaskStatus
  retry_count: number
  error_message: string
  created_at: string
  updated_at: string
}

export interface PublishResult {
  resource: Resource
  tasks: PublishTask[]
  blocked_channels?: ComplianceBlockedChannel[]
}

export interface PublishTaskListQuery extends PageQuery {
  sort?: string
  resource_id?: number
  channel?: PublishChannel | ''
  platform?: PublishPlatform | ''
  status?: PublishTaskStatus | ''
}

export interface PublishTaskRetryRequest {
  confirm?: boolean
}

/* ===== 侵权下架（admin.yaml） ===== */

export interface ResourceTakedownPendingRequest {
  reason: string
  ticket_no?: string
}

export interface ResourceTakedownConfirmRequest {
  reason: string
  ticket_no?: string
  confirm: boolean
}

export interface ResourceTakedownResult {
  resource: Resource
  revoked_entitlement_count: number
}

/* ===== 通用任务（admin.yaml Job/JobItem；批量改价 + 导入/巡检复用） ===== */

export type JobType =
  | 'batch_resource_pricing'
  | 'resource_import'
  | 'biji_import'
  | 'link_check'
  | 'pay_reconcile_daily'
  | 'stat_daily_rollup'
  | 'compliance_rescan'
  | 'netdisk_check'
  | 'content_publish'

/** 任务汇总状态（job.status）：pending 待执行、running 执行中、success 全部成功、partial_failed 部分失败、failed 全部失败、cancelled 已取消 */
export type JobStatus = 'pending' | 'running' | 'success' | 'partial_failed' | 'failed' | 'cancelled'

/** 任务子项状态（job_item.status）：pending 待执行、running 执行中、success 成功、failed 失败、skipped 跳过（取消/去重） */
export type JobItemStatus = 'pending' | 'running' | 'success' | 'failed' | 'skipped'

export interface BatchPricingRequest {
  resource_ids: number[]
  access_mode?: AccessMode
  is_paid?: boolean
  price_cents?: number
  reason?: string
  confirm: boolean
}

export interface BatchJobRetryRequest {
  reason?: string
  confirm: boolean
}

/** 通用任务（job）：批量改价、资源导入、外链巡检等都复用此表 */
export interface Job {
  job_id: number
  job_type: JobType
  /** 资源导入格式（仅 resource_import；CSV/ZIP 通过 upload_id、batch 通过 items[]） */
  format?: 'csv' | 'zip' | 'batch'
  status: JobStatus
  total_count: number
  success_count: number
  failed_count: number
  skipped_count?: number
  params?: Record<string, unknown>
  /** 来源摘要（导入：filename/upload_id/dry_run/dedupe_policy/manifest_path） */
  source?: Record<string, unknown> | null
  created_by: number
  created_by_name?: string | null
  created_at: string
  updated_at: string
}

/** 通用任务子项（job_item） */
export interface JobItem {
  item_id: number
  job_id: number
  /** 目标类型：resource（资源导入/批量改价） */
  target_type?: string
  /** 目标键：导入为 row:<N> / zip:<path> / resource:<id>；批量改价为 resource:<id> */
  target_key?: string
  /** CSV 行号/批量项序号（从 1 开始；ZIP 为清单行号） */
  row_no?: number | null
  resource_id?: number | null
  status: JobItemStatus
  retry_count: number
  error_code?: number | null
  error_message?: string | null
  before?: Record<string, unknown> | null
  after?: Record<string, unknown> | null
  created_at: string
  updated_at: string
}

export interface BatchJobDetail {
  job: Job
  items: JobItem[]
}

export interface BatchJobListQuery extends PageQuery {
  sort?: string
  job_type?: JobType | ''
  status?: JobStatus | ''
}
