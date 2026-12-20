export type UploadProvider = 'cos' | 'local'

export interface UploadSignatureRequest {
  filename: string
  content_type: string
  size_bytes: number
  checksum_sha256?: string
  purpose?: string
  provider?: UploadProvider
}

export interface UploadSignatureData {
  provider?: UploadProvider
  upload_url: string
  method: string
  headers?: Record<string, string>
  form_fields?: Record<string, string>
  storage_key: string
  expire_at?: string
}

export interface UploadCallbackRequest {
  storage_key: string
  size_bytes: number
  checksum_sha256: string
  mime_type?: string
  etag?: string
}

export interface UploadCallbackData {
  storage_key: string
  size_bytes: number
  checksum_sha256: string
  status: 'uploading' | 'ready' | 'failed'
  upload_id?: number | null
  dedup_hit?: boolean
  asset_id?: number | null
}

export interface UploadLocalData {
  storage_key: string
  size_bytes: number
  checksum_sha256: string
  status: 'ready'
}
