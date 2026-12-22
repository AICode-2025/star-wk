<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { CircleCheck, Refresh } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  getSliderCaptcha,
  verifySliderCaptcha,
  type SliderData,
} from '@/api/content-flow'

const props = defineProps<{
  modelValue: boolean
  title?: string
}>()

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  verified: [ticket: string]
}>()

type Status = 'idle' | 'verifying' | 'fail' | 'ok'

const data = ref<SliderData | null>(null)
const loading = ref(false)
const loadErr = ref('')
const sliderX = ref(0)
const status = ref<Status>('idle')
const dragging = ref(false)
let startX = 0
let currentX = 0

const handleWidth = computed(() => data.value?.pieceSize ?? 50)
const maxX = computed(() => (data.value ? data.value.width - handleWidth.value : 0))

async function load(): Promise<void> {
  loading.value = true
  loadErr.value = ''
  status.value = 'idle'
  sliderX.value = 0
  currentX = 0
  try {
    data.value = await getSliderCaptcha()
  } catch (err) {
    loadErr.value = contentFlowErrorText(err, '验证加载失败')
  } finally {
    loading.value = false
  }
}

function onPointerDown(event: PointerEvent): void {
  if (!data.value || status.value === 'verifying' || status.value === 'ok') return
  const target = event.currentTarget as HTMLElement
  target.setPointerCapture(event.pointerId)
  dragging.value = true
  startX = event.clientX - sliderX.value
  if (status.value === 'fail') status.value = 'idle'
}

function onPointerMove(event: PointerEvent): void {
  if (!dragging.value || !data.value) return
  const next = Math.max(0, Math.min(maxX.value, event.clientX - startX))
  currentX = next
  sliderX.value = next
}

async function onPointerUp(): Promise<void> {
  if (!dragging.value || !data.value) return
  dragging.value = false
  status.value = 'verifying'
  try {
    const res = await verifySliderCaptcha({
      captchaId: data.value.captchaId,
      x: Math.round(currentX),
    })
    status.value = 'ok'
    setTimeout(() => {
      emit('verified', res.ticket)
      emit('update:modelValue', false)
    }, 250)
  } catch (err) {
    status.value = 'fail'
    const code = (err as { code?: number }).code
    if (code === 42900) {
      ElMessage.error(contentFlowErrorText(err, '验证失败次数过多，请稍后再试'))
      setTimeout(() => void load(), 1500)
    } else {
      setTimeout(() => void load(), 600)
    }
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) void load()
  },
)

onBeforeUnmount(() => {
  dragging.value = false
})
</script>

<template>
  <el-dialog
    :model-value="modelValue"
    :title="title || '安全验证'"
    width="420px"
    append-to-body
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="captcha-body">
      <div v-if="loading" class="captcha-state">加载中…</div>
      <div v-else-if="loadErr" class="captcha-state">
        <p class="captcha-error">{{ loadErr }}</p>
        <el-button :icon="Refresh" @click="load">重试</el-button>
      </div>
      <div v-else-if="data" class="captcha-stage" :style="{ width: `${data.width}px` }">
        <div class="captcha-image" :style="{ width: `${data.width}px`, height: `${data.height}px` }">
          <img :src="data.bg" alt="验证码背景" :width="data.width" :height="data.height" draggable="false" />
          <img
            :src="data.puzzle"
            alt="拼图"
            draggable="false"
            class="captcha-piece"
            :style="{
              left: `${sliderX}px`,
              top: `${data.y}px`,
              width: `${data.pieceSize}px`,
              height: `${data.height}px`,
            }"
          />
          <button type="button" class="captcha-refresh" title="换一张" @click="load">
            <el-icon><Refresh /></el-icon>
          </button>
          <div v-if="status === 'ok'" class="captcha-ok">
            <el-icon><CircleCheck /></el-icon>
          </div>
          <div v-if="status === 'fail'" class="captcha-fail">验证失败，请重试</div>
        </div>
        <div class="captcha-track" :class="{ 'is-ok': status === 'ok', 'is-fail': status === 'fail' }">
          <span class="captcha-hint">{{ status === 'ok' ? '验证通过' : '向右拖动滑块完成拼图' }}</span>
          <div
            class="captcha-handle"
            :class="{ 'is-ok': status === 'ok' }"
            :style="{ left: `${sliderX}px`, width: `${handleWidth}px` }"
            @pointerdown="onPointerDown"
            @pointermove="onPointerMove"
            @pointerup="onPointerUp"
            @pointercancel="dragging = false"
          >
            {{ status === 'ok' ? '✓' : '→' }}
          </div>
        </div>
      </div>
    </div>
  </el-dialog>
</template>

<style scoped>
.captcha-body {
  display: flex;
  justify-content: center;
  min-height: 180px;
}

.captcha-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-3);
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.captcha-error {
  margin: 0;
  color: var(--red);
}

.captcha-stage {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.captcha-image {
  position: relative;
  overflow: hidden;
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  background: var(--panel-2);
}

.captcha-image > img:first-child {
  display: block;
  width: 100%;
  height: 100%;
}

.captcha-piece {
  position: absolute;
  pointer-events: none;
}

.captcha-refresh {
  position: absolute;
  top: 6px;
  right: 6px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 4px;
  color: var(--on-primary);
  background: var(--scrim);
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.captcha-ok {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--green);
  font-size: 40px;
  background: var(--green-soft);
}

.captcha-fail {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  padding: 3px 0;
  color: var(--on-primary);
  font-size: var(--font-size-2xs);
  text-align: center;
  background: var(--red);
}

.captcha-track {
  position: relative;
  height: 44px;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  user-select: none;
}

.captcha-track.is-ok {
  border-color: var(--green);
  background: var(--green-soft);
}

.captcha-track.is-fail {
  border-color: var(--red);
  background: var(--red-soft);
}

.captcha-hint {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--muted);
  font-size: var(--font-size-xs);
  pointer-events: none;
}

.captcha-handle {
  position: absolute;
  top: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  height: 100%;
  color: var(--primary);
  background: var(--panel);
  border: 1px solid var(--primary);
  border-radius: var(--radius-sm);
  cursor: grab;
  touch-action: none;
  box-shadow: var(--shadow-card);
}

.captcha-handle.is-ok {
  color: var(--green);
  border-color: var(--green);
}
</style>
