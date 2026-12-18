import { ApiError, request, resolveUploadUrl, uploadBinary } from './http'
import type {
  UploadCallbackData,
  UploadCallbackRequest,
  UploadLocalData,
  UploadSignatureData,
  UploadSignatureRequest,
} from '@/types'

const USE_MOCK = import.meta.env.VITE_USE_MOCK === 'true'

export function requestUploadSignature(payload: UploadSignatureRequest): Promise<UploadSignatureData> {
  return request<UploadSignatureData>('/uploads/signature', { method: 'POST', body: payload, silent: true })
}

export function uploadCallback(payload: UploadCallbackRequest): Promise<UploadCallbackData> {
  return request<UploadCallbackData>('/uploads/callback', { method: 'POST', body: payload, silent: true })
}

/** 本地 mock 直传：PUT /uploads/local?storage_key=...（携带 Session + CSRF；VITE_USE_MOCK 时走内存 mock） */
export async function uploadLocalBinary(uploadUrl: string, file: File): Promise<UploadLocalData> {
  if (USE_MOCK) {
    const { mockLocalUpload } = await import('./mock')
    return mockLocalUpload(uploadUrl, file)
  }
  return uploadBinary<UploadLocalData>(uploadUrl, file, {
    method: 'PUT',
    headers: { 'Content-Type': file.type || 'application/octet-stream' },
    withAuth: true,
    silent: true,
  })
}

/** 按签名结果直传文件到 COS（预签名 PUT 或 POST policy；不带后台 Cookie/CSRF） */
export async function uploadToCos(signature: UploadSignatureData, file: File): Promise<void> {
  const method = (signature.method || 'PUT').toUpperCase()
  const target = resolveUploadUrl(signature.upload_url)
  let response: Response
  if (method === 'POST' && signature.form_fields) {
    const form = new FormData()
    for (const [key, value] of Object.entries(signature.form_fields)) {
      form.append(key, value)
    }
    form.append('file', file)
    response = await fetch(target, { method: 'POST', body: form, headers: signature.headers, credentials: 'omit' })
  } else {
    const headers = new Headers(signature.headers)
    if (!headers.has('Content-Type')) headers.set('Content-Type', file.type || 'application/octet-stream')
    response = await fetch(target, { method, body: file, headers, credentials: 'omit' })
  }
  if (!response.ok) {
    throw new ApiError(response.status, `对象存储直传失败（HTTP ${response.status}）`, '', response.status)
  }
}
