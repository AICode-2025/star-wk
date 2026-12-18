/** 资讯/周报展示辅助：富文本安全清理、样式补全与格式化（纯函数，无端差异） */

/** 富文本内联样式：rich-text 外层样式无法覆盖内部标签，按标签补内联样式保证多端观感一致 */
const RICH_TAG_STYLES: Record<string, string> = {
	p: 'margin:0 0 12px 0;line-height:1.75;font-size:15px;color:#17231d;',
	h1: 'margin:18px 0 10px 0;font-size:20px;font-weight:bold;line-height:1.4;color:#17231d;',
	h2: 'margin:16px 0 8px 0;font-size:18px;font-weight:bold;line-height:1.45;color:#17231d;',
	h3: 'margin:14px 0 8px 0;font-size:16px;font-weight:bold;line-height:1.45;color:#17231d;',
	h4: 'margin:12px 0 6px 0;font-size:15px;font-weight:bold;line-height:1.45;color:#17231d;',
	blockquote: 'margin:12px 0;padding:8px 12px;border-left:3px solid #1a7f62;background-color:#f8faf8;color:#56665d;line-height:1.7;',
	ul: 'margin:0 0 12px 0;padding-left:20px;color:#17231d;',
	ol: 'margin:0 0 12px 0;padding-left:20px;color:#17231d;',
	li: 'margin:4px 0;line-height:1.7;font-size:15px;color:#17231d;',
	pre: 'margin:12px 0;padding:10px;border-radius:8px;background-color:#f8faf8;border:1px solid #e4ebe6;font-size:12px;line-height:1.6;color:#17231d;overflow:auto;',
	code: 'font-family:monospace;font-size:13px;color:#17231d;',
	img: 'max-width:100%;height:auto;border-radius:8px;display:block;margin:10px 0;',
	a: 'color:#12604a;text-decoration:underline;',
	table: 'width:100%;border-collapse:collapse;margin:12px 0;font-size:13px;color:#17231d;',
	th: 'padding:6px 8px;border:1px solid #e4ebe6;background-color:#f8faf8;text-align:left;',
	td: 'padding:6px 8px;border:1px solid #e4ebe6;',
	hr: 'margin:16px 0;border:none;border-top:1px solid #e4ebe6;'
}

const BLOCKED_TAGS = ['script', 'style', 'iframe', 'object', 'embed', 'form']

function mergeStyle(attrs: string, style: string): string {
	const existing = /\sstyle\s*=\s*(?:"([^"]*)"|'([^']*)')/i.exec(attrs)
	if (existing !== null) {
		const old = existing[1] !== undefined ? existing[1] : (existing[2] !== undefined ? existing[2] : '')
		return attrs.replace(existing[0], ' style="' + old + style + '"')
	}
	return attrs + ' style="' + style + '"'
}

/** 富文本清理 + 内联样式补全：
 *  - 去除 script/style/iframe/object/embed/form 及其内容；
 *  - 去除 on* 事件属性与 javascript:/vbscript:/data:text/html 链接；
 *  - 为常见标签补响应式内联样式（图片不超宽、代码块/表格可读）。
 *  正文文本节点保持原样，由模板插值/rich-text 处理转义，不做二次转义。
 */
export function sanitizeArticleHtml(html: string | null | undefined): string {
	if (html === null || html === undefined) return ''
	let s = String(html)
	if (s.trim() === '') return ''
	for (let i = 0; i < BLOCKED_TAGS.length; i++) {
		const tag = BLOCKED_TAGS[i]
		const paired = new RegExp('<' + tag + '\\b[^>]*>[\\s\\S]*?<\\/' + tag + '\\s*>', 'gi')
		s = s.replace(paired, '')
		const opening = new RegExp('<' + tag + '\\b[^>]*\\/?>', 'gi')
		s = s.replace(opening, '')
	}
	s = s.replace(/\s+on[a-z]+\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, '')
	s = s.replace(/(href|src)\s*=\s*(?:"\s*(?:javascript|vbscript|data:text\/html)[^"]*"|'\s*(?:javascript|vbscript|data:text\/html)[^']*')/gi, '$1=""')
	s = s.replace(/<([a-z][a-z0-9]*)\b([^>]*)>/gi, (match: string, tagName: string, attrs: string): string => {
		const tag = tagName.toLowerCase()
		const style = RICH_TAG_STYLES[tag]
		if (style === undefined) return match
		return '<' + tagName + mergeStyle(attrs, style) + '>'
	})
	return s
}

/** 周报覆盖周期文案：2026-12-14 ~ 2026-12-20（缺端时只展示存在的一端） */
export function formatPeriodText(start: string | null | undefined, end: string | null | undefined): string {
	const a = start ? String(start).substring(0, 10) : ''
	const b = end ? String(end).substring(0, 10) : ''
	if (a !== '' && b !== '') return a + ' ~ ' + b
	return a !== '' ? a : b
}

/** 标签安全展示：过滤空串并限制数量，避免列表标签过多挤占头部 */
export function visibleTags(tags: string[] | null | undefined, limit = 3): string[] {
	if (!tags || !Array.isArray(tags)) return []
	const out: string[] = []
	for (let i = 0; i < tags.length && out.length < limit; i++) {
		const t = String(tags[i] || '').trim()
		if (t !== '') out.push(t)
	}
	return out
}
