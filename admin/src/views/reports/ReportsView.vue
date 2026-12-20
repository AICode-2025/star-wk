<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Download, Refresh, Search } from '@element-plus/icons-vue'
import { exportReportCsv, getReportOverview, getReportTrends } from '@/api/reports'
import type {
  ReportGranularity,
  ReportMetric,
  ReportOverview,
  ReportTrendsData,
  ReportType,
} from '@/types'
import {
  REPORT_GRANULARITY_OPTIONS,
  REPORT_METRIC_OPTIONS,
  REPORT_MONEY_METRICS,
  REPORT_TYPE_OPTIONS,
  centsToYuanText,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText } from '@/utils/errors'

const SERIES_COLORS = ['var(--primary)', 'var(--green)', 'var(--amber)', 'var(--violet)', 'var(--red)']
const CHART_W = 760
const CHART_H = 270
const CHART_PAD = { left: 58, right: 18, top: 18, bottom: 36 }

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

const filters = reactive({
  dateRange: defaultRange() as [string, string] | null,
  granularity: 'day' as ReportGranularity,
  metrics: ['orders_paid_amount_cents'] as ReportMetric[],
})

const rangeError = ref('')
const metricsError = ref('')

const loadingOverview = ref(false)
const overviewError = ref('')
const overview = ref<ReportOverview | null>(null)

const loadingTrends = ref(false)
const trendsError = ref('')
const trends = ref<ReportTrendsData | null>(null)

const exportReport = ref<ReportType>('orders')
const exportStatus = ref('')
const exporting = ref(false)

const detailPage = ref(1)
const detailPageSize = ref(10)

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
  const span = Math.round(
    (Date.parse(`${dateTo}T00:00:00Z`) - Date.parse(`${dateFrom}T00:00:00Z`)) / 86400000,
  ) + 1
  if (span > 366) {
    rangeError.value = '日期跨度不能超过 366 天'
    return null
  }
  rangeError.value = ''
  return { dateFrom, dateTo }
}

async function loadOverview(): Promise<void> {
  const range = validateRange()
  if (!range) return
  loadingOverview.value = true
  overviewError.value = ''
  try {
    overview.value = await getReportOverview({
      date_from: range.dateFrom,
      date_to: range.dateTo,
    })
  } catch (error) {
    overview.value = null
    overviewError.value = apiErrorText(error, '报表概览加载失败')
  } finally {
    loadingOverview.value = false
  }
}

async function loadTrends(): Promise<void> {
  const range = validateRange()
  if (!range) return
  if (!filters.metrics.length) {
    metricsError.value = '至少选择 1 个趋势指标'
    return
  }
  if (filters.metrics.length > 5) {
    metricsError.value = '趋势指标最多选择 5 个'
    return
  }
  metricsError.value = ''
  loadingTrends.value = true
  trendsError.value = ''
  try {
    trends.value = await getReportTrends({
      metrics: [...filters.metrics],
      granularity: filters.granularity,
      date_from: range.dateFrom,
      date_to: range.dateTo,
    })
    detailPage.value = 1
  } catch (error) {
    trends.value = null
    trendsError.value = apiErrorText(error, '报表趋势加载失败')
  } finally {
    loadingTrends.value = false
  }
}

function applyFilters(): void {
  if (!validateRange()) return
  detailPage.value = 1
  void loadOverview()
  void loadTrends()
}

function resetFilters(): void {
  filters.dateRange = defaultRange()
  filters.granularity = 'day'
  filters.metrics = ['orders_paid_amount_cents']
  metricsError.value = ''
  rangeError.value = ''
  applyFilters()
}

function handleMetricChange(value: ReportMetric[]): void {
  metricsError.value = value.length ? '' : '至少选择 1 个趋势指标'
  if (!value.length) return
  detailPage.value = 1
  void loadTrends()
}

function handlePageChange(page: number): void {
  detailPage.value = page
}

function handleSizeChange(size: number): void {
  detailPageSize.value = size
  detailPage.value = 1
}

function moneyText(cents: number | null | undefined): string {
  if (cents === null || cents === undefined) return '—'
  return `¥${centsToYuanText(cents)}`
}

function metricLabel(metric: ReportMetric): string {
  return optionLabel(REPORT_METRIC_OPTIONS, metric)
}

function formatMetricValue(metric: ReportMetric, value: number | null | undefined): string {
  if (value === null || value === undefined) return '—'
  if (REPORT_MONEY_METRICS.includes(metric)) return `¥${centsToYuanText(value)}`
  return String(value)
}

const activeMetrics = computed<ReportMetric[]>(() => trends.value?.metrics ?? filters.metrics)

const chartRows = computed(() => trends.value?.list ?? [])

const detailRows = computed(() =>
  [...(trends.value?.list ?? [])].reverse().map((item) => ({ ...item })),
)

const pagedDetailRows = computed(() => {
  const start = (detailPage.value - 1) * detailPageSize.value
  return detailRows.value.slice(start, start + detailPageSize.value)
})

function axisText(value: number): string {
  const abs = Math.abs(value)
  if (abs >= 100000000) return `${(value / 100000000).toFixed(1)}亿`
  if (abs >= 10000) return `${(value / 10000).toFixed(1)}万`
  return String(Math.round(value))
}

const chartGeometry = computed(() => {
  const rows = chartRows.value
  const metrics = activeMetrics.value
  const innerW = CHART_W - CHART_PAD.left - CHART_PAD.right
  const innerH = CHART_H - CHART_PAD.top - CHART_PAD.bottom

  const maxValue = Math.max(
    1,
    ...rows.flatMap((row) => metrics.map((metric) => Number(row.values[metric] ?? 0))),
  )
  const rawStep = maxValue / 4
  const magnitude = Math.pow(10, Math.floor(Math.log10(rawStep || 1)))
  const niceStep = Math.max(1, Math.ceil(rawStep / magnitude) * magnitude)
  const yMax = niceStep * 4

  const xAt = (index: number): number => {
    if (rows.length <= 1) return CHART_PAD.left + innerW / 2
    return CHART_PAD.left + (innerW * index) / (rows.length - 1)
  }
  const yAt = (value: number): number =>
    CHART_PAD.top + innerH - (Math.max(0, value) / yMax) * innerH

  const ticks = [0, 1, 2, 3, 4].map((index) => ({
    value: index * niceStep,
    y: yAt(index * niceStep),
  }))

  const series = metrics.map((metric, metricIndex) => {
    const points = rows.map((row, index) => {
      const value = Number(row.values[metric] ?? 0)
      return {
        date: row.date,
        value,
        x: xAt(index),
        y: yAt(value),
      }
    })
    return {
      metric,
      color: SERIES_COLORS[metricIndex % SERIES_COLORS.length],
      points,
      polyline: points.map((point) => `${point.x.toFixed(1)},${point.y.toFixed(1)}`).join(' '),
    }
  })

  const maxLabels = 7
  const labelIndices =
    rows.length <= maxLabels
      ? rows.map((_, index) => index)
      : Array.from({ length: maxLabels }, (_, index) =>
          Math.round((index * (rows.length - 1)) / (maxLabels - 1)),
        )

  return { ticks, series, labelIndices, xAt, innerH }
})

function xLabel(index: number): string {
  const row = chartRows.value[index]
  if (!row) return ''
  return trends.value?.granularity === 'month' ? row.date.slice(0, 7) : row.date.slice(5)
}

async function handleExport(): Promise<void> {
  const range = validateRange()
  if (!range) return
  exporting.value = true
  try {
    const { blob, filename } = await exportReportCsv({
      report: exportReport.value,
      date_from: range.dateFrom,
      date_to: range.dateTo,
      status: exportStatus.value.trim() || undefined,
    })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
    ElMessage.success(`已导出 ${filename}（写审计 report.export）`)
  } catch (error) {
    ElMessage.error(apiErrorText(error, '报表导出失败'))
  } finally {
    exporting.value = false
  }
}

onMounted(() => {
  applyFilters()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>报表</h1>
        <p class="sub">
          概览指标 + 趋势图（Asia/Shanghai 自然日，金额整数分展示为元）；需权限码 report.view，口径待 P2-15 拍板
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loadingOverview || loadingTrends" @click="applyFilters">
          刷新
        </el-button>
      </div>
    </header>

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
        <span class="filter-label">粒度</span>
        <el-radio-group v-model="filters.granularity" size="small" @change="loadTrends">
          <el-radio-button
            v-for="item in REPORT_GRANULARITY_OPTIONS"
            :key="item.value"
            :value="item.value"
          >
            {{ item.label }}
          </el-radio-button>
        </el-radio-group>
        <span class="filter-label">趋势指标（1..5）</span>
        <el-select
          v-model="filters.metrics"
          class="metric-select"
          multiple
          collapse-tags
          collapse-tags-tooltip
          :multiple-limit="5"
          placeholder="选择指标"
          @change="handleMetricChange"
        >
          <el-option
            v-for="item in REPORT_METRIC_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" :icon="Search" @click="applyFilters">查询</el-button>
        <el-button @click="resetFilters">重置</el-button>
      </div>
      <div v-if="rangeError || metricsError" class="toolbar-hint">
        <el-alert
          v-if="rangeError"
          :title="rangeError"
          type="warning"
          show-icon
          :closable="false"
        />
        <el-alert
          v-if="metricsError"
          :title="metricsError"
          type="warning"
          show-icon
          :closable="false"
        />
      </div>
    </div>

    <!-- 概览汇总卡片 -->
    <div v-loading="loadingOverview" class="overview-wrap">
      <div v-if="overviewError" class="error-box">
        <el-alert :title="overviewError" type="error" show-icon :closable="false" />
        <el-button size="small" :icon="Refresh" @click="loadOverview">重试</el-button>
      </div>
      <el-skeleton v-else-if="loadingOverview && !overview" :rows="2" animated />
      <template v-else-if="overview">
        <div class="kpi-grid">
          <div class="card kpi-card kpi-primary">
            <div class="kpi-label">销售 / 支付金额</div>
            <div class="kpi-value mono">{{ moneyText(overview.orders.paid_amount_cents) }}</div>
            <div class="kpi-sub">
              <span>微信 {{ moneyText(overview.payments.wechat_paid_amount_cents) }}</span>
              <span>支付宝 {{ moneyText(overview.payments.alipay_paid_amount_cents) }}</span>
            </div>
            <div class="kpi-foot">
              区间 {{ overview.date_from }} ~ {{ overview.date_to }} · 支付 {{ overview.orders.paid_count }} 笔
            </div>
          </div>

          <div class="card kpi-card">
            <div class="kpi-label">订单</div>
            <div class="kpi-value mono">{{ overview.orders.paid_count }}</div>
            <div class="kpi-sub">
              <span>已支付笔数</span>
            </div>
            <div class="kpi-foot">
              退款中 {{ overview.orders.refunding_count }} · 已退款 {{ overview.orders.refunded_count }} ·
              已关闭 {{ overview.orders.closed_count }}
            </div>
          </div>

          <div class="card kpi-card">
            <div class="kpi-label">会员 / 权益</div>
            <div class="kpi-value mono">{{ overview.membership.active_count }}</div>
            <div class="kpi-sub">
              <span>当前有效会员权益数</span>
            </div>
            <div class="kpi-foot">区间新增激活 {{ overview.membership.activated_in_range }}</div>
          </div>

          <div class="card kpi-card">
            <div class="kpi-label">资源</div>
            <div class="kpi-value mono">{{ overview.resources.total }}</div>
            <div class="kpi-sub">
              <span>已发布 {{ overview.resources.published }}</span>
              <span>草稿 {{ overview.resources.draft }}</span>
            </div>
            <div class="kpi-foot">
              仅外链 {{ overview.resources.link_only }} · 失效外链 {{ overview.resources.link_invalid }} ·
              7 天内到期 {{ overview.resources.link_expiring_7d }}
            </div>
          </div>
        </div>

        <div class="card kpi-strip">
          <div class="strip-item">
            <span class="strip-label">用户总数</span>
            <span class="strip-value mono">{{ overview.users.total }}</span>
            <span class="strip-sub">区间新增 {{ overview.users.new_in_range }}</span>
          </div>
          <div class="strip-item">
            <span class="strip-label">待处理对账差异</span>
            <span class="strip-value mono">{{ overview.reconcile_pending }}</span>
            <span class="strip-sub">pay_reconcile_diff pending</span>
          </div>
          <div class="strip-item">
            <span class="strip-label">导入任务</span>
            <span class="strip-value mono">{{ overview.imports.pending_jobs + overview.imports.running_jobs }}</span>
            <span class="strip-sub">
              待执行 {{ overview.imports.pending_jobs }} · 执行中 {{ overview.imports.running_jobs }} ·
              24h 失败 {{ overview.imports.failed_jobs_24h }}
            </span>
          </div>
          <div class="strip-item">
            <span class="strip-label">得到大脑素材</span>
            <span class="strip-value mono">{{ overview.biji.knowledge_items_total }}</span>
            <span class="strip-sub">
              最近导入 {{ overview.biji.last_import_at ? formatDateTime(overview.biji.last_import_at) : '—' }}
            </span>
          </div>
          <div class="strip-item">
            <span class="strip-label">生成时间</span>
            <span class="strip-value mono strip-time">{{ formatDateTime(overview.generated_at) }}</span>
            <span class="strip-sub">时区 {{ overview.timezone }}</span>
          </div>
        </div>
      </template>
    </div>

    <!-- 趋势图 + 趋势明细 -->
    <div class="card">
      <div class="card-head">
        <h2>趋势图</h2>
        <span class="hint">
          时区 Asia/Shanghai · 粒度 {{ optionLabel(REPORT_GRANULARITY_OPTIONS, trends?.granularity ?? filters.granularity) }}
          <template v-if="trends"> · {{ trends.date_from }} ~ {{ trends.date_to }}</template>
        </span>
        <div class="right legend">
          <span v-for="(metric, index) in activeMetrics" :key="metric" class="legend-item">
            <span class="legend-dot" :style="{ background: SERIES_COLORS[index % SERIES_COLORS.length] }" />
            {{ metricLabel(metric) }}
          </span>
        </div>
      </div>

      <div v-loading="loadingTrends" class="card-body">
        <div v-if="trendsError" class="error-box">
          <el-alert :title="trendsError" type="error" show-icon :closable="false" />
          <el-button size="small" :icon="Refresh" @click="loadTrends">重试</el-button>
        </div>
        <el-skeleton v-else-if="loadingTrends && !trends" :rows="4" animated />
        <el-empty v-else-if="trends && chartRows.length === 0" description="所选时间范围暂无趋势数据" />
        <template v-else-if="trends">
          <div class="chart-wrap">
            <svg
              class="chart-svg"
              :viewBox="`0 0 ${CHART_W} ${CHART_H}`"
              role="img"
              aria-label="报表趋势图"
            >
              <g v-for="tick in chartGeometry.ticks" :key="tick.value">
                <line
                  :x1="CHART_PAD.left"
                  :x2="CHART_W - CHART_PAD.right"
                  :y1="tick.y"
                  :y2="tick.y"
                  stroke="var(--line-2)"
                  stroke-width="1"
                />
                <text
                  :x="CHART_PAD.left - 8"
                  :y="tick.y + 4"
                  text-anchor="end"
                  font-size="10.5"
                  fill="var(--muted)"
                >
                  {{ axisText(tick.value) }}
                </text>
              </g>

              <text
                v-for="index in chartGeometry.labelIndices"
                :key="xLabel(index)"
                :x="chartGeometry.xAt(index)"
                :y="CHART_H - 12"
                text-anchor="middle"
                font-size="10.5"
                fill="var(--muted)"
              >
                {{ xLabel(index) }}
              </text>

              <g v-for="series in chartGeometry.series" :key="series.metric">
                <polyline
                  v-if="series.points.length > 1"
                  :points="series.polyline"
                  fill="none"
                  :stroke="series.color"
                  stroke-width="2"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                />
                <circle
                  v-for="point in series.points"
                  :key="`${series.metric}-${point.date}`"
                  :cx="point.x"
                  :cy="point.y"
                  :r="series.points.length === 1 ? 5 : 3"
                  :fill="series.color"
                  stroke="var(--panel)"
                  stroke-width="1.5"
                >
                  <title>
                    {{ point.date }} · {{ metricLabel(series.metric) }} ·
                    {{ formatMetricValue(series.metric, point.value) }}
                  </title>
                </circle>
              </g>
            </svg>
          </div>
        </template>
        <el-empty v-else description="暂无趋势数据" />
      </div>

      <div v-if="trends && detailRows.length" class="detail-section">
        <div class="card-head">
          <h2>趋势明细</h2>
          <span class="hint">共 {{ detailRows.length }} 行（按日期倒序分页展示）</span>
        </div>
        <el-table :data="pagedDetailRows" row-key="date" size="small">
          <el-table-column label="日期" width="130">
            <template #default="{ row }"><span class="mono">{{ row.date }}</span></template>
          </el-table-column>
          <el-table-column
            v-for="metric in activeMetrics"
            :key="metric"
            :label="metricLabel(metric)"
            min-width="140"
            align="right"
          >
            <template #default="{ row }">
              <span class="mono">{{ formatMetricValue(metric, row.values[metric]) }}</span>
            </template>
          </el-table-column>
        </el-table>
        <div class="pager">
          <span>共 {{ detailRows.length }} 条趋势点</span>
          <el-pagination
            :current-page="detailPage"
            :page-size="detailPageSize"
            :page-sizes="[10, 20, 50]"
            :total="detailRows.length"
            layout="sizes, prev, pager, next"
            background
            @current-change="handlePageChange"
            @size-change="handleSizeChange"
          />
        </div>
      </div>
    </div>

    <!-- CSV 导出 -->
    <div class="card">
      <div class="card-head">
        <h2>CSV 导出</h2>
        <span class="hint">导出为 UTF-8 CSV 流（非统一 Envelope 例外）；写审计 report.export，单次上限默认 50000 行</span>
      </div>
      <div class="card-body export-bar">
        <span class="filter-label">报表类型</span>
        <el-select v-model="exportReport" class="export-select" placeholder="选择报表">
          <el-option
            v-for="item in REPORT_TYPE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <span class="filter-label">状态筛选（可选）</span>
        <el-input
          v-model="exportStatus"
          class="status-input"
          placeholder="如 paid / published"
          clearable
          maxlength="32"
        />
        <span class="muted export-range">
          范围：{{ filters.dateRange?.[0] || '—' }} ~ {{ filters.dateRange?.[1] || '—' }}
        </span>
        <span class="spacer" />
        <el-button type="primary" :icon="Download" :loading="exporting" @click="handleExport">
          导出 CSV
        </el-button>
      </div>
    </div>
  </section>
</template>

<style scoped>
.date-range {
  width: 240px;
}

.metric-select {
  width: 280px;
}

.toolbar-hint {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: 0 var(--space-6) var(--space-4);
}

.overview-wrap {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
  min-height: 120px;
}

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-5);
}

.kpi-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-6);
}

.kpi-primary {
  background: var(--panel-2);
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
  font-variant-numeric: tabular-nums;
}

.kpi-sub {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
  color: var(--text-2);
  font-size: var(--font-size-sm);
}

.kpi-foot {
  padding-top: var(--space-3);
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.5;
  border-top: 1px solid var(--line-2);
}

.kpi-strip {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: var(--space-4);
  padding: var(--space-5) var(--space-6);
}

.strip-item {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.strip-label {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.strip-value {
  color: var(--text);
  font-size: var(--font-size-section);
  font-weight: var(--font-weight-semibold);
}

.strip-time {
  font-size: var(--font-size-sm);
  line-height: 1.9;
}

.strip-sub {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.5;
  word-break: break-word;
}

.error-box {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.error-box .el-alert {
  flex: 1;
}

.legend {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.legend-item {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.legend-dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
}

.chart-wrap {
  width: 100%;
  overflow-x: auto;
}

.chart-svg {
  display: block;
  width: 100%;
  min-width: 480px;
  height: auto;
  font-family: var(--font);
}

.detail-section {
  border-top: 1px solid var(--line-2);
}

.export-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.export-bar .spacer {
  flex: 1;
}

.export-select {
  width: 170px;
}

.status-input {
  width: 170px;
}

.export-range {
  font-size: var(--font-size-xs);
}

@media (max-width: 1200px) {
  .kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .kpi-strip {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 760px) {
  .kpi-grid,
  .kpi-strip {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
