/** 品牌配色模板（红 / 蓝 / 绿）运行时偏好。
 *  - 与白天/夜晚主题（theme-mode）正交：明暗管背景与文本，配色管主色与品牌色；
 *  - 选择落本地存储，重启恢复；默认 green（C 翠绿，贴近现版墨绿品牌）；
 *  - 端差异收口在本文件，页面只消费 paletteClass 挂到根节点；
 *  - 色值由 common/styles/theme-tokens.css 的 .palette-* 令牌提供，本文件不产出色值。
 *  仅 C 端 UI 偏好层，不涉及后端、契约或数据库。
 */
import { ref, computed } from 'vue'

export type PaletteKey = 'green' | 'red' | 'blue'

const STORAGE_KEY = 'zwxc_palette'

const PALETTE_KEYS: PaletteKey[] = ['green', 'red', 'blue']

const palette = ref<PaletteKey>('green')
let inited = false

function normalizePalette(raw: string): PaletteKey {
	return PALETTE_KEYS.indexOf(raw as PaletteKey) >= 0 ? (raw as PaletteKey) : 'green'
}

/** 应用启动时调用一次：恢复本地选择，非法值回落 green。 */
export function initPalette(): void {
	if (inited) return
	inited = true
	try {
		const saved = uni.getStorageSync(STORAGE_KEY)
		if (typeof saved === 'string' && saved !== '') palette.value = normalizePalette(saved)
	} catch (e) {
		palette.value = 'green'
	}
}

/** 当前用户选择（green / red / blue） */
export function getPalette(): PaletteKey {
	return palette.value
}

/** 切换品牌配色并持久化；存储不可用时仅本次会话生效。 */
export function setPalette(next: PaletteKey): void {
	const value = normalizePalette(next)
	if (palette.value === value) return
	palette.value = value
	try {
		uni.setStorageSync(STORAGE_KEY, value)
	} catch (e) {
		// 存储不可用时仅本次会话生效
	}
}

/** 页面/组件统一入口：返回根节点 class 与当前取值。 */
export function usePalette() {
	const paletteClass = computed<string>(() => 'palette-' + palette.value)
	return {
		palette,
		paletteClass,
		setPalette
	}
}
