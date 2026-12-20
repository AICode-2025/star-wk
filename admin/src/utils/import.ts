import type {
  ImportDedupePolicy,
  ImportFormat,
  ImportJob,
  JobItemStatus,
  JobStatus,
} from '@/types/import'

export type StatusTone = 'neutral' | 'info' | 'success' | 'warning' | 'danger'

export const JOB_STATUS_META: Record<JobStatus, { label: string; tone: StatusTone }> = {
  pending: { label: '待执行', tone: 'neutral' },
  running: { label: '执行中', tone: 'info' },
  success: { label: '全部成功', tone: 'success' },
  partial_failed: { label: '部分失败', tone: 'warning' },
  failed: { label: '全部失败', tone: 'danger' },
  cancelled: { label: '已取消', tone: 'neutral' },
}

export const ITEM_STATUS_META: Record<JobItemStatus, { label: string; tone: StatusTone }> = {
  pending: { label: '待执行', tone: 'neutral' },
  running: { label: '执行中', tone: 'info' },
  success: { label: '成功', tone: 'success' },
  failed: { label: '失败', tone: 'danger' },
  skipped: { label: '已跳过', tone: 'neutral' },
}

export const FORMAT_LABEL: Record<ImportFormat, string> = {
  csv: 'CSV',
  zip: 'ZIP',
  batch: '批量',
}

export const DEDUPE_POLICY_LABEL: Record<ImportDedupePolicy, string> = {
  skip: '跳过已存在（skip）',
  update: '更新既有草稿（update）',
  create: '始终新建（create）',
}

export const JOB_STATUS_OPTIONS: { value: JobStatus; label: string }[] = (
  Object.keys(JOB_STATUS_META) as JobStatus[]
).map((value) => ({ value, label: JOB_STATUS_META[value].label }))

export const ITEM_STATUS_OPTIONS: { value: JobItemStatus; label: string }[] = (
  Object.keys(ITEM_STATUS_META) as JobItemStatus[]
).map((value) => ({ value, label: ITEM_STATUS_META[value].label }))

export function formatDateTime(value?: string | null): string {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return value
  const pad = (num: number): string => String(num).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

export function formatFileSize(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes < 0) return '—'
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

export function sourceSummary(job: ImportJob): string {
  const source = job.source
  if (!source) return '—'
  if (typeof source.filename === 'string' && source.filename) return source.filename
  if (typeof source.upload_id === 'number') return `upload #${source.upload_id}`
  return '—'
}

export function stringifySnapshot(value: Record<string, unknown> | null | undefined): string {
  if (!value) return '—'
  try {
    return JSON.stringify(value, null, 2)
  } catch {
    // 快照含循环引用等不可序列化值时退回字符串展示
    return String(value)
  }
}
