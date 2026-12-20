<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { ArrowLeft, Refresh } from '@element-plus/icons-vue'
import ImportStatusTag from '@/components/ImportStatusTag.vue'
import {
  batchConvertBijiItems,
  convertBijiItem,
  getBijiImportJob,
  retryBijiImportFailed,
} from '@/api/biji'
import { ApiError } from '@/api/http'
import type { BijiConvertBatchItem, BijiImportItem, BijiImportJobDetail } from '@/types'
import { BIJI_MODE_OPTIONS, BIJI_SCOPE_OPTIONS, optionLabel } from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const route = useRoute()
const router = useRouter()
const adminContractVersion = __ADMIN_CONTRACT_VERSION__

const jobId = computed(() => Number(route.params.job_id))
const loading = ref(false)
const loadingError = ref('')
const detail = ref<BijiImportJobDetail | null>(null)
const actionLoading = ref<'retry-all' | null>(null)
const retryingItemId = ref<number | null>(null)
const convertingKnowledgeId = ref<number | null>(null)
const batchConverting = ref(false)
const conversionResults = ref<Record<number, BijiConvertBatchItem>>({})
const tableRef = ref<{ clearSelection: () => void } | null>(null)
const selectedItems = ref<BijiImportItem[]>([])

const job = computed(() => detail.value?.job ?? null)
const canRetryAll = computed(() => {
  const current = job.value
  if (!current) return false
  return (current.status === 'failed' || current.status === 'partial_failed') && current.failed_count > 0
})
const convertibleItems = computed(() => (detail.value?.items ?? []).filter(isConvertibleItem))

function isConvertibleItem(item: BijiImportItem): boolean {
  return item.status === 'success' && typeof item.knowledge_id === 'number' && item.knowledge_id > 0
}

function conversionResultFor(item: BijiImportItem): BijiConvertBatchItem | null {
  if (!item.knowledge_id) return null
  return conversionResults.value[item.knowledge_id] ?? null
}

function handleSelectionChange(rows: BijiImportItem[]): void {
  selectedItems.value = rows
}

async function loadDetail(): Promise<void> {
  if (!Number.isInteger(jobId.value) || jobId.value < 1) {
    loadingError.value = '导入任务 ID 非法'
    detail.value = null
    return
  }
  loading.value = true
  loadingError.value = ''
  try {
    detail.value = await getBijiImportJob(jobId.value)
    tableRef.value?.clearSelection()
    selectedItems.value = []
  } catch (error) {
    detail.value = null
    loadingError.value = error instanceof ApiError ? error.message : '加载得到大脑导入任务详情失败'
  } finally {
    loading.value = false
  }
}

function goList(): void {
  void router.push({ name: 'integrations' })
}

function canRetryItem(item: BijiImportItem): boolean {
  return item.status === 'failed' && item.retry_count < 3
}

async function handleRetryAll(): Promise<void> {
  const current = job.value
  if (!current || actionLoading.value) return
  try {
    await ElMessageBox.confirm(
      `确认重试任务 #${current.job_id} 的全部失败子项（${current.failed_count} 条）？按 note_id 重新只读拉取并 upsert knowledge_item；存在已达 3 次上限的失败项时请求将被拒绝。`,
      '重试失败项',
      { type: 'warning', confirmButtonText: '确认重试', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  actionLoading.value = 'retry-all'
  try {
    detail.value = await retryBijiImportFailed(current.job_id, { confirm: true })
    ElMessage.success('失败子项已重试')
    tableRef.value?.clearSelection()
    selectedItems.value = []
  } catch (error) {
    ElMessage.error(error instanceof ApiError ? error.message : '重试失败')
  } finally {
    actionLoading.value = null
  }
}

async function handleRetryItem(item: BijiImportItem): Promise<void> {
  if (actionLoading.value || retryingItemId.value !== null) return
  if (item.status !== 'failed' || item.retry_count >= 3) return
  try {
    await ElMessageBox.confirm(
      `确认仅重试失败子项 #${item.item_id}${item.title ? `（${item.title}）` : ''}？当前已重试 ${item.retry_count} 次，上限 3 次。`,
      '重试失败子项',
      { type: 'warning', confirmButtonText: '确认重试', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  retryingItemId.value = item.item_id
  try {
    detail.value = await retryBijiImportFailed(jobId.value, {
      confirm: true,
      item_ids: [item.item_id],
    })
    ElMessage.success(`子项 #${item.item_id} 已重试`)
    tableRef.value?.clearSelection()
    selectedItems.value = []
  } catch (error) {
    ElMessage.error(error instanceof ApiError ? error.message : '重试子项失败')
  } finally {
    retryingItemId.value = null
  }
}

function setConversionResult(knowledgeId: number, result: BijiConvertBatchItem): void {
  conversionResults.value = { ...conversionResults.value, [knowledgeId]: result }
}

async function handleConvertItem(item: BijiImportItem): Promise<void> {
  if (!isConvertibleItem(item) || convertingKnowledgeId.value !== null || batchConverting.value || actionLoading.value) return
  const knowledgeId = item.knowledge_id as number
  convertingKnowledgeId.value = knowledgeId
  try {
    const result = await convertBijiItem(knowledgeId)
    setConversionResult(knowledgeId, {
      knowledge_id: knowledgeId,
      success: true,
      article_id: result.article_id,
      status: result.status,
      error_code: null,
      error_message: null,
    })
    ElMessage.success(`素材 #${knowledgeId} 已生成资讯草稿 #${result.article_id}`)
  } catch (error) {
    const message = error instanceof ApiError ? error.message : '生成文章失败'
    setConversionResult(knowledgeId, {
      knowledge_id: knowledgeId,
      success: false,
      article_id: null,
      status: null,
      error_code: error instanceof ApiError ? error.code : null,
      error_message: message,
    })
    ElMessage.error(message)
  } finally {
    convertingKnowledgeId.value = null
  }
}

async function handleBatchConvert(): Promise<void> {
  if (batchConverting.value || convertingKnowledgeId.value !== null || actionLoading.value) return
  const knowledgeIds = selectedItems.value
    .filter(isConvertibleItem)
    .map((item) => item.knowledge_id as number)
  if (!knowledgeIds.length) {
    ElMessage.warning('请先选择至少一条成功素材')
    return
  }
  if (knowledgeIds.length > 200) {
    ElMessage.warning('单次批量转换最多 200 条')
    return
  }
  try {
    await ElMessageBox.confirm(
      `确认将选中的 ${knowledgeIds.length} 条成功素材转换为资讯草稿？将创建 draft 文章（type=article、source_type=import_biji），不自动发布、不写权益。`,
      '批量生成文章',
      { type: 'warning', confirmButtonText: '确认生成', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  batchConverting.value = true
  try {
    const result = await batchConvertBijiItems({ knowledge_ids: knowledgeIds })
    const next = { ...conversionResults.value }
    for (const entry of result.results) {
      next[entry.knowledge_id] = entry
    }
    conversionResults.value = next
    if (result.failed_count > 0) {
      ElMessage.warning(`批量转换完成：成功 ${result.success_count} 条，失败 ${result.failed_count} 条`)
    } else {
      ElMessage.success(`批量转换完成：成功 ${result.success_count} 条`)
    }
    tableRef.value?.clearSelection()
    selectedItems.value = []
  } catch (error) {
    ElMessage.error(error instanceof ApiError ? error.message : '批量生成文章失败')
  } finally {
    batchConverting.value = false
  }
}

function goArticle(articleId: number): void {
  void router.push({ name: 'article-detail', params: { id: articleId } })
}

function goDraftArticle(item: BijiImportItem): void {
  const result = conversionResultFor(item)
  if (result?.success && result.article_id) goArticle(result.article_id)
}

watch(jobId, () => {
  conversionResults.value = {}
  tableRef.value?.clearSelection()
  selectedItems.value = []
  void loadDetail()
})

onMounted(() => {
  void loadDetail()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="head-left">
        <el-button text size="small" class="back-btn" @click="goList">
          <el-icon><ArrowLeft /></el-icon>
          返回得到大脑导入
        </el-button>
        <div class="title-row">
          <h1>得到大脑导入任务 <span class="mono">#{{ jobId }}</span></h1>
          <ImportStatusTag v-if="detail" :status="detail.job.status" scope="job" />
          <span class="contract-badge">契约 {{ adminContractVersion }}</span>
        </div>
        <p class="sub">
          只读导入：不提供写回文章/写笔记入口，也不作为发布通道；成功素材可生成资讯草稿（article，不自动发布）。单批最多返回 200 条子项。
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" :disabled="!!actionLoading || batchConverting" @click="loadDetail">刷新</el-button>
        <el-button
          v-if="convertibleItems.length > 0"
          type="primary"
          :loading="batchConverting"
          :disabled="!selectedItems.length || batchConverting || convertingKnowledgeId !== null || actionLoading !== null"
          @click="handleBatchConvert"
        >
          批量生成文章（{{ selectedItems.length }}）
        </el-button>
        <el-button
          v-if="canRetryAll"
          type="warning"
          :loading="actionLoading === 'retry-all'"
          :disabled="!!actionLoading || retryingItemId !== null || batchConverting || convertingKnowledgeId !== null"
          @click="handleRetryAll"
        >
          重试失败项（{{ job?.failed_count ?? 0 }}）
        </el-button>
      </div>
    </header>

    <div v-if="loadingError" class="card message-card error-card">
      <span class="message-text">{{ loadingError }}</span>
      <div class="message-actions">
        <el-button size="small" @click="goList">返回列表</el-button>
        <el-button v-if="Number.isInteger(jobId) && jobId >= 1" size="small" type="primary" @click="loadDetail">
          重试加载
        </el-button>
      </div>
    </div>

    <template v-else-if="detail && job">
      <div class="card">
        <div class="card-head">
          <h2>任务摘要</h2>
          <span class="head-hint mono">GET /biji/imports/{{ job.job_id }}</span>
        </div>
        <div class="summary-body">
          <div class="meta-grid">
            <div class="meta-item">
              <span class="meta-label">任务 ID</span>
              <span class="meta-value mono">#{{ job.job_id }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">导入范围 scope</span>
              <span class="meta-value">{{ optionLabel(BIJI_SCOPE_OPTIONS, job.scope) }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">导入模式 mode</span>
              <span class="meta-value">{{ optionLabel(BIJI_MODE_OPTIONS, job.mode) }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">状态</span>
              <span class="meta-value">{{ job.status }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">总数 / 成功 / 失败 / 跳过</span>
              <span class="meta-value mono">
                {{ job.total_count }} / {{ job.success_count }} / {{ job.failed_count }} / {{ job.skipped_count ?? 0 }}
              </span>
            </div>
            <div class="meta-item">
              <span class="meta-label">游标 cursor</span>
              <span class="meta-value mono">{{ job.cursor || '—' }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">创建人</span>
              <span class="meta-value mono">#{{ job.created_by }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">创建时间</span>
              <span class="meta-value mono">{{ formatDateTime(job.created_at) }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">更新时间</span>
              <span class="meta-value mono">{{ formatDateTime(job.updated_at) }}</span>
            </div>
          </div>

          <div v-if="detail.error_summary.length > 0" class="error-summary">
            <h3>失败原因聚合</h3>
            <ul class="error-summary-list">
              <li
                v-for="entry in detail.error_summary"
                :key="`${entry.error_code ?? 'unknown'}-${entry.message}`"
                class="error-summary-item"
              >
                <span class="error-code mono">{{ entry.error_code ?? '未知' }}</span>
                <span class="error-message">{{ entry.message || '未知失败原因' }}</span>
                <span class="error-count">× {{ entry.count }}</span>
              </li>
            </ul>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head">
          <h2>逐条明细（{{ detail.items.length }}）</h2>
          <span class="head-hint">按 item_id 升序 · 单批上限 200 · 可多选成功素材批量生成文章</span>
        </div>
        <el-table
          ref="tableRef"
          :data="detail.items"
          row-key="item_id"
          @selection-change="handleSelectionChange"
        >
          <el-table-column type="selection" width="46" :selectable="isConvertibleItem" />
          <el-table-column label="子项" width="90">
            <template #default="{ row }">
              <span class="mono">#{{ row.item_id }}</span>
            </template>
          </el-table-column>
          <el-table-column label="笔记 ID（note_id）" min-width="200">
            <template #default="{ row }">
              <span v-if="row.note_id" class="mono key-text">{{ row.note_id }}</span>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>
          <el-table-column label="标题" min-width="180">
            <template #default="{ row }">
              <span v-if="row.title">{{ row.title }}</span>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>
          <el-table-column label="素材 ID" width="100">
            <template #default="{ row }">
              <span v-if="row.knowledge_id" class="mono">#{{ row.knowledge_id }}</span>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>
          <el-table-column label="状态" width="110">
            <template #default="{ row }">
              <ImportStatusTag :status="row.status" scope="item" />
            </template>
          </el-table-column>
          <el-table-column label="重试次数" width="92">
            <template #default="{ row }">
              <span class="mono">{{ row.retry_count }} / 3</span>
            </template>
          </el-table-column>
          <el-table-column label="草稿 / 错误" min-width="200">
            <template #default="{ row }">
              <template v-if="conversionResultFor(row)">
                <div v-if="conversionResultFor(row)?.success" class="convert-result">
                  <el-button
                    link
                    type="primary"
                    size="small"
                    class="mono"
                    @click="goDraftArticle(row)"
                  >
                    文章草稿 #{{ conversionResultFor(row)?.article_id }}
                  </el-button>
                  <span class="convert-status">draft</span>
                </div>
                <div v-else class="reason-cell">
                  <span class="reason-text">{{ conversionResultFor(row)?.error_message || '生成文章失败' }}</span>
                  <span
                    v-if="conversionResultFor(row)?.error_code !== null && conversionResultFor(row)?.error_code !== undefined"
                    class="reason-code mono"
                  >
                    code {{ conversionResultFor(row)?.error_code }}
                  </span>
                </div>
              </template>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>
          <el-table-column label="失败原因" min-width="240">
            <template #default="{ row }">
              <div v-if="row.error_message" class="reason-cell">
                <span class="reason-text">{{ row.error_message }}</span>
                <span v-if="row.error_code !== null && row.error_code !== undefined" class="reason-code mono">
                  code {{ row.error_code }}
                </span>
              </div>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>
          <el-table-column label="更新时间" width="150">
            <template #default="{ row }">
              <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="112" align="right" fixed="right">
            <template #default="{ row }">
              <el-button
                v-if="isConvertibleItem(row)"
                link
                type="primary"
                size="small"
                :loading="convertingKnowledgeId === row.knowledge_id"
                :disabled="batchConverting || actionLoading !== null || (convertingKnowledgeId !== null && convertingKnowledgeId !== row.knowledge_id)"
                @click="handleConvertItem(row)"
              >
                生成文章
              </el-button>
              <span v-else-if="row.status === 'failed' && !canRetryItem(row)" class="retry-limit">上限</span>
              <el-button
                v-else-if="row.status === 'failed'"
                link
                type="primary"
                size="small"
                :loading="retryingItemId === row.item_id"
                :disabled="!!actionLoading || batchConverting || convertingKnowledgeId !== null || (retryingItemId !== null && retryingItemId !== row.item_id)"
                @click="handleRetryItem(row)"
              >
                重试
              </el-button>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>
          <template #empty>
            <div class="empty">该任务暂无子项（任务可能尚未被 worker 消费）</div>
          </template>
        </el-table>
      </div>
    </template>

    <div v-else class="card message-card" v-loading="true">
      <span class="message-text">正在加载得到大脑导入任务…</span>
    </div>
  </section>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: var(--space-6);
}

.head-left {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  min-width: 0;
}

.back-btn {
  padding: 0;
  margin-bottom: var(--space-2);
}

.title-row {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.title-row h1 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-page);
  font-weight: var(--font-weight-strong);
}

.contract-badge {
  padding: 1px var(--space-2);
  color: var(--accent);
  font-size: var(--font-size-2xs);
  background: var(--primary-soft);
  border-radius: var(--radius-sm);
}

.convert-result {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.convert-status {
  padding: 1px var(--space-2);
  color: var(--green);
  font-size: var(--font-size-2xs);
  background: var(--green-soft);
  border-radius: var(--radius-sm);
}

.sub {
  margin: var(--space-1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.page-actions {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin-left: auto;
}

.head-hint {
  margin-left: auto;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.summary-body {
  padding: var(--space-5) var(--space-6);
}

.meta-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-5) var(--space-6);
}

.meta-item {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.meta-label {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.meta-value {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.error-summary {
  padding-top: var(--space-5);
  margin-top: var(--space-5);
  border-top: 1px solid var(--line-2);
}

.error-summary h3 {
  margin: 0 0 var(--space-3);
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.error-summary-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: 0;
  margin: 0;
  list-style: none;
}

.error-summary-item {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-2) var(--space-4);
  font-size: var(--font-size-xs);
  background: var(--red-soft);
  border-radius: var(--radius-md);
}

.error-code {
  color: var(--red);
  font-weight: var(--font-weight-semibold);
}

.error-message {
  flex: 1;
  color: var(--text);
  word-break: break-word;
}

.error-count {
  color: var(--red);
  font-weight: var(--font-weight-bold);
}

.key-text {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  word-break: break-all;
}

.reason-cell {
  display: flex;
  flex-direction: column;
  gap: 1px;
}

.reason-text {
  color: var(--red);
  font-size: var(--font-size-xs);
  line-height: 1.5;
  word-break: break-word;
}

.reason-code {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.retry-limit,
.muted {
  color: var(--muted);
}

.retry-limit {
  font-size: var(--font-size-2xs);
}

.empty {
  padding: var(--space-8) 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
}

.message-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-4);
  padding: var(--space-8) var(--space-6);
  min-height: 120px;
}

.error-card .message-text {
  color: var(--red);
  font-size: var(--font-size-sm);
}

.message-card .message-text {
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.message-actions {
  display: flex;
  gap: var(--space-3);
}

@media (max-width: 1100px) {
  .meta-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
