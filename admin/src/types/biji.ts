/**
 * 得到大脑只读导入类型，字段口径对齐 contracts/admin.yaml
 * 相关路径：/biji/imports、/biji/imports/{job_id}、/biji/imports/{job_id}/retry-failed、/biji/quota、
 *          /biji/items/{knowledge_id}/convert、/biji/items/convert-batch
 * 相关权限：integration.manage
 * 边界：只读导入笔记/知识库素材；不存在写回文章/写笔记端点，不作为发布通道。
 */

import type { PageQuery } from '@/api/http'
import type { JobItemStatus, JobStatus } from './resource'
import type { ImportErrorSummary } from './imports'

/** 导入范围：notes（笔记，默认）、knowledge_base（指定知识库） */
export type BijiImportScope = 'notes' | 'knowledge_base'

/** 导入模式：incremental（增量，默认）、full（全量分页拉取） */
export type BijiImportMode = 'incremental' | 'full'

/** 得到大脑导入任务（契约 components.schemas.BijiImportJob） */
export interface BijiImportJob {
  job_id: number
  job_type: 'biji_import'
  scope: BijiImportScope
  mode: BijiImportMode
  status: JobStatus
  total_count: number
  success_count: number
  failed_count: number
  skipped_count?: number
  cursor?: string | null
  created_by: number
  created_at: string
  updated_at: string
}

/** 得到大脑导入子项（契约 components.schemas.BijiImportItem） */
export interface BijiImportItem {
  item_id: number
  job_id: number
  knowledge_id?: number | null
  note_id?: string | null
  title?: string | null
  status: JobItemStatus
  retry_count: number
  error_code?: number | null
  error_message?: string | null
  created_at: string
  updated_at: string
}

/** 得到大脑导入任务详情（契约 components.schemas.BijiImportJobDetail） */
export interface BijiImportJobDetail {
  job: BijiImportJob
  items: BijiImportItem[]
  error_summary: ImportErrorSummary[]
}

/** 创建得到大脑只读导入任务请求（契约 components.schemas.BijiImportJobCreateRequest） */
export interface BijiImportJobCreateRequest {
  scope?: BijiImportScope
  mode?: BijiImportMode
  /** scope=knowledge_base 必填 */
  knowledge_base_id?: string
  directory_id?: string
  cursor?: string
  /** 1..200，默认 100 */
  limit?: number
  dry_run?: boolean
  reason?: string
}

/** GET /biji/imports 查询参数 */
export interface BijiImportJobListQuery extends PageQuery {
  sort?: string
  status?: JobStatus | ''
  scope?: BijiImportScope | ''
}

/** 得到大脑配额只读摘要（契约 components.schemas.BijiQuota） */
export interface BijiQuota {
  available: boolean
  read_limit?: number | null
  read_remaining?: number | null
  reset_at?: string | null
  retry_after_ms?: number | null
  message?: string | null
  fetched_at: string
}

/** 单条素材转资讯草稿结果（契约 components.schemas.BijiConvertResult；落 article，不写 resource） */
export interface BijiConvertResult {
  knowledge_id: number
  article_id: number
  status: 'draft'
}

/** 批量转换请求（契约 components.schemas.BijiConvertBatchRequest） */
export interface BijiConvertBatchRequest {
  /** 1..200 且去重 */
  knowledge_ids: number[]
}

/** 批量转换单条结果（契约 components.schemas.BijiConvertBatchItem） */
export interface BijiConvertBatchItem {
  knowledge_id: number
  success: boolean
  /** 成功时为新建资讯草稿 ID（article.article_id）；失败为 null */
  article_id?: number | null
  /** 成功时固定 draft；失败为 null */
  status?: 'draft' | null
  /** 失败业务码（沿用现有错误码）；成功为 null */
  error_code?: number | null
  /** 失败原因摘要（脱敏）；成功为 null */
  error_message?: string | null
}

/** 批量转换结果（契约 components.schemas.BijiConvertBatchResult） */
export interface BijiConvertBatchResult {
  total: number
  success_count: number
  failed_count: number
  /** 逐条结果（与请求 knowledge_ids 顺序一致） */
  results: BijiConvertBatchItem[]
}
