/** 统一响应结构（后端 Common.php:87-90：status 为数字，data 原样交业务层）
 *  旧版接口仍在使用；新接口使用下方 ApiEnvelope。
 */
export interface ApiResponse<T = unknown> {
	status: number
	msg: string
	data?: T
	token?: string
}

/** 成功码 / 业务错误码 / 登录过期码 / 无权限码（AGENTS.md §5、config/my.php:29-31） */
export const API_SUCCESS = 200
export const API_ERROR = 201
export const API_UNAUTHORIZED = 101
export const API_NO_PERMISSION = 102

/** 新契约统一成功响应（openapi.yaml Envelope） */
export interface ApiEnvelope<T = unknown> {
	code: number
	message: string
	data: T
	request_id: string
}

/** 422 字段级校验附加数据（openapi ValidationErrorData） */
export interface ValidationErrorData {
	fields: Record<string, string[]>
}

/** 新契约统一错误响应（openapi Error） */
export interface ApiErrorBody {
	code: number
	message: string
	data?: ValidationErrorData | null
	request_id?: string
}

/** 业务成功码 */
export const API_CODE_SUCCESS = 0
