import { ApiError, errorMessage } from '@/api/http'

export type FieldErrors = Record<string, string[]>

/** 从 422 响应 data.fields 提取字段级错误（契约统一为 { fields: { <field>: [msg] } }） */
export function extractFieldErrors(error: unknown): FieldErrors {
  if (!(error instanceof ApiError)) return {}
  const data = error.data
  if (!data || typeof data !== 'object' || Array.isArray(data)) return {}
  const fields = (data as Record<string, unknown>).fields
  if (!fields || typeof fields !== 'object' || Array.isArray(fields)) return {}
  const result: FieldErrors = {}
  for (const [field, value] of Object.entries(fields as Record<string, unknown>)) {
    if (Array.isArray(value)) {
      result[field] = value.map((item) => String(item))
    } else if (typeof value === 'string' && value) {
      result[field] = [value]
    }
  }
  return result
}

export function fieldErrorText(errors: FieldErrors, field: string): string {
  return errors[field]?.join('；') ?? ''
}

/** 带错误码的接口错误文本（用于表单顶部提示） */
export function apiErrorText(error: unknown, fallback = '操作失败，请稍后重试'): string {
  if (error instanceof ApiError) {
    return error.code ? `错误码 ${error.code}：${error.message}` : error.message
  }
  return errorMessage(error, fallback)
}
