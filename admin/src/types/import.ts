/**
 * 资源导入类型定义
 * 契约真源：contracts/admin.yaml
 * 仅覆盖最小切片涉及的 /imports 字段，不改名、不猜字段。
 */

export type JobStatus = 'pending' | 'running' | 'success' | 'partial_failed' | 'failed' | 'cancelled'

export type JobItemStatus = 'pending' | 'running' | 'success' | 'failed' | 'skipped'

export type ImportFormat = 'csv' | 'zip' | 'batch'

export type ImportDedupePolicy = 'skip' | 'update' | 'create'

/** ImportJob.source：来自 job.params 的脱敏字段（不返回文件内容或存储 key） */
export interface ImportJobSource {
  filename?: string
  upload_id?: number
  dry_run?: boolean
  dedupe_policy?: ImportDedupePolicy
  manifest_path?: string
  [key: string]: unknown
}

/** ImportJob（契约 components.schemas.ImportJob） */
export interface ImportJob {
  job_id: number
  job_type: 'resource_import'
  format: ImportFormat
  status: JobStatus
  total_count: number
  success_count: number
  failed_count: number
  skipped_count?: number
  source?: ImportJobSource | null
  created_by: number
  created_by_name?: string | null
  created_at: string
  updated_at: string
}

/** ImportErrorSummary */
export interface ImportErrorSummary {
  error_code: number | null
  message?: string
  count: number
}

/** ImportJobDetail */
export interface ImportJobDetail {
  job: ImportJob
  error_summary: ImportErrorSummary[]
}

/** ImportItem（契约 components.schemas.ImportItem） */
export interface ImportItem {
  item_id: number
  job_id: number
  target_type: 'resource'
  target_key: string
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

/** GET /imports 查询参数（status/format/created_from/created_to/page/page_size/sort） */
export interface ImportJobListQuery {
  page?: number
  page_size?: number
  sort?: string
  status?: JobStatus
  format?: ImportFormat
  created_from?: string
  created_to?: string
}

/** GET /imports/{job_id}/items 查询参数 */
export interface ImportItemListQuery {
  page?: number
  page_size?: number
  sort?: string
  status?: JobItemStatus
  keyword?: string
}

/** POST /imports 请求体：ImportJobCreateRequest */
export interface ImportJobCreateRequest {
  format: ImportFormat
  upload_id?: number
  items?: Record<string, unknown>[]
  manifest_path?: string
  dry_run?: boolean
  dedupe_policy?: ImportDedupePolicy
  reason?: string
}

/** POST /imports/{job_id}/retry-failed 请求体：ImportRetryRequest */
export interface ImportRetryRequest {
  confirm: boolean
  item_ids?: number[]
  reason?: string
}

/** POST /imports/{job_id}/cancel 请求体：ImportCancelRequest */
export interface ImportCancelRequest {
  confirm: boolean
  reason?: string
}

/** 本地 Mock 上传入口返回值（对应 ready upload_record，仅前端 Mock） */
export interface MockImportUploadResult {
  upload_id: number
  filename: string
  format: 'csv' | 'zip'
  size_bytes: number
  row_count: number
}
