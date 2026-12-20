<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Plus, Refresh } from '@element-plus/icons-vue'
import ImportStatusTag from '@/components/ImportStatusTag.vue'
import { cancelImportJob, listImportJobs } from '@/api/import'
import { ApiError } from '@/api/http'
import type { ImportFormat, ImportJob, JobStatus } from '@/types/import'
import {
  FORMAT_LABEL,
  JOB_STATUS_OPTIONS,
  formatDateTime,
  sourceSummary,
} from '@/utils/import'

const router = useRouter()

const loading = ref(false)
const loadingError = ref('')
const jobs = ref<ImportJob[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(10)
const statusFilter = ref<JobStatus | ''>('')
const formatFilter = ref<ImportFormat | ''>('')
const cancellingId = ref<number | null>(null)

async function loadJobs(): Promise<void> {
  loading.value = true
  loadingError.value = ''
  try {
    const result = await listImportJobs({
      page: page.value,
      page_size: pageSize.value,
      sort: 'job_id:desc',
      ...(statusFilter.value ? { status: statusFilter.value } : {}),
      ...(formatFilter.value ? { format: formatFilter.value } : {}),
    })
    jobs.value = result.list
    total.value = result.total
    page.value = result.page
    pageSize.value = result.page_size
  } catch (error) {
    loadingError.value = error instanceof ApiError ? error.message : '加载导入任务失败'
  } finally {
    loading.value = false
  }
}

function handleFilterChange(): void {
  page.value = 1
  void loadJobs()
}

function handleResetFilters(): void {
  if (!statusFilter.value && !formatFilter.value) return
  statusFilter.value = ''
  formatFilter.value = ''
}

function handlePageChange(nextPage: number): void {
  page.value = nextPage
  void loadJobs()
}

function handlePageSizeChange(nextSize: number): void {
  pageSize.value = nextSize
  page.value = 1
  void loadJobs()
}

function goCreate(): void {
  void router.push({ name: 'import-create' })
}

function goDetail(job: ImportJob): void {
  void router.push({ name: 'import-detail', params: { job_id: job.job_id } })
}

function canCancel(job: ImportJob): boolean {
  return job.status === 'pending' || job.status === 'running'
}

async function handleCancel(job: ImportJob): Promise<void> {
  if (cancellingId.value !== null) return
  try {
    await ElMessageBox.confirm(
      `确认取消导入任务 #${job.job_id}？待执行子项将标记为「已跳过」，取消后不可恢复。`,
      '取消导入任务',
      {
        type: 'warning',
        confirmButtonText: '确认取消',
        cancelButtonText: '返回',
      },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }

  cancellingId.value = job.job_id
  try {
    await cancelImportJob(job.job_id, { confirm: true })
    ElMessage.success(`导入任务 #${job.job_id} 已取消`)
    await loadJobs()
  } catch (error) {
    ElMessage.error(error instanceof ApiError ? error.message : '取消导入任务失败')
  } finally {
    cancellingId.value = null
  }
}

watch([statusFilter, formatFilter], handleFilterChange)

onMounted(() => {
  void loadJobs()
})
</script>

<template>
  <div class="panel">
    <div class="panel-bar">
      <p class="panel-desc">
        资源导入任务：CSV / ZIP 上传、失败重试与取消
      </p>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="loadJobs">刷新</el-button>
        <el-button type="primary" :icon="Plus" @click="goCreate">新建导入</el-button>
      </div>
    </div>

    <div class="card">
      <div class="toolbar">
        <div class="filters">
          <label class="filter-item">
            <span class="filter-label">状态</span>
            <el-select
              v-model="statusFilter"
              class="filter-select"
              placeholder="全部状态"
              clearable
            >
              <el-option
                v-for="item in JOB_STATUS_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </label>
          <label class="filter-item">
            <span class="filter-label">格式</span>
            <el-select
              v-model="formatFilter"
              class="filter-select"
              placeholder="全部格式"
              clearable
            >
              <el-option label="CSV" value="csv" />
              <el-option label="ZIP" value="zip" />
            </el-select>
          </label>
          <el-button text size="small" :disabled="!statusFilter && !formatFilter" @click="handleResetFilters">
            重置筛选
          </el-button>
        </div>
        <span class="result-count">共 {{ total }} 个任务</span>
      </div>

      <div v-if="loadingError" class="error-banner">
        <span>{{ loadingError }}</span>
        <el-button size="small" @click="loadJobs">重试</el-button>
      </div>

      <el-table v-loading="loading" :data="jobs" class="import-table" row-key="job_id">
        <el-table-column label="任务" width="110">
          <template #default="{ row }">
            <button class="link-btn mono" type="button" @click="goDetail(row)">#{{ row.job_id }}</button>
          </template>
        </el-table-column>

        <el-table-column label="格式" width="84">
          <template #default="{ row }">
            <span class="format-badge">{{ FORMAT_LABEL[row.format as ImportFormat] }}</span>
          </template>
        </el-table-column>

        <el-table-column label="状态" width="118">
          <template #default="{ row }">
            <ImportStatusTag :status="row.status" scope="job" />
          </template>
        </el-table-column>

        <el-table-column label="结果" min-width="210">
          <template #default="{ row }">
            <div class="counts">
              <span class="count-ok">{{ row.success_count }} 成功</span>
              <span v-if="row.failed_count > 0" class="count-fail">{{ row.failed_count }} 失败</span>
              <span v-if="(row.skipped_count ?? 0) > 0" class="count-skip">
                {{ row.skipped_count }} 跳过
              </span>
              <span class="count-total">/ 共 {{ row.total_count }} 条</span>
            </div>
          </template>
        </el-table-column>

        <el-table-column label="来源" min-width="200">
          <template #default="{ row }">
            <div class="source-cell">
              <span class="source-name">{{ sourceSummary(row) }}</span>
              <span v-if="row.source?.dry_run" class="dry-run-tag">试运行</span>
            </div>
          </template>
        </el-table-column>

        <el-table-column label="创建人" width="120">
          <template #default="{ row }">
            <span>{{ row.created_by_name || `#${row.created_by}` }}</span>
          </template>
        </el-table-column>

        <el-table-column label="创建时间" width="150">
          <template #default="{ row }">
            <span class="time-cell mono">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>

        <el-table-column label="操作" width="132" align="right" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="goDetail(row)">详情</el-button>
            <el-button
              v-if="canCancel(row)"
              link
              type="danger"
              size="small"
              :loading="cancellingId === row.job_id"
              @click="handleCancel(row)"
            >
              取消
            </el-button>
          </template>
        </el-table-column>

        <template #empty>
          <div class="empty">
            <span>没有符合条件的导入任务</span>
            <el-button type="primary" link size="small" @click="goCreate">新建导入</el-button>
          </div>
        </template>
      </el-table>

      <div class="table-foot">
        <el-pagination
          :current-page="page"
          :page-size="pageSize"
          :page-sizes="[10, 20, 50]"
          :total="total"
          background
          layout="total, sizes, prev, pager, next"
          @current-change="handlePageChange"
          @size-change="handlePageSizeChange"
        />
      </div>
    </div>
  </div>
</template>

<style scoped>
.panel {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.panel-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.panel-desc {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.mock-badge {
  padding: 1px var(--space-2);
  color: var(--amber);
  font-size: var(--font-size-2xs);
  background: var(--amber-soft);
  border-radius: var(--radius-sm);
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
  align-items: center;
  gap: var(--space-5);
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
  width: 132px;
}

.result-count {
  margin-left: auto;
  color: var(--muted);
  font-size: var(--font-size-xs);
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

.import-table {
  width: 100%;
}

.import-table :deep(.el-table__header th) {
  background: var(--panel-2);
  color: var(--muted);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
}

.import-table :deep(.el-table__cell) {
  padding: 9px 0;
  font-size: var(--font-size-sm);
}

.link-btn {
  padding: 0;
  color: var(--accent);
  font-size: var(--font-size-sm);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.link-btn:hover {
  text-decoration: underline;
}

.format-badge {
  display: inline-block;
  padding: 1px var(--space-2);
  color: var(--text-2);
  font-family: var(--mono);
  font-size: var(--font-size-2xs);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.counts {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-2);
  font-size: var(--font-size-xs);
}

.count-ok {
  color: var(--green);
}

.count-fail {
  color: var(--red);
  font-weight: var(--font-weight-semibold);
}

.count-skip {
  color: var(--muted);
}

.count-total {
  color: var(--text-2);
}

.source-cell {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  min-width: 0;
}

.source-name {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.dry-run-tag {
  flex: 0 0 auto;
  padding: 1px var(--space-1);
  color: var(--violet);
  font-size: var(--font-size-2xs);
  background: var(--violet-soft);
  border-radius: var(--radius-sm);
}

.time-cell {
  color: var(--text-2);
  font-size: var(--font-size-xs);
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

@media (max-width: 600px) {
  .toolbar {
    align-items: flex-start;
    gap: var(--space-3);
  }

  .filters {
    flex: 1 1 100%;
    flex-wrap: wrap;
    gap: var(--space-3);
    min-width: 0;
  }

  .filter-item {
    flex: 1 1 100%;
    min-width: 0;
  }

  .filter-select {
    flex: 1;
    width: auto;
    min-width: 0;
  }

  .result-count {
    margin-left: 0;
  }

  .table-foot {
    justify-content: flex-start;
    overflow-x: auto;
  }

  .table-foot :deep(.el-pagination) {
    flex-wrap: wrap;
    row-gap: var(--space-2);
  }
}
</style>
