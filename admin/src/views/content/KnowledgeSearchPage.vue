<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { ArrowDown, ArrowUp, Document, Search, View } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  downloadDocument,
  listDocuments,
  searchKnowledge,
  searchKnowledgeText,
  searchKnowledgeVector,
  type ContentDocument,
  type KnowledgeSearchResult,
} from '@/api/content-flow'
import ContentDocumentPreview from './components/ContentDocumentPreview.vue'
import { fileTypeLabel } from './contentUtils'

type Mode = 'hybrid' | 'text' | 'vector'

const mode = ref<Mode>('hybrid')
const query = ref('')
const topK = ref(10)
const useReranker = ref(true)
const selectedDocIds = ref<string[]>([])
const documents = ref<ContentDocument[]>([])
const docsLoading = ref(false)
const docsError = ref('')
const docsLoaded = ref(false)

const loading = ref(false)
const searched = ref(false)
const error = ref('')
const results = ref<KnowledgeSearchResult[]>([])
const total = ref(0)
const expanded = ref<Record<string, boolean>>({})
const preview = ref<{ url: string; fileName: string; fileType?: string; title?: string } | null>(null)
const previewLoadingId = ref('')

const hasQuery = computed(() => query.value.trim().length > 0)
const docTitleById = computed(() => new Map(documents.value.map((d) => [d.id, d.title])))

async function loadDocuments(): Promise<void> {
  docsLoading.value = true
  docsError.value = ''
  try {
    const res = await listDocuments({ page: 1, page_size: 200, status: 'completed' })
    documents.value = res.items
    docsLoaded.value = true
  } catch (err) {
    docsError.value = contentFlowErrorText(err, '加载文档列表失败')
  } finally {
    docsLoading.value = false
  }
}

async function runSearch(): Promise<void> {
  const text = query.value.trim()
  if (!text) return
  loading.value = true
  error.value = ''
  searched.value = true
  expanded.value = {}
  try {
    const base = {
      query: text,
      top_k: topK.value,
    }
    const res =
      mode.value === 'text'
        ? await searchKnowledgeText({ ...base, document_ids: selectedDocIds.value })
        : mode.value === 'vector'
          ? await searchKnowledgeVector({ ...base, document_ids: selectedDocIds.value })
          : await searchKnowledge({
              ...base,
              use_reranker: useReranker.value,
              filters: selectedDocIds.value.length ? { document_ids: selectedDocIds.value } : undefined,
            })
    results.value = res.results
    total.value = res.total
  } catch (err) {
    error.value = contentFlowErrorText(err, '检索失败，请稍后重试')
    results.value = []
    total.value = 0
  } finally {
    loading.value = false
  }
}

function toggleExpand(id: string): void {
  expanded.value = { ...expanded.value, [id]: !expanded.value[id] }
}

function scoreClass(score: number): string {
  if (score >= 0.75) return 'tone-emerald'
  if (score >= 0.5) return 'tone-amber'
  return 'tone-muted'
}

function scoreText(score: number): string {
  return Number.isFinite(score) ? score.toFixed(3) : '—'
}

function sourceLabel(source: string): string {
  const map: Record<string, string> = {
    hybrid: '混合检索',
    text: '全文检索',
    vector: '向量检索',
    keyword: '关键词',
    semantic: '语义',
  }
  return map[source] ?? source
}

function highlightParts(result: KnowledgeSearchResult): string[] {
  if (result.highlight_content && result.highlight_content.length > 0) return result.highlight_content
  return []
}

async function openPreview(result: KnowledgeSearchResult): Promise<void> {
  if (previewLoadingId.value) return
  previewLoadingId.value = result.document_id
  try {
    const res = await downloadDocument(result.document_id)
    if (!res.url) {
      ElMessage.error('未获取到文档预览地址')
      return
    }
    preview.value = {
      url: res.url,
      fileName: result.file_name,
      fileType: result.file_type,
      title: result.document_title || docTitleById.value.get(result.document_id),
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '获取文档预览地址失败'))
  } finally {
    previewLoadingId.value = ''
  }
}

onMounted(() => {
  void loadDocuments()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>知识检索</h1>
        <p class="sub">基于知识库文档的智能检索，支持混合、全文、向量三种检索模式</p>
      </div>
    </header>

    <div class="card search-card">
      <div class="mode-row">
        <el-radio-group v-model="mode" size="default">
          <el-radio-button value="hybrid">混合检索</el-radio-button>
          <el-radio-button value="text">全文检索</el-radio-button>
          <el-radio-button value="vector">向量检索</el-radio-button>
        </el-radio-group>
        <span class="content-muted">在知识库中查找与问题最相关的文档片段</span>
      </div>

      <div class="query-row">
        <el-input
          v-model="query"
          type="textarea"
          :rows="3"
          resize="none"
          placeholder="输入问题或关键词，例如：品牌定位、产品卖点、客户案例……（Ctrl + Enter 检索）"
          @keydown.ctrl.enter.prevent="runSearch"
        />
        <div class="query-side">
          <div class="side-field">
            <label class="side-label">返回数量</label>
            <el-input-number v-model="topK" :min="1" :max="50" size="small" controls-position="right" />
          </div>
          <el-checkbox v-if="mode === 'hybrid'" v-model="useReranker" size="small">启用重排序</el-checkbox>
          <el-button type="primary" :icon="Search" :loading="loading" :disabled="!hasQuery" @click="runSearch">
            开始检索
          </el-button>
        </div>
      </div>

      <div class="doc-filter">
        <div class="filter-head">
          <span class="filter-title">限定文档范围（可选）</span>
          <span v-if="selectedDocIds.length > 0" class="content-muted">已选 {{ selectedDocIds.length }} 篇</span>
          <el-button v-if="selectedDocIds.length > 0" link type="primary" size="small" @click="selectedDocIds = []">
            清空
          </el-button>
          <el-button link type="primary" size="small" :loading="docsLoading" @click="loadDocuments">刷新文档</el-button>
        </div>
        <p v-if="docsError" class="filter-error">
          {{ docsError }}
          <el-button link type="primary" size="small" @click="loadDocuments">重试</el-button>
        </p>
        <div v-else-if="docsLoading && !docsLoaded" class="filter-loading">
          <el-skeleton :rows="1" animated />
        </div>
        <p v-else-if="documents.length === 0" class="content-muted">知识库暂无已完成解析的文档，检索将覆盖全部内容。</p>
        <el-select
          v-else
          v-model="selectedDocIds"
          multiple
          collapse-tags
          collapse-tags-tooltip
          filterable
          clearable
          placeholder="全部文档"
          style="width: 100%"
        >
          <el-option v-for="doc in documents" :key="doc.id" :label="doc.title" :value="doc.id" />
        </el-select>
      </div>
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

    <div v-else-if="searched && results.length === 0" class="card">
      <div class="content-state">
        <el-empty description="未找到相关内容，尝试更换关键词或检索模式" :image-size="80" />
      </div>
    </div>

    <template v-else-if="results.length > 0">
      <div class="result-head">
        <span>检索结果 <strong>{{ total }}</strong> 条</span>
        <span class="content-muted">当前模式：{{ mode === 'hybrid' ? '混合检索' : mode === 'text' ? '全文检索' : '向量检索' }}</span>
      </div>
      <div class="result-list">
        <article v-for="result in results" :key="result.chunk_id" class="card result-card">
          <header class="result-card-head">
            <div class="result-title-row">
              <span class="doc-icon"><el-icon><Document /></el-icon></span>
              <h3 class="result-title">{{ result.document_title || result.file_name }}</h3>
              <span class="content-badge" :class="scoreClass(result.score)">
                相关度 {{ scoreText(result.score) }}
              </span>
              <span class="content-badge tone-primary">{{ sourceLabel(result.source) }}</span>
              <span class="content-tag">{{ fileTypeLabel(result.file_type) }}</span>
            </div>
            <div class="result-actions">
              <el-button
                link
                type="primary"
                size="small"
                :icon="View"
                :loading="previewLoadingId === result.document_id"
                @click="openPreview(result)"
              >
                查看原文
              </el-button>
            </div>
          </header>
          <p class="result-meta">
            {{ result.file_name }}
            <template v-if="result.document_id"> · 文档 ID：{{ result.document_id }}</template>
          </p>
          <div class="result-content" :class="{ 'is-expanded': expanded[result.chunk_id] }">
            <p>{{ result.content }}</p>
          </div>
          <div v-if="highlightParts(result).length > 0" class="highlight-row">
            <span class="highlight-label">命中片段</span>
            <p class="highlight-text">{{ highlightParts(result)[0] }}</p>
          </div>
          <button type="button" class="expand-btn" @click="toggleExpand(result.chunk_id)">
            <el-icon><component :is="expanded[result.chunk_id] ? ArrowUp : ArrowDown" /></el-icon>
            {{ expanded[result.chunk_id] ? '收起' : '展开全文' }}
          </button>
        </article>
      </div>
    </template>

    <div v-else class="card">
      <div class="content-state">
        <el-empty description="输入问题开始检索知识库" :image-size="80" />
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

.search-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  padding: var(--space-5) var(--space-6);
}

.mode-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.query-row {
  display: flex;
  align-items: flex-start;
  gap: var(--space-4);
}

.query-row :deep(.el-textarea) {
  flex: 1;
}

.query-side {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-2);
  width: 150px;
  flex-shrink: 0;
}

.side-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  width: 100%;
}

.side-label {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.doc-filter {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding-top: var(--space-4);
  border-top: 1px solid var(--line-2);
}

.filter-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.filter-title {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.filter-error {
  margin: 0;
  color: var(--red);
  font-size: var(--font-size-xs);
}

.filter-loading {
  padding: var(--space-2) 0;
}

.result-loading {
  padding: var(--space-6);
}

.result-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  color: var(--text-2);
  font-size: var(--font-size-sm);
}

.result-head strong {
  color: var(--primary-deep);
}

.result-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.result-card {
  gap: var(--space-2);
  padding: var(--space-5);
}

.result-card-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-3);
}

.result-title-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  min-width: 0;
}

.doc-icon {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 28px;
  height: 28px;
  color: var(--primary-deep);
  font-size: 14px;
  background: var(--primary-soft);
  border-radius: var(--radius-md);
}

.result-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.result-actions {
  flex-shrink: 0;
}

.result-meta {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.result-content {
  position: relative;
  max-height: 110px;
  overflow: hidden;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  line-height: 1.7;
}

.result-content.is-expanded {
  max-height: none;
}

.result-content p {
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.result-content:not(.is-expanded)::after {
  position: absolute;
  right: 0;
  bottom: 0;
  left: 0;
  height: 40px;
  background: linear-gradient(to bottom, transparent, var(--panel));
  content: '';
  pointer-events: none;
}

.highlight-row {
  padding: var(--space-3);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.highlight-label {
  display: inline-block;
  margin-bottom: 4px;
  color: var(--amber-deep);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
}

.highlight-text {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  line-height: 1.6;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.expand-btn {
  display: inline-flex;
  align-items: center;
  align-self: flex-start;
  gap: 4px;
  padding: 0;
  color: var(--primary-deep);
  font-size: var(--font-size-xs);
  background: transparent;
  border: 0;
  cursor: pointer;
}

@media (max-width: 900px) {
  .query-row {
    flex-direction: column;
  }
  .query-side {
    flex-direction: row;
    align-items: center;
    width: 100%;
  }
  .side-field {
    width: 130px;
  }
}
</style>
