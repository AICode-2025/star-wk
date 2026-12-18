/**
 * 外链巡检 / 域名白名单接口层
 * 契约：contracts/admin.yaml（待实现，尚未与后端联调）
 * 本文件按契约字段以本地 Mock 实现，后续接入后端时仅替换函数内部为 request()，类型与调用方保持不变。
 */
import { ApiError, type PageResult } from './http'
import { normalizeDomainRule } from '@/utils/link'
import type {
  ImportRetryRequest,
  JobItemStatus,
  JobStatus,
  LinkCheckItem,
  LinkCheckJob,
  LinkCheckJobCreateRequest,
  LinkCheckJobDetail,
  LinkCheckJobListQuery,
  LinkCheckScope,
  LinkCheckSnapshot,
  LinkDomainWhitelist,
  LinkDomainWhitelistUpdateRequest,
} from '@/types'

function clone<T>(value: T): T {
  return JSON.parse(JSON.stringify(value)) as T
}

function delay(ms = 180): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms))
}

function requestId(): string {
  return `req_mock_link_${Date.now().toString(36)}`
}

function fail(status: number, code: number, message: string): never {
  throw new ApiError(code, message, requestId(), status)
}

const SCOPES: LinkCheckScope[] = ['due', 'resources']
const JOB_STATUSES: JobStatus[] = ['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled']
const SORT_FIELDS = ['job_id', 'created_at', 'updated_at']

interface MockLinkResource {
  resource_id: number
  link_status: 'valid' | 'invalid' | 'expired' | 'removed'
  http_status: number | null
  fail_count: number
  checked_at: string | null
}

interface MockStore {
  jobs: LinkCheckJob[]
  items: LinkCheckItem[]
  resources: MockLinkResource[]
  whitelist: LinkDomainWhitelist
  nextJobId: number
  nextItemId: number
}

function seedStore(): MockStore {
  const t = (day: number, hour: number, minute: number): string =>
    `2026-12-${String(day).padStart(2, '0')}T${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}:00+08:00`

  const resources: MockLinkResource[] = [
    { resource_id: 2301, link_status: 'valid', http_status: 200, fail_count: 0, checked_at: t(16, 3, 0) },
    { resource_id: 2302, link_status: 'invalid', http_status: 404, fail_count: 2, checked_at: t(16, 3, 1) },
    { resource_id: 2303, link_status: 'valid', http_status: 200, fail_count: 0, checked_at: t(16, 3, 2) },
    { resource_id: 2304, link_status: 'valid', http_status: 200, fail_count: 0, checked_at: null },
    { resource_id: 2305, link_status: 'valid', http_status: 302, fail_count: 0, checked_at: t(16, 3, 4) },
  ]

  const jobs: LinkCheckJob[] = [
    {
      job_id: 3102,
      job_type: 'link_check',
      scope: 'resources',
      status: 'partial_failed',
      total_count: 4,
      success_count: 2,
      failed_count: 2,
      invalid_count: 1,
      created_by: 1,
      created_at: t(17, 3, 0),
      updated_at: t(17, 3, 2),
    },
    {
      job_id: 3101,
      job_type: 'link_check',
      scope: 'due',
      status: 'success',
      total_count: 3,
      success_count: 3,
      failed_count: 0,
      invalid_count: 0,
      created_by: 1,
      created_at: t(16, 3, 0),
      updated_at: t(16, 3, 1),
    },
    {
      job_id: 3100,
      job_type: 'link_check',
      scope: 'due',
      status: 'running',
      total_count: 2,
      success_count: 1,
      failed_count: 0,
      invalid_count: 0,
      created_by: 2,
      created_at: t(17, 12, 0),
      updated_at: t(17, 12, 1),
    },
  ]

  const items: LinkCheckItem[] = []
  const base3102 = t(17, 3, 0)

  // 3102：2 成功 / 2 失败（其中 2302 判 invalid）
  items.push(
    {
      item_id: 72001,
      job_id: 3102,
      resource_id: 2301,
      status: 'success',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: { link_status: 'valid', http_status: 200, fail_count: 0, checked_at: t(16, 3, 0), duration_ms: 156, error: null },
      after: { link_status: 'valid', http_status: 200, fail_count: 0, checked_at: base3102, duration_ms: 182, error: null },
      created_at: base3102,
      updated_at: t(17, 3, 1),
    },
    {
      item_id: 72002,
      job_id: 3102,
      resource_id: 2302,
      status: 'failed',
      retry_count: 0,
      error_code: 42202,
      error_message: '连续 2 次检查失败，判定为 invalid（已脱敏）',
      before: { link_status: 'valid', http_status: 200, fail_count: 0, checked_at: t(16, 3, 1), duration_ms: 210, error: null },
      after: { link_status: 'invalid', http_status: 404, fail_count: 2, checked_at: base3102, duration_ms: 1120, error: 'HTTP 404（已脱敏）' },
      created_at: base3102,
      updated_at: t(17, 3, 1),
    },
    {
      item_id: 72003,
      job_id: 3102,
      resource_id: 2303,
      status: 'success',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: { link_status: 'valid', http_status: 200, fail_count: 0, checked_at: t(16, 3, 2), duration_ms: 140, error: null },
      after: { link_status: 'valid', http_status: 200, fail_count: 0, checked_at: base3102, duration_ms: 165, error: null },
      created_at: base3102,
      updated_at: t(17, 3, 1),
    },
    {
      item_id: 72004,
      job_id: 3102,
      resource_id: 2304,
      status: 'failed',
      retry_count: 2,
      error_code: 50001,
      error_message: '请求超时（已脱敏）',
      before: { link_status: 'valid', http_status: 200, fail_count: 0, checked_at: null, duration_ms: null, error: null },
      after: { link_status: 'valid', http_status: null, fail_count: 1, checked_at: base3102, duration_ms: 5000, error: '请求超时（已脱敏）' },
      created_at: base3102,
      updated_at: t(17, 3, 2),
    },
  )

  // 3101：全部成功
  const base3101 = t(16, 3, 0)
  ;[2301, 2302, 2305].forEach((resourceId, index) => {
    items.push({
      item_id: 72100 + index,
      job_id: 3101,
      resource_id: resourceId,
      status: 'success',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: { link_status: 'valid', http_status: 200, fail_count: 0, checked_at: null, duration_ms: null, error: null },
      after: { link_status: 'valid', http_status: 200, fail_count: 0, checked_at: base3101, duration_ms: 190, error: null },
      created_at: base3101,
      updated_at: t(16, 3, 1),
    })
  })

  // 3100：执行中（1 成功 / 1 待执行）
  const base3100 = t(17, 12, 0)
  items.push(
    {
      item_id: 72200,
      job_id: 3100,
      resource_id: 2301,
      status: 'success',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: { link_status: 'valid', http_status: 200, fail_count: 0, checked_at: t(16, 3, 0), duration_ms: 156, error: null },
      after: { link_status: 'valid', http_status: 200, fail_count: 0, checked_at: base3100, duration_ms: 178, error: null },
      created_at: base3100,
      updated_at: t(17, 12, 1),
    },
    {
      item_id: 72201,
      job_id: 3100,
      resource_id: 2304,
      status: 'pending',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: null,
      after: null,
      created_at: base3100,
      updated_at: base3100,
    },
  )

  return {
    jobs,
    items,
    resources,
    whitelist: {
      key: 'link_domain_whitelist',
      domains: ['pan.baidu.com', '*.aliyundrive.com', 'pan.quark.cn'],
      version: 3,
      updated_at: t(15, 14, 20),
    },
    nextJobId: 3110,
    nextItemId: 73001,
  }
}

const store = seedStore()

function nowIso(): string {
  return new Date().toISOString()
}

function findJob(jobId: number): LinkCheckJob {
  const job = store.jobs.find((entry) => entry.job_id === jobId)
  if (!job) fail(404, 40401, '外链巡检任务不存在或类型不符')
  return job
}

function parseSort(
  sort: string | undefined,
  fallbackField: string,
  fallbackOrder: 'asc' | 'desc',
): { field: string; order: 'asc' | 'desc' } {
  if (!sort) return { field: fallbackField, order: fallbackOrder }
  const [field, order] = sort.split(':')
  if (!field || !SORT_FIELDS.includes(field) || (order !== 'asc' && order !== 'desc')) {
    fail(422, 40001, `排序参数非法：${sort}`)
  }
  return { field, order }
}

function sortRecords<T extends object>(records: T[], field: string, order: 'asc' | 'desc'): T[] {
  const factor = order === 'asc' ? 1 : -1
  return [...records].sort((a, b) => {
    const left = (a as Record<string, unknown>)[field]
    const right = (b as Record<string, unknown>)[field]
    if (left === right) return 0
    if (left === undefined || left === null) return 1
    if (right === undefined || right === null) return -1
    const leftValue = typeof left === 'number' ? left : String(left)
    const rightValue = typeof right === 'number' ? right : String(right)
    if (leftValue === rightValue) return 0
    return leftValue > rightValue ? factor : -factor
  })
}

function paginate<T>(records: T[], page = 1, pageSize = 20): PageResult<T> {
  const safePage = Math.max(1, Math.floor(page))
  const safeSize = Math.min(100, Math.max(1, Math.floor(pageSize)))
  const start = (safePage - 1) * safeSize
  return {
    list: clone(records.slice(start, start + safeSize)),
    total: records.length,
    page: safePage,
    page_size: safeSize,
  }
}

function buildDetail(jobId: number): LinkCheckJobDetail {
  const job = findJob(jobId)
  const items = sortRecords(
    store.items.filter((item) => item.job_id === jobId),
    'item_id',
    'asc',
  ).slice(0, 500)
  return clone({ job, items })
}

function snapshotFor(resource: MockLinkResource): LinkCheckSnapshot {
  return {
    link_status: resource.link_status,
    http_status: resource.http_status,
    fail_count: resource.fail_count,
    checked_at: resource.checked_at,
    duration_ms: 190,
    error: null,
  }
}

/** GET /link-checks — 外链巡检任务列表（默认 job_id:desc） */
export async function listLinkCheckJobs(
  query: LinkCheckJobListQuery = {},
): Promise<PageResult<LinkCheckJob>> {
  await delay()
  const { field, order } = parseSort(query.sort, 'job_id', 'desc')
  if (query.status && !JOB_STATUSES.includes(query.status)) {
    fail(422, 40002, `状态枚举非法：${query.status}`)
  }
  const createdFrom = query.created_from ? Date.parse(query.created_from) : null
  const createdTo = query.created_to ? Date.parse(query.created_to) : null
  if (query.created_from && (createdFrom === null || Number.isNaN(createdFrom))) {
    fail(422, 40001, 'created_from 时间格式非法')
  }
  if (query.created_to && (createdTo === null || Number.isNaN(createdTo))) {
    fail(422, 40001, 'created_to 时间格式非法')
  }

  const filtered = store.jobs.filter((job) => {
    if (query.status && job.status !== query.status) return false
    const createdAt = Date.parse(job.created_at)
    if (createdFrom !== null && !Number.isNaN(createdFrom) && createdAt < createdFrom) return false
    if (createdTo !== null && !Number.isNaN(createdTo) && createdAt > createdTo) return false
    return true
  })
  return paginate(sortRecords(filtered, field, order), query.page, query.page_size)
}

/** POST /link-checks — 触发外链巡检任务 */
export async function createLinkCheckJob(
  payload: LinkCheckJobCreateRequest,
): Promise<LinkCheckJobDetail> {
  await delay(240)
  if (payload.scope !== undefined && !SCOPES.includes(payload.scope)) {
    fail(422, 40002, `巡检范围枚举非法：${String(payload.scope)}`)
  }
  const scope: LinkCheckScope = payload.scope ?? 'due'
  if (payload.reason && payload.reason.length > 255) {
    fail(422, 40001, 'reason 长度不能超过 255')
  }
  const limit = payload.limit ?? 200
  if (scope === 'due' && (!Number.isInteger(limit) || limit < 1 || limit > 500)) {
    fail(422, 40001, 'limit 须为 1..500 的整数')
  }

  let targetIds: number[] = []
  if (scope === 'resources') {
    const ids = payload.resource_ids
    if (!Array.isArray(ids) || ids.length === 0) {
      fail(422, 40001, 'scope=resources 时必须提供 resource_ids（1..200）')
    }
    if (ids.length > 200) fail(422, 40001, 'resource_ids 最多 200 个')
    if (new Set(ids).size !== ids.length) fail(422, 40001, 'resource_ids 不能重复')
    for (const id of ids) {
      if (!Number.isInteger(id) || id < 1) fail(422, 40001, `resource_ids 包含非法 ID：${String(id)}`)
      const resource = store.resources.find((entry) => entry.resource_id === id)
      if (!resource) fail(422, 40001, `资源 #${id} 不存在或非 link_only 外链资源`)
    }
    targetIds = [...ids]
  } else {
    targetIds = [...store.resources]
      .sort((a, b) => {
        if (!a.checked_at && b.checked_at) return -1
        if (a.checked_at && !b.checked_at) return 1
        return String(a.checked_at ?? '').localeCompare(String(b.checked_at ?? ''))
      })
      .slice(0, limit)
      .map((entry) => entry.resource_id)
  }

  const timestamp = nowIso()
  const jobId = store.nextJobId
  store.nextJobId += 1
  const job: LinkCheckJob = {
    job_id: jobId,
    job_type: 'link_check',
    scope,
    status: 'pending',
    total_count: targetIds.length,
    success_count: 0,
    failed_count: 0,
    invalid_count: 0,
    created_by: 1,
    created_at: timestamp,
    updated_at: timestamp,
  }
  store.jobs.unshift(job)

  for (const resourceId of targetIds) {
    const resource = store.resources.find((entry) => entry.resource_id === resourceId)
    store.items.push({
      item_id: store.nextItemId,
      job_id: jobId,
      resource_id: resourceId,
      status: 'pending',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: resource ? snapshotFor(resource) : null,
      after: null,
      created_at: timestamp,
      updated_at: timestamp,
    })
    store.nextItemId += 1
  }

  return buildDetail(jobId)
}

/** GET /link-checks/{job_id} — 巡检任务详情（含结果子项 ≤500） */
export async function getLinkCheckJob(jobId: number): Promise<LinkCheckJobDetail> {
  await delay()
  if (!Number.isInteger(jobId) || jobId < 1) fail(404, 40401, '外链巡检任务不存在或类型不符')
  return buildDetail(jobId)
}

/** POST /link-checks/{job_id}/retry-failed — 仅重试 failed 子项（上限 3；confirm=true 必填） */
export async function retryLinkCheckFailed(
  jobId: number,
  payload: ImportRetryRequest,
): Promise<LinkCheckJobDetail> {
  await delay(240)
  if (payload.confirm !== true) fail(422, 40001, '必须确认后重试（confirm=true）')
  if (payload.reason && payload.reason.length > 255) {
    fail(422, 40001, 'reason 长度不能超过 255')
  }
  const job = findJob(jobId)
  const jobItems = store.items.filter((item) => item.job_id === jobId)
  const failedItems = jobItems.filter((item) => item.status === 'failed')
  if (failedItems.length === 0) fail(409, 40902, '没有可重试的失败项')

  let targets = failedItems
  if (payload.item_ids && payload.item_ids.length > 0) {
    const uniqueIds = new Set(payload.item_ids)
    for (const itemId of uniqueIds) {
      const target = jobItems.find((item) => item.item_id === itemId)
      if (!target || target.status !== 'failed') {
        fail(422, 40001, `item_ids 包含非失败子项：${itemId}`)
      }
    }
    targets = failedItems.filter((item) => uniqueIds.has(item.item_id))
  }
  if (targets.some((item) => item.retry_count >= 3)) {
    fail(409, 40902, '存在已达重试上限（3 次）的失败项')
  }

  const timestamp = nowIso()
  for (const item of targets) {
    item.retry_count += 1
    item.status = 'success'
    item.error_code = null
    item.error_message = null
    item.after = {
      link_status: 'valid',
      http_status: 200,
      fail_count: 0,
      checked_at: timestamp,
      duration_ms: 210,
      error: null,
    }
    item.updated_at = timestamp
    const resource = store.resources.find((entry) => entry.resource_id === item.resource_id)
    if (resource) {
      resource.link_status = 'valid'
      resource.http_status = 200
      resource.fail_count = 0
      resource.checked_at = timestamp
    }
  }

  const failedLeft = jobItems.filter((item) => item.status === 'failed').length
  const successCount = jobItems.filter((item) => item.status === 'success').length
  job.failed_count = failedLeft
  job.success_count = successCount
  job.invalid_count = jobItems.filter((item) => item.after?.link_status === 'invalid').length
  job.status = failedLeft === 0 ? 'success' : successCount > 0 ? 'partial_failed' : 'failed'
  job.updated_at = timestamp

  return buildDetail(jobId)
}

/** GET /settings/link-domain-whitelist — 读取外链域名白名单 */
export async function getLinkDomainWhitelist(): Promise<LinkDomainWhitelist> {
  await delay(120)
  return clone(store.whitelist)
}

/** PATCH /settings/link-domain-whitelist — 全量替换（二次确认 + 乐观锁 + version 递增） */
export async function updateLinkDomainWhitelist(
  payload: LinkDomainWhitelistUpdateRequest,
): Promise<LinkDomainWhitelist> {
  await delay(240)
  if (payload.confirm !== true) fail(422, 40001, '必须二次确认（confirm=true）')
  if (!Array.isArray(payload.domains)) fail(422, 40001, 'domains 必须为字符串数组')
  if (payload.domains.length > 200) fail(422, 40001, 'domains 最多 200 条')
  if (payload.reason && payload.reason.length > 255) fail(422, 40001, 'reason 长度不能超过 255')

  const normalized: string[] = []
  for (const raw of payload.domains) {
    if (typeof raw !== 'string') fail(422, 40001, 'domains 必须为字符串数组')
    const text = raw.trim()
    if (text.length < 1 || text.length > 255) {
      fail(422, 40001, `域名规则长度须为 1..255：${text}`)
    }
    const checked = normalizeDomainRule(text)
    if (!checked.ok) fail(422, 40001, checked.message)
    if (!normalized.includes(checked.rule)) normalized.push(checked.rule)
  }

  if (payload.expected_version !== undefined) {
    if (!Number.isInteger(payload.expected_version) || payload.expected_version < 1) {
      fail(422, 40001, 'expected_version 须为不小于 1 的整数')
    }
    if (payload.expected_version !== store.whitelist.version) {
      fail(409, 40902, '白名单版本已变更，请刷新后重试')
    }
  }

  store.whitelist = {
    key: 'link_domain_whitelist',
    domains: normalized,
    version: store.whitelist.version + 1,
    updated_at: nowIso(),
  }
  return clone(store.whitelist)
}

export function isLinkCheckItemRetryable(status: JobItemStatus, retryCount: number): boolean {
  return status === 'failed' && retryCount < 3
}
