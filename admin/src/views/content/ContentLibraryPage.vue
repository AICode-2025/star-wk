<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  Delete,
  Document,
  Grid,
  List,
  Picture,
  Refresh,
  VideoCamera,
  View,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  deleteGeneration,
  listGenerations,
  type ContentType,
  type GeneratedContent,
} from '@/api/content-flow'
import {
  GENERATION_STATUS_LABEL,
  GENERATION_TYPE_LABEL,
  generationStatusTone,
  modelLabelByType,
} from './contentUtils'
import ContentDocumentPreview from './components/ContentDocumentPreview.vue'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'

type FilterTab = 'all' | ContentType
type ViewMode = 'grid' | 'list'

const router = useRouter()
const pageSize = 20
const items = ref<GeneratedContent[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const filter = ref<FilterTab>('all')
const viewMode = ref<ViewMode>('grid')
const deletingId = ref('')
const preview = ref<GeneratedContent | null>(null)
const articlePreview = ref<{ url: string; title: string } | null>(null)
const mediaPreview = ref<{ items: MediaPreviewItem[]; startIndex: number } | null>(null)
let blobUrl: string | null = null

const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize)))

const tabs: { key: FilterTab; label: string; tone: string }[] = [
  { key: 'all', label: '全部', tone: 'tone-primary' },
  { key: 'article', label: '文章', tone: 'tone-sky' },
  { key: 'image', label: '图片', tone: 'tone-emerald' },
  { key: 'video', label: '视频', tone: 'tone-rose' },
]

function typeTone(type: string): string {
  if (type === 'article') return 'tone-sky'
  if (type === 'image') return 'tone-emerald'
  return 'tone-rose'
}

function layoutLabel(item: GeneratedContent): string | null {
  if (item.layout === 'mixed') return '图文混编'
  if (item.layout === 'dynamic') {
    const count = item.media_urls?.length ?? 0
    return count > 1 ? `图文动态 · ${count}图` : '图文动态'
  }
  return null
}

function truncate(text: string | null | undefined, max: number): string {
  if (!text) return ''
  return text.length > max ? `${text.slice(0, max)}…` : text
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const res = await listGenerations({
      page: page.value,
      page_size: pageSize,
      type: filter.value === 'all' ? undefined : filter.value,
    })
    items.value = res.items
    total.value = res.total
    loaded.value = true
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载生成记录失败')
  } finally {
    loading.value = false
  }
}

watch(filter, () => {
  page.value = 1
  void load()
})

function changePage(next: number): void {
  page.value = next
  void load()
}

function setViewMode(mode: ViewMode): void {
  viewMode.value = mode
  try {
    window.localStorage.setItem('content-library:view', mode)
  } catch {
    /* 存储不可用时忽略 */
  }
}

function goDetail(item: GeneratedContent): void {
  void router.push(`/content-creation/generation/library/${item.id}`)
}

function clearArticlePreview(): void {
  if (blobUrl) {
    URL.revokeObjectURL(blobUrl)
    blobUrl = null
  }
  articlePreview.value = null
}

function openPreview(item: GeneratedContent): void {
  if (item.type === 'article') {
    if (!item.content) return
    clearArticlePreview()
    blobUrl = URL.createObjectURL(new Blob([item.content], { type: 'text/markdown;charset=utf-8' }))
    articlePreview.value = { url: blobUrl, title: item.title || item.prompt?.slice(0, 60) || '文章预览' }
    return
  }
  if (item.type === 'image') {
    const images = (item.media_urls ?? []).filter((url): url is string => Boolean(url))
    const list = images.length > 0 ? images : item.file_path ? [item.file_path] : []
    if (list.length === 0) return
    mediaPreview.value = {
      items: list.map((url) => ({ url, type: 'image', label: item.title || item.prompt || '图片' })),
      startIndex: 0,
    }
    return
  }
  if (item.file_path) {
    mediaPreview.value = {
      items: [{ url: item.file_path, type: 'video', label: item.title || item.prompt || '视频', coverUrl: item.thumbnail_path ?? undefined }],
      startIndex: 0,
    }
  }
}

async function handleDelete(item: GeneratedContent): Promise<void> {
  if (deletingId.value) return
  try {
    await ElMessageBox.confirm('确定永久删除此生成记录？此操作不可恢复。', '删除确认', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
  } catch {
    return
  }
  deletingId.value = item.id
  try {
    await deleteGeneration(item.id)
    ElMessage.success('已删除')
    if (items.value.length === 1 && page.value > 1) page.value -= 1
    await load()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败'))
  } finally {
    deletingId.value = ''
  }
}

onMounted(() => {
  try {
    const saved = window.localStorage.getItem('content-library:view')
    if (saved === 'grid' || saved === 'list') viewMode.value = saved
  } catch {
    /* ignore */
  }
  void load()
})

onBeforeUnmount(() => {
  clearArticlePreview()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>内容库</h1>
        <p class="sub">浏览所有已生成的文章、图片和视频内容。</p>
      </div>
      <div class="page-actions">
        <div class="view-switch">
          <button type="button" class="view-btn" :class="{ 'is-active': viewMode === 'grid' }" @click="setViewMode('grid')">
            <el-icon><Grid /></el-icon> 网格
          </button>
          <button type="button" class="view-btn" :class="{ 'is-active': viewMode === 'list' }" @click="setViewMode('list')">
            <el-icon><List /></el-icon> 列表
          </button>
        </div>
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
      </div>
    </header>

    <div class="tab-row">
      <button
        v-for="tab in tabs"
        :key="tab.key"
        type="button"
        class="tab-btn"
        :class="[{ 'is-active': filter === tab.key }, tab.tone]"
        @click="filter = tab.key"
      >
        {{ tab.label }}
      </button>
    </div>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load">重试</el-button>
      </template>
    </el-alert>

    <template v-if="viewMode === 'grid'">
      <div v-if="loading && !loaded" class="content-grid library-grid">
        <div v-for="i in 8" :key="i" class="card skeleton-card">
          <el-skeleton :rows="5" animated />
        </div>
      </div>

      <div v-else-if="!error && items.length === 0" class="card">
        <div class="content-state">
          <el-empty :description="filter === 'all' ? '暂无生成记录，去文章、图片、视频生成页面创建内容吧' : '该类型下暂无生成记录'" :image-size="80" />
        </div>
      </div>

      <template v-else>
        <div class="content-grid library-grid">
          <article v-for="item in items" :key="item.id" class="content-card is-hover library-card" @click="goDetail(item)">
            <div v-if="(item.type === 'image' || item.type === 'video') && (item.thumbnail_path || item.file_path)" class="card-cover">
              <img
                v-if="item.type === 'image'"
                :src="item.thumbnail_path || item.file_path || ''"
                :alt="item.title || ''"
                class="cover-img"
              />
              <div v-else class="video-cover">
                <img v-if="item.thumbnail_path" :src="item.thumbnail_path" alt="" class="cover-img" />
                <el-icon v-else class="cover-icon"><VideoCamera /></el-icon>
              </div>
              <span class="cover-badge content-badge" :class="typeTone(item.type)">
                <el-icon><component :is="item.type === 'article' ? Document : item.type === 'image' ? Picture : VideoCamera" /></el-icon>
                {{ GENERATION_TYPE_LABEL[item.type] }}
              </span>
              <span v-if="layoutLabel(item)" class="layout-badge">{{ layoutLabel(item) }}</span>
            </div>
            <div v-else class="card-head">
              <span class="content-badge" :class="typeTone(item.type)">
                <el-icon><component :is="item.type === 'article' ? Document : item.type === 'image' ? Picture : VideoCamera" /></el-icon>
                {{ GENERATION_TYPE_LABEL[item.type] }}
              </span>
              <span v-if="layoutLabel(item)" class="layout-chip">{{ layoutLabel(item) }}</span>
            </div>

            <div class="card-body">
              <h3 class="card-title">{{ item.title || item.prompt?.slice(0, 60) || '无标题' }}</h3>
              <p v-if="item.prompt" class="card-prompt">{{ truncate(item.prompt, 120) }}</p>
              <div class="card-foot">
                <span class="content-badge" :class="generationStatusTone(item.status)">
                  {{ GENERATION_STATUS_LABEL[item.status] ?? item.status }}
                </span>
                <span class="content-muted">{{ item.created_at }}</span>
              </div>
            </div>

            <div class="card-actions" @click.stop>
              <el-button v-if="item.status === 'completed'" size="small" :icon="View" @click="openPreview(item)">预览</el-button>
              <el-button size="small" @click="goDetail(item)">详情</el-button>
              <el-button
                size="small"
                type="danger"
                plain
                :icon="Delete"
                :loading="deletingId === item.id"
                @click="handleDelete(item)"
              />
            </div>
          </article>
        </div>

        <div v-if="pages > 1" class="card pager">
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
    </template>

    <div v-else class="card table-card">
      <el-table v-loading="loading" :data="items" row-key="id" @row-click="goDetail">
        <template #empty>
          <div v-if="!loading" class="content-state">
            <el-empty :description="filter === 'all' ? '暂无生成记录' : '该类型下暂无生成记录'" :image-size="70" />
          </div>
        </template>
        <el-table-column label="类型" width="100">
          <template #default="{ row }">
            <span class="content-badge" :class="typeTone(row.type)">{{ GENERATION_TYPE_LABEL[row.type] ?? row.type }}</span>
          </template>
        </el-table-column>
        <el-table-column label="标题" min-width="180">
          <template #default="{ row }">
            <span class="table-title">{{ row.title || '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="提示词" min-width="220">
          <template #default="{ row }">
            <span class="content-muted">{{ truncate(row.prompt, 80) || '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="模型" width="140">
          <template #default="{ row }">
            <span class="content-muted">{{ modelLabelByType(row.type, row.model_provider) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <span class="content-badge" :class="generationStatusTone(row.status)">
              {{ GENERATION_STATUS_LABEL[row.status] ?? row.status }}
            </span>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="170">
          <template #default="{ row }">
            <span class="content-muted">{{ row.created_at }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="160" fixed="right">
          <template #default="{ row }">
            <div class="row-actions" @click.stop>
              <el-button v-if="row.status === 'completed'" link type="primary" size="small" :icon="View" @click="openPreview(row)" />
              <el-button link type="danger" size="small" :icon="Delete" :loading="deletingId === row.id" @click="handleDelete(row)" />
            </div>
          </template>
        </el-table-column>
      </el-table>
      <div v-if="pages > 1" class="pager">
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

.view-switch {
  display: inline-flex;
  padding: 2px;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-btn);
}

.view-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 4px 10px;
  color: var(--muted);
  font-size: var(--font-size-xs);
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.view-btn.is-active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
}

.tab-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.tab-btn {
  padding: 5px 14px;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.tab-btn.is-active {
  font-weight: var(--font-weight-semibold);
  border-color: var(--primary);
}

.tab-btn.is-active.tone-primary {
  color: var(--primary-deep);
  background: var(--primary-soft);
}

.tab-btn.is-active.tone-sky {
  color: var(--primary-deep);
  background: var(--blue-soft);
}

.tab-btn.is-active.tone-emerald {
  color: var(--green-deep);
  background: var(--green-soft);
}

.tab-btn.is-active.tone-rose {
  color: var(--red);
  background: var(--red-soft);
}

.library-grid {
  grid-template-columns: repeat(4, minmax(0, 1fr));
}

.skeleton-card {
  padding: var(--space-4);
}

.library-card {
  overflow: hidden;
  cursor: pointer;
}

.card-cover {
  position: relative;
  aspect-ratio: 16 / 9;
  overflow: hidden;
  background: var(--panel-2);
}

.cover-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.video-cover {
  display: grid;
  place-items: center;
  width: 100%;
  height: 100%;
}

.cover-icon {
  color: var(--line);
  font-size: 38px;
}

.cover-badge {
  position: absolute;
  top: var(--space-2);
  left: var(--space-2);
}

.layout-badge {
  position: absolute;
  top: var(--space-2);
  right: var(--space-2);
  padding: 1px 7px;
  color: var(--primary-deep);
  font-size: var(--font-size-2xs);
  background: var(--panel);
  border: 1px solid var(--primary);
  border-radius: var(--radius-pill);
}

.card-head {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-3) var(--space-4);
  border-bottom: 1px solid var(--line-2);
}

.layout-chip {
  padding: 1px 7px;
  color: var(--primary-deep);
  font-size: var(--font-size-2xs);
  background: var(--primary-soft);
  border-radius: var(--radius-pill);
}

.card-body {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4);
}

.card-title {
  margin: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.card-prompt {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.5;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.card-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
  margin-top: auto;
  padding-top: var(--space-2);
}

.card-actions {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-3) var(--space-4);
  border-top: 1px solid var(--line-2);
}

.table-card {
  padding: var(--space-2) var(--space-4) var(--space-4);
  overflow: hidden;
}

.table-card :deep(.el-table__row) {
  cursor: pointer;
}

.table-title {
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.row-actions {
  display: flex;
  gap: var(--space-1);
}

.pager {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-top: var(--space-4);
  color: var(--muted);
  font-size: var(--font-size-xs);
  border-top: 1px solid var(--line-2);
}

@media (max-width: 1200px) {
  .library-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 900px) {
  .library-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
