/** 登录/账号接口（openapi.yaml）：仅微信登录，无独立注册 */
import { get, postApi, type GetOptions } from '../common/request'
import type { H5OauthAuthorizeData, MeData, WechatLoginData } from '../types/auth'

/** POST /auth/wechat-login：小程序 code 换 JWT（30 天）；失败由调用方按错误码提示 */
export function wechatLogin(code: string): Promise<WechatLoginData> {
	return postApi<WechatLoginData>('auth/wechat-login', {
		body: { code },
		toastError: false,
		skipAuthRedirect: true
	})
}

/** GET /auth/h5/authorize：取 H5 微信网页授权地址与一次性 state（公开） */
export function h5OauthAuthorize(): Promise<H5OauthAuthorizeData> {
	return get<H5OauthAuthorizeData>('auth/h5/authorize', undefined, {
		toastError: false,
		skipAuthRedirect: true
	})
}

/** POST /auth/h5/callback：code + state 换 JWT（公开，响应同 WechatLoginData）；失败由调用方按错误码提示 */
export function h5OauthCallback(code: string, state: string): Promise<WechatLoginData> {
	return postApi<WechatLoginData>('auth/h5/callback', {
		body: { code, state },
		toastError: false,
		skipAuthRedirect: true
	})
}

/** GET /auth/me：当前用户资料、会员摘要与 purchase */
export function getMe(options: GetOptions = {}): Promise<MeData> {
	return get<MeData>('auth/me', undefined, options)
}

/** POST /auth/logout：无状态 JWT，服务端确认后返回成功，客户端清本地 token */
export function logout(): Promise<null> {
	return postApi<null>('auth/logout', {
		body: {},
		toastError: false,
		skipAuthRedirect: true
	})
}
