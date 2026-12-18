/**
 * 网盘检测类型，字段口径对齐 contracts/admin.yaml
 * 相关路径：/netdisk-checks、/netdisk-checks/{job_id}、/netdisk-checks/results、
 *          /netdisk-checks/results/{result_id}/recheck、/netdisk-checks/results/{result_id}/mark
 * 相关权限：link.manage
 */

import type { PageQuery } from '@/api/http'
import type { JobItemStatus, JobStatus, JobType } from './resource'

/** 本轮受支持的网盘平台（由 resource.extra.link_url 域名映射；历史其他平台按「其他/未知」展示） */
export type NetdiskCheckPlatform = 'baidu' | 'quark'

/** 网盘外链最近检测状态 */
export type NetdiskCheckStatus = 'valid' | 'invalid' | 'password_required' | 'unknown' | 'rate_limited'

/** 检测结果人工处理状态 */
export type NetdiskCheckHandleStatus = 'pending' | 'ignored' | 'offlined'

/** 检测范围：due 按最近检测时间轮转；resources 显式指定 resource_ids */
export type NetdiskCheckScope = 'due' | 'resources'

/** 子项跳过原因（job_item.status=skipped） */
export type NetdiskCheckSkipReason = 'unsupported_domain' | 'missing_link' | 'invalid_url'

/** 创建网盘检测任务请求（NetdiskCheckTaskCreateRequest） */
export interface NetdiskCheckTaskCreateRequest {
  scope?: NetdiskCheckScope
  /** scope=resources 必填；1..200 去重，仅允许 storage_kind=link_only 资源 */
  resource_ids?: number[]
  /** scope=due 单次最多检测资源数，1..500，默认 200 */
  limit?: number
  /** 任务备注（写入审计，脱敏） */
  reason?: string
}

/** 网盘检测任务摘要（NetdiskCheckTask，复用 job，job_type=netdisk_check） */
export interface NetdiskCheckTask {
  job_id: number
  job_type: JobType
  scope: NetdiskCheckScope
  status: JobStatus
  total_count: number
  /** 完成检测并写入结果的子项数（含 5 种状态） */
  success_count: number
  /** 执行异常失败的子项数（不含 skipped 与已分类的 unknown/rate_limited） */
  failed_count: number
  skipped_count: number
  valid_count: number
  invalid_count: number
  password_required_count: number
  unknown_count: number
  rate_limited_count: number
  created_by: number
  created_at: string
  updated_at: string
}

/** 网盘检测任务逐资源子项（NetdiskCheckTaskItem；不含原始 URL/提取码） */
export interface NetdiskCheckTaskItem {
  item_id: number
  job_id: number
  resource_id: number
  platform?: NetdiskCheckPlatform | null
  status: JobItemStatus
  result_id?: number | null
  check_status?: NetdiskCheckStatus | null
  http_status?: number | null
  skip_reason?: NetdiskCheckSkipReason | null
  retry_count: number
  error_code?: number | null
  error_message?: string | null
  created_at: string
  updated_at: string
}

/** 网盘检测任务详情（NetdiskCheckTaskDetail） */
export interface NetdiskCheckTaskDetail {
  job: NetdiskCheckTask
  items: NetdiskCheckTaskItem[]
}

/** 网盘检测结果（NetdiskCheckResult；每资源外链最近一条） */
export interface NetdiskCheckResult {
  result_id: number
  resource_id: number
  /** 外链 host（小写去尾点；非完整 URL） */
  link_host: string
  platform: NetdiskCheckPlatform
  status: NetdiskCheckStatus
  http_status?: number | null
  /** 最近一次 HTTP/适配器错误摘要（脱敏；无错误为空串） */
  error_summary: string
  adapter_version: string
  last_checked_at: string
  last_job_id?: number | null
  last_item_id?: number | null
  handle_status: NetdiskCheckHandleStatus
  handled_by?: number | null
  handled_at?: string | null
  handle_reason: string
  created_at: string
  updated_at: string
}

/** 标记处理 invalid 结果请求（NetdiskCheckResultMarkRequest） */
export interface NetdiskCheckResultMarkRequest {
  action: 'offline' | 'ignore'
  /** 敏感操作二次确认，必须为 true */
  confirm: boolean
  /** 处理备注（可选，写入审计，脱敏） */
  reason?: string
}

/** GET /netdisk-checks 查询参数 */
export interface NetdiskCheckTaskListQuery extends PageQuery {
  sort?: string
  status?: JobStatus | ''
  created_from?: string
  created_to?: string
}

/** GET /netdisk-checks/results 查询参数 */
export interface NetdiskCheckResultListQuery extends PageQuery {
  sort?: string
  status?: NetdiskCheckStatus | ''
  platform?: NetdiskCheckPlatform | ''
  handle_status?: NetdiskCheckHandleStatus | ''
  resource_id?: number
  keyword?: string
  last_checked_from?: string
  last_checked_to?: string
}
