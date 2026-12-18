<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { Refresh, Search } from '@element-plus/icons-vue'
import {
  getAttributionOrders,
  getAttributionSources,
  getAttributionSummary,
} from '@/api/reports'
import UiEmpty from '@/components/UiEmpty.vue'
import { useUserStore } from '@/stores'
import type {
  AttributionChannel,
  AttributionChannelSummary,
  AttributionOrder,
  AttributionSourceRow,
  AttributionSourceType,
  AttributionStatus,
  AttributionSummary,
  OrderStatus,
  ReportGranularity,
} from '@/types'
import {
  ATTRIBUTION_CHANNEL_OPTIONS,
  ATTRIBUTION_SOURCE_TYPE_OPTIONS,
  ATTRIBUTION_STATUS_OPTIONS,
  ATTRIBUTION_STATUS_TAG,
  ORDER_BIZ_TYPE_OPTIONS,
  ORDER_STATUS_OPTIONS,
  ORDER_STATUS_TAG,
  REPORT_GRANULARITY_OPTIONS,
  centsToYuanText,
  optionLabel,
} from '@/constants/enums'
import { apiErrorText } from '@/utils/errors'
import { formatDateTime } from '@/utils/format'

const userStore = useUserStore()
const canView = computed(() => userStore.hasPermission('report.view'))

function shanghaiToday(): string {
  return new Date(Date.now() + 8 * 3600 * 1000).toISOString().slice(0, 10)
}

function shiftIsoDate(value: string, days: number): string {
  const time = Date.parse(`${value}T00:00:00Z`) + days * 86400000
  return new Date(time).toISOString().slice(0, 10)
}

function defaultRange(): [string, string] {
  const to = shanghaiToday()
  return [shiftIsoDate(to, -29), to]
}

/* ===================== 展示格式化（缺失统一显示 —） ===================== */

function countText(value: number | null | undefined): string {
  if (value === null || value === undefined) return '—'
  const num = Number(value)
  if (!Number.isFinite(num)) return '—'
  return String(num)
}

function moneyText(cents: number | null | undefined): string {
  if (cents === null || cents === undefined) return '—'
  const num = Number(cents)
  if (!Number.isFinite(num)) return '—'
  return `¥${centsToYuanText(num)}`
}

function textOrDash(value: string | null | undefined): string {
  if (value === null || value === undefined) return '—'
  const text = String(value)
  return text.trim() === '' ? '—' : text
}

function channelLabel(value: string | null | undefined): string {
  if (!value) return '—'
  return optionLabel(ATTRIBUTION_CHANNEL_OPTIONS, value as AttributionChannel)
}

function sourceTypeLabel(value: string | null | undefined): string {
  if (!value) return '—'
  return optionLabel(ATTRIBUTION_SOURCE_TYPE_OPTIONS, value as AttributionSourceType)
}

function orderStatusLabel(value: string | null | undefined): string {
  if (!value) return '—'
  return optionLabel(ORDER_STATUS_OPTIONS, value as OrderStatus)
}

function orderStatusTag(value: string | null | undefined): 'info' | 'warning' | 'success' | 'danger' | 'primary' {
  if (!value) return 'info'
  return ORDER_STATUS_TAG[value as OrderStatus] ?? 'info'
}

function attributionStatusLabel(value: string | null | undefined): string {
  if (!value) return '—'
  return optionLabel(ATTRIBUTION_STATUS_OPTIONS, value as AttributionStatus)
}

function attributionStatusTag(value: string | null | undefined): 'info' | 'warning' | 'success' | 'danger' | 'primary' {
  if (!value) return 'info'
  return ATTRIBUTION_STATUS_TAG[value as AttributionStatus] ?? 'info'
}

/* ===================== 公共筛选（时间范围 + 渠道） ===================== */

const filters = reactive({
  dateRange: defaultRange() as [string, string] | null,
  channel: '' as AttributionChannel | '',
})

const rangeError = ref('')

function validateRange(): { dateFrom: string; dateTo: string } | null {
  const range = filters.dateRange
  if (!range || range.length !== 2 || !range[0] || !range[1]) {
    rangeError.value = '请选择开始日期与结束日期'
    return null
  }
  const [dateFrom, dateTo] = range
  if (dateFrom > dateTo) {
    rangeError.value = '开始日期不能晚于结束日期'
    return null
  }
  const span =
    Math.round(
      (Date.parse(`${dateTo}T00:00:00Z`) - Date.parse(`${dateFrom}T00:00:00Z`)) / 86400000,
    ) + 1
  if (span > 366) {
    rangeError.value = '日期跨度不能超过 366 天'
    return null
  }
  rangeError.value = ''
  return { dateFrom, dateTo }
}

interface BaseQuery {
  date_from: string
  date_to: string
  channel?: AttributionChannel
}

function baseQuery(): BaseQuery | null {
  const range = validateRange()
  if (!range) return null
  return {
    date_from: range.dateFrom,
    date_to: range.dateTo,
    channel: filters.channel || undefined,
  }
}

/* ===================== 汇总指标 ===================== */

const loadingSummary = ref(false)
const summaryError = ref('')
const summary = ref<AttributionSummary | null>(null)

const summaryTotals = computed(() => summary.value?.totals ?? null)
const channelRows = computed<AttributionChannelSummary[]>(() =>
  Array.isArray(summary.value?.channels) ? summary.value.channels : [],
)

function channelRowKey(row: AttributionChannelSummary): string {
  return row.channel ?? ''
}
const channelsMissing = computed(
  () => Boolean(summary.value) && !Array.isArray(summary.value?.channels),
)

async function loadSummary(): Promise<void> {
  const base = baseQuery()
  if (!base) return
  loadingSummary.value = true
  summaryError.value = ''
  try {
    summary.value = await getAttributionSummary(base)
  } catch (error) {
    summary.value = null
    summaryError.value = apiErrorText(error, '归因汇总加载失败')
  } finally {
    loadingSummary.value = false
  }
}

/* ===================== 来源分组（分页 + 排序白名单） ===================== */

const SOURCE_SORT_FIELDS = ['period', 'visits', 'registrations', 'orders', 'paid_orders', 'amount_cents']

const sourceFilters = reactive({
  granularity: 'day' as ReportGranularity,
  sort: 'period:desc',
  page: 1,
  pageSize: 20,
})

const loadingSources = ref(false)
const sourceError = ref('')
const sourceRows = ref<AttributionSourceRow[]>([])
const sourceTotal = ref(0)
const sourceListMissing = ref(false)

const sourceEmptyText = computed(() =>
  sourceListMissing.value
    ? '接口未返回来源分组列表数据'
    : '所选时间范围与渠道下没有来源分组数据',
)

function sourceRowKey(row: AttributionSourceRow): string {
  return [
    row.period,
    row.channel,
    row.source_type,
    row.source,
    row.utm_source,
    row.utm_medium,
    row.utm_campaign,
  ].join('|')
}

async function loadSources(): Promise<void> {
  const base = baseQuery()
  if (!base) return
  loadingSources.value = true
  sourceError.value = ''
  try {
    const data = await getAttributionSources({
      ...base,
      granularity: sourceFilters.granularity,
      sort: sourceFilters.sort,
      page: sourceFilters.page,
      page_size: sourceFilters.pageSize,
    })
    if (!data || !Array.isArray(data.list)) {
      sourceListMissing.value = true
      sourceRows.value = []
      sourceTotal.value = 0
    } else {
      sourceListMissing.value = false
      sourceRows.value = data.list
      sourceTotal.value = typeof data.total === 'number' ? data.total : 0
    }
  } catch (error) {
    sourceListMissing.value = false
    sourceRows.value = []
    sourceTotal.value = 0
    sourceError.value = apiErrorText(error, '来源分组加载失败')
  } finally {
    loadingSources.value = false
  }
}

function handleSourceSortChange(payload: { prop?: string | null; order?: string | null }): void {
  const { prop, order } = payload
  if (prop && order && SOURCE_SORT_FIELDS.includes(prop)) {
    sourceFilters.sort = `${prop}:${order === 'ascending' ? 'asc' : 'desc'}`
  } else {
    sourceFilters.sort = 'period:desc'
  }
  sourceFilters.page = 1
  void loadSources()
}

function handleSourcePageChange(page: number): void {
  sourceFilters.page = page
  void loadSources()
}

function handleSourceSizeChange(size: number): void {
  sourceFilters.pageSize = size
  sourceFilters.page = 1
  void loadSources()
}

function handleGranularityChange(): void {
  sourceFilters.page = 1
  void loadSources()
}

/* ===================== 订单下钻（默认仅已归因） ===================== */

const ORDER_SORT_FIELDS = ['order_created_at', 'order_id', 'amount_cents']

const orderFilters = reactive({
  attributionStatus: 'attributed' as AttributionStatus,
  sort: 'order_created_at:desc',
  page: 1,
  pageSize: 20,
})

const loadingOrders = ref(false)
const orderError = ref('')
const orderRows = ref<AttributionOrder[]>([])
const orderTotal = ref(0)
const orderListMissing = ref(false)

const orderEmptyText = computed(() => {
  if (orderListMissing.value) return '接口未返回订单下钻列表数据'
  return orderFilters.attributionStatus === 'unattributed'
    ? '当前筛选条件下暂无未归因订单'
    : '当前筛选条件下暂无已归因订单'
})

async function loadOrders(): Promise<void> {
  const base = baseQuery()
  if (!base) return
  loadingOrders.value = true
  orderError.value = ''
  try {
    const data = await getAttributionOrders({
      ...base,
      attribution_status: orderFilters.attributionStatus,
      sort: orderFilters.sort,
      page: orderFilters.page,
      page_size: orderFilters.pageSize,
    })
    if (!data || !Array.isArray(data.list)) {
      orderListMissing.value = true
      orderRows.value = []
      orderTotal.value = 0
    } else {
      orderListMissing.value = false
      orderRows.value = data.list
      orderTotal.value = typeof data.total === 'number' ? data.total : 0
    }
  } catch (error) {
    orderListMissing.value = false
    orderRows.value = []
    orderTotal.value = 0
    orderError.value = apiErrorText(error, '订单下钻加载失败')
  } finally {
    loadingOrders.value = false
  }
}

function handleOrderStatusChange(): void {
  orderFilters.page = 1
  void loadOrders()
}

function handleOrderSortChange(payload: { prop?: string | null; order?: string | null }): void {
  const { prop, order } = payload
  if (prop && order && ORDER_SORT_FIELDS.includes(prop)) {
    orderFilters.sort = `${prop}:${order === 'ascending' ? 'asc' : 'desc'}`
  } else {
    orderFilters.sort = 'order_created_at:desc'
  }
  orderFilters.page = 1
  void loadOrders()
}

function handleOrderPageChange(page: number): void {
  orderFilters.page = page
  void loadOrders()
}

function handleOrderSizeChange(size: number): void {
  orderFilters.pageSize = size
  orderFilters.page = 1
  void loadOrders()
}

/* ===================== 查询 / 重置 / 刷新 ===================== */

const loadingAll = computed(
  () => loadingSummary.value || loadingSources.value || loadingOrders.value,
)

function applyFilters(): void {
  const range = validateRange()
  if (!range) return
  sourceFilters.page = 1
  orderFilters.page = 1
  void loadSummary()
  void loadSources()
  void loadOrders()
}

function resetFilters(): void {
  filters.dateRange = defaultRange()
  filters.channel = ''
  rangeError.value = ''
  sourceFilters.granularity = 'day'
  sourceFilters.sort = 'period:desc'
  sourceFilters.page = 1
  orderFilters.attributionStatus = 'attributed'
  orderFilters.sort = 'order_created_at:desc'
  orderFilters.page = 1
  applyFilters()
}

onMounted(() => {
  if (canView.value) applyFilters()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>流量归因</h1>
        <p class="sub">
          渠道 × 来源 × 时间归因报表（Asia/Shanghai 自然日，金额整数分展示为元）；单触点模型：首访归注册、末访归下单，需权限码 report.view
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loadingAll" @click="applyFilters">刷新</el-button>
      </div>
    </header>

    <div v-if="!canView" class="card">
      <UiEmpty description="当前账号无报表查看权限（report.view），无法查看流量归因报表" />
    </div>

    <template v-else>
      <!-- 公共筛选 -->
      <div class="card">
        <div class="toolbar">
          <span class="filter-label">时间范围</span>
          <el-date-picker
            v-model="filters.dateRange"
            class="date-range"
            type="daterange"
            range-separator="至"
            start-placeholder="开始日期"
            end-placeholder="结束日期"
            value-format="YYYY-MM-DD"
            :clearable="false"
            @change="applyFilters"
          />
          <span class="filter-label">渠道</span>
          <el-select
            v-model="filters.channel"
            class="channel-select"
            placeholder="全部渠道"
            clearable
            @change="applyFilters"
          >
            <el-option
              v-for="item in ATTRIBUTION_CHANNEL_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </el-select>
          <span class="spacer" />
          <el-button type="primary" :icon="Search" :loading="loadingAll" @click="applyFilters">
            查询
          </el-button>
          <el-button @click="resetFilters">重置</el-button>
        </div>
        <div v-if="rangeError" class="toolbar-hint">
          <el-alert :title="rangeError" type="warning" show-icon :closable="false" />
        </div>
        <div class="toolbar-legend">
          日期默认最近 30 天、最大跨度 366 天；渠道与来源指标不含未归因订单，未归因订单在下方汇总中单独列示。
        </div>
      </div>

      <!-- 汇总指标 -->
      <div class="card">
        <div class="card-head">
          <h2>汇总指标</h2>
          <span class="hint">
            <template v-if="summary">
              {{ summary.date_from }} ~ {{ summary.date_to }} · 时区 {{ summary.timezone }} · 生成于
              {{ formatDateTime(summary.generated_at) }}
            </template>
            <template v-else>尚未加载汇总数据</template>
          </span>
        </div>

        <div v-loading="loadingSummary" class="card-body summary-body">
          <div v-if="summaryError" class="error-box">
            <el-alert :title="summaryError" type="error" show-icon :closable="false" />
            <el-button size="small" :icon="Refresh" @click="loadSummary">重试</el-button>
          </div>
          <el-skeleton v-else-if="loadingSummary && !summary" :rows="3" animated />
          <UiEmpty v-else-if="!summary" description="暂无归因汇总数据（请调整时间范围/渠道或检查接口返回）" />
          <template v-else>
            <el-alert
              v-if="!summaryTotals"
              type="warning"
              show-icon
              :closable="false"
              title="汇总响应缺少 totals 指标数据，无法展示汇总指标"
            />

            <div v-if="summaryTotals" class="kpi-grid">
              <div class="kpi-card">
                <span class="kpi-label">去重访问</span>
                <span class="kpi-value mono">{{ countText(summaryTotals.visits) }}</span>
                <span class="kpi-foot">按 visit_id 去重，按 first_seen_at 归属日期</span>
              </div>
              <div class="kpi-card">
                <span class="kpi-label">注册</span>
                <span class="kpi-value mono">{{ countText(summaryTotals.registrations) }}</span>
                <span class="kpi-foot">首访归因，按 user_id 去重</span>
              </div>
              <div class="kpi-card">
                <span class="kpi-label">下单</span>
                <span class="kpi-value mono">{{ countText(summaryTotals.orders) }}</span>
                <span class="kpi-foot">已归因订单，按 order_created_at 统计</span>
              </div>
              <div class="kpi-card">
                <span class="kpi-label">已支付订单</span>
                <span class="kpi-value mono">{{ countText(summaryTotals.paid_orders) }}</span>
                <span class="kpi-foot">状态 paid / fulfilled / refunding / refunded</span>
              </div>
              <div class="kpi-card kpi-primary">
                <span class="kpi-label">已支付金额</span>
                <span class="kpi-value mono">{{ moneyText(summaryTotals.amount_cents) }}</span>
                <span class="kpi-foot">已支付订单金额合计（整数分，不做退款净额扣减）</span>
              </div>
            </div>

            <!-- 未归因订单单列 -->
            <div class="unattributed-note">
              <div class="unattributed-title">
                <span>未归因订单（单列，不计入渠道/来源指标）</span>
                <span class="unattributed-values">
                  未归因订单数
                  <b class="mono">{{ countText(summaryTotals?.unattributed_orders) }}</b>
                  <span class="sep">·</span>
                  未归因已支付金额
                  <b class="mono">{{ moneyText(summaryTotals?.unattributed_amount_cents) }}</b>
                </span>
              </div>
              <p class="unattributed-desc">
                未归因指订单无有效 visit_id 且无末访触点：不计入上方汇总指标与下方来源分组；订单下钻默认只展示已归因订单，可在订单下钻中切换查看未归因订单。
              </p>
            </div>

            <!-- 按渠道拆分 -->
            <div class="section-block">
              <div class="section-head">
                <h3>按渠道拆分</h3>
                <span class="hint">最多 5 个枚举渠道；未归因订单不计入</span>
              </div>
              <el-alert
                v-if="channelsMissing"
                type="warning"
                show-icon
                :closable="false"
                title="汇总响应缺少 channels 渠道拆分数据"
              />
              <div v-else-if="channelRows.length === 0" class="empty-hint">
                所选筛选条件下暂无渠道拆分数据
              </div>
              <el-table v-else :data="channelRows" :row-key="channelRowKey" size="small">
                <el-table-column label="渠道" min-width="120">
                  <template #default="{ row }">
                    {{ channelLabel(row.channel) }}
                    <span v-if="row.channel" class="muted mono channel-code">{{ row.channel }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="去重访问" align="right" min-width="100">
                  <template #default="{ row }">
                    <span class="mono">{{ countText(row.visits) }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="注册" align="right" min-width="90">
                  <template #default="{ row }">
                    <span class="mono">{{ countText(row.registrations) }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="下单" align="right" min-width="90">
                  <template #default="{ row }">
                    <span class="mono">{{ countText(row.orders) }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="已支付订单" align="right" min-width="110">
                  <template #default="{ row }">
                    <span class="mono">{{ countText(row.paid_orders) }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="已支付金额" align="right" min-width="130">
                  <template #default="{ row }">
                    <span class="mono">{{ moneyText(row.amount_cents) }}</span>
                  </template>
                </el-table-column>
              </el-table>
            </div>
          </template>
        </div>
      </div>

      <!-- 来源分组表 -->
      <div class="card">
        <div class="card-head">
          <h2>来源分组</h2>
          <span class="hint">按 时间周期 × 渠道 × 来源类型 × 来源 × UTM 分组；排序字段白名单见契约</span>
          <div class="right head-tools">
            <span class="filter-label">时间粒度</span>
            <el-radio-group
              v-model="sourceFilters.granularity"
              size="small"
              @change="handleGranularityChange"
            >
              <el-radio-button
                v-for="item in REPORT_GRANULARITY_OPTIONS"
                :key="item.value"
                :value="item.value"
              >
                {{ item.label }}
              </el-radio-button>
            </el-radio-group>
          </div>
        </div>

        <div v-if="sourceError" class="card-body">
          <div class="error-box">
            <el-alert :title="sourceError" type="error" show-icon :closable="false" />
            <el-button size="small" :icon="Refresh" @click="loadSources">重试</el-button>
          </div>
        </div>
        <template v-else>
          <el-table
            v-loading="loadingSources"
            :data="sourceRows"
            :row-key="sourceRowKey"
            :default-sort="{ prop: 'period', order: 'descending' }"
            @sort-change="handleSourceSortChange"
          >
            <el-table-column label="时间周期" prop="period" sortable="custom" min-width="120">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.period) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="渠道" prop="channel" min-width="130">
              <template #default="{ row }">
                {{ channelLabel(row.channel) }}
                <span v-if="row.channel" class="muted mono channel-code">{{ row.channel }}</span>
              </template>
            </el-table-column>
            <el-table-column label="来源类型" prop="source_type" min-width="125">
              <template #default="{ row }">{{ sourceTypeLabel(row.source_type) }}</template>
            </el-table-column>
            <el-table-column label="来源" prop="source" min-width="120">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.source) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="utm_source" prop="utm_source" min-width="120">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.utm_source) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="utm_medium" prop="utm_medium" min-width="110">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.utm_medium) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="utm_campaign" prop="utm_campaign" min-width="130">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.utm_campaign) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="去重访问" prop="visits" sortable="custom" align="right" min-width="110">
              <template #default="{ row }">
                <span class="mono">{{ countText(row.visits) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="注册" prop="registrations" sortable="custom" align="right" min-width="90">
              <template #default="{ row }">
                <span class="mono">{{ countText(row.registrations) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="下单" prop="orders" sortable="custom" align="right" min-width="90">
              <template #default="{ row }">
                <span class="mono">{{ countText(row.orders) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="已支付订单" prop="paid_orders" sortable="custom" align="right" min-width="115">
              <template #default="{ row }">
                <span class="mono">{{ countText(row.paid_orders) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="已支付金额" prop="amount_cents" sortable="custom" align="right" min-width="130">
              <template #default="{ row }">
                <span class="mono">{{ moneyText(row.amount_cents) }}</span>
              </template>
            </el-table-column>
            <template #empty>
              <UiEmpty :description="sourceEmptyText" />
            </template>
          </el-table>
          <div class="pager">
            <span>共 {{ sourceTotal }} 条来源分组记录</span>
            <el-pagination
              :current-page="sourceFilters.page"
              :page-size="sourceFilters.pageSize"
              :page-sizes="[10, 20, 50]"
              :total="sourceTotal"
              layout="sizes, prev, pager, next"
              background
              @current-change="handleSourcePageChange"
              @size-change="handleSourceSizeChange"
            />
          </div>
        </template>
      </div>

      <!-- 订单下钻列表 -->
      <div class="card">
        <div class="card-head">
          <h2>订单下钻</h2>
          <span class="hint">来源为下单时末访快照，金额/状态以订单为准；不返回用户身份标识、IP、UA 与原始 referrer URL</span>
          <div class="right head-tools">
            <span class="filter-label">归因状态</span>
            <el-select
              v-model="orderFilters.attributionStatus"
              class="status-select"
              size="small"
              @change="handleOrderStatusChange"
            >
              <el-option
                v-for="item in ATTRIBUTION_STATUS_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </div>
        </div>

        <div v-if="orderError" class="card-body">
          <div class="error-box">
            <el-alert :title="orderError" type="error" show-icon :closable="false" />
            <el-button size="small" :icon="Refresh" @click="loadOrders">重试</el-button>
          </div>
        </div>
        <template v-else>
          <el-table
            v-loading="loadingOrders"
            :data="orderRows"
            row-key="order_id"
            :default-sort="{ prop: 'order_created_at', order: 'descending' }"
            @sort-change="handleOrderSortChange"
          >
            <el-table-column label="订单号" prop="order_no" min-width="180">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.order_no) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="订单 ID" prop="order_id" sortable="custom" align="right" width="100">
              <template #default="{ row }">
                <span class="mono">{{ countText(row.order_id) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="用户 ID" prop="user_id" align="right" width="100">
              <template #default="{ row }">
                <span class="mono">{{ countText(row.user_id) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="业务" prop="biz_type" min-width="130">
              <template #default="{ row }">
                {{ optionLabel(ORDER_BIZ_TYPE_OPTIONS, row.biz_type) }}
                <span class="muted mono">#{{ textOrDash(row.biz_id) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="订单状态" prop="order_status" min-width="100">
              <template #default="{ row }">
                <el-tag v-if="row.order_status" :type="orderStatusTag(row.order_status)" size="small">
                  {{ orderStatusLabel(row.order_status) }}
                </el-tag>
                <span v-else class="muted">—</span>
              </template>
            </el-table-column>
            <el-table-column label="订单金额" prop="amount_cents" sortable="custom" align="right" min-width="120">
              <template #default="{ row }">
                <span class="mono">{{ moneyText(row.amount_cents) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="下单时间" prop="order_created_at" sortable="custom" min-width="165">
              <template #default="{ row }">
                <span class="mono">{{ formatDateTime(row.order_created_at) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="支付时间" prop="paid_at" min-width="165">
              <template #default="{ row }">
                <span class="mono">{{ formatDateTime(row.paid_at) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="归因状态" prop="attribution_status" min-width="100">
              <template #default="{ row }">
                <el-tag
                  v-if="row.attribution_status"
                  :type="attributionStatusTag(row.attribution_status)"
                  size="small"
                >
                  {{ attributionStatusLabel(row.attribution_status) }}
                </el-tag>
                <span v-else class="muted">—</span>
              </template>
            </el-table-column>
            <el-table-column label="渠道" prop="channel" min-width="115">
              <template #default="{ row }">{{ channelLabel(row.channel) }}</template>
            </el-table-column>
            <el-table-column label="来源类型" prop="source_type" min-width="125">
              <template #default="{ row }">{{ sourceTypeLabel(row.source_type) }}</template>
            </el-table-column>
            <el-table-column label="来源" prop="source" min-width="115">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.source) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="utm_source" prop="utm_source" min-width="120">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.utm_source) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="utm_medium" prop="utm_medium" min-width="110">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.utm_medium) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="utm_campaign" prop="utm_campaign" min-width="130">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.utm_campaign) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="visit_id" prop="visit_id" min-width="155">
              <template #default="{ row }">
                <span class="mono">{{ textOrDash(row.visit_id) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="归因时间" prop="attributed_at" min-width="165">
              <template #default="{ row }">
                <span class="mono">{{ formatDateTime(row.attributed_at) }}</span>
              </template>
            </el-table-column>
            <template #empty>
              <UiEmpty :description="orderEmptyText" />
            </template>
          </el-table>
          <div class="pager">
            <span>
              共 {{ orderTotal }} 条订单记录（当前：{{ orderFilters.attributionStatus === 'attributed' ? '已归因' : '未归因' }}）
            </span>
            <el-pagination
              :current-page="orderFilters.page"
              :page-size="orderFilters.pageSize"
              :page-sizes="[10, 20, 50]"
              :total="orderTotal"
              layout="sizes, prev, pager, next"
              background
              @current-change="handleOrderPageChange"
              @size-change="handleOrderSizeChange"
            />
          </div>
        </template>
      </div>
    </template>
  </section>
</template>

<style scoped>
.date-range {
  width: 250px;
}

.channel-select {
  width: 150px;
}

.status-select {
  width: 120px;
}

.toolbar-hint {
  padding: 0 24px 12px;
}

.toolbar-legend {
  padding: 0 24px 12px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
}

.summary-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: var(--space-4);
}

.kpi-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  min-width: 0;
  padding: var(--space-5);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-md);
}

.kpi-primary {
  border-color: var(--primary-soft);
  background: var(--primary-soft);
}

.kpi-label {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  letter-spacing: 0.3px;
}

.kpi-value {
  color: var(--text);
  font-size: var(--font-size-kpi);
  font-weight: var(--font-weight-strong);
  line-height: 1.2;
}

.kpi-foot {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.5;
}

.unattributed-note {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4) var(--space-5);
  background: var(--amber-soft);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
}

.unattributed-title {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-4);
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.unattributed-values {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  color: var(--text-2);
  font-weight: var(--font-weight-regular);
}

.unattributed-values b {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}

.unattributed-values .sep {
  color: var(--muted);
}

.unattributed-desc {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
}

.section-block {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding-top: var(--space-4);
  border-top: 1px solid var(--line-2);
}

.section-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.section-head h3 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.section-head .hint {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.channel-code {
  margin-left: var(--space-1);
  font-size: var(--font-size-2xs);
}

.head-tools {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.error-box {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.error-box .el-alert {
  flex: 1;
}

@media (max-width: 1280px) {
  .kpi-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 860px) {
  .kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .head-tools {
    width: 100%;
    margin-left: 0;
  }
}

@media (max-width: 560px) {
  .kpi-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
