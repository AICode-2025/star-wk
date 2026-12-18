/** 全局常量：材料类型、解锁方式等，取值以契约为准 */
export const SUCAI_TYPES = [
	{ value: '', label: '全部' },
	{ value: 'image', label: '图文' },
	{ value: 'video', label: '视频' },
	{ value: 'audio', label: '音频' },
	{ value: 'doc', label: '文档' },
	{ value: 'pan', label: '网盘' }
] as const

export const LOGIN_WHITELIST = [
	'pages/login/index',
	'pages/index/index',
	'pages/sucai/index',
	'pages/resource/index',
	'pages/vip/index',
	'pages/sucai/detail',
	'pages/article/index',
	'pages/article/detail',
	'pages/weekly/index',
	'pages/topic/detail',
	'pages/search/index',
	'pages/webview/index'
] as const

export function isLoginWhitelist(route: string): boolean {
	return (LOGIN_WHITELIST as readonly string[]).indexOf(route) >= 0
}
