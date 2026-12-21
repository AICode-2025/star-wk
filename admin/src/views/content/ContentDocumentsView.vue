<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import { ElMessage, type UploadFile, type UploadInstance, type UploadUserFile } from 'element-plus'
import { Document, Plus, Refresh, Search, Upload, UploadFilled } from '@element-plus/icons-vue'
import {
  getContentDocument,
  importContentDocumentsFromBiji,
  listContentDocuments,
  triggerContentChunk,
  uploadContentDocument,
} from '@/api/content'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  ContentDocument,
  ContentDocumentListQuery,
  ContentDocumentStatus,
  ContentImportBijiRequest,
  ContentImportBijiScope,
  ContentSliceTriggerChunkRequest,
  ContentSliceTriggerChunkResult,
  ContentSourceType,
} from '@/types'
import {
  CONTENT_DOCUMENT_STATUS_OPTIONS,
  CONTENT_DOCUMENT_STATUS_TAG,
  CONTENT_IMPORT_BIJI_SCOPE_OPTIONS,
  CONTENT_MEDIA_TYPE_OPTIONS,
  CONTENT_SOURCE_TYPE_OPTIONS,
  optionLabel,
} from '@/constants/enums'
import { formatBytes, formatDateTime } from '@/utils/format'
import { apiErrorText } from '@/utils/errors'

const route = useRoute()
const userStore = useUserStore()

const canImport = computed(() => userStore.hasPermission('content.documents.import'))
const canSlice = computed(() => userStore.hasPermission('content.slices.manage'))

const tableRef = ref<{ clearSelection: () => void } | null>(null)
const selectedDocs = ref<ContentDocument[]>([])

const filters = reactive({
  keyword: '',
  sourceType: '' as ContentSourceType | '',
  status: '' as ContentDocumentStatus | '',
  sort: 'created_at:desc',
  page: 1,
  pageSize: 20,
})

/** 排序白名单：id / created_at / updated_at（contracts/admin.yaml v2.1.0 /content/documents） */
const sortOptions = [
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'created_at:asc', label: '最早创建' },
  { value: 'updated_at:desc', label: '最近更新' },
  { value: 'updated_at:asc', label: '最早更新' },
  { value: 'id:desc', label: 'ID 倒序' },
  { value: 'id:asc', label: 'ID 正序' },
]

const {
  loading,
  error,
  list: documents,
  total,
  tableEmptyText,
  load: loadDocuments,
  retry: retryList,
} = useListState(
  (query: ContentDocumentListQuery) => listContentDocuments(query),
  {
    emptyText: '暂无内容文档',
    errorFallback: '加载内容文档失败',
    onSuccess: () => {
      syncPolling()
    },
  },
)

function buildQuery(page = filters.page): ContentDocumentListQuery {
  return {
    page,
    page_size: filters.pageSize,
    sort: filters.sort,
    keyword: filters.keyword.trim() || undefined,
    source_type: filters.sourceType || undefined,
    status: filters.status || undefined,
  }
}

function fetchList(): Promise<void> {
  return loadDocuments(buildQuery())
}

function clearSelection(): void {
  tableRef.value?.clearSelection()
  selectedDocs.value = []
}

function handleSelectionChange(rows: ContentDocument[]): void {
  selectedDocs.value = rows
}

function applyFilters(): void {
  filters.page = 1
  clearSelection()
  void loadDocuments(buildQuery(1))
}

function resetFilters(): void {
  filters.keyword = ''
  filters.sourceType = ''
  filters.status = ''
  filters.sort = 'created_at:desc'
  filters.page = 1
  clearSelection()
  void fetchList()
}

function handlePageChange(page: number): void {
  filters.page = page
  clearSelection()
  void fetchList()
}

function handleSizeChange(size: number): void {
  filters.pageSize = size
  filters.page = 1
  clearSelection()
  void fetchList()
}

/* ---------- 切块中/生成中状态轮询（仅列表存在进行中文档时） ---------- */

let pollTimer: number | null = null
let pollTicks = 0

function stopPolling(): void {
  if (pollTimer !== null) {
    window.clearInterval(pollTimer)
    pollTimer = null
  }
  pollTicks = 0
}

function syncPolling(): void {
  const hasPending = documents.value.some(
    (doc) => doc.status === 'slicing' || doc.status === 'generating',
  )
  if (!hasPending || error.value) {
    stopPolling()
    return
  }
  if (pollTimer !== null) return
  pollTicks = 0
  pollTimer = window.setInterval(() => {
    pollTicks += 1
    if (pollTicks > 40 || error.value) {
      stopPolling()
      return
    }
    if (!loading.value) void fetchList()
  }, 4000)
}

/* ---------- 详情 ---------- */

const detailVisible = ref(false)
const detailLoading = ref(false)
const detailError = ref('')
const detailId = ref<number | null>(null)
const detail = ref<ContentDocument | null>(null)

async function loadDetail(): Promise<void> {
  const id = detailId.value
  if (id === null) return
  detailLoading.value = true
  detailError.value = ''
  try {
    detail.value = await getContentDocument(id)
  } catch (err) {
    detail.value = null
    detailError.value = apiErrorText(err, '加载内容文档详情失败')
  } finally {
    detailLoading.value = false
  }
}

function openDetail(documentId: number): void {
  detailId.value = documentId
  detail.value = null
  detailError.value = ''
  detailVisible.value = true
  void loadDetail()
}

const detailExtraText = computed(() => {
  const extra = detail.value?.extra
  if (!extra || Object.keys(extra).length === 0) return ''
  return JSON.stringify(extra, null, 2)
})

/* ---------- 得到大脑导入 ---------- */

const importVisible = ref(false)
const importSubmitting = ref(false)
const importForm = reactive({
  scope: 'knowledge_base' as ContentImportBijiScope,
  scopeRef: '',
  noteIdsText: '',
  limit: 200,
})

function openImportDialog(): void {
  importForm.scope = 'knowledge_base'
  importForm.scopeRef = ''
  importForm.noteIdsText = ''
  importForm.limit = 200
  importVisible.value = true
}

function parseNoteIds(): string[] {
  return importForm.noteIdsText
    .split(/[\s,，;；]+/)
    .map((item) => item.trim())
    .filter(Boolean)
}

async function submitImport(): Promise<void> {
  if (importSubmitting.value || !canImport.value) return
  const payload: ContentImportBijiRequest = {
    scope: importForm.scope,
    limit: importForm.limit,
  }
  if (importForm.scope === 'note_ids') {
    const ids = parseNoteIds()
    if (ids.length === 0) {
      ElMessage.warning('请填写至少 1 个笔记 ID')
      return
    }
    if (ids.length > 500) {
      ElMessage.warning('单次最多导入 500 个笔记 ID')
      return
    }
    payload.note_ids = ids
  } else {
    const refValue = importForm.scopeRef.trim()
    if (!refValue) {
      ElMessage.warning(importForm.scope === 'knowledge_base' ? '请填写知识库 ID' : '请填写目录 ID')
      return
    }
    payload.scope_ref = refValue
  }
  if (!Number.isInteger(importForm.limit) || importForm.limit < 1 || importForm.limit > 1000) {
    ElMessage.warning('单批数量上限需在 1–1000 之间')
    return
  }
  importSubmitting.value = true
  try {
    const result = await importContentDocumentsFromBiji(payload)
    const parts: string[] = []
    if (typeof result.imported_count === 'number') parts.push(`新增 ${result.imported_count}`)
    if (typeof result.duplicated_count === 'number') parts.push(`重复跳过 ${result.duplicated_count}`)
    if (typeof result.failed_count === 'number') parts.push(`失败 ${result.failed_count}`)
    if (result.job_id) parts.push(`任务 ${result.job_id}`)
    ElMessage.success(parts.length ? `已提交得到大脑导入：${parts.join('，')}` : '已提交得到大脑导入')
    importVisible.value = false
    filters.page = 1
    await fetchList()
  } catch {
    // 错误提示（含 422/42218 缺凭据）由请求层统一处理
  } finally {
    importSubmitting.value = false
  }
}

/* ---------- 本地上传 PDF / Word ---------- */

const uploadVisible = ref(false)
const uploadSubmitting = ref(false)
const uploadRef = ref<UploadInstance>()
const uploadFileList = ref<UploadUserFile[]>([])
const selectedFile = ref<File | null>(null)
const uploadTitle = ref('')
const uploadError = ref('')

function resetUpload(): void {
  uploadRef.value?.clearFiles()
  uploadFileList.value = []
  selectedFile.value = null
  uploadTitle.value = ''
  uploadError.value = ''
}

function openUploadDialog(): void {
  resetUpload()
  uploadVisible.value = true
}

function handleUploadChange(uploadFile: UploadFile): void {
  uploadError.value = ''
  const raw = uploadFile.raw
  if (!raw) return
  if (!/\.(pdf|doc|docx)$/i.test(raw.name)) {
    ElMessage.error('仅支持 PDF / Word 文件（.pdf/.doc/.docx）')
    resetUpload()
    return
  }
  selectedFile.value = raw
  uploadFileList.value = [uploadFile]
}

function handleUploadExceed(): void {
  ElMessage.warning('一次只能上传一个文件，请先移除已选文件')
}

function removeUploadFile(): void {
  resetUpload()
}

async function submitUpload(): Promise<void> {
  if (uploadSubmitting.value || !canImport.value) return
  const file = selectedFile.value
  if (!file) {
    ElMessage.warning('请先选择要上传的 PDF / Word 文件')
    return
  }
  uploadSubmitting.value = true
  uploadError.value = ''
  try {
    const result = await uploadContentDocument(file, { title: uploadTitle.value })
    const parts: string[] = []
    if (result.document_id) parts.push(`文档 #${result.document_id}`)
    if (result.media_type) parts.push(optionLabel(CONTENT_MEDIA_TYPE_OPTIONS, result.media_type))
    if (typeof result.word_count === 'number') parts.push(`${result.word_count} 字`)
    ElMessage.success(parts.length ? `已上传并解析：${parts.join('，')}` : '已上传并解析')
    uploadVisible.value = false
    filters.page = 1
    await fetchList()
  } catch (err) {
    uploadError.value = apiErrorText(err, '上传失败')
  } finally {
    uploadSubmitting.value = false
  }
}

/* ---------- 触发切片（单条 / 批量） ---------- */

function validateChunkParams(
  strategyInput: string,
  maxChars: number,
  overlapChars: number,
): ContentSliceTriggerChunkRequest | null {
  const strategy = strategyInput.trim() || 'v1'
  if (!Number.isInteger(maxChars) || maxChars < 100 || maxChars > 10000) {
    ElMessage.warning('单切片最大字符数需在 100–10000 之间')
    return null
  }
  if (!Number.isInteger(overlapChars) || overlapChars < 0 || overlapChars > 500) {
    ElMessage.warning('重叠字符数需在 0–500 之间')
    return null
  }
  return { chunk_strategy: strategy, max_chars: maxChars, overlap_chars: overlapChars }
}

function chunkResultText(result: ContentSliceTriggerChunkResult): string {
  if (typeof result.slice_count === 'number') return `切块完成，新建 ${result.slice_count} 个切片`
  if (result.job_id) return `已提交切块任务 ${result.job_id}`
  return '已提交切块任务'
}

const chunkVisible = ref(false)
const chunkSubmitting = ref(false)
const chunkTarget = ref<ContentDocument | null>(null)
const chunkForm = reactive({
  chunkStrategy: 'v1',
  maxChars: 1500,
  overlapChars: 0,
})

function openChunkDialog(doc: ContentDocument): void {
  chunkTarget.value = doc
  chunkForm.chunkStrategy = 'v1'
  chunkForm.maxChars = 1500
  chunkForm.overlapChars = 0
  chunkVisible.value = true
}

async function submitChunk(): Promise<void> {
  const doc = chunkTarget.value
  if (!doc || chunkSubmitting.value || !canSlice.value) return
  const payload = validateChunkParams(
    chunkForm.chunkStrategy,
    chunkForm.maxChars,
    chunkForm.overlapChars,
  )
  if (!payload) return
  chunkSubmitting.value = true
  try {
    const result = await triggerContentChunk(doc.id, payload)
    ElMessage.success(chunkResultText(result))
    chunkVisible.value = false
    await fetchList()
  } catch {
    // 错误提示（如 409/40902 状态冲突）由请求层统一处理
  } finally {
    chunkSubmitting.value = false
  }
}

interface BatchSliceItem {
  id: number
  title: string
  status: 'waiting' | 'running' | 'success' | 'failed'
  message: string
}

const batchVisible = ref(false)
const batchRunning = ref(false)
const batchItems = ref<BatchSliceItem[]>([])
const batchForm = reactive({
  chunkStrategy: 'v1',
  maxChars: 1500,
  overlapChars: 0,
})

const batchCompletedCount = computed(
  () => batchItems.value.filter((item) => item.status === 'success' || item.status === 'failed').length,
)
const batchSuccessCount = computed(
  () => batchItems.value.filter((item) => item.status === 'success').length,
)
const batchFailedCount = computed(
  () => batchItems.value.filter((item) => item.status === 'failed').length,
)
const batchProgress = computed(() =>
  batchItems.value.length
    ? Math.round((batchCompletedCount.value / batchItems.value.length) * 100)
    : 0,
)
const batchProgressStatus = computed<'success' | 'exception' | undefined>(() => {
  if (batchRunning.value || batchItems.value.length === 0) return undefined
  if (batchFailedCount.value > 0) return 'exception'
  if (batchCompletedCount.value === batchItems.value.length) return 'success'
  return undefined
})

function openBatchDialog(): void {
  if (!canSlice.value || selectedDocs.value.length === 0) return
  batchItems.value = selectedDocs.value.map((doc) => ({
    id: doc.id,
    title: doc.title,
    status: 'waiting',
    message: '',
  }))
  batchForm.chunkStrategy = 'v1'
  batchForm.maxChars = 1500
  batchForm.overlapChars = 0
  batchVisible.value = true
}

async function submitBatchSlice(): Promise<void> {
  if (batchRunning.value || !canSlice.value) return
  const payload = validateChunkParams(
    batchForm.chunkStrategy,
    batchForm.maxChars,
    batchForm.overlapChars,
  )
  if (!payload) return
  batchRunning.value = true
  for (const item of batchItems.value) {
    if (item.status !== 'waiting') continue
    item.status = 'running'
    try {
      const result = await triggerContentChunk(item.id, payload)
      item.status = 'success'
      item.message = chunkResultText(result)
    } catch (err) {
      item.status = 'failed'
      item.message = apiErrorText(err, '切块失败')
    }
  }
  batchRunning.value = false
  clearSelection()
  await fetchList()
}

function handleBatchClose(done: () => void): void {
  if (!batchRunning.value) done()
}

function batchStatusLabel(status: BatchSliceItem['status']): string {
  if (status === 'waiting') return '等待中'
  if (status === 'running') return '切块中'
  if (status === 'success') return '已完成'
  return '失败'
}

onMounted(() => {
  void fetchList()
  const raw = route.query.document_id
  if (typeof raw === 'string' && /^\d+$/.test(raw) && Number(raw) > 0) {
    openDetail(Number(raw))
  }
})

onUnmounted(() => {
  stopPolling()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>内容文档</h1>
        <p class="sub">
          内容中台原始/解析载体；支持得到大脑导入、本地 PDF/Word 上传与手动切块；共 {{ total }} 条
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="fetchList">刷新</el-button>
        <el-button v-if="canSlice" :disabled="selectedDocs.length === 0" @click="openBatchDialog">
          批量切片{{ selectedDocs.length ? `（${selectedDocs.length}）` : '' }}
        </el-button>
        <el-button v-if="canImport" :icon="Plus" @click="openImportDialog">得到大脑导入</el-button>
        <el-button v-if="canImport" type="primary" :icon="Upload" @click="openUploadDialog">
          上传文档
        </el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.keyword"
          class="keyword-input"
          maxlength="100"
          placeholder="搜索标题 / 摘要 / 正文"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select
          v-model="filters.sourceType"
          class="filter-select"
          placeholder="来源类型"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in CONTENT_SOURCE_TYPE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="filters.status"
          class="filter-select"
          placeholder="生命周期状态"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in CONTENT_DOCUMENT_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.sort" class="sort-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table
        ref="tableRef"
        v-loading="loading"
        :data="documents"
        row-key="id"
        :empty-text="tableEmptyText"
        @selection-change="handleSelectionChange"
      >
        <el-table-column v-if="canSlice" type="selection" width="44" reserve-selection />
        <el-table-column label="ID" width="76">
          <template #default="{ row }">
            <span class="mono">{{ row.id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="标题 / 摘要" min-width="240">
          <template #default="{ row }">
            <div class="cell-title">{{ row.title || '—' }}</div>
            <div v-if="row.summary" class="cell-sub">{{ row.summary }}</div>
          </template>
        </el-table-column>
        <el-table-column label="来源" width="150">
          <template #default="{ row }">
            <el-tag size="small" effect="plain" type="info">
              {{ optionLabel(CONTENT_SOURCE_TYPE_OPTIONS, row.source_type) }}
            </el-tag>
            <div v-if="row.source_id" class="cell-sub mono">{{ row.source_id }}</div>
          </template>
        </el-table-column>
        <el-table-column label="媒体" width="92">
          <template #default="{ row }">
            <span>{{ optionLabel(CONTENT_MEDIA_TYPE_OPTIONS, row.media_type) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="字数" width="86">
          <template #default="{ row }">
            <span class="mono">{{ row.word_count ?? '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="切片状态" width="130">
          <template #default="{ row }">
            <el-tag
              :type="CONTENT_DOCUMENT_STATUS_TAG[row.status as ContentDocumentStatus]"
              size="small"
              effect="light"
            >
              {{ optionLabel(CONTENT_DOCUMENT_STATUS_OPTIONS, row.status) }}
            </el-tag>
            <el-progress
              v-if="row.status === 'slicing'"
              class="status-progress"
              :percentage="100"
              :indeterminate="true"
              :duration="2"
              :show-text="false"
              :stroke-width="4"
            />
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="150" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="openDetail(row.id)">详情</el-button>
              <el-button
                v-if="canSlice"
                link
                type="success"
                size="small"
                :disabled="row.status === 'archived'"
                @click="openChunkDialog(row)"
              >
                切片
              </el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager">
        <span>共 {{ total }} 条</span>
        <el-pagination
          :current-page="filters.page"
          :page-size="filters.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="total"
          layout="sizes, prev, pager, next"
          background
          @current-change="handlePageChange"
          @size-change="handleSizeChange"
        />
      </div>
    </div>

    <!-- 文档详情 -->
    <el-drawer v-model="detailVisible" title="内容文档详情" size="640px" destroy-on-close>
      <div v-loading="detailLoading" class="drawer-body">
        <div v-if="detailError" class="detail-error">
          <span>{{ detailError }}</span>
          <el-button size="small" @click="loadDetail">重试</el-button>
        </div>
        <template v-if="detail">
          <el-descriptions :column="2" border size="small">
            <el-descriptions-item label="ID">
              <span class="mono">#{{ detail.id }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="状态">
              <el-tag
                :type="CONTENT_DOCUMENT_STATUS_TAG[detail.status]"
                size="small"
                effect="light"
              >
                {{ optionLabel(CONTENT_DOCUMENT_STATUS_OPTIONS, detail.status) }}
              </el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="来源类型">
              {{ optionLabel(CONTENT_SOURCE_TYPE_OPTIONS, detail.source_type) }}
            </el-descriptions-item>
            <el-descriptions-item label="来源 ID">
              <span class="mono">{{ detail.source_id || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="媒体类型">
              {{ optionLabel(CONTENT_MEDIA_TYPE_OPTIONS, detail.media_type) }}
            </el-descriptions-item>
            <el-descriptions-item label="字数">
              <span class="mono">{{ detail.word_count }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="标题" :span="2">{{ detail.title || '—' }}</el-descriptions-item>
            <el-descriptions-item label="摘要" :span="2">{{ detail.summary || '—' }}</el-descriptions-item>
            <el-descriptions-item label="来源链接" :span="2">
              <a
                v-if="detail.source_url"
                :href="detail.source_url"
                target="_blank"
                rel="noopener noreferrer"
                class="source-link"
              >
                {{ detail.source_url }}
              </a>
              <span v-else class="muted">—</span>
            </el-descriptions-item>
            <el-descriptions-item label="创建时间">
              <span class="mono">{{ formatDateTime(detail.created_at) }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="更新时间">
              <span class="mono">{{ formatDateTime(detail.updated_at) }}</span>
            </el-descriptions-item>
            <el-descriptions-item v-if="detailExtraText" label="扩展字段 extra" :span="2">
              <pre class="code-pre">{{ detailExtraText }}</pre>
            </el-descriptions-item>
          </el-descriptions>

          <div class="detail-section">
            <h3 class="section-label">正文内容（纯文本）</h3>
            <pre v-if="detail.content_text" class="content-pre">{{ detail.content_text }}</pre>
            <div v-else class="empty-inline">正文为空</div>
          </div>

          <div v-if="canSlice && detail.status !== 'archived'" class="drawer-actions">
            <el-button type="primary" size="small" @click="openChunkDialog(detail)">触发切片</el-button>
          </div>
        </template>
      </div>
    </el-drawer>

    <!-- 得到大脑导入 -->
    <el-dialog v-model="importVisible" title="得到大脑导入" width="520px" destroy-on-close>
      <el-form label-position="top">
        <el-form-item label="导入范围" required>
          <el-select v-model="importForm.scope" :disabled="importSubmitting">
            <el-option
              v-for="item in CONTENT_IMPORT_BIJI_SCOPE_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </el-select>
        </el-form-item>
        <el-form-item v-if="importForm.scope !== 'note_ids'" :label="importForm.scope === 'knowledge_base' ? '知识库 ID' : '目录 ID'" required>
          <el-input
            v-model="importForm.scopeRef"
            maxlength="128"
            :disabled="importSubmitting"
            :placeholder="importForm.scope === 'knowledge_base' ? '填写得到大脑知识库 ID' : '填写得到大脑目录 ID'"
          />
        </el-form-item>
        <el-form-item v-else label="笔记 ID 列表" required>
          <el-input
            v-model="importForm.noteIdsText"
            type="textarea"
            :rows="4"
            :disabled="importSubmitting"
            placeholder="多个笔记 ID 用换行或逗号分隔，最多 500 个"
          />
        </el-form-item>
        <el-form-item label="单批数量上限 limit">
          <el-input-number v-model="importForm.limit" :min="1" :max="1000" :step="50" :disabled="importSubmitting" />
        </el-form-item>
        <p class="form-hint">
          幂等键为来源类型与来源 ID；重复笔记会被跳过。AI Provider 凭据未配置时接口返回 422/42218。
        </p>
      </el-form>
      <template #footer>
        <el-button :disabled="importSubmitting" @click="importVisible = false">取消</el-button>
        <el-button type="primary" :loading="importSubmitting" @click="submitImport">开始导入</el-button>
      </template>
    </el-dialog>

    <!-- 本地上传 PDF / Word -->
    <el-dialog v-model="uploadVisible" title="上传 PDF / Word 文档" width="540px" destroy-on-close>
      <div class="dialog-body">
        <el-alert v-if="uploadError" :title="uploadError" type="error" show-icon :closable="false" />
        <el-form label-position="top">
          <el-form-item label="文档标题（可选）">
            <el-input
              v-model="uploadTitle"
              maxlength="200"
              :disabled="uploadSubmitting"
              placeholder="留空则使用文件名"
            />
          </el-form-item>
        </el-form>
        <el-upload
          ref="uploadRef"
          v-model:file-list="uploadFileList"
          class="uploader"
          drag
          action="#"
          :auto-upload="false"
          :limit="1"
          accept=".pdf,.doc,.docx"
          :show-file-list="false"
          :disabled="uploadSubmitting"
          :on-change="handleUploadChange"
          :on-exceed="handleUploadExceed"
        >
          <el-icon class="upload-icon"><UploadFilled /></el-icon>
          <div class="upload-text">将 PDF / Word 文件拖到此处，或 <em>点击选择</em></div>
          <div class="upload-hint">支持 .pdf / .doc / .docx；服务端解析纯文本后写入内容文档</div>
        </el-upload>
        <div v-if="selectedFile" class="selected-file">
          <el-icon class="file-icon"><Document /></el-icon>
          <div class="file-meta">
            <span class="file-name">{{ selectedFile.name }}</span>
            <span class="file-size">{{ formatBytes(selectedFile.size) }}</span>
          </div>
          <el-button text size="small" :disabled="uploadSubmitting" @click="removeUploadFile">移除</el-button>
        </div>
      </div>
      <template #footer>
        <el-button :disabled="uploadSubmitting" @click="uploadVisible = false">取消</el-button>
        <el-button type="primary" :loading="uploadSubmitting" :disabled="!selectedFile" @click="submitUpload">
          上传并解析
        </el-button>
      </template>
    </el-dialog>

    <!-- 单条触发切片 -->
    <el-dialog v-model="chunkVisible" title="触发切片" width="500px" destroy-on-close>
      <div v-if="chunkTarget" class="dialog-body">
        <div class="target-box">
          <span class="mono">#{{ chunkTarget.id }}</span>
          <span class="target-title">{{ chunkTarget.title || '未命名文档' }}</span>
        </div>
        <el-form label-position="top">
          <el-form-item label="切块规则版本 chunk_strategy">
            <el-input v-model="chunkForm.chunkStrategy" maxlength="16" :disabled="chunkSubmitting" placeholder="v1" />
          </el-form-item>
          <div class="form-grid">
            <el-form-item label="单切片最大字符数 max_chars">
              <el-input-number
                v-model="chunkForm.maxChars"
                :min="100"
                :max="10000"
                :step="100"
                :disabled="chunkSubmitting"
              />
            </el-form-item>
            <el-form-item label="相邻重叠字符数 overlap_chars">
              <el-input-number
                v-model="chunkForm.overlapChars"
                :min="0"
                :max="500"
                :step="10"
                :disabled="chunkSubmitting"
              />
            </el-form-item>
          </div>
        </el-form>
        <p class="form-hint">已存在切片时会删除旧切片后重新切块；异步执行时状态先置为切块中。</p>
      </div>
      <template #footer>
        <el-button :disabled="chunkSubmitting" @click="chunkVisible = false">取消</el-button>
        <el-button type="primary" :loading="chunkSubmitting" @click="submitChunk">开始切片</el-button>
      </template>
    </el-dialog>

    <!-- 批量切片 -->
    <el-dialog
      v-model="batchVisible"
      title="批量切片"
      width="620px"
      destroy-on-close
      :close-on-click-modal="false"
      :before-close="handleBatchClose"
    >
      <div class="dialog-body">
        <el-form label-position="top">
          <div class="form-grid-3">
            <el-form-item label="切块规则 chunk_strategy">
              <el-input v-model="batchForm.chunkStrategy" maxlength="16" :disabled="batchRunning" placeholder="v1" />
            </el-form-item>
            <el-form-item label="最大字符数 max_chars">
              <el-input-number
                v-model="batchForm.maxChars"
                :min="100"
                :max="10000"
                :step="100"
                :disabled="batchRunning"
              />
            </el-form-item>
            <el-form-item label="重叠字符数 overlap_chars">
              <el-input-number
                v-model="batchForm.overlapChars"
                :min="0"
                :max="500"
                :step="10"
                :disabled="batchRunning"
              />
            </el-form-item>
          </div>
        </el-form>

        <div class="batch-progress">
          <el-progress
            :percentage="batchProgress"
            :status="batchProgressStatus"
            :stroke-width="8"
            :show-text="false"
          />
          <div class="batch-progress-text">
            <span>进度 {{ batchCompletedCount }} / {{ batchItems.length }}</span>
            <span class="muted">成功 {{ batchSuccessCount }} · 失败 {{ batchFailedCount }}</span>
          </div>
        </div>

        <div class="batch-list">
          <div v-for="item in batchItems" :key="item.id" class="batch-item">
            <div class="batch-item-main">
              <span class="mono muted">#{{ item.id }}</span>
              <span class="batch-item-title">{{ item.title || '未命名文档' }}</span>
            </div>
            <div class="batch-item-state">
              <el-tag
                size="small"
                effect="light"
                :type="
                  item.status === 'success'
                    ? 'success'
                    : item.status === 'failed'
                      ? 'danger'
                      : item.status === 'running'
                        ? 'primary'
                        : 'info'
                "
              >
                {{ batchStatusLabel(item.status) }}
              </el-tag>
              <span v-if="item.message" class="batch-item-msg">{{ item.message }}</span>
            </div>
          </div>
        </div>
      </div>
      <template #footer>
        <el-button :disabled="batchRunning" @click="batchVisible = false">关闭</el-button>
        <el-button type="primary" :loading="batchRunning" @click="submitBatchSlice">开始切片</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.keyword-input {
  width: 240px;
}

.filter-select {
  width: 148px;
}

.sort-select {
  width: 160px;
}

.cell-title {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  line-height: 1.4;
}

.cell-sub {
  margin-top: 2px;
  overflow: hidden;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.status-progress {
  margin-top: var(--space-2);
}

.status-progress :deep(.el-progress-bar__outer) {
  background: var(--primary-soft);
}

.drawer-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.detail-error {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-xs);
  background: var(--red-soft);
  border: 1px solid var(--red);
  border-radius: var(--radius-sm);
}

.source-link {
  word-break: break-all;
}

.detail-section {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.section-label {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.content-pre,
.code-pre {
  margin: 0;
  padding: var(--space-4);
  overflow: auto;
  color: var(--text);
  font-family: var(--mono);
  font-size: var(--font-size-xs);
  line-height: 1.7;
  white-space: pre-wrap;
  word-break: break-word;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.content-pre {
  max-height: 52vh;
}

.code-pre {
  max-height: 220px;
}

.empty-inline {
  padding: var(--space-6);
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
  background: var(--panel-2);
  border: 1px dashed var(--line);
  border-radius: var(--radius-sm);
}

.drawer-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-3);
}

.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.target-box {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-3) var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.target-title {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}

.uploader :deep(.el-upload-dragger) {
  padding: var(--space-7);
  background: var(--panel-2);
  border-color: var(--line);
}

.uploader :deep(.el-upload-dragger:hover) {
  border-color: var(--primary);
}

.upload-icon {
  color: var(--primary);
  font-size: 28px;
}

.upload-text {
  margin-top: var(--space-2);
  color: var(--text-2);
  font-size: var(--font-size-sm);
}

.upload-text em {
  color: var(--primary);
  font-style: normal;
}

.upload-hint {
  margin-top: var(--space-1);
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.selected-file {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-3) var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.file-icon {
  color: var(--primary);
  font-size: 20px;
}

.file-meta {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.file-name {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.file-size {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.batch-progress {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.batch-progress-text {
  display: flex;
  justify-content: space-between;
  gap: var(--space-3);
  font-size: var(--font-size-xs);
}

.batch-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  max-height: 280px;
  overflow: auto;
}

.batch-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  padding: var(--space-2) var(--space-3);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.batch-item-main {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  min-width: 0;
}

.batch-item-title {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.batch-item-state {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  flex-shrink: 0;
}

.batch-item-msg {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

@media (max-width: 900px) {
  .keyword-input {
    width: 100%;
  }

  .filter-select,
  .sort-select {
    width: 100%;
  }
}
</style>
