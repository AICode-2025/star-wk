<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { EditPen, FullScreen, MagicStick, Refresh } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  generateArticle,
  getGeneration,
  listChatModels,
  type ModelInfo,
} from '@/api/content-flow'
import { defaultGenConfig, toArticleRequest, type GenerationConfig } from './genConfig'
import ContentGenerationConfig from './components/ContentGenerationConfig.vue'
import ContentMarkdown from './components/ContentMarkdown.vue'
import ContentDocumentPreview from './components/ContentDocumentPreview.vue'

const config = ref<GenerationConfig>(defaultGenConfig('article'))
const models = ref<ModelInfo[]>([])
const modelsLoading = ref(false)
const modelsError = ref('')

const content = ref('')
const taskId = ref<string | null>(null)
const taskMixed = ref(false)
const genError = ref('')
const preview = ref<{ url: string; title: string } | null>(null)
let pollTimer: ReturnType<typeof setInterval> | null = null
let blobUrl: string | null = null

const busy = computed(() => taskId.value !== null)
const canGenerate = computed(() => config.value.prompt.trim().length > 0 && !busy.value)

async function loadModels(): Promise<void> {
  modelsLoading.value = true
  modelsError.value = ''
  try {
    models.value = await listChatModels()
    if (!config.value.modelKey && models.value[0]) {
      config.value = { ...config.value, modelKey: `${models.value[0].provider}|${models.value[0].model}` }
    }
  } catch (err) {
    modelsError.value = contentFlowErrorText(err, '加载模型列表失败')
  } finally {
    modelsLoading.value = false
  }
}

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
      const record = await getGeneration(id)
      if (record.status === 'completed') {
        content.value = record.content || ''
        taskId.value = null
        stopPolling()
        ElMessage.success('文章生成完成')
      } else if (record.status === 'failed') {
        genError.value = record.error_message || '生成失败'
        taskId.value = null
        stopPolling()
        ElMessage.error(genError.value)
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
  genError.value = ''
  content.value = ''
  const payload = await toArticleRequest(config.value)
  try {
    const res = await generateArticle(payload)
    taskMixed.value = !!config.value.mixed
    taskId.value = res.id
    ElMessage.success(
      config.value.mixed ? '图文混编生成中，正在配图…' : '文章生成中，可切换页面，稍后在内容库查看…',
    )
    startPolling(res.id)
  } catch (err) {
    genError.value = contentFlowErrorText(err, '提交失败')
    ElMessage.error(genError.value)
  }
}

function openPreview(): void {
  if (!content.value) return
  if (blobUrl) URL.revokeObjectURL(blobUrl)
  blobUrl = URL.createObjectURL(new Blob([content.value], { type: 'text/markdown;charset=utf-8' }))
  preview.value = { url: blobUrl, title: config.value.prompt.slice(0, 60) || '文章预览' }
}

function closePreview(): void {
  preview.value = null
  if (blobUrl) {
    URL.revokeObjectURL(blobUrl)
    blobUrl = null
  }
}

watch(
  () => config.value.prompt,
  (value) => {
    if (value.trim() && genError.value) genError.value = ''
  },
)

onMounted(() => {
  void loadModels()
})

onBeforeUnmount(() => {
  stopPolling()
  if (blobUrl) URL.revokeObjectURL(blobUrl)
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>文章生成</h1>
        <p class="sub">提交后台生成文章长文，可切换页面，完成后在内容库查看；可勾选「图文混编」让 AI 自动配图，支持创作大师风格与参考内容。</p>
      </div>
    </header>

    <el-alert v-if="modelsError" type="warning" :closable="false" show-icon>
      <template #title>
        <span>{{ modelsError }}</span>
        <el-button link type="primary" class="alert-retry" @click="loadModels">重试</el-button>
      </template>
    </el-alert>

    <div class="gen-layout">
      <section class="card config-card">
        <div v-loading="modelsLoading" class="config-inner">
          <ContentGenerationConfig v-model="config" type="article" :models="models" />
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

      <section class="card preview-card">
        <header class="preview-head">
          <div class="preview-title">
            <el-icon><EditPen /></el-icon>
            预览
            <span v-if="busy" class="content-badge tone-primary">
              {{ taskMixed ? '正在生成图文…' : '正在生成文章…' }}
            </span>
          </div>
          <el-button v-if="content" size="small" :icon="FullScreen" @click="openPreview">全屏</el-button>
        </header>

        <div class="preview-body">
          <div v-if="genError" class="content-state is-error">
            <span>{{ genError }}</span>
            <el-button size="small" :icon="Refresh" @click="handleGenerate">重试</el-button>
          </div>
          <div v-else-if="!content && busy" class="content-state">
            <el-icon class="is-loading state-spin"><EditPen /></el-icon>
            <p class="state-title">{{ taskMixed ? '正在生成图文…' : '正在生成文章…' }}</p>
            <p class="content-muted">
              {{ taskMixed ? '正文撰写 + 自动配图' : '可切换页面，完成后在「内容库」查看' }}
            </p>
          </div>
          <div v-else-if="!content" class="content-state">
            <el-icon class="state-icon"><EditPen /></el-icon>
            <p class="state-title">生成的文章将在此显示。</p>
            <p class="content-muted">填写提示词后点击「生成」，内容会在后台异步生成。</p>
          </div>
          <ContentMarkdown v-else :content="content" />
        </div>
      </section>
    </div>

    <ContentDocumentPreview
      v-if="preview"
      :url="preview.url"
      file-name="article.md"
      file-type="md"
      :title="preview.title"
      @close="closePreview"
    />
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.gen-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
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

.preview-card {
  display: flex;
  flex-direction: column;
  min-height: 560px;
  overflow: hidden;
}

.preview-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  padding: var(--space-4) var(--space-5);
  border-bottom: 1px solid var(--line-2);
}

.preview-title {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  color: var(--text-2);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.preview-body {
  flex: 1;
  padding: var(--space-5);
  overflow-y: auto;
  max-height: 72vh;
}

.state-spin {
  color: var(--primary);
  font-size: 32px;
}

.state-icon {
  color: var(--muted);
  font-size: 38px;
  opacity: 0.5;
}

.state-title {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

@media (max-width: 1000px) {
  .gen-layout {
    grid-template-columns: 1fr;
  }
}
</style>
