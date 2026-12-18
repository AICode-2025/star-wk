/** 展示格式化工具（纯函数，无副作用）
 * 参考源同名实现：wxapp/common/main.js 的 formatNumber / subNickname / replaceImg，
 * 还原列表卡片时必须与这里保持数值一致，否则浏览数、昵称截断长度会与参考源不同。
 */

export function formatMoney(value: number | string | undefined): string {
	const n = Number(value || 0)
	return (Math.round(n * 100) / 100).toFixed(2)
}

/** 整数分 → 两位小数字符串（全程整数运算，避免浮点误差） */
export function formatCents(cents: number | string | undefined): string {
	const n = Math.trunc(Number(cents || 0))
	const sign = n < 0 ? '-' : ''
	const abs = Math.abs(n)
	const yuan = Math.floor(abs / 100)
	const fen = abs % 100
	return sign + String(yuan) + '.' + (fen < 10 ? '0' + String(fen) : String(fen))
}

function parseDate(ts: number | string | undefined): Date | null {
	if (!ts) return null
	if (typeof ts === 'number') return new Date(ts * 1000)
	const raw = String(ts)
	// 新契约时间为 ISO 8601（含 T），旧接口为 MySQL 日期字符串（需把 - 换成 /）
	return new Date(raw.indexOf('T') >= 0 ? raw : raw.replace(/-/g, '/'))
}

export function formatDate(ts: number | string | undefined): string {
	if (!ts) return ''
	const d = parseDate(ts)
	if (d === null || isNaN(d.getTime())) return String(ts)
	const p = (n: number) => (n < 10 ? '0' + n : String(n))
	return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`
}

export function formatDateShort(ts: number | string | undefined): string {
	if (!ts) return ''
	const d = parseDate(ts)
	if (d === null || isNaN(d.getTime())) return String(ts)
	const p = (n: number) => (n < 10 ? '0' + n : String(n))
	return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
}

/** 浏览数缩写：1000~9999 转 k、≥10000 转 w，各保留 1 位小数（参考源 main.js:90 原样） */
export function formatNumber(value: number | string | undefined): string {
	const e = Number(value || 0)
	if (e >= 1e3 && e < 1e4) return (e / 1e3).toFixed(1) + 'k'
	if (e >= 1e4) return (e / 1e4).toFixed(1) + 'w'
	return String(e)
}

/** 昵称超 8 字截前 8 字（参考源列表卡片统一规则） */
export function subNickname(name: string | undefined): string {
	const s = name || ''
	return s.length > 8 ? s.slice(0, 8) : s
}

/** 富文本转纯文本：去掉标签、解码常见实体、压缩空白。
 *  参考源详情页对 sucai_content 用的是 rich-text，此处用于列表摘要与纯文本场景。 */
export function htmlToText(html: string | undefined): string {
	if (!html) return ''
	let s = String(html)
	s = s.replace(/<br\s*\/?>/gi, '\n')
	s = s.replace(/<\/(p|div|li)>/gi, '\n')
	s = s.replace(/<[^>]+>/g, '')
	s = s.replace(/&nbsp;/g, ' ').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&')
	s = s.replace(/[ \t]+/g, ' ')
	return s.trim()
}

export function maskPhone(phone: string | undefined): string {
	if (!phone || phone.length < 7) return phone || ''
	return phone.slice(0, 3) + '****' + phone.slice(-4)
}

/** 秒数 → mm:ss（音频播放条用） */
export function formatSecond(sec: number | undefined): string {
	const total = Math.max(0, Math.floor(Number(sec || 0)))
	const m = Math.floor(total / 60)
	const s = total % 60
	const p = (n: number) => (n < 10 ? '0' + n : String(n))
	return `${p(m)}:${p(s)}`
}

/** 字节 → KB/M（文档下载进度用，参考源以 10MB 为界切换单位） */
export function formatSize(bytes: number | undefined): string {
	const n = Number(bytes || 0)
	if (n >= 10 * 1024 * 1024) return (n / 1024 / 1024).toFixed(1) + 'M'
	return (n / 1024).toFixed(0) + 'KB'
}
