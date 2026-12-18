/** 版权投诉工单类型，字段口径对齐 contracts/admin.yaml */

export type TakedownClaimType = 'copyright' | 'trademark' | 'portrait' | 'other'

export type TakedownRequestStatus =
  | 'pending'
  | 'temp_takedown'
  | 'confirmed'
  | 'rejected'
  | 'restored'

export interface TakedownRequest {
  request_id: number
  complaint_no: string
  resource_id: number
  resource_title: string | null
  complainant_name: string
  complainant_contact_masked: string
  claim_type: TakedownClaimType
  reason: string
  evidence_urls?: string[]
  status: TakedownRequestStatus
  sla_deadline_at: string
  temp_takedown_at: string | null
  confirmed_at: string | null
  rejected_at: string | null
  restored_at: string | null
  handled_by: number | null
  resolution_note: string | null
  created_at: string
  updated_at: string
}

export interface TakedownRequestListQuery {
  page?: number
  page_size?: number
  sort?: string
  status?: TakedownRequestStatus
  resource_id?: number
  claim_type?: TakedownClaimType
  created_from?: string
  created_to?: string
}

export interface TakedownRequestCreateRequest {
  resource_id: number
  complainant_name: string
  complainant_contact: string
  claim_type: TakedownClaimType
  reason: string
  evidence_urls?: string[]
}

export interface TakedownActionRequest {
  confirm: true
  note?: string
}

export interface TakedownReasonRequest {
  confirm: true
  reason: string
}