import type { PageQuery } from '@/api/http'
import type { Entitlement } from './entitlement'
import type { PaymentProvider } from './payment'

export type OrderBizType = 'resource' | 'vip' | 'score' | 'topic'

export type OrderStatus = 'created' | 'paid' | 'fulfilled' | 'closed' | 'refunding' | 'refunded'

export type PaymentRecordStatus = 'pending' | 'success' | 'failed' | 'closed'

export type RefundRecordStatus = 'pending' | 'success' | 'failed'

export interface PaymentRecordSummary {
  payment_id: number
  provider: PaymentProvider
  transaction_id?: string | null
  amount_cents: number
  status: PaymentRecordStatus
  paid_at?: string | null
  created_at: string
  updated_at: string
}

export interface RefundRecord {
  refund_id: number
  order_id: number
  order_no: string
  provider: PaymentProvider
  amount_cents: number
  status: RefundRecordStatus
  reason?: string
  order_status_before?: OrderStatus
  provider_refund_no?: string | null
  remark?: string | null
  created_by?: number | null
  completed_by?: number | null
  completed_at?: string | null
  created_at: string
  updated_at: string
}

export interface Order {
  order_id: number
  order_no: string
  user_id: number
  user_nickname?: string | null
  biz_type: OrderBizType
  biz_id: number
  biz_title?: string | null
  amount_cents: number
  status: OrderStatus
  paid_at?: string | null
  created_at: string
  updated_at: string
}

export interface OrderDetail extends Order {
  payments: PaymentRecordSummary[]
  refunds: RefundRecord[]
  entitlements: Entitlement[]
}

export interface OrderListQuery extends PageQuery {
  sort?: string
  order_no?: string
  user_id?: number
  biz_type?: OrderBizType | ''
  status?: OrderStatus | ''
  created_from?: string
  created_to?: string
}

export interface OrderCloseRequest {
  reason?: string
  confirm: boolean
}

export interface RefundApplyRequest {
  reason: string
  amount_cents?: number
  remark?: string
  confirm: boolean
}

export interface RefundCompleteRequest {
  result: 'success' | 'failed'
  provider_refund_no?: string
  remark?: string
  confirm: boolean
}

export type ReconcileDiffType =
  | 'missing_local'
  | 'missing_provider'
  | 'amount_mismatch'
  | 'status_mismatch'

export type ReconcileDiffStatus = 'pending' | 'resolved' | 'ignored'

export interface ReconcileDiff {
  diff_id: number
  provider: PaymentProvider
  biz_date: string
  diff_type: ReconcileDiffType
  status: ReconcileDiffStatus
  order_id?: number | null
  order_no?: string | null
  local_transaction_id?: string | null
  provider_transaction_id?: string | null
  local_amount_cents?: number | null
  provider_amount_cents?: number | null
  local_status?: string | null
  provider_status?: string | null
  note?: string | null
  resolution_note?: string | null
  resolved_by?: number | null
  resolved_at?: string | null
  created_at: string
  updated_at: string
}

export interface ReconcileDiffListQuery extends PageQuery {
  sort?: string
  provider?: PaymentProvider | ''
  biz_date?: string
  diff_type?: ReconcileDiffType | ''
  status?: ReconcileDiffStatus | ''
  order_no?: string
}

export interface ReconcileResolveRequest {
  action: 'resolved' | 'ignored'
  note: string
  confirm?: boolean
}
