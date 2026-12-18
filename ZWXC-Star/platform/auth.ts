/** 登录适配：仅微信登录（小程序 uni.login code → POST /auth/wechat-login；
 *  H5 公众号网页授权 → GET /auth/h5/authorize + POST /auth/h5/callback），
 *  不提供独立注册/短信/账号密码登录。平台差异收口在此，页面只调用 platform/auth 与 stores/user。
 */
import { wechatLogin, h5OauthAuthorize, h5OauthCallback, getMe, logout as logoutApi } from '../api/auth'
import { getToken, setToken, clearToken, clearUserinfo, getH5OauthState, setH5OauthState, clearH5OauthState } from '../common/storage'
import { env } from '../common/env'
import type { H5OauthAuthorizeData, MeData, WechatLoginData } from '../types/auth'

/** 登录形态：微信小程序 / H5 公众号网页授权 / 其余端给出引导 */
export type LoginMode = 'mp-weixin' | 'h5' | 'unsupported'

/** 当前端是否为微信小程序：平台差异收口在此，页面不写条件编译 */
export function isMpWeixin(): boolean {
	// #ifdef MP-WEIXIN
	return true
	// #endif
	return false
}

export function getLoginMode(): LoginMode {
	// #ifdef MP-WEIXIN
	return 'mp-weixin'
	// #endif
	// #ifdef H5
	return env.h5OauthEnabled ? 'h5' : 'unsupported'
	// #endif
	return 'unsupported'
}

/** 当前端是否使用 H5 公众号网页授权登录 */
export function isH5Oauth(): boolean {
	return getLoginMode() === 'h5'
}

function errText(e: unknown, fallback: string): string {
	if (e instanceof Error && e.message !== '') return e.message
	if (typeof e === 'string' && e !== '') return e
	return fallback
}

/** 微信登录：uni.login 取 code → POST /auth/wechat-login；返回会话数据由 store 保存 token/user/purchase */
export function loginByWechat(): Promise<WechatLoginData> {
	// #ifdef MP-WEIXIN
	return new Promise<WechatLoginData>((resolve, reject) => {
		uni.login({
			provider: 'weixin',
			success: (res: unknown) => {
				const code = String((res as unknown as { code?: string }).code || '')
				if (code === '') {
					reject(new Error('微信登录失败：未获取到登录凭证'))
					return
				}
				wechatLogin(code).then((data) => {
					setToken(data.token)
					resolve(data)
				}).catch(reject)
			},
			fail: (err: unknown) => {
				reject(new Error(errText(err, '微信登录失败')))
			}
		} as unknown as UniApp.LoginOptions)
	})
	// #endif
	return Promise.reject(new Error('当前端不支持微信登录，请在微信小程序中打开'))
}

/** H5 网页授权第一步：GET /auth/h5/authorize，保存一次性 state 后跳转微信授权页 */
export function startH5Oauth(): Promise<H5OauthAuthorizeData> {
	// #ifdef H5
	return h5OauthAuthorize().then((data) => {
		if (data.authorize_url === '' || data.state === '') {
			return Promise.reject(new Error('微信授权地址获取失败，请重试'))
		}
		setH5OauthState(data.state)
		const win = window as unknown as { location: { href: string } }
		win.location.href = data.authorize_url
		return data
	})
	// #endif
	return Promise.reject(new Error('当前端不支持 H5 微信授权登录'))
}

/** H5 网页授权第二步：校验本地 state，POST /auth/h5/callback 换会话并写入 token */
export function completeH5Oauth(code: string, state: string): Promise<WechatLoginData> {
	// #ifdef H5
	if (code === '' || state === '') {
		return Promise.reject(new Error('微信授权回调参数缺失，请重新授权'))
	}
	const expected = getH5OauthState()
	clearH5OauthState()
	if (expected === '' || expected !== state) {
		return Promise.reject(new Error('微信授权校验失败，请重新授权'))
	}
	return h5OauthCallback(code, state).then((data) => {
		setToken(data.token)
		return data
	})
	// #endif
	return Promise.reject(new Error('当前端不支持 H5 微信授权登录'))
}

/** GET /auth/me：当前用户、会员摘要与 purchase */
export function fetchMe(): Promise<MeData> {
	return getMe()
}

/** 退出登录：通知服务端（无状态 JWT）后清理本地 token/userinfo */
export function logout(): Promise<void> {
	if (getToken() === '') {
		clearToken()
		clearUserinfo()
		return Promise.resolve()
	}
	return logoutApi().then(() => {
		clearToken()
		clearUserinfo()
	}).catch(() => {
		clearToken()
		clearUserinfo()
	})
}
