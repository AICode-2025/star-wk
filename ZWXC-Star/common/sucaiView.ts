/** 列表项展示计算：把后端 mapSucai 的输出整理成 5 种列表模板共用的渲染数据。
 * 依据参考源 components/{simple-list,double-column-list,doc-list,waterfall-list,timeline-list}/*.js
 * 里的 watch: sucaiList 处理逻辑（sucai_images 可能是 JSON 字符串、也可能是数组，空值时回落全局 sucai_cover）。
 */
import type { SucaiItem, SucaiImage } from '../types/models'

/** 后端列表接口把 sucai_images 当 JSON 字符串给（Common.php:166 imagesAsArray=false），详情给数组 */
export function parseImages(raw: string | SucaiImage[] | null | undefined): SucaiImage[] {
	if (!raw) return []
	if (Array.isArray(raw)) return raw
	const s = String(raw)
	if (s === '' || s === 'null' || s === '[]') return []
	if (s.indexOf('[{') === 0) {
		try {
			const arr = JSON.parse(s) as SucaiImage[]
			return Array.isArray(arr) ? arr : []
		} catch (e) {
			return []
		}
	}
	return [{ url: s, name: '' }]
}

/** 参考源 subNickname 过滤器：超过 8 字截前 8（simple-list.js / double-column-list.js 同） */
export function subNickname(name: string | undefined): string {
	const n = name || ''
	return n.length > 8 ? n.substring(0, 8) : n
}

/** 列表首图：优先 sucai_images[0].url，其次全局 sucai_cover（参考源 watch 逻辑） */
export function coverOf(item: SucaiItem, globalCover: string): string {
	const imgs = parseImages(item.sucai_images)
	if (imgs.length > 0 && imgs[0].url) return imgs[0].url
	return globalCover
}

/** 价格展示开关：参考源 is_show_price 来自 miniprogram KV，默认 1 */
export interface PriceView {
	showPrice: boolean
	showMoney: boolean
	priceText: string
	scoreText: string
	virtualPrice: string
	isVip: boolean
}

/** 参考源列表价格组规则（simple-list.wxml 行3）：
 *  - is_show_price==0 → 整组不渲染
 *  - 有 vip_id → 显示「VIP 专享」标签，不显示价格
 *  - 价格 0 → 显示积分（sucai_score + 积分）或「限时免费」
 *  - 其他 → 「￥」+ 金额
 */
export function priceView(item: SucaiItem, isShowPrice: number): PriceView {
	const vipId = item.vip_id
	const isVip = vipId !== undefined && vipId !== null && String(vipId) !== '' && String(vipId) !== '0'
	const price = Number(item.sucai_price || 0)
	const score = Number(item.sucai_score || 0)
	const virtual = Number(item.sucai_virtual_price || 0)
	const showPrice = isShowPrice === 1 && !isVip
	let showMoney = false
	let priceText = ''
	let scoreText = ''
	if (showPrice) {
		if (price !== 0) {
			showMoney = true
			priceText = price.toFixed(2)
		} else if (score > 0) {
			scoreText = String(score)
		} else {
			priceText = '限时免费'
		}
	}
	return {
		showPrice,
		showMoney,
		priceText,
		scoreText,
		virtualPrice: virtual > 0 && virtual !== price ? virtual.toFixed(2) : '',
		isVip
	}
}
