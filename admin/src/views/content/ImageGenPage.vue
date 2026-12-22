<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import {
  ArrowRight,
  CircleCheck,
  CircleClose,
  CopyDocument,
  Collection,
  Picture,
  Refresh,
  View,
  MagicStick,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  generateImage,
  getGeneration,
  type GeneratedContent,
} from '@/api/content-flow'
import { defaultGenConfig, toImageRequest, type GenerationConfig } from './genConfig'
import ContentGenerationConfig from './components/ContentGenerationConfig.vue'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'

type GenState = 'idle' | 'submitting' | 'polling' | 'done' | 'error'

const router = useRouter()
const config = ref<GenerationConfig>(defaultGenConfig('image'))
const genState = ref<GenState>('idle')
const recordId = ref<string | null>(null)
const record = ref<GeneratedContent | null>(null)
const previewUrl = ref<string | undefined>(undefined)
const errorMessage = ref('')
const showLightbox = ref(false)
const lightboxIndex = ref(0)
let pollTimer: ReturnType<typeof setInterval> | null = null

const busy = computed(() => genState.value === 'submitting' || genState.value === 'polling')
const canGenerate = computed(() => config.value.prompt.trim().length > 0 && !busy.value)
const images = computed<string[]>(() => {
  const media = (record.value?.media_urls ?? []).filter((url): url is string => Boolean(url))
  if (media.length > 0) return media
  return previewUrl.value ? [previewUrl.value] : []
})
const previewItems = computed<MediaPreviewItem[]>(() =>
  images.value.map((url) => ({ url, type: 'image', label: config.value.prompt })),
)

function stopPolling(): void {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
}

function startPolling(id: string): void {
  stopPolling()
  const tick = async (): Promise<void> => {
    try {
      const g = await getGeneration(id)
      record.value = g
      if (g.status === 'completed') {
        const url = g.file_path ?? g.thumbnail_path ?? undefined
        if (url) previewUrl.value = url
        genState.value = 'done'
        stopPolling()
        ElMessage.success('图片已生成')
      } else if (g.status === 'failed') {
        errorMessage.value = g.error_message || '图片生成失败'
        genState.value = 'error'
        stopPolling()
        ElMessage.error(errorMessage.value)
      }
    } catch {
      /* 瞬时错误静默重试 */
    }
  }
  void tick()
  pollTimer = setInterval(() => void tick(), 3000)
}

async function handleGenerate(): Promise<void> {
  if (!canGenerate.value) return
  genState.value = 'submitting'
  record.value = null
  recordId.value = null
  previewUrl.value = undefined
  errorMessage.value = ''
  try {
    const base = await toImageRequest(config.value)
    const data = (await generateImage({
      ...base,
      title: config.value.prompt.trim().slice(0, 100),
    })) as unknown as { id: string; status: string }
    recordId.value = data.id
    genState.value = 'polling'
    startPolling(data.id)
  } catch (err) {
    errorMessage.value = contentFlowErrorText(err, '图片生成失败')
    genState.value = 'error'
    ElMessage.error(errorMessage.value)
  }
}

function openLightbox(index = 0): void {
  if (images.value.length === 0) return
  lightboxIndex.value = index
  showLightbox.value = true
}

async function copyDescription(): Promise<void> {
  if (!record.value?.description) return
  try {
    await navigator.clipboard.writeText(record.value.description)
    ElMessage.success('文案已复制')
  } catch {
    ElMessage.warning('当前环境不支持自动复制，请手动选择文案复制')
  }
}

function goDetail(): void {
  if (recordId.value) void router.push(`/content-creation/generation/library/${recordId.value}`)
  else void router.push('/content-creation/generation/library')
}

onMounted(() => {
  /* 页面不预加载额外数据 */
})

onBeforeUnmount(() => {
  stopPolling()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>图文生成</h1>
        <p class="sub">描述画面生成单图或多图，可勾选「生成发布动态」打包成图文并自动配文案；支持参考图与创作大师。</p>
      </div>
    </header>

    <div class="gen-layout">
      <section class="card config-card">
        <div class="config-inner">
          <ContentGenerationConfig v-model="config" type="image" />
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
              <el-icon class="is-loading state-spin"><Picture /></el-icon>
              <p class="state-title">{{ genState === 'submitting' ? '正在提交任务…' : '图片生成中，请稍候…' }}</p>
              <p class="content-muted">
                {{ record?.status === 'generating' ? '渲染中' : genState === 'polling' ? '排队等候' : '上传参考图…' }}
              </p>
              <div class="progress-bar"><span class="progress-fill" /></div>
            </div>

            <template v-else-if="genState === 'done' && previewUrl">
              <span class="done-badge">
                <el-icon><CircleCheck /></el-icon>
                {{ images.length > 1 ? `已生成 ${images.length} 张` : '已生成' }}
              </span>
              <button type="button" class="preview-img-btn" @click="openLightbox(0)">
                <img :src="previewUrl" :alt="config.prompt" class="preview-img" />
              </button>
            </template>

            <div v-else-if="genState === 'error'" class="content-state is-error">
              <el-icon class="state-icon"><CircleClose /></el-icon>
              <p class="state-title">{{ errorMessage || '生成失败，请重试' }}</p>
              <el-button size="small" :icon="Refresh" @click="handleGenerate">重试</el-button>
            </div>

            <div v-else class="content-state">
              <el-icon class="state-icon"><Picture /></el-icon>
              <p class="state-title">填写提示词后点击「生成」</p>
              <p class="content-muted">生成结果会在此处展示，支持多图轮播预览。</p>
            </div>
          </div>

          <div v-if="genState === 'done' && images.length > 1" class="thumb-strip">
            <button
              v-for="(url, index) in images"
              :key="url"
              type="button"
              class="thumb-btn"
              @click="openLightbox(index)"
            >
              <img :src="url" :alt="`${config.prompt} ${index + 1}`" class="thumb-img" />
            </button>
          </div>

          <div class="preview-actions">
            <div v-if="genState === 'done' && record?.description" class="desc-box">
              <div class="desc-head">
                <span class="desc-title">{{ record.layout === 'dynamic' ? '发布文案（图文动态）' : '发布文案' }}</span>
                <el-button link type="primary" size="small" :icon="CopyDocument" @click="copyDescription">复制</el-button>
              </div>
              <p class="desc-text">{{ record.description }}</p>
              <div v-if="(record.tags ?? []).length > 0" class="tag-row">
                <span v-for="tag in record.tags ?? []" :key="tag" class="content-tag">#{{ tag }}</span>
              </div>
            </div>

            <el-button v-if="genState === 'done' && previewUrl" :icon="View" class="full-btn" @click="openLightbox(0)">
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
      v-if="showLightbox"
      :items="previewItems"
      :start-index="lightboxIndex"
      @close="showLightbox = false"
    />
  </section>
</template>

<style scoped>
.gen-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 380px;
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
  aspect-ratio: 1 / 1;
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

.progress-bar {
  width: 160px;
  height: 4px;
  overflow: hidden;
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

.progress-fill {
  display: block;
  width: 45%;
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

.done-badge {
  position: absolute;
  top: var(--space-3);
  left: var(--space-3);
  z-index: 1;
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 9px;
  color: var(--green-deep);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  background: var(--green-soft);
  border-radius: var(--radius-pill);
}

.preview-img-btn {
  display: block;
  width: 100%;
  height: 100%;
  padding: 0;
  background: transparent;
  border: 0;
  cursor: pointer;
}

.preview-img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.thumb-strip {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
  padding: var(--space-3);
  border-top: 1px solid var(--line-2);
}

.thumb-btn {
  width: 54px;
  height: 54px;
  padding: 0;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.thumb-btn:hover {
  border-color: var(--primary);
}

.thumb-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.preview-actions {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-3);
  border-top: 1px solid var(--line-2);
}

.desc-box {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-3);
  background: var(--green-soft);
  border: 1px solid var(--green);
  border-radius: var(--radius-sm);
}

.desc-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
}

.desc-title {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.desc-text {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  line-height: 1.6;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.tag-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-1);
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
