/**
 * 资源导入接口层
 * 契约：contracts/admin.yaml
 * 路径：/imports、/imports/{job_id}、/imports/{job_id}/items、
 *       /imports/{job_id}/retry-failed、/imports/{job_id}/cancel
 * 上传链路：POST /uploads/signature（purpose=resource_import）→ 直传（local/COS）→ POST /uploads/callback
 */
import { ApiError, request, type PageResult } from './http'
import { requestUploadSignature, uploadCallback, uploadLocalBinary, uploadToCos } from './uploads'
import type {
  ImportCancelRequest,
  ImportFormat,
  ImportItem,
  ImportItemListQuery,
  ImportJob,
  ImportJobCreateRequest,
  ImportJobDetail,
  ImportJobListQuery,
  ImportRetryRequest,
  ImportUploadResult,
} from '@/types/import'

/** GET /imports — 导入任务列表（默认 job_id:desc） */
export function listImportJobs(query: ImportJobListQuery = {}): Promise<PageResult<ImportJob>> {
  return request<PageResult<ImportJob>>('/imports', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      status: query.status || undefined,
      format: query.format || undefined,
      created_from: query.created_from,
      created_to: query.created_to,
    },
  })
}

/** GET /imports/{job_id} — 任务详情 + 失败原因聚合 */
export function getImportJob(jobId: number): Promise<ImportJobDetail> {
  return request<ImportJobDetail>(`/imports/${jobId}`)
}

/** GET /imports/{job_id}/items — 逐条结果（默认 item_id:asc） */
export function listImportItems(
  jobId: number,
  query: ImportItemListQuery = {},
): Promise<PageResult<ImportItem>> {
  return request<PageResult<ImportItem>>(`/imports/${jobId}/items`, {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      status: query.status || undefined,
      keyword: query.keyword,
    },
  })
}

/** POST /imports — 创建导入任务（csv/zip 需 ready upload_id；支持 Idempotency-Key） */
export function createImportJob(
  payload: ImportJobCreateRequest,
  idempotencyKey?: string,
): Promise<ImportJobDetail> {
  return request<ImportJobDetail>('/imports', {
    method: 'POST',
    headers: idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : undefined,
    body: payload,
  })
}

/** POST /imports/{job_id}/retry-failed — 仅重试 failed 子项（上限 3；confirm=true 必填） */
export function retryImportFailed(
  jobId: number,
  payload: ImportRetryRequest,
): Promise<ImportJobDetail> {
  return request<ImportJobDetail>(`/imports/${jobId}/retry-failed`, {
    method: 'POST',
    body: payload,
  })
}

/** POST /imports/{job_id}/cancel — 取消 pending/running 任务（confirm=true 必填） */
export function cancelImportJob(jobId: number, payload: ImportCancelRequest): Promise<ImportJob> {
  return request<ImportJob>(`/imports/${jobId}/cancel`, {
    method: 'POST',
    body: payload,
  })
}

const IMPORT_MIME_ALLOWLIST: Record<'csv' | 'zip', string[]> = {
  csv: ['text/csv', 'application/vnd.ms-excel'],
  zip: ['application/zip', 'application/x-zip-compressed'],
}

function resolveImportMime(file: File, format: 'csv' | 'zip'): string {
  const mime = (file.type || '').toLowerCase()
  if (IMPORT_MIME_ALLOWLIST[format].includes(mime)) return mime
  return format === 'csv' ? 'text/csv' : 'application/zip'
}

async function computeSha256(file: File): Promise<string> {
  if (!globalThis.crypto?.subtle) {
    throw new ApiError(-1, '当前浏览器不支持 SHA-256 计算')
  }

  const buffer = await file.arrayBuffer()
  const digest = await crypto.subtle.digest('SHA-256', buffer)
  return Array.from(new Uint8Array(digest))
    .map((byte) => byte.toString(16).padStart(2, '0'))
    .join('')
}

/**
 * 上传导入源文件并取得 ready upload_id。
 * 依次调用 POST /uploads/signature（purpose=resource_import）→ 直传（local/COS）→ POST /uploads/callback。
 */
export async function uploadImportSource(
  file: File,
  format: 'csv' | 'zip',
  onProgress?: (percent: number) => void,
): Promise<ImportUploadResult> {
  const lowerName = file.name.toLowerCase()
  const expectedExt = format === 'csv' ? '.csv' : '.zip'
  if (!lowerName.endsWith(expectedExt)) {
    throw new ApiError(40001, `文件格式不匹配：${format.toUpperCase()} 需上传 ${expectedExt} 文件`, '', 422)
  }
  if (file.size === 0) {
    throw new ApiError(40001, '文件内容为空', '', 422)
  }

  onProgress?.(10)
  const checksum = await computeSha256(file)
  const mime = resolveImportMime(file, format)

  onProgress?.(25)
  const signature = await requestUploadSignature({
    filename: file.name,
    content_type: mime,
    size_bytes: file.size,
    checksum_sha256: checksum,
    purpose: 'resource_import',
  })

  onProgress?.(45)
  if ((signature.provider ?? 'local') === 'local') {
    await uploadLocalBinary(signature.upload_url, file)
  } else {
    await uploadToCos(signature, file)
  }

  onProgress?.(75)
  const callback = await uploadCallback({
    storage_key: signature.storage_key,
    size_bytes: file.size,
    checksum_sha256: checksum,
    mime_type: mime,
  })

  if (typeof callback.upload_id !== 'number' || callback.upload_id < 1) {
    throw new ApiError(-1, '上传回调未返回 upload_id')
  }
  onProgress?.(100)

  return {
    upload_id: callback.upload_id,
    filename: file.name,
    format,
    size_bytes: callback.size_bytes,
  }
}

/** 供页面展示枚举，不参与业务请求 */
export const IMPORT_FORMAT_OPTIONS: { value: ImportFormat; label: string }[] = [
  { value: 'csv', label: 'CSV 表格' },
  { value: 'zip', label: 'ZIP 压缩包' },
]
