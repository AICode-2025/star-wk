<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { Search } from '@element-plus/icons-vue'
import {
  convertContentSlicesToDraft,
  listContentDocuments,
  searchContentSlices,
} from '@/api/content'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import type {
  ContentDocument,
  ContentSliceMergeStrategy,
  ContentSliceSearchResult,
  ContentSliceToDraftResult,
} from '@/types'
import { CONTENT_SLICE_MERGE_STRATEGY_OPTIONS } from '@/constants/enums'
import { apiErrorText } from '@/utils/errors'

const router = useRouter()
const userStore = useUserStore()

const canManage = computed(() => userStore.hasPermission('content.slices.manage'))

const documents = ref<ContentDocument[]>([])
const documentsLoading = ref(false)

async function loadDocumentOptions(): Promise<void> {
  documentsLoading.value = true
  try {
    const result = await listContentDocuments({ page: 1, page_size: 100, sort: 'created_at:desc' })
    documents.value = result.list
  } catch {
    // 文档下拉加载失败提示由请求层统一处理，保留空列表
    documents.value = []
  } finally {
    documentsLoading.value = false
  }
}

const filters = reactive({
  keyword: '',
  documentId: '' as number | '',
  topN: 20,
})

const results = ref<ContentSliceSearchResult[]>([])
const total = ref(0)
const searchedKeyword = ref('')
const searched = ref(false)
const loading = ref(false)
const error = ref('')
let searchSeq = 0

const tableRef = ref<{ clearSelection: () => void } | null>(null)
const selectedSlices = ref<ContentSliceSearchResult[]>([])

function handleSelectionChange(rows: ContentSliceSearchResult[]): void {
  selectedSlices.value = rows
}

function clearSelection(): void {
  tableRef.value?.clearSelection()
  selectedSlices.value = []
}

async function runSearch(): Promise<void> {
  const keyword = filters.keyword.trim()
  if (!keyword) {
    ElMessage.warning('请输入检索关键词')
    return
  }
  if (!Number.isInteger(filters.topN) || filters.topN < 1 || filters.topN > 100) {
    ElMessage.warning('返回条数 TopN 需在 1–100 之间')
    return
  }
  const seq = ++searchSeq
  loading.value = true
  error.value = ''
  try {
    const data = await searchContentSlices({
      keyword,
      document_id: filters.documentId === '' ? undefined : filters.documentId,
      top_n: filters.topN,
    })
    if (seq !== searchSeq) return
    results.value = data.results ?? []
    total.value = typeof data.total === 'number' ? data.total : results.value.length
    searchedKeyword.value = data.keyword || keyword
    searched.value = true
    clearSelection()
  } catch (err) {
    if (seq !== searchSeq) return
    error.value = apiErrorText(err, '切片检索失败')
  } finally {
    if (seq === searchSeq) loading.value = false
  }
}

function retrySearch(): void {
  void runSearch()
}

function resetSearch(): void {
  searchSeq += 1
  filters.keyword = ''
  filters.documentId = ''
  filters.topN = 20
  results.value = []
  total.value = 0
  searchedKeyword.value = ''
  searched.value = false
  loading.value = false
  error.value = ''
  clearSelection()
}

const tableEmptyText = computed(() => {
  if (loading.value) return ''
  if (error.value && results.value.length === 0) return '加载失败，请点击重试'
  if (!searched.value) return '请输入关键词后开始检索'
  return '未检索到匹配切片'
})

function formatScore(value?: number | null): string {
  if (typeof value !== 'number' || Number.isNaN(value)) return '—'
  return value.toFixed(4)
}

/* ---------- 切片详情 ---------- */

const detailVisible = ref(false)
const detailSlice = ref<ContentSliceSearchResult | null>(null)

function openDetail(row: ContentSliceSearchResult): void {
  detailSlice.value = row
  detailVisible.value = true
}

function goDocument(documentId: number): void {
  void router.push({ path: '/content/documents', query: { document_id: String(documentId) } })
}

/* ---------- 转资讯草稿（单条 / 批量） ---------- */

const draftVisible = ref(false)
const draftSubmitting = ref(false)
const draftSlices = ref<ContentSliceSearchResult[]>([])
const draftTitle = ref('')
const draftStrategy = ref<ContentSliceMergeStrategy>('as_is')
const draftResult = ref<ContentSliceToDraftResult | null>(null)
const draftError = ref('')

const draftDocumentId = computed(() => draftSlices.value[0]?.document_id ?? null)
const draftDocumentTitle = computed(() => {
  const first = draftSlices.value[0]
  if (!first) return '—'
  return first.document_title || `#${first.document_id}`
})
const draftSeqText = computed(() =>
  draftSlices.value.map((item) => item.chunk_seq).join('、'),
)

function openDraftDialog(slices: ContentSliceSearchResult[]): void {
  if (!canManage.value) return
  if (slices.length === 0) {
    ElMessage.warning('请先选择切片')
    return
  }
  const documentIds = new Set(slices.map((item) => item.document_id))
  if (documentIds.size > 1) {
    ElMessage.warning('批量转草稿仅支持同一文档下的切片，请重新选择')
    return
  }
  draftSlices.value = [...slices].sort((a, b) => a.chunk_seq - b.chunk_seq)
  draftTitle.value = ''
  draftStrategy.value = 'as_is'
  draftResult.value = null
  draftError.value = ''
  draftVisible.value = true
}

async function submitDraft(): Promise<void> {
  if (draftSubmitting.value || !canManage.value || draftDocumentId.value === null) return
  draftSubmitting.value = true
  draftError.value = ''
  try {
    const result = await convertContentSlicesToDraft({
      document_id: draftDocumentId.value,
      slice_ids: draftSlices.value.map((item) => item.slice_id),
      draft_title: draftTitle.value.trim() || undefined,
      merge_strategy: draftStrategy.value,
    })
    draftResult.value = result
    ElMessage.success(`已生成资讯草稿 #${result.article_id}（${result.slice_count} 个切片）`)
  } catch (err) {
    draftError.value = apiErrorText(err, '转草稿失败')
  } finally {
    draftSubmitting.value = false
  }
}

function goArticle(): void {
  if (!draftResult.value) return
  draftVisible.value = false
  void router.push(`/articles/${draftResult.value.article_id}`)
}

onMounted(() => {
  void loadDocumentOptions()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>切片检索</h1>
        <p class="sub">
          对切片正文做 MySQL ngram 全文召回，支持按文档过滤与 TopN 排序；共 {{ total }} 条结果
        </p>
      </div>
      <div class="page-actions">
        <el-button
          v-if="canManage"
          :disabled="selectedSlices.length === 0"
          @click="openDraftDialog(selectedSlices)"
        >
          批量转草稿{{ selectedSlices.length ? `（${selectedSlices.length}）` : '' }}
        </el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.keyword"
          class="keyword-input"
          maxlength="100"
          placeholder="全文关键字（必填）"
          clearable
          :prefix-icon="Search"
          @keyup.enter="runSearch"
        />
        <el-select
          v-model="filters.documentId"
          class="doc-select"
          placeholder="全部文档"
          filterable
          clearable
          :loading="documentsLoading"
        >
          <el-option
            v-for="doc in documents"
            :key="doc.id"
            :label="`${doc.title || '未命名文档'}（#${doc.id}）`"
            :value="doc.id"
          />
        </el-select>
        <el-input-number
          v-model="filters.topN"
          class="topn-input"
          :min="1"
          :max="100"
          :step="10"
          controls-position="right"
        />
        <span class="spacer" />
        <el-button type="primary" :icon="Search" :loading="loading" @click="runSearch">检索</el-button>
        <el-button link @click="resetSearch">清空</el-button>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retrySearch" />

      <el-table
        ref="tableRef"
        v-loading="loading"
        :data="results"
        row-key="slice_id"
        :empty-text="tableEmptyText"
        @selection-change="handleSelectionChange"
      >
        <el-table-column v-if="canManage" type="selection" width="44" />
        <el-table-column label="归属文档" min-width="200">
          <template #default="{ row }">
            <div class="cell-title">{{ row.document_title || `文档 #${row.document_id}` }}</div>
            <div class="cell-sub mono">文档 #{{ row.document_id }}</div>
          </template>
        </el-table-column>
        <el-table-column label="切片" width="120">
          <template #default="{ row }">
            <div class="mono">seq {{ row.chunk_seq }}</div>
            <div class="cell-sub mono">#{{ row.slice_id }}</div>
          </template>
        </el-table-column>
        <el-table-column label="正文摘要" min-width="300">
          <template #default="{ row }">
            <div class="excerpt">{{ row.text_excerpt || '—' }}</div>
          </template>
        </el-table-column>
        <el-table-column label="偏移（字节）" width="150">
          <template #default="{ row }">
            <span class="mono">{{ row.offset_start }} ~ {{ row.offset_end }}</span>
          </template>
        </el-table-column>
        <el-table-column label="分数" width="96">
          <template #default="{ row }">
            <span class="mono">{{ formatScore(row.score) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="150" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="openDetail(row)">详情</el-button>
              <el-button
                v-if="canManage"
                link
                type="success"
                size="small"
                @click="openDraftDialog([row])"
              >
                转草稿
              </el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>

      <div v-if="searched && !error" class="pager">
        <span>关键词「{{ searchedKeyword }}」· 实际召回 {{ total }} 条</span>
        <span class="muted">TopN 上限 {{ filters.topN }}</span>
      </div>
    </div>

    <!-- 切片详情 -->
    <el-drawer v-model="detailVisible" title="切片详情" size="600px" destroy-on-close>
      <div v-if="detailSlice" class="drawer-body">
        <el-descriptions :column="2" border size="small">
          <el-descriptions-item label="切片 ID">
            <span class="mono">#{{ detailSlice.slice_id }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="分片序号">
            <span class="mono">{{ detailSlice.chunk_seq }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="归属文档" :span="2">
            <span>{{ detailSlice.document_title || `文档 #${detailSlice.document_id}` }}</span>
            <span class="muted mono"> #{{ detailSlice.document_id }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="偏移起点（UTF-8 字节）">
            <span class="mono">{{ detailSlice.offset_start }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="偏移终点（UTF-8 字节）">
            <span class="mono">{{ detailSlice.offset_end }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="融合分数">
            <span class="mono">{{ formatScore(detailSlice.score) }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="全文 / 向量分数">
            <span class="mono">
              {{ formatScore(detailSlice.score_fulltext) }} / {{ formatScore(detailSlice.score_vector) }}
            </span>
          </el-descriptions-item>
          <el-descriptions-item label="正文摘要" :span="2">
            <pre class="content-pre">{{ detailSlice.text_excerpt || '—' }}</pre>
          </el-descriptions-item>
        </el-descriptions>

        <div class="drawer-actions">
          <el-button size="small" @click="goDocument(detailSlice.document_id)">查看来源文档</el-button>
          <el-button
            v-if="canManage"
            type="primary"
            size="small"
            @click="openDraftDialog([detailSlice])"
          >
            转为资讯草稿
          </el-button>
        </div>
      </div>
    </el-drawer>

    <!-- 转资讯草稿 -->
    <el-dialog v-model="draftVisible" title="转为资讯草稿" width="520px" destroy-on-close>
      <div v-if="draftResult" class="dialog-body">
        <el-result icon="success" title="资讯草稿已生成" :sub-title="`草稿 #${draftResult.article_id}，共 ${draftResult.slice_count} 个切片`">
          <template #extra>
            <el-button type="primary" @click="goArticle">查看资讯草稿</el-button>
            <el-button @click="draftVisible = false">关闭</el-button>
          </template>
        </el-result>
      </div>
      <div v-else class="dialog-body">
        <el-alert v-if="draftError" :title="draftError" type="error" show-icon :closable="false" />
        <div class="target-box">
          <div class="target-main">
            <span class="target-title">{{ draftDocumentTitle }}</span>
            <span class="muted mono">#{{ draftDocumentId }}</span>
          </div>
          <div class="target-meta">
            已选 {{ draftSlices.length }} 个切片 · 分片序号 {{ draftSeqText || '—' }}
          </div>
        </div>
        <el-form label-position="top">
          <el-form-item label="草稿标题 draft_title（可选）">
            <el-input
              v-model="draftTitle"
              maxlength="200"
              :disabled="draftSubmitting"
              placeholder="留空则由后端按文档标题自动生成"
            />
          </el-form-item>
          <el-form-item label="合成策略 merge_strategy">
            <el-select v-model="draftStrategy" :disabled="draftSubmitting">
              <el-option
                v-for="item in CONTENT_SLICE_MERGE_STRATEGY_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </el-form-item>
        </el-form>
        <p class="form-hint">
          将选中切片按分片序号升序合成为资讯草稿（type=article，source_type=content_hub），初始状态为 draft。
        </p>
      </div>
      <template v-if="!draftResult" #footer>
        <el-button :disabled="draftSubmitting" @click="draftVisible = false">取消</el-button>
        <el-button type="primary" :loading="draftSubmitting" @click="submitDraft">生成草稿</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.keyword-input {
  width: 260px;
}

.doc-select {
  width: 240px;
}

.topn-input {
  width: 130px;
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

.excerpt {
  display: -webkit-box;
  overflow: hidden;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  line-height: 1.6;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}

.drawer-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.content-pre {
  margin: 0;
  padding: var(--space-4);
  max-height: 46vh;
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
  flex-direction: column;
  gap: var(--space-1);
  padding: var(--space-3) var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.target-main {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  flex-wrap: wrap;
}

.target-title {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}

.target-meta {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

@media (max-width: 900px) {
  .keyword-input,
  .doc-select,
  .topn-input {
    width: 100%;
  }
}
</style>
