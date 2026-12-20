<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { Plus, Refresh } from '@element-plus/icons-vue'
import { listImportJobs, getImportBacklog } from '@/api/imports'
import { useUserStore } from '@/stores'
import type { Job, JobStatus, ImportFormat } from '@/types'
import {
  IMPORT_FORMAT_OPTIONS,
  JOB_STATUS_OPTIONS,
  JOB_STATUS_TAG,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const router = useRouter()
const userStore = useUserStore()

const canImport = computed(() => userStore.hasPermission('resource.import'))

const loading = ref(false)
const jobs = ref<Job[]>([])
const total = ref(0)
const backlog = ref<{
  backlog_exceeded: boolean
  alert_active: boolean
  pending_jobs: number
  running_jobs: number
  queued_items: number
  backlog_threshold: number
} | null>(null)

const filters = reactive({
  status: '' as JobStatus | '',
  format: '' as ImportFormat | '',
  sort: 'job_id:desc',
  created_from: '',
  created_to: '',
  page: 1,
  pageSize: 20,
})

const sortOptions = [
  { value: 'job_id:desc', label: '最新任务' },
  { value: 'job_id:asc', label: '最早任务' },
  { value: 'created_at:desc', label: '最近创建' },
  { value: 'created_at:asc', label: '最早创建' },
]

async function fetchList(): Promise<void> {
  loading.value = true
  try {
    const data = await listImportJobs({
      page: filters.page,
      page_size: filters.pageSize,
      sort: filters.sort,
      status: filters.status || undefined,
      format: filters.format || undefined,
      created_from: filters.created_from || undefined,
      created_to: filters.created_to || undefined,
    })
    jobs.value = data.list
    total.value = data.total
  } catch {
    // 列表加载失败提示由请求层统一处理，清空列表
    jobs.value = []
    total.value = 0
  } finally {
    loading.value = false
  }
}

async function fetchBacklog(): Promise<void> {
  try {
    const data = await getImportBacklog()
    backlog.value = data
  } catch {
    // 积压统计加载失败提示由请求层统一处理，隐藏统计区
    backlog.value = null
  }
}

function applyFilters(): void {
  filters.page = 1
  void fetchList()
}

function resetFilters(): void {
  filters.status = ''
  filters.format = ''
  filters.sort = 'job_id:desc'
  filters.created_from = ''
  filters.created_to = ''
  filters.page = 1
  void fetchList()
}

function handlePageChange(page: number): void {
  filters.page = page
  void fetchList()
}

function handleSizeChange(size: number): void {
  filters.pageSize = size
  filters.page = 1
  void fetchList()
}

function goCreate(): void {
  void router.push('/import/create')
}

function goDetail(job: Job): void {
  void router.push(`/import/${job.job_id}`)
}

function createdRangeText(): string {
  if (!filters.created_from && !filters.created_to) return ''
  if (filters.created_from && filters.created_to) {
    return `${filters.created_from} ~ ${filters.created_to}`
  }
  return filters.created_from ? `自 ${filters.created_from}` : `至 ${filters.created_to}`
}

onMounted(() => {
  void fetchList()
  void fetchBacklog()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>导入任务</h1>
        <p class="sub">资源导入任务（CSV / ZIP / 批量草稿）；共 {{ total }} 条</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
        <el-button v-if="canImport" type="primary" :icon="Plus" @click="goCreate">新建导入</el-button>
      </div>
    </header>

    <el-alert
      v-if="backlog?.backlog_exceeded"
      type="warning"
      :closable="false"
      show-icon
      :title="`导入队列积压告警：待处理任务 ${backlog.pending_jobs} + 执行中 ${backlog.running_jobs} + 待执行子项 ${backlog.queued_items} 已超过阈值 ${backlog.backlog_threshold}`"
    />
    <el-alert
      v-else-if="backlog"
      type="info"
      :closable="false"
      show-icon
      :title="`队列健康：待处理 ${backlog.pending_jobs}、执行中 ${backlog.running_jobs}、待执行子项 ${backlog.queued_items}（阈值 ${backlog.backlog_threshold}）`"
    />

    <div class="card">
      <div class="toolbar">
        <el-select
          v-model="filters.status"
          class="filter-select"
          placeholder="状态"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in JOB_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="filters.format"
          class="filter-select"
          placeholder="格式"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in IMPORT_FORMAT_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-date-picker
          v-model="filters.created_from"
          class="date-filter"
          type="datetime"
          placeholder="创建时间起"
          format="YYYY-MM-DD HH:mm"
          value-format="YYYY-MM-DDTHH:mm:ss"
          clearable
        />
        <span class="date-divider">—</span>
        <el-date-picker
          v-model="filters.created_to"
          class="date-filter"
          type="datetime"
          placeholder="创建时间止"
          format="YYYY-MM-DD HH:mm"
          value-format="YYYY-MM-DDTHH:mm:ss"
          clearable
        />
        <el-select v-model="filters.sort" class="filter-select sort-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span v-if="createdRangeText()" class="filter-hint">时间范围：{{ createdRangeText() }}</span>
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <el-table v-loading="loading" :data="jobs" row-key="job_id" empty-text="暂无导入任务">
        <el-table-column label="ID" width="90">
          <template #default="{ row }">
            <span class="mono">#{{ row.job_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="格式" width="110">
          <template #default="{ row }">
            <el-tag size="small" effect="plain">
              {{ optionLabel(IMPORT_FORMAT_OPTIONS, row.format) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag :type="JOB_STATUS_TAG[row.status as JobStatus]" size="small" effect="light">
              {{ optionLabel(JOB_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="总数 / 成功 / 失败 / 跳过" min-width="220">
          <template #default="{ row }">
            <div class="counts">
              <span class="mono strong">{{ row.total_count }}</span>
              <span class="muted"> / </span>
              <span class="mono success">{{ row.success_count }}</span>
              <span class="muted"> / </span>
              <span class="mono danger">{{ row.failed_count }}</span>
              <template v-if="(row.skipped_count ?? 0) > 0">
                <span class="muted"> / </span>
                <span class="mono warning">{{ row.skipped_count }}</span>
              </template>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="创建人" width="140">
          <template #default="{ row }">
            <span>{{ row.created_by_name ?? `#${row.created_by}` }}</span>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="170">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="120" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="goDetail(row)">详情</el-button>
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
  </section>
</template>

<style scoped>
.filter-select {
  width: 140px;
}

.sort-select {
  width: 160px;
}

.date-filter {
  width: 200px;
}

.date-divider {
  color: var(--muted);
}

.filter-hint {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.counts {
  font-size: var(--font-size-sm);
}

.counts .mono {
  font-family: var(--font-mono, ui-monospace, Menlo, Consolas, monospace);
}

.counts .strong {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}

.counts .success {
  color: var(--el-color-success);
}

.counts .danger {
  color: var(--el-color-danger);
}

.counts .warning {
  color: var(--el-color-warning);
}
</style>
