/** 全站唯一请求入口：
 *  - post：旧版接口兼容（{status,msg,data}，全部 POST）；
 *  - get / postApi：新契约接口（openapi.yaml，统一响应 {code,message,data,request_id}）。
 *  统一携带：Authorization: <token>（无 Bearer 前缀）、X-Client-Platform、X-Client-OS；不传 tenant_id。
 */
import { env } from './env'
import { getToken, clearToken, clearUserinfo, recordLoginRedirect } from './storage'
import { clientPlatform, clientOs } from '../platform/env'
import type { ApiEnvelope, ApiErrorBody, ApiResponse, ValidationErrorData } from '../types/api'
import { API_SUCCESS, API_ERROR, API_UNAUTHORIZED, API_NO_PERMISSION, API_CODE_SUCCESS } from '../types/api'

let redirecting = false

/** 后端 JwtAuth.php:19-23 在「缺 token / token 格式错」时返回 status=201（config/my.php:29 errorCode），
 *  并非 101；只有 msg 命中这几条鉴权文案才按未登录处理，其余 201 仍是业务错误（正常 toast）。
 */
const AUTH_FAIL_MSGS: string[] = ['token不能为空', 'token格式错误', 'token失效', '登录过期，请重新打开小程序']

function isAuthFail(status: number, msg: string): boolean {
	if (status === API_UNAUTHORIZED) return true
	// JwtAuth.php:48-51：token 校验失败是 102 +「token失效」，不是 101，也需回登录页
	if (status === API_NO_PERMISSION && msg === 'token失效') return true
	if (status !== API_ERROR) return false
	return AUTH_FAIL_MSGS.indexOf(msg) >= 0
}

function currentRoute(): string {
	try {
		const pages = getCurrentPages() as unknown as Array<{ route?: string }>
		if (pages && pages.length > 0) {
			const top = pages[pages.length - 1]
			return top !== undefined && typeof top.route === 'string' ? top.route : ''
		}
	} catch (e) {
		return ''
	}
	return ''
}

function goLogin(): void {
	if (redirecting) return
	redirecting = true
	clearToken()
	clearUserinfo()
	// #ifdef H5
	// H5 授权登录后回跳原页（记录必须在 reLaunch 改写 hash 之前）
	recordLoginRedirect()
	// #endif
	uni.reLaunch({ url: '/pages/login/index' })
	setTimeout(() => { redirecting = false }, 1500)
}

/** 新契约 401：清 token/userinfo 并跳登录；已在登录页时不重复跳转 */
function redirectToLogin(): void {
	if (redirecting) return
	if (currentRoute().indexOf('pages/login/') === 0) return
	redirecting = true
	clearToken()
	clearUserinfo()
	// #ifdef H5
	recordLoginRedirect()
	// #endif
	uni.navigateTo({
		url: '/pages/login/index',
		fail: () => {
			uni.reLaunch({ url: '/pages/login/index' })
		}
	})
	setTimeout(() => { redirecting = false }, 1500)
}

function buildHeaders(extra?: Record<string, string>, includeAuth: boolean = true): Record<string, string> {
	const header: Record<string, string> = {
		'Content-Type': 'application/json',
		'Accept': 'application/json',
		'X-App-Code': env.appCode,
		'X-Client-Platform': clientPlatform(),
		'X-Client-OS': clientOs()
	}
	const token = includeAuth ? getToken() : ''
	if (token !== '') header['Authorization'] = token
	if (extra !== undefined) {
		for (const key in extra) header[key] = extra[key]
	}
	return header
}

export interface RequestOptions {
	data?: Record<string, unknown>
	needAuth?: boolean
	toastError?: boolean
}

export function post<T>(path: string, options: RequestOptions = {}): Promise<T> {
	const { data = {}, toastError = true } = options
	const header = buildHeaders()

	return new Promise<T>((resolve, reject) => {
		uni.request({
			url: env.apiUrl + '/' + path,
			method: 'POST',
			header,
			data,
			timeout: env.timeout,
			success: (res) => {
				const body = res.data as ApiResponse<T>
				if (body.status === API_SUCCESS) {
					resolve(body.data as T)
					return
				}
				if (isAuthFail(body.status, body.msg || '')) {
					goLogin()
					reject(new Error(body.msg || '登录已过期'))
					return
				}
				if (body.status === API_NO_PERMISSION) {
					if (toastError) uni.showToast({ title: body.msg || '无权限访问', icon: 'none' })
					reject(new Error(body.msg || '无权限访问'))
					return
				}
				if (toastError) uni.showToast({ title: body.msg || '请求失败', icon: 'none' })
				reject(new Error(body.msg || '请求失败'))
			},
			fail: (err) => {
				if (toastError) uni.showToast({ title: '网络异常', icon: 'none' })
				reject(err)
			}
		})
	})
}

/** 新契约接口错误：保留 code / HTTP 状态 / request_id 供页面区分错误码 */
export class ApiError extends Error {
	code: number
	httpStatus: number
	requestId: string
	data: ValidationErrorData | null

	constructor(message: string, code: number, httpStatus: number, requestId: string = '', data: ValidationErrorData | null = null) {
		super(message)
		this.name = 'ApiError'
		this.code = code
		this.httpStatus = httpStatus
		this.requestId = requestId
		this.data = data
	}
}

export type QueryValue = string | number | boolean | undefined | null

export interface GetOptions {
	/** 是否由请求层统一 toast 错误；详情页等需要自有错误态的传 false */
	toastError?: boolean
	/** 跳过 401 自动跳登录（登录/登出等显式处理的接口用） */
	skipAuthRedirect?: boolean
}

export interface ApiPostOptions {
	body?: Record<string, unknown>
	headers?: Record<string, string>
	toastError?: boolean
	skipAuthRedirect?: boolean
	/** 公开匿名接口不附 JWT（如 POST /attribution/visits） */
	anonymous?: boolean
}

function buildQuery(params?: Record<string, QueryValue>): string {
	if (!params) return ''
	const parts: string[] = []
	for (const key in params) {
		const value = params[key]
		if (value === undefined || value === null || value === '') continue
		parts.push(encodeURIComponent(key) + '=' + encodeURIComponent(String(value)))
	}
	return parts.length > 0 ? '?' + parts.join('&') : ''
}

function toastErrorMessage(message: string): void {
	uni.showToast({ title: message !== '' ? message : '请求失败', icon: 'none' })
}

function parseError(
	resData: unknown,
	statusCode: number,
	toastError: boolean,
	skipAuthRedirect: boolean
): ApiError {
	let message = '请求失败'
	let code = -1
	let requestId = ''
	let data: ValidationErrorData | null = null
	const raw = resData as Record<string, unknown> | null
	const body = raw !== null && typeof raw === 'object'
		? raw as Partial<ApiEnvelope<unknown>> & Partial<ApiErrorBody>
		: null
	if (body !== null) {
		if (typeof body.message === 'string' && body.message !== '') message = body.message
		if (typeof body.code === 'number') code = body.code
		if (typeof body.request_id === 'string') requestId = body.request_id
		const rawData = body.data as unknown
		if (rawData !== null && rawData !== undefined && typeof rawData === 'object' && 'fields' in rawData) {
			data = rawData as ValidationErrorData
		}
	} else if (statusCode > 0) {
		message = '请求失败（HTTP ' + statusCode + '）'
	}

	const unauthorized = statusCode === 401 || code === 40101 || code === 40102
	if (unauthorized && !skipAuthRedirect) {
		clearToken()
		clearUserinfo()
		const authMessage = message !== '' ? message : '登录已过期，请重新登录'
		if (toastError) toastErrorMessage(authMessage)
		redirectToLogin()
		return new ApiError(authMessage, code, statusCode, requestId, data)
	}
	if (toastError) toastErrorMessage(message)
	return new ApiError(message, code, statusCode, requestId, data)
}

function parseEnvelope<T>(
	resData: unknown,
	statusCode: number,
	toastError: boolean,
	skipAuthRedirect: boolean
): { ok: boolean; data?: T; error?: ApiError } {
	const raw = resData as Record<string, unknown> | null
	const body = raw !== null && typeof raw === 'object'
		? raw as Partial<ApiEnvelope<T>> & Partial<ApiErrorBody>
		: null
	if (statusCode >= 200 && statusCode < 300 && body !== null && body.code === API_CODE_SUCCESS && 'data' in body) {
		return { ok: true, data: body.data as T }
	}
	return { ok: false, error: parseError(resData, statusCode, toastError, skipAuthRedirect) }
}

function networkError(toastError: boolean): ApiError {
	const message = '网络异常，请稍后重试'
	if (toastError) toastErrorMessage(message)
	return new ApiError(message, -1, 0)
}

/** GET 请求：解包统一响应 {code,message,data,request_id}，非 0 / HTTP 非 2xx 统一抛 ApiError */
export function get<T>(path: string, params?: Record<string, QueryValue>, options: GetOptions = {}): Promise<T> {
	const { toastError = true, skipAuthRedirect = false } = options
	const cleanPath = path.charAt(0) === '/' ? path.substring(1) : path
	const url = env.apiUrl + '/' + cleanPath + buildQuery(params)
	const header = buildHeaders()

	return new Promise<T>((resolve, reject) => {
		uni.request({
			url,
			method: 'GET',
			header,
			timeout: env.timeout,
			success: (res) => {
				const statusCode = Number(res.statusCode || 0)
				const parsed = parseEnvelope<T>(res.data, statusCode, toastError, skipAuthRedirect)
				if (parsed.ok) {
					resolve(parsed.data as T)
					return
				}
				reject(parsed.error as ApiError)
			},
			fail: () => {
				reject(networkError(toastError))
			}
		})
	})
}

export interface ApiDeleteOptions {
	headers?: Record<string, string>
	toastError?: boolean
	skipAuthRedirect?: boolean
}

interface SendApiOptions extends ApiDeleteOptions {
	body?: Record<string, unknown>
	anonymous?: boolean
}

function sendApi<T>(method: 'POST' | 'DELETE', path: string, options: SendApiOptions = {}): Promise<T> {
	const {
		body = {},
		headers = {},
		toastError = true,
		skipAuthRedirect = false,
		anonymous = false
	} = options
	const cleanPath = path.charAt(0) === '/' ? path.substring(1) : path
	const url = env.apiUrl + '/' + cleanPath
	const header = buildHeaders(headers, !anonymous)

	return new Promise<T>((resolve, reject) => {
		uni.request({
			url,
			method,
			header,
			data: body,
			timeout: env.timeout,
			success: (res) => {
				const statusCode = Number(res.statusCode || 0)
				const parsed = parseEnvelope<T>(res.data, statusCode, toastError, skipAuthRedirect)
				if (parsed.ok) {
					resolve(parsed.data as T)
					return
				}
				reject(parsed.error as ApiError)
			},
			fail: () => {
				reject(networkError(toastError))
			}
		})
	})
}

/** POST 请求：解包统一响应，支持自定义头（Idempotency-Key）与 201 */
export function postApi<T>(path: string, options: ApiPostOptions = {}): Promise<T> {
	return sendApi<T>('POST', path, options)
}

/** DELETE 请求：解包统一响应（收藏 / 浏览历史 / 下载记录的删除与清空） */
export function deleteApi<T>(path: string, options: ApiDeleteOptions = {}): Promise<T> {
	return sendApi<T>('DELETE', path, options)
}

/** 上传单独通道（multipart）：带 X-App-Code 与 token，不带 tenant_id */
export function upload(filePath: string, formData: Record<string, string> = {}): Promise<string> {
	return new Promise<string>((resolve, reject) => {
		uni.uploadFile({
			url: env.apiUrl + '/Upload/upload',
			filePath,
			name: 'file',
			formData,
			header: {
				'X-App-Code': env.appCode,
				'X-Client-Platform': clientPlatform(),
				'X-Client-OS': clientOs(),
				'Authorization': getToken()
			},
			success: (res) => {
				// 后端 Upload/upload 的 data 直接是文件 url 字符串（见 xcwk-server Base.php upload()）
				const body = JSON.parse(res.data) as ApiResponse<string>
				if (body.status === API_SUCCESS && typeof body.data === 'string' && body.data !== '') resolve(body.data)
				else reject(new Error(body.msg || '上传失败'))
			},
			fail: reject
		})
	})
}
