<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  ArrowLeft,
  Delete,
  Document,
  Refresh,
  RefreshRight,
  View,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  deleteDocument,
  downloadDocument,
  getDocument,
  listDocumentChunks,
  reprocessDocument,
  updateDocument,
  type ContentDocument,
  type DocumentChunk,
} from '@/api/content-flow'
import ContentDocumentPreview from './components/ContentDocumentPreview.vue'
import ContentTagInput from './components/ContentTagInput.vue'
import { fileTypeLabel, formatContentBytes } from './contentUtils'

const route = useRoute()
const router = useRouter()
const docId = computed(() => String(route.params.id || ''))
const chunkPageSize = 10

const doc = ref<ContentDocument | null>(null)
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const chunks = ref<DocumentChunk[]>([])
const chunkTotal = ref(0)
const chunkPage = ref(1)
const chunksLoading = ref(false)
const chunksError = ref('')
const preview = ref<{ url: string; fileName: string; fileType?: string; title?: string } | null>(null)
const previewLoading = ref(false)
const actionLoading = ref('')
let pollTimer: ReturnType<typeof setInterval> | null = null

const form = reactive({
  title: '',
  category: '',
  tags: [] as string[],
})
const saving = ref(false)
const titleError = ref('')

const statusMeta: Record<string, { label: string; tone: string }> = {
  pending: { label: '待处理', tone: 'tone-amber' },
  processing: { label: '解析中', tone: 'tone-sky' },
  completed: { label: '已完成', tone: 'tone-emerald' },
  failed: { label: '解析失败', tone: 'tone-rose' },
}

const statusInfo = computed(() => statusMeta[doc.value?.status ?? ''] ?? { label: doc.value?.status ?? '—', tone: 'tone-muted' })
const chunkPages = computed(() => Math.max(1, Math.ceil(chunkTotal.value / chunkPageSize)))
const isProcessing = computed(() => doc.value?.status === 'pending' || doc.value?.status === 'processing')

function fillForm(target: ContentDocument): void {
  form.title = target.title
  form.category = target.category ?? ''
  form.tags = (target.tags ?? []).filter(Boolean)
  titleError.value = ''
}

async function loadChunks(silent = false): Promise<void> {
  if (!docId.value) return
  if (!silent) {
    chunksLoading.value = true
    chunksError.value = ''
  }
  try {
    const res = await listDocumentChunks(docId.value, {
      page: chunkPage.value,
      page_size: chunkPageSize,
    })
    chunks.value = res.items
    chunkTotal.value = res.total
  } catch (err) {
    if (!silent) chunksError.value = contentFlowErrorText(err, '加载文档分块失败')
  } finally {
    if (!silent) chunksLoading.value = false
  }
}

async function load(silent = false): Promise<void> {
  if (!docId.value) {
    error.value = '缺少文档 ID'
    return
  }
  if (!silent) {
    loading.value = true
    error.value = ''
  }
  try {
    const result = await getDocument(docId.value)
    doc.value = result
    loaded.value = true
    if (!silent) fillForm(result)
  } catch (err) {
    if (!silent) error.value = contentFlowErrorText(err, '加载文档详情失败')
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
  if (isProcessing.value) {
    pollTimer = setInterval(() => {
      void load(true).then(() => {
        if (doc.value?.status === 'completed') {
          void loadChunks()
          fillForm(doc.value)
        }
      })
    }, 4000)
  }
}

function refreshAll(): void {
  void load()
  void loadChunks()
}

function changeChunkPage(next: number): void {
  chunkPage.value = next
  void loadChunks()
}

async function handleSave(): Promise<void> {
  if (!doc.value || saving.value) return
  const trimmed = form.title.trim()
  if (!trimmed) {
    titleError.value = '请填写文档标题'
    return
  }
  titleError.value = ''
  saving.value = true
  try {
    const saved = await updateDocument(doc.value.id, {
      title: trimmed,
      category: form.category.trim() || null,
      tags: form.tags.length ? form.tags : null,
    })
    doc.value = saved
    ElMessage.success('文档信息已保存')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '保存失败，请稍后重试'))
  } finally {
    saving.value = false
  }
}

async function openPreview(): Promise<void> {
  if (!doc.value || previewLoading.value) return
  previewLoading.value = true
  try {
    const res = await downloadDocument(doc.value.id)
    if (!res.url) {
      ElMessage.error('未获取到文档预览地址')
      return
    }
    preview.value = {
      url: res.url,
      fileName: doc.value.file_name,
      fileType: doc.value.file_type,
      title: doc.value.title,
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '获取文档预览地址失败'))
  } finally {
    previewLoading.value = false
  }
}

async function handleReprocess(): Promise<void> {
  if (!doc.value || actionLoading.value) return
  actionLoading.value = 'reprocess'
  try {
    await reprocessDocument(doc.value.id)
    ElMessage.success('已提交重新解析')
    chunkPage.value = 1
    await load()
    await loadChunks()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '重新解析失败'))
  } finally {
    actionLoading.value = ''
  }
}

async function handleDelete(): Promise<void> {
  if (!doc.value || actionLoading.value) return
  try {
    await ElMessageBox.confirm(`确定删除文档「${doc.value.title}」吗？删除后其分块与向量索引将一并移除。`, '删除文档', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
  } catch {
    return
  }
  actionLoading.value = 'delete'
  try {
    await deleteDocument(doc.value.id)
    ElMessage.success('文档已删除')
    void router.push('/content-creation/documents')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败'))
  } finally {
    actionLoading.value = ''
  }
}

watch(docId, () => {
  chunkPage.value = 1
  doc.value = null
  loaded.value = false
  void load()
  void loadChunks()
})

onMounted(() => {
  void load()
  void loadChunks()
})

onBeforeUnmount(() => {
  if (pollTimer) clearInterval(pollTimer)
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <button type="button" class="back-btn" @click="router.push('/content-creation/documents')">
          <el-icon><ArrowLeft /></el-icon>
          返回文档列表
        </button>
        <h1>{{ doc?.title || '文档详情' }}</h1>
      </div>
      <div v-if="doc" class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="refreshAll">刷新</el-button>
        <el-button :icon="View" :loading="previewLoading" @click="openPreview">预览原文</el-button>
        <el-button
          type="warning"
          plain
          :icon="RefreshRight"
          :loading="actionLoading === 'reprocess'"
          :disabled="isProcessing"
          @click="handleReprocess"
        >
          重新解析
        </el-button>
        <el-button type="danger" plain :icon="Delete" :loading="actionLoading === 'delete'" @click="handleDelete">
          删除
        </el-button>
      </div>
    </header>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load()">重试</el-button>
      </template>
    </el-alert>

    <div v-if="loading && !loaded" class="card detail-loading">
      <el-skeleton :rows="6" animated />
    </div>

    <template v-else-if="doc">
      <div class="detail-grid">
        <div class="card info-card">
          <div class="card-head">
            <span class="doc-icon"><el-icon><Document /></el-icon></span>
            <div class="head-main">
              <h2>{{ doc.title }}</h2>
              <p class="file-line">{{ doc.file_name }} · {{ fileTypeLabel(doc.file_type) }} · {{ formatContentBytes(doc.file_size) }}</p>
            </div>
            <span class="content-badge" :class="statusInfo.tone">
              <el-icon v-if="isProcessing" class="is-loading"><RefreshRight /></el-icon>
              {{ statusInfo.label }}
            </span>
          </div>

          <el-alert
            v-if="doc.status === 'failed' && doc.error_message"
            type="error"
            :closable="false"
            show-icon
            title="解析失败"
            class="fail-alert"
          >
            {{ doc.error_message }}
          </el-alert>

          <dl class="meta-grid">
            <div class="meta-item">
              <dt>分块数量</dt>
              <dd class="content-mono">{{ doc.chunk_count ?? '—' }}</dd>
            </div>
            <div class="meta-item">
              <dt>文档分类</dt>
              <dd>{{ doc.category || '未分类' }}</dd>
            </div>
            <div class="meta-item">
              <dt>上传时间</dt>
              <dd>{{ doc.created_at }}</dd>
            </div>
            <div class="meta-item">
              <dt>更新时间</dt>
              <dd>{{ doc.updated_at }}</dd>
            </div>
          </dl>

          <div class="edit-block">
            <h3 class="content-section-title">编辑文档信息</h3>
            <el-form label-position="top">
              <el-form-item label="文档标题" required :error="titleError">
                <el-input v-model="form.title" @input="titleError = ''" />
              </el-form-item>
              <div class="content-form-grid">
                <el-form-item label="分类">
                  <el-input v-model="form.category" placeholder="如：品牌资料 / 产品手册" />
                </el-form-item>
                <el-form-item label="标签">
                  <ContentTagInput v-model="form.tags" placeholder="输入标签后按回车" />
                </el-form-item>
              </div>
              <div class="edit-actions">
                <el-button type="primary" :loading="saving" @click="handleSave">保存修改</el-button>
              </div>
            </el-form>
          </div>
        </div>

        <div class="card chunks-card">
          <div class="chunks-head">
            <h3 class="content-section-title">文档分块</h3>
            <span class="content-muted">共 {{ chunkTotal }} 个分块</span>
          </div>

          <div v-if="chunksError" class="chunks-error">
            <span>{{ chunksError }}</span>
            <el-button link type="primary" size="small" @click="loadChunks()">重试</el-button>
          </div>

          <div v-else-if="chunksLoading && chunks.length === 0" class="chunks-loading">
            <el-skeleton :rows="5" animated />
          </div>

          <div v-else-if="chunks.length === 0" class="content-state">
            <el-empty
              :description="isProcessing ? '文档解析中，分块生成后将自动展示' : '暂无分块内容'"
              :image-size="70"
            />
          </div>

          <template v-else>
            <div class="chunk-list">
              <article v-for="chunk in chunks" :key="chunk.id" class="chunk-card">
                <header class="chunk-head">
                  <span class="chunk-index">#{{ chunk.chunk_index + 1 }}</span>
                  <span v-if="chunk.token_count !== null" class="content-muted content-mono">
                    {{ chunk.token_count }} tokens
                  </span>
                </header>
                <p class="chunk-content">{{ chunk.content }}</p>
              </article>
            </div>
            <div v-if="chunkPages > 1" class="pager">
              <span>第 {{ chunkPage }} / {{ chunkPages }} 页</span>
              <el-pagination
                :current-page="chunkPage"
                :page-size="chunkPageSize"
                :total="chunkTotal"
                layout="prev, pager, next"
                background
                small
                @current-change="changeChunkPage"
              />
            </div>
          </template>
        </div>
      </div>
    </template>

    <div v-else class="card">
      <div class="content-state">
        <el-empty description="未找到该文档" :image-size="80">
          <el-button @click="router.push('/content-creation/documents')">返回文档列表</el-button>
        </el-empty>
      </div>
    </div>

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

.back-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-bottom: var(--space-1);
  padding: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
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

.detail-grid {
  display: grid;
  grid-template-columns: minmax(0, 420px) minmax(0, 1fr);
  gap: var(--space-5);
  align-items: start;
}

.info-card {
  gap: var(--space-4);
  padding: var(--space-5);
}

.card-head {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
}

.doc-icon {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 38px;
  height: 38px;
  color: var(--primary-deep);
  font-size: 17px;
  background: var(--primary-soft);
  border-radius: var(--radius-md);
}

.head-main {
  flex: 1;
  min-width: 0;
}

.head-main h2 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
  overflow-wrap: anywhere;
}

.file-line {
  margin: 3px 0 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  overflow-wrap: anywhere;
}

.fail-alert {
  margin: 0;
}

.meta-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-3);
  margin: 0;
  padding: var(--space-4);
  background: var(--panel-2);
  border-radius: var(--radius-sm);
}

.meta-item {
  min-width: 0;
}

.meta-item dt {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.meta-item dd {
  margin: 3px 0 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.edit-block {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding-top: var(--space-4);
  border-top: 1px solid var(--line-2);
}

.edit-actions {
  display: flex;
  justify-content: flex-end;
}

.chunks-card {
  gap: var(--space-4);
  padding: var(--space-5);
  min-height: 400px;
}

.chunks-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
}

.chunks-error {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  color: var(--red);
  font-size: var(--font-size-xs);
}

.chunks-loading {
  padding: var(--space-3) 0;
}

.chunk-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.chunk-card {
  padding: var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.chunk-head {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin-bottom: var(--space-2);
}

.chunk-index {
  padding: 1px 8px;
  color: var(--primary-deep);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-radius: var(--radius-pill);
}

.chunk-content {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  line-height: 1.7;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.pager {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-top: var(--space-3);
  color: var(--muted);
  font-size: var(--font-size-xs);
  border-top: 1px solid var(--line-2);
}

@media (max-width: 1000px) {
  .detail-grid {
    grid-template-columns: 1fr;
  }
}
</style>
