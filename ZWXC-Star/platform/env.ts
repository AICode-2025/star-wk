/** 端标识：随每个请求上报 X-Client-Platform，供后端通道可见性与外链端规则过滤
 *  （openapi.yaml ClientPlatformHeader）。取值固定为 ios / android /
 *  harmony / mp-weixin / h5；App 端按系统细分，后端统一映射为 app 通道。
 *  纯编译期判定，不依赖任何运行时 API，避免 App 端首次请求前取不到设备信息。
 */
export function clientPlatform(): string {
	// #ifdef APP-IOS
	return 'ios'
	// #endif
	// #ifdef APP-ANDROID
	return 'android'
	// #endif
	// #ifdef APP-HARMONY
	return 'harmony'
	// #endif
	// #ifdef MP-WEIXIN
	return 'mp-weixin'
	// #endif
	// #ifdef H5
	return 'h5'
	// #endif
	return 'h5'
}

/** 当前是否 H5 运行时（编译期判定）。用于「仅 H5 才渲染」的差异项
 *  （如 pc-shell 的移动端自绘返回栏）；页面/组件只调用本函数，不自行写端判断。
 */
export function isH5(): boolean {
	// #ifdef H5
	return true
	// #endif
	return false
}

/** 归因渠道（openapi.yaml AttributionChannel）：
 *  H5 端桌面宽屏（>=1280，与 usePc 阈值一致）归 pc，移动端归 h5；小程序 mp；App app。
 *  与 channel 查询参数解耦，仅用于归因上报。
 */
export function attributionChannel(): 'pc' | 'h5' | 'mp' | 'app' | 'web' {
	// #ifdef MP-WEIXIN
	return 'mp'
	// #endif
	// #ifdef APP-IOS || APP-ANDROID || APP-HARMONY
	return 'app'
	// #endif
	// #ifdef H5
	let width = 0
	try {
		width = uni.getWindowInfo().windowWidth
	} catch (e) {
		width = 0
	}
	if (width <= 0) {
		try {
			const win = window as unknown as { innerWidth?: number }
			width = Number(win.innerWidth) || 0
		} catch (e) {
			width = 0
		}
	}
	return width >= 1280 ? 'pc' : 'h5'
	// #endif
	return 'h5'
}

/** 当前端是否允许展示/访问仅外链资源（link_only）。
 *  业务规则（docs/03 §5.4）：外链资源不进微信小程序；其余端可见。
 *  页面只调用本函数，不自行写端判断。
 */
export function supportsLinkOnly(): boolean {
	// #ifdef MP-WEIXIN
	return false
	// #endif
	return true
}

/** 内容渠道过滤参数（openapi.yaml ChannelParam）：
 *  仅微信小程序返回 'mp'，其余端返回空串（请求不带 channel，保持现状）。
 *  只用于 resources/articles/weeklies 的列表与详情；`/search`、`/categories/tree`、`/tags`
 *  未挂 ChannelParam，不得注入。页面不自行判断端。
 */
export function contentChannel(): string {
	// #ifdef MP-WEIXIN
	return 'mp'
	// #endif
	return ''
}

/** 客户端操作系统：随每个请求上报 X-Client-OS（openapi.yaml ClientOsHeader）。
 *  取值固定为 ios / android / other；小程序端按运行时设备系统判定（区分 iOS/Android 微信小程序），
 *  App 端按编译目标判定，其余端返回 other。页面不自行写端判断。
 */
export function clientOs(): 'ios' | 'android' | 'other' {
	// #ifdef APP-IOS
	return 'ios'
	// #endif
	// #ifdef APP-ANDROID
	return 'android'
	// #endif
	// #ifdef MP-WEIXIN
	try {
		const u = uni as unknown as Record<string, unknown>
		let raw = ''
		const deviceFn = u['getDeviceInfo']
		if (typeof deviceFn === 'function') {
			const info = (deviceFn as () => { osName?: string; platform?: string })()
			raw = String((info && (info.osName || info.platform)) || '')
		}
		const sysFn = u['getSystemInfoSync']
		if (raw === '' && typeof sysFn === 'function') {
			const info = (sysFn as () => { platform?: string; system?: string })()
			raw = String((info && (info.platform || info.system)) || '')
		}
		const lower = raw.toLowerCase()
		if (lower.indexOf('ios') >= 0) return 'ios'
		if (lower.indexOf('android') >= 0) return 'android'
	} catch (e) {
		return 'other'
	}
	return 'other'
	// #endif
	return 'other'
}
