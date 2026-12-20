<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import {
  DataAnalysis,
  Files,
  Refresh,
  ShoppingCart,
  User,
  Wallet,
} from '@element-plus/icons-vue'
import type { EChartsCoreOption } from 'echarts/core'
import { getReportOverview, getReportTrends } from '@/api/reports'
import ChartCard from '@/components/chart/ChartCard.vue'
import StatCard from '@/components/stat/StatCard.vue'
import UiEmpty from '@/components/UiEmpty.vue'
import { useUserStore } from '@/stores'
import type { ReportOverview, ReportTrendsData } from '@/types'
import { centsToYuanText } from '@/constants/enums'
import { apiErrorText } from '@/utils/errors'
import { formatDateTime } from '@/utils/format'

const router = useRouter()
const userStore = useUserStore()

const canViewReport = computed(() => userStore.hasPermission('report.view'))

function shanghaiToday(): string {
  return new Date(Date.now() + 8 * 3600 * 1000).toISOString().slice(0, 10)
}

function shiftIsoDate(value: string, days: number): string {
  return new Date(Date.parse(`${value}T00:00:00Z`) + days * 86400000).toISOString().slice(0, 10)
}

const today = shanghaiToday()
const dateFrom = shiftIsoDate(today, -6)
const dateTo = today

const loadingOverview = ref(false)
const overviewError = ref('')
const overview = ref<ReportOverview | null>(null)

const loadingTrends = ref(false)
const trendsError = ref('')
const trends = ref<ReportTrendsData | null>(null)

const trendEmpty = computed(() => !trends.value || trends.value.list.length === 0)

async function loadOverview(): Promise<void> {
  if (!canViewReport.value) return
  loadingOverview.value = true
  overviewError.value = ''
  try {
    overview.value = await getReportOverview({ date_from: dateFrom, date_to: dateTo })
  } catch (error) {
    overviewError.value = apiErrorText(error, '加载经营概览失败')
  } finally {
    loadingOverview.value = false
  }
}

async function loadTrends(): Promise<void> {
  if (!canViewReport.value) return
  loadingTrends.value = true
  trendsError.value = ''
  try {
    trends.value = await getReportTrends({
      metrics: ['orders_paid_amount_cents', 'orders_paid_count'],
      granularity: 'day',
      date_from: dateFrom,
      date_to: dateTo,
    })
  } catch (error) {
    trendsError.value = apiErrorText(error, '加载趋势数据失败')
  } finally {
    loadingTrends.value = false
  }
}

function refreshAll(): void {
  void loadOverview()
  void loadTrends()
}

const statCards = computed(() => {
  const o = overview.value
  return [
    {
      label: '资源总量',
      value: o ? o.resources.total : '—',
      hint: o ? `已发布 ${o.resources.published}` : '近 7 日口径',
      icon: Files,
      tone: 'primary' as const,
    },
    {
      label: '近 7 日付费订单',
      value: o ? o.orders.paid_count : '—',
      hint: o ? `实付 ¥${centsToYuanText(o.orders.paid_amount_cents)}` : '按下单时间统计',
      icon: ShoppingCart,
      tone: 'gold' as const,
    },
    {
      label: '有效会员',
      value: o ? o.membership.active_count : '—',
      hint: o ? `近 7 日新增 ${o.membership.activated_in_range}` : '会员激活数',
      icon: User,
      tone: 'green' as const,
    },
    {
      label: '待处理事项',
      value: o ? o.reconcile_pending : '—',
      hint: o ? `导入失败 ${o.imports.failed_jobs_24h} · 外链失效 ${o.resources.link_invalid}` : '对账差异口径',
      icon: Wallet,
      tone: o && o.reconcile_pending > 0 ? ('amber' as const) : ('primary' as const),
    },
  ]
})

interface ChartTokens {
  line: string
  label: string
  text: string
  accent: string
  gold: string
}

function readChartTokens(): ChartTokens {
  const styles = getComputedStyle(document.documentElement)
  const read = (name: string): string => styles.getPropertyValue(name).trim()
  return {
    line: read('--line'),
    label: read('--muted'),
    text: read('--text-2'),
    accent: read('--accent'),
    gold: read('--gold'),
  }
}

function withAlpha(color: string, alpha: number): string {
  const hex = color.trim().replace(/^#/, '')
  if (/^[0-9a-fA-F]{3}$/.test(hex)) {
    const r = parseInt(hex[0] + hex[0], 16)
    const g = parseInt(hex[1] + hex[1], 16)
    const b = parseInt(hex[2] + hex[2], 16)
    return `rgba(${r}, ${g}, ${b}, ${alpha})`
  }
  if (/^[0-9a-fA-F]{6}$/.test(hex)) {
    const r = parseInt(hex.slice(0, 2), 16)
    const g = parseInt(hex.slice(2, 4), 16)
    const b = parseInt(hex.slice(4, 6), 16)
    return `rgba(${r}, ${g}, ${b}, ${alpha})`
  }
  return color
}

const chartTokens = ref<ChartTokens>(readChartTokens())
let themeObserver: MutationObserver | null = null
let themeMedia: MediaQueryList | null = null

function refreshChartTokens(): void {
  chartTokens.value = readChartTokens()
}

function handleThemeMediaChange(): void {
  refreshChartTokens()
}

const amountOption = computed<EChartsCoreOption | null>(() => {
  const list = trends.value?.list ?? []
  if (list.length === 0) return null
  const tokens = chartTokens.value
  return {
    grid: { left: 54, right: 16, top: 20, bottom: 28 },
    tooltip: {
      trigger: 'axis',
      valueFormatter: (value: unknown) => `¥${Number(value ?? 0).toFixed(2)}`,
    },
    xAxis: {
      type: 'category',
      boundaryGap: false,
      data: list.map((p) => p.date.slice(5)),
      axisLine: { lineStyle: { color: tokens.line } },
      axisLabel: { color: tokens.label, fontSize: 11 },
      axisTick: { show: false },
    },
    yAxis: {
      type: 'value',
      axisLabel: { color: tokens.label, fontSize: 11 },
      splitLine: { lineStyle: { color: tokens.line, type: 'dashed' } },
    },
    series: [
      {
        name: '实付金额（元）',
        type: 'line',
        smooth: true,
        showSymbol: false,
        data: list.map((p) => Number(((p.values.orders_paid_amount_cents ?? 0) / 100).toFixed(2))),
        itemStyle: { color: tokens.accent },
        lineStyle: { width: 2.5, color: tokens.accent },
        areaStyle: {
          color: {
            type: 'linear',
            x: 0,
            y: 0,
            x2: 0,
            y2: 1,
            colorStops: [
              { offset: 0, color: withAlpha(tokens.accent, 0.22) },
              { offset: 1, color: withAlpha(tokens.accent, 0.02) },
            ],
          },
        },
      },
    ],
  }
})

const countOption = computed<EChartsCoreOption | null>(() => {
  const list = trends.value?.list ?? []
  if (list.length === 0) return null
  const tokens = chartTokens.value
  return {
    grid: { left: 42, right: 16, top: 20, bottom: 28 },
    tooltip: { trigger: 'axis' },
    xAxis: {
      type: 'category',
      data: list.map((p) => p.date.slice(5)),
      axisLine: { lineStyle: { color: tokens.line } },
      axisLabel: { color: tokens.label, fontSize: 11 },
      axisTick: { show: false },
    },
    yAxis: {
      type: 'value',
      minInterval: 1,
      axisLabel: { color: tokens.label, fontSize: 11 },
      splitLine: { lineStyle: { color: tokens.line, type: 'dashed' } },
    },
    series: [
      {
        name: '付费订单数',
        type: 'bar',
        barWidth: 16,
        data: list.map((p) => p.values.orders_paid_count ?? 0),
        itemStyle: { color: tokens.gold, borderRadius: [6, 6, 2, 2] },
      },
    ],
  }
})

interface QuickLink {
  title: string
  desc: string
  path: string
  permission?: string | string[]
  icon: typeof Files
}

const quickLinks: QuickLink[] = [
  { title: '资源列表', desc: '查看、发布与改价', path: '/resources', permission: 'resource.view', icon: Files },
  { title: '订单管理', desc: '查单、退款与关单', path: '/trade/orders', permission: ['order.view', 'order.manage'], icon: ShoppingCart },
  { title: '提现审核', desc: '审核并打款提现单', path: '/finance/withdrawals', permission: 'withdraw.approve', icon: Wallet },
  { title: '报表分析', desc: '趋势、明细与 CSV 导出', path: '/reports', permission: 'report.view', icon: DataAnalysis },
]

const visibleQuickLinks = computed(() =>
  quickLinks.filter((item) => !item.permission || userStore.hasPermission(item.permission)),
)

const resourceStatusRows = computed(() => {
  const r = overview.value?.resources
  if (!r) return []
  return [
    { label: '已发布', value: r.published, tone: 'green' },
    { label: '草稿', value: r.draft, tone: 'muted' },
    { label: '已下架', value: r.offline, tone: 'muted' },
    { label: '侵权下架', value: r.takedown, tone: 'red' },
  ]
})

onMounted(() => {
  refreshAll()
  refreshChartTokens()
  themeObserver = new MutationObserver(refreshChartTokens)
  themeObserver.observe(document.documentElement, {
    attributes: true,
    attributeFilter: ['class', 'style', 'data-theme'],
  })
  themeMedia = window.matchMedia('(prefers-color-scheme: dark)')
  themeMedia.addEventListener('change', handleThemeMediaChange)
})

onBeforeUnmount(() => {
  themeObserver?.disconnect()
  themeObserver = null
  themeMedia?.removeEventListener('change', handleThemeMediaChange)
  themeMedia = null
})
</script>

<template>
  <section class="page dashboard">
    <header class="hero">
      <div class="hero-main">
        <h1>欢迎回来，{{ userStore.displayName || '管理员' }}</h1>
        <p class="hero-sub">
          数据区间 {{ dateFrom }} ~ {{ dateTo }} · 更新时间 {{ overview ? formatDateTime(overview.generated_at) : '—' }}
        </p>
      </div>
      <div class="hero-actions">
        <el-button :icon="Refresh" :loading="loadingOverview || loadingTrends" @click="refreshAll">
          刷新数据
        </el-button>
      </div>
    </header>

    <div v-if="!canViewReport" class="card notice-card">
      <UiEmpty description="当前账号无报表查看权限（report.view），无法展示工作台指标" />
    </div>

    <template v-else>
      <div class="stat-grid">
        <StatCard
          v-for="item in statCards"
          :key="item.label"
          :label="item.label"
          :value="item.value"
          :hint="item.hint"
          :icon="item.icon"
          :tone="item.tone"
          :loading="loadingOverview"
        />
      </div>

      <div v-if="overviewError" class="card error-card">
        <span>{{ overviewError }}</span>
        <el-button size="small" @click="loadOverview">重试</el-button>
      </div>

      <div class="chart-grid">
        <ChartCard
          title="近 7 日实付金额趋势"
          hint="单位：元（整数分换算）"
          :option="amountOption"
          :loading="loadingTrends"
          :error="trendsError"
          :empty="!trendsError && trendEmpty"
          empty-text="所选区间暂无订单数据"
        />
        <ChartCard
          title="近 7 日付费订单数"
          hint="笔数"
          :option="countOption"
          :loading="loadingTrends"
          :error="trendsError"
          :empty="!trendsError && trendEmpty"
          empty-text="所选区间暂无订单数据"
        />
      </div>

      <div class="bottom-grid">
        <div class="card status-card">
          <div class="card-head">
            <h2>资源状态分布</h2>
            <span class="hint">全量口径</span>
          </div>
          <div class="card-body">
            <div v-if="!overview" class="muted-line">{{ loadingOverview ? '加载中…' : '暂无数据' }}</div>
            <div v-else class="status-list">
              <div v-for="row in resourceStatusRows" :key="row.label" class="status-row">
                <span class="status-name">{{ row.label }}</span>
                <span class="status-count mono">{{ row.value }}</span>
                <div class="status-track">
                  <div
                    class="status-fill"
                    :class="`fill-${row.tone}`"
                    :style="{
                      width: overview.resources.total > 0
                        ? `${Math.max(2, Math.round((row.value / overview.resources.total) * 100))}%`
                        : '0%',
                    }"
                  />
                </div>
              </div>
              <div class="status-foot">
                <span>外链失效 <b class="mono">{{ overview.resources.link_invalid }}</b></span>
                <span>7 日内到期 <b class="mono">{{ overview.resources.link_expiring_7d }}</b></span>
                <span>知识条目 <b class="mono">{{ overview.biji.knowledge_items_total }}</b></span>
              </div>
            </div>
          </div>
        </div>

        <div class="card quick-card">
          <div class="card-head">
            <h2>快捷入口</h2>
            <span class="hint">按当前权限展示</span>
          </div>
          <div class="quick-list">
            <UiEmpty v-if="visibleQuickLinks.length === 0" size="small" description="暂无可用快捷入口" />
            <button
              v-for="link in visibleQuickLinks"
              :key="link.path"
              class="quick-item"
              type="button"
              @click="router.push(link.path)"
            >
              <span class="quick-icon"><el-icon><component :is="link.icon" /></el-icon></span>
              <span class="quick-text">
                <b>{{ link.title }}</b>
                <em>{{ link.desc }}</em>
              </span>
            </button>
          </div>
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.dashboard {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.hero {
  display: flex;
  align-items: center;
  gap: 16px;
  padding: 20px 22px;
  background: var(--hero-bg);
  border: 1px solid var(--line);
  border-radius: var(--radius);
  box-shadow: var(--shadow-card);
}

.hero-main {
  flex: 1;
  min-width: 0;
}

.hero h1 {
  margin: 0;
  color: var(--text);
  font-size: 19px;
  font-weight: var(--font-weight-strong);
  letter-spacing: -0.2px;
}

.hero-sub {
  margin: 6px 0 0;
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.stat-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
}

.chart-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}

.bottom-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
  gap: 14px;
}

.notice-card,
.error-card {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 12px;
  padding: 14px 18px;
  color: var(--red);
  font-size: var(--font-size-sm);
}

.muted-line {
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.status-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.status-row {
  display: grid;
  grid-template-columns: 64px 40px minmax(0, 1fr);
  align-items: center;
  gap: 10px;
  font-size: var(--font-size-sm);
}

.status-name {
  color: var(--text-2);
}

.status-count {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  text-align: right;
}

.status-track {
  height: 6px;
  overflow: hidden;
  background: var(--line-2);
  border-radius: 999px;
}

.status-fill {
  height: 100%;
  background: var(--primary);
  border-radius: 999px;
}

.fill-green {
  background: var(--green);
}

.fill-amber {
  background: var(--amber);
}

.fill-red {
  background: var(--red);
}

.fill-muted {
  background: var(--muted);
}

.status-foot {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  padding-top: 10px;
  margin-top: 4px;
  color: var(--muted);
  font-size: var(--font-size-xs);
  border-top: 1px solid var(--line-2);
}

.status-foot b {
  color: var(--text);
}

.quick-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 10px;
}

.quick-item {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  padding: 9px 10px;
  text-align: left;
  cursor: pointer;
  background: transparent;
  border: 1px solid transparent;
  border-radius: var(--radius-md);
  transition: background 0.15s ease, border-color 0.15s ease;
}

.quick-item:hover {
  background: var(--panel-2);
  border-color: var(--line);
}

.quick-icon {
  display: grid;
  place-items: center;
  width: 32px;
  height: 32px;
  color: var(--primary-deep);
  font-size: 16px;
  background: var(--primary-soft);
  border-radius: 9px;
}

.quick-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.quick-text b {
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.quick-text em {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  font-style: normal;
}

@media (max-width: 1280px) {
  .stat-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .chart-grid,
  .bottom-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>