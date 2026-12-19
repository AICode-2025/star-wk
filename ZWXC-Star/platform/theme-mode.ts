/** 外观主题（白天 / 夜晚）运行时：
 *  三种模式 auto（跟随系统）/ light（浅色）/ dark（深色），用户选择落本地存储，重启后恢复。
 *  - 判定与持久化只在本文件，页面只调用 useThemeMode() 拿 themeClass 挂到页面根节点；
 *  - 端差异（系统深色读取、系统主题变化监听、H5 color-scheme）全部收口在此，页面不写端判断；
 *  - 颜色本身由 common/styles/theme-tokens.css 的 .theme-light / .theme-dark 提供，本文件不产出色值。
 */
import { ref, computed } from 'vue'

export type ThemeMode = 'auto' | 'light' | 'dark'

/** 本地存储键：与后端 myStyle 主题配置无关，纯前端外观偏好 */
const STORAGE_KEY = 'zwxc_theme_mode'

const mode = ref<ThemeMode>('auto')
const systemDark = ref<boolean>(false)
let inited = false

function normalizeMode(raw: string): ThemeMode {
	if (raw === 'light' || raw === 'dark' || raw === 'auto') return raw
	return 'auto'
}

/** 读取系统是否为深色。H5 走 prefers-color-scheme，其余端走系统主题字段。 */
function readSystemDark(): boolean {
	// #ifdef H5
	try {
		const win = window as unknown as { matchMedia?: (q: string) => { matches: boolean } }
		if (typeof win.matchMedia === 'function') {
			return win.matchMedia('(prefers-color-scheme: dark)').matches === true
		}
	} catch (e) {
		return false
	}
	return false
	// #endif
	// #ifndef H5
	try {
		const sys = uni.getSystemInfoSync() as unknown as { theme?: string }
		return String(sys.theme || '') === 'dark'
	} catch (e) {
		return false
	}
	// #endif
}

/** 监听系统主题变化：小程序 / App 用 uni.onThemeChange，H5 用 matchMedia 订阅。 */
function watchSystem(): void {
	// #ifdef H5
	try {
		const win = window as unknown as { matchMedia?: (q: string) => unknown }
		if (typeof win.matchMedia === 'function') {
			const mql = win.matchMedia('(prefers-color-scheme: dark)') as unknown as {
				matches: boolean
				addEventListener?: (t: string, cb: () => void) => void
			}
			if (typeof mql.addEventListener === 'function') {
				mql.addEventListener('change', () => {
					systemDark.value = readSystemDark()
					applyDocumentTheme()
				})
			}
		}
	} catch (e) {
		// 取不到系统主题时保持当前值，不阻塞启动
	}
	// #endif
	// #ifndef H5
	try {
		const u = uni as unknown as Record<string, unknown>
		const onFn = u['onThemeChange']
		if (typeof onFn === 'function') {
			(onFn as (cb: (res: { theme: string }) => void) => void)((res) => {
				systemDark.value = String(res.theme || '') === 'dark'
			})
		}
	} catch (e) {
		// 部分端不支持该事件，静默跳过
	}
	// #endif
}

/** H5 浏览器层底色：页面根节点只覆盖可视区，滚动回弹漏出的是 html/body，
 *  这里同步成当前主题底色与 color-scheme，避免深色下回弹闪白。 */
function applyDocumentTheme(): void {
	// #ifdef H5
	try {
		const dark = resolvedDark()
		const root = document.documentElement
		root.style.colorScheme = dark ? 'dark' : 'light'
		const bg = dark ? '#0a1110' : '#f4f6f3'
		root.style.backgroundColor = bg
		if (document.body) document.body.style.backgroundColor = bg
	} catch (e) {
		// 非浏览器环境（预渲染）忽略
	}
	// #endif
}

function resolvedDark(): boolean {
	if (mode.value === 'dark') return true
	if (mode.value === 'light') return false
	return systemDark.value
}

/** 应用启动时调用一次：恢复本地选择、读取系统主题、注册系统主题变化监听。 */
export function initThemeMode(): void {
	if (inited) return
	inited = true
	try {
		const saved = uni.getStorageSync(STORAGE_KEY)
		if (typeof saved === 'string' && saved !== '') mode.value = normalizeMode(saved)
	} catch (e) {
		mode.value = 'auto'
	}
	systemDark.value = readSystemDark()
	watchSystem()
	applyDocumentTheme()
}

/** 当前用户选择（auto / light / dark） */
export function getThemeMode(): ThemeMode {
	return mode.value
}

/** 切换用户选择并持久化；auto 模式下系统主题变化即时生效。 */
export function setThemeMode(next: ThemeMode): void {
	const value = normalizeMode(next)
	if (mode.value === value) {
		applyDocumentTheme()
		return
	}
	mode.value = value
	try {
		uni.setStorageSync(STORAGE_KEY, value)
	} catch (e) {
		// 存储不可用时仅本次会话生效
	}
	applyDocumentTheme()
}

/** 页面/组件统一入口：主题判定留在平台层，页面只消费 themeClass 与 isDark。 */
export function useThemeMode() {
	const isDark = computed<boolean>(() => resolvedDark())
	const themeClass = computed<string>(() => (isDark.value ? 'theme-dark' : 'theme-light'))
	return {
		mode,
		isDark,
		themeClass,
		setMode: setThemeMode
	}
}
