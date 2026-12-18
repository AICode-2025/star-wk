/**
 * PC 端检测 composable
 * - 阈值 windowWidth >= 1280 → isPc = true
 * - 监听 resize 动态切换
 * - 同时给 html/body 加 .is-pc 类（H5 端），供全局 CSS 使用
 * vapor/App 端 windowWidth < 1280，isPc 恒为 false，无副作用
 */
import { ref, onMounted } from 'vue'

const PC_THRESHOLD = 1280

function getWidth(): number {
	try {
		return uni.getWindowInfo().windowWidth
	} catch (_) {
		return 375
	}
}

/** 给 html/body 加 .is-pc 类（H5 端） */
function applyGlobalClass(pc: boolean) {
	// #ifdef H5
	try {
		const el = document.documentElement
		const body = document.body
		if (pc) {
			el.classList.add('is-pc')
			body?.classList.add('is-pc')
		} else {
			el.classList.remove('is-pc')
			body?.classList.remove('is-pc')
		}
	} catch (_) { /* 非 H5 端静默 */ }
	// #endif
}

export function usePc() {
	const isPc = ref<boolean>(getWidth() >= PC_THRESHOLD)

	onMounted(() => {
		applyGlobalClass(isPc.value)
	})

	// H5 端监听 resize
	// #ifdef H5
	try {
		uni.onWindowResize((res: any) => {
			const pc = res?.size?.windowWidth >= PC_THRESHOLD
			isPc.value = pc
			applyGlobalClass(pc)
		})
	} catch (_) { /* 老版本 uni 无此 API 时静默 */ }
	// #endif

	return { isPc, threshold: PC_THRESHOLD }
}

/**
 * 一次性设置全局 .is-pc class，App.onLaunch 里调一次即可
 * （页面级 usePc() 在 onMounted 时会再补一次）
 */
export function setGlobalPCClass() {
	applyGlobalClass(getWidth() >= PC_THRESHOLD)
}
