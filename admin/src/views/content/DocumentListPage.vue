<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Delete, Document, Refresh, RefreshRight, Search, Upload, View } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  deleteDocument,
  downloadDocument,
  listDocuments,
  reprocessDocument,
  uploadDocument,
  type ContentDocument,
} from '@/api/content-flow'
import ContentBatchUpload from './components/ContentBatchUpload.vue'
import ContentDocumentPreview from './components/ContentDocumentPreview.vue'
import { fileTypeLabel, formatContentBytes } from './contentUtils'

const router = useRouter()
const pageSize = 20

const items = ref<ContentDocument[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const statusFilter = ref('')
const search = ref('')
const counts = ref({ all: 0, completed: 0, processing: 0, failed: 0 })
const uploadOpen = ref(false)
const preview = ref<{ url: string; fileName: string; fileType?: string; title?: string } | null>(null)
const previewLoadingId = ref('')
const actionId = ref('')
let pollTimer: ReturnType<typeof setInterval> | null = null
let searchTimer: ReturnType<typeof setTimeout> | null = null

const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize)))
const hasProcessing = computed(() =>
  items.value.some((item) => item.status === 'pending' || item.status === 'processing'),
)

const statusMeta: Record<string, { label: string; tone: string }> = {
  pending: { label: '待处理', tone: 'tone-amber' },
  processing: { label: '解析中', tone: 'tone-sky' },
  completed: { label: '已完成', tone: 'tone-emerald' },
  failed: { label: '解析失败', tone: 'tone-rose' },
}

function statusOf(status: string): { label: string; tone: string } {
  return statusMeta[status] ?? { label: status, tone: 'tone-muted' }
}

async function loadCounts(): Promise<void> {
  try {
    const [all, completed, processing, failed] = await Promise.all([
      listDocuments({ page: 1, page_size: 1 }),
      listDocuments({ page: 1, page_size: 1, status: 'completed' }),
      listDocuments({ page: 1, page_size: 1, status: 'processing' }),
      listDocuments({ page: 1, page_size: 1, status: 'failed' }),
    ])
    counts.value = {
      all: all.total,
      completed: completed.total,
      processing: processing.total,
      failed: failed.total,
    }
  } catch {
    /* 统计失败不阻断主列表 */
  }
}

async function load(silent = false): Promise<void> {
  if (!silent) {
    loading.value = true
    error.value = ''
  }
  try {
    const res = await listDocuments({
      page: page.value,
      page_size: pageSize,
      status: statusFilter.value || undefined,
      q: search.value.trim() || undefined,
    })
    items.value = res.items
    total.value = res.total
    loaded.value = true
  } catch (err) {
    if (!silent) error.value = contentFlowErrorText(err, '加载文档列表失败')
  } finally {
    if (!silent) loading.value = false
  }
  schedulePolling()
}

function schedulePolling(): void {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
  if (hasProcessing.value) {
    pollTimer = setInterval(() => {
      void load(true)
      void loadCounts()
    }, 4000)
  }
}

function refreshAll(): void {
  void load()
  void loadCounts()
}

watch(statusFilter, () => {
  page.value = 1
  void load()
})

watch(search, () => {
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    page.value = 1
    void load()
  }, 300)
})

function changePage(next: number): void {
  page.value = next
  void load()
}

async function openPreview(doc: ContentDocument): Promise<void> {
  if (previewLoadingId.value) return
  previewLoadingId.value = doc.id
  try {
    const res = await downloadDocument(doc.id)
    if (!res.url) {
      ElMessage.error('未获取到文档预览地址')
      return
    }
    preview.value = {
      url: res.url,
      fileName: doc.file_name,
      fileType: doc.file_type,
      title: doc.title,
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '获取文档预览地址失败'))
  } finally {
    previewLoadingId.value = ''
  }
}

async function handleReprocess(doc: ContentDocument): Promise<void> {
  if (actionId.value) return
  actionId.value = doc.id
  try {
    await reprocessDocument(doc.id)
    ElMessage.success('已提交重新解析')
    await load()
    await loadCounts()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '重新解析失败'))
  } finally {
    actionId.value = ''
  }
}

async function handleDelete(doc: ContentDocument): Promise<void> {
  try {
    await ElMessageBox.confirm(`确定删除文档「${doc.title}」吗？删除后其分块与向量索引将一并移除。`, '删除文档', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
  } catch {
    return
  }
  if (actionId.value) return
  actionId.value = doc.id
  try {
    await deleteDocument(doc.id)
    ElMessage.success('文档已删除')
    if (items.value.length === 1 && page.value > 1) page.value -= 1
    await load()
    await loadCounts()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败'))
  } finally {
    actionId.value = ''
  }
}

function onUploaded(): void {
  refreshAll()
}

function onUploadClose(): void {
  uploadOpen.value = false
  refreshAll()
}

function goDetail(doc: ContentDocument): void {
  void router.push(`/content-creation/documents/${doc.id}`)
}

onMounted(() => {
  void load()
  void loadCounts()
})

onBeforeUnmount(() => {
  if (pollTimer) clearInterval(pollTimer)
  if (searchTimer) clearTimeout(searchTimer)
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>文档列表</h1>
        <p class="sub">上传并管理知识库文档，支持自动解析、分块与向量化</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="refreshAll">刷新</el-button>
        <el-button type="primary" :icon="Upload" @click="uploadOpen = true">上传文档</el-button>
      </div>
    </header>

    <div class="stat-row">
      <div class="stat-card">
        <span class="stat-label">全部文档</span>
        <span class="stat-value">{{ counts.all }}</span>
      </div>
      <div class="stat-card">
        <span class="stat-label">已完成</span>
        <span class="stat-value is-emerald">{{ counts.completed }}</span>
      </div>
      <div class="stat-card">
        <span class="stat-label">处理中</span>
        <span class="stat-value is-amber">{{ counts.processing }}</span>
      </div>
      <div class="stat-card">
        <span class="stat-label">解析失败</span>
        <span class="stat-value is-rose">{{ counts.failed }}</span>
      </div>
    </div>

    <div class="filter-bar">
      <el-input v-model="search" placeholder="搜索文档标题或文件名…" clearable :prefix-icon="Search" class="filter-search" />
      <el-select v-model="statusFilter" placeholder="全部状态" clearable class="filter-select">
        <el-option label="全部状态" value="" />
        <el-option label="待处理" value="pending" />
        <el-option label="解析中" value="processing" />
        <el-option label="已完成" value="completed" />
        <el-option label="解析失败" value="failed" />
      </el-select>
      <span class="content-muted">共 {{ total }} 篇文档</span>
      <span v-if="hasProcessing" class="polling-hint">
        <el-icon class="is-loading"><RefreshRight /></el-icon>
        有文档正在解析，列表将自动刷新
      </span>
    </div>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load()">重试</el-button>
      </template>
    </el-alert>

    <div class="card table-card">
      <el-table v-loading="loading" :data="items" row-key="id" class="doc-table" @row-click="goDetail">
        <template #empty>
          <div v-if="!loading" class="content-state">
            <el-empty :description="search || statusFilter ? '没有符合筛选条件的文档' : '暂无文档，点击右上角「上传文档」开始构建知识库'" :image-size="80" />
          </div>
        </template>
        <el-table-column label="文档" min-width="260">
          <template #default="{ row }">
            <div class="doc-cell">
              <span class="doc-icon"><el-icon><Document /></el-icon></span>
              <div class="doc-cell-main">
                <span class="doc-title">{{ row.title }}</span>
                <span class="doc-file">{{ row.file_name }}</span>
              </div>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="类型" width="90">
          <template #default="{ row }">
            <span class="content-tag">{{ fileTypeLabel(row.file_type) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="大小" width="110">
          <template #default="{ row }">
            <span class="content-muted content-mono">{{ formatContentBytes(row.file_size) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="120">
          <template #default="{ row }">
            <span class="content-badge" :class="statusOf(row.status).tone">
              <el-icon v-if="row.status === 'processing' || row.status === 'pending'" class="is-loading">
                <RefreshRight />
              </el-icon>
              {{ statusOf(row.status).label }}
            </span>
          </template>
        </el-table-column>
        <el-table-column label="分块数" width="90">
          <template #default="{ row }">
            <span class="content-mono">{{ row.chunk_count ?? '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="分类" width="120">
          <template #default="{ row }">
            <span v-if="row.category" class="content-tag">{{ row.category }}</span>
            <span v-else class="content-muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="上传时间" width="170">
          <template #default="{ row }">
            <span class="content-muted">{{ row.created_at }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="230" fixed="right">
          <template #default="{ row }">
            <div class="row-actions" @click.stop>
              <el-button link type="primary" size="small" :icon="View" :loading="previewLoadingId === row.id" @click="openPreview(row)">
                预览
              </el-button>
              <el-button link type="primary" size="small" @click="goDetail(row)">详情</el-button>
              <el-button
                v-if="row.status === 'failed'"
                link
                type="warning"
                size="small"
                :icon="RefreshRight"
                :loading="actionId === row.id"
                @click="handleReprocess(row)"
              >
                重解析
              </el-button>
              <el-button link type="danger" size="small" :icon="Delete" :loading="actionId === row.id" @click="handleDelete(row)">
                删除
              </el-button>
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

    <el-dialog v-model="uploadOpen" title="上传文档" width="620px" destroy-on-close>
      <ContentBatchUpload
        accept=".pdf,.docx,.doc,.xlsx,.xls,.csv,.pptx,.ppt,.md,.markdown,.html,.htm,.txt,.rtf,.epub"
        hint="支持 PDF / Word / Excel / PPT / Markdown / HTML / TXT 等格式，上传后自动解析并建立索引"
        :max-files="20"
        :max-size="100 * 1024 * 1024"
        :upload-one="(file: File) => uploadDocument(file)"
        @uploaded="onUploaded"
        @close="onUploadClose"
      />
    </el-dialog>

    <ContentDocumentPreview
      v-if="preview"
      :url="preview.url"
      :file-name="preview.fileName"
      :file-type="preview.fileType"
      :title="preview.title"
      @close="preview = null"
    />
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.stat-row {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-4);
}

.stat-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  padding: var(--space-4) var(--space-5);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
}

.stat-label {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.stat-value {
  color: var(--text);
  font-size: 24px;
  font-weight: var(--font-weight-strong);
  line-height: 1.2;
  font-variant-numeric: tabular-nums;
}

.stat-value.is-emerald {
  color: var(--green);
}

.stat-value.is-amber {
  color: var(--amber-deep);
}

.stat-value.is-rose {
  color: var(--red);
}

.filter-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.filter-search {
  width: 280px;
}

.filter-select {
  width: 160px;
}

.polling-hint {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  color: var(--amber-deep);
  font-size: var(--font-size-xs);
}

.table-card {
  padding: var(--space-2) var(--space-4) var(--space-4);
  overflow: hidden;
}

.doc-table {
  width: 100%;
  cursor: pointer;
}

.doc-cell {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  min-width: 0;
}

.doc-icon {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 32px;
  height: 32px;
  color: var(--primary-deep);
  font-size: 15px;
  background: var(--primary-soft);
  border-radius: var(--radius-md);
}

.doc-cell-main {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.doc-title {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.doc-file {
  overflow: hidden;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.row-actions {
  display: flex;
  align-items: center;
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

@media (max-width: 900px) {
  .stat-row {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
