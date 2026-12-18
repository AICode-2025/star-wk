/** 客服适配：空实现占位 */
export interface CsContext {
	sucaiId?: number
	orderNo?: string
}

export function open(_ctx?: CsContext): void {
	// 按端实现：小程序 openCustomerServiceChat / H5 链接 / App 拨号
}
