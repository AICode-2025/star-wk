<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { ArrowLeft, Refresh } from '@element-plus/icons-vue'
import {
  cancelImportJob,
  getImportJob,
  listImportJobItems,
  retryImportJobFailed,
} from '@/api/imports'
import type { ImportJobDetail, Job, JobItem, JobItemStatus } from '@/types'
import {
  IMPORT_FORMAT_OPTIONS,
  JOB_ITEM_STATUS_OPTIONS,
  JOB_ITEM_STATUS_TAG,
  JOB_STATUS_OPTIONS,
  JOB_STATUS_TAG,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const route = useRoute()
const router = useRouter()

const jobId = computed(() => Number(route.params.id))

const loading = ref(false)
const itemsLoading = ref(false)
const detail = ref<ImportJobDetail | null>(null)
const items = ref<JobItem[]>([])
const itemsTotal = ref(0)

const filters = reactive({
  status: '' as JobItemStatus | '',
  keyword: '',
  sort: 'item_id:asc',
  page: 1,
  pageSize: 20,
})

const retryVisible = ref(false)
const retryReason = ref('')
const retrySubmitting = ref(false)
const cancelReason = ref('')
const cancelSubmitting = ref(false)

const job = computed<Job | null>(() => detail.value?.job ?? null)
const canRetry = computed(() => {
  const j = job.value
  return j && (j.status === 'failed' || j.status === 'partial_failed') && j.failed_count > 0
})
const canCancel = computed(() => {
  const j = job.value
  if (!j) return false
  return j.status !== 'success' && j.status !== 'failed' && j.status !== 'partial_failed' && j.status !== 'cancelled'
})

function goBack(): void {
  void router.push('/import/list')
}

async function fetchDetail(): Promise<void> {
  loading.value = true
  try {
    detail.value = await getImportJob(jobId.value)
  } catch {
    // 详情加载失败提示由请求层统一处理，清空详情
    detail.value = null
  } finally {
    loading.value = false
  }
}

async function fetchItems(): Promise<void> {
  itemsLoading.value = true
  try {
    const data = await listImportJobItems(jobId.value, {
      page: filters.page,
      page_size: filters.pageSize,
      sort: filters.sort,
      status: filters.status || undefined,
      keyword: filters.keyword.trim() || undefined,
    })
    items.value = data.list
    itemsTotal.value = data.total
  } catch {
    // 明细加载失败提示由请求层统一处理，清空列表
    items.value = []
    itemsTotal.value = 0
  } finally {
    itemsLoading.value = false
  }
}

function applyFilters(): void {
  filters.page = 1
  void fetchItems()
}

function resetFilters(): void {
  filters.status = ''
  filters.keyword = ''
  filters.page = 1
  void fetchItems()
}

function handlePageChange(page: number): void {
  filters.page = page
  void fetchItems()
}

function handleSizeChange(size: number): void {
  filters.pageSize = size
  filters.page = 1
  void fetchItems()
}

function openRetry(): void {
  retryReason.value = ''
  retryVisible.value = true
}

async function confirmRetry(): Promise<void> {
  if (retrySubmitting.value || !job.value) return
  retrySubmitting.value = true
  try {
    const result = await retryImportJobFailed(job.value.job_id, {
      confirm: true,
      reason: retryReason.value.trim() || undefined,
    })
    detail.value = result
    ElMessage.success('重试已执行')
    retryVisible.value = false
    await fetchItems()
  } catch {
    // 错误由 http.ts 统一提示
  } finally {
    retrySubmitting.value = false
  }
}

async function openCancel(): Promise<void> {
  if (!job.value) return
  cancelReason.value = ''
  try {
    await ElMessageBox.confirm(
      `<p>确认取消导入任务 #${job.value.job_id}？</p>
       <p style="color:var(--el-text-color-secondary);font-size:12px;margin-top:8px">
         pending 子项将置为 skipped 并终止执行；running 子项在完成当前条目后停止派发新任务。该操作不可撤销。
       </p>`,
      '取消导入任务',
      {
        confirmButtonText: '确认取消',
        cancelButtonText: '再想想',
        type: 'warning',
        dangerouslyUseHTMLString: true,
      },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  // 用户确认后提交
  try {
    cancelSubmitting.value = true
    await cancelImportJob(job.value.job_id, {
      confirm: true,
      reason: cancelReason.value.trim() || undefined,
    })
    ElMessage.success('已提交取消')
    await fetchDetail()
    await fetchItems()
  } catch {
    // 错误由 http.ts 统一提示
  } finally {
    cancelSubmitting.value = false
  }
}

onMounted(async () => {
  await fetchDetail()
  await fetchItems()
})
</script>

<template>
  <section class="page" v-loading="loading">
    <header class="page-head">
      <div class="page-title">
        <h1>导入详情 #{{ jobId }}</h1>
        <p v-if="job" class="sub">
          {{ optionLabel(IMPORT_FORMAT_OPTIONS, job.format) }} ·
          创建人 {{ job.created_by_name ?? `#${job.created_by}` }} ·
          {{ formatDateTime(job.created_at) }}
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchDetail">刷新</el-button>
        <el-button v-if="canRetry" type="warning" :icon="Refresh" @click="openRetry">
          重试失败项（{{ job?.failed_count ?? 0 }}）
        </el-button>
        <el-button
          v-if="canCancel"
          type="danger"
          @click="openCancel"
          :loading="cancelSubmitting"
        >
          取消任务
        </el-button>
        <el-button :icon="ArrowLeft" @click="goBack">返回列表</el-button>
      </div>
    </header>

    <!-- 任务摘要 -->
    <div v-if="job" class="card summary-card">
      <div class="summary-grid">
        <div class="summary-item">
          <div class="label">状态</div>
          <el-tag :type="JOB_STATUS_TAG[job.status]" size="small" effect="light">
            {{ optionLabel(JOB_STATUS_OPTIONS, job.status) }}
          </el-tag>
        </div>
        <div class="summary-item">
          <div class="label">总数</div>
          <div class="value strong">{{ job.total_count }}</div>
        </div>
        <div class="summary-item">
          <div class="label">成功</div>
          <div class="value success">{{ job.success_count }}</div>
        </div>
        <div class="summary-item">
          <div class="label">失败</div>
          <div class="value danger">{{ job.failed_count }}</div>
        </div>
        <div class="summary-item">
          <div class="label">跳过</div>
          <div class="value warning">{{ job.skipped_count ?? 0 }}</div>
        </div>
        <div class="summary-item">
          <div class="label">更新时间</div>
          <div class="value muted mono">{{ formatDateTime(job.updated_at) }}</div>
        </div>
      </div>
    </div>

    <!-- 失败原因聚合 -->
    <div v-if="detail?.error_summary && detail.error_summary.length" class="card">
      <div class="card-head">
        <h2>失败原因聚合</h2>
      </div>
      <div class="error-agg-list">
        <div
          v-for="item in detail.error_summary"
          :key="`${item.error_code ?? 'unknown'}-${item.message}`"
          class="error-agg-item"
        >
          <el-tag type="danger" effect="plain" size="small">
            {{ item.error_code ?? 'unknown' }}
          </el-tag>
          <span class="error-agg-msg">{{ item.message }}</span>
          <el-tag type="info" effect="light" size="small">× {{ item.count }}</el-tag>
        </div>
      </div>
    </div>

    <!-- 逐条子项 -->
    <div class="card">
      <div class="card-head">
        <h2>逐条子项（{{ itemsTotal }}）</h2>
      </div>
      <div class="toolbar">
        <el-select
          v-model="filters.status"
          class="filter-select"
          placeholder="子项状态"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in JOB_ITEM_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-input
          v-model="filters.keyword"
          class="keyword-input"
          placeholder="按 target_key / 标题 / 错误信息搜索"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select v-model="filters.sort" class="filter-select sort-select" @change="applyFilters">
          <el-option label="item_id 升序" value="item_id:asc" />
          <el-option label="item_id 降序" value="item_id:desc" />
          <el-option label="更新时间降序" value="updated_at:desc" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <el-table v-loading="itemsLoading" :data="items" row-key="item_id" empty-text="暂无子项">
        <el-table-column label="子项" width="120">
          <template #default="{ row }">
            <span class="mono">#{{ row.item_id }}</span>
            <div v-if="row.row_no" class="sub">行号 {{ row.row_no }}</div>
          </template>
        </el-table-column>
        <el-table-column label="target_key" min-width="180">
          <template #default="{ row }">
            <code class="mono target-key">{{ row.target_key ?? '—' }}</code>
          </template>
        </el-table-column>
        <el-table-column label="resource_id" width="110">
          <template #default="{ row }">
            <span v-if="row.resource_id" class="mono">
              <el-link type="primary" :underline="false" :href="`/resources/${row.resource_id}`">
                #{{ row.resource_id }}
              </el-link>
            </span>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="JOB_ITEM_STATUS_TAG[row.status as JobItemStatus]" size="small" effect="light">
              {{ optionLabel(JOB_ITEM_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="重试次数" width="100">
          <template #default="{ row }">
            <span class="mono">
              {{ row.retry_count }}
              <span v-if="row.retry_count >= 3" class="muted">/3</span>
            </span>
          </template>
        </el-table-column>
        <el-table-column label="错误码" width="110">
          <template #default="{ row }">
            <span v-if="row.error_code" class="mono danger">{{ row.error_code }}</span>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="错误信息" min-width="240">
          <template #default="{ row }">
            <span v-if="row.error_message" class="error-msg">{{ row.error_message }}</span>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="170">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager">
        <span>共 {{ itemsTotal }} 条</span>
        <el-pagination
          :current-page="filters.page"
          :page-size="filters.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="itemsTotal"
          layout="sizes, prev, pager, next"
          background
          @current-change="handlePageChange"
          @size-change="handleSizeChange"
        />
      </div>
    </div>

    <!-- 重试弹窗 -->
    <el-dialog
      v-model="retryVisible"
      title="重试失败项"
      width="480px"
      destroy-on-close
    >
      <div v-if="job" class="dialog-body">
        <p>将重试任务 #{{ job.job_id }} 中全部 {{ job.failed_count }} 条失败子项（retry_count 上限 3）。</p>
        <el-input
          v-model="retryReason"
          type="textarea"
          :rows="2"
          maxlength="255"
          show-word-limit
          placeholder="重试原因（可选，写入审计）"
        />
      </div>
      <template #footer>
        <el-button @click="retryVisible = false">取消</el-button>
        <el-button type="warning" :loading="retrySubmitting" @click="confirmRetry">
          确认重试（confirm=true）
        </el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.summary-grid {
  display: grid;
  grid-template-columns: repeat(6, 1fr);
  gap: var(--space-6);
  padding: var(--space-6);
}

.summary-item .label {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.summary-item .value {
  margin-top: var(--space-1);
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
  font-family: var(--font-mono, ui-monospace, Menlo, Consolas, monospace);
}

.summary-item .value.strong {
  color: var(--text);
}

.summary-item .value.success {
  color: var(--el-color-success);
}

.summary-item .value.danger {
  color: var(--el-color-danger);
}

.summary-item .value.warning {
  color: var(--el-color-warning);
}

.summary-item .value.muted {
  font-size: var(--font-size-sm);
  color: var(--muted);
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

.error-agg-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4) var(--space-6);
}

.error-agg-item {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.error-agg-msg {
  flex: 1;
  color: var(--text-2);
}

.filter-select {
  width: 140px;
}

.sort-select {
  width: 170px;
}

.keyword-input {
  width: 260px;
}

.mono {
  font-family: var(--font-mono, ui-monospace, Menlo, Consolas, monospace);
}

.target-key {
  padding: 2px 6px;
  background: var(--panel-2);
  border-radius: var(--radius-md);
  font-size: var(--font-size-xs);
  color: var(--text-2);
}

.error-msg {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  line-height: 1.5;
}

.danger {
  color: var(--el-color-danger);
}

.muted {
  color: var(--muted);
}

.sub {
  color: var(--muted);
  font-size: var(--font-size-xs);
}
</style>
