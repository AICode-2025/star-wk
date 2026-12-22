<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import {
  ArrowRight,
  CircleCheck,
  CircleClose,
  Collection,
  Refresh,
  VideoCamera,
  View,
  MagicStick,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  generateVideo,
  getContentTask,
  getGeneration,
  type ContentTask,
  type GeneratedContent,
} from '@/api/content-flow'
import { defaultGenConfig, toVideoRequest, type GenerationConfig } from './genConfig'
import ContentGenerationConfig from './components/ContentGenerationConfig.vue'
import ContentMediaPreview from './components/ContentMediaPreview.vue'

type GenState = 'idle' | 'submitting' | 'polling' | 'done' | 'error'

const router = useRouter()
const config = ref<GenerationConfig>(defaultGenConfig('video'))
const genState = ref<GenState>('idle')
const recordId = ref<string | null>(null)
const record = ref<GeneratedContent | null>(null)
const videoSrc = ref<string | undefined>(undefined)
const queueTaskId = ref<string | null>(null)
const queueTask = ref<ContentTask | null>(null)
const errorMessage = ref('')
const showLightbox = ref(false)
let pollTimer: ReturnType<typeof setInterval> | null = null
let taskTimer: ReturnType<typeof setInterval> | null = null

const busy = computed(() => genState.value === 'submitting' || genState.value === 'polling')
const canGenerate = computed(() => config.value.prompt.trim().length > 0 && !busy.value)
const progressPct = computed<number | undefined>(() => {
  if (queueTask.value?.progress !== null && queueTask.value?.progress !== undefined) {
    return Math.round(queueTask.value.progress)
  }
  return record.value?.status === 'generating' ? 55 : undefined
})

function videoUrlFromRecord(g: GeneratedContent): string | undefined {
  if (g.file_path) return g.file_path
  const params = g.parameters as Record<string, unknown> | null
  if (params && typeof params.remote_url === 'string') return params.remote_url
  return undefined
}

function stopTimers(): void {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
  if (taskTimer) {
    clearInterval(taskTimer)
    taskTimer = null
  }
}

function startTaskPolling(taskId: string): void {
  if (taskTimer) clearInterval(taskTimer)
  const tick = async (): Promise<void> => {
    try {
      const task = await getContentTask(taskId)
      queueTask.value = task
      if (task.status === 'completed') {
        const result = (task.result ?? {}) as Record<string, unknown>
        const url = result.video_url ?? result.url
        if (typeof url === 'string') {
          videoSrc.value = url
          genState.value = 'done'
          ElMessage.success('视频已生成')
        }
        if (taskTimer) {
          clearInterval(taskTimer)
          taskTimer = null
        }
        queueTaskId.value = null
      } else if (task.status === 'failed' || task.status === 'cancelled') {
        errorMessage.value = task.error_message || '视频生成失败'
        genState.value = 'error'
        if (taskTimer) {
          clearInterval(taskTimer)
          taskTimer = null
        }
        queueTaskId.value = null
      }
    } catch {
      /* 静默重试 */
    }
  }
  void tick()
  taskTimer = setInterval(() => void tick(), 4000)
}

function startGenerationPolling(id: string): void {
  if (pollTimer) clearInterval(pollTimer)
  const tick = async (): Promise<void> => {
    try {
      const g = await getGeneration(id)
      record.value = g
      const url = videoUrlFromRecord(g)
      if (url) videoSrc.value = url
      if (g.status === 'completed') {
        if (url) {
          genState.value = 'done'
          ElMessage.success('视频已生成')
        }
        if (pollTimer) {
          clearInterval(pollTimer)
          pollTimer = null
        }
      } else if (g.status === 'failed') {
        errorMessage.value = g.error_message || '视频生成失败'
        genState.value = 'error'
        if (pollTimer) {
          clearInterval(pollTimer)
          pollTimer = null
        }
        ElMessage.error(errorMessage.value)
      }
    } catch {
      /* 静默重试 */
    }
  }
  void tick()
  pollTimer = setInterval(() => void tick(), 5000)
}

async function handleGenerate(): Promise<void> {
  if (!canGenerate.value) return
  genState.value = 'submitting'
  record.value = null
  recordId.value = null
  videoSrc.value = undefined
  queueTask.value = null
  errorMessage.value = ''
  try {
    const base = await toVideoRequest(config.value)
    const res = (await generateVideo({
      ...base,
      title: config.value.prompt.trim().slice(0, 100),
    })) as unknown as { id: string; status: string; task_id?: string }
    recordId.value = res.id
    genState.value = 'polling'
    startGenerationPolling(res.id)
    if (typeof res.task_id === 'string') {
      queueTaskId.value = res.task_id
      startTaskPolling(res.task_id)
    }
  } catch (err) {
    errorMessage.value = contentFlowErrorText(err, '视频生成失败')
    genState.value = 'error'
    ElMessage.error(errorMessage.value)
  }
}

function goDetail(): void {
  if (recordId.value) void router.push(`/content-creation/generation/library/${recordId.value}`)
  else void router.push('/content-creation/generation/library')
}

onBeforeUnmount(() => {
  stopTimers()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>视频生成</h1>
        <p class="sub">文生视频 / 图生视频，可选首帧、尾帧参考图，支持创作大师与参考内容；后台异步生成，完成自动展示。</p>
      </div>
    </header>

    <div class="gen-layout">
      <section class="card config-card">
        <div class="config-inner">
          <ContentGenerationConfig v-model="config" type="video" />
          <el-button
            type="primary"
            size="large"
            class="gen-btn"
            :icon="MagicStick"
            :loading="busy"
            :disabled="!canGenerate"
            @click="handleGenerate"
          >
            {{ busy ? '生成中…' : '生成' }}
          </el-button>
        </div>
      </section>

      <aside class="preview-side">
        <div class="card preview-card">
          <div class="preview-stage">
            <div v-if="busy" class="content-state">
              <el-icon class="is-loading state-spin"><VideoCamera /></el-icon>
              <p class="state-title">{{ genState === 'submitting' ? '正在提交任务…' : '视频生成中，请稍候…' }}</p>
              <p v-if="record?.status" class="content-muted">
                {{ record.status === 'generating' ? '渲染中' : '排队等候' }}
              </p>
              <div class="progress-wrap">
                <div class="progress-bar">
                  <span
                    v-if="progressPct !== undefined"
                    class="progress-fill"
                    :style="{ width: `${progressPct}%` }"
                  />
                  <span v-else class="progress-indeterminate" />
                </div>
                <p v-if="progressPct !== undefined" class="progress-text">{{ progressPct }}%</p>
              </div>
            </div>

            <template v-else-if="genState === 'done'">
              <div v-if="videoSrc" class="done-stage">
                <video
                  v-if="!record?.thumbnail_path"
                  :src="videoSrc"
                  class="preview-video"
                  controls
                  preload="metadata"
                />
                <img v-else :src="record.thumbnail_path" alt="" class="preview-cover" @click="showLightbox = true" />
                <button type="button" class="play-overlay" title="全屏预览" @click="showLightbox = true">
                  <span class="play-circle">▶</span>
                </button>
              </div>
              <div v-else class="content-state">
                <el-icon class="is-loading state-spin"><CircleCheck /></el-icon>
                <p class="state-title">正在加载视频地址…</p>
              </div>
            </template>

            <div v-else-if="genState === 'error'" class="content-state is-error">
              <el-icon class="state-icon"><CircleClose /></el-icon>
              <p class="state-title">{{ errorMessage || '生成失败，请重试' }}</p>
              <el-button size="small" :icon="Refresh" @click="handleGenerate">重试</el-button>
            </div>

            <div v-else class="content-state">
              <el-icon class="state-icon"><VideoCamera /></el-icon>
              <p class="state-title">填写提示词后点击「生成」</p>
              <p class="content-muted">视频生成较耗算力，期间可离开页面，稍后在内容库查看。</p>
            </div>
          </div>

          <div class="preview-actions">
            <el-button v-if="genState === 'done' && videoSrc" :icon="View" class="full-btn" @click="showLightbox = true">
              全屏预览
            </el-button>
            <button type="button" class="detail-link" @click="goDetail">
              <span class="detail-label">
                <el-icon><Collection /></el-icon>
                查看详情
              </span>
              <el-icon><ArrowRight /></el-icon>
            </button>
          </div>
        </div>
      </aside>
    </div>

    <ContentMediaPreview
      v-if="showLightbox && videoSrc"
      :items="[{ url: videoSrc, type: 'video', label: config.prompt, coverUrl: record?.thumbnail_path ?? undefined }]"
      :start-index="0"
      @close="showLightbox = false"
    />
  </section>
</template>

<style scoped>
.gen-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 360px;
  gap: var(--space-6);
  align-items: start;
}

.config-card {
  padding: var(--space-5);
}

.config-inner {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.gen-btn {
  width: 100%;
}

.preview-side {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.preview-card {
  overflow: hidden;
}

.preview-stage {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 220px;
  background: var(--panel-2);
}

.state-spin {
  color: var(--primary);
  font-size: 34px;
}

.state-icon {
  color: var(--muted);
  font-size: 38px;
  opacity: 0.5;
}

.state-title {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.progress-wrap {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-2);
  width: 200px;
}

.progress-bar {
  width: 100%;
  height: 5px;
  overflow: hidden;
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

.progress-fill {
  display: block;
  height: 100%;
  background: var(--primary);
  border-radius: var(--radius-pill);
  transition: width 0.4s ease;
}

.progress-indeterminate {
  display: block;
  width: 55%;
  height: 100%;
  background: var(--primary);
  border-radius: var(--radius-pill);
  animation: pulse 1.2s ease-in-out infinite;
}

@keyframes pulse {
  0%,
  100% {
    opacity: 0.4;
  }
  50% {
    opacity: 1;
  }
}

.progress-text {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  font-variant-numeric: tabular-nums;
}

.done-stage {
  position: relative;
  width: 100%;
}

.preview-video,
.preview-cover {
  display: block;
  width: 100%;
  max-height: 320px;
  object-fit: cover;
  background: var(--scrim);
}

.preview-cover {
  cursor: pointer;
}

.play-overlay {
  position: absolute;
  inset: 0;
  display: grid;
  place-items: center;
  background: color-mix(in srgb, var(--scrim) 25%, transparent);
  border: 0;
  cursor: pointer;
}

.play-circle {
  display: grid;
  place-items: center;
  width: 52px;
  height: 52px;
  color: var(--on-primary);
  font-size: 20px;
  background: color-mix(in srgb, var(--primary) 85%, transparent);
  border-radius: 50%;
}

.preview-actions {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-3);
  border-top: 1px solid var(--line-2);
}

.full-btn {
  width: 100%;
}

.detail-link {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  padding: var(--space-3);
  color: var(--text-2);
  font-size: var(--font-size-sm);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.detail-link:hover {
  color: var(--primary-deep);
  border-color: var(--primary);
}

.detail-label {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
}

@media (max-width: 1000px) {
  .gen-layout {
    grid-template-columns: 1fr;
  }
}
</style>
