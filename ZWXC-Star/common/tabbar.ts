/** 原生 tabBar 隐藏：底部导航统一用自绘 components/app-tabbar，
 *  四个 tab 页在 onShow 各调一次，避免只在 onMounted 隐藏后切回页面又露出原生层。 */

/** 与 pages.json tabBar.list 的 pagePath 保持一致 */
const TAB_ROUTES: string[] = [
	'pages/index/index',
	'pages/sucai/index',
	'pages/article/index',
	'pages/mine/index'
]

function currentRoute(): string {
	const pages = getCurrentPages() as unknown as Array<{ route?: string }>
	if (pages.length === 0) return ''
	const top = pages[pages.length - 1]
	return top && top.route ? top.route : ''
}

/** 只在当前页确实是 tab 页时隐藏原生 tabBar。
 *  H5 与小程序对非 tab 页调用都会失败（`hideTabBar:fail not TabBar page`），
 *  页面栈未就绪、route 取不到时同样不调用，避免盲调；失败时留一条 warn 便于定位，不静默吞掉。 */
export function hideNativeTabbar(): void {
	const route = currentRoute()
	if (TAB_ROUTES.indexOf(route) < 0) return
	uni.hideTabBar({
		animation: false,
		fail: () => {
			console.warn('[tabbar] hideTabBar 未生效，route=' + route)
		}
	})
}
