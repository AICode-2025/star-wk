/** 路由守卫：uni-app x 用 uni.onBeforeAppRoute（用户约束 4，非 addInterceptor） */
import { getToken, recordLoginRedirect } from './storage'
import { isLoginWhitelist } from './const'

/**
 * 路由路径常量。key = 参照 wxapp 跳转目标语义，value = H5 实际路径（hash 路由以 / 开头）。
 * 参照 JS 中 navigateTo/switchTab/redirectTo/reLaunch 的目标路径按「映射与验证契约」换成 H5 路径；
 * 平台差异（登录/支付/分享/导航）仍走 platform/ 与 uni API，本表只统一路径字面量。
 */
export const ROUTES = {
	/** 参照 tabBar 四页：首页 / 素材 / 资讯（article）/ 我的 */
	home: '/pages/index/index',
	sucai: '/pages/sucai/index',
	sign: '/pages/sign/index',
	article: '/pages/article/index',
	/** 旧专题页保留，不再作为资讯 tab */
	topic: '/pages/topic/index',
	mine: '/pages/mine/index',
	/** 参照主包页 */
	vip: '/pages/vip/index',
	resource: '/pages/resource/index',
	profile: '/pagesSub/user/profile',
	withdrawRecord: '/pagesSub/user/withdraw-record',
	authorCenter: '/pagesSub/author/center',
	authorWrite: '/pagesSub/author/write',
	authorContent: '/pagesSub/author/content',
	authorHome: '/pages/author/home',
	webview: '/pages/webview/index',
	login: '/pages/login/index',
	bind: '/pages/bind/index',
	intro: '/pages/intro/index',
	/** 参照分包页：templete/detail-simple 与 detail-doc 同为 sucai/detail */
	sucaiDetail: '/pages/sucai/detail',
	articleDetail: '/pages/article/detail',
	weekly: '/pages/weekly/index',
	topicDetail: '/pages/topic/detail',
	fav: '/pagesSub/user/fav',
	history: '/pagesSub/user/history',
	downloadRecords: '/pagesSub/user/download-records',
	/** H5 独有页（参照无对应，按契约保留） */
	search: '/pages/search/index',
	payResult: '/pages/pay/result',
	unlock: '/pages/unlock/index',
	authorOrder: '/pagesSub/author/order',
	purchased: '/pagesSub/trade/purchased',
	orderList: '/pagesSub/trade/order-list',
	signDetail: '/pagesSub/user/sign-detail',
	spreadApply: '/pagesSub/user/spread-apply',
	spreadUser: '/pagesSub/user/spread-user',
	spreadRebate: '/pagesSub/user/spread-rebate',
	withdraw: '/pagesSub/user/withdraw',
	authorApply: '/pagesSub/user/author-apply',
	report: '/pagesSub/user/report',
	setting: '/pagesSub/user/setting',
	subscribe: '/pagesSub/user/subscribe',
	privacy: '/pagesSub/user/privacy',
	agreement: '/pagesSub/user/agreement',
	refund: '/pagesSub/user/refund',
	cancelAccount: '/pagesSub/user/cancel-account'
} as const

/** tabBar 顺序：首页→素材→资讯→我的，供 switchTab 校验/调用 */
export const TAB_ROUTES = [ROUTES.home, ROUTES.sucai, ROUTES.article, ROUTES.mine] as const

function routePath(url: string): string {
	return url.split('?')[0].replace(/^\//, '')
}

/** 注册前置路由守卫；在 App.uvue 的 onLaunch 调用一次 */
export function setupRouteGuard(): void {
	// #ifdef APP || MP-WEIXIN || H5
	uni.onBeforeAppRoute((event: { to?: string; from?: string }) => {
		const to = event.to || ''
		const path = routePath(to)
		if (!path) return true
		if (getToken()) return true
		if (isLoginWhitelist(path)) return true
		if (path.indexOf('pages/login/') === 0) return true
		// #ifdef H5
		// 记录被拦截的站内路由，微信网页授权成功后回跳（App/小程序不写入）
		recordLoginRedirect(to.indexOf('/') === 0 ? to : '/' + to)
		// #endif
		uni.reLaunch({ url: ROUTES.login })
		return false
	})
	// #endif
}

export { routePath }
