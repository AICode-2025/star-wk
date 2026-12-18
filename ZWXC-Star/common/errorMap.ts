/** 错误码提示映射（openapi.yaml：401 与 42205~42209） */
import { ApiError } from './request'

export function isAuthError(err: unknown): boolean {
	if (!(err instanceof ApiError)) return false
	if (err.httpStatus === 401) return true
	return err.code === 40101 || err.code === 40102
}

export function apiErrorMessage(err: unknown, fallback: string = '操作失败'): string {
	if (err instanceof ApiError) {
		switch (err.code) {
			case 40101:
				if (err.message.indexOf('禁用') >= 0 || err.message.indexOf('不可用') >= 0) return err.message
				return '登录已失效，请重新登录'
			case 40102:
				return '登录已过期，请重新登录'
			case 42205:
				return '该会员计划已下架，暂不可购买'
			case 42206:
				return '订单金额校验不一致，支付未完成；如已扣款请联系客服处理'
			case 42207:
				return '当前端不支持购买或支付，请在 Android 微信小程序中完成购买'
			case 42208:
				return '支付结果校验失败，请稍后查询订单或联系客服处理'
			case 42209:
				return '支付功能暂不可用，请稍后再试'
			case 42211:
				return err.message !== '' ? err.message : '微信授权已失效，请重新授权'
			case 40901:
				return '订单提交冲突，请重试'
			case 40902:
				return '订单状态已变更，请刷新后重试'
			case 42215:
				return '归因参数校验失败'
			case 42901:
				return '操作过于频繁，请稍后再试'
			case 50002:
				return '微信服务繁忙，请稍后再试'
			default:
				break
		}
		if (err.httpStatus === 401) return '登录已过期，请重新登录'
		if (err.message !== '') return err.message
	}
	if (err instanceof Error && err.message !== '') return err.message
	return fallback
}
