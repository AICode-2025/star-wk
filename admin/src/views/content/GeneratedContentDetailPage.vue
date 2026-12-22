<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  ArrowLeft,
  CopyDocument,
  Delete,
  Download,
  Document,
  FullScreen,
  InfoFilled,
  Picture,
  Refresh,
  VideoCamera,
  View,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  deleteGeneration,
  exportGeneration,
  fetchContentBlob,
  getGeneration,
  getSkill,
  type GeneratedContent,
  type ReferenceConfig,
} from '@/api/content-flow'
import {
  GENERATION_STATUS_LABEL,
  GENERATION_TYPE_LABEL,
  generationStatusTone,
  modelLabelByType,
} from './contentUtils'
import ContentDocumentPreview from './components/ContentDocumentPreview.vue'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'
import ContentMarkdown from './components/ContentMarkdown.vue'

const route = useRoute()
const router = useRouter()
const itemId = computed(() => String(route.params.id || ''))

const item = ref<GeneratedContent | null>(null)
const loading = ref(true)
const loaded = ref(false)
const error = ref('')
const skillName = ref<string | null>(null)
const exporting = ref<'pdf' | 'docx' | null>(null)
const downloading = ref(false)
const deleting = ref(false)
const showLightbox = ref(false)
const lightboxIndex = ref(0)
const showRefPreview = ref(false)
const articlePreview = ref<{ url: string; title: string } | null>(null)
let blobUrl: string | null = null
let pollTimer: ReturnType<typeof setInterval> | null = null

const publishLabel: Record<string, string> = { draft: '草稿', ready: '待发布', published: '已发布' }

const typeTone = computed(() => {
  if (item.value?.type === 'article') return 'tone-sky'
  if (item.value?.type === 'image') return 'tone-emerald'
  return 'tone-rose'
})
const statusTone = computed(() => (item.value ? generationStatusTone(item.value.status) : 'tone-muted'))
const isProcessing = computed(
  () => item.value?.status === 'pending' || item.value?.status === 'generating',
)
const isArticle = computed(() => item.value?.type === 'article')
const isImage = computed(() => item.value?.type === 'image')
const isVideo = computed(() => item.value?.type === 'video')

const params = computed(() => (item.value?.parameters ?? {}) as Record<string, unknown>)
const skillId = computed(() => params.value.skill_id as string | undefined)
const brandInfo = computed(() => params.value.brand_info as string | undefined)
const templateLabel = computed(() => params.value.template_label as string | undefined)
const size = computed(() => params.value.size as string | undefined)
const resolution = computed(() => params.value.resolution as string | undefined)
const duration = computed(() => params.value.duration as number | undefined)
const refImageUrl = computed(() => params.value.image_url as string | undefined)

const referenceText = computed(() => describeReference(params.value.reference as ReferenceConfig | undefined))
const layoutLabel = computed(() => {
  if (item.value?.layout === 'mixed') return '图文混编'
  if (item.value?.layout === 'dynamic') return '图文动态'
  return null
})
const imageList = computed<string[]>(() => {
  const media = (item.value?.media_urls ?? []).filter((url): url is string => Boolean(url))
  if (media.length > 0) return media
  return item.value?.file_path ? [item.value.file_path] : []
})
const imagePreviewItems = computed<MediaPreviewItem[]>(() =>
  imageList.value.map((url) => ({ url, type: 'image', label: item.value?.title ?? undefined })),
)
const hasAnyParam = computed(
  () =>
    Boolean(item.value?.model_provider) ||
    Boolean(item.value?.model_name) ||
    Boolean(size.value) ||
    Boolean(resolution.value) ||
    duration.value !== undefined ||
    Boolean(templateLabel.value) ||
    Boolean(skillId.value),
)

function describeReference(ref: ReferenceConfig | undefined): string | null {
  if (!ref || !ref.mode) return null
  if (ref.mode === 'auto') return '检索知识库（参考企业档案，文章按需检索文档）'
  if (ref.mode === 'none') return '不参考任何内容'
  const dims: [keyof ReferenceConfig, string][] = [
    ['company_ids', '公司'],
    ['brand_ids', '品牌'],
    ['product_ids', '产品'],
    ['customer_ids', '客户'],
    ['case_ids', '案例'],
    ['document_ids', '文档'],
  ]
  const parts = dims
    .map(([key, label]) => {
      const value = ref[key]
      return Array.isArray(value) && value.length ? `${label}×${value.length}` : null
    })
    .filter(Boolean)
  return parts.length ? `自定义：${parts.join('、')}` : '自定义（未选内容）'
}

function stopPolling(): void {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
}

async function load(silent = false): Promise<void> {
  if (!itemId.value) {
    error.value = '缺少内容 ID'
    loading.value = false
    return
  }
  if (!silent) {
    loading.value = true
    error.value = ''
  }
  try {
    const data = await getGeneration(itemId.value)
    item.value = data
    loaded.value = true
    schedulePolling()
  } catch (err) {
    if (!silent) error.value = contentFlowErrorText(err, '加载详情失败')
  } finally {
    if (!silent) loading.value = false
  }
}

function schedulePolling(): void {
  stopPolling()
  if (!isProcessing.value) return
  pollTimer = setInterval(async () => {
    try {
      const data = await getGeneration(itemId.value)
      const prevStatus = item.value?.status
      item.value = data
      if (data.status === 'completed' && prevStatus !== 'completed') {
        ElMessage.success('生成完成')
      } else if (data.status === 'failed' && prevStatus !== 'failed') {
        ElMessage.error(data.error_message || '生成失败')
      }
      if (data.status !== 'pending' && data.status !== 'generating') stopPolling()
    } catch {
      /* 静默重试 */
    }
  }, 4000)
}

async function loadSkillName(id: string): Promise<void> {
  try {
    const skill = await getSkill(id)
    skillName.value = skill?.name ?? null
  } catch {
    skillName.value = null
  }
}

function clearArticlePreview(): void {
  if (blobUrl) {
    URL.revokeObjectURL(blobUrl)
    blobUrl = null
  }
  articlePreview.value = null
}

function openArticlePreview(): void {
  if (!item.value?.content) return
  clearArticlePreview()
  blobUrl = URL.createObjectURL(new Blob([item.value.content], { type: 'text/markdown;charset=utf-8' }))
  articlePreview.value = {
    url: blobUrl,
    title: item.value.title || item.value.prompt?.slice(0, 60) || '文章预览',
  }
}

async function copyText(text: string | null | undefined, success: string): Promise<void> {
  if (!text) return
  try {
    await navigator.clipboard.writeText(text)
    ElMessage.success(success)
  } catch {
    ElMessage.warning('当前环境不支持自动复制，请手动选择内容复制')
  }
}

function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
  URL.revokeObjectURL(url)
}

async function handleExport(format: 'pdf' | 'docx'): Promise<void> {
  if (!item.value || exporting.value) return
  exporting.value = format
  try {
    const blob = await exportGeneration(item.value.id, format)
    const base = (item.value.title || `${item.value.type}-${item.value.id}`).replace(/[\\/:*?"<>|]/g, '_').slice(0, 60)
    saveBlob(blob, `${base}.${format}`)
    ElMessage.success(format === 'pdf' ? 'PDF 已下载' : 'Word 文档已下载')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '导出失败，请稍后重试'))
  } finally {
    exporting.value = null
  }
}

async function handleDownload(): Promise<void> {
  if (!item.value?.file_path || downloading.value) return
  downloading.value = true
  try {
    const blob = await fetchContentBlob(item.value.file_path)
    const ext = item.value.file_path.split('.').pop()?.split('?')[0] || 'bin'
    const base = (item.value.title || `${item.value.type}-${item.value.id}`).replace(/[\\/:*?"<>|]/g, '_')
    saveBlob(blob, `${base}.${ext}`)
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '下载失败，请检查网络或稍后重试'))
  } finally {
    downloading.value = false
  }
}

async function handleDelete(): Promise<void> {
  if (!item.value || deleting.value) return
  try {
    await ElMessageBox.confirm('确定永久删除此生成记录？此操作不可恢复。', '删除确认', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
  } catch {
    return
  }
  deleting.value = true
  try {
    await deleteGeneration(item.value.id)
    ElMessage.success('已删除')
    void router.replace('/content-creation/generation/library')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败'))
  } finally {
    deleting.value = false
  }
}

watch(skillId, (id) => {
  if (id) void loadSkillName(id)
  else skillName.value = null
})

watch(itemId, () => {
  stopPolling()
  item.value = null
  loaded.value = false
  skillName.value = null
  void load()
})

onMounted(() => {
  void load()
})

onBeforeUnmount(() => {
  stopPolling()
  clearArticlePreview()
})
</script>

<template>
  <section class="page">
    <button type="button" class="back-btn" @click="router.push('/content-creation/generation/library')">
      <el-icon><ArrowLeft /></el-icon>
      返回内容库
    </button>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load()">重试</el-button>
      </template>
    </el-alert>

    <div v-if="loading && !loaded" class="card detail-loading">
      <el-skeleton :rows="8" animated />
    </div>

    <div v-else-if="!item" class="card">
      <div class="content-state">
        <el-empty description="记录不存在" :image-size="80">
          <el-button @click="router.push('/content-creation/generation/library')">返回内容库</el-button>
        </el-empty>
      </div>
    </div>

    <template v-else>
      <header class="detail-head">
        <div class="head-main">
          <span class="type-icon" :class="typeTone">
            <el-icon><component :is="isArticle ? Document : isImage ? Picture : VideoCamera" /></el-icon>
          </span>
          <div class="head-text">
            <div class="head-badges">
              <span class="content-badge" :class="typeTone">{{ GENERATION_TYPE_LABEL[item.type] }}</span>
              <span v-if="layoutLabel" class="content-badge tone-primary">{{ layoutLabel }}</span>
              <span class="content-badge" :class="statusTone">
                <el-icon v-if="isProcessing" class="is-loading"><Refresh /></el-icon>
                {{ GENERATION_STATUS_LABEL[item.status] ?? item.status }}
              </span>
              <span class="content-badge tone-muted">{{ publishLabel[item.publish_status] ?? item.publish_status }}</span>
            </div>
            <h1>{{ item.title || item.prompt?.slice(0, 80) || '无标题' }}</h1>
          </div>
        </div>
        <div class="head-actions">
          <template v-if="isArticle && item.content">
            <el-button size="small" :loading="exporting === 'pdf'" @click="handleExport('pdf')">导出 PDF</el-button>
            <el-button size="small" :loading="exporting === 'docx'" @click="handleExport('docx')">导出 Word</el-button>
            <el-button size="small" :icon="FullScreen" @click="openArticlePreview">预览文章</el-button>
          </template>
          <el-button v-if="(isImage || isVideo) && item.file_path" size="small" :icon="View" @click="showLightbox = true">
            {{ isImage ? '预览图片' : '播放视频' }}
          </el-button>
          <el-button v-if="item.file_path" size="small" :icon="Download" :loading="downloading" @click="handleDownload">
            下载
          </el-button>
          <el-button size="small" type="danger" plain :icon="Delete" :loading="deleting" @click="handleDelete">删除</el-button>
        </div>
      </header>

      <div class="detail-grid">
        <div class="detail-main">
          <div v-if="isProcessing" class="card generating-card">
            <el-icon class="is-loading gen-spin"><Refresh /></el-icon>
            <h2>{{ item.status === 'pending' ? '已加入队列，等待处理' : `正在生成${GENERATION_TYPE_LABEL[item.type]}` }}</h2>
            <p class="content-muted">生成完成后会自动在下方展示，页面每 4 秒自动刷新。</p>
            <div class="gen-progress"><span /></div>
          </div>

          <div v-if="isImage && imageList.length > 0" class="card media-card">
            <button v-if="imageList.length === 1" type="button" class="single-img-btn" @click="showLightbox = true; lightboxIndex = 0">
              <img :src="imageList[0]" :alt="item.title ?? ''" class="single-img" />
            </button>
            <div v-else class="multi-grid">
              <button
                v-for="(url, index) in imageList"
                :key="url"
                type="button"
                class="multi-btn"
                @click="showLightbox = true; lightboxIndex = index"
              >
                <img :src="url" :alt="`${item.title ?? ''} ${index + 1}`" class="multi-img" />
              </button>
            </div>
            <div class="media-foot">
              <span>{{ imageList.length > 1 ? `共 ${imageList.length} 张 · 点击查看大图` : '点击图片可全屏预览' }} · 尺寸：{{ size ?? '—' }}</span>
            </div>
          </div>

          <div v-if="isVideo" class="card media-card">
            <div v-if="item.file_path" class="video-stage">
              <video :src="item.file_path" :poster="item.thumbnail_path ?? undefined" class="video-el" controls preload="metadata" />
            </div>
            <div v-else class="content-state">
              <el-icon class="state-icon"><VideoCamera /></el-icon>
              <span>暂无视频文件</span>
            </div>
            <div class="media-foot">
              <span>
                <template v-if="resolution">分辨率：{{ resolution }} </template>
                <template v-if="duration"> 时长：{{ duration }}s</template>
                <template v-if="!resolution && !duration">—</template>
              </span>
              <el-button v-if="item.file_path" link type="primary" size="small" @click="showLightbox = true">全屏播放</el-button>
            </div>
          </div>

          <div v-if="isArticle && item.content" class="card article-card">
            <div class="card-head-row">
              <span class="content-section-title">文章内容</span>
              <div class="head-tools">
                <el-button link type="primary" size="small" :icon="CopyDocument" @click="copyText(item.content, '文章内容已复制')">
                  复制
                </el-button>
                <el-button link type="primary" size="small" :icon="FullScreen" @click="openArticlePreview">全屏预览</el-button>
              </div>
            </div>
            <div class="article-body">
              <ContentMarkdown :content="item.content" />
            </div>
          </div>

          <div v-if="item.description" class="card desc-card">
            <div class="card-head-row">
              <span class="content-section-title">
                分发资料
                <span v-if="layoutLabel" class="content-badge tone-primary">{{ layoutLabel }}</span>
              </span>
              <el-button link type="primary" size="small" :icon="CopyDocument" @click="copyText(item.description, '文案已复制')">
                复制
              </el-button>
            </div>
            <p class="desc-text">{{ item.description }}</p>
            <div v-if="(item.tags ?? []).length > 0" class="tag-row">
              <span v-for="tag in item.tags ?? []" :key="tag" class="content-tag">#{{ tag }}</span>
            </div>
          </div>

          <div v-if="item.prompt" class="card prompt-card">
            <div class="card-head-row">
              <span class="content-section-title"><el-icon><InfoFilled /></el-icon> 使用的提示词</span>
            </div>
            <p class="prompt-text">{{ item.prompt }}</p>
          </div>

          <div v-if="item.status === 'failed' && item.error_message" class="fail-card">
            <p class="fail-title">生成失败原因</p>
            <p class="fail-text">{{ item.error_message }}</p>
          </div>
        </div>

        <aside class="detail-side">
          <div class="card side-card">
            <h2 class="side-title">生成参数</h2>
            <div class="param-tags">
              <span v-if="item.model_name || item.model_provider" class="param-tag">
                模型: {{ item.model_name || modelLabelByType(item.type, item.model_provider) }}
              </span>
              <span v-if="size" class="param-tag">尺寸: {{ size }}</span>
              <span v-if="resolution" class="param-tag">分辨率: {{ resolution }}</span>
              <span v-if="duration !== undefined" class="param-tag">时长: {{ duration }}s</span>
              <span v-if="templateLabel" class="param-tag">模板: {{ templateLabel }}</span>
              <span v-if="refImageUrl" class="param-tag">参考图: 已使用</span>
              <span v-if="skillId && skillName" class="param-tag">创作大师: {{ skillName }}</span>
            </div>
            <p v-if="!hasAnyParam" class="content-muted">暂无参数记录</p>
          </div>

          <div v-if="referenceText || brandInfo" class="card side-card">
            <h2 class="side-title">{{ referenceText ? '参考内容' : '品牌信息' }}</h2>
            <p class="side-text">{{ referenceText || brandInfo }}</p>
          </div>

          <div v-if="refImageUrl" class="card side-card">
            <h2 class="side-title">参考图</h2>
            <button type="button" class="ref-btn" @click="showRefPreview = true">
              <img :src="refImageUrl" alt="参考图" class="ref-img" />
            </button>
          </div>

          <div class="card side-card">
            <h2 class="side-title">记录信息</h2>
            <dl class="info-list">
              <div class="info-row">
                <dt>创建时间</dt>
                <dd>{{ item.created_at }}</dd>
              </div>
              <div class="info-row">
                <dt>更新时间</dt>
                <dd>{{ item.updated_at }}</dd>
              </div>
              <div class="info-row">
                <dt>发布状态</dt>
                <dd>{{ publishLabel[item.publish_status] ?? item.publish_status }}</dd>
              </div>
              <div class="info-row">
                <dt>内容 ID</dt>
                <dd class="content-mono id-text">{{ item.id }}</dd>
              </div>
            </dl>
          </div>
        </aside>
      </div>

      <ContentDocumentPreview
        v-if="articlePreview"
        :url="articlePreview.url"
        file-name="article.md"
        file-type="md"
        :title="articlePreview.title"
        @close="clearArticlePreview"
      />
      <ContentMediaPreview
        v-if="showLightbox && isImage && imagePreviewItems.length > 0"
        :items="imagePreviewItems"
        :start-index="lightboxIndex"
        @close="showLightbox = false"
      />
      <ContentMediaPreview
        v-if="showLightbox && isVideo && item.file_path"
        :items="[{ url: item.file_path, type: 'video', label: item.title ?? item.prompt ?? undefined, coverUrl: item.thumbnail_path ?? undefined }]"
        :start-index="0"
        @close="showLightbox = false"
      />
      <ContentMediaPreview
        v-if="showRefPreview && refImageUrl"
        :items="[{ url: refImageUrl, type: 'image', label: '参考图' }]"
        :start-index="0"
        @close="showRefPreview = false"
      />
    </template>
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.back-btn {
  display: inline-flex;
  align-items: center;
  align-self: flex-start;
  gap: var(--space-1);
  padding: 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.back-btn:hover {
  color: var(--primary-deep);
}

.detail-loading {
  padding: var(--space-6);
}

.detail-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.head-main {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
  min-width: 0;
}

.type-icon {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 40px;
  height: 40px;
  font-size: 18px;
  border-radius: var(--radius-md);
}

.type-icon.tone-sky {
  color: var(--primary-deep);
  background: var(--blue-soft);
}

.type-icon.tone-emerald {
  color: var(--green-deep);
  background: var(--green-soft);
}

.type-icon.tone-rose {
  color: var(--red);
  background: var(--red-soft);
}

.head-text {
  min-width: 0;
}

.head-badges {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  margin-bottom: var(--space-1);
}

.head-text h1 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-xl);
  font-weight: var(--font-weight-strong);
  line-height: 1.35;
  overflow-wrap: anywhere;
}

.head-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.detail-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: var(--space-6);
  align-items: start;
}

.detail-main,
.detail-side {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.generating-card {
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-10) var(--space-6);
  text-align: center;
}

.gen-spin {
  color: var(--primary);
  font-size: 36px;
}

.generating-card h2 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
}

.gen-progress {
  width: 220px;
  height: 5px;
  overflow: hidden;
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

.gen-progress span {
  display: block;
  width: 40%;
  height: 100%;
  background: var(--primary);
  border-radius: var(--radius-pill);
  animation: slide 1.3s ease-in-out infinite;
}

@keyframes slide {
  0% {
    transform: translateX(-100%);
  }
  100% {
    transform: translateX(260%);
  }
}

.media-card {
  overflow: hidden;
}

.single-img-btn {
  display: block;
  width: 100%;
  padding: 0;
  background: var(--panel-2);
  border: 0;
  cursor: pointer;
}

.single-img {
  display: block;
  width: 100%;
  max-height: 480px;
  object-fit: contain;
}

.multi-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-1);
  padding: var(--space-1);
}

.multi-btn {
  aspect-ratio: 1 / 1;
  padding: 0;
  overflow: hidden;
  background: var(--panel-2);
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.multi-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.video-stage {
  background: var(--scrim);
}

.video-el {
  display: block;
  width: 100%;
  max-height: 420px;
}

.media-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  padding: var(--space-3) var(--space-4);
  color: var(--muted);
  font-size: var(--font-size-xs);
  border-top: 1px solid var(--line-2);
}

.article-card,
.desc-card,
.prompt-card {
  padding: var(--space-5);
}

.card-head-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  margin-bottom: var(--space-3);
}

.card-head-row .content-section-title {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
  font-size: var(--font-size-sm);
}

.head-tools {
  display: flex;
  align-items: center;
  gap: var(--space-1);
}

.article-body {
  max-height: 480px;
  overflow-y: auto;
}

.desc-text,
.prompt-text,
.side-text {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  line-height: 1.7;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.tag-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-1);
  margin-top: var(--space-3);
}

.fail-card {
  padding: var(--space-4);
  color: var(--red);
  background: var(--red-soft);
  border: 1px solid var(--red);
  border-radius: var(--radius);
}

.fail-title {
  margin: 0 0 var(--space-1);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.fail-text {
  margin: 0;
  font-size: var(--font-size-sm);
  line-height: 1.6;
  overflow-wrap: anywhere;
}

.side-card {
  gap: var(--space-3);
  padding: var(--space-5);
}

.side-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.param-tags {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.param-tag {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.ref-btn {
  display: block;
  width: 100%;
  padding: 0;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.ref-img {
  display: block;
  width: 100%;
  max-height: 130px;
  object-fit: cover;
}

.info-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  margin: 0;
}

.info-row dt {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.info-row dd {
  margin: 2px 0 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
}

.id-text {
  font-size: var(--font-size-xs);
  overflow-wrap: anywhere;
}

@media (max-width: 1000px) {
  .detail-grid {
    grid-template-columns: 1fr;
  }
}
</style>
