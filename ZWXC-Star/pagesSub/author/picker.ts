/**
 * 文件选择适配：非图片素材（视频/音频/文档）走系统选择器。
 * 平台差异集中在此，页面层只调用本模块。
 * 说明：参考源小程序用 u-upload（accept=video/all）走 chooseVideo / chooseFile，
 * 此处保持同等能力，失败时 reject，由页面降级为手动填写链接。
 * 归属：仅 pagesSub/author/write 使用，故放在分包目录，避免主包出现未使用 JS。
 */

export type PickKind = 'video' | 'audio' | 'doc'

/** 后端 my.api_upload_ext 白名单：jpg,jpeg,png,gif,webp,mp4,mp3,pdf,doc,docx,xls,xlsx,ppt,pptx,zip,rar */
export const AUDIO_EXT: string[] = ['mp3', 'wav', 'm4a', 'aac', 'flac', 'ogg']
export const DOC_EXT: string[] = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'zip', 'rar']

/** 后端 my.api_upload_max = 200MB */
const MAX_SIZE = 200 * 1024 * 1024

function toMB(size: number): string {
	return String(Math.round(size / 1024 / 1024))
}

/**
 * 选择视频，返回本地临时路径；用户取消返回 ''，平台不支持时 reject。
 */
export function pickVideo(): Promise<string> {
	return new Promise<string>((resolve, reject) => {
		uni.chooseVideo({
			sourceType: ['album', 'camera'],
			compressed: true,
			success: (res) => {
				const path = res.tempFilePath === undefined || res.tempFilePath === null ? '' : String(res.tempFilePath)
				if (path === '') {
					reject(new Error('未获取到视频文件'))
					return
				}
				const size = Number(res.size === undefined || res.size === null ? 0 : res.size)
				if (size > MAX_SIZE) {
					reject(new Error('视频超过 ' + toMB(MAX_SIZE) + 'MB 限制'))
					return
				}
				resolve(path)
			},
			fail: (err) => reject(new Error(err.errMsg === undefined ? '选择视频失败' : String(err.errMsg)))
		})
	})
}

/**
 * 选择文件（音频/文档），返回本地临时路径；用户取消返回 ''，平台不支持时 reject。
 */
export function pickFile(kind: PickKind): Promise<string> {
	return new Promise<string>((resolve, reject) => {
		const ext = kind === 'audio' ? AUDIO_EXT : DOC_EXT
		uni.chooseFile({
			count: 1,
			extension: ext,
			success: (res) => {
				const paths = res.tempFilePaths === undefined || res.tempFilePaths === null ? [] : res.tempFilePaths
				if (paths.length === 0) {
					reject(new Error('未获取到文件'))
					return
				}
				const files = res.tempFiles
				if (files !== undefined && files !== null && files.length > 0) {
					const size = Number(files[0].size)
					if (size > MAX_SIZE) {
						reject(new Error('文件超过 ' + toMB(MAX_SIZE) + 'MB 限制'))
						return
					}
				}
				resolve(String(paths[0]))
			},
			fail: (err) => reject(new Error(err.errMsg === undefined ? '选择文件失败' : String(err.errMsg)))
		})
	})
}

/** 按素材类型选择文件：video 走 chooseVideo，其余走 chooseFile */
export function pickMedia(kind: PickKind): Promise<string> {
	return kind === 'video' ? pickVideo() : pickFile(kind)
}
