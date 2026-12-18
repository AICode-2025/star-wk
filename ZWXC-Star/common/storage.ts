/** 本地存储统一入口：键名固定 token / userinfo（AGENTS.md §5） */
const K_TOKEN = 'token'
const K_USERINFO = 'userinfo'
/** H5 微信授权回跳目标（登录成功后 reLaunch 到此路径） */
const K_LOGIN_REDIRECT = 'login_redirect'
/** H5 网页授权一次性 state，回调时与 URL 上的 state 本地比对 */
const K_H5_OAUTH_STATE = 'h5_oauth_state'

export function getToken(): string {
	return uni.getStorageSync<string>(K_TOKEN) || ''
}
export function setToken(token: string): void {
	uni.setStorageSync(K_TOKEN, token)
}
export function clearToken(): void {
	uni.removeStorageSync(K_TOKEN)
}
export function getUserinfo<T>(): T | null {
	return uni.getStorageSync<T>(K_USERINFO) || null
}
export function setUserinfo<T>(info: T): void {
	uni.setStorageSync(K_USERINFO, info)
}
export function clearUserinfo(): void {
	uni.removeStorageSync(K_USERINFO)
}

/** 记录 H5 待回跳路由（含 query），供微信网页授权成功后回跳；非 H5 端为空操作。
 *  - 不传 path：取当前 hash（request.ts 鉴权失败时用）；
 *  - 传 path：用路由守卫的目标路径（首次进入即被拦截时 hash 尚未切换）。
 */
export function recordLoginRedirect(path: string = ''): void {
	// #ifdef H5
	const win = window as unknown as { location: { hash: string } }
	const hash: string = win.location.hash || ''
	const target: string = path !== '' ? path : hash.replace('#', '')
	if (target.indexOf('/pages/') === 0 && target.indexOf('/pages/login/') !== 0) {
		uni.setStorageSync(K_LOGIN_REDIRECT, target)
	}
	// #endif
}

export function getLoginRedirect(): string {
	return uni.getStorageSync<string>(K_LOGIN_REDIRECT) || ''
}

export function clearLoginRedirect(): void {
	uni.removeStorageSync(K_LOGIN_REDIRECT)
}

export function getH5OauthState(): string {
	return uni.getStorageSync<string>(K_H5_OAUTH_STATE) || ''
}

export function setH5OauthState(state: string): void {
	uni.setStorageSync(K_H5_OAUTH_STATE, state)
}

export function clearH5OauthState(): void {
	uni.removeStorageSync(K_H5_OAUTH_STATE)
}
