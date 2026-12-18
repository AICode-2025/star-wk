/** 主题运行时：把后台配置拉平成只读键值表（键名不做 TS 枚举，参考源字段极多且后台可增减）。
 * 设计要点：页面按字典键取值，缺失时回落到调用处第二参数与 /static 静态令牌，保证「后端没配也不白屏」。
 * 现状（2026-12-18）：启动阶段不再请求 MyStyle/findDefault 与 MiniProgram/getMiniprogramConfig，
 * 全部键走本地默认值；两个接口在后端接好后再在此处接回。
 */
import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { env } from '../common/env'

type StyleMap = Record<string, string>

/** 图片地址补全：后台存相对路径时拼上站点根（与 token 无关，站点根由 env 分发配置派生） */
export function assetUrl(url: string): string {
	if (!url) return ''
	if (url.indexOf('http') === 0 || url.indexOf('//') === 0 || url.indexOf('data:') === 0) return url
	const root = env.siteRoot
	return root + (url.charAt(0) === '/' ? url : '/' + url)
}

export const useThemeStore = defineStore('theme', () => {
	const styleMap = ref<StyleMap>({})
	const mpMap = ref<StyleMap>({})
	const loaded = ref<boolean>(false)
	const loading = ref<boolean>(false)

	/** 原始样式键值（myStyle.*），未配置时返回调用处兜底值 */
	function s(key: string, fallback = ''): string {
		const v = styleMap.value[key]
		return v !== undefined && v !== '' ? v : fallback
	}
	/** 图片类 myStyle 键，自动补全域名 */
	function img(key: string, fallback = ''): string {
		return assetUrl(s(key, fallback))
	}
	/** 样式色值兜底：myStyle 给值就用，否则用 tokens.css 变量名 */
	function color(key: string, fallbackVar: string): string {
		const v = styleMap.value[key]
		return v !== undefined && v !== '' ? v : fallbackVar
	}
	/** 小程序 KV（miniprogramConfig.*），未配置时返回调用处兜底值 */
	function mp(key: string, fallback = ''): string {
		const v = mpMap.value[key]
		return v !== undefined && v !== '' ? v : fallback
	}
	function mpNum(key: string, fallback = 0): number {
		const v = Number(mpMap.value[key])
		return isNaN(v) ? fallback : v
	}
	function mpBool(key: string, fallback = false): boolean {
		const v = mpMap.value[key]
		if (v === undefined || v === '') return fallback
		return v === '1' || v === 'true'
	}

	/** 一次性加载：当前为本地默认值（无网络请求），保留 Promise 语义供页面 .then 串联 */
	async function load(force = false): Promise<void> {
		if (loaded.value && !force) return
		loaded.value = true
	}

	const ready = computed<boolean>(() => loaded.value)
	const all = computed<StyleMap>(() => styleMap.value)

	return { styleMap, mpMap, loaded, loading, ready, all, s, img, color, mp, mpNum, mpBool, load }
})
