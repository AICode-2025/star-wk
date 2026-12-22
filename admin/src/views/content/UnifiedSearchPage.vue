<script setup lang="ts">
import { computed, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Document, Headset, Picture, Search, VideoCamera, View } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  downloadDocument,
  searchUnified,
  type UnifiedAudioResult,
  type UnifiedDocResult,
  type UnifiedImageResult,
  type UnifiedSearchResponse,
  type UnifiedVideoResult,
} from '@/api/content-flow'
import ContentDocumentPreview from './components/ContentDocumentPreview.vue'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'
import { fileTypeLabel } from './contentUtils'

type TabKey = 'all' | 'documents' | 'images' | 'audios' | 'videos'

const query = ref('')
const loading = ref(false)
const searched = ref(false)
const error = ref('')
const activeTab = ref<TabKey>('all')
const result = ref<UnifiedSearchResponse | null>(null)
const previewDoc = ref<{ url: string; fileName: string; fileType?: string; title?: string } | null>(null)
const previewDocLoadingId = ref('')
const mediaPreview = ref<{ items: MediaPreviewItem[]; startIndex: number } | null>(null)

const tabs = computed(() => [
  { key: 'all' as TabKey, label: '全部', count: totalCount.value },
  { key: 'documents' as TabKey, label: '文档', count: result.value?.documents.length ?? 0 },
  { key: 'images' as TabKey, label: '图片', count: result.value?.images.length ?? 0 },
  { key: 'audios' as TabKey, label: '音频', count: result.value?.audios.length ?? 0 },
  { key: 'videos' as TabKey, label: '视频', count: result.value?.videos.length ?? 0 },
])

const totalCount = computed(() => {
  const r = result.value
  if (!r) return 0
  return r.documents.length + r.images.length + r.audios.length + r.videos.length
})

const hasQuery = computed(() => query.value.trim().length > 0)
const isEmpty = computed(() => searched.value && !loading.value && !error.value && totalCount.value === 0)

function isTabEmpty(tab: TabKey): boolean {
  const r = result.value
  if (!r) return true
  if (tab === 'documents') return r.documents.length === 0
  if (tab === 'images') return r.images.length === 0
  if (tab === 'audios') return r.audios.length === 0
  if (tab === 'videos') return r.videos.length === 0
  return totalCount.value === 0
}

async function runSearch(): Promise<void> {
  const text = query.value.trim()
  if (!text) return
  loading.value = true
  error.value = ''
  searched.value = true
  activeTab.value = 'all'
  try {
    result.value = await searchUnified({ query: text, top_k: 10 })
  } catch (err) {
    error.value = contentFlowErrorText(err, '统一检索失败，请稍后重试')
    result.value = null
  } finally {
    loading.value = false
  }
}

function scoreText(score: number | undefined): string {
  if (score === undefined || !Number.isFinite(score)) return '—'
  return score.toFixed(3)
}

async function openDocumentPreview(doc: UnifiedDocResult): Promise<void> {
  if (previewDocLoadingId.value) return
  previewDocLoadingId.value = doc.id
  try {
    const res = await downloadDocument(doc.id)
    if (!res.url) {
      ElMessage.error('未获取到文档预览地址')
      return
    }
    previewDoc.value = {
      url: res.url,
      fileName: doc.file_name,
      fileType: doc.file_type,
      title: doc.title,
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '获取文档预览地址失败'))
  } finally {
    previewDocLoadingId.value = ''
  }
}

function openImage(index: number): void {
  const images = result.value?.images ?? []
  mediaPreview.value = {
    items: images.map((item) => ({ url: item.url, type: 'image', label: item.title })),
    startIndex: index,
  }
}

function openAudio(index: number): void {
  const audios = result.value?.audios ?? []
  mediaPreview.value = {
    items: audios.map((item) => ({ url: item.url, type: 'audio', label: item.title })),
    startIndex: index,
  }
}

function openVideo(index: number): void {
  const videos = result.value?.videos ?? []
  mediaPreview.value = {
    items: videos.map((item) => ({
      url: item.url,
      type: 'video',
      label: item.title,
      coverUrl: item.cover_url ?? undefined,
    })),
    startIndex: index,
  }
}

function docHighlights(doc: UnifiedDocResult): string[] {
  return doc.highlight_content?.length ? doc.highlight_content : []
}

function showSection(section: Exclude<TabKey, 'all'>): boolean {
  return activeTab.value === 'all' || activeTab.value === section
}
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>统一检索</h1>
        <p class="sub">一次检索文档、图片、音频、视频，快速定位知识库素材</p>
      </div>
    </header>

    <div class="card search-bar">
      <el-input
        v-model="query"
        size="large"
        clearable
        placeholder="输入关键词，检索文档 / 图片 / 音频 / 视频…（回车检索）"
        :prefix-icon="Search"
        @keyup.enter="runSearch"
      >
        <template #append>
          <el-button :loading="loading" :disabled="!hasQuery" @click="runSearch">搜索</el-button>
        </template>
      </el-input>
    </div>

    <div v-if="loading" class="card">
      <div class="result-loading">
        <el-skeleton :rows="6" animated />
      </div>
    </div>

    <el-alert v-else-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="runSearch">重试</el-button>
      </template>
    </el-alert>

    <div v-else-if="isEmpty" class="card">
      <div class="content-state">
        <el-empty description="没有找到相关内容，换个关键词试试" :image-size="80" />
      </div>
    </div>

    <template v-else-if="result">
      <div class="tab-row">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          type="button"
          class="tab-btn"
          :class="{ 'is-active': activeTab === tab.key }"
          @click="activeTab = tab.key"
        >
          {{ tab.label }}
          <span class="tab-count">{{ tab.count }}</span>
        </button>
      </div>

      <div v-if="isTabEmpty(activeTab)" class="card">
        <div class="content-state">
          <el-empty :description="`当前分类下没有结果`" :image-size="70" />
        </div>
      </div>

      <div v-else class="result-sections">
        <section v-if="showSection('documents') && result.documents.length > 0" class="result-section">
          <h2 class="section-head">
            <span class="section-icon"><el-icon><Document /></el-icon></span>
            文档 <span class="section-count">{{ result.documents.length }}</span>
          </h2>
          <div class="doc-list">
            <article v-for="doc in result.documents" :key="doc.chunk_id || doc.id" class="card doc-card">
              <div class="doc-head">
                <h3 class="doc-title">{{ doc.title || doc.file_name }}</h3>
                <span class="content-badge tone-primary">相关度 {{ scoreText(doc.score) }}</span>
                <span class="content-tag">{{ fileTypeLabel(doc.file_type) }}</span>
                <el-button
                  link
                  type="primary"
                  size="small"
                  :icon="View"
                  :loading="previewDocLoadingId === doc.id"
                  @click="openDocumentPreview(doc)"
                >
                  查看原文
                </el-button>
              </div>
              <p class="doc-meta">{{ doc.file_name }}</p>
              <p class="doc-content">{{ doc.content }}</p>
              <div v-if="docHighlights(doc).length > 0" class="doc-highlight">
                {{ docHighlights(doc)[0] }}
              </div>
            </article>
          </div>
        </section>

        <section v-if="showSection('images') && result.images.length > 0" class="result-section">
          <h2 class="section-head">
            <span class="section-icon"><el-icon><Picture /></el-icon></span>
            图片 <span class="section-count">{{ result.images.length }}</span>
          </h2>
          <div class="image-grid">
            <button
              v-for="(image, index) in result.images"
              :key="image.id"
              type="button"
              class="card image-card"
              @click="openImage(index)"
            >
              <img :src="image.url" :alt="image.title" class="image-thumb" />
              <div class="image-info">
                <span class="image-title">{{ image.title || '未命名图片' }}</span>
                <span v-if="image.score !== undefined" class="content-badge tone-emerald">
                  {{ scoreText(image.score) }}
                </span>
              </div>
            </button>
          </div>
        </section>

        <section v-if="showSection('audios') && result.audios.length > 0" class="result-section">
          <h2 class="section-head">
            <span class="section-icon"><el-icon><Headset /></el-icon></span>
            音频 <span class="section-count">{{ result.audios.length }}</span>
          </h2>
          <div class="media-list">
            <article v-for="(audio, index) in result.audios" :key="audio.id" class="card media-card">
              <div class="media-head">
                <span class="media-icon"><el-icon><Headset /></el-icon></span>
                <div class="media-main">
                  <h3 class="media-title">{{ audio.title || '未命名音频' }}</h3>
                  <p class="media-meta">{{ audio.created_at }}</p>
                </div>
                <el-button size="small" @click="openAudio(index)">播放</el-button>
              </div>
              <p v-if="audio.snippet || audio.transcript" class="media-text">
                {{ audio.snippet || audio.transcript }}
              </p>
            </article>
          </div>
        </section>

        <section v-if="showSection('videos') && result.videos.length > 0" class="result-section">
          <h2 class="section-head">
            <span class="section-icon"><el-icon><VideoCamera /></el-icon></span>
            视频 <span class="section-count">{{ result.videos.length }}</span>
          </h2>
          <div class="image-grid">
            <button
              v-for="(video, index) in result.videos"
              :key="video.id"
              type="button"
              class="card image-card"
              @click="openVideo(index)"
            >
              <div class="video-cover">
                <img v-if="video.cover_url" :src="video.cover_url" :alt="video.title" class="image-thumb" />
                <span v-else class="video-placeholder"><el-icon><VideoCamera /></el-icon></span>
                <span class="play-chip">▶ 播放</span>
              </div>
              <div class="image-info">
                <span class="image-title">{{ video.title || '未命名视频' }}</span>
                <span class="media-meta">{{ video.created_at }}</span>
              </div>
            </button>
          </div>
        </section>
      </div>
    </template>

    <div v-else class="card">
      <div class="content-state">
        <el-empty description="输入关键词，搜索知识库中的文档、图片、音频与视频" :image-size="80" />
      </div>
    </div>

    <ContentDocumentPreview
      v-if="previewDoc"
      :url="previewDoc.url"
      :file-name="previewDoc.fileName"
      :file-type="previewDoc.fileType"
      :title="previewDoc.title"
      @close="previewDoc = null"
    />
    <ContentMediaPreview
      v-if="mediaPreview"
      :items="mediaPreview.items"
      :start-index="mediaPreview.startIndex"
      @close="mediaPreview = null"
    />
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.search-bar {
  padding: var(--space-4) var(--space-5);
}

.result-loading {
  padding: var(--space-6);
}

.tab-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.tab-btn {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
  padding: 6px 14px;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.tab-btn:hover {
  border-color: var(--primary);
}

.tab-btn.is-active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.tab-count {
  padding: 0 6px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

.result-sections {
  display: flex;
  flex-direction: column;
  gap: var(--space-7);
}

.result-section {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.section-head {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.section-icon {
  display: grid;
  place-items: center;
  width: 28px;
  height: 28px;
  color: var(--primary-deep);
  font-size: 14px;
  background: var(--primary-soft);
  border-radius: var(--radius-md);
}

.section-count {
  color: var(--muted);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-normal);
}

.doc-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.doc-card {
  gap: var(--space-2);
  padding: var(--space-5);
}

.doc-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.doc-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.doc-meta {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.doc-content {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  line-height: 1.7;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.doc-highlight {
  padding: var(--space-3);
  color: var(--amber-deep);
  font-size: var(--font-size-xs);
  line-height: 1.6;
  background: var(--amber-soft);
  border-radius: var(--radius-sm);
  overflow-wrap: anywhere;
}

.image-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-4);
}

.image-card {
  padding: 0;
  overflow: hidden;
  text-align: left;
  cursor: pointer;
}

.image-card:hover {
  border-color: var(--primary);
}

.image-thumb {
  display: block;
  width: 100%;
  aspect-ratio: 4 / 3;
  object-fit: cover;
  background: var(--panel-2);
}

.video-cover {
  position: relative;
}

.video-placeholder {
  display: grid;
  place-items: center;
  width: 100%;
  aspect-ratio: 4 / 3;
  color: var(--line);
  font-size: 36px;
  background: var(--panel-2);
}

.play-chip {
  position: absolute;
  right: var(--space-2);
  bottom: var(--space-2);
  padding: 2px 8px;
  color: var(--on-primary);
  font-size: var(--font-size-2xs);
  background: color-mix(in srgb, var(--scrim) 60%, transparent);
  border-radius: var(--radius-pill);
}

.image-info {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
  padding: var(--space-3);
}

.image-title {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.media-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.media-card {
  gap: var(--space-3);
  padding: var(--space-4) var(--space-5);
}

.media-head {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.media-icon {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 34px;
  height: 34px;
  color: var(--primary-deep);
  font-size: 16px;
  background: var(--primary-soft);
  border-radius: var(--radius-md);
}

.media-main {
  flex: 1;
  min-width: 0;
}

.media-title {
  margin: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.media-meta {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.media-text {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  line-height: 1.6;
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

@media (max-width: 1100px) {
  .image-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 700px) {
  .image-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
