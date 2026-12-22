<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { Refresh } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  getDashboardAnalytics,
  type DashboardAnalytics,
  type PublishPlatformStat,
} from '@/api/content-flow'
import { formatContentBytes, getPlatformName } from './contentUtils'

const DAY_OPTIONS = [7, 30, 90] as const
const days = ref<number>(30)
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const data = ref<DashboardAnalytics | null>(null)

const CHART_W = 600
const CHART_H = 200
const PAD = 14

const UPLOAD_SERIES = [
  { key: 'documents', label: '文档', color: 'var(--primary)' },
  { key: 'images', label: '图片', color: 'var(--green)' },
  { key: 'videos', label: '视频', color: 'var(--red)' },
  { key: 'audios', label: '音频', color: 'var(--amber)' },
] as const

const ACTIVITY_SERIES = [
  { key: 'generations', label: 'AI 生成', color: 'var(--primary)' },
  { key: 'messages', label: '对话消息', color: 'var(--amber)' },
  { key: 'publishes', label: '发布任务', color: 'var(--red)' },
] as const

const TYPE_META: Record<string, { label: string; color: string }> = {
  article: { label: '文章', color: 'var(--primary)' },
  image: { label: '图片', color: 'var(--green)' },
  video: { label: '视频', color: 'var(--red)' },
}

const totals = computed(() => data.value?.totals ?? null)
const uploadTrend = computed(() => data.value?.uploadTrend ?? [])
const activityTrend = computed(() => data.value?.activityTrend ?? [])

const uploadHasData = computed(() =>
  uploadTrend.value.some((p) => p.documents + p.images + p.videos + p.audios > 0),
)
const activityHasData = computed(() =>
  activityTrend.value.some((p) => p.generations + p.messages + p.publishes > 0),
)

const uploadMax = computed(() => {
  const values = uploadTrend.value.map((p) => p.documents + p.images + p.videos + p.audios)
  return Math.max(1, ...values)
})
const activityMax = computed(() => {
  const values = activityTrend.value.map((p) => Math.max(p.generations, p.messages, p.publishes))
  return Math.max(1, ...values)
})

function xAt(index: number, count: number): number {
  if (count <= 1) return CHART_W / 2
  return PAD + (index * (CHART_W - PAD * 2)) / (count - 1)
}

function yAt(value: number, max: number): number {
  return CHART_H - PAD - (value / max) * (CHART_H - PAD * 2)
}

interface AreaLayer {
  key: string
  label: string
  color: string
  path: string
}

const uploadLayers = computed<AreaLayer[]>(() => {
  const points = uploadTrend.value
  const count = points.length
  if (count === 0) return []
  const baseline = points.map(() => 0)
  return UPLOAD_SERIES.map((series) => {
    const upper: number[] = []
    const lower: number[] = []
    for (let i = 0; i < count; i += 1) {
      const value = points[i][series.key]
      lower.push(baseline[i])
      upper.push(baseline[i] + value)
      baseline[i] += value
    }
    const top = upper.map((value, i) => `${xAt(i, count).toFixed(1)},${yAt(value, uploadMax.value).toFixed(1)}`)
    const bottom = lower
      .map((value, i) => `${xAt(i, count).toFixed(1)},${yAt(value, uploadMax.value).toFixed(1)}`)
      .reverse()
    return {
      key: series.key,
      label: series.label,
      color: series.color,
      path: `M${top.join(' L')} L${bottom.join(' L')} Z`,
    }
  })
})

interface LineLayer {
  key: string
  label: string
  color: string
  path: string
}

const activityLines = computed<LineLayer[]>(() => {
  const points = activityTrend.value
  const count = points.length
  if (count === 0) return []
  return ACTIVITY_SERIES.map((series) => {
    const coords = points.map(
      (point, i) => `${xAt(i, count).toFixed(1)},${yAt(point[series.key], activityMax.value).toFixed(1)}`,
    )
    return {
      key: series.key,
      label: series.label,
      color: series.color,
      path: `M${coords.join(' L')}`,
    }
  })
})

const uploadXTicks = computed(() => {
  const points = uploadTrend.value
  if (points.length === 0) return []
  const step = Math.max(1, Math.floor(points.length / 5))
  const ticks: { x: number; label: string }[] = []
  for (let i = 0; i < points.length; i += step) {
    ticks.push({ x: xAt(i, points.length), label: points[i].date.slice(5) })
  }
  return ticks
})

const activityXTicks = computed(() => {
  const points = activityTrend.value
  if (points.length === 0) return []
  const step = Math.max(1, Math.floor(points.length / 5))
  const ticks: { x: number; label: string }[] = []
  for (let i = 0; i < points.length; i += step) {
    ticks.push({ x: xAt(i, points.length), label: points[i].date.slice(5) })
  }
  return ticks
})

const gridLines = [0.25, 0.5, 0.75, 1]

const typePie = computed(() => {
  const items = (data.value?.generationByType ?? []).filter((item) => item.count > 0)
  const total = items.reduce((sum, item) => sum + item.count, 0)
  const radius = 58
  const circumference = 2 * Math.PI * radius
  let offset = 0
  const segments = items.map((item) => {
    const meta = TYPE_META[item.key] ?? { label: item.key, color: 'var(--muted)' }
    const ratio = total > 0 ? item.count / total : 0
    const length = ratio * circumference
    const segment = {
      key: item.key,
      label: meta.label,
      color: meta.color,
      count: item.count,
      percent: Math.round(ratio * 100),
      dasharray: `${length.toFixed(2)} ${(circumference - length).toFixed(2)}`,
      dashoffset: (-offset).toFixed(2),
    }
    offset += length
    return segment
  })
  return { total, segments }
})

const publishStats = computed<PublishPlatformStat[]>(() => data.value?.publishByPlatform ?? [])
const publishMax = computed(() => {
  const values = publishStats.value.map((item) => Math.max(1, item.success + item.failed))
  return Math.max(1, ...values)
})

const accountStats = computed(() => data.value?.accountsByPlatform ?? [])
const accountMax = computed(() => {
  const values = accountStats.value.map((item) => item.count)
  return Math.max(1, ...values)
})

const ACCOUNT_COLORS = ['var(--primary)', 'var(--green)', 'var(--red)', 'var(--amber)', 'var(--gold)', 'var(--primary-deep)']

function accountColor(index: number): string {
  return ACCOUNT_COLORS[index % ACCOUNT_COLORS.length]
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    data.value = await getDashboardAnalytics(days.value)
    loaded.value = true
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载统计数据失败')
    ElMessage.error(error.value)
  } finally {
    loading.value = false
  }
}

watch(days, () => {
  void load()
})

onMounted(() => {
  void load()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>数据仪表板</h1>
        <p class="sub">上传、创作、发布、对话与社媒账号的全维度数据概览</p>
      </div>
      <div class="page-actions">
        <div class="day-switch">
          <button
            v-for="option in DAY_OPTIONS"
            :key="option"
            type="button"
            class="day-btn"
            :class="{ 'is-active': days === option }"
            @click="days = option"
          >
            近 {{ option }} 天
          </button>
        </div>
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
      </div>
    </header>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load">重试</el-button>
      </template>
    </el-alert>

    <div class="hero-card">
      <span class="hero-eyebrow">近 {{ days }} 天</span>
      <h2>数据增长一目了然</h2>
      <p>覆盖内容资产、AI 创作、多平台发布、智能对话与社媒账号矩阵</p>
    </div>

    <div class="stat-row">
      <div class="card stat-card">
        <span class="stat-label">上传文件</span>
        <span class="stat-value">{{ loading && !loaded ? '—' : (totals?.uploads ?? 0) }}</span>
        <span class="stat-desc">
          存储占用 {{ formatContentBytes(totals?.storageBytes ?? 0) }} · 文档 {{ totals?.documents ?? 0 }} / 图 {{ totals?.images ?? 0 }} / 视频 {{ totals?.videos ?? 0 }} / 音频 {{ totals?.audios ?? 0 }}
        </span>
      </div>
      <div class="card stat-card">
        <span class="stat-label">AI 生成内容</span>
        <span class="stat-value">{{ loading && !loaded ? '—' : (totals?.generations ?? 0) }}</span>
        <span class="stat-desc">文章 / 图片 / 视频累计</span>
      </div>
      <div class="card stat-card">
        <span class="stat-label">发布任务</span>
        <span class="stat-value">{{ loading && !loaded ? '—' : (totals?.publishTasks ?? 0) }}</span>
        <span class="stat-desc">提交到各平台的分发任务</span>
      </div>
      <div class="card stat-card">
        <span class="stat-label">社媒账号</span>
        <span class="stat-value">{{ loading && !loaded ? '—' : (totals?.socialAccounts ?? 0) }}</span>
        <span class="stat-desc">对话 {{ totals?.chats ?? 0 }} 次 · 消息 {{ totals?.messages ?? 0 }} 条</span>
      </div>
    </div>

    <div v-if="loading && !loaded" class="card chart-card">
      <el-skeleton :rows="7" animated />
    </div>

    <template v-else>
      <div class="card chart-card">
        <header class="chart-head">
          <div>
            <h2 class="chart-title">内容上传趋势</h2>
            <p class="content-muted">近 {{ days }} 天文档 / 图片 / 视频 / 音频的上传量</p>
          </div>
          <div class="legend">
            <span v-for="series in UPLOAD_SERIES" :key="series.key" class="legend-item">
              <span class="legend-dot" :style="{ background: series.color }" />
              {{ series.label }}
            </span>
          </div>
        </header>
        <div v-if="!uploadHasData" class="chart-empty">暂无数据</div>
        <div v-else class="chart-wrap">
          <svg :viewBox="`0 0 ${CHART_W} ${CHART_H}`" class="chart-svg" preserveAspectRatio="none">
            <g>
              <line
                v-for="ratio in gridLines"
                :key="ratio"
                :x1="PAD"
                :x2="CHART_W - PAD"
                :y1="PAD + (1 - ratio) * (CHART_H - PAD * 2)"
                :y2="PAD + (1 - ratio) * (CHART_H - PAD * 2)"
                class="grid-line"
              />
            </g>
            <path
              v-for="layer in uploadLayers"
              :key="layer.key"
              :d="layer.path"
              :fill="layer.color"
              fill-opacity="0.28"
              :stroke="layer.color"
              stroke-width="1.5"
            />
          </svg>
          <div class="x-axis">
            <span v-for="tick in uploadXTicks" :key="tick.label" class="x-tick">{{ tick.label }}</span>
          </div>
        </div>
      </div>

      <div class="two-col">
        <div class="card chart-card">
          <header class="chart-head">
            <div>
              <h2 class="chart-title">创作与互动趋势</h2>
              <p class="content-muted">近 {{ days }} 天 AI 生成 / 对话消息 / 发布任务</p>
            </div>
            <div class="legend">
              <span v-for="series in ACTIVITY_SERIES" :key="series.key" class="legend-item">
                <span class="legend-line" :style="{ background: series.color }" />
                {{ series.label }}
              </span>
            </div>
          </header>
          <div v-if="!activityHasData" class="chart-empty">暂无数据</div>
          <div v-else class="chart-wrap">
            <svg :viewBox="`0 0 ${CHART_W} ${CHART_H}`" class="chart-svg" preserveAspectRatio="none">
              <g>
                <line
                  v-for="ratio in gridLines"
                  :key="ratio"
                  :x1="PAD"
                  :x2="CHART_W - PAD"
                  :y1="PAD + (1 - ratio) * (CHART_H - PAD * 2)"
                  :y2="PAD + (1 - ratio) * (CHART_H - PAD * 2)"
                  class="grid-line"
                />
              </g>
              <path
                v-for="line in activityLines"
                :key="line.key"
                :d="line.path"
                fill="none"
                :stroke="line.color"
                stroke-width="2"
                stroke-linejoin="round"
                stroke-linecap="round"
              />
            </svg>
            <div class="x-axis">
              <span v-for="tick in activityXTicks" :key="tick.label" class="x-tick">{{ tick.label }}</span>
            </div>
          </div>
        </div>

        <div class="card chart-card">
          <header class="chart-head">
            <div>
              <h2 class="chart-title">生成内容类型</h2>
              <p class="content-muted">按文章 / 图片 / 视频分布</p>
            </div>
          </header>
          <div v-if="typePie.segments.length === 0" class="chart-empty">暂无数据</div>
          <div v-else class="pie-wrap">
            <svg viewBox="0 0 180 180" class="pie-svg">
              <circle cx="90" cy="90" r="58" fill="none" stroke="var(--line-2)" stroke-width="22" />
              <circle
                v-for="segment in typePie.segments"
                :key="segment.key"
                cx="90"
                cy="90"
                r="58"
                fill="none"
                :stroke="segment.color"
                stroke-width="22"
                :stroke-dasharray="segment.dasharray"
                :stroke-dashoffset="segment.dashoffset"
                transform="rotate(-90 90 90)"
              />
              <text x="90" y="86" text-anchor="middle" class="pie-total">{{ typePie.total }}</text>
              <text x="90" y="104" text-anchor="middle" class="pie-sub">总生成</text>
            </svg>
            <ul class="pie-legend">
              <li v-for="segment in typePie.segments" :key="segment.key" class="pie-item">
                <span class="legend-dot" :style="{ background: segment.color }" />
                <span class="pie-label">{{ segment.label }}</span>
                <span class="pie-value">{{ segment.count }} · {{ segment.percent }}%</span>
              </li>
            </ul>
          </div>
        </div>
      </div>

      <div class="two-col">
        <div class="card chart-card">
          <header class="chart-head">
            <div>
              <h2 class="chart-title">平台发布统计</h2>
              <p class="content-muted">各平台累计发布成功 / 失败账号次数</p>
            </div>
          </header>
          <div v-if="publishStats.length === 0" class="chart-empty">暂无数据</div>
          <div v-else class="bar-list">
            <div v-for="item in publishStats" :key="item.platform" class="bar-row">
              <span class="bar-label">{{ getPlatformName(item.platform) }}</span>
              <div class="bar-track">
                <span
                  class="bar-seg is-success"
                  :style="{ width: `${(item.success / publishMax) * 100}%` }"
                  :title="`成功 ${item.success}`"
                />
                <span
                  class="bar-seg is-fail"
                  :style="{ width: `${(item.failed / publishMax) * 100}%` }"
                  :title="`失败 ${item.failed}`"
                />
              </div>
              <span class="bar-value">
                <span class="is-success-text">{{ item.success }}</span>
                <span class="is-fail-text">{{ item.failed }}</span>
              </span>
            </div>
            <div class="bar-legend">
              <span class="legend-item"><span class="legend-dot is-success-dot" /> 成功</span>
              <span class="legend-item"><span class="legend-dot is-fail-dot" /> 失败</span>
            </div>
          </div>
        </div>

        <div class="card chart-card">
          <header class="chart-head">
            <div>
              <h2 class="chart-title">社媒账号分布</h2>
              <p class="content-muted">已授权账号按平台分布</p>
            </div>
          </header>
          <div v-if="accountStats.length === 0" class="chart-empty">暂无数据</div>
          <div v-else class="bar-list">
            <div v-for="(item, index) in accountStats" :key="item.platform" class="bar-row">
              <span class="bar-label">{{ getPlatformName(item.platform) }}</span>
              <div class="bar-track">
                <span
                  class="bar-seg"
                  :style="{ width: `${(item.count / accountMax) * 100}%`, background: accountColor(index) }"
                />
              </div>
              <span class="bar-value">{{ item.count }}</span>
            </div>
          </div>
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.day-switch {
  display: inline-flex;
  padding: 2px;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-btn);
}

.day-btn {
  padding: 4px 12px;
  color: var(--muted);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.day-btn.is-active {
  color: var(--on-primary);
  background: var(--primary);
}

.hero-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  padding: var(--space-6);
  color: var(--on-primary);
  background: linear-gradient(120deg, var(--primary-deep), var(--primary));
  border-radius: var(--radius);
  box-shadow: var(--shadow-card);
}

.hero-eyebrow {
  align-self: flex-start;
  padding: 1px 9px;
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  background: color-mix(in srgb, var(--on-primary) 18%, transparent);
  border-radius: var(--radius-pill);
}

.hero-card h2 {
  margin: 0;
  font-size: 22px;
  font-weight: var(--font-weight-strong);
}

.hero-card p {
  margin: 0;
  font-size: var(--font-size-sm);
  opacity: 0.85;
}

.stat-row {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-4);
}

.stat-card {
  gap: var(--space-2);
  padding: var(--space-5);
}

.stat-label {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.stat-value {
  color: var(--text);
  font-size: 26px;
  font-weight: var(--font-weight-strong);
  line-height: 1.15;
  font-variant-numeric: tabular-nums;
}

.stat-desc {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.5;
}

.chart-card {
  gap: var(--space-4);
  padding: var(--space-5);
}

.chart-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.chart-title {
  margin: 0 0 3px;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.legend {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.legend-item {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
}

.legend-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
}

.legend-line {
  width: 14px;
  height: 3px;
  border-radius: var(--radius-pill);
}

.legend-dot.is-success-dot {
  background: var(--green);
}

.legend-dot.is-fail-dot {
  background: var(--red);
}

.chart-empty {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 240px;
  color: var(--muted);
  font-size: var(--font-size-sm);
  background: var(--panel-2);
  border-radius: var(--radius-sm);
}

.chart-wrap {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.chart-svg {
  width: 100%;
  height: 220px;
}

.grid-line {
  stroke: var(--line-2);
  stroke-dasharray: 3 3;
}

.x-axis {
  display: flex;
  justify-content: space-between;
  padding: 0 var(--space-2);
}

.x-tick {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  font-variant-numeric: tabular-nums;
}

.two-col {
  display: grid;
  grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr);
  gap: var(--space-5);
}

.two-col:last-child {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.pie-wrap {
  display: flex;
  align-items: center;
  gap: var(--space-5);
  flex-wrap: wrap;
}

.pie-svg {
  width: 170px;
  height: 170px;
  flex-shrink: 0;
}

.pie-total {
  fill: var(--text);
  font-size: 24px;
  font-weight: var(--font-weight-strong);
}

.pie-sub {
  fill: var(--muted);
  font-size: 10px;
}

.pie-legend {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: var(--space-2);
  min-width: 140px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.pie-item {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  font-size: var(--font-size-xs);
}

.pie-label {
  flex: 1;
  color: var(--text-2);
}

.pie-value {
  color: var(--muted);
  font-variant-numeric: tabular-nums;
}

.bar-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.bar-row {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.bar-label {
  width: 92px;
  flex-shrink: 0;
  overflow: hidden;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.bar-track {
  display: flex;
  flex: 1;
  height: 12px;
  overflow: hidden;
  background: var(--panel-2);
  border-radius: var(--radius-pill);
}

.bar-seg {
  display: block;
  height: 100%;
  min-width: 0;
  transition: width 0.3s ease;
}

.bar-seg.is-success {
  background: var(--green);
}

.bar-seg.is-fail {
  background: var(--red);
}

.bar-value {
  display: flex;
  gap: var(--space-2);
  width: 62px;
  flex-shrink: 0;
  justify-content: flex-end;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-variant-numeric: tabular-nums;
}

.is-success-text {
  color: var(--green-deep);
}

.is-fail-text {
  color: var(--red);
}

.bar-legend {
  display: flex;
  gap: var(--space-4);
  padding-top: var(--space-2);
  border-top: 1px solid var(--line-2);
}

@media (max-width: 1100px) {
  .stat-row {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .two-col,
  .two-col:last-child {
    grid-template-columns: 1fr;
  }
}
</style>
