/** 下载适配：短时签名 URL 的消费方式按端收口在此（页面不写端判断）。
 *  契约：GET /resources/{resource_id}/download-url 返回 SignedDownloadUrl { url, expires_at, expires_in }；
 *  url 为短时签名 GET URL（本地 mock 返回 /api/downloads/local?token=... 相对路径），不可缓存复用。
 *  H5 直接打开/下载；App 下载到临时文件后打开；mp-weixin 复制链接并提示到浏览器打开。
 */
import { env } from '../common/env'

/** 把接口返回的 url 补全为可直接访问的地址：绝对地址原样使用，相对地址拼站点根（siteRoot） */
export function resolveDownloadUrl(rawUrl: string): string {
	const url: string = String(rawUrl || '').trim()
	if (url === '') return ''
	const lower: string = url.toLowerCase()
	if (lower.indexOf('http://') === 0 || lower.indexOf('https://') === 0) return url
	if (url.charAt(0) === '/') return env.siteRoot + url
	return env.siteRoot + '/' + url
}

function copyDownloadLink(url: string): Promise<void> {
	return new Promise<void>((resolve, reject) => {
		uni.setClipboardData({
			data: url,
			success: () => {
				uni.showToast({ title: '链接已复制，请在浏览器打开', icon: 'none' })
				resolve()
			},
			fail: () => reject(new Error('复制下载链接失败，请重试'))
		})
	})
}

/** 无法直接下载时的兜底：弹窗提示并允许复制短时下载链接（链接约 5 分钟内有效） */
function promptCopyLink(url: string, reason: string): Promise<void> {
	const tip: string = reason !== '' ? reason : '当前端暂不支持直接保存文件'
	return new Promise<void>((resolve, reject) => {
		uni.showModal({
			title: '下载提示',
			content: tip + '，是否复制下载链接到浏览器打开？（链接约 5 分钟内有效）',
			confirmText: '复制链接',
			cancelText: '取消',
			success: (res) => {
				if (!res.confirm) {
					resolve()
					return
				}
				copyDownloadLink(url).then(() => resolve()).catch((err: unknown) => reject(err))
			},
			fail: () => resolve()
		})
	})
}

/** H5：新窗口打开签名地址；被拦截时退回当前窗口跳转（文件流响应会触发浏览器下载） */
function openOnH5(url: string): Promise<void> {
	// #ifdef H5
	const win = window as unknown as {
		open: (targetUrl: string, target: string) => unknown
		location: { href: string }
	}
	let opened: unknown = null
	try {
		opened = win.open(url, '_blank')
	} catch (e) {
		opened = null
	}
	if (opened === null || opened === undefined) {
		win.location.href = url
	}
	// #endif
	return Promise.resolve()
}

interface DownloadFileResult {
	statusCode?: number
	tempFilePath?: string
}

interface UniDownloadLike {
	downloadFile?: (options: {
		url: string
		success?: (res: DownloadFileResult) => void
		fail?: (err: unknown) => void
	}) => void
	openDocument?: (options: {
		filePath: string
		showMenu?: boolean
		success?: () => void
		fail?: (err: unknown) => void
	}) => void
}

/** App：downloadFile 下载到临时文件后 openDocument 打开；不支持时退回复制链接提示 */
function downloadOnApp(url: string): Promise<void> {
	const u = uni as unknown as UniDownloadLike
	if (typeof u.downloadFile !== 'function') {
		return promptCopyLink(url, '当前端暂不支持应用内下载')
	}
	return new Promise<void>((resolve, reject) => {
		u.downloadFile!({
			url: url,
			success: (res) => {
				const status: number = Number(res.statusCode || 0)
				const path: string = String(res.tempFilePath || '')
				if (status >= 400) {
					if (status === 403) {
						reject(new Error('下载链接已失效或已过期，请重新点击下载'))
					} else {
						reject(new Error('文件下载失败（HTTP ' + status + '）'))
					}
					return
				}
				if (path === '') {
					reject(new Error('文件下载失败，请稍后重试'))
					return
				}
				if (typeof u.openDocument !== 'function') {
					promptCopyLink(url, '文件已下载').then(() => resolve())
					return
				}
				u.openDocument!({
					filePath: path,
					showMenu: true,
					success: () => resolve(),
					fail: () => {
						uni.showModal({
							title: '文件已下载',
							content: '当前格式无法直接预览，是否复制下载链接到浏览器打开？',
							confirmText: '复制链接',
							cancelText: '关闭',
							success: (m) => {
								if (!m.confirm) {
									resolve()
									return
								}
								copyDownloadLink(url).then(() => resolve()).catch((err: unknown) => reject(err))
							},
							fail: () => resolve()
						})
					}
				})
			},
			fail: () => reject(new Error('下载失败，请检查网络后重试'))
		})
	})
}

/** 消费短时签名下载地址（各端实现收敛在此）：resolve 表示已打开/已提示用户 */
export function openDownloadUrl(rawUrl: string): Promise<void> {
	const url: string = resolveDownloadUrl(rawUrl)
	if (url === '') return Promise.reject(new Error('下载地址无效，请稍后重试'))
	// #ifdef H5
	return openOnH5(url)
	// #endif
	// #ifdef MP-WEIXIN
	return promptCopyLink(url, '微信小程序暂不支持直接保存文件')
	// #endif
	// #ifdef APP-ANDROID || APP-IOS || APP-HARMONY
	return downloadOnApp(url)
	// #endif
	return promptCopyLink(url, '当前端暂不支持直接保存文件')
}
