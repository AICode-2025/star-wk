<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Delete, Picture, Refresh, Search, Upload, View } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  deleteImageAsset,
  listImages,
  searchImages,
  uploadImageAsset,
  type ImageItem,
} from '@/api/content-flow'
import ContentBatchUpload from './components/ContentBatchUpload.vue'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'
import { formatContentBytes } from './contentUtils'

const pageSize = 24
const items = ref<ImageItem[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const sourceFilter = ref('')
const query = ref('')
const searchMode = ref(false)
const searchLoading = ref(false)
const searchError = ref('')
const searchResults = ref<ImageItem[]>([])
const uploadOpen = ref(false)
const preview = ref<{ items: MediaPreviewItem[]; startIndex: number } | null>(null)
const actionId = ref('')

const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize)))
const displayItems = computed(() => (searchMode.value ? searchResults.value : items.value))
const hasSearchQuery = computed(() => query.value.trim().length > 0)

function sourceLabel(source: string): string {
  const map: Record<string, string> = {
    generated: 'AI 生成',
    uploaded: '上传',
    extracted: '文档提取',
  }
  return map[source] ?? source
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const res = await listImages({
      page: page.value,
      page_size: pageSize,
      source: sourceFilter.value || undefined,
    })
    items.value = res.items
    total.value = res.total
    loaded.value = true
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载图片库失败')
  } finally {
    loading.value = false
  }
}

watch(sourceFilter, () => {
  page.value = 1
  if (!searchMode.value) void load()
})

async function runSearch(): Promise<void> {
  if (!hasSearchQuery.value) {
    exitSearch()
    return
  }
  searchLoading.value = true
  searchError.value = ''
  searchMode.value = true
  try {
    const res = await searchImages({ query: query.value.trim(), top_k: 24 })
    searchResults.value = res.results
  } catch (err) {
    searchError.value = contentFlowErrorText(err, '以图搜图失败，请稍后重试')
    searchResults.value = []
  } finally {
    searchLoading.value = false
  }
}

function exitSearch(): void {
  searchMode.value = false
  searchError.value = ''
  searchResults.value = []
  query.value = ''
}

function changePage(next: number): void {
  page.value = next
  void load()
}

function openPreview(item: ImageItem, index: number): void {
  preview.value = {
    items: displayItems.value.map((img) => ({
      url: img.file_path,
      type: 'image',
      label: img.title || img.file_name || '图片',
    })),
    startIndex: index,
  }
}

async function handleDelete(item: ImageItem): Promise<void> {
  if (actionId.value) return
  try {
    await ElMessageBox.confirm(
      `确定删除图片「${item.title || item.file_name || item.id}」吗？删除后无法恢复。`,
      '删除图片',
      { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  actionId.value = item.id
  try {
    await deleteImageAsset(item.id)
    ElMessage.success('图片已删除')
    if (searchMode.value) {
      searchResults.value = searchResults.value.filter((img) => img.id !== item.id)
    }
    await load()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败，请稍后重试'))
  } finally {
    actionId.value = ''
  }
}

function onUploadClose(): void {
  uploadOpen.value = false
  void load()
}

onMounted(() => {
  void load()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>图片库</h1>
        <p class="sub">管理 AI 生成与上传的图片素材，支持语义检索与复用</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
        <el-button type="primary" :icon="Upload" @click="uploadOpen = true">上传图片</el-button>
      </div>
    </header>

    <div class="filter-bar">
      <el-input
        v-model="query"
        placeholder="描述想找的图片内容，如：蓝天下的城市天际线…"
        clearable
        :prefix-icon="Search"
        class="search-input"
        @keyup.enter="runSearch"
      >
        <template #append>
          <el-button :loading="searchLoading" @click="runSearch">以文搜图</el-button>
        </template>
      </el-input>
      <el-select v-model="sourceFilter" placeholder="全部来源" clearable class="filter-select" :disabled="searchMode">
        <el-option label="全部来源" value="" />
        <el-option label="AI 生成" value="generated" />
        <el-option label="上传" value="uploaded" />
        <el-option label="文档提取" value="extracted" />
      </el-select>
      <el-button v-if="searchMode" @click="exitSearch">退出搜索</el-button>
      <span class="content-muted">
        {{ searchMode ? `搜索到 ${searchResults.length} 张相关图片` : `共 ${total} 张图片` }}
      </span>
    </div>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load">重试</el-button>
      </template>
    </el-alert>

    <el-alert v-if="searchError" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ searchError }}</span>
        <el-button link type="primary" class="alert-retry" @click="runSearch">重试</el-button>
      </template>
    </el-alert>

    <div v-if="(loading && !loaded) || (searchMode && searchLoading)" class="image-grid">
      <div v-for="i in 8" :key="i" class="card skeleton-card">
        <el-skeleton :rows="4" animated />
      </div>
    </div>

    <div v-else-if="!error && !searchError && displayItems.length === 0" class="card">
      <div class="content-state">
        <el-empty
          :description="searchMode ? '没有找到相关图片，尝试更换描述' : sourceFilter ? '该来源下暂无图片' : '图片库暂无图片，点击右上角上传'"
          :image-size="80"
        >
          <el-button v-if="!searchMode && !sourceFilter" type="primary" :icon="Upload" @click="uploadOpen = true">
            上传图片
          </el-button>
        </el-empty>
      </div>
    </div>

    <template v-else>
      <div class="image-grid">
        <article v-for="(item, index) in displayItems" :key="item.id" class="content-card is-hover image-card">
          <button type="button" class="thumb-btn" @click="openPreview(item, index)">
            <img :src="item.thumbnail_path || item.file_path" :alt="item.title || item.file_name || '图片'" class="thumb-img" />
            <span v-if="item.score !== undefined" class="score-chip">{{ item.score.toFixed(3) }}</span>
            <span class="thumb-mask">
              <el-icon><View /></el-icon>
              预览
            </span>
          </button>
          <div class="image-body">
            <div class="image-title-row">
              <span class="image-title" :title="item.title || item.file_name || ''">
                {{ item.title || item.file_name || '未命名图片' }}
              </span>
              <el-button
                type="danger"
                link
                size="small"
                :icon="Delete"
                :loading="actionId === item.id"
                @click="handleDelete(item)"
              />
            </div>
            <div class="image-meta">
              <span class="content-badge tone-primary">{{ sourceLabel(item.source) }}</span>
              <span v-if="item.width && item.height" class="content-muted">{{ item.width }}×{{ item.height }}</span>
              <span v-if="item.file_size" class="content-muted">{{ formatContentBytes(item.file_size) }}</span>
            </div>
            <span class="image-date">{{ item.created_at }}</span>
          </div>
        </article>
      </div>

      <div v-if="!searchMode && pages > 1" class="card pager">
        <span>第 {{ page }} / {{ pages }} 页 · 共 {{ total }} 条</span>
        <el-pagination
          :current-page="page"
          :page-size="pageSize"
          :total="total"
          layout="prev, pager, next"
          background
          small
          @current-change="changePage"
        />
      </div>
    </template>

    <el-dialog v-model="uploadOpen" title="上传图片" width="600px" destroy-on-close>
      <ContentBatchUpload
        accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml"
        hint="支持 PNG / JPG / WebP / GIF / SVG，上传后自动生成缩略图并建立检索索引"
        :max-files="20"
        :max-size="10 * 1024 * 1024"
        :upload-one="(file: File) => uploadImageAsset(file)"
        @uploaded="onUploadClose"
        @close="onUploadClose"
      />
    </el-dialog>

    <ContentMediaPreview
      v-if="preview"
      :items="preview.items"
      :start-index="preview.startIndex"
      @close="preview = null"
    />
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.filter-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.search-input {
  width: 420px;
  max-width: 100%;
}

.filter-select {
  width: 160px;
}

.image-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: var(--space-4);
}

.skeleton-card {
  padding: var(--space-4);
}

.image-card {
  overflow: hidden;
}

.thumb-btn {
  position: relative;
  display: block;
  width: 100%;
  padding: 0;
  aspect-ratio: 1 / 1;
  overflow: hidden;
  background: var(--panel-2);
  border: 0;
  cursor: pointer;
}

.thumb-img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
  transition: transform 0.2s ease;
}

.thumb-btn:hover .thumb-img {
  transform: scale(1.04);
}

.score-chip {
  position: absolute;
  top: var(--space-2);
  left: var(--space-2);
  padding: 1px 7px;
  color: var(--on-primary);
  font-size: var(--font-size-2xs);
  font-variant-numeric: tabular-nums;
  background: color-mix(in srgb, var(--primary) 85%, transparent);
  border-radius: var(--radius-pill);
}

.thumb-mask {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  color: var(--on-primary);
  font-size: var(--font-size-xs);
  background: color-mix(in srgb, var(--scrim) 50%, transparent);
  opacity: 0;
  transition: opacity 0.15s ease;
}

.thumb-btn:hover .thumb-mask {
  opacity: 1;
}

.image-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-3);
}

.image-title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
}

.image-title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.image-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.image-date {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

@media (max-width: 1200px) {
  .image-grid {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}

@media (max-width: 900px) {
  .image-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
