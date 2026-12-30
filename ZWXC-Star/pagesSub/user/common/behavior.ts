/** 用户行为记录展示辅助（纯函数，无副作用） */
import type { ContentType, DownloadRecordType } from '../../../types/behavior'

export function contentTypeLabel(type: ContentType): string {
	if (type === 'resource') return '资源'
	if (type === 'article') return '资讯'
	if (type === 'weekly') return '周报'
	return '内容'
}

export function downloadRecordTypeLabel(type: DownloadRecordType): string {
	if (type === 'download') return '文件下载'
	if (type === 'link') return '外链跳转'
	return '记录'
}

export function channelLabel(channel: string): string {
	if (channel === 'pc') return 'PC'
	if (channel === 'h5') return 'H5'
	if (channel === 'mp') return '小程序'
	if (channel === 'app') return 'App'
	if (channel === 'web') return 'WEB'
	return ''
}

/** 打开收藏/浏览历史/下载记录对应的内容详情页 */
export function openBehaviorContent(contentType: ContentType, contentId: number): void {
	if (contentId <= 0) return
	if (contentType === 'resource') {
		uni.navigateTo({ url: '/pages/sucai/detail?id=' + contentId })
		return
	}
	const suffix = contentType === 'weekly' ? '&type=weekly' : ''
	uni.navigateTo({ url: '/pages/article/detail?id=' + contentId + suffix })
}
