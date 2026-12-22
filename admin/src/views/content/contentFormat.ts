/** BullFlow 内容创作页通用展示格式化（不引入 date-fns 等新依赖） */

/** 后端时间一律 UTC；无时区标记的 ISO 串补 Z，避免少 8 小时（同 BullFlow utils/format.ts） */
export function normalizeContentTime(value: string): string {
  if (value.includes('T') && !/(?:Z|[+-]\d{2}:?\d{2})$/.test(value)) {
    return `${value}Z`
  }
  return value
}

export function formatContentDateTime(value?: string | null): string {
  if (!value) return '—'
  const date = new Date(normalizeContentTime(value))
  if (Number.isNaN(date.getTime())) return value
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

export function formatContentFileSize(size: number | null | undefined): string {
  if (size === null || size === undefined || size <= 0) return '—'
  if (size < 1024) return `${size} B`
  if (size < 1024 * 1024) return `${(size / 1024).toFixed(1)} KB`
  if (size < 1024 * 1024 * 1024) return `${(size / 1024 / 1024).toFixed(1)} MB`
  return `${(size / 1024 / 1024 / 1024).toFixed(2)} GB`
}

export function formatContentRelativeTime(value?: string | null): string {
  if (!value) return ''
  const date = new Date(normalizeContentTime(value))
  if (Number.isNaN(date.getTime())) return value
  const diffSeconds = Math.round((date.getTime() - Date.now()) / 1000)
  const abs = Math.abs(diffSeconds)
  let formatter: Intl.RelativeTimeFormat
  try {
    formatter = new Intl.RelativeTimeFormat('zh-CN', { numeric: 'auto' })
  } catch {
    return formatContentDateTime(value)
  }
  if (abs < 60) return formatter.format(diffSeconds, 'second')
  if (abs < 3600) return formatter.format(Math.round(diffSeconds / 60), 'minute')
  if (abs < 86400) return formatter.format(Math.round(diffSeconds / 3600), 'hour')
  if (abs < 86400 * 30) return formatter.format(Math.round(diffSeconds / 86400), 'day')
  if (abs < 86400 * 365) return formatter.format(Math.round(diffSeconds / (86400 * 30)), 'month')
  return formatter.format(Math.round(diffSeconds / (86400 * 365)), 'year')
}

export function formatContentPrice(value: number | null | undefined): string {
  if (value === null || value === undefined) return '—'
  return value.toFixed(4).replace(/\.?0+$/, '')
}
