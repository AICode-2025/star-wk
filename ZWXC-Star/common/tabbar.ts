/** 原生 tabBar 隐藏 + 自绘底部导航的选中态解析。
 *  四个 tab 页在 onShow 各调一次 hideNativeTabbar，避免只在 onMounted 隐藏后切回页面又露出原生层；
 *  非 tab 页（二级/三级页）同样渲染 components/app-tabbar，选中态由 resolveTabIndex 按分区推断。 */

/** 与 pages.json tabBar.list 的 pagePath 保持一致 */
const TAB_ROUTES: string[] = [
	'pages/index/index',
	'pages/sucai/index',
	'pages/article/index',
	'pages/mine/index'
]

/** 非 tab 页按「所属主 tab」归位：详情页/收藏/订单等进入后底部仍高亮进入它的那个主 tab。
 *  顺序有意义，前缀不重叠；未命中时回落到最近一次停留的 tab。 */
const TAB_PREFIXES: Array<{ prefix: string; index: number }> = [
	{ prefix: 'pages/index/', index: 0 },
	{ prefix: 'pages/sucai/', index: 1 },
	{ prefix: 'pages/article/', index: 2 },
	{ prefix: 'pages/topic/', index: 2 },
	{ prefix: 'pages/weekly/', index: 2 },
	{ prefix: 'pages/author/', index: 2 },
	{ prefix: 'pages/mine/', index: 3 },
	{ prefix: 'pages/resource/', index: 3 },
	{ prefix: 'pages/member-zone/', index: 3 },
	{ prefix: 'pages/vip/', index: 3 },
	{ prefix: 'pagesSub/user/', index: 3 },
	{ prefix: 'pagesSub/trade/', index: 3 },
	{ prefix: 'pagesSub/author/', index: 3 }
]

/** 栏体高度（与 app-tabbar 的 .bar 保持一致） */
const TABBAR_BAR_HEIGHT = 56

/** 最近一次停留的主 tab：深链或未归类的页面（搜索、解锁方式等）沿用它 */
let lastTabIndex = 0

function currentRoute(): string {
	const pages = getCurrentPages() as unknown as Array<{ route?: string }>
	if (pages.length === 0) return ''
	const top = pages[pages.length - 1]
	return top && top.route ? top.route : ''
}

/** 精确匹配 tab 页路由，非 tab 页返回 -1 */
export function tabRouteIndex(route: string): number {
	return TAB_ROUTES.indexOf(route)
}

/** 路由 → 主 tab 下标（0 首页 / 1 素材 / 2 资讯 / 3 我的） */
export function resolveTabIndex(route: string): number {
	const exact = tabRouteIndex(route)
	if (exact >= 0) return exact
	for (let i = 0; i < TAB_PREFIXES.length; i++) {
		const item = TAB_PREFIXES[i]
		if (route.indexOf(item.prefix) === 0) return item.index
	}
	return lastTabIndex
}

/** 底部导航总高（栏体 + 安全区）：页面底部留白与贴底元素偏移都用它，
 *  避免各页面重复调 getWindowInfo 得到不一致的值。 */
export function tabbarTotalHeight(): number {
	const info = uni.getWindowInfo()
	let safe = 0
	if (info.safeAreaInsets) safe = info.safeAreaInsets.bottom
	return TABBAR_BAR_HEIGHT + safe
}

/** 只在当前页确实是 tab 页时隐藏原生 tabBar，并记录当前主 tab。
 *  H5 与小程序对非 tab 页调用都会失败（`hideTabBar:fail not TabBar page`），
 *  页面栈未就绪、route 取不到时同样不调用，避免盲调；失败时留一条 warn 便于定位，不静默吞掉。 */
export function hideNativeTabbar(): void {
	const route = currentRoute()
	const index = tabRouteIndex(route)
	if (index < 0) return
	lastTabIndex = index
	uni.hideTabBar({
		animation: false,
		fail: () => {
			console.warn('[tabbar] hideTabBar 未生效，route=' + route)
		}
	})
}
