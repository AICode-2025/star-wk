/** 资源公开字段的展示映射与格式化（纯函数，无接口依赖）
 *  枚举与 openapi.yaml 保持一致。
 */
import type {
	AccessMode,
	ResourceListItem,
	ResourceSort,
	ResourceType,
	StorageKind,
	TagSort
} from '../types/resource'

export interface TypeOption {
	value: ResourceType
	label: string
}

export interface SortOption {
	value: ResourceSort
	label: string
}

export interface TagSortOption {
	value: TagSort
	label: string
}

export const RESOURCE_TYPE_OPTIONS: TypeOption[] = [
	{ value: 'book', label: '书籍' },
	{ value: 'course', label: '课程' },
	{ value: 'video', label: '视频' },
	{ value: 'audio', label: '音频' },
	{ value: 'document', label: '文档' },
	{ value: 'image', label: '图片' },
	{ value: 'software', label: '软件' },
	{ value: 'archive', label: '压缩包' },
	{ value: 'dataset', label: '数据集' },
	{ value: 'template', label: '模板' },
	{ value: 'link', label: '外链' },
	{ value: 'pan', label: '网盘' }
]

export const RESOURCE_SORT_OPTIONS: SortOption[] = [
	{ value: 'created_at:desc', label: '最新发布' },
	{ value: 'created_at:asc', label: '最早发布' },
	{ value: 'updated_at:desc', label: '最近更新' },
	{ value: 'updated_at:asc', label: '最早更新' }
]

export const TAG_SORT_OPTIONS: TagSortOption[] = [
	{ value: 'tag_id:asc', label: 'ID 升序' },
	{ value: 'tag_id:desc', label: 'ID 降序' },
	{ value: 'name:asc', label: '名称升序' },
	{ value: 'name:desc', label: '名称降序' }
]

export const RESOURCE_SUBTYPE_LABELS: Record<string, string> = {
	info_gap: '信息差',
	project_teardown: '项目拆解',
	source_code: '源码'
}

export function resourceTypeLabel(type: string): string {
	for (let i = 0; i < RESOURCE_TYPE_OPTIONS.length; i++) {
		if (RESOURCE_TYPE_OPTIONS[i].value === type) return RESOURCE_TYPE_OPTIONS[i].label
	}
	return type
}

export function storageKindLabel(kind: StorageKind | string): string {
	if (kind === 'hosted') return '站内托管'
	if (kind === 'link_only') return '仅外链'
	return kind
}

export function accessModeLabel(mode: AccessMode | string): string {
	if (mode === 'free') return '免费'
	if (mode === 'membership') return '会员'
	if (mode === 'single_purchase') return '单篇'
	if (mode === 'both') return '会员/单篇'
	return mode
}

export function resourceSortLabel(sort: string): string {
	for (let i = 0; i < RESOURCE_SORT_OPTIONS.length; i++) {
		if (RESOURCE_SORT_OPTIONS[i].value === sort) return RESOURCE_SORT_OPTIONS[i].label
	}
	return sort
}

/** 价格（整数分 → 两位小数字符串，不参与浮点运算） */
export function formatPriceCents(cents: number | null | undefined): string {
	if (cents === null || cents === undefined) return ''
	const value = Math.max(0, Math.round(cents))
	const yuan = Math.floor(value / 100)
	const remainder = value % 100
	const fen = remainder < 10 ? '0' + String(remainder) : String(remainder)
	return String(yuan) + '.' + fen
}

/** 权限/价格徽标文案（列表恒为免费；详情付费资源展示会员/单篇/价格） */
export function tierText(item: Pick<ResourceListItem, 'is_paid' | 'access_mode' | 'price_cents'>): string {
	if (!item.is_paid && item.access_mode === 'free') return '免费'
	if (item.access_mode === 'membership') return '会员'
	if (item.access_mode === 'both') return '会员/单篇'
	const price = formatPriceCents(item.price_cents)
	if (price !== '' && item.price_cents !== 0) return '单篇 ¥' + price
	return '单篇'
}

export function tierKey(item: Pick<ResourceListItem, 'is_paid' | 'access_mode'>): string {
	if (!item.is_paid && item.access_mode === 'free') return 'free'
	if (item.access_mode === 'single_purchase') return 'single'
	return 'member'
}

/** RFC3339 时间 → YYYY-MM-DD（解析失败回退取前 10 位） */
export function formatDateOnly(value: string | null | undefined): string {
	if (!value) return ''
	const text = String(value)
	const d = new Date(text)
	if (!isNaN(d.getTime())) {
		const pad = (n: number): string => (n < 10 ? '0' + String(n) : String(n))
		return String(d.getFullYear()) + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
	}
	return text.length >= 10 ? text.substring(0, 10) : text
}

/** 字节大小展示（size_bytes 可能缺省或为 0） */
export function formatSizeBytes(bytes: number | null | undefined): string {
	if (bytes === null || bytes === undefined) return ''
	const n = Number(bytes)
	if (isNaN(n) || n <= 0) return ''
	if (n >= 1024 * 1024 * 1024) return (n / 1024 / 1024 / 1024).toFixed(2) + ' GB'
	if (n >= 1024 * 1024) return (n / 1024 / 1024).toFixed(1) + ' MB'
	if (n >= 1024) return (n / 1024).toFixed(1) + ' KB'
	return String(n) + ' B'
}

export function typeIconName(type: string): string {
	if (type === 'video' || type === 'course') return 'play-circle'
	if (type === 'audio') return 'play-right'
	if (type === 'image') return 'photo'
	if (type === 'software' || type === 'archive') return 'attach'
	if (type === 'link' || type === 'pan') return 'pushpin'
	if (type === 'template' || type === 'dataset') return 'file-text'
	return 'file-text'
}

export function typeThumbClass(type: string): string {
	if (type === 'software' || type === 'archive' || type === 'template' || type === 'dataset') return 'v2-thumb--code'
	if (type === 'video' || type === 'course' || type === 'audio' || type === 'image') return 'v2-thumb--media'
	if (type === 'link' || type === 'pan') return 'v2-thumb--link'
	return 'v2-thumb--doc'
}
