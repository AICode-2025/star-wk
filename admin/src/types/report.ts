/** 报表类型，字段口径对齐 contracts/admin.yaml Report* 与 Attribution* */
import type { PageQuery, PageResult } from '@/api/http'
import type { OrderBizType, OrderStatus } from './order'

export type ReportMetric =
  | 'resources_created'
  | 'resources_published'
  | 'orders_paid_count'
  | 'orders_paid_amount_cents'
  | 'memberships_activated'
  | 'imports_succeeded'
  | 'imports_failed'
  | 'links_invalid'
  | 'users_new'

export type ReportGranularity = 'day' | 'week' | 'month'

export type ReportType = 'resources' | 'orders' | 'membership' | 'links' | 'imports' | 'biji'

export interface ReportOverviewQuery {
  date_from?: string
  date_to?: string
}

export interface ReportTrendsQuery {
  metrics: ReportMetric[]
  granularity?: ReportGranularity
  date_from?: string
  date_to?: string
}

export interface ReportExportQuery {
  report: ReportType
  date_from?: string
  date_to?: string
  status?: string
}

export interface ReportOverviewResources {
  total: number
  published: number
  draft: number
  offline: number
  takedown: number
  link_only: number
  link_invalid: number
  link_expiring_7d: number
}

export interface ReportOverviewUsers {
  total: number
  new_in_range: number
}

export interface ReportOverviewOrders {
  paid_count: number
  paid_amount_cents: number
  refunding_count: number
  refunded_count: number
  closed_count: number
}

export interface ReportOverviewMembership {
  active_count: number
  activated_in_range: number
}

export interface ReportOverviewPayments {
  wechat_paid_amount_cents: number
  alipay_paid_amount_cents: number
}

export interface ReportOverviewImports {
  pending_jobs: number
  running_jobs: number
  failed_jobs_24h: number
  backlog_exceeded: boolean
  backlog_threshold: number
}

export interface ReportOverviewBiji {
  knowledge_items_total: number
  last_import_at: string | null
}

export interface ReportOverview {
  date_from: string
  date_to: string
  timezone: 'Asia/Shanghai'
  generated_at: string
  resources: ReportOverviewResources
  users: ReportOverviewUsers
  orders: ReportOverviewOrders
  membership: ReportOverviewMembership
  payments: ReportOverviewPayments
  imports: ReportOverviewImports
  biji: ReportOverviewBiji
  reconcile_pending: number
}

export interface ReportTrendPoint {
  date: string
  values: Record<string, number>
}

export interface ReportTrendsData {
  date_from: string
  date_to: string
  granularity: ReportGranularity
  timezone: 'Asia/Shanghai'
  metrics: ReportMetric[]
  list: ReportTrendPoint[]
}

export interface ReportExportFile {
  blob: Blob
  filename: string
}

/* ===== 流量来源归因报表（contracts/admin.yaml） ===== */

export type AttributionChannel = 'pc' | 'h5' | 'mp' | 'app' | 'web'

export type AttributionSourceType = 'utm' | 'referrer' | 'scene' | 'direct'

export type AttributionStatus = 'attributed' | 'unattributed'

export interface AttributionMetrics {
  visits: number
  registrations: number
  orders: number
  paid_orders: number
  amount_cents: number
}

export interface AttributionSummaryTotals extends AttributionMetrics {
  unattributed_orders: number
  unattributed_amount_cents: number
}

export interface AttributionChannelSummary extends AttributionMetrics {
  channel: AttributionChannel
}

export interface AttributionSummary {
  date_from: string
  date_to: string
  timezone: 'Asia/Shanghai'
  generated_at: string
  totals: AttributionSummaryTotals
  channels: AttributionChannelSummary[]
}

export interface AttributionSourceRow extends AttributionMetrics {
  period: string
  channel: AttributionChannel
  source_type: AttributionSourceType
  source: string
  utm_source: string
  utm_medium: string
  utm_campaign: string
}

export interface AttributionOrder {
  order_id: number
  order_no: string
  user_id: number
  biz_type: OrderBizType
  biz_id: number
  order_status: OrderStatus
  amount_cents: number
  paid_at?: string | null
  order_created_at: string
  attribution_status: AttributionStatus
  channel: string
  source_type: string
  source: string
  utm_source: string
  utm_medium: string
  utm_campaign: string
  visit_id: string
  attributed_at: string
}

export interface AttributionFilterQuery {
  date_from?: string
  date_to?: string
  channel?: AttributionChannel
  source_type?: AttributionSourceType
  source?: string
  utm_source?: string
  utm_medium?: string
  utm_campaign?: string
}

export type AttributionSummaryQuery = AttributionFilterQuery

export interface AttributionSourceQuery extends AttributionFilterQuery, PageQuery {
  granularity?: ReportGranularity
  sort?: string
}

export interface AttributionOrderQuery extends AttributionFilterQuery, PageQuery {
  attribution_status?: AttributionStatus
  order_id?: number
  order_no?: string
  user_id?: number
  biz_type?: OrderBizType
  order_status?: OrderStatus
  sort?: string
}

export type AttributionSourcePage = PageResult<AttributionSourceRow>

export type AttributionOrderPage = PageResult<AttributionOrder>
