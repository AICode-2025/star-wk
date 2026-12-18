/** 展示格式化纯函数（无接口依赖，字段口径对齐 openapi.yaml）。 */
import type {
  AccessMode,
  ArticleListItem,
  PageData,
  ResourceListItem,
  ResourceSubtype,
  ResourceType,
  StorageKind
} from './types'

export function emptyPage<T>(page = 1, pageSize = 20): PageData<T> {
  return { list: [], total: 0, page, page_size: pageSize }
}

export function oneLine(value: unknown): string {
  if (value === null || value === undefined) return ''
  return String(value).replace(/\s+/g, ' ').trim()
}

export function truncate(value: string, max: number): string {
  if (max <= 0 || value.length <= max) return value
  return value.slice(0, Math.max(0, max - 1)) + '…'
}

export function formatDateOnly(value: string | null | undefined): string {
  if (!value) return ''
  const text = String(value)
  const d = new Date(text)
  if (!Number.isNaN(d.getTime())) {
    const pad = (n: number): string => (n < 10 ? '0' + String(n) : String(n))
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
  }
  return text.length >= 10 ? text.slice(0, 10) : text
}

export function formatPeriodText(start: string | null | undefined, end: string | null | undefined): string {
  const a = start ? String(start).slice(0, 10) : ''
  const b = end ? String(end).slice(0, 10) : ''
  if (a !== '' && b !== '') return `${a} ~ ${b}`
  return a !== '' ? a : b
}

export function visibleTags(tags: string[] | null | undefined, limit = 4): string[] {
  if (!tags || !Array.isArray(tags)) return []
  const out: string[] = []
  for (const raw of tags) {
    const t = String(raw || '').trim()
    if (t !== '' && !out.includes(t)) out.push(t)
    if (out.length >= limit) break
  }
  return out
}

export function formatPriceCents(cents: number | null | undefined): string {
  if (cents === null || cents === undefined) return ''
  const value = Math.max(0, Math.round(Number(cents)))
  const yuan = Math.floor(value / 100)
  const remainder = value % 100
  const fen = remainder < 10 ? '0' + String(remainder) : String(remainder)
  return `${yuan}.${fen}`
}

const RESOURCE_TYPE_LABELS: Record<ResourceType, string> = {
  book: '书籍',
  course: '课程',
  video: '视频',
  audio: '音频',
  document: '文档',
  image: '图片',
  software: '软件',
  archive: '压缩包',
  dataset: '数据集',
  template: '模板',
  link: '外链',
  pan: '网盘'
}

export function resourceTypeLabel(type: ResourceType | string): string {
  return RESOURCE_TYPE_LABELS[type as ResourceType] || String(type || '')
}

const SUBTYPE_LABELS: Record<ResourceSubtype, string> = {
  info_gap: '信息差',
  project_teardown: '项目拆解',
  source_code: '源码'
}

export function subtypeLabel(subtype: ResourceSubtype | string | null | undefined): string {
  if (!subtype) return ''
  return SUBTYPE_LABELS[subtype as ResourceSubtype] || String(subtype)
}

export function storageKindLabel(kind: StorageKind | string): string {
  if (kind === 'hosted') return '站内托管'
  if (kind === 'link_only') return '外链资源'
  return String(kind || '')
}

export function accessModeLabel(mode: AccessMode | string): string {
  if (mode === 'free') return '免费'
  if (mode === 'membership') return '会员'
  if (mode === 'single_purchase') return '单篇'
  if (mode === 'both') return '会员/单篇'
  return String(mode || '')
}

export function tierText(item: Pick<ResourceListItem, 'is_paid' | 'access_mode' | 'price_cents'>): string {
  if (!item.is_paid && item.access_mode === 'free') return '免费'
  if (item.access_mode === 'membership') return '会员'
  if (item.access_mode === 'both') return '会员/单篇'
  const price = formatPriceCents(item.price_cents)
  if (price !== '' && item.price_cents !== 0) return `单篇 ¥${price}`
  return '单篇'
}

export function tierKey(item: Pick<ResourceListItem, 'is_paid' | 'access_mode'>): string {
  if (!item.is_paid && item.access_mode === 'free') return 'free'
  if (item.access_mode === 'single_purchase') return 'single'
  return 'member'
}

export function formatSizeBytes(bytes: number | null | undefined): string {
  if (bytes === null || bytes === undefined) return ''
  const n = Number(bytes)
  if (Number.isNaN(n) || n <= 0) return ''
  if (n >= 1024 * 1024 * 1024) return `${(n / 1024 / 1024 / 1024).toFixed(2)} GB`
  if (n >= 1024 * 1024) return `${(n / 1024 / 1024).toFixed(1)} MB`
  if (n >= 1024) return `${(n / 1024).toFixed(1)} KB`
  return `${n} B`
}

export function articleTypeLabel(item: Pick<ArticleListItem, 'type'>): string {
  return item.type === 'weekly' ? '周报' : '资讯'
}

const METADATA_LABELS: Record<string, string> = {
  author: '作者',
  publisher: '出版社',
  isbn: 'ISBN',
  language: '语言',
  pages: '页数',
  duration: '时长',
  resolution: '分辨率',
  edition: '版本',
  year: '年份',
  source: '来源'
}

export function metadataLabel(key: string): string {
  return METADATA_LABELS[key] || key
}

/** 只展示公开 metadata 的标量值（对象/数组不展开）。 */
export function scalarMetadataRows(metadata: Record<string, unknown> | null | undefined): Array<{ key: string; label: string; value: string }> {
  if (!metadata || typeof metadata !== 'object') return []
  const rows: Array<{ key: string; label: string; value: string }> = []
  for (const key of Object.keys(metadata).sort()) {
    const value = metadata[key]
    if (value === null || value === undefined || value === '') continue
    if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
      rows.push({ key, label: metadataLabel(key), value: String(value) })
    }
  }
  return rows
}
