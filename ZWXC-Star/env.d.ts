/**
 * uni-app x 运行时全局类型占位。
 * 本工程未安装 @dcloudio/uni-app 类型包（node_modules 只有 pinia + typescript + Vue 编译链），
 * 因此声明全局 `uni`、`UniApp` 命名空间与 `getCurrentPages` 以让 tsc 能通过编译期检查。
 * 运行时由 HBuilderX 编译器注入，此处仅为 typecheck 兜底。
 */
declare function getCurrentPages(): any[]
declare namespace UniApp {
	type GetSystemInfoSyncResult = {
		platform?: string
		system?: string
		[key: string]: any
	}
	type GetDeviceInfoResult = {
		osName?: string
		platform?: string
		[key: string]: any
	}
	/** uni.request 成功回调 */
	type RequestSuccessCallbackResult = { data: unknown; statusCode: number; header?: Record<string, string> }
	/** uni.request / uni.showModal / 选择器失败回调 */
	type FailCallbackResult = { errMsg?: string; [key: string]: unknown }
	type RequestOptions = {
		url: string
		method?: string
		header?: Record<string, string>
		data?: unknown
		timeout?: number
		success?: (res: RequestSuccessCallbackResult) => void
		fail?: (err: FailCallbackResult) => void
		complete?: () => void
	}
	/** uni.uploadFile 成功回调，data 为后端返回的字符串 */
	type UploadFileSuccessCallbackResult = { data: string; statusCode?: number; errMsg?: string }
	type UploadFileOptions = {
		url: string
		filePath: string
		name?: string
		formData?: Record<string, unknown>
		header?: Record<string, string>
		success?: (res: UploadFileSuccessCallbackResult) => void
		fail?: (err: FailCallbackResult) => void
	}
	type ShowModalSuccessCallbackResult = { confirm?: boolean; cancel?: boolean; content?: string }
	type ShowModalOptions = {
		title?: string
		content?: string
		confirmText?: string
		cancelText?: string
		success?: (res: ShowModalSuccessCallbackResult) => void
		fail?: () => void
		complete?: () => void
	}
	type ChooseVideoSuccessCallbackResult = { tempFilePath?: string; size?: number; duration?: number }
	type ChooseVideoOptions = {
		sourceType?: string[]
		compressed?: boolean
		success?: (res: ChooseVideoSuccessCallbackResult) => void
		fail?: (err: FailCallbackResult) => void
	}
	type ChooseFileSuccessCallbackResult = { tempFilePaths?: string[]; tempFiles?: Array<{ size?: number; path?: string }> }
	type ChooseFileOptions = {
		count?: number
		extension?: string[]
		success?: (res: ChooseFileSuccessCallbackResult) => void
		fail?: (err: FailCallbackResult) => void
	}
	interface Uni {
		getWindowInfo(): { windowWidth: number; windowHeight: number; [key: string]: any }
		getSystemInfoSync(): GetSystemInfoSyncResult
		getDeviceInfo(): GetDeviceInfoResult
		request(options: RequestOptions): unknown
		uploadFile(options: UploadFileOptions): unknown
		showModal(options: ShowModalOptions): unknown
		getStorageSync<T = string>(key: string): T
		setStorageSync(key: string, data: unknown): void
		removeStorageSync(key: string): void
		chooseVideo(options: ChooseVideoOptions): unknown
		chooseFile(options: ChooseFileOptions): unknown
		[key: string]: any
	}
	type LoginOptions = any
	type RequestPaymentOptions = any
}
declare const uni: UniApp.Uni
