/**
 * 资源导入接口层
 * 契约：contracts/admin.yaml
 * 现状：后端 /imports 接口待实现，尚未联调；本文件按契约字段以本地 Mock 实现，
 *       后续接入后端时仅替换函数内部为 request()，类型与调用方保持不变。
 */
import { ApiError, type PageResult } from './http'
import type {
  ImportCancelRequest,
  ImportFormat,
  ImportItem,
  ImportItemListQuery,
  ImportJob,
  ImportJobCreateRequest,
  ImportJobDetail,
  ImportJobListQuery,
  ImportRetryRequest,
  JobItemStatus,
  JobStatus,
  MockImportUploadResult,
} from '@/types/import'

function clone<T>(value: T): T {
  return JSON.parse(JSON.stringify(value)) as T
}

function delay(ms = 180): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms))
}

function requestId(): string {
  return `req_mock_${Date.now().toString(36)}`
}

function fail(status: number, code: number, message: string): never {
  throw new ApiError(code, message, requestId(), status)
}

const JOB_STATUSES: JobStatus[] = ['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled']
const ITEM_STATUSES: JobItemStatus[] = ['pending', 'running', 'success', 'failed', 'skipped']
const SORT_FIELDS = ['job_id', 'created_at', 'updated_at']
const ITEM_SORT_FIELDS = ['item_id', 'created_at', 'updated_at']

interface MockStore {
  jobs: ImportJob[]
  items: ImportItem[]
  uploads: Map<number, MockImportUploadResult>
  nextJobId: number
  nextItemId: number
  nextResourceId: number
  nextUploadId: number
  idempotency: Map<string, { body: string; jobId: number }>
}

function seedStore(): MockStore {
  const t = (day: number, hour: number, minute: number): string =>
    `2026-12-${String(day).padStart(2, '0')}T${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}:00+08:00`

  const jobs: ImportJob[] = [
    {
      job_id: 1042,
      job_type: 'resource_import',
      format: 'csv',
      status: 'pending',
      total_count: 6,
      success_count: 0,
      failed_count: 0,
      skipped_count: 0,
      source: {
        filename: '2026-12-资源批次.csv',
        upload_id: 9012,
        dry_run: false,
        dedupe_policy: 'skip',
      },
      created_by: 1,
      created_by_name: '管理员',
      created_at: t(17, 9, 12),
      updated_at: t(17, 9, 12),
    },
    {
      job_id: 1041,
      job_type: 'resource_import',
      format: 'zip',
      status: 'partial_failed',
      total_count: 8,
      success_count: 5,
      failed_count: 2,
      skipped_count: 1,
      source: {
        filename: '源码包合集-12月.zip',
        upload_id: 9011,
        dry_run: false,
        dedupe_policy: 'skip',
        manifest_path: 'manifest.csv',
      },
      created_by: 2,
      created_by_name: '内容编辑',
      created_at: t(16, 18, 40),
      updated_at: t(16, 18, 47),
    },
    {
      job_id: 1038,
      job_type: 'resource_import',
      format: 'csv',
      status: 'success',
      total_count: 12,
      success_count: 10,
      failed_count: 0,
      skipped_count: 2,
      source: {
        filename: '信息差-第49周.csv',
        upload_id: 9005,
        dry_run: false,
        dedupe_policy: 'update',
      },
      created_by: 1,
      created_by_name: '管理员',
      created_at: t(15, 14, 5),
      updated_at: t(15, 14, 9),
    },
    {
      job_id: 1035,
      job_type: 'resource_import',
      format: 'zip',
      status: 'failed',
      total_count: 4,
      success_count: 0,
      failed_count: 3,
      skipped_count: 1,
      source: {
        filename: '拆解素材-含外链.zip',
        upload_id: 8998,
        dry_run: true,
        dedupe_policy: 'skip',
        manifest_path: 'manifest.csv',
      },
      created_by: 2,
      created_by_name: '内容编辑',
      created_at: t(14, 11, 20),
      updated_at: t(14, 11, 24),
    },
    {
      job_id: 1029,
      job_type: 'resource_import',
      format: 'csv',
      status: 'cancelled',
      total_count: 5,
      success_count: 0,
      failed_count: 0,
      skipped_count: 5,
      source: {
        filename: '待核对批次.csv',
        upload_id: 8981,
        dry_run: false,
        dedupe_policy: 'skip',
      },
      created_by: 1,
      created_by_name: '管理员',
      created_at: t(12, 16, 30),
      updated_at: t(12, 16, 31),
    },
  ]

  const items: ImportItem[] = []

  // 1041：部分失败（5 成功 / 2 失败 / 1 跳过）
  const job1041Keys = [
    'row:2',
    'row:3',
    'row:4',
    'row:5',
    'row:6',
    'row:7',
    'row:8',
    'row:9',
  ]
  job1041Keys.forEach((key, index) => {
    const rowNo = index + 2
    if (rowNo === 4 || rowNo === 8) {
      items.push({
        item_id: 50000 + rowNo,
        job_id: 1041,
        target_type: 'resource',
        target_key: key,
        row_no: rowNo,
        resource_id: null,
        status: 'failed',
        retry_count: rowNo === 8 ? 3 : 0,
        error_code: rowNo === 4 ? 42210 : 40901,
        error_message: rowNo === 4 ? '标题不能为空，校验未通过' : '外链域名不在白名单内',
        before: {
          row: rowNo,
          title: rowNo === 4 ? '' : '某项目拆解',
          storage_kind: 'link_only',
          source_url: 'https://example.com/item/' + rowNo,
        },
        after: null,
        created_at: t(16, 18, 40),
        updated_at: t(16, 18, 44),
      })
      return
    }
    if (rowNo === 6) {
      items.push({
        item_id: 50000 + rowNo,
        job_id: 1041,
        target_type: 'resource',
        target_key: key,
        row_no: rowNo,
        resource_id: null,
        status: 'skipped',
        retry_count: 0,
        error_code: null,
        error_message: null,
        before: { row: rowNo, dedupe_hit: true, matched_resource_id: 2301 },
        after: { dedupe_hit: true, action: 'skip' },
        created_at: t(16, 18, 40),
        updated_at: t(16, 18, 43),
      })
      return
    }
    items.push({
      item_id: 50000 + rowNo,
      job_id: 1041,
      target_type: 'resource',
      target_key: key,
      row_no: rowNo,
      resource_id: 2400 + rowNo,
      status: 'success',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: { row: rowNo, title: `拆解素材 ${rowNo}` },
      after: { resource_id: 2400 + rowNo, status: 'draft', dry_run: false, dedupe_hit: false },
      created_at: t(16, 18, 40),
      updated_at: t(16, 18, 43),
    })
  })

  // 1042：pending（6 条待执行）
  for (let i = 0; i < 6; i += 1) {
    const rowNo = i + 2
    items.push({
      item_id: 51000 + rowNo,
      job_id: 1042,
      target_type: 'resource',
      target_key: `row:${rowNo}`,
      row_no: rowNo,
      resource_id: null,
      status: 'pending',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: { row: rowNo, title: `待导入资源 ${rowNo}` },
      after: null,
      created_at: t(17, 9, 12),
      updated_at: t(17, 9, 12),
    })
  }

  // 1038：全部成功（10 成功 / 2 跳过）
  for (let i = 0; i < 12; i += 1) {
    const rowNo = i + 2
    const skipped = rowNo === 5 || rowNo === 9
    items.push({
      item_id: 52000 + rowNo,
      job_id: 1038,
      target_type: 'resource',
      target_key: `row:${rowNo}`,
      row_no: rowNo,
      resource_id: skipped ? null : 2200 + rowNo,
      status: skipped ? 'skipped' : 'success',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: { row: rowNo },
      after: skipped ? { dedupe_hit: true, action: 'skip' } : { resource_id: 2200 + rowNo, status: 'draft' },
      created_at: t(15, 14, 5),
      updated_at: t(15, 14, 9),
    })
  }

  // 1035：全部失败（3 失败 / 1 跳过）
  const failedRows = [2, 3, 4]
  failedRows.forEach((rowNo) => {
    items.push({
      item_id: 53000 + rowNo,
      job_id: 1035,
      target_type: 'resource',
      target_key: `zip:${rowNo.toString(16).padStart(4, '0')}`,
      row_no: rowNo,
      resource_id: null,
      status: 'failed',
      retry_count: rowNo === 4 ? 1 : 0,
      error_code: rowNo === 4 ? 40001 : 42210,
      error_message: rowNo === 4 ? 'manifest 内相对路径非法（路径穿越）' : '缺少 manifest.csv 声明的文件',
      before: { row: rowNo, manifest_path: 'manifest.csv' },
      after: null,
      created_at: t(14, 11, 20),
      updated_at: t(14, 11, 24),
    })
  })
  items.push({
    item_id: 53005,
    job_id: 1035,
    target_type: 'resource',
    target_key: 'zip:0005',
    row_no: 5,
    resource_id: null,
    status: 'skipped',
    retry_count: 0,
    error_code: null,
    error_message: null,
    before: { row: 5, dedupe_hit: true },
    after: { dedupe_hit: true, action: 'skip' },
    created_at: t(14, 11, 20),
    updated_at: t(14, 11, 21),
  })

  // 1029：已取消（5 跳过）
  for (let i = 0; i < 5; i += 1) {
    const rowNo = i + 2
    items.push({
      item_id: 54000 + rowNo,
      job_id: 1029,
      target_type: 'resource',
      target_key: `row:${rowNo}`,
      row_no: rowNo,
      resource_id: null,
      status: 'skipped',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: { row: rowNo },
      after: null,
      created_at: t(12, 16, 30),
      updated_at: t(12, 16, 31),
    })
  }

  return {
    jobs,
    items,
    uploads: new Map(),
    nextJobId: 1043,
    nextItemId: 55001,
    nextResourceId: 3001,
    nextUploadId: 9020,
    idempotency: new Map(),
  }
}

const store = seedStore()

function nowIso(): string {
  return new Date().toISOString()
}

function findJob(jobId: number): ImportJob {
  const job = store.jobs.find((entry) => entry.job_id === jobId)
  if (!job) fail(404, 40401, '导入任务不存在')
  return job
}

function parseSort(
  sort: string | undefined,
  whitelist: string[],
  fallbackField: string,
  fallbackOrder: 'asc' | 'desc',
): { field: string; order: 'asc' | 'desc' } {
  if (!sort) return { field: fallbackField, order: fallbackOrder }
  const [field, order] = sort.split(':')
  if (!field || !whitelist.includes(field) || (order !== 'asc' && order !== 'desc')) {
    fail(422, 40001, `排序参数非法：${sort}`)
  }
  return { field, order }
}

function sortRecords<T extends Record<string, unknown>>(
  records: T[],
  field: string,
  order: 'asc' | 'desc',
): T[] {
  const factor = order === 'asc' ? 1 : -1
  const normalize = (value: unknown): string | number => {
    if (typeof value === 'number') return value
    return String(value ?? '')
  }
  return [...records].sort((a, b) => {
    const left = a[field]
    const right = b[field]
    if (left === right) return 0
    if (left === undefined || left === null) return 1
    if (right === undefined || right === null) return -1
    const leftValue = normalize(left)
    const rightValue = normalize(right)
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

function buildErrorSummary(jobId: number) {
  const map = new Map<string, { error_code: number | null; message?: string; count: number }>()
  for (const item of store.items) {
    if (item.job_id !== jobId || item.status !== 'failed') continue
    const message = item.error_message ?? '未知失败原因'
    const key = `${item.error_code ?? 'null'}|${message}`
    const current = map.get(key)
    if (current) {
      current.count += 1
    } else {
      map.set(key, {
        error_code: item.error_code ?? null,
        message,
        count: 1,
      })
    }
  }
  return [...map.values()]
}

function buildJobDetail(jobId: number): ImportJobDetail {
  const job = findJob(jobId)
  return clone({ job, error_summary: buildErrorSummary(jobId) })
}

/** GET /imports — 导入任务列表（默认 job_id:desc） */
export async function listImportJobs(query: ImportJobListQuery = {}): Promise<PageResult<ImportJob>> {
  await delay()
  const { field, order } = parseSort(query.sort, SORT_FIELDS, 'job_id', 'desc')
  if (query.status && !JOB_STATUSES.includes(query.status)) {
    fail(422, 40002, `状态枚举非法：${query.status}`)
  }
  if (query.format && !['csv', 'zip', 'batch'].includes(query.format)) {
    fail(422, 40002, `导入格式非法：${query.format}`)
  }
  const createdFrom = query.created_from ? Date.parse(query.created_from) : null
  const createdTo = query.created_to ? Date.parse(query.created_to) : null

  const filtered = store.jobs.filter((job) => {
    if (query.status && job.status !== query.status) return false
    if (query.format && job.format !== query.format) return false
    const createdAt = Date.parse(job.created_at)
    if (createdFrom !== null && createdAt < createdFrom) return false
    if (createdTo !== null && createdAt > createdTo) return false
    return true
  })

  const sorted = sortRecords(filtered as unknown as Record<string, unknown>[], field, order) as unknown as ImportJob[]
  return paginate(sorted, query.page, query.page_size)
}

/** GET /imports/{job_id} — 任务详情 + 失败原因聚合 */
export async function getImportJob(jobId: number): Promise<ImportJobDetail> {
  await delay()
  if (!Number.isInteger(jobId) || jobId < 1) fail(404, 40401, '导入任务不存在')
  return buildJobDetail(jobId)
}

/** GET /imports/{job_id}/items — 逐条结果（默认 item_id:asc） */
export async function listImportItems(
  jobId: number,
  query: ImportItemListQuery = {},
): Promise<PageResult<ImportItem>> {
  await delay()
  findJob(jobId)
  const { field, order } = parseSort(query.sort, ITEM_SORT_FIELDS, 'item_id', 'asc')
  if (query.status && !ITEM_STATUSES.includes(query.status)) {
    fail(422, 40002, `子项状态非法：${query.status}`)
  }
  const keyword = query.keyword?.trim().toLowerCase()

  const filtered = store.items.filter((item) => {
    if (item.job_id !== jobId) return false
    if (query.status && item.status !== query.status) return false
    if (keyword && !item.target_key.toLowerCase().includes(keyword)) return false
    return true
  })

  const sorted = sortRecords(filtered as unknown as Record<string, unknown>[], field, order) as unknown as ImportItem[]
  return paginate(sorted, query.page, query.page_size)
}

/** POST /imports — 创建导入任务（csv/zip 需 ready upload_id；支持 Idempotency-Key） */
export async function createImportJob(
  payload: ImportJobCreateRequest,
  idempotencyKey?: string,
): Promise<ImportJobDetail> {
  await delay(260)
  if (!['csv', 'zip', 'batch'].includes(payload.format)) {
    fail(422, 40002, `导入格式非法：${String(payload.format)}`)
  }
  if ((payload.format === 'csv' || payload.format === 'zip') && !payload.upload_id) {
    fail(422, 40001, 'csv/zip 导入必须提供 upload_id')
  }

  const body = JSON.stringify(payload)
  if (idempotencyKey) {
    const existing = store.idempotency.get(idempotencyKey)
    if (existing) {
      if (existing.body !== body) fail(409, 40901, '幂等键冲突：请求体不一致')
      return buildJobDetail(existing.jobId)
    }
  }

  const upload = payload.upload_id ? store.uploads.get(payload.upload_id) : undefined
  const totalCount = payload.format === 'batch' ? (payload.items?.length ?? 0) : (upload?.row_count ?? 0)
  const timestamp = nowIso()
  const jobId = store.nextJobId
  store.nextJobId += 1

  if (payload.format === 'zip' && payload.manifest_path) {
    if (payload.manifest_path.startsWith('/') || payload.manifest_path.includes('..')) {
      fail(422, 40001, 'manifest_path 禁止绝对路径或路径穿越')
    }
  }

  const job: ImportJob = {
    job_id: jobId,
    job_type: 'resource_import',
    format: payload.format,
    status: 'pending',
    total_count: totalCount,
    success_count: 0,
    failed_count: 0,
    skipped_count: 0,
    source: {
      ...(upload ? { filename: upload.filename, upload_id: upload.upload_id } : {}),
      dry_run: payload.dry_run ?? false,
      dedupe_policy: payload.dedupe_policy ?? 'skip',
      ...(payload.format === 'zip' ? { manifest_path: payload.manifest_path || 'manifest.csv' } : {}),
    },
    created_by: 1,
    created_by_name: '管理员',
    created_at: timestamp,
    updated_at: timestamp,
  }
  store.jobs.push(job)

  const count = Math.max(0, totalCount)
  for (let index = 0; index < count; index += 1) {
    const rowNo = index + 1
    store.items.push({
      item_id: store.nextItemId,
      job_id: jobId,
      target_type: 'resource',
      target_key: payload.format === 'zip' ? `zip:${rowNo.toString(16).padStart(4, '0')}` : `row:${rowNo}`,
      row_no: rowNo,
      resource_id: null,
      status: 'pending',
      retry_count: 0,
      error_code: null,
      error_message: null,
      before: null,
      after: null,
      created_at: timestamp,
      updated_at: timestamp,
    })
    store.nextItemId += 1
  }

  if (idempotencyKey) {
    store.idempotency.set(idempotencyKey, { body, jobId })
  }
  return buildJobDetail(jobId)
}

/** POST /imports/{job_id}/retry-failed — 仅重试 failed 子项（上限 3；confirm=true 必填） */
export async function retryImportFailed(
  jobId: number,
  payload: ImportRetryRequest,
): Promise<ImportJobDetail> {
  await delay(260)
  if (payload.confirm !== true) fail(422, 40001, '必须确认后重试（confirm=true）')
  const job = findJob(jobId)
  if (job.status !== 'failed' && job.status !== 'partial_failed') {
    fail(409, 40902, '仅失败或部分失败任务可重试')
  }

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
    item.resource_id = store.nextResourceId
    item.after = {
      resource_id: store.nextResourceId,
      status: 'draft',
      dry_run: job.source?.dry_run ?? false,
      dedupe_hit: false,
      retried_from_item_id: item.item_id,
    }
    item.updated_at = timestamp
    store.nextResourceId += 1
  }

  const failedLeft = store.items.filter((item) => item.job_id === jobId && item.status === 'failed').length
  const successCount = store.items.filter((item) => item.job_id === jobId && item.status === 'success').length
  const skippedCount = store.items.filter((item) => item.job_id === jobId && item.status === 'skipped').length
  job.failed_count = failedLeft
  job.success_count = successCount
  job.skipped_count = skippedCount
  job.status = failedLeft === 0 ? 'success' : successCount > 0 ? 'partial_failed' : 'failed'
  job.updated_at = timestamp

  return buildJobDetail(jobId)
}

/** POST /imports/{job_id}/cancel — 取消 pending/running 任务（confirm=true 必填） */
export async function cancelImportJob(jobId: number, payload: ImportCancelRequest): Promise<ImportJob> {
  await delay(220)
  if (payload.confirm !== true) fail(422, 40001, '必须确认后取消（confirm=true）')
  const job = findJob(jobId)
  if (job.status !== 'pending' && job.status !== 'running') {
    fail(409, 40902, '任务已处于终态，无法取消')
  }
  const timestamp = nowIso()
  const jobItems = store.items.filter((item) => item.job_id === jobId)
  for (const item of jobItems) {
    if (item.status === 'pending') {
      item.status = 'skipped'
      item.updated_at = timestamp
    }
    // running 子项按契约「已开始子项完成后置 cancelled」；Mock 不模拟 worker 完成态
  }
  job.status = 'cancelled'
  job.skipped_count = jobItems.filter((item) => item.status === 'skipped').length
  job.updated_at = timestamp
  return clone(job)
}

/**
 * 本地 Mock 上传入口（仅用于新建导入页演示）
 * 真实链路：POST /uploads/signature（purpose=resource_import）→ 直传 COS → POST /uploads/callback 置 ready → 取 upload_id。
 * 本函数不发起网络请求、不读取真实密钥；仅校验扩展名并生成 Mock upload_id。
 */
export async function mockUploadImportSource(
  file: File,
  format: 'csv' | 'zip',
  onProgress?: (percent: number) => void,
): Promise<MockImportUploadResult> {
  const lowerName = file.name.toLowerCase()
  const expectedExt = format === 'csv' ? '.csv' : '.zip'
  if (!lowerName.endsWith(expectedExt)) {
    fail(422, 40001, `文件格式不匹配：${format.toUpperCase()} 需上传 ${expectedExt} 文件`)
  }
  if (file.size === 0) {
    fail(422, 40001, '文件内容为空')
  }

  for (const step of [20, 45, 70, 90, 100]) {
    await delay(90)
    onProgress?.(step)
  }

  let rowCount = 8
  if (format === 'csv') {
    try {
      const text = await file.text()
      const lines = text.split(/\r?\n/).filter((line) => line.trim().length > 0)
      rowCount = Math.max(0, lines.length - 1)
    } catch {
      rowCount = 0
    }
  }

  const uploadId = store.nextUploadId
  store.nextUploadId += 1
  const result: MockImportUploadResult = {
    upload_id: uploadId,
    filename: file.name,
    format,
    size_bytes: file.size,
    row_count: rowCount,
  }
  store.uploads.set(uploadId, result)
  return clone(result)
}

/** 供页面展示枚举，不参与业务请求 */
export const IMPORT_FORMAT_OPTIONS: { value: ImportFormat; label: string }[] = [
  { value: 'csv', label: 'CSV 表格' },
  { value: 'zip', label: 'ZIP 压缩包' },
]
