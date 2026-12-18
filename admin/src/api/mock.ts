/**
 * 仅用于无后端预览的内存 Mock（默认不启用：需 VITE_USE_MOCK=true）。
 * 字段严格对齐 contracts/admin.yaml，不进入生产默认链路。
 */
import type {
  AccountStatus,
  AdminUser,
  AuditLog,
  BatchJobDetail,
  Category,
  CurrentAdmin,
  ImportFormat,
  ImportJobCreateRequest,
  ImportDedupePolicy,
  Job,
  JobItem,
  JobItemStatus,
  MembershipPlan,
  MembershipSetting,
  VipDurationUnit,
  Order,
  OrderDetail,
  PaymentConfig,
  PaymentConfigTestResult,
  PaymentRecordSummary,
  PermissionCode,
  PublishChannel,
  PublishPlatform,
  PublishTask,
  ReconcileDiff,
  RefundRecord,
  ReportExportFile,
  ReportExportQuery,
  ReportGranularity,
  ReportMetric,
  ReportOverview,
  ReportTrendPoint,
  ReportTrendsData,
  ReportType,
  Resource,
  ResourceType,
  Role,
  Tag,
  UploadCallbackData,
  UploadLocalData,
  UploadSignatureData,
} from '@/types'
import { ApiError, type QueryValue } from './http'

const ALL_PERMISSIONS: PermissionCode[] = [
  'resource.view',
  'resource.edit',
  'resource.import',
  'resource.publish',
  'resource.price',
  'resource.takedown',
  'license.manage',
  'channel.visibility',
  'order.view',
  'refund.approve',
  'withdraw.approve',
  'integration.manage',
  'setting.payment',
  'admin.manage',
  'role.manage',
  'audit.view',
  'entitlement.manage',
  'membership_plan.manage',
  'order.manage',
  'reconcile.manage',
  'setting.manage',
  'link.manage',
  'report.view',
]

const now = (): string => new Date().toISOString()

const admin: CurrentAdmin = {
  admin_id: 1,
  username: 'admin',
  display_name: '超级管理员',
  status: 'active',
  role_ids: [1],
  roles: [
    {
      role_id: 1,
      name: '超级管理员',
      description: '内置角色（Mock 预览）',
      permissions: ALL_PERMISSIONS,
      data_scope: 'all',
      status: 'active',
      category_ids: [],
      is_builtin: true,
    },
  ],
  permissions: ALL_PERMISSIONS,
  data_scope: 'all',
  category_ids: [],
}

let categorySeq = 100
let tagSeq = 100
let resourceSeq = 1000
let taskSeq = 100
let adminSeq = 10
let roleSeq = 100
let jobItemSeq = 1
let batchJobSeq = 1
let importJobSeq = 1000
let importItemSeq = 1000

const batchJobs: Job[] = []
const batchJobItems: JobItem[] = []
const importJobs: Job[] = []
const importJobItems: JobItem[] = []

const mockAdmins: AdminUser[] = [
  {
    admin_id: 1,
    username: 'admin',
    display_name: '超级管理员',
    status: 'active',
    role_ids: [1],
    last_login_at: now(),
    created_at: now(),
    updated_at: now(),
  },
]

const mockRoles: Role[] = [{ ...admin.roles[0] }]

const mockAuditLogs: AuditLog[] = [
  {
    log_id: 1,
    actor_id: 1,
    actor_name: 'admin',
    action: 'auth.login',
    object_type: 'admin_user',
    object_id: '1',
    before: null,
    after: { username: 'admin' },
    ip: '127.0.0.1',
    user_agent: 'Mock Preview',
    request_id: 'req_mock_1',
    created_at: now(),
  },
]

const categories: Category[] = [
  { category_id: 1, parent_id: null, name: '行业报告', slug: 'reports', sort: 1, status: 'active', created_at: now(), updated_at: now() },
  { category_id: 2, parent_id: 1, name: '运营模板', slug: 'ops', sort: 2, status: 'active', created_at: now(), updated_at: now() },
  { category_id: 3, parent_id: null, name: '源码资源', slug: 'source', sort: 2, status: 'active', created_at: now(), updated_at: now() },
]

const tags: Tag[] = [
  { tag_id: 1, name: 'AI 工具', slug: 'ai', status: 'active', created_at: now(), updated_at: now() },
  { tag_id: 2, name: '私域运营', slug: 'private-domain', status: 'active', created_at: now(), updated_at: now() },
  { tag_id: 3, name: '源码', slug: 'source-code', status: 'active', created_at: now(), updated_at: now() },
]

const resources: Resource[] = [
  {
    resource_id: 1,
    type: 'document',
    title: '私域社群运营 SOP 模板包',
    subtitle: '含 12 份可复用模板',
    summary: '从拉新到复购的社群运营全流程模板，支持下载与在线阅读。',
    format: 'pdf',
    size_bytes: 2048000,
    storage_kind: 'hosted',
    storage_key: 'mock/resources/sop.pdf',
    storage_provider: 'local',
    is_paid: true,
    price_cents: 12900,
    access_mode: 'single_purchase',
    status: 'published',
    category_ids: [2],
    tag_ids: [2],
    version: 1,
    source_type: '知识库',
    license_type: 'original',
    license_status: 'valid',
    extra: { channels: ['h5'] },
    created_at: '2026-12-10T09:00:00+08:00',
    updated_at: '2026-12-15T10:30:00+08:00',
  },
  {
    resource_id: 2,
    type: 'software',
    title: 'Agent 工作流示例源码',
    subtitle: '含压缩包与仓库链接',
    summary: '一套可运行的多智能体工作流示例。',
    format: 'zip',
    size_bytes: 10485760,
    storage_kind: 'hosted',
    storage_key: 'mock/resources/agent-workflow.zip',
    storage_provider: 'local',
    is_paid: false,
    price_cents: 0,
    access_mode: 'free',
    status: 'published',
    category_ids: [3],
    tag_ids: [1, 3],
    version: 2,
    source_type: '原创',
    license_type: 'original',
    license_status: 'valid',
    extra: { channels: ['h5', 'mp-weixin'] },
    created_at: '2026-12-08T14:00:00+08:00',
    updated_at: '2026-12-14T16:20:00+08:00',
  },
  {
    resource_id: 3,
    type: 'link',
    title: '外部优质资料导航（仅外链）',
    subtitle: '不进入小程序',
    summary: '第三方公开资料导航，仅提供外链跳转。',
    format: 'url',
    size_bytes: 0,
    storage_kind: 'link_only',
    is_paid: false,
    price_cents: 0,
    access_mode: 'free',
    status: 'draft',
    category_ids: [1],
    tag_ids: [],
    version: 1,
    extra: { channels: [], link: 'https://example.com/resource' },
    created_at: '2026-12-12T11:00:00+08:00',
    updated_at: '2026-12-12T11:00:00+08:00',
  },
]

const publishTasks: PublishTask[] = [
  {
    task_id: 1,
    resource_id: 2,
    channel: 'h5',
    platform: 'h5',
    status: 'success',
    retry_count: 0,
    error_message: '',
    created_at: '2026-12-14T16:21:00+08:00',
    updated_at: '2026-12-14T16:21:30+08:00',
  },
  {
    task_id: 2,
    resource_id: 2,
    channel: 'mp-weixin',
    platform: 'mp-weixin',
    status: 'failed',
    retry_count: 1,
    error_message: '小程序内容同步失败（Mock）',
    created_at: '2026-12-14T16:21:00+08:00',
    updated_at: '2026-12-14T16:22:00+08:00',
  },
]

const DEFAULT_PLATFORMS: Record<PublishChannel, PublishPlatform[]> = {
  h5: ['h5'],
  'mp-weixin': ['mp-weixin'],
  app: ['android'],
  web: ['web'],
}

/* ===== Mock 数据（字段对齐 contracts/admin.yaml） ===== */
const mockMembershipPlans: MembershipPlan[] = [
  {
    plan_id: 1,
    name: '月度会员',
    level: 'monthly',
    price_cents: 3900,
    duration_value: 1,
    duration_unit: 'month',
    is_lifetime: false,
    benefits: '全站会员资源阅读与下载',
    is_on_sale: true,
    created_at: '2026-12-01T09:00:00+08:00',
    updated_at: '2026-12-10T09:00:00+08:00',
  },
  {
    plan_id: 2,
    name: '年度会员',
    level: 'yearly',
    price_cents: 29900,
    duration_value: 1,
    duration_unit: 'year',
    is_lifetime: false,
    benefits: '全站会员资源阅读与下载（年度）',
    is_on_sale: false,
    created_at: '2026-12-01T09:10:00+08:00',
    updated_at: '2026-12-10T09:10:00+08:00',
  },
]

const mockMembershipSettings: MembershipSetting = {
  key: 'membership',
  member_discount_percent: 80,
  monthly_free_quota: 0,
  free_quota_enabled: false,
  version: 1,
  updated_at: '2026-12-16T08:00:00+08:00',
}

const mockOrders: Order[] = [
  {
    order_id: 1001,
    order_no: 'ORD202612150001',
    user_id: 501,
    user_nickname: '测试用户A',
    biz_type: 'resource',
    biz_id: 1,
    biz_title: '私域社群运营 SOP 模板包',
    amount_cents: 12900,
    status: 'fulfilled',
    paid_at: '2026-12-15T10:05:00+08:00',
    created_at: '2026-12-15T10:00:00+08:00',
    updated_at: '2026-12-15T10:06:00+08:00',
  },
  {
    order_id: 1002,
    order_no: 'ORD202612160002',
    user_id: 502,
    user_nickname: '测试用户B',
    biz_type: 'vip',
    biz_id: 1,
    biz_title: '月度会员',
    amount_cents: 3900,
    status: 'created',
    paid_at: null,
    created_at: '2026-12-16T09:00:00+08:00',
    updated_at: '2026-12-16T09:00:00+08:00',
  },
]

const mockOrderPayments: Record<number, PaymentRecordSummary[]> = {
  1001: [
    {
      payment_id: 2001,
      provider: 'wechat',
      transaction_id: 'WX4200002400202612150001',
      amount_cents: 12900,
      status: 'success',
      paid_at: '2026-12-15T10:05:00+08:00',
      created_at: '2026-12-15T10:00:00+08:00',
      updated_at: '2026-12-15T10:05:00+08:00',
    },
  ],
  1002: [
    {
      payment_id: 2002,
      provider: 'wechat',
      transaction_id: null,
      amount_cents: 3900,
      status: 'pending',
      paid_at: null,
      created_at: '2026-12-16T09:00:00+08:00',
      updated_at: '2026-12-16T09:00:00+08:00',
    },
  ],
}

const mockRefunds: RefundRecord[] = []

const mockPaymentConfigs: PaymentConfig[] = [
  {
    config_id: 1,
    provider: 'wechat',
    scene: 'mp_weixin_jsapi',
    mch_id_masked: '1900****1234',
    app_id: 'wx0000000000000001',
    api_v3_key_masked: '****a1b2',
    private_key_masked: '****ed25519',
    cert_masked: 'sha256:****9f3c',
    cert_serial: '5A1B2C3D4E5F6071',
    has_api_v3_key: true,
    has_private_key: true,
    has_cert: true,
    notify_url: 'https://api.example.com/api/payments/wechat/notify',
    return_url: null,
    enabled_platforms: ['mp-weixin'],
    mode: 'sandbox',
    is_enabled: true,
    last_test_result: null,
    last_test_at: null,
    secret_ref: 'vault://mock/payment_config/1',
    created_at: '2026-12-16T08:00:00+08:00',
    updated_at: '2026-12-16T08:00:00+08:00',
  },
]

const mockReconcileDiffs: ReconcileDiff[] = [
  {
    diff_id: 1,
    provider: 'wechat',
    biz_date: '2026-12-15',
    diff_type: 'amount_mismatch',
    status: 'pending',
    order_id: 1001,
    order_no: 'ORD202612150001',
    local_transaction_id: 'WX4200002400202612150001',
    provider_transaction_id: 'WX4200002400202612150001',
    local_amount_cents: 12900,
    provider_amount_cents: 12000,
    local_status: 'fulfilled',
    provider_status: 'SUCCESS',
    note: '本地金额与渠道账单金额不一致',
    resolution_note: null,
    resolved_by: null,
    resolved_at: null,
    created_at: '2026-12-16T01:30:00+08:00',
    updated_at: '2026-12-16T01:30:00+08:00',
  },
  {
    diff_id: 2,
    provider: 'wechat',
    biz_date: '2026-12-15',
    diff_type: 'missing_local',
    status: 'resolved',
    order_id: null,
    order_no: null,
    local_transaction_id: null,
    provider_transaction_id: 'WX4200002400202612150099',
    local_amount_cents: null,
    provider_amount_cents: 3900,
    local_status: null,
    provider_status: 'SUCCESS',
    note: '渠道有、本地无对应订单',
    resolution_note: '已人工核对为测试单，忽略',
    resolved_by: 1,
    resolved_at: '2026-12-16T10:00:00+08:00',
    created_at: '2026-12-16T01:30:00+08:00',
    updated_at: '2026-12-16T10:00:00+08:00',
  },
]

let planSeq = 2
let refundSeq = 0
let paymentConfigSeq = 1

function buildOrderDetail(order: Order): OrderDetail {
  return {
    ...order,
    payments: mockOrderPayments[order.order_id] ?? [],
    refunds: mockRefunds.filter((item) => item.order_id === order.order_id),
    entitlements: [],
  }
}

function asRecord(body: unknown): Record<string, unknown> {
  return body !== null && typeof body === 'object' && !Array.isArray(body)
    ? (body as Record<string, unknown>)
    : {}
}

function str(value: unknown): string {
  return typeof value === 'string' ? value : ''
}

function num(value: unknown): number | undefined {
  if (typeof value === 'number' && Number.isFinite(value)) return value
  if (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value))) return Number(value)
  return undefined
}

function bool(value: unknown): boolean {
  return value === true || value === 'true'
}

function arr(value: unknown): unknown[] {
  return Array.isArray(value) ? value : []
}

function paginate<T>(list: T[], query: Record<string, QueryValue> = {}) {
  const page = Math.max(1, num(query.page) ?? 1)
  const pageSize = Math.min(100, Math.max(1, num(query.page_size) ?? 20))
  const start = (page - 1) * pageSize
  return {
    list: list.slice(start, start + pageSize),
    total: list.length,
    page,
    page_size: pageSize,
  }
}

function sortList<T extends Record<string, unknown>>(
  list: T[],
  sort: string | undefined,
  whitelist: string[],
  alias: Record<string, string> = {},
): T[] {
  if (!sort) return list
  const [rawField, dir] = sort.split(':')
  if (!rawField || !whitelist.includes(rawField) || (dir !== 'asc' && dir !== 'desc')) {
    throw new ApiError(40001, '排序参数非法', 'req_mock', 422)
  }
  const field = alias[rawField] ?? rawField
  const factor = dir === 'asc' ? 1 : -1
  return [...list].sort((a, b) => {
    const av = a[field]
    const bv = b[field]
    if (typeof av === 'number' && typeof bv === 'number') return (av - bv) * factor
    return String(av ?? '').localeCompare(String(bv ?? '')) * factor
  })
}

const DURATION_DAYS_FACTOR: Record<VipDurationUnit, number> = {
  day: 1,
  week: 7,
  month: 30,
  year: 365,
}

function isVipDurationUnit(value: unknown): value is VipDurationUnit {
  return value === 'day' || value === 'week' || value === 'month' || value === 'year'
}

function findResource(id: number): Resource {
  const target = resources.find((item) => item.resource_id === id)
  if (!target) throw new ApiError(40401, '资源不存在', 'req_mock', 404)
  return target
}

function validationError(
  code: number,
  message: string,
  fields: Record<string, string[]>,
): ApiError {
  return new ApiError(code, message, 'req_mock', 422, { fields })
}

function pricingSnapshot(resource: Resource): Record<string, unknown> {
  return {
    access_mode: resource.access_mode,
    is_paid: Boolean(resource.is_paid),
    price_cents: resource.price_cents ?? 0,
  }
}

function applyPricingParams(
  resource: Resource,
  params: Record<string, unknown>,
): void {
  if (typeof params.access_mode === 'string') {
    resource.access_mode = params.access_mode as Resource['access_mode']
  }
  if (typeof params.is_paid === 'boolean') {
    resource.is_paid = params.is_paid
  }
  if (typeof params.price_cents === 'number') {
    resource.price_cents = params.price_cents
  }
  resource.version = (resource.version ?? 1) + 1
  resource.updated_at = now()
}

function syncBatchJobSummary(job: Job): void {
  const items = batchJobItems.filter((item) => item.job_id === job.job_id)
  job.total_count = items.length
  job.success_count = items.filter((item) => item.status === 'success').length
  job.failed_count = items.filter((item) => item.status === 'failed').length
  job.status = job.failed_count === 0 ? 'success' : job.success_count === 0 ? 'failed' : 'partial_failed'
  job.updated_at = now()
}

function findCategory(id: number): Category {
  const target = categories.find((item) => item.category_id === id)
  if (!target) throw new ApiError(40401, '分类不存在', 'req_mock', 404)
  return target
}

function findTag(id: number): Tag {
  const target = tags.find((item) => item.tag_id === id)
  if (!target) throw new ApiError(40401, '标签不存在', 'req_mock', 404)
  return target
}

/* ===== 报表 Mock（字段对齐 contracts/admin.yaml Report*） ===== */
const REPORT_METRICS: ReportMetric[] = [
  'resources_created',
  'resources_published',
  'orders_paid_count',
  'orders_paid_amount_cents',
  'memberships_activated',
  'imports_succeeded',
  'imports_failed',
  'links_invalid',
  'users_new',
]
const REPORT_GRANULARITIES: ReportGranularity[] = ['day', 'week', 'month']
const REPORT_TYPES: ReportType[] = ['resources', 'orders', 'membership', 'links', 'imports', 'biji']
const REPORT_DAY_MS = 86400000

function shanghaiToday(): string {
  return new Date(Date.now() + 8 * 3600 * 1000).toISOString().slice(0, 10)
}

function isValidIsoDate(value: string): boolean {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return false
  const date = new Date(`${value}T00:00:00Z`)
  return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value
}

function isoDayNumber(value: string): number {
  return Math.floor(Date.parse(`${value}T00:00:00Z`) / REPORT_DAY_MS)
}

function isoDateFromDayNumber(dayNumber: number): string {
  return new Date(dayNumber * REPORT_DAY_MS).toISOString().slice(0, 10)
}

function shiftIsoDate(value: string, days: number): string {
  return isoDateFromDayNumber(isoDayNumber(value) + days)
}

function resolveReportRange(
  rawFrom: unknown,
  rawTo: unknown,
  defaultFromDaysAgo: number,
): { dateFrom: string; dateTo: string } {
  const today = shanghaiToday()
  const dateTo = str(rawTo).trim() || today
  const dateFrom = str(rawFrom).trim() || shiftIsoDate(today, -defaultFromDaysAgo)
  if (!isValidIsoDate(dateFrom)) {
    throw validationError(40001, 'date_from 日期格式非法（YYYY-MM-DD）', {
      date_from: ['date_from 须为 YYYY-MM-DD'],
    })
  }
  if (!isValidIsoDate(dateTo)) {
    throw validationError(40001, 'date_to 日期格式非法（YYYY-MM-DD）', {
      date_to: ['date_to 须为 YYYY-MM-DD'],
    })
  }
  if (dateFrom > dateTo) {
    throw validationError(40001, 'date_from 不能晚于 date_to', {
      date_from: ['date_from 不能晚于 date_to'],
    })
  }
  if (isoDayNumber(dateTo) - isoDayNumber(dateFrom) + 1 > 366) {
    throw validationError(40001, '日期跨度不能超过 366 天', {
      date_from: ['起止跨度不能超过 366 天'],
    })
  }
  return { dateFrom, dateTo }
}

function inDateRange(isoDateTime: string | null | undefined, dateFrom: string, dateTo: string): boolean {
  if (!isoDateTime) return false
  const day = isoDateTime.slice(0, 10)
  return day >= dateFrom && day <= dateTo
}

function reportBucketDate(day: string, granularity: ReportGranularity): string {
  if (granularity === 'day') return day
  if (granularity === 'month') return `${day.slice(0, 7)}-01`
  // 周起始日：草案待拍板，Mock 暂按周一（ISO 周）
  const dow = new Date(`${day}T00:00:00Z`).getUTCDay()
  return shiftIsoDate(day, -((dow + 6) % 7))
}

function buildMockReportOverview(dateFrom: string, dateTo: string): ReportOverview {
  const resourceCount = (predicate: (item: Resource) => boolean): number =>
    resources.filter(predicate).length
  const linkStatus = (item: Resource): string =>
    str((item.extra as Record<string, unknown> | null | undefined)?.link_status)

  const ordersInRange = mockOrders.filter((item) =>
    inDateRange(item.created_at, dateFrom, dateTo),
  )
  const paidOrders = mockOrders.filter(
    (item) =>
      inDateRange(item.paid_at, dateFrom, dateTo) &&
      ['paid', 'fulfilled', 'refunding', 'refunded'].includes(item.status),
  )
  const paidAmount = paidOrders.reduce((sum, item) => sum + item.amount_cents, 0)

  const payments = Object.values(mockOrderPayments).flat()
  const paidPaymentAmount = (provider: 'wechat' | 'alipay'): number =>
    payments
      .filter(
        (item) =>
          item.provider === provider &&
          item.status === 'success' &&
          inDateRange(item.paid_at, dateFrom, dateTo),
      )
      .reduce((sum, item) => sum + item.amount_cents, 0)

  const newUsers = new Set(
    mockOrders
      .filter((item) => inDateRange(item.created_at, dateFrom, dateTo))
      .map((item) => item.user_id),
  )
  const allUsers = new Set(mockOrders.map((item) => item.user_id))

  return {
    date_from: dateFrom,
    date_to: dateTo,
    timezone: 'Asia/Shanghai',
    generated_at: now(),
    resources: {
      total: resources.length,
      published: resourceCount((item) => item.status === 'published'),
      draft: resourceCount((item) => item.status === 'draft'),
      offline: resourceCount((item) => item.status === 'offline'),
      takedown: resourceCount((item) => item.status === 'takedown'),
      link_only: resourceCount((item) => item.storage_kind === 'link_only'),
      link_invalid: resourceCount(
        (item) => item.storage_kind === 'link_only' && ['invalid', 'failed'].includes(linkStatus(item)),
      ),
      link_expiring_7d: 0,
    },
    users: {
      total: allUsers.size,
      new_in_range: newUsers.size,
    },
    orders: {
      paid_count: paidOrders.length,
      paid_amount_cents: paidAmount,
      refunding_count: ordersInRange.filter((item) => item.status === 'refunding').length,
      refunded_count: ordersInRange.filter((item) => item.status === 'refunded').length,
      closed_count: ordersInRange.filter((item) => item.status === 'closed').length,
    },
    membership: {
      active_count: 0,
      activated_in_range: 0,
    },
    payments: {
      wechat_paid_amount_cents: paidPaymentAmount('wechat'),
      alipay_paid_amount_cents: paidPaymentAmount('alipay'),
    },
    imports: {
      pending_jobs: 0,
      running_jobs: 0,
      failed_jobs_24h: 0,
      backlog_exceeded: false,
      backlog_threshold: 500,
    },
    biji: {
      knowledge_items_total: 0,
      last_import_at: null,
    },
    reconcile_pending: mockReconcileDiffs.filter((item) => item.status === 'pending').length,
  }
}

function buildMockReportTrends(
  metrics: ReportMetric[],
  granularity: ReportGranularity,
  dateFrom: string,
  dateTo: string,
): ReportTrendsData {
  const buckets = new Map<string, Record<string, number>>()
  const startDay = isoDayNumber(dateFrom)
  const endDay = isoDayNumber(dateTo)
  for (let day = startDay; day <= endDay; day += 1) {
    const date = isoDateFromDayNumber(day)
    const bucket = reportBucketDate(date, granularity)
    if (!buckets.has(bucket)) {
      const values: Record<string, number> = {}
      for (const metric of metrics) values[metric] = 0
      buckets.set(bucket, values)
    }
    const values = buckets.get(bucket) as Record<string, number>

    const createdCount = resources.filter((item) => item.created_at?.slice(0, 10) === date).length
    const publishedCount = resources.filter(
      (item) => item.status === 'published' && item.updated_at?.slice(0, 10) === date,
    ).length
    const paidOrders = mockOrders.filter(
      (item) =>
        item.paid_at?.slice(0, 10) === date &&
        ['paid', 'fulfilled', 'refunding', 'refunded'].includes(item.status),
    )
    const paidAmount = paidOrders.reduce((sum, item) => sum + item.amount_cents, 0)

    if (metrics.includes('resources_created')) values.resources_created += createdCount
    if (metrics.includes('resources_published')) values.resources_published += publishedCount
    if (metrics.includes('orders_paid_count')) values.orders_paid_count += paidOrders.length
    if (metrics.includes('orders_paid_amount_cents')) {
      values.orders_paid_amount_cents += paidAmount
    }
  }

  const list: ReportTrendPoint[] = [...buckets.entries()]
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([date, values]) => ({ date, values }))

  return {
    date_from: dateFrom,
    date_to: dateTo,
    granularity,
    timezone: 'Asia/Shanghai',
    metrics,
    list,
  }
}

function parseTrendMetrics(rawMetrics: unknown): ReportMetric[] {
  const rawList = Array.isArray(rawMetrics)
    ? rawMetrics.map((item) => String(item))
    : str(rawMetrics)
        .split(',')
        .map((item) => item.trim())
        .filter(Boolean)
  if (rawList.length < 1 || rawList.length > 5) {
    throw validationError(40002, 'metrics 须为 1..5 个', { metrics: ['metrics 须为 1..5 个'] })
  }
  for (const metric of rawList) {
    if (!REPORT_METRICS.includes(metric as ReportMetric)) {
      throw validationError(40002, `metrics 含非法指标：${metric}`, {
        metrics: ['metrics 含非法 ReportMetric 枚举值'],
      })
    }
  }
  return [...new Set(rawList)] as ReportMetric[]
}

export function mockReportExport(query: ReportExportQuery): ReportExportFile {
  const report = (query.report ?? '').trim() as ReportType
  if (!REPORT_TYPES.includes(report)) {
    throw validationError(40002, 'report 枚举值非法', { report: ['report 须为 ReportType 枚举值'] })
  }
  const { dateFrom, dateTo } = resolveReportRange(query.date_from, query.date_to, 29)
  const status = (query.status ?? '').trim()

  const csvCell = (value: unknown): string => {
    const text = value === null || value === undefined ? '' : String(value)
    return /[",\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text
  }
  const lines: Array<Array<string | number | null | undefined>> = []
  if (report === 'resources') {
    lines.push(['resource_id', 'type', 'title', 'storage_kind', 'status', 'created_at'])
    for (const item of resources) {
      if (!inDateRange(item.created_at, dateFrom, dateTo)) continue
      if (status && item.status !== status) continue
      lines.push([item.resource_id, item.type, item.title, item.storage_kind, item.status, item.created_at])
    }
  } else if (report === 'orders') {
    lines.push(['order_id', 'order_no', 'biz_type', 'amount_cents', 'status', 'paid_at', 'created_at'])
    for (const item of mockOrders) {
      if (!inDateRange(item.created_at, dateFrom, dateTo)) continue
      if (status && item.status !== status) continue
      lines.push([
        item.order_id,
        item.order_no,
        item.biz_type,
        item.amount_cents,
        item.status,
        item.paid_at ?? '',
        item.created_at,
      ])
    }
  } else if (report === 'membership') {
    lines.push(['entitlement_id', 'user_id', 'resource_id', 'source_type', 'status', 'created_at'])
  } else if (report === 'links') {
    lines.push(['resource_id', 'title', 'link_status', 'created_at'])
    for (const item of resources) {
      if (item.storage_kind !== 'link_only') continue
      if (!inDateRange(item.created_at, dateFrom, dateTo)) continue
      const linkStatus = str((item.extra as Record<string, unknown> | null | undefined)?.link_status)
      if (status && linkStatus !== status) continue
      lines.push([item.resource_id, item.title, linkStatus, item.created_at])
    }
  } else if (report === 'imports') {
    lines.push(['job_id', 'status', 'total_count', 'success_count', 'failed_count', 'created_at'])
  } else {
    lines.push(['knowledge_id', 'title', 'created_at'])
  }

  const csv = `\ufeff${lines.map((row) => row.map(csvCell).join(',')).join('\r\n')}\r\n`
  return {
    blob: new Blob([csv], { type: 'text/csv;charset=utf-8' }),
    filename: `${report}_${dateFrom}_${dateTo}.csv`,
  }
}

export async function mockRequest<T>(
  path: string,
  method: string,
  rawBody: unknown,
  rawQuery: Record<string, QueryValue> = {},
): Promise<T> {
  await new Promise((resolve) => setTimeout(resolve, 120))
  const query = rawQuery
  const body = asRecord(rawBody)

  // ===== Auth =====
  if (method === 'POST' && path === '/auth/login') {
    if (!str(body.username).trim() || !str(body.password)) {
      throw new ApiError(40101, '账号或密码错误', 'req_mock', 401)
    }
    return { admin, csrf_token: 'mock-csrf-token' } as T
  }
  if (method === 'POST' && path === '/auth/logout') return null as T
  if (method === 'GET' && path === '/auth/me') return admin as T

  // ===== Resources =====
  if (method === 'GET' && path === '/resources') {
    let list = [...resources]
    const keyword = str(query.keyword).trim().toLowerCase()
    if (keyword) {
      list = list.filter(
        (item) =>
          item.title.toLowerCase().includes(keyword) ||
          (item.summary ?? '').toLowerCase().includes(keyword),
      )
    }
    if (query.type) list = list.filter((item) => item.type === query.type)
    if (query.status) list = list.filter((item) => item.status === query.status)
    if (query.storage_kind) list = list.filter((item) => item.storage_kind === query.storage_kind)
    if (query.access_mode) list = list.filter((item) => item.access_mode === query.access_mode)
    const categoryId = num(query.category_id)
    if (categoryId !== undefined) list = list.filter((item) => item.category_ids?.includes(categoryId))
    const tagId = num(query.tag_id)
    if (tagId !== undefined) list = list.filter((item) => item.tag_ids?.includes(tagId))
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || undefined,
      ['resource_id', 'updated_at', 'created_at', 'price'],
      { price: 'price_cents' },
    ) as unknown as Resource[]
    return paginate(sorted, query) as T
  }
  if (method === 'POST' && path === '/resources') {
    if (!str(body.title).trim() || !str(body.type) || !str(body.storage_kind) || !str(body.access_mode)) {
      throw new ApiError(40001, '缺少必填字段', 'req_mock', 422)
    }
    const created: Resource = {
      resource_id: ++resourceSeq,
      type: str(body.type) as ResourceType,
      title: str(body.title).trim(),
      subtitle: str(body.subtitle) || null,
      summary: str(body.summary) || null,
      format: str(body.format) || null,
      storage_kind: body.storage_kind === 'link_only' ? 'link_only' : 'hosted',
      storage_key: str(body.storage_key) || null,
      storage_provider: (body.storage_provider as Resource['storage_provider']) ?? null,
      size_bytes: body.storage_kind === 'link_only' ? 0 : num(body.size_bytes) ?? 0,
      preview_key: str(body.preview_key) || null,
      is_paid: bool(body.is_paid),
      price_cents: num(body.price_cents) ?? 0,
      access_mode: body.access_mode as Resource['access_mode'],
      status: 'draft',
      category_ids: arr(body.category_ids).map((item) => Number(item)).filter(Number.isFinite),
      tag_ids: arr(body.tag_ids).map((item) => Number(item)).filter(Number.isFinite),
      license_type: (body.license_type as Resource['license_type']) ?? null,
      license_status: (body.license_status as Resource['license_status']) ?? null,
      license_expire_at: str(body.license_expire_at) || null,
      source_type: str(body.source_type) || null,
      source_ref: str(body.source_ref) || null,
      version: 1,
      extra: (body.extra as Record<string, unknown> | undefined) ?? null,
      created_at: now(),
      updated_at: now(),
    }
    resources.unshift(created)
    return created as T
  }
  const resourceMatch = path.match(/^\/resources\/(\d+)$/)
  if (resourceMatch) {
    const id = Number(resourceMatch[1])
    if (method === 'GET') return findResource(id) as T
    if (method === 'PATCH') {
      const target = findResource(id)
      const updatable = [
        'title', 'subtitle', 'summary', 'type', 'format', 'storage_kind', 'size_bytes', 'storage_key',
        'storage_provider', 'preview_key', 'license_type', 'license_status', 'license_expire_at',
        'source_type', 'source_ref', 'is_paid', 'price_cents', 'access_mode', 'category_ids', 'tag_ids', 'extra',
      ]
      for (const key of updatable) {
        if (key in body) {
          ;(target as unknown as Record<string, unknown>)[key] = body[key]
        }
      }
      target.version = (target.version ?? 1) + 1
      target.updated_at = now()
      return { ...target } as T
    }
    if (method === 'DELETE') {
      const index = resources.findIndex((item) => item.resource_id === id)
      if (index < 0) throw new ApiError(40401, '资源不存在', 'req_mock', 404)
      resources.splice(index, 1)
      return null as T
    }
  }
  const publishMatch = path.match(/^\/resources\/(\d+)\/publish$/)
  if (method === 'POST' && publishMatch) {
    const target = findResource(Number(publishMatch[1]))
    const channels = arr(body.channels).filter((item): item is PublishChannel =>
      ['h5', 'mp-weixin', 'app', 'web'].includes(String(item)),
    )
    if (!channels.length) throw new ApiError(40001, 'channels 不能为空', 'req_mock', 422)
    if (target.storage_kind === 'link_only' && channels.includes('mp-weixin')) {
      throw new ApiError(40002, '仅外链资源不进入微信小程序', 'req_mock', 422)
    }
    const explicitPlatforms = arr(body.platforms).filter((item): item is PublishPlatform =>
      ['h5', 'mp-weixin', 'android', 'ios', 'harmony', 'web'].includes(String(item)),
    )
    const platforms = explicitPlatforms.length
      ? explicitPlatforms
      : channels.flatMap((channel) => DEFAULT_PLATFORMS[channel])
    const resultTasks: PublishTask[] = []
    for (const channel of channels) {
      const channelPlatforms = platforms.filter((platform) =>
        channel === 'h5'
          ? platform === 'h5'
          : channel === 'mp-weixin'
            ? platform === 'mp-weixin'
            : channel === 'web'
              ? platform === 'web'
              : ['android', 'ios', 'harmony'].includes(platform),
      )
      for (const platform of channelPlatforms) {
        let task = publishTasks.find(
          (item) => item.resource_id === target.resource_id && item.channel === channel && item.platform === platform,
        )
        if (!task) {
          task = {
            task_id: ++taskSeq,
            resource_id: target.resource_id,
            channel,
            platform,
            status: 'pending',
            retry_count: 0,
            error_message: '',
            created_at: now(),
            updated_at: now(),
          }
          publishTasks.unshift(task)
        }
        resultTasks.push({ ...task })
      }
    }
    target.status = 'published'
    target.updated_at = now()
    const channelsSet = new Set([...arr((target.extra as Record<string, unknown> | undefined)?.channels), ...channels])
    target.extra = { ...(target.extra ?? {}), channels: [...channelsSet] }
    return { resource: { ...target }, tasks: resultTasks } as T
  }
  const offlineMatch = path.match(/^\/resources\/(\d+)\/offline$/)
  if (method === 'POST' && offlineMatch) {
    const target = findResource(Number(offlineMatch[1]))
    if (target.status !== 'published') throw new ApiError(40902, '仅已发布资源可下架', 'req_mock', 409)
    target.status = 'offline'
    target.updated_at = now()
    return { ...target } as T
  }
  const takedownPendingMatch = path.match(/^\/resources\/(\d+)\/takedown-pending$/)
  if (method === 'POST' && takedownPendingMatch) {
    const target = findResource(Number(takedownPendingMatch[1]))
    const reason = str(body.reason).trim()
    if (!reason) throw validationError(40001, 'reason 必填', { reason: ['reason 必填'] })
    if (reason.length > 512) throw validationError(40001, 'reason 超长', { reason: ['reason 不超过 512 字'] })
    if (str(body.ticket_no).length > 64) {
      throw validationError(40001, 'ticket_no 超长', { ticket_no: ['ticket_no 不超过 64 字'] })
    }
    if (target.status !== 'published') {
      throw new ApiError(40902, '仅已发布资源可标记侵权待下架', 'req_mock', 409)
    }
    target.status = 'takedown_pending'
    target.extra = { ...(target.extra ?? {}), channels: [] }
    target.updated_at = now()
    return { ...target } as T
  }
  const takedownMatch = path.match(/^\/resources\/(\d+)\/takedown$/)
  if (method === 'POST' && takedownMatch) {
    const target = findResource(Number(takedownMatch[1]))
    const reason = str(body.reason).trim()
    if (!reason) throw validationError(40001, 'reason 必填', { reason: ['reason 必填'] })
    if (body.confirm !== true) {
      throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
    }
    if (target.status !== 'takedown_pending') {
      throw new ApiError(40902, '仅侵权待下架资源可确认下架', 'req_mock', 409)
    }
    target.status = 'takedown'
    target.extra = { ...(target.extra ?? {}), channels: [] }
    target.updated_at = now()
    return { resource: { ...target }, revoked_entitlement_count: 0 } as T
  }
  if (method === 'POST' && path === '/resources/batch-pricing') {
    const rawIds = body.resource_ids
    if (!Array.isArray(rawIds) || rawIds.length < 1 || rawIds.length > 200) {
      throw validationError(40001, 'resource_ids 非法', {
        resource_ids: ['resource_ids 必填，1..200 个'],
      })
    }
    const ids = rawIds.map((item) => Number(item))
    if (
      ids.some((id) => !Number.isInteger(id) || id < 1) ||
      new Set(ids).size !== ids.length
    ) {
      throw validationError(40001, 'resource_ids 非法', {
        resource_ids: ['resource_ids 必须为去重的正整数'],
      })
    }
    const hasAccessMode = typeof body.access_mode === 'string' && body.access_mode !== ''
    const hasIsPaid = typeof body.is_paid === 'boolean'
    const hasPrice = typeof body.price_cents === 'number'
    if (!hasAccessMode && !hasIsPaid && !hasPrice) {
      throw validationError(40001, '至少设置一项', {
        fields: ['access_mode / is_paid / price_cents 至少传 1 个'],
      })
    }
    if (
      hasAccessMode &&
      !['free', 'membership', 'single_purchase', 'both'].includes(String(body.access_mode))
    ) {
      throw validationError(40002, 'access_mode 枚举非法', { access_mode: ['access_mode 枚举非法'] })
    }
    if (hasPrice) {
      const price = Number(body.price_cents)
      if (!Number.isInteger(price) || price < 0 || price > 9999999999) {
        throw validationError(40001, 'price_cents 非法', {
          price_cents: ['price_cents 必须为 0..9999999999 的整数分'],
        })
      }
    }
    if (str(body.reason).length > 255) {
      throw validationError(40001, 'reason 超长', { reason: ['reason 不超过 255 字'] })
    }
    if (body.confirm !== true) {
      throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
    }
    const params: Record<string, unknown> = { resource_ids: ids }
    if (hasAccessMode) params.access_mode = body.access_mode
    if (hasIsPaid) params.is_paid = body.is_paid
    if (hasPrice) params.price_cents = body.price_cents
    if (str(body.reason).trim()) params.reason = str(body.reason).trim()

    const job: Job = {
      job_id: batchJobSeq++,
      job_type: 'batch_resource_pricing',
      status: 'success',
      total_count: ids.length,
      success_count: 0,
      failed_count: 0,
      params,
      created_by: admin.admin_id,
      created_at: now(),
      updated_at: now(),
    }
    batchJobs.unshift(job)
    const items: JobItem[] = []
    for (const resourceId of ids) {
      const target = resources.find((item) => item.resource_id === resourceId)
      const item: JobItem = {
        item_id: jobItemSeq++,
        job_id: job.job_id,
        resource_id: resourceId,
        status: 'failed',
        retry_count: 0,
        error_code: null,
        error_message: null,
        before: null,
        after: null,
        created_at: now(),
        updated_at: now(),
      }
      if (!target) {
        item.error_code = 40401
        item.error_message = '资源不存在'
      } else {
        item.before = pricingSnapshot(target)
        applyPricingParams(target, params)
        item.after = pricingSnapshot(target)
        item.status = 'success'
      }
      batchJobItems.push(item)
      items.push(item)
    }
    syncBatchJobSummary(job)
    return { job, items } as unknown as T
  }
  if (method === 'GET' && path === '/batch-jobs') {
    let list = batchJobs.map((job) => ({ ...job }))
    if (query.job_type) list = list.filter((job) => job.job_type === query.job_type)
    if (query.status) list = list.filter((job) => job.status === query.status)
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || 'job_id:desc',
      ['job_id', 'created_at', 'updated_at'],
    ) as unknown as Job[]
    return paginate(sorted, query) as T
  }
  const retryBatchMatch = path.match(/^\/batch-jobs\/(\d+)\/retry-failed$/)
  if (method === 'POST' && retryBatchMatch) {
    const job = batchJobs.find((item) => item.job_id === Number(retryBatchMatch[1]))
    if (!job) throw new ApiError(40401, '批量任务不存在', 'req_mock', 404)
    if (body.confirm !== true) {
      throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
    }
    const failed = batchJobItems.filter(
      (item) => item.job_id === job.job_id && item.status === 'failed',
    )
    if (!failed.length) throw new ApiError(40902, '无失败项可重试', 'req_mock', 409)
    if (failed.some((item) => item.retry_count >= 3)) {
      throw new ApiError(40902, '重试已达上限 3 次', 'req_mock', 409)
    }
    const params = job.params ?? {}
    for (const item of failed) {
      item.retry_count += 1
      item.updated_at = now()
      const target = resources.find((res) => res.resource_id === item.resource_id)
      if (!target) {
        item.status = 'failed'
        item.error_code = 40401
        item.error_message = '资源不存在'
        continue
      }
      item.before = pricingSnapshot(target)
      applyPricingParams(target, params)
      item.after = pricingSnapshot(target)
      item.status = 'success'
      item.error_code = null
      item.error_message = null
    }
    syncBatchJobSummary(job)
    const items = batchJobItems
      .filter((item) => item.job_id === job.job_id)
      .sort((a, b) => a.item_id - b.item_id)
    return { job, items } as unknown as T
  }
  const batchJobMatch = path.match(/^\/batch-jobs\/(\d+)$/)
  if (method === 'GET' && batchJobMatch) {
    const job = batchJobs.find((item) => item.job_id === Number(batchJobMatch[1]))
    if (!job) throw new ApiError(40401, '批量任务不存在', 'req_mock', 404)
    const items = batchJobItems
      .filter((item) => item.job_id === job.job_id)
      .sort((a, b) => a.item_id - b.item_id)
    const detail: BatchJobDetail = { job, items }
    return detail as unknown as T
  }

  // ===== Categories =====
  if (method === 'GET' && path === '/categories') {
    let list = [...categories]
    const parentId = num(query.parent_id)
    if (parentId !== undefined) list = list.filter((item) => (item.parent_id ?? 0) === parentId)
    return paginate(list, query) as T
  }
  if (method === 'POST' && path === '/categories') {
    if (!str(body.name).trim()) throw new ApiError(40001, '分类名称不能为空', 'req_mock', 422)
    const created: Category = {
      category_id: ++categorySeq,
      parent_id: num(body.parent_id) || null,
      name: str(body.name).trim(),
      slug: str(body.slug) || null,
      sort: num(body.sort) ?? 0,
      status: (body.status as AccountStatus) ?? 'active',
      created_at: now(),
      updated_at: now(),
    }
    categories.push(created)
    return created as T
  }
  const categoryMatch = path.match(/^\/categories\/(\d+)$/)
  if (categoryMatch) {
    const id = Number(categoryMatch[1])
    if (method === 'PATCH') {
      const target = findCategory(id)
      if ('parent_id' in body) {
        const nextParent = num(body.parent_id) ?? 0
        if (nextParent === id) throw new ApiError(40001, '父分类不能是自身', 'req_mock', 422)
        target.parent_id = nextParent || null
      }
      if ('name' in body) target.name = str(body.name).trim() || target.name
      if ('slug' in body) target.slug = str(body.slug) || null
      if ('sort' in body) target.sort = num(body.sort) ?? target.sort
      if ('status' in body) target.status = body.status as AccountStatus
      target.updated_at = now()
      return { ...target } as T
    }
    if (method === 'DELETE') {
      findCategory(id)
      if (categories.some((item) => item.parent_id === id)) {
        throw new ApiError(40902, '存在子分类，无法删除', 'req_mock', 409)
      }
      if (resources.some((item) => item.category_ids?.includes(id))) {
        throw new ApiError(40902, '分类已关联资源，无法删除', 'req_mock', 409)
      }
      const index = categories.findIndex((item) => item.category_id === id)
      categories.splice(index, 1)
      return null as T
    }
  }

  // ===== Tags =====
  if (method === 'GET' && path === '/tags') {
    let list = [...tags]
    const keyword = str(query.keyword).trim().toLowerCase()
    if (keyword) list = list.filter((item) => item.name.toLowerCase().includes(keyword))
    return paginate(list, query) as T
  }
  if (method === 'POST' && path === '/tags') {
    if (!str(body.name).trim()) throw new ApiError(40001, '标签名称不能为空', 'req_mock', 422)
    const created: Tag = {
      tag_id: ++tagSeq,
      name: str(body.name).trim(),
      slug: str(body.slug) || null,
      status: (body.status as AccountStatus) ?? 'active',
      created_at: now(),
      updated_at: now(),
    }
    tags.push(created)
    return created as T
  }
  const tagMatch = path.match(/^\/tags\/(\d+)$/)
  if (tagMatch) {
    const id = Number(tagMatch[1])
    if (method === 'PATCH') {
      const target = findTag(id)
      if ('name' in body) target.name = str(body.name).trim() || target.name
      if ('slug' in body) target.slug = str(body.slug) || null
      if ('status' in body) target.status = body.status as AccountStatus
      target.updated_at = now()
      return { ...target } as T
    }
    if (method === 'DELETE') {
      findTag(id)
      if (resources.some((item) => item.tag_ids?.includes(id))) {
        throw new ApiError(40902, '标签已被资源引用，无法删除', 'req_mock', 409)
      }
      tags.splice(tags.findIndex((item) => item.tag_id === id), 1)
      return null as T
    }
  }

  // ===== Publish tasks =====
  if (method === 'GET' && path === '/publish-tasks') {
    let list = [...publishTasks]
    const resourceId = num(query.resource_id)
    if (resourceId !== undefined) list = list.filter((item) => item.resource_id === resourceId)
    if (query.channel) list = list.filter((item) => item.channel === query.channel)
    if (query.platform) list = list.filter((item) => item.platform === query.platform)
    if (query.status) list = list.filter((item) => item.status === query.status)
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || undefined,
      ['task_id', 'created_at', 'updated_at'],
    ) as unknown as PublishTask[]
    return paginate(sorted, query) as T
  }
  const retryMatch = path.match(/^\/publish-tasks\/(\d+)\/retry$/)
  if (method === 'POST' && retryMatch) {
    const target = publishTasks.find((item) => item.task_id === Number(retryMatch[1]))
    if (!target) throw new ApiError(40401, '发布任务不存在', 'req_mock', 404)
    if (target.status !== 'failed') throw new ApiError(40902, '仅失败任务可重试', 'req_mock', 409)
    target.status = 'pending'
    target.retry_count += 1
    target.updated_at = now()
    return { ...target } as T
  }

  // ===== Admins =====
  if (method === 'GET' && path === '/admins') {
    let list = [...mockAdmins]
    const keyword = str(query.keyword).trim().toLowerCase()
    if (keyword) {
      list = list.filter(
        (item) =>
          item.username.toLowerCase().includes(keyword) ||
          (item.display_name ?? '').toLowerCase().includes(keyword),
      )
    }
    if (query.status) list = list.filter((item) => item.status === query.status)
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || undefined,
      ['admin_id', 'username', 'created_at', 'updated_at'],
    ) as unknown as AdminUser[]
    return paginate(sorted, query) as T
  }
  if (method === 'POST' && path === '/admins') {
    if (!str(body.username).trim() || !str(body.password) || !arr(body.role_ids).length) {
      throw new ApiError(40001, '缺少必填字段', 'req_mock', 422)
    }
    if (mockAdmins.some((item) => item.username === str(body.username).trim())) {
      throw new ApiError(40901, '用户名已存在', 'req_mock', 409)
    }
    const created: AdminUser = {
      admin_id: ++adminSeq,
      username: str(body.username).trim(),
      display_name: str(body.display_name).trim() || null,
      status: (body.status as AccountStatus) ?? 'active',
      role_ids: arr(body.role_ids).map((item) => Number(item)).filter(Number.isFinite),
      last_login_at: null,
      created_at: now(),
      updated_at: now(),
    }
    mockAdmins.push(created)
    return created as T
  }
  const adminMatch = path.match(/^\/admins\/(\d+)$/)
  if (method === 'PATCH' && adminMatch) {
    const target = mockAdmins.find((item) => item.admin_id === Number(adminMatch[1]))
    if (!target) throw new ApiError(40401, '管理员不存在', 'req_mock', 404)
    if (target.admin_id === admin.admin_id && body.status === 'disabled') {
      throw new ApiError(40902, '不能禁用当前登录账号', 'req_mock', 409)
    }
    if ('display_name' in body) target.display_name = str(body.display_name).trim() || null
    if ('role_ids' in body) target.role_ids = arr(body.role_ids).map((item) => Number(item)).filter(Number.isFinite)
    if ('status' in body) target.status = body.status as AccountStatus
    target.updated_at = now()
    return { ...target } as T
  }

  // ===== Roles =====
  if (method === 'GET' && path === '/roles') {
    let list = [...mockRoles]
    const keyword = str(query.keyword).trim().toLowerCase()
    if (keyword) list = list.filter((item) => item.name.toLowerCase().includes(keyword))
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || undefined,
      ['role_id', 'name', 'created_at', 'updated_at'],
    ) as unknown as Role[]
    return paginate(sorted, query) as T
  }
  if (method === 'POST' && path === '/roles') {
    if (!str(body.name).trim() || !arr(body.permissions).length || !str(body.data_scope)) {
      throw new ApiError(40001, '缺少必填字段', 'req_mock', 422)
    }
    if (mockRoles.some((item) => item.name === str(body.name).trim())) {
      throw new ApiError(40901, '角色名已存在', 'req_mock', 409)
    }
    const created: Role = {
      role_id: ++roleSeq,
      name: str(body.name).trim(),
      description: str(body.description),
      permissions: arr(body.permissions) as PermissionCode[],
      data_scope: body.data_scope as Role['data_scope'],
      status: (body.status as AccountStatus) ?? 'active',
      category_ids: arr(body.category_ids).map((item) => Number(item)).filter(Number.isFinite),
      is_builtin: false,
      created_at: now(),
      updated_at: now(),
    }
    mockRoles.push(created)
    return created as T
  }
  const roleMatch = path.match(/^\/roles\/(\d+)$/)
  if (method === 'PATCH' && roleMatch) {
    const target = mockRoles.find((item) => item.role_id === Number(roleMatch[1]))
    if (!target) throw new ApiError(40401, '角色不存在', 'req_mock', 404)
    if ('name' in body) target.name = str(body.name).trim() || target.name
    if ('description' in body) target.description = str(body.description)
    if ('permissions' in body) target.permissions = arr(body.permissions) as PermissionCode[]
    if ('data_scope' in body) target.data_scope = body.data_scope as Role['data_scope']
    if ('category_ids' in body) {
      target.category_ids = arr(body.category_ids).map((item) => Number(item)).filter(Number.isFinite)
    }
    if ('status' in body) target.status = body.status as AccountStatus
    target.updated_at = now()
    return { ...target } as T
  }

  // ===== Audit logs =====
  if (method === 'GET' && path === '/audit-logs') {
    let list = [...mockAuditLogs]
    const actorId = num(query.actor_id)
    if (actorId !== undefined) list = list.filter((item) => item.actor_id === actorId)
    if (query.action) list = list.filter((item) => item.action === query.action)
    if (query.object_type) list = list.filter((item) => item.object_type === query.object_type)
    if (query.object_id) list = list.filter((item) => item.object_id.includes(str(query.object_id)))
    if (query.request_id) list = list.filter((item) => item.request_id.includes(str(query.request_id)))
    if (query.created_from) list = list.filter((item) => item.created_at >= str(query.created_from))
    if (query.created_to) list = list.filter((item) => item.created_at <= str(query.created_to))
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || undefined,
      ['created_at', 'log_id'],
    ) as unknown as AuditLog[]
    return paginate(sorted, query) as T
  }

  // ===== 阶段 2: 会员设置（契约 0.6.0-stage3 /settings/membership） =====
  if (method === 'GET' && path === '/settings/membership') {
    return { ...mockMembershipSettings } as T
  }
  if (method === 'PATCH' && path === '/settings/membership') {
    const errors: Record<string, string[]> = {}
    if (!bool(body.confirm)) errors.confirm = ['confirm 必须为 true']
    const nextDiscount =
      'member_discount_percent' in body
        ? num(body.member_discount_percent)
        : mockMembershipSettings.member_discount_percent
    if (
      nextDiscount === undefined ||
      !Number.isInteger(nextDiscount) ||
      nextDiscount < 1 ||
      nextDiscount > 100
    ) {
      errors.member_discount_percent = ['member_discount_percent 须为 1–100 的整数']
    }
    const nextQuota =
      'monthly_free_quota' in body
        ? num(body.monthly_free_quota)
        : mockMembershipSettings.monthly_free_quota
    if (nextQuota === undefined || !Number.isInteger(nextQuota) || nextQuota < 0) {
      errors.monthly_free_quota = ['monthly_free_quota 须为大于等于 0 的整数']
    }
    const nextEnabled =
      'free_quota_enabled' in body
        ? body.free_quota_enabled
        : mockMembershipSettings.free_quota_enabled
    if (typeof nextEnabled !== 'boolean') {
      errors.free_quota_enabled = ['free_quota_enabled 须为布尔值']
    }
    if (Object.keys(errors).length) throw validationError(40001, '参数校验失败', errors)
    const expected = num(body.expected_version)
    if (expected !== undefined && expected !== mockMembershipSettings.version) {
      throw new ApiError(40902, '配置版本不一致，请刷新后重试', 'req_mock', 409)
    }
    mockMembershipSettings.member_discount_percent = nextDiscount as number
    mockMembershipSettings.monthly_free_quota = nextQuota as number
    mockMembershipSettings.free_quota_enabled = nextEnabled as boolean
    mockMembershipSettings.version += 1
    mockMembershipSettings.updated_at = now()
    return { ...mockMembershipSettings } as T
  }

  // ===== 1B: 会员计划 =====
  if (method === 'GET' && path === '/membership-plans') {
    let list = [...mockMembershipPlans]
    const keyword = str(query.keyword).trim().toLowerCase()
    if (keyword) list = list.filter((item) => item.name.toLowerCase().includes(keyword))
    if (query.is_on_sale === 'true' || query.is_on_sale === 'false') {
      const onSale = query.is_on_sale === 'true'
      list = list.filter((item) => item.is_on_sale === onSale)
    }
    // duration_days 不参与排序；排序白名单仅保留非周期字段
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || undefined,
      ['plan_id', 'price', 'created_at', 'updated_at'],
      { price: 'price_cents' },
    ) as unknown as MembershipPlan[]
    return paginate(sorted, query) as T
  }
  if (method === 'POST' && path === '/membership-plans') {
    const name = str(body.name).trim()
    const price = num(body.price_cents)
    const errors: Record<string, string[]> = {}
    if (!bool(body.confirm)) errors.confirm = ['confirm 必须为 true']
    if (!name) errors.name = ['请输入套餐名称']
    if (price === undefined || !Number.isInteger(price) || price < 0) {
      errors.price_cents = ['price_cents 须为非负整数（分）']
    }
    const isLifetime = bool(body.is_lifetime)
    let durationValue = 0
    let durationUnit: VipDurationUnit = 'day'
    if (!isLifetime) {
      const value = num(body.duration_value)
      const unit = str(body.duration_unit)
      if (value === undefined || !Number.isInteger(value) || value < 1) {
        errors.duration_value = ['duration_value 须为正整数']
      }
      if (!isVipDurationUnit(unit)) {
        errors.duration_unit = ['duration_unit 仅支持 day/week/month/year']
      }
      if (
        value !== undefined &&
        Number.isInteger(value) &&
        value >= 1 &&
        isVipDurationUnit(unit) &&
        value * DURATION_DAYS_FACTOR[unit] > 36500
      ) {
        errors.duration_value = ['周期折算天数不能超过 36500 天']
      }
      if (!errors.duration_value) durationValue = value as number
      if (isVipDurationUnit(unit)) durationUnit = unit
    }
    if (Object.keys(errors).length) throw validationError(40001, '参数校验失败', errors)
    const created: MembershipPlan = {
      plan_id: ++planSeq,
      name,
      level: str(body.level).slice(0, 32),
      price_cents: price as number,
      duration_value: isLifetime ? 0 : durationValue,
      duration_unit: isLifetime ? 'day' : durationUnit,
      is_lifetime: isLifetime,
      benefits: body.benefits === null ? null : typeof body.benefits === 'string' ? body.benefits : null,
      is_on_sale: typeof body.is_on_sale === 'boolean' ? body.is_on_sale : false,
      created_at: now(),
      updated_at: now(),
    }
    mockMembershipPlans.unshift(created)
    return { ...created } as T
  }
  const planMatch = path.match(/^\/membership-plans\/(\d+)$/)
  if (planMatch) {
    const id = Number(planMatch[1])
    const target = mockMembershipPlans.find((item) => item.plan_id === id)
    if (!target) throw new ApiError(40401, '会员计划不存在', 'req_mock', 404)
    if (method === 'GET') return { ...target } as T
    if (method === 'PATCH') {
      if (!bool(body.confirm)) {
        throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
      }
      const errors: Record<string, string[]> = {}
      if ('name' in body && !str(body.name).trim()) errors.name = ['套餐名称不能为空']
      if ('price_cents' in body) {
        const price = num(body.price_cents)
        if (price === undefined || !Number.isInteger(price) || price < 0) {
          errors.price_cents = ['price_cents 须为非负整数（分）']
        }
      }
      const hasDurationChange =
        'duration_value' in body || 'duration_unit' in body || 'is_lifetime' in body
      let nextIsLifetime = target.is_lifetime
      let nextDurationValue = target.duration_value ?? 0
      let nextDurationUnit: VipDurationUnit = isVipDurationUnit(target.duration_unit)
        ? target.duration_unit
        : 'day'
      if (hasDurationChange) {
        nextIsLifetime = 'is_lifetime' in body ? bool(body.is_lifetime) : target.is_lifetime
        if (nextIsLifetime) {
          nextDurationValue = 0
          nextDurationUnit = 'day'
        } else {
          const rawValue =
            'duration_value' in body ? num(body.duration_value) : target.duration_value ?? undefined
          const rawUnit =
            'duration_unit' in body ? str(body.duration_unit) : nextDurationUnit
          if (rawValue === undefined || !Number.isInteger(rawValue) || rawValue < 1) {
            errors.duration_value = ['duration_value 须为正整数']
          }
          if (!isVipDurationUnit(rawUnit)) {
            errors.duration_unit = ['duration_unit 仅支持 day/week/month/year']
          }
          if (
            rawValue !== undefined &&
            Number.isInteger(rawValue) &&
            rawValue >= 1 &&
            isVipDurationUnit(rawUnit) &&
            rawValue * DURATION_DAYS_FACTOR[rawUnit] > 36500
          ) {
            errors.duration_value = ['周期折算天数不能超过 36500 天']
          }
          if (!errors.duration_value) nextDurationValue = rawValue as number
          if (isVipDurationUnit(rawUnit)) nextDurationUnit = rawUnit
        }
      }
      if (Object.keys(errors).length) throw validationError(40001, '参数校验失败', errors)
      if ('name' in body) target.name = str(body.name).trim()
      if ('level' in body) target.level = str(body.level).slice(0, 32)
      if ('price_cents' in body) target.price_cents = num(body.price_cents) as number
      if (hasDurationChange) {
        target.is_lifetime = nextIsLifetime
        target.duration_value = nextDurationValue
        target.duration_unit = nextDurationUnit
      }
      if ('benefits' in body) {
        target.benefits = body.benefits === null ? null : typeof body.benefits === 'string' ? body.benefits : null
      }
      if ('is_on_sale' in body) target.is_on_sale = bool(body.is_on_sale)
      target.updated_at = now()
      return { ...target } as T
    }
    if (method === 'DELETE') {
      if (mockOrders.some((item) => item.biz_type === 'vip' && item.biz_id === id)) {
        throw new ApiError(40902, '会员计划已产生订单，无法删除', 'req_mock', 409)
      }
      mockMembershipPlans.splice(mockMembershipPlans.findIndex((item) => item.plan_id === id), 1)
      return null as T
    }
  }

  // ===== 1B: 订单 / 人工退款 =====
  if (method === 'GET' && path === '/orders') {
    let list = [...mockOrders]
    const orderNo = str(query.order_no).trim()
    if (orderNo) list = list.filter((item) => item.order_no === orderNo)
    const userId = num(query.user_id)
    if (userId !== undefined) list = list.filter((item) => item.user_id === userId)
    if (query.biz_type) list = list.filter((item) => item.biz_type === query.biz_type)
    if (query.status) list = list.filter((item) => item.status === query.status)
    const createdFrom = str(query.created_from)
    const createdTo = str(query.created_to)
    if (createdFrom && createdTo && createdFrom > createdTo) {
      throw validationError(40001, 'created_from 不能晚于 created_to', {
        created_from: ['created_from 不能晚于 created_to'],
      })
    }
    if (createdFrom) list = list.filter((item) => item.created_at >= createdFrom)
    if (createdTo) list = list.filter((item) => item.created_at <= createdTo)
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || undefined,
      ['order_id', 'created_at', 'updated_at', 'amount'],
      { amount: 'amount_cents' },
    ) as unknown as Order[]
    return paginate(sorted, query) as T
  }
  const orderDetailMatch = path.match(/^\/orders\/(\d+)$/)
  if (method === 'GET' && orderDetailMatch) {
    const order = mockOrders.find((item) => item.order_id === Number(orderDetailMatch[1]))
    if (!order) throw new ApiError(40401, '订单不存在', 'req_mock', 404)
    return buildOrderDetail(order) as T
  }
  const orderCloseMatch = path.match(/^\/orders\/(\d+)\/close$/)
  if (method === 'POST' && orderCloseMatch) {
    if (!bool(body.confirm)) {
      throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
    }
    const order = mockOrders.find((item) => item.order_id === Number(orderCloseMatch[1]))
    if (!order) throw new ApiError(40401, '订单不存在', 'req_mock', 404)
    if (order.status !== 'created') throw new ApiError(40902, '仅待支付订单可关闭', 'req_mock', 409)
    order.status = 'closed'
    order.updated_at = now()
    return buildOrderDetail(order) as T
  }
  const orderRefundMatch = path.match(/^\/orders\/(\d+)\/refund$/)
  if (method === 'POST' && orderRefundMatch) {
    if (!bool(body.confirm)) {
      throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
    }
    const order = mockOrders.find((item) => item.order_id === Number(orderRefundMatch[1]))
    if (!order) throw new ApiError(40401, '订单不存在', 'req_mock', 404)
    const reason = str(body.reason).trim()
    if (!reason) throw validationError(40001, '请填写退款原因', { reason: ['请填写退款原因'] })
    if (order.status !== 'paid' && order.status !== 'fulfilled') {
      throw new ApiError(40902, '仅已支付/已履约订单可申请退款', 'req_mock', 409)
    }
    if (mockRefunds.some((item) => item.order_id === order.order_id && item.status === 'pending')) {
      throw new ApiError(40901, '该订单已有待处理的退款申请', 'req_mock', 409)
    }
    if ('amount_cents' in body && num(body.amount_cents) !== order.amount_cents) {
      throw validationError(40001, '1B 仅支持全额退款', {
        amount_cents: ['退款金额必须等于订单金额'],
      })
    }
    const refund: RefundRecord = {
      refund_id: ++refundSeq,
      order_id: order.order_id,
      order_no: order.order_no,
      provider: 'wechat',
      amount_cents: order.amount_cents,
      status: 'pending',
      reason,
      order_status_before: order.status,
      provider_refund_no: null,
      remark: str(body.remark).trim() || null,
      created_by: admin.admin_id,
      completed_by: null,
      completed_at: null,
      created_at: now(),
      updated_at: now(),
    }
    mockRefunds.push(refund)
    order.status = 'refunding'
    order.updated_at = now()
    return { ...refund } as T
  }
  const refundCompleteMatch = path.match(/^\/refund-records\/(\d+)\/complete$/)
  if (method === 'POST' && refundCompleteMatch) {
    if (!bool(body.confirm)) {
      throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
    }
    const refund = mockRefunds.find((item) => item.refund_id === Number(refundCompleteMatch[1]))
    if (!refund) throw new ApiError(40401, '退款记录不存在', 'req_mock', 404)
    if (refund.status !== 'pending') throw new ApiError(40902, '仅待处理退款记录可确认结果', 'req_mock', 409)
    const result = str(body.result)
    if (result !== 'success' && result !== 'failed') {
      throw validationError(40002, 'result 枚举值非法', { result: ['result 须为 success/failed'] })
    }
    refund.status = result
    refund.provider_refund_no = str(body.provider_refund_no).trim() || null
    refund.remark = str(body.remark).trim() || refund.remark
    refund.completed_by = admin.admin_id
    refund.completed_at = now()
    refund.updated_at = now()
    const order = mockOrders.find((item) => item.order_id === refund.order_id)
    if (order) {
      order.status = result === 'success' ? 'refunded' : refund.order_status_before ?? 'paid'
      order.updated_at = now()
    }
    return { ...refund } as T
  }

  // ===== 阶段 2: 支付配置（脱敏、只写不读） =====
  if (method === 'GET' && path === '/payment-configs') {
    let list = [...mockPaymentConfigs]
    if (query.provider) list = list.filter((item) => item.provider === query.provider)
    if (query.scene) list = list.filter((item) => item.scene === query.scene)
    return paginate(list, query) as T
  }
  if (method === 'POST' && path === '/payment-configs') {
    const errors: Record<string, string[]> = {}
    if (!bool(body.confirm)) errors.confirm = ['confirm 必须为 true']
    const provider = str(body.provider)
    const scene = str(body.scene)
    const isWechat = provider === 'wechat'
    const isAlipay = provider === 'alipay'
    if (!provider) errors.provider = ['请输入支付渠道']
    if (!scene) errors.scene = ['请输入支付场景']
    if (!str(body.app_id).trim()) errors.app_id = ['请输入 AppID']
    if (!str(body.private_key_pem).trim()) errors.private_key_pem = ['请输入商户/应用私钥 PEM']
    if (!str(body.notify_url).trim()) errors.notify_url = ['请输入回调地址']
    if (!str(body.mode)) errors.mode = ['请选择运行模式']
    if (isWechat) {
      if (!str(body.mch_id).trim()) errors.mch_id = ['请输入商户号']
      const apiKey = str(body.api_v3_key)
      if (!apiKey || apiKey.length < 32 || apiKey.length > 64) {
        errors.api_v3_key = ['API v3 Key 长度须为 32–64']
      }
      if (!str(body.cert_pem).trim()) errors.cert_pem = ['请输入商户证书 PEM']
      if (!str(body.cert_serial).trim()) errors.cert_serial = ['请输入证书序列号']
    }
    if (isAlipay && !str(body.alipay_public_key_pem).trim()) {
      errors.alipay_public_key_pem = ['请输入支付宝公钥 PEM']
    }
    if (Object.keys(errors).length) throw validationError(40001, '参数校验失败', errors)
    const allowedScenes =
      provider === 'wechat'
        ? ['mp_weixin_jsapi', 'h5_weixin_jsapi', 'h5_weixin_mweb']
        : provider === 'alipay'
          ? ['h5_alipay_wap']
          : []
    if (!allowedScenes.includes(scene)) {
      throw validationError(40002, '阶段 2 仅启用微信小程序/H5 与支付宝 H5 WAP 场景', {
        scene: ['支付渠道与场景不匹配或阶段 2 未启用'],
      })
    }
    if (mockPaymentConfigs.some((item) => item.provider === provider && item.scene === scene)) {
      throw new ApiError(40901, '该渠道/场景配置已存在', 'req_mock', 409)
    }
    const id = ++paymentConfigSeq
    const mchId = str(body.mch_id).trim()
    const apiKey = str(body.api_v3_key)
    const reqPlatforms = arr(body.enabled_platforms).filter(
      (item) => item === 'mp-weixin' || item === 'h5',
    ) as PaymentConfig['enabled_platforms']
    const created: PaymentConfig = {
      config_id: id,
      provider: provider as PaymentConfig['provider'],
      scene: scene as PaymentConfig['scene'],
      app_id: str(body.app_id).trim(),
      private_key_masked: '****已写入 Vault',
      has_private_key: true,
      notify_url: str(body.notify_url).trim(),
      return_url: str(body.return_url).trim() || null,
      enabled_platforms: reqPlatforms?.length
        ? reqPlatforms
        : scene === 'mp_weixin_jsapi'
          ? ['mp-weixin']
          : ['h5'],
      mode: str(body.mode) === 'production' ? 'production' : 'sandbox',
      is_enabled: typeof body.is_enabled === 'boolean' ? body.is_enabled : true,
      last_test_result: null,
      last_test_at: null,
      secret_ref: `vault://mock/payment_config/${id}`,
      created_at: now(),
      updated_at: now(),
    }
    if (isWechat) {
      created.mch_id_masked = `${mchId.slice(0, 4)}****${mchId.slice(-4)}`
      created.api_v3_key_masked = `****${apiKey.slice(-4)}`
      created.cert_masked = `sha256:****${str(body.cert_serial).slice(-4)}`
      created.cert_serial = str(body.cert_serial).trim()
      created.has_api_v3_key = true
      created.has_cert = true
    }
    if (isAlipay) {
      created.alipay_public_key_masked = '****已写入 Vault'
      created.has_alipay_public_key = true
    }
    mockPaymentConfigs.push(created)
    return { ...created } as T
  }
  const paymentTestMatch = path.match(/^\/payment-configs\/(\d+)\/test$/)
  if (method === 'POST' && paymentTestMatch) {
    const target = mockPaymentConfigs.find((item) => item.config_id === Number(paymentTestMatch[1]))
    if (!target) throw new ApiError(40401, '支付配置不存在', 'req_mock', 404)
    const result: PaymentConfigTestResult = {
      success: true,
      tested_at: now(),
      latency_ms: 86,
      message: 'Mock 连通性测试通过（不发起真实扣款）',
      checks: [
        { name: 'credentials_present', passed: true, detail: '凭据已配置（不展示明文）' },
        { name: 'signature', passed: true, detail: '签名逻辑 Mock 通过' },
        { name: 'certificate', passed: true, detail: '证书序列号已配置' },
        { name: 'connectivity', passed: true, detail: 'Mock 连通' },
      ],
    }
    target.last_test_result = result
    target.last_test_at = result.tested_at
    target.updated_at = now()
    return result as T
  }
  const paymentConfigMatch = path.match(/^\/payment-configs\/(\d+)$/)
  if (paymentConfigMatch) {
    const id = Number(paymentConfigMatch[1])
    const target = mockPaymentConfigs.find((item) => item.config_id === id)
    if (!target) throw new ApiError(40401, '支付配置不存在', 'req_mock', 404)
    if (method === 'GET') return { ...target } as T
    if (method === 'PATCH') {
      if (!bool(body.confirm)) {
        throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
      }
      if ('provider' in body || 'scene' in body) {
        throw validationError(40001, 'provider/scene 为不可变键', {
          provider: ['provider/scene 不可修改'],
        })
      }
      if ('mch_id' in body && str(body.mch_id).trim()) {
        const mchId = str(body.mch_id).trim()
        target.mch_id_masked = `${mchId.slice(0, 4)}****${mchId.slice(-4)}`
      }
      if ('app_id' in body) target.app_id = str(body.app_id).trim()
      if ('cert_serial' in body) target.cert_serial = str(body.cert_serial).trim()
      if ('notify_url' in body) target.notify_url = str(body.notify_url).trim()
      if ('return_url' in body) {
        target.return_url = body.return_url === null ? null : str(body.return_url).trim() || null
      }
      if ('enabled_platforms' in body) {
        target.enabled_platforms = arr(body.enabled_platforms).filter(
          (item) => item === 'mp-weixin' || item === 'h5',
        ) as PaymentConfig['enabled_platforms']
      }
      if ('mode' in body) target.mode = str(body.mode) === 'production' ? 'production' : 'sandbox'
      if ('is_enabled' in body) target.is_enabled = bool(body.is_enabled)
      if (str(body.api_v3_key)) {
        const apiKey = str(body.api_v3_key)
        if (apiKey.length < 32 || apiKey.length > 64) {
          throw validationError(40001, 'API v3 Key 长度须为 32–64', { api_v3_key: ['长度须为 32–64'] })
        }
        target.api_v3_key_masked = `****${apiKey.slice(-4)}`
        target.has_api_v3_key = true
      }
      if (str(body.private_key_pem).trim()) {
        target.private_key_masked = '****已更新（Vault）'
        target.has_private_key = true
      }
      if (str(body.cert_pem).trim()) {
        target.cert_masked = `sha256:****${(target.cert_serial ?? '0000').slice(-4)}`
        target.has_cert = true
      }
      if (str(body.alipay_public_key_pem).trim()) {
        target.alipay_public_key_masked = '****已更新（Vault）'
        target.has_alipay_public_key = true
      }
      target.secret_ref = `vault://mock/payment_config/${target.config_id}`
      target.updated_at = now()
      return { ...target } as T
    }
  }

  // ===== 1B: 每日对账差异 =====
  if (method === 'GET' && path === '/reconcile-diffs') {
    const providers = ['wechat', 'alipay']
    const diffTypes = ['missing_local', 'missing_provider', 'amount_mismatch', 'status_mismatch']
    const statuses = ['pending', 'resolved', 'ignored']
    if (query.provider && !providers.includes(str(query.provider))) {
      throw validationError(40002, 'provider 枚举值非法', { provider: ['provider 枚举值非法'] })
    }
    if (query.diff_type && !diffTypes.includes(str(query.diff_type))) {
      throw validationError(40002, 'diff_type 枚举值非法', { diff_type: ['diff_type 枚举值非法'] })
    }
    if (query.status && !statuses.includes(str(query.status))) {
      throw validationError(40002, 'status 枚举值非法', { status: ['status 枚举值非法'] })
    }
    let list = [...mockReconcileDiffs]
    if (query.provider) list = list.filter((item) => item.provider === query.provider)
    if (query.biz_date) list = list.filter((item) => item.biz_date === str(query.biz_date))
    if (query.diff_type) list = list.filter((item) => item.diff_type === query.diff_type)
    if (query.status) list = list.filter((item) => item.status === query.status)
    const orderNo = str(query.order_no).trim()
    if (orderNo) list = list.filter((item) => item.order_no === orderNo)
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || undefined,
      ['diff_id', 'biz_date', 'created_at', 'updated_at'],
    ) as unknown as ReconcileDiff[]
    return paginate(sorted, query) as T
  }
  const reconcileResolveMatch = path.match(/^\/reconcile-diffs\/(\d+)\/resolve$/)
  if (method === 'POST' && reconcileResolveMatch) {
    const target = mockReconcileDiffs.find((item) => item.diff_id === Number(reconcileResolveMatch[1]))
    if (!target) throw new ApiError(40401, '对账差异不存在', 'req_mock', 404)
    if (target.status !== 'pending') throw new ApiError(40902, '仅待处理差异可标记', 'req_mock', 409)
    const action = str(body.action)
    if (action !== 'resolved' && action !== 'ignored') {
      throw validationError(40002, 'action 枚举值非法', { action: ['action 须为 resolved/ignored'] })
    }
    const note = str(body.note).trim()
    if (!note || note.length > 255) {
      throw validationError(40001, 'note 必填（1–255 字）', { note: ['note 必填（1–255 字）'] })
    }
    if ('confirm' in body && body.confirm !== true) {
      throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
    }
    target.status = action
    target.resolution_note = note
    target.resolved_by = admin.admin_id
    target.resolved_at = now()
    target.updated_at = now()
    return { ...target } as T
  }
  const reconcileDetailMatch = path.match(/^\/reconcile-diffs\/(\d+)$/)
  if (method === 'GET' && reconcileDetailMatch) {
    const target = mockReconcileDiffs.find((item) => item.diff_id === Number(reconcileDetailMatch[1]))
    if (!target) throw new ApiError(40401, '对账差异不存在', 'req_mock', 404)
    return { ...target } as T
  }

  // ===== Uploads =====
  if (method === 'POST' && path === '/uploads/signature') {
    const filename = str(body.filename).trim()
    if (!filename || !str(body.content_type) || num(body.size_bytes) === undefined) {
      throw new ApiError(40001, '缺少必填字段', 'req_mock', 422)
    }
    const provider = body.provider === 'cos' ? 'cos' : 'local'
    const key = `mock/${provider}/${Date.now()}-${filename.replace(/[^\w.-]/g, '_')}`
    const signature: UploadSignatureData = {
      provider,
      upload_url:
        provider === 'local'
          ? `/adminapi/uploads/local?storage_key=${encodeURIComponent(key)}`
          : `https://cos-mock.example.com/${key}?sign=mock`,
      method: 'PUT',
      headers: { 'Content-Type': str(body.content_type) },
      storage_key: key,
      expire_at: new Date(Date.now() + 15 * 60 * 1000).toISOString(),
    }
    return signature as T
  }
  if (method === 'POST' && path === '/uploads/callback') {
    const key = str(body.storage_key)
    if (!key || num(body.size_bytes) === undefined || !/^[a-fA-F0-9]{64}$/.test(str(body.checksum_sha256))) {
      throw new ApiError(40001, '上传回调参数非法', 'req_mock', 422)
    }
    const data: UploadCallbackData = {
      storage_key: key,
      size_bytes: num(body.size_bytes) ?? 0,
      checksum_sha256: str(body.checksum_sha256),
      status: 'ready',
      dedup_hit: false,
      asset_id: null,
    }
    return data as T
  }

  // ===== 阶段 2：报表 =====
  if (method === 'GET' && path === '/reports/overview') {
    const { dateFrom, dateTo } = resolveReportRange(query.date_from, query.date_to, 0)
    return buildMockReportOverview(dateFrom, dateTo) as T
  }
  if (method === 'GET' && path === '/reports/trends') {
    const metrics = parseTrendMetrics(query.metrics)
    const rawGranularity = str(query.granularity).trim() || 'day'
    if (!REPORT_GRANULARITIES.includes(rawGranularity as ReportGranularity)) {
      throw validationError(40002, 'granularity 枚举值非法', {
        granularity: ['granularity 须为 day/week/month'],
      })
    }
    const { dateFrom, dateTo } = resolveReportRange(query.date_from, query.date_to, 30)
    return buildMockReportTrends(
      metrics,
      rawGranularity as ReportGranularity,
      dateFrom,
      dateTo,
    ) as T
  }

  // ===== 阶段 2：资源导入 =====
  if (method === 'POST' && path === '/imports') {
    return mockImportCreate(body as unknown as ImportJobCreateRequest) as unknown as T
  }
  if (method === 'GET' && path === '/imports') {
    let list = importJobs.filter((job) => job.job_type === 'resource_import')
    if (query.status) list = list.filter((job) => job.status === query.status)
    if (query.format) list = list.filter((job) => job.format === query.format)
    const createdFrom = str(query.created_from)
    const createdTo = str(query.created_to)
    if (createdFrom) list = list.filter((job) => job.created_at >= createdFrom)
    if (createdTo) list = list.filter((job) => job.created_at <= createdTo)
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || 'job_id:desc',
      ['job_id', 'created_at', 'updated_at'],
    ) as unknown as Job[]
    return paginate(sorted, query) as T
  }
  if (method === 'GET' && path === '/imports/backlog') {
    const pendingJobs = importJobs.filter((j) => j.job_type === 'resource_import' && j.status === 'pending').length
    const runningJobs = importJobs.filter((j) => j.job_type === 'resource_import' && j.status === 'running').length
    const queuedItems = importJobItems.filter(
      (item) => importJobs.find((j) => j.job_id === item.job_id)?.job_type === 'resource_import',
    ).filter((item) => item.status === 'pending' || item.status === 'running').length
    const threshold = 500
    const exceeded = pendingJobs + runningJobs + queuedItems > threshold
    return {
      sampled_at: now(),
      backlog_threshold: threshold,
      backlog_exceeded: exceeded,
      alert_active: exceeded,
      pending_jobs: pendingJobs,
      running_jobs: runningJobs,
      queued_items: queuedItems,
      failed_jobs_24h: importJobs.filter(
        (j) => j.job_type === 'resource_import' && (j.status === 'failed' || j.status === 'partial_failed'),
      ).length,
      oldest_pending_at: pendingJobs > 0 ? now() : null,
      oldest_pending_age_seconds: pendingJobs > 0 ? 0 : null,
      by_type: [
        { job_type: 'resource_import', pending_jobs: pendingJobs, running_jobs: runningJobs, queued_items: queuedItems },
      ],
      threshold_setting_key: 'import_backlog_threshold',
    } as unknown as T
  }
  const importJobMatch = path.match(/^\/imports\/(\d+)$/)
  if (importJobMatch && method === 'GET') {
    const jobId = Number(importJobMatch[1])
    const job = importJobs.find((item) => item.job_id === jobId && item.job_type === 'resource_import')
    if (!job) throw new ApiError(40401, '导入任务不存在或类型不符', 'req_mock', 404)
    return buildImportDetail(job) as unknown as T
  }
  const importItemsMatch = path.match(/^\/imports\/(\d+)\/items$/)
  if (importItemsMatch && method === 'GET') {
    const jobId = Number(importItemsMatch[1])
    const job = importJobs.find((item) => item.job_id === jobId && item.job_type === 'resource_import')
    if (!job) throw new ApiError(40401, '导入任务不存在或类型不符', 'req_mock', 404)
    let list = importJobItems.filter((item) => item.job_id === jobId)
    if (query.status) list = list.filter((item) => item.status === query.status)
    const keyword = str(query.keyword).trim().toLowerCase()
    if (keyword) {
      list = list.filter((item) =>
        (item.target_key ?? '').toLowerCase().includes(keyword) ||
        (item.before?.title as string | undefined)?.toLowerCase().includes(keyword) ||
        (item.error_message ?? '').toLowerCase().includes(keyword),
      )
    }
    const sorted = sortList(
      list as unknown as Record<string, unknown>[],
      str(query.sort) || 'item_id:asc',
      ['item_id', 'created_at', 'updated_at'],
    ) as unknown as JobItem[]
    return paginate(sorted, query) as T
  }
  const retryImportMatch = path.match(/^\/imports\/(\d+)\/retry-failed$/)
  if (retryImportMatch && method === 'POST') {
    const jobId = Number(retryImportMatch[1])
    const job = importJobs.find((item) => item.job_id === jobId && item.job_type === 'resource_import')
    if (!job) throw new ApiError(40401, '导入任务不存在或类型不符', 'req_mock', 404)
    if (!bool(body.confirm)) {
      throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
    }
    if (job.status !== 'failed' && job.status !== 'partial_failed') {
      throw new ApiError(40902, '仅失败/部分失败任务可重试', 'req_mock', 409)
    }
    const failedItems = importJobItems.filter((item) => item.job_id === jobId && item.status === 'failed')
    if (!failedItems.length) throw new ApiError(40902, '无失败项可重试', 'req_mock', 409)
    const specifiedIds = arr(body.item_ids).map((x) => Number(x)).filter(Number.isFinite)
    const targets = specifiedIds.length
      ? failedItems.filter((item) => specifiedIds.includes(item.item_id))
      : failedItems
    if (!targets.length) throw new ApiError(40902, '未指定失败项或指定项均已成功', 'req_mock', 409)
    if (targets.some((item) => item.retry_count >= 3)) {
      throw new ApiError(40902, '重试已达上限 3 次', 'req_mock', 409)
    }
    for (const item of targets) {
      item.retry_count += 1
      item.updated_at = now()
      // 模拟第二次重试大部分成功，最后一条仍失败（retry_count 达到 3）
      if (item.retry_count >= 3 && item.item_id % 7 === 0) {
        item.status = 'failed'
        item.error_code = 42210
        item.error_message = '重试后校验仍未通过（字段非法）'
      } else {
        // 尝试落 draft 资源
        const existingResource = item.resource_id
        if (existingResource) {
          item.status = 'success'
          item.error_code = null
          item.error_message = null
        } else {
          const created = mockCreateDraftFromItem(item)
          item.resource_id = created.resource_id
          item.status = 'success'
          item.error_code = null
          item.error_message = null
          item.after = { ...(item.after ?? {}), resource_id: created.resource_id, status: 'success', dry_run: item.after?.dry_run ?? false }
        }
      }
    }
    syncImportSummary(job)
    return buildImportDetail(job) as unknown as T
  }
  const cancelImportMatch = path.match(/^\/imports\/(\d+)\/cancel$/)
  if (cancelImportMatch && method === 'POST') {
    const jobId = Number(cancelImportMatch[1])
    const job = importJobs.find((item) => item.job_id === jobId && item.job_type === 'resource_import')
    if (!job) throw new ApiError(40401, '导入任务不存在或类型不符', 'req_mock', 404)
    if (!bool(body.confirm)) {
      throw validationError(40001, 'confirm 必须为 true', { confirm: ['confirm 必须为 true'] })
    }
    if (
      job.status === 'success' ||
      job.status === 'failed' ||
      job.status === 'partial_failed' ||
      job.status === 'cancelled'
    ) {
      throw new ApiError(40902, '终态任务不可再次取消', 'req_mock', 409)
    }
    job.status = 'cancelled'
    job.updated_at = now()
    const pendingOrRunning = importJobItems.filter(
      (item) => item.job_id === jobId && (item.status === 'pending' || item.status === 'running'),
    )
    for (const item of pendingOrRunning) {
      item.status = 'skipped'
      item.error_code = 40902
      item.error_message = '任务已取消，子项跳过'
      item.updated_at = now()
    }
    syncImportSummary(job)
    return { ...job } as unknown as T
  }

  throw new ApiError(40401, `Mock 未覆盖接口：${method} ${path}`, 'req_mock', 404)
}

/** ===== 导入 Mock 辅助（同步模拟 worker，避免真实后端依赖） ===== */

function syncImportSummary(job: Job): void {
  const items = importJobItems.filter((item) => item.job_id === job.job_id)
  job.total_count = items.length
  job.success_count = items.filter((i) => i.status === 'success').length
  job.failed_count = items.filter((i) => i.status === 'failed').length
  job.skipped_count = items.filter((i) => i.status === 'skipped').length
  job.status = job.failed_count === 0
    ? 'success'
    : job.success_count === 0
      ? job.skipped_count === items.length ? 'cancelled' : 'failed'
      : 'partial_failed'
  job.updated_at = now()
}

function buildImportDetail(job: Job) {
  const items = importJobItems.filter((i) => i.job_id === job.job_id)
  const agg = new Map<number, { message: string; count: number }>()
  for (const item of items) {
    if (item.status !== 'failed') continue
    const code = item.error_code ?? 0
    const existing = agg.get(code)
    if (existing) existing.count += 1
    else agg.set(code, { message: item.error_message ?? '校验失败', count: 1 })
  }
  const error_summary = Array.from(agg.entries()).map(([code, v]) => ({
    error_code: code === 0 ? null : code,
    message: v.message,
    count: v.count,
  }))
  return { job: { ...job }, error_summary }
}

function mockCreateDraftFromItem(item: JobItem): Resource {
  const before = (item.before ?? {}) as Record<string, unknown>
  const title = String(before.title ?? `mock-import-${item.item_id}`).slice(0, 120)
  const resource: Resource = {
    resource_id: ++resourceSeq,
    type: (before.type as ResourceType) ?? 'document',
    title,
    subtitle: str(before.subtitle) || null,
    summary: str(before.summary) || null,
    format: str(before.format) || null,
    size_bytes: 0,
    storage_kind: 'hosted',
    storage_key: str(before.storage_key) || `mock/import/${item.item_id}.bin`,
    storage_provider: 'local',
    is_paid: bool(before.is_paid),
    price_cents: num(before.price_cents) ?? 0,
    access_mode: (before.access_mode as Resource['access_mode']) ?? 'free',
    status: 'draft',
    category_ids: arr(before.category_ids).map((x) => Number(x)).filter(Number.isFinite) as number[],
    tag_ids: arr(before.tag_ids).map((x) => Number(x)).filter(Number.isFinite) as number[],
    version: 1,
    source_type: str(before.source_type) || null,
    license_type: (before.license_type as Resource['license_type']) ?? null,
    license_status: (before.license_status as Resource['license_status']) ?? null,
    extra: (before.extra as Record<string, unknown> | undefined) ?? null,
    created_at: now(),
    updated_at: now(),
  }
  resources.unshift(resource)
  return resource
}

function mockImportCreate(req: ImportJobCreateRequest): { job: Job; error_summary: unknown[] } {
  const errors: Record<string, string[]> = {}
  if (!req.format || !['csv', 'zip', 'batch'].includes(req.format)) {
    errors.format = ['format 必须为 csv / zip / batch']
  } else {
    if ((req.format === 'csv' || req.format === 'zip') && (!req.upload_id || req.upload_id < 1)) {
      errors.upload_id = [`format=${req.format} 时 upload_id 必填且为正整数`]
    }
    if (req.format === 'batch') {
      if (!Array.isArray(req.items) || req.items.length < 1) {
        errors.items = ['format=batch 时 items 必填，1..200 条']
      } else if (req.items.length > 200) {
        errors.items = ['items 最多 200 条']
      }
    }
    if (req.format === 'zip' && typeof req.manifest_path === 'string') {
      if (/^\/|^\.\.|\.\./.test(req.manifest_path) || req.manifest_path.length > 255) {
        errors.manifest_path = ['manifest_path 非法（禁止路径穿越，≤255 字符）']
      }
    }
    if (typeof req.dedupe_policy === 'string' && !['skip', 'update', 'create'].includes(req.dedupe_policy)) {
      errors.dedupe_policy = ['dedupe_policy 枚举非法']
    }
    if (typeof req.reason === 'string' && req.reason.length > 255) {
      errors.reason = ['reason 不超过 255 字']
    }
  }
  if (Object.keys(errors).length) {
    throw new ApiError(42210, '导入参数校验失败', 'req_mock', 422, { fields: errors })
  }

  const format = req.format as ImportFormat
  const job: Job = {
    job_id: ++importJobSeq,
    job_type: 'resource_import',
    format,
    status: 'pending',
    total_count: 0,
    success_count: 0,
    failed_count: 0,
    skipped_count: 0,
    params: {
      upload_id: req.upload_id ?? null,
      items_count: req.items?.length ?? 0,
      manifest_path: req.manifest_path ?? 'manifest.csv',
      dry_run: req.dry_run === true,
      dedupe_policy: (req.dedupe_policy ?? 'skip') as ImportDedupePolicy,
      reason: req.reason ?? '',
    },
    source: {
      filename: format === 'batch' ? `batch-${req.items?.length ?? 0}-items.json` : `upload-${req.upload_id ?? ''}`,
      upload_id: req.upload_id ?? null,
      dry_run: req.dry_run === true,
      dedupe_policy: req.dedupe_policy ?? 'skip',
      manifest_path: req.manifest_path ?? null,
    },
    created_by: admin.admin_id,
    created_by_name: admin.display_name,
    created_at: now(),
    updated_at: now(),
  }
  importJobs.unshift(job)

  // ===== 同步执行 worker（mock 简化：直接从 pending 跑到终态） =====
  const items: JobItem[] = []
  if (format === 'batch') {
    const rawItems = req.items ?? []
    for (let i = 0; i < rawItems.length; i++) {
      const raw = rawItems[i] as Record<string, unknown>
      const itemId = ++importItemSeq
      // 模拟部分字段校验失败：没有 title 时失败
      const title = str(raw.title).trim()
      let status: JobItemStatus = 'success'
      let errorCode: number | null = null
      let errorMsg: string | null = null
      let createdResourceId: number | null = null
      let after: Record<string, unknown> = { dry_run: job.params?.dry_run === true }
      const before = { ...raw }
      if (!title) {
        status = 'failed'
        errorCode = 42210
        errorMsg = '字段校验失败：title 必填'
      } else if (job.params?.dry_run !== true) {
        const resource: Resource = {
          resource_id: ++resourceSeq,
          type: (raw.type as ResourceType) ?? 'document',
          title,
          subtitle: str(raw.subtitle) || null,
          summary: str(raw.summary) || null,
          format: str(raw.format) || null,
          size_bytes: num(raw.size_bytes) ?? 0,
          storage_kind: 'hosted',
          storage_key: `mock/import/batch-${itemId}.bin`,
          storage_provider: 'local',
          is_paid: bool(raw.is_paid),
          price_cents: num(raw.price_cents) ?? 0,
          access_mode: (raw.access_mode as Resource['access_mode']) ?? 'free',
          status: 'draft',
          category_ids: arr(raw.category_ids).map((x) => Number(x)).filter(Number.isFinite) as number[],
          tag_ids: arr(raw.tag_ids).map((x) => Number(x)).filter(Number.isFinite) as number[],
          version: 1,
          source_type: str(raw.source_type) || '批量导入',
          license_type: (raw.license_type as Resource['license_type']) ?? null,
          license_status: (raw.license_status as Resource['license_status']) ?? null,
          extra: null,
          created_at: now(),
          updated_at: now(),
        }
        resources.unshift(resource)
        createdResourceId = resource.resource_id
        after = { ...after, resource_id: createdResourceId, status: 'success' }
      } else {
        after = { ...after, status: 'dry_run_success' }
      }
      const item: JobItem = {
        item_id: itemId,
        job_id: job.job_id,
        target_type: 'resource',
        target_key: `resource:${itemId}`,
        row_no: i + 1,
        resource_id: createdResourceId,
        status,
        retry_count: 0,
        error_code: errorCode,
        error_message: errorMsg,
        before,
        after,
        created_at: now(),
        updated_at: now(),
      }
      items.push(item)
    }
  } else {
    // CSV/ZIP：模拟 upload_record 生成固定 15 条，其中 3 条失败（20%）
    const total = 15
    for (let i = 0; i < total; i++) {
      const itemId = ++importItemSeq
      let status: JobItemStatus = 'success'
      let errorCode: number | null = null
      let errorMsg: string | null = null
      let createdResourceId: number | null = null
      const before: Record<string, unknown> = format === 'zip'
        ? { zip_path: `docs/item-${i + 1}.md`, title: `ZIP 条目 ${i + 1} (Mock)` }
        : { csv_row: i + 1, title: `CSV 条目 ${i + 1} (Mock)` }
      const key = format === 'zip' ? `zip:${before.zip_path}` : `row:${i + 1}`
      // 固定让第 4 条、第 9 条、第 13 条失败
      if (i === 3) {
        status = 'failed'
        errorCode = 42210
        errorMsg = '字段校验失败：type 枚举非法'
      } else if (i === 8) {
        status = 'failed'
        errorCode = 42210
        errorMsg = '字段校验失败：storage_key 缺失'
      } else if (i === 12) {
        status = 'failed'
        errorCode = 40001
        errorMsg = '必填字段 title 为空'
      } else if (job.params?.dry_run !== true) {
        const resource: Resource = {
          resource_id: ++resourceSeq,
          type: 'document',
          title: before.title as string,
          subtitle: null,
          summary: null,
          format: format === 'csv' ? 'csv' : 'zip',
          size_bytes: format === 'csv' ? 2048 : 102400,
          storage_kind: 'hosted',
          storage_key: format === 'csv' ? `mock/import/csv-${itemId}.csv` : `mock/import/zip-${itemId}.md`,
          storage_provider: 'local',
          is_paid: false,
          price_cents: 0,
          access_mode: 'free',
          status: 'draft',
          category_ids: [],
          tag_ids: [],
          version: 1,
          source_type: format === 'csv' ? 'CSV 导入' : 'ZIP 导入',
          license_type: null,
          license_status: null,
          extra: null,
          created_at: now(),
          updated_at: now(),
        }
        resources.unshift(resource)
        createdResourceId = resource.resource_id
      }
      const item: JobItem = {
        item_id: itemId,
        job_id: job.job_id,
        target_type: 'resource',
        target_key: key,
        row_no: i + 1,
        resource_id: createdResourceId,
        status,
        retry_count: 0,
        error_code: errorCode,
        error_message: errorMsg,
        before,
        after: createdResourceId
          ? { resource_id: createdResourceId, status: 'success', dry_run: job.params?.dry_run === true }
          : { dry_run: job.params?.dry_run === true },
        created_at: now(),
        updated_at: now(),
      }
      items.push(item)
    }
  }
  importJobItems.push(...items)
  syncImportSummary(job)

  // 构造 error_summary（与 buildImportDetail 相同逻辑）
  const agg = new Map<number, { message: string; count: number }>()
  for (const item of items) {
    if (item.status !== 'failed') continue
    const code = item.error_code ?? 0
    const existing = agg.get(code)
    if (existing) existing.count += 1
    else agg.set(code, { message: item.error_message ?? '校验失败', count: 1 })
  }
  const error_summary = Array.from(agg.entries()).map(([code, v]) => ({
    error_code: code === 0 ? null : code,
    message: v.message,
    count: v.count,
  }))
  return { job: { ...job }, error_summary }
}

/** Mock 模式下的本地直传（VITE_USE_MOCK=true 时替代真实 fetch PUT） */
export async function mockLocalUpload(uploadUrl: string, file: File): Promise<UploadLocalData> {
  await new Promise((resolve) => setTimeout(resolve, 120))
  const parsed = new URL(uploadUrl, 'http://mock.local')
  const key = parsed.searchParams.get('storage_key') ?? ''
  if (!key) throw new ApiError(40002, 'storage_key 非法', 'req_mock', 422)
  const buffer = await file.arrayBuffer()
  const digest = await crypto.subtle.digest('SHA-256', buffer)
  const checksum = Array.from(new Uint8Array(digest))
    .map((byte) => byte.toString(16).padStart(2, '0'))
    .join('')
  return {
    storage_key: key,
    size_bytes: file.size,
    checksum_sha256: checksum,
    status: 'ready',
  }
}
