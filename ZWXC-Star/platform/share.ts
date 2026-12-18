/** 分享适配：空实现占位，各端后续补齐 */
export interface ShareParams {
	title: string
	path: string
	imageUrl?: string
	query?: Record<string, string>
}

export function share(_params: ShareParams): Promise<void> {
	return Promise.resolve()
}
