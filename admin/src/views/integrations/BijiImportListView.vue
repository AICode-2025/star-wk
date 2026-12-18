<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { Plus, Refresh } from '@element-plus/icons-vue'
import ImportStatusTag from '@/components/ImportStatusTag.vue'
import { getBijiQuota, listBijiImports } from '@/api/biji'
import { ApiError } from '@/api/http'
import type { BijiImportJob, BijiImportScope, BijiQuota, JobStatus } from '@/types'
import {
  BIJI_MODE_OPTIONS,
  BIJI_SCOPE_OPTIONS,
  JOB_STATUS_OPTIONS,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const router = useRouter()

const loading = ref(false)
const loadingError = ref('')
const jobs = ref<BijiImportJob[]>([])
const total = ref(0)

const quotaLoading = ref(false)
const quotaError = ref('')
const quota = ref<BijiQuota | null>(null)

const filters = reactive({
  status: '' as JobStatus | '',
  scope: '' as BijiImportScope | '',
  sort: 'job_id:desc',
  page: 1,
  pageSize: 10,
})

const sortOptions = [
  { value: 'job_id:desc', label: '最新任务' },
  { value: 'job_id:asc', label: '最早任务' },
  { value: 'created_at:desc', label: '最近创建' },
  { value: 'created_at:asc', label: '最早创建' },
]

async function loadJobs(): Promise<void> {
  loading.value = true
  loadingError.value = ''
  try {
    const data = await listBijiImports({
      page: filters.page,
      page_size: filters.pageSize,
      sort: filters.sort,
      status: filters.status || undefined,
      scope: filters.scope || undefined,
    })
    jobs.value = data.list
    total.value = data.total
    filters.page = data.page
    filters.pageSize = data.page_size
  } catch (error) {
    loadingError.value = error instanceof ApiError ? error.message : '加载得到大脑导入任务失败'
  } finally {
    loading.value = false
  }
}

async function loadQuota(): Promise<void> {
  quotaLoading.value = true
  quotaError.value = ''
  try {
    quota.value = await getBijiQuota()
  } catch (error) {
    quotaError.value = error instanceof ApiError ? error.message : '加载得到大脑配额失败'
  } finally {
    quotaLoading.value = false
  }
}

function applyFilters(): void {
  filters.page = 1
  void loadJobs()
}

function resetFilters(): void {
  filters.status = ''
  filters.scope = ''
  filters.sort = 'job_id:desc'
  filters.page = 1
  void loadJobs()
}

function handlePageChange(page: number): void {
  filters.page = page
  void loadJobs()
}

function handleSizeChange(size: number): void {
  filters.pageSize = size
  filters.page = 1
  void loadJobs()
}

function goCreate(): void {
  void router.push({ name: 'biji-import-create' })
}

function goDetail(job: BijiImportJob): void {
  void router.push({ name: 'biji-import-detail', params: { job_id: job.job_id } })
}

onMounted(() => {
  void loadJobs()
  void loadQuota()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>得到大脑导入</h1>
        <p class="sub">
          只读导入笔记/知识库素材至 knowledge_item；不向得到大脑写回文章，不作为发布通道
          <span class="contract-badge">契约 1.0.0-stage3</span>
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="loadJobs">刷新</el-button>
        <el-button type="primary" :icon="Plus" @click="goCreate">新建导入</el-button>
      </div>
    </header>

    <div class="card quota-card" v-loading="quotaLoading">
      <div class="quota-head">
        <h2>只读配额与边界</h2>
        <el-button text size="small" :disabled="quotaLoading" @click="loadQuota">重新查询配额</el-button>
      </div>
      <div v-if="quotaError" class="error-banner">
        <span>{{ quotaError }}</span>
        <el-button size="small" @click="loadQuota">重试</el-button>
      </div>
      <div v-else-if="quota" class="quota-body">
        <div class="quota-stats">
          <span class="quota-state" :class="quota.available ? 'state-ok' : 'state-bad'">
            {{ quota.available ? '凭据/连通性可用' : '不可用' }}
          </span>
          <span class="quota-item">
            read 剩余
            <b class="mono">{{ quota.read_remaining ?? '—' }}</b>
            / 上限 <b class="mono">{{ quota.read_limit ?? '—' }}</b>
          </span>
          <span class="quota-item">重置时间 <b class="mono">{{ formatDateTime(quota.reset_at) }}</b></span>
          <span v-if="quota.read_limit && quota.read_remaining !== null && quota.read_remaining !== undefined" class="quota-item">
            已用 <b class="mono">{{ quota.read_limit - quota.read_remaining }}</b>
          </span>
          <span v-if="quota.retry_after_ms" class="quota-item danger">
            建议退避 <b class="mono">{{ quota.retry_after_ms }} ms</b>
          </span>
          <span class="quota-item muted">查询时间 {{ formatDateTime(quota.fetched_at) }}</span>
        </div>
        <p v-if="quota.message" class="quota-msg">{{ quota.message }}</p>
      </div>
      <p class="readonly-hint">
        只读边界：仅调用得到大脑只读 REST（笔记/知识库/目录/标签/配额）；<b>不存在写回文章/写笔记端点</b>，也不作为发布通道。
        配额超限按 <span class="mono">retry_after_ms</span> 指数退避并转人工队列；上游失败返回 <span class="mono">50003</span>（不返回 API Key / 原始报文）。
      </p>
    </div>

    <div class="card">
      <div class="toolbar">
        <el-select v-model="filters.status" class="filter-select" placeholder="状态" clearable @change="applyFilters">
          <el-option
            v-for="item in JOB_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.scope" class="filter-select" placeholder="导入范围" clearable @change="applyFilters">
          <el-option
            v-for="item in BIJI_SCOPE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.sort" class="filter-select sort-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <div v-if="loadingError" class="error-banner inner">
        <span>{{ loadingError }}</span>
        <el-button size="small" @click="loadJobs">重试</el-button>
      </div>

      <el-table v-loading="loading" :data="jobs" row-key="job_id">
        <el-table-column label="任务" width="100">
          <template #default="{ row }">
            <button class="link-btn mono" type="button" @click="goDetail(row)">#{{ row.job_id }}</button>
          </template>
        </el-table-column>
        <el-table-column label="范围" width="180">
          <template #default="{ row }">
            {{ optionLabel(BIJI_SCOPE_OPTIONS, row.scope) }}
          </template>
        </el-table-column>
        <el-table-column label="模式" width="160">
          <template #default="{ row }">
            {{ optionLabel(BIJI_MODE_OPTIONS, row.mode) }}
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
              <span v-if="(row.skipped_count ?? 0) > 0" class="count-skip">{{ row.skipped_count }} 跳过</span>
              <span class="count-total">/ 共 {{ row.total_count }} 条</span>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="游标 cursor" min-width="170">
          <template #default="{ row }">
            <span v-if="row.cursor" class="mono cursor-text">{{ row.cursor }}</span>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="创建人" width="90">
          <template #default="{ row }">
            <span class="mono">#{{ row.created_by }}</span>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="88" align="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="goDetail(row)">详情</el-button>
          </template>
        </el-table-column>
        <template #empty>
          <div class="empty">
            <span>暂无得到大脑导入任务</span>
            <el-button type="primary" link size="small" @click="goCreate">新建导入</el-button>
          </div>
        </template>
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
.page-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-6);
}

.page-title h1 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-page);
  font-weight: var(--font-weight-strong);
  letter-spacing: -0.2px;
}

.sub {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
  margin: var(--space-1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.contract-badge {
  padding: 1px var(--space-2);
  color: var(--accent);
  font-size: var(--font-size-2xs);
  background: var(--primary-soft);
  border-radius: var(--radius-sm);
}

.page-actions {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin-left: auto;
}

.quota-card {
  padding: var(--space-5) var(--space-6);
}

.quota-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: var(--space-3);
}

.quota-head h2 {
  margin: 0;
  color: var(--text);
  font-size: 12.5px;
  font-weight: var(--font-weight-strong);
}

.quota-stats {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-5);
  font-size: var(--font-size-xs);
  color: var(--text-2);
}

.quota-state {
  padding: 1px var(--space-2);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  border-radius: var(--radius-sm);
}

.state-ok {
  color: var(--green);
  background: var(--green-soft);
}

.state-bad {
  color: var(--red);
  background: var(--red-soft);
}

.quota-item b {
  color: var(--text);
}

.quota-item.muted {
  margin-left: auto;
  color: var(--muted);
}

.quota-item.danger {
  color: var(--red);
}

.quota-msg {
  margin: var(--space-2) 0 0;
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.readonly-hint {
  padding-top: var(--space-3);
  margin: var(--space-3) 0 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.7;
  border-top: 1px solid var(--line-2);
}

.readonly-hint b {
  color: var(--text-2);
}

.filter-select {
  width: 150px;
}

.sort-select {
  width: 140px;
}

.error-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-4);
  padding: var(--space-3) var(--space-4);
  margin-bottom: var(--space-3);
  color: var(--red);
  font-size: var(--font-size-sm);
  background: var(--red-soft);
  border-radius: var(--radius-md);
}

.error-banner.inner {
  margin: var(--space-4) var(--space-6) 0;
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

.cursor-text {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  word-break: break-all;
}

.muted {
  color: var(--muted);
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
</style>
