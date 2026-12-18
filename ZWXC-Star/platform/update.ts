/** 更新检查适配：空实现占位 */
export interface UpdateInfo {
	hasUpdate: boolean
	version?: string
	url?: string
}

export function check(): Promise<UpdateInfo> {
	return Promise.resolve({ hasUpdate: false })
}
