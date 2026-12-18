/** 资金（提现 / 分润）类型，字段口径对齐 contracts/admin.yaml */

export type WithdrawStatus =
  | 'pending_review'
  | 'approved'
  | 'rejected'
  | 'paying'
  | 'succeeded'
  | 'failed'

export type WithdrawAccountType = 'wechat' | 'alipay' | 'bank'

export type WithdrawTransferStatus = 'processing' | 'success' | 'failed'

export interface WithdrawTransfer {
  transfer_id: number
  channel: 'mock' | 'wechat' | 'alipay'
  transfer_no: string
  amount_cents: number
  status: WithdrawTransferStatus
  channel_tx_id: string | null
  fail_reason: string | null
  attempt: number
  created_by: number | null
  created_at: string
  updated_at: string
}

export interface WithdrawApply {
  withdraw_id: number
  withdraw_no: string
  user_id: number
  amount_cents: number
  fee_cents: number
  actual_amount_cents: number
  account_type: WithdrawAccountType
  account_no: string
  account_name: string
  status: WithdrawStatus
  review_note: string
  reviewed_by: number | null
  reviewed_at: string | null
  paid_by: number | null
  paid_at: string | null
  fail_reason: string
  version: number
  created_at: string
  updated_at: string
}

export interface WithdrawApplyDetail extends WithdrawApply {
  transfers: WithdrawTransfer[]
}

export interface WithdrawListQuery {
  page?: number
  page_size?: number
  sort?: string
  status?: WithdrawStatus
  user_id?: number
  withdraw_no?: string
  created_from?: string
  created_to?: string
}

export interface WithdrawApproveRequest {
  confirm: true
  note?: string
}

export interface WithdrawRejectRequest {
  confirm: true
  reason: string
}

export interface WithdrawPayRequest {
  confirm: true
  expected_version?: number
}

export type RebateBeneficiaryType = 'creator' | 'platform'
export type RebateDirection = 'settle' | 'reversal'
export type RebateStatus = 'active' | 'reversed'

export interface RebateRecord {
  rebate_id: number
  order_id: number
  order_no: string
  biz_type: string
  biz_id: number
  beneficiary_user_id: number
  beneficiary_type: RebateBeneficiaryType
  base_amount_cents: number
  rate_bps: number
  rebate_amount_cents: number
  direction: RebateDirection
  status: RebateStatus
  reversal_of: number | null
  reason: string
  settled_at: string | null
  reversed_at: string | null
  created_at: string
  updated_at: string
}

export interface RebateListQuery {
  page?: number
  page_size?: number
  sort?: string
  order_id?: number
  order_no?: string
  beneficiary_user_id?: number
  beneficiary_type?: RebateBeneficiaryType
  direction?: RebateDirection
  status?: RebateStatus
}