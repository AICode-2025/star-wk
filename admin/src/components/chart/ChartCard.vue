<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import * as echarts from 'echarts/core'
import { BarChart, LineChart } from 'echarts/charts'
import {
  GridComponent,
  LegendComponent,
  TooltipComponent,
} from 'echarts/components'
import { CanvasRenderer } from 'echarts/renderers'
import type { EChartsCoreOption, EChartsType } from 'echarts/core'
import UiEmpty from '@/components/UiEmpty.vue'
import UiLoading from '@/components/UiLoading.vue'

echarts.use([LineChart, BarChart, GridComponent, TooltipComponent, LegendComponent, CanvasRenderer])

const props = withDefaults(
  defineProps<{
    title: string
    hint?: string
    option: EChartsCoreOption | null
    loading?: boolean
    error?: string
    empty?: boolean
    emptyText?: string
    height?: number
  }>(),
  { hint: '', loading: false, error: '', empty: false, emptyText: '暂无图表数据', height: 260 },
)

const el = ref<HTMLDivElement | null>(null)
let chart: EChartsType | null = null
let observer: ResizeObserver | null = null

function render(): void {
  if (!el.value || !props.option || props.loading || props.error || props.empty) return
  if (!chart) chart = echarts.init(el.value)
  chart.setOption(props.option, true)
}

function dispose(): void {
  if (chart) {
    chart.dispose()
    chart = null
  }
}

function handleResize(): void {
  chart?.resize()
}

watch(
  () => [props.option, props.loading, props.error, props.empty],
  () => {
    if (!props.option || props.loading || props.error || props.empty) {
      // 空态/加载态下释放实例，恢复数据时重新 init
      dispose()
      return
    }
    render()
  },
  { flush: 'post' },
)

onMounted(() => {
  render()
  if (el.value && typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(handleResize)
    observer.observe(el.value)
  }
  window.addEventListener('resize', handleResize)
})

onBeforeUnmount(() => {
  observer?.disconnect()
  observer = null
  window.removeEventListener('resize', handleResize)
  dispose()
})

defineExpose({ resize: handleResize })
</script>

<template>
  <section class="chart-card">
    <header class="chart-head">
      <h2>{{ title }}</h2>
      <span v-if="hint" class="chart-hint">{{ hint }}</span>
    </header>
    <div class="chart-body">
      <UiLoading v-if="loading" text="加载图表…" />
      <div v-else-if="error" class="chart-error">
        <span>{{ error }}</span>
      </div>
      <UiEmpty v-else-if="empty" size="small" :description="emptyText" />
      <div v-else ref="el" class="chart-canvas" :style="{ height: `${height}px` }" />
    </div>
  </section>
</template>

<style scoped>
.chart-card {
  display: flex;
  flex-direction: column;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
  box-shadow: var(--shadow-card);
}

.chart-head {
  display: flex;
  align-items: baseline;
  gap: var(--space-3);
  padding: 14px 18px 0;
}

.chart-head h2 {
  margin: 0;
  color: var(--text);
  font-size: 13px;
  font-weight: var(--font-weight-strong);
}

.chart-hint {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.chart-body {
  padding: 6px 12px 12px;
}

.chart-canvas {
  width: 100%;
}

.chart-error {
  padding: 36px 16px;
  color: var(--red);
  font-size: var(--font-size-sm);
  text-align: center;
}
</style>