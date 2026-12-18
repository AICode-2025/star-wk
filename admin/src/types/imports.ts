/**
 * 资源导入类型，字段口径对齐 contracts/admin.yaml
 * 相关路径：/imports、/imports/backlog、/imports/{job_id}、/imports/{job_id}/items、
 *          /imports/{job_id}/retry-failed、/imports/{job_id}/cancel
 * 相关权限：resource.import
 */

import type { PageQuery } from '@/api/http'
import type { Job, JobItemStatus, JobStatus, Resource } from './resource'

/** 资源导入格式 */
export type ImportFormat = 'csv' | 'zip' | 'batch'

/** 导入去重策略（草案默认） */
export type ImportDedupePolicy = 'skip' | 'update' | 'create'

/** 创建资源导入任务请求 */
export interface ImportJobCreateRequest {
  format: ImportFormat
  /** ready upload_record.upload_id；format=csv|zip 必填 */
  upload_id?: number
  /** format=batch 时的批量资源草稿（1..200 条） */
  items?: Partial<Resource>[]
  /** format=zip 时清单文件相对路径，默认 manifest.csv */
  manifest_path?: string
  /** 仅校验不落资源，默认 false */
  dry_run?: boolean
  dedupe_policy?: ImportDedupePolicy
  reason?: string
}

/** 失败原因聚合 */
export interface ImportErrorSummary {
  /** 失败业务码，如 40001/42210/40901；未知为 null */
  error_code: number | null
  message: string
  count: number
}

/** 导入积压分类型统计 */
export interface ImportBacklogByType {
  job_type: Job['job_type']
  pending_jobs: number
  running_jobs: number
  queued_items: number
}

/** 导入任务积压与告警状态 */
export interface ImportBacklog {
  sampled_at: string
  backlog_threshold: number
  backlog_exceeded: boolean
  alert_active: boolean
  pending_jobs: number
  running_jobs: number
  queued_items: number
  failed_jobs_24h: number
  oldest_pending_at: string | null
  oldest_pending_age_seconds: number | null
  by_type: ImportBacklogByType[]
  threshold_setting_key: string
}

/** 导入任务详情（任务摘要 + 失败原因聚合） */
export interface ImportJobDetail {
  job: Job
  error_summary: ImportErrorSummary[]
}

/** 重试导入失败项 */
export interface ImportRetryRequest {
  confirm: boolean
  /** 可选指定失败子项 ID（省略表示全部失败项；包含非失败项返回 422） */
  item_ids?: number[]
  reason?: string
}

/** 取消导入任务 */
export interface ImportCancelRequest {
  confirm: boolean
  reason?: string
}

/** 导入任务列表查询 */
export interface ImportJobListQuery extends PageQuery {
  sort?: string
  status?: JobStatus | ''
  format?: ImportFormat | ''
  created_from?: string
  created_to?: string
}

/** 导入子项分页查询 */
export interface ImportItemListQuery extends PageQuery {
  sort?: string
  status?: JobItemStatus | ''
  keyword?: string
}
