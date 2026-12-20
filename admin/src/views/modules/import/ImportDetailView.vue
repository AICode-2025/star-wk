<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Refresh, Search } from '@element-plus/icons-vue'
import ImportStatusTag from '@/components/ImportStatusTag.vue'
import {
  cancelImportJob,
  getImportJob,
  listImportItems,
  retryImportFailed,
} from '@/api/import'
import { ApiError } from '@/api/http'
import type {
  ImportItem,
  ImportJobDetail,
  JobItemStatus,
} from '@/types/import'
import {
  DEDUPE_POLICY_LABEL,
  FORMAT_LABEL,
  ITEM_STATUS_OPTIONS,
  formatDateTime,
  sourceSummary,
  stringifySnapshot,
} from '@/utils/import'

const route = useRoute()
const router = useRouter()

const jobId = computed(() => Number(route.params.job_id))

const loading = ref(false)
const loadingError = ref('')
const detail = ref<ImportJobDetail | null>(null)

const itemsLoading = ref(false)
const itemsError = ref('')
const items = ref<ImportItem[]>([])
const itemsTotal = ref(0)
const itemsPage = ref(1)
const itemsPageSize = ref(10)
const itemStatusFilter = ref<JobItemStatus | ''>('')
const keyword = ref('')
const appliedKeyword = ref('')

const actionLoading = ref<'retry-all' | 'cancel' | null>(null)
const retryingItemId = ref<number | null>(null)

const job = computed(() => detail.value?.job ?? null)

const progress = computed(() => {
  const current = job.value
  if (!current || current.total_count <= 0) {
    return { success: 0, failed: 0, skipped: 0, pending: 0 }
  }
  const skipped = current.skipped_count ?? 0
  const success = current.success_count
  const failed = current.failed_count
  const total = current.total_count
  const pct = (value: number): number => Math.round((value / total) * 100)
  return {
    success: pct(success),
    failed: pct(failed),
    skipped: pct(skipped),
    pending: Math.max(0, 100 - pct(success) - pct(failed) - pct(skipped)),
  }
})

const pendingCount = computed(() => {
  const current = job.value
  if (!current) return 0
  const skipped = current.skipped_count ?? 0
  return Math.max(0, current.total_count - current.success_count - current.failed_count - skipped)
})

const canCancel = computed(() => {
  const status = job.value?.status
  return status === 'pending' || status === 'running'
})

const canRetryAll = computed(() => {
  const current = job.value
  if (!current) return false
  return (current.status === 'failed' || current.status === 'partial_failed') && current.failed_count > 0
})

async function loadDetail(): Promise<void> {
  loading.value = true
  loadingError.value = ''
  try {
    detail.value = await getImportJob(jobId.value)
  } catch (error) {
    loadingError.value = error instanceof ApiError ? error.message : '加载导入任务详情失败'
  } finally {
    loading.value = false
  }
}

async function loadItems(): Promise<void> {
  itemsLoading.value = true
  itemsError.value = ''
  try {
    const result = await listImportItems(jobId.value, {
      page: itemsPage.value,
      page_size: itemsPageSize.value,
      sort: 'item_id:asc',
      ...(itemStatusFilter.value ? { status: itemStatusFilter.value } : {}),
      ...(appliedKeyword.value ? { keyword: appliedKeyword.value } : {}),
    })
    items.value = result.list
    itemsTotal.value = result.total
    itemsPage.value = result.page
    itemsPageSize.value = result.page_size
  } catch (error) {
    itemsError.value = error instanceof ApiError ? error.message : '加载逐条明细失败'
  } finally {
    itemsLoading.value = false
  }
}

async function loadAll(): Promise<void> {
  await Promise.all([loadDetail(), loadItems()])
}

function handleSearch(): void {
  appliedKeyword.value = keyword.value.trim()
  itemsPage.value = 1
  void loadItems()
}

function handleResetItemFilters(): void {
  if (!itemStatusFilter.value && !keyword.value && !appliedKeyword.value) return
  itemStatusFilter.value = ''
  keyword.value = ''
  appliedKeyword.value = ''
  itemsPage.value = 1
  void loadItems()
}

function handleItemPageChange(nextPage: number): void {
  itemsPage.value = nextPage
  void loadItems()
}

function handleItemPageSizeChange(nextSize: number): void {
  itemsPageSize.value = nextSize
  itemsPage.value = 1
  void loadItems()
}

function goList(): void {
  void router.push({ name: 'import' })
}

function canRetryItem(item: ImportItem): boolean {
  return item.status === 'failed' && item.retry_count < 3
}

async function handleRetryAll(): Promise<void> {
  const current = job.value
  if (!current || actionLoading.value) return
  try {
    await ElMessageBox.confirm(
      `确认重试任务 #${current.job_id} 的全部失败子项（${current.failed_count} 条）？重试按原任务参数重放，逐条独立事务；存在已达 3 次上限的失败项时请求将被拒绝。`,
      '整单重试失败项',
      {
        type: 'warning',
        confirmButtonText: '确认重试',
        cancelButtonText: '取消',
      },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }

  actionLoading.value = 'retry-all'
  try {
    const nextDetail = await retryImportFailed(current.job_id, { confirm: true })
    detail.value = nextDetail
    ElMessage.success('失败子项已提交重试')
    await loadItems()
  } catch (error) {
    ElMessage.error(error instanceof ApiError ? error.message : '重试失败')
  } finally {
    actionLoading.value = null
  }
}

async function handleRetryItem(item: ImportItem): Promise<void> {
  if (actionLoading.value || retryingItemId.value !== null) return
  if (item.status !== 'failed') return
  if (item.retry_count >= 3) {
    ElMessage.warning('该子项已达重试上限（3 次）')
    return
  }
  try {
    await ElMessageBox.confirm(
      `确认仅重试失败子项 ${item.target_key}？当前已重试 ${item.retry_count} 次，上限 3 次；将按原任务参数重放该条。`,
      '重试失败子项',
      {
        type: 'warning',
        confirmButtonText: '确认重试',
        cancelButtonText: '取消',
      },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }

  retryingItemId.value = item.item_id
  try {
    const nextDetail = await retryImportFailed(jobId.value, {
      confirm: true,
      item_ids: [item.item_id],
    })
    detail.value = nextDetail
    ElMessage.success(`子项 ${item.target_key} 已提交重试`)
    await loadItems()
  } catch (error) {
    ElMessage.error(error instanceof ApiError ? error.message : '重试子项失败')
  } finally {
    retryingItemId.value = null
  }
}

async function handleCancel(): Promise<void> {
  const current = job.value
  if (!current || actionLoading.value) return
  try {
    await ElMessageBox.confirm(
      `确认取消导入任务 #${current.job_id}？pending 子项将标记为「已跳过」，任务进入终态后不可恢复。`,
      '取消导入任务',
      {
        type: 'warning',
        confirmButtonText: '确认取消任务',
        cancelButtonText: '返回',
      },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }

  actionLoading.value = 'cancel'
  try {
    await cancelImportJob(current.job_id, { confirm: true })
    ElMessage.success(`导入任务 #${current.job_id} 已取消`)
    await loadAll()
  } catch (error) {
    ElMessage.error(error instanceof ApiError ? error.message : '取消任务失败')
  } finally {
    actionLoading.value = null
  }
}

watch(itemStatusFilter, () => {
  if (!detail.value) return
  itemsPage.value = 1
  void loadItems()
})

watch(jobId, () => {
  if (!Number.isInteger(jobId.value) || jobId.value < 1) {
    loadingError.value = '导入任务 ID 非法'
    detail.value = null
    return
  }
  itemsPage.value = 1
  void loadAll()
})

onMounted(() => {
  if (!Number.isInteger(jobId.value) || jobId.value < 1) {
    loadingError.value = '导入任务 ID 非法'
    return
  }
  void loadAll()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="head-left">
        <el-button text size="small" class="back-btn" @click="goList">← 返回导入列表</el-button>
        <div class="title-row">
          <h1>导入任务 <span class="mono">#{{ jobId }}</span></h1>
          <ImportStatusTag v-if="detail" :status="detail.job.status" scope="job" />
        </div>
        <p class="sub">
          <template v-if="detail">
            {{ FORMAT_LABEL[detail.job.format] }} · {{ sourceSummary(detail.job) }} · 创建于
            {{ formatDateTime(detail.job.created_at) }}
          </template>
          <template v-else>任务信息与逐条明细</template>
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" :disabled="!!actionLoading" @click="loadAll">
          刷新
        </el-button>
        <el-button
          v-if="canRetryAll"
          :loading="actionLoading === 'retry-all'"
          :disabled="!!actionLoading || retryingItemId !== null"
          @click="handleRetryAll"
        >
          整单重试
        </el-button>
        <el-button
          v-if="canCancel"
          type="danger"
          plain
          :loading="actionLoading === 'cancel'"
          :disabled="!!actionLoading || retryingItemId !== null"
          @click="handleCancel"
        >
          取消任务
        </el-button>
      </div>
    </header>

    <div v-if="loadingError" class="card message-card error-card">
      <span class="message-text">{{ loadingError }}</span>
      <div class="message-actions">
        <el-button size="small" @click="goList">返回列表</el-button>
        <el-button v-if="Number.isInteger(jobId) && jobId >= 1" size="small" type="primary" @click="loadAll">
          重试加载
        </el-button>
      </div>
    </div>

    <template v-else-if="detail && job">
      <div class="card summary-card">
        <div class="card-head">
          <h2>任务信息</h2>
          <span class="head-hint">
            来源：<span class="mono">GET /imports/{{ job.job_id }}</span>
          </span>
        </div>

        <div class="summary-body">
          <div class="result-strip">
            <div class="progress-bar">
              <span class="seg seg-success" :style="{ width: `${progress.success}%` }" />
              <span class="seg seg-fail" :style="{ width: `${progress.failed}%` }" />
              <span class="seg seg-skip" :style="{ width: `${progress.skipped}%` }" />
              <span class="seg seg-pending" :style="{ width: `${progress.pending}%` }" />
            </div>
            <div class="legend">
              <span class="legend-item"><i class="dot dot-success" />成功 {{ job.success_count }}</span>
              <span class="legend-item"><i class="dot dot-fail" />失败 {{ job.failed_count }}</span>
              <span class="legend-item"><i class="dot dot-skip" />跳过 {{ job.skipped_count ?? 0 }}</span>
              <span class="legend-item"><i class="dot dot-pending" />待处理 {{ pendingCount }}</span>
              <span class="legend-total">共 {{ job.total_count }} 条</span>
            </div>
          </div>

          <div class="meta-grid">
            <div class="meta-item">
              <span class="meta-label">任务 ID</span>
              <span class="meta-value mono">#{{ job.job_id }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">导入格式</span>
              <span class="meta-value">{{ FORMAT_LABEL[job.format] }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">状态</span>
              <span class="meta-value">{{ detail.job.status }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">创建人</span>
              <span class="meta-value">{{ job.created_by_name || `#${job.created_by}` }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">创建时间</span>
              <span class="meta-value mono">{{ formatDateTime(job.created_at) }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">更新时间</span>
              <span class="meta-value mono">{{ formatDateTime(job.updated_at) }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">来源文件</span>
              <span class="meta-value">{{ sourceSummary(job) }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">upload_id</span>
              <span class="meta-value mono">
                {{ job.source?.upload_id ? `#${job.source.upload_id}` : '—' }}
              </span>
            </div>
            <div class="meta-item">
              <span class="meta-label">去重策略</span>
              <span class="meta-value">
                {{
                  job.source?.dedupe_policy
                    ? DEDUPE_POLICY_LABEL[job.source.dedupe_policy]
                    : '—'
                }}
              </span>
            </div>
            <div class="meta-item">
              <span class="meta-label">试运行</span>
              <span class="meta-value">{{ job.source?.dry_run ? '是（仅校验不落资源）' : '否' }}</span>
            </div>
            <div v-if="job.source?.manifest_path" class="meta-item">
              <span class="meta-label">清单路径</span>
              <span class="meta-value mono">{{ job.source.manifest_path }}</span>
            </div>
          </div>

          <div v-if="detail.error_summary.length > 0" class="error-summary">
            <h3>失败原因聚合（error_summary）</h3>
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

      <div class="card items-card">
        <div class="card-head">
          <h2>逐条明细</h2>
          <span class="head-hint">共 {{ itemsTotal }} 条 · 默认 item_id 升序</span>
        </div>

        <div class="toolbar">
          <div class="filters">
            <label class="filter-item">
              <span class="filter-label">状态</span>
              <el-select
                v-model="itemStatusFilter"
                class="filter-select"
                placeholder="全部状态"
                clearable
              >
                <el-option
                  v-for="item in ITEM_STATUS_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </label>
            <label class="filter-item">
              <span class="filter-label">关键字</span>
              <el-input
                v-model="keyword"
                class="keyword-input"
                placeholder="按 target_key 模糊搜索"
                maxlength="128"
                clearable
                @keyup.enter="handleSearch"
                @clear="handleSearch"
              />
            </label>
            <el-button type="primary" plain size="small" :icon="Search" @click="handleSearch">
              搜索
            </el-button>
            <el-button
              text
              size="small"
              :disabled="!itemStatusFilter && !keyword && !appliedKeyword"
              @click="handleResetItemFilters"
            >
              重置
            </el-button>
          </div>
        </div>

        <div v-if="itemsError" class="error-banner">
          <span>{{ itemsError }}</span>
          <el-button size="small" @click="loadItems">重试</el-button>
        </div>

        <el-table v-loading="itemsLoading" :data="items" class="items-table" row-key="item_id">
          <el-table-column type="expand" width="38">
            <template #default="{ row }">
              <div class="expand-panel">
                <div class="snapshot-block">
                  <span class="snapshot-title">导入前快照 before</span>
                  <pre class="json-block">{{ stringifySnapshot(row.before) }}</pre>
                </div>
                <div class="snapshot-block">
                  <span class="snapshot-title">导入结果 after</span>
                  <pre class="json-block">{{ stringifySnapshot(row.after) }}</pre>
                </div>
              </div>
            </template>
          </el-table-column>

          <el-table-column label="条目键（target_key）" min-width="190">
            <template #default="{ row }">
              <div class="key-cell">
                <span class="mono key-text">{{ row.target_key }}</span>
                <span v-if="row.row_no" class="row-no">行 {{ row.row_no }}</span>
              </div>
            </template>
          </el-table-column>

          <el-table-column label="状态" width="104">
            <template #default="{ row }">
              <ImportStatusTag :status="row.status" scope="item" />
            </template>
          </el-table-column>

          <el-table-column label="重试次数" width="96">
            <template #default="{ row }">
              <span class="mono retry-count">{{ row.retry_count }} / 3</span>
            </template>
          </el-table-column>

          <el-table-column label="资源 ID" width="104">
            <template #default="{ row }">
              <span v-if="row.resource_id" class="mono">#{{ row.resource_id }}</span>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>

          <el-table-column label="失败原因" min-width="230">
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
              <span class="time-cell mono">{{ formatDateTime(row.updated_at) }}</span>
            </template>
          </el-table-column>

          <el-table-column label="操作" width="88" align="right" fixed="right">
            <template #default="{ row }">
              <span
                v-if="row.status === 'failed' && !canRetryItem(row)"
                class="retry-limit"
                title="已达重试上限（3 次）"
              >
                上限
              </span>
              <el-button
                v-else-if="row.status === 'failed'"
                link
                type="primary"
                size="small"
                :loading="retryingItemId === row.item_id"
                :disabled="actionLoading !== null || (retryingItemId !== null && retryingItemId !== row.item_id)"
                @click="handleRetryItem(row)"
              >
                重试
              </el-button>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>

          <template #empty>
            <div class="empty">
              <span>当前筛选条件下没有子项</span>
              <el-button
                v-if="itemStatusFilter || keyword || appliedKeyword"
                link
                type="primary"
                size="small"
                @click="handleResetItemFilters"
              >
                重置筛选
              </el-button>
            </div>
          </template>
        </el-table>

        <div class="table-foot">
          <el-pagination
            :current-page="itemsPage"
            :page-size="itemsPageSize"
            :page-sizes="[10, 20, 50]"
            :total="itemsTotal"
            background
            layout="total, sizes, prev, pager, next"
            @current-change="handleItemPageChange"
            @size-change="handleItemPageSizeChange"
          />
        </div>
      </div>
    </template>

    <div v-else class="card message-card" v-loading="true">
      <span class="message-text">正在加载导入任务…</span>
    </div>
  </section>
</template>

<style scoped>
.page {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.page-head {
  display: flex;
  align-items: flex-start;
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
  gap: var(--space-4);
}

.title-row h1 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-page);
  font-weight: var(--font-weight-strong);
  letter-spacing: -0.2px;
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

.card {
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
}

.card-head {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: 11px var(--space-6);
  border-bottom: 1px solid var(--line-2);
}

.card-head h2 {
  margin: 0;
  color: var(--text);
  font-size: 12.5px;
  font-weight: var(--font-weight-strong);
}

.head-hint {
  margin-left: auto;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.summary-body {
  padding: var(--space-5) var(--space-6) var(--space-6);
}

.result-strip {
  padding: var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-md);
}

.progress-bar {
  display: flex;
  width: 100%;
  height: 6px;
  overflow: hidden;
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

.seg {
  display: block;
  height: 100%;
}

.seg-success {
  background: var(--green);
}

.seg-fail {
  background: var(--red);
}

.seg-skip {
  background: var(--line);
}

.seg-pending {
  background: var(--line);
}

.legend {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-5);
  margin-top: var(--space-3);
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.legend-item {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.legend-total {
  margin-left: auto;
  color: var(--muted);
}

.dot {
  display: inline-block;
  width: 6px;
  height: 6px;
  border-radius: 50%;
}

.dot-success {
  background: var(--green);
}

.dot-fail {
  background: var(--red);
}

.dot-skip {
  background: var(--line);
}

.dot-pending {
  background: var(--line);
  border: 1px solid var(--line);
}

.meta-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-5) var(--space-6);
  margin-top: var(--space-5);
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
  flex: 0 0 auto;
  color: var(--red);
  font-weight: var(--font-weight-semibold);
}

.error-message {
  flex: 1;
  min-width: 0;
  color: var(--text);
  word-break: break-word;
}

.error-count {
  flex: 0 0 auto;
  color: var(--red);
  font-weight: var(--font-weight-bold);
}

.toolbar {
  display: flex;
  align-items: center;
  gap: var(--space-5);
  padding: var(--space-4) var(--space-6);
  border-bottom: 1px solid var(--line-2);
}

.filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-4);
}

.filter-item {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.filter-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  white-space: nowrap;
}

.filter-select {
  width: 128px;
}

.keyword-input {
  width: 200px;
}

.error-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-4);
  margin: var(--space-4) var(--space-6) 0;
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-sm);
  background: var(--red-soft);
  border-radius: var(--radius-md);
}

.items-table {
  width: 100%;
}

.items-table :deep(.el-table__header th) {
  background: var(--panel-2);
  color: var(--muted);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
}

.items-table :deep(.el-table__cell) {
  padding: 8px 0;
  font-size: var(--font-size-sm);
}

.key-cell {
  display: flex;
  flex-direction: column;
  gap: 1px;
}

.key-text {
  color: var(--text);
  font-size: var(--font-size-xs);
  word-break: break-all;
}

.row-no {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.retry-count {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.muted {
  color: var(--muted);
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

.time-cell {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.retry-limit {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.expand-panel {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-5);
  padding: var(--space-4) var(--space-6);
  background: var(--panel-2);
}

.snapshot-block {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  min-width: 0;
}

.snapshot-title {
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
}

.json-block {
  max-height: 180px;
  padding: var(--space-3);
  margin: 0;
  overflow: auto;
  color: var(--text-2);
  font-family: var(--mono);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
  white-space: pre-wrap;
  word-break: break-all;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
}

.empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-8) 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.table-foot {
  display: flex;
  justify-content: flex-end;
  padding: var(--space-4) var(--space-6);
  border-top: 1px solid var(--line-2);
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

@media (max-width: 1200px) {
  .meta-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 860px) {
  .meta-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .expand-panel {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
