<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import ImportStatusTag from '@/components/ImportStatusTag.vue'
import {
  createNetdiskCheckTask,
  getNetdiskCheckTask,
  listNetdiskCheckResults,
  listNetdiskCheckTasks,
  markNetdiskCheckResult,
  recheckNetdiskCheckResult,
} from '@/api/netdiskChecks'
import { ApiError } from '@/api/http'
import type {
  JobStatus,
  NetdiskCheckHandleStatus,
  NetdiskCheckPlatform,
  NetdiskCheckResult,
  NetdiskCheckScope,
  NetdiskCheckStatus,
  NetdiskCheckTask,
  NetdiskCheckTaskCreateRequest,
  NetdiskCheckTaskDetail,
} from '@/types'
import {
  JOB_STATUS_OPTIONS,
  NETDISK_CHECK_HANDLE_STATUS_OPTIONS,
  NETDISK_CHECK_HANDLE_STATUS_TAG,
  NETDISK_CHECK_PLATFORM_OPTIONS,
  NETDISK_CHECK_SCOPE_OPTIONS,
  NETDISK_CHECK_SKIP_REASON_OPTIONS,
  NETDISK_CHECK_STATUS_OPTIONS,
  NETDISK_CHECK_STATUS_TAG,
  netdiskCheckPlatformLabel,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const router = useRouter()

const activeTab = ref<'tasks' | 'results'>('tasks')

function refreshCurrent(): void {
  if (activeTab.value === 'tasks') {
    void loadTasks()
  } else {
    void loadResults()
  }
}

function switchTab(tab: 'tasks' | 'results'): void {
  activeTab.value = tab
  if (tab === 'tasks') {
    void loadTasks()
  } else {
    void loadResults()
  }
}

/* ===== 任务列表 ===== */
const taskLoading = ref(false)
const taskError = ref('')
const tasks = ref<NetdiskCheckTask[]>([])
const taskTotal = ref(0)

const taskFilters = reactive({
  status: '' as JobStatus | '',
  sort: 'job_id:desc',
  createdFrom: '',
  createdTo: '',
  page: 1,
  pageSize: 10,
})

const taskSortOptions = [
  { value: 'job_id:desc', label: '最新任务' },
  { value: 'job_id:asc', label: '最早任务' },
  { value: 'created_at:desc', label: '最近创建' },
  { value: 'created_at:asc', label: '最早创建' },
  { value: 'updated_at:desc', label: '最近更新' },
]

async function loadTasks(): Promise<void> {
  taskLoading.value = true
  taskError.value = ''
  try {
    const data = await listNetdiskCheckTasks({
      page: taskFilters.page,
      page_size: taskFilters.pageSize,
      sort: taskFilters.sort,
      status: taskFilters.status || undefined,
      created_from: taskFilters.createdFrom || undefined,
      created_to: taskFilters.createdTo || undefined,
    })
    tasks.value = data.list
    taskTotal.value = data.total
    taskFilters.page = data.page
    taskFilters.pageSize = data.page_size
  } catch (error) {
    tasks.value = []
    taskTotal.value = 0
    taskError.value = error instanceof ApiError ? error.message : '加载网盘检测任务失败'
  } finally {
    taskLoading.value = false
  }
}

function applyTaskFilters(): void {
  taskFilters.page = 1
  void loadTasks()
}

function resetTaskFilters(): void {
  taskFilters.status = ''
  taskFilters.sort = 'job_id:desc'
  taskFilters.createdFrom = ''
  taskFilters.createdTo = ''
  taskFilters.page = 1
  void loadTasks()
}

function handleTaskPageChange(page: number): void {
  taskFilters.page = page
  void loadTasks()
}

function handleTaskSizeChange(size: number): void {
  taskFilters.pageSize = size
  taskFilters.page = 1
  void loadTasks()
}

/* ===== 任务详情（抽屉） ===== */
const detailVisible = ref(false)
const detailLoading = ref(false)
const detailError = ref('')
const detailJobId = ref<number | null>(null)
const detail = ref<NetdiskCheckTaskDetail | null>(null)

async function loadTaskDetail(): Promise<void> {
  if (detailJobId.value === null) return
  detailLoading.value = true
  detailError.value = ''
  try {
    detail.value = await getNetdiskCheckTask(detailJobId.value)
  } catch (error) {
    detail.value = null
    detailError.value = error instanceof ApiError ? error.message : '加载网盘检测任务详情失败'
  } finally {
    detailLoading.value = false
  }
}

function openTaskDetail(job: NetdiskCheckTask): void {
  detailJobId.value = job.job_id
  detail.value = null
  detailError.value = ''
  detailVisible.value = true
  void loadTaskDetail()
}

/* ===== 结果列表 ===== */
const resultLoading = ref(false)
const resultError = ref('')
const results = ref<NetdiskCheckResult[]>([])
const resultTotal = ref(0)

// 输入态筛选（绑定表单控件）与已应用筛选分离，避免未提交的非法输入被刷新/翻页带入请求
const resultFilters = reactive({
  status: '' as NetdiskCheckStatus | '',
  platform: '' as NetdiskCheckPlatform | '',
  handleStatus: '' as NetdiskCheckHandleStatus | '',
  resourceId: '',
  keyword: '',
  lastCheckedFrom: '',
  lastCheckedTo: '',
  sort: 'last_checked_at:desc',
})

const appliedResultFilters = reactive({
  status: '' as NetdiskCheckStatus | '',
  platform: '' as NetdiskCheckPlatform | '',
  handleStatus: '' as NetdiskCheckHandleStatus | '',
  resourceId: undefined as number | undefined,
  keyword: '',
  lastCheckedFrom: '',
  lastCheckedTo: '',
  sort: 'last_checked_at:desc',
  page: 1,
  pageSize: 10,
})

const resultSortOptions = [
  { value: 'last_checked_at:desc', label: '最近检测' },
  { value: 'last_checked_at:asc', label: '最早检测' },
  { value: 'result_id:desc', label: '最新结果' },
  { value: 'result_id:asc', label: '最早结果' },
  { value: 'updated_at:desc', label: '最近更新' },
]

async function loadResults(): Promise<void> {
  const resourceId = appliedResultFilters.resourceId
  if (resourceId !== undefined && (!Number.isInteger(resourceId) || resourceId < 1)) {
    resultError.value = '资源 ID 须为正整数'
    return
  }
  resultLoading.value = true
  resultError.value = ''
  try {
    const data = await listNetdiskCheckResults({
      page: appliedResultFilters.page,
      page_size: appliedResultFilters.pageSize,
      sort: appliedResultFilters.sort,
      status: appliedResultFilters.status || undefined,
      platform: appliedResultFilters.platform || undefined,
      handle_status: appliedResultFilters.handleStatus || undefined,
      resource_id: resourceId,
      keyword: appliedResultFilters.keyword || undefined,
      last_checked_from: appliedResultFilters.lastCheckedFrom || undefined,
      last_checked_to: appliedResultFilters.lastCheckedTo || undefined,
    })
    results.value = data.list
    resultTotal.value = data.total
    appliedResultFilters.page = data.page
    appliedResultFilters.pageSize = data.page_size
  } catch (error) {
    results.value = []
    resultTotal.value = 0
    resultError.value = error instanceof ApiError ? error.message : '加载网盘检测结果失败'
  } finally {
    resultLoading.value = false
  }
}

function applyResultFilters(): void {
  const resourceIdText = resultFilters.resourceId.trim()
  let resourceId: number | undefined
  if (resourceIdText) {
    if (!/^\d+$/.test(resourceIdText) || Number(resourceIdText) < 1) {
      ElMessage.warning('资源 ID 须为正整数')
      return
    }
    resourceId = Number(resourceIdText)
  }
  appliedResultFilters.status = resultFilters.status
  appliedResultFilters.platform = resultFilters.platform
  appliedResultFilters.handleStatus = resultFilters.handleStatus
  appliedResultFilters.resourceId = resourceId
  appliedResultFilters.keyword = resultFilters.keyword.trim()
  appliedResultFilters.lastCheckedFrom = resultFilters.lastCheckedFrom
  appliedResultFilters.lastCheckedTo = resultFilters.lastCheckedTo
  appliedResultFilters.sort = resultFilters.sort
  appliedResultFilters.page = 1
  void loadResults()
}

function resetResultFilters(): void {
  resultFilters.status = ''
  resultFilters.platform = ''
  resultFilters.handleStatus = ''
  resultFilters.resourceId = ''
  resultFilters.keyword = ''
  resultFilters.lastCheckedFrom = ''
  resultFilters.lastCheckedTo = ''
  resultFilters.sort = 'last_checked_at:desc'
  appliedResultFilters.status = ''
  appliedResultFilters.platform = ''
  appliedResultFilters.handleStatus = ''
  appliedResultFilters.resourceId = undefined
  appliedResultFilters.keyword = ''
  appliedResultFilters.lastCheckedFrom = ''
  appliedResultFilters.lastCheckedTo = ''
  appliedResultFilters.sort = 'last_checked_at:desc'
  appliedResultFilters.page = 1
  void loadResults()
}

function handleResultPageChange(page: number): void {
  appliedResultFilters.page = page
  void loadResults()
}

function handleResultSizeChange(size: number): void {
  appliedResultFilters.pageSize = size
  appliedResultFilters.page = 1
  void loadResults()
}

function replaceResult(updated: NetdiskCheckResult): void {
  const index = results.value.findIndex((item) => item.result_id === updated.result_id)
  if (index >= 0) {
    results.value[index] = updated
  }
}

const recheckingId = ref<number | null>(null)
const markingKey = ref<string | null>(null)

async function handleRecheck(row: NetdiskCheckResult): Promise<void> {
  if (recheckingId.value !== null || markingKey.value !== null) return
  recheckingId.value = row.result_id
  try {
    const updated = await recheckNetdiskCheckResult(row.result_id)
    replaceResult(updated)
    ElMessage.success(
      `结果 #${row.result_id} 已重检：${optionLabel(NETDISK_CHECK_STATUS_OPTIONS, updated.status)}`,
    )
  } catch {
    // 错误提示由请求层统一处理（含 409/40902 外链已变更、429/42901 平台限流冷却）
  } finally {
    recheckingId.value = null
  }
}

async function handleMark(row: NetdiskCheckResult, action: 'offline' | 'ignore'): Promise<void> {
  if (recheckingId.value !== null || markingKey.value !== null) return
  if (row.status !== 'invalid' || row.handle_status !== 'pending') return
  const isOffline = action === 'offline'
  const platformName = netdiskCheckPlatformLabel(row.platform)
  const title = isOffline ? `下线资源 #${row.resource_id}` : `忽略检测结果 #${row.result_id}`
  const message = isOffline
    ? `检测结果 #${row.result_id}（资源 #${row.resource_id}，${platformName}）标记为失效。系统默认不自动下架，本次人工确认后才会将资源置为已下线并清空发布渠道；下线不会撤销用户既有权益。`
    : `检测结果 #${row.result_id}（资源 #${row.resource_id}，${platformName}）标记为失效。忽略仅标记为已忽略，不改变资源上下架状态；系统默认不自动下架，也不会撤销用户权益。`
  let reason = ''
  try {
    const result = await ElMessageBox.prompt(message, title, {
      confirmButtonText: isOffline ? '确认下线' : '确认忽略',
      cancelButtonText: '取消',
      inputType: 'textarea',
      inputPlaceholder: '处理备注（可选，最多 255 字，写入审计）',
      inputValidator: (value: string) =>
        value.trim().length > 255 ? '处理备注不能超过 255 字' : true,
      type: isOffline ? 'warning' : 'info',
    })
    reason = result.value.trim()
  } catch {
    // 用户取消或关闭输入框，直接返回
    return
  }
  markingKey.value = `${row.result_id}:${action}`
  try {
    const updated = await markNetdiskCheckResult(row.result_id, {
      action,
      confirm: true,
      ...(reason ? { reason } : {}),
    })
    replaceResult(updated)
    if (isOffline) {
      ElMessage.success(`资源 #${row.resource_id} 已下线（未撤销用户权益）`)
    } else {
      ElMessage.success(`检测结果 #${row.result_id} 已忽略`)
    }
  } catch {
    // 错误提示由请求层统一处理
  } finally {
    markingKey.value = null
  }
}

/* ===== 创建任务 ===== */
const createVisible = ref(false)
const createSubmitting = ref(false)
const createError = ref('')
const createForm = reactive({
  scope: 'due' as NetdiskCheckScope,
  resourceIdsText: '',
  limit: 200,
  reason: '',
  idempotencyKey: '',
})

function generateIdempotencyKey(): string {
  const randomPart =
    typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
      ? crypto.randomUUID().replace(/-/g, '').slice(0, 12)
      : Math.random().toString(36).slice(2, 14)
  return `netdisk-${Date.now().toString(36)}-${randomPart}`.slice(0, 64)
}

function openCreate(): void {
  createError.value = ''
  createForm.scope = 'due'
  createForm.resourceIdsText = ''
  createForm.limit = 200
  createForm.reason = ''
  createForm.idempotencyKey = generateIdempotencyKey()
  createVisible.value = true
}

function parseResourceIds(text: string): { ids: number[]; error: string | null } {
  const tokens = text
    .split(/[\s,，;；]+/)
    .map((part) => part.trim())
    .filter(Boolean)
  if (tokens.length === 0) return { ids: [], error: 'scope=resources 时必须填写 resource_ids' }
  const ids: number[] = []
  for (const token of tokens) {
    if (!/^\d+$/.test(token) || Number(token) < 1) {
      return { ids: [], error: `resource_ids 含非法 ID：${token}（需为正整数）` }
    }
    ids.push(Number(token))
  }
  if (ids.length > 200) return { ids: [], error: 'resource_ids 最多 200 个' }
  if (new Set(ids).size !== ids.length) return { ids: [], error: 'resource_ids 不能重复' }
  return { ids, error: null }
}

async function submitCreate(): Promise<void> {
  if (createSubmitting.value) return
  createError.value = ''
  const payload: NetdiskCheckTaskCreateRequest = { scope: createForm.scope }
  if (createForm.scope === 'due') {
    if (
      typeof createForm.limit !== 'number' ||
      !Number.isInteger(createForm.limit) ||
      createForm.limit < 1 ||
      createForm.limit > 500
    ) {
      createError.value = 'limit 须为 1..500 的整数（单次上限 500）'
      return
    }
    payload.limit = createForm.limit
  } else {
    const parsed = parseResourceIds(createForm.resourceIdsText)
    if (parsed.error) {
      createError.value = parsed.error
      return
    }
    payload.resource_ids = parsed.ids
  }
  const reason = createForm.reason.trim()
  if (reason.length > 255) {
    createError.value = 'reason 长度不能超过 255'
    return
  }
  if (reason) payload.reason = reason
  const idempotencyKey = createForm.idempotencyKey.trim()
  if (idempotencyKey.length > 64) {
    createError.value = 'Idempotency-Key 长度不能超过 64'
    return
  }

  createSubmitting.value = true
  try {
    const task = await createNetdiskCheckTask(payload, idempotencyKey || undefined)
    createVisible.value = false
    ElMessage.success(`检测任务 #${task.job_id} 已创建，将异步执行`)
    activeTab.value = 'tasks'
    taskFilters.page = 1
    await loadTasks()
  } catch (error) {
    createError.value = error instanceof ApiError ? error.message : '创建网盘检测任务失败'
  } finally {
    createSubmitting.value = false
  }
}

function goResource(resourceId: number): void {
  void router.push(`/resources/${resourceId}`)
}

onMounted(() => {
  void loadTasks()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>网盘检测</h1>
        <p class="sub">
          本轮支持百度网盘、夸克网盘公开分享链接，其他平台暂不支持；默认只标记、不自动下架，失效结果需人工确认处理
        </p>
      </div>
      <div class="tab-nav">
        <button
          class="tab-link"
          :class="{ active: activeTab === 'tasks' }"
          type="button"
          @click="switchTab('tasks')"
        >
          检测任务
        </button>
        <button
          class="tab-link"
          :class="{ active: activeTab === 'results' }"
          type="button"
          @click="switchTab('results')"
        >
          检测结果
        </button>
      </div>
      <div class="page-actions">
        <el-button
          :icon="Refresh"
          :loading="activeTab === 'tasks' ? taskLoading : resultLoading"
          @click="refreshCurrent"
        >
          刷新
        </el-button>
        <el-button type="primary" :icon="Plus" @click="openCreate">新建检测任务</el-button>
      </div>
    </header>

    <!-- 任务列表 -->
    <div v-if="activeTab === 'tasks'" class="card">
      <div class="toolbar">
        <el-select
          v-model="taskFilters.status"
          class="filter-select"
          placeholder="任务状态"
          clearable
          @change="applyTaskFilters"
        >
          <el-option
            v-for="item in JOB_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-date-picker
          v-model="taskFilters.createdFrom"
          class="date-filter"
          type="datetime"
          placeholder="创建时间起"
          format="YYYY-MM-DD HH:mm"
          value-format="YYYY-MM-DDTHH:mm:ssZ"
          clearable
        />
        <span class="date-divider">—</span>
        <el-date-picker
          v-model="taskFilters.createdTo"
          class="date-filter"
          type="datetime"
          placeholder="创建时间止"
          format="YYYY-MM-DD HH:mm"
          value-format="YYYY-MM-DDTHH:mm:ssZ"
          clearable
        />
        <el-select v-model="taskFilters.sort" class="filter-select" @change="applyTaskFilters">
          <el-option v-for="item in taskSortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link :icon="Search" @click="applyTaskFilters">查询</el-button>
        <el-button link @click="resetTaskFilters">重置</el-button>
      </div>

      <div v-if="taskError" class="error-banner">
        <span>{{ taskError }}</span>
        <el-button size="small" @click="loadTasks">重试</el-button>
      </div>

      <el-table v-loading="taskLoading" :data="tasks" row-key="job_id">
        <el-table-column label="任务" width="96">
          <template #default="{ row }">
            <button class="link-btn mono" type="button" @click="openTaskDetail(row)">
              #{{ row.job_id }}
            </button>
          </template>
        </el-table-column>
        <el-table-column label="检测范围" width="170">
          <template #default="{ row }">
            {{ optionLabel(NETDISK_CHECK_SCOPE_OPTIONS, row.scope) }}
          </template>
        </el-table-column>
        <el-table-column label="状态" width="112">
          <template #default="{ row }">
            <ImportStatusTag :status="row.status" scope="job" />
          </template>
        </el-table-column>
        <el-table-column label="执行统计" min-width="220">
          <template #default="{ row }">
            <div class="counts">
              <span class="count-total">共 {{ row.total_count }}</span>
              <span class="count-ok">成功 {{ row.success_count }}</span>
              <span :class="row.failed_count > 0 ? 'count-fail' : 'count-total'">
                失败 {{ row.failed_count }}
              </span>
              <span class="count-total">跳过 {{ row.skipped_count }}</span>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="检测状态统计" min-width="260">
          <template #default="{ row }">
            <div class="counts">
              <span class="count-ok">有效 {{ row.valid_count }}</span>
              <span :class="row.invalid_count > 0 ? 'count-fail' : 'count-total'">
                失效 {{ row.invalid_count }}
              </span>
              <span class="count-warn">需提取码 {{ row.password_required_count }}</span>
              <span class="count-total">无法判定 {{ row.unknown_count }}</span>
              <span class="count-limit">限流 {{ row.rate_limited_count }}</span>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="创建人" width="86">
          <template #default="{ row }">
            <span class="mono">#{{ row.created_by }}</span>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="148">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="148">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="80" fixed="right" align="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="openTaskDetail(row)">详情</el-button>
          </template>
        </el-table-column>
        <template #empty>
          <div class="empty">
            <span>暂无网盘检测任务</span>
            <el-button type="primary" link size="small" @click="openCreate">新建检测任务</el-button>
          </div>
        </template>
      </el-table>

      <div class="pager">
        <span>共 {{ taskTotal }} 条</span>
        <el-pagination
          :current-page="taskFilters.page"
          :page-size="taskFilters.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="taskTotal"
          layout="sizes, prev, pager, next"
          background
          @current-change="handleTaskPageChange"
          @size-change="handleTaskSizeChange"
        />
      </div>
    </div>

    <!-- 结果列表 -->
    <div v-else class="card">
      <div class="result-note">
        默认只标记、不自动下架；仅 <span class="mono">invalid</span> 且待处理的结果可人工「下线资源」或「忽略」，
        下线不撤销用户既有权益。
      </div>
      <div class="toolbar">
        <el-select
          v-model="resultFilters.status"
          class="filter-select"
          placeholder="检测状态"
          clearable
          @change="applyResultFilters"
        >
          <el-option
            v-for="item in NETDISK_CHECK_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="resultFilters.platform"
          class="filter-select"
          placeholder="网盘平台"
          clearable
          @change="applyResultFilters"
        >
          <el-option
            v-for="item in NETDISK_CHECK_PLATFORM_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="resultFilters.handleStatus"
          class="filter-select"
          placeholder="处理状态"
          clearable
          @change="applyResultFilters"
        >
          <el-option
            v-for="item in NETDISK_CHECK_HANDLE_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-input
          v-model="resultFilters.resourceId"
          class="id-input"
          placeholder="资源 ID"
          clearable
          @keyup.enter="applyResultFilters"
          @clear="applyResultFilters"
        />
        <el-input
          v-model="resultFilters.keyword"
          class="keyword-input"
          placeholder="外链 host 模糊搜索"
          clearable
          @keyup.enter="applyResultFilters"
          @clear="applyResultFilters"
        />
        <el-date-picker
          v-model="resultFilters.lastCheckedFrom"
          class="date-filter"
          type="datetime"
          placeholder="检测时间起"
          format="YYYY-MM-DD HH:mm"
          value-format="YYYY-MM-DDTHH:mm:ssZ"
          clearable
        />
        <span class="date-divider">—</span>
        <el-date-picker
          v-model="resultFilters.lastCheckedTo"
          class="date-filter"
          type="datetime"
          placeholder="检测时间止"
          format="YYYY-MM-DD HH:mm"
          value-format="YYYY-MM-DDTHH:mm:ssZ"
          clearable
        />
        <el-select v-model="resultFilters.sort" class="filter-select" @change="applyResultFilters">
          <el-option v-for="item in resultSortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link :icon="Search" @click="applyResultFilters">查询</el-button>
        <el-button link @click="resetResultFilters">重置</el-button>
      </div>

      <div v-if="resultError" class="error-banner">
        <span>{{ resultError }}</span>
        <el-button size="small" @click="loadResults">重试</el-button>
      </div>

      <el-table v-loading="resultLoading" :data="results" row-key="result_id">
        <el-table-column label="结果" width="86">
          <template #default="{ row }">
            <span class="mono">#{{ row.result_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="资源" width="94">
          <template #default="{ row }">
            <button class="link-btn mono" type="button" @click="goResource(row.resource_id)">
              #{{ row.resource_id }}
            </button>
          </template>
        </el-table-column>
        <el-table-column label="外链 host" min-width="150">
          <template #default="{ row }">
            <span class="mono">{{ row.link_host }}</span>
          </template>
        </el-table-column>
        <el-table-column label="平台" width="110">
          <template #default="{ row }">
            {{ netdiskCheckPlatformLabel(row.platform) }}
          </template>
        </el-table-column>
        <el-table-column label="检测状态" width="112">
          <template #default="{ row }">
            <el-tag :type="NETDISK_CHECK_STATUS_TAG[row.status as NetdiskCheckStatus]" size="small" effect="light">
              {{ optionLabel(NETDISK_CHECK_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="HTTP" width="78">
          <template #default="{ row }">
            <span v-if="row.http_status !== null && row.http_status !== undefined" class="mono">
              {{ row.http_status }}
            </span>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="处理状态" width="104">
          <template #default="{ row }">
            <el-tag
              :type="NETDISK_CHECK_HANDLE_STATUS_TAG[row.handle_status as NetdiskCheckHandleStatus]"
              size="small"
              effect="plain"
            >
              {{ optionLabel(NETDISK_CHECK_HANDLE_STATUS_OPTIONS, row.handle_status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="最近检测时间" width="148">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.last_checked_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="错误摘要（脱敏）" min-width="180">
          <template #default="{ row }">
            <span v-if="row.error_summary" class="error-text">{{ row.error_summary }}</span>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="处理信息" min-width="160">
          <template #default="{ row }">
            <div v-if="row.handle_status !== 'pending'" class="handle-info">
              <span class="mono muted">管理员 #{{ row.handled_by ?? '—' }}</span>
              <span class="mono muted">{{ formatDateTime(row.handled_at) }}</span>
              <span v-if="row.handle_reason" class="handle-reason">{{ row.handle_reason }}</span>
            </div>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="200" fixed="right" align="right">
          <template #default="{ row }">
            <div class="table-actions row-actions">
              <el-button
                link
                type="primary"
                size="small"
                :loading="recheckingId === row.result_id"
                :disabled="
                  markingKey !== null || (recheckingId !== null && recheckingId !== row.result_id)
                "
                @click="handleRecheck(row)"
              >
                重检
              </el-button>
              <template v-if="row.status === 'invalid' && row.handle_status === 'pending'">
                <el-button
                  link
                  type="danger"
                  size="small"
                  :loading="markingKey === `${row.result_id}:offline`"
                  :disabled="recheckingId !== null || markingKey !== null"
                  @click="handleMark(row, 'offline')"
                >
                  下线资源
                </el-button>
                <el-button
                  link
                  type="primary"
                  size="small"
                  :loading="markingKey === `${row.result_id}:ignore`"
                  :disabled="recheckingId !== null || markingKey !== null"
                  @click="handleMark(row, 'ignore')"
                >
                  忽略
                </el-button>
              </template>
            </div>
          </template>
        </el-table-column>
        <template #empty>
          <div class="empty">
            <span>{{ resultError ? '加载失败，请稍后重试' : '暂无网盘检测结果' }}</span>
          </div>
        </template>
      </el-table>

      <div class="pager">
        <span>共 {{ resultTotal }} 条</span>
        <el-pagination
          :current-page="appliedResultFilters.page"
          :page-size="appliedResultFilters.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="resultTotal"
          layout="sizes, prev, pager, next"
          background
          @current-change="handleResultPageChange"
          @size-change="handleResultSizeChange"
        />
      </div>
    </div>

    <!-- 任务详情 -->
    <el-drawer
      v-model="detailVisible"
      :title="detailJobId !== null ? `网盘检测任务 #${detailJobId}` : '网盘检测任务详情'"
      size="920px"
      destroy-on-close
    >
      <div v-loading="detailLoading" class="drawer-body">
        <div v-if="detailError" class="error-banner drawer-error">
          <span>{{ detailError }}</span>
          <el-button size="small" @click="loadTaskDetail">重试</el-button>
        </div>
        <template v-else-if="detail">
          <el-descriptions :column="3" border size="small">
            <el-descriptions-item label="任务 ID">#{{ detail.job.job_id }}</el-descriptions-item>
            <el-descriptions-item label="检测范围">
              {{ optionLabel(NETDISK_CHECK_SCOPE_OPTIONS, detail.job.scope) }}
            </el-descriptions-item>
            <el-descriptions-item label="状态">
              <ImportStatusTag :status="detail.job.status" scope="job" />
            </el-descriptions-item>
            <el-descriptions-item label="创建人">#{{ detail.job.created_by }}</el-descriptions-item>
            <el-descriptions-item label="创建时间">{{ formatDateTime(detail.job.created_at) }}</el-descriptions-item>
            <el-descriptions-item label="更新时间">{{ formatDateTime(detail.job.updated_at) }}</el-descriptions-item>
            <el-descriptions-item label="总数 / 成功 / 失败 / 跳过">
              {{ detail.job.total_count }} / {{ detail.job.success_count }} / {{ detail.job.failed_count }} /
              {{ detail.job.skipped_count }}
            </el-descriptions-item>
            <el-descriptions-item label="有效 / 失效">
              {{ detail.job.valid_count }} / {{ detail.job.invalid_count }}
            </el-descriptions-item>
            <el-descriptions-item label="需提取码 / 无法判定 / 限流">
              {{ detail.job.password_required_count }} / {{ detail.job.unknown_count }} /
              {{ detail.job.rate_limited_count }}
            </el-descriptions-item>
          </el-descriptions>

          <h3 class="section-title">检测子项（{{ detail.items.length }} 条，单批上限 500）</h3>
          <el-table :data="detail.items" row-key="item_id" max-height="460">
            <el-table-column label="子项" width="86">
              <template #default="{ row }">
                <span class="mono">#{{ row.item_id }}</span>
              </template>
            </el-table-column>
            <el-table-column label="资源" width="90">
              <template #default="{ row }">
                <button class="link-btn mono" type="button" @click="goResource(row.resource_id)">
                  #{{ row.resource_id }}
                </button>
              </template>
            </el-table-column>
            <el-table-column label="平台" width="104">
              <template #default="{ row }">
                {{ netdiskCheckPlatformLabel(row.platform) }}
              </template>
            </el-table-column>
            <el-table-column label="子项状态" width="104">
              <template #default="{ row }">
                <ImportStatusTag :status="row.status" scope="item" />
              </template>
            </el-table-column>
            <el-table-column label="检测状态" width="108">
              <template #default="{ row }">
                <el-tag
                  v-if="row.check_status"
                  :type="NETDISK_CHECK_STATUS_TAG[row.check_status as NetdiskCheckStatus]"
                  size="small"
                  effect="light"
                >
                  {{ optionLabel(NETDISK_CHECK_STATUS_OPTIONS, row.check_status) }}
                </el-tag>
                <span v-else class="muted">—</span>
              </template>
            </el-table-column>
            <el-table-column label="HTTP" width="72">
              <template #default="{ row }">
                <span v-if="row.http_status !== null && row.http_status !== undefined" class="mono">
                  {{ row.http_status }}
                </span>
                <span v-else class="muted">—</span>
              </template>
            </el-table-column>
            <el-table-column label="结果 ID" width="86">
              <template #default="{ row }">
                <span v-if="row.result_id !== null && row.result_id !== undefined" class="mono">
                  #{{ row.result_id }}
                </span>
                <span v-else class="muted">—</span>
              </template>
            </el-table-column>
            <el-table-column label="跳过原因 / 错误摘要" min-width="200">
              <template #default="{ row }">
                <span v-if="row.skip_reason" class="skip-text">
                  {{ optionLabel(NETDISK_CHECK_SKIP_REASON_OPTIONS, row.skip_reason) }}
                </span>
                <span v-else-if="row.error_message" class="error-text">{{ row.error_message }}</span>
                <span v-else class="muted">—</span>
              </template>
            </el-table-column>
            <el-table-column label="重试" width="64">
              <template #default="{ row }">
                <span class="mono muted">{{ row.retry_count }}</span>
              </template>
            </el-table-column>
            <el-table-column label="更新时间" width="148">
              <template #default="{ row }">
                <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
              </template>
            </el-table-column>
            <template #empty>
              <div class="empty">该任务暂无检测子项</div>
            </template>
          </el-table>
        </template>
        <div v-else-if="!detailLoading" class="empty">暂无详情</div>
      </div>
    </el-drawer>

    <!-- 新建检测任务 -->
    <el-dialog v-model="createVisible" title="新建网盘检测任务" width="540px" destroy-on-close>
      <div class="dialog-body">
        <div class="field">
          <span class="field-label">检测范围（scope）</span>
          <el-radio-group v-model="createForm.scope" :disabled="createSubmitting">
            <el-radio
              v-for="item in NETDISK_CHECK_SCOPE_OPTIONS"
              :key="item.value"
              :value="item.value"
            >
              {{ item.label }}
            </el-radio>
          </el-radio-group>
        </div>
        <div v-if="createForm.scope === 'due'" class="field">
          <span class="field-label">单次上限（limit，1..500，默认 200）</span>
          <el-input-number
            v-model="createForm.limit"
            :min="1"
            :max="500"
            :step="10"
            controls-position="right"
            :disabled="createSubmitting"
          />
          <span class="form-hint">
            按最近检测时间升序（无结果优先）轮转已发布 link_only 资源；本轮支持百度网盘、夸克网盘公开分享链接，其他平台域名跳过并计入 skipped_count。
          </span>
        </div>
        <div v-else class="field">
          <span class="field-label">资源 ID（resource_ids，1..200 个，逗号/空格分隔）</span>
          <el-input
            v-model="createForm.resourceIdsText"
            type="textarea"
            :rows="2"
            placeholder="如：2301,2302,2303（仅 storage_kind=link_only 资源）"
            :disabled="createSubmitting"
          />
          <span class="form-hint">正整数、去重、最多 200 个；非 link_only 或不存在的资源将返回 422。</span>
        </div>
        <div class="field">
          <span class="field-label">原因（reason，可选，写入审计）</span>
          <el-input
            v-model="createForm.reason"
            type="textarea"
            :rows="2"
            maxlength="255"
            show-word-limit
            placeholder="如：每日低峰检测 / 运营手动核验"
            :disabled="createSubmitting"
          />
        </div>
        <div class="field">
          <span class="field-label">幂等键（Idempotency-Key，可选，≤64 字符）</span>
          <div class="key-row">
            <el-input
              v-model="createForm.idempotencyKey"
              maxlength="64"
              show-word-limit
              placeholder="留空则不携带幂等键"
              :disabled="createSubmitting"
            />
            <el-button
              :disabled="createSubmitting"
              @click="createForm.idempotencyKey = generateIdempotencyKey()"
            >
              重新生成
            </el-button>
          </div>
          <span class="form-hint">
            24h 内相同幂等键重复提交返回同一任务，不重复创建 job；提交成功后任务异步执行。
          </span>
        </div>
        <div v-if="createError" class="form-error">{{ createError }}</div>
      </div>
      <template #footer>
        <el-button :disabled="createSubmitting" @click="createVisible = false">取消</el-button>
        <el-button type="primary" :loading="createSubmitting" @click="submitCreate">创建任务</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.filter-select {
  width: 140px;
}

.date-filter {
  width: 180px;
}

.id-input {
  width: 110px;
}

.keyword-input {
  width: 170px;
}

.date-divider {
  color: var(--muted);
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

.result-note {
  padding: var(--space-3) var(--space-6);
  color: var(--text-2);
  font-size: var(--font-size-xs);
  line-height: 1.6;
  background: var(--panel-2);
  border-bottom: 1px solid var(--line-2);
  border-radius: var(--radius) var(--radius) 0 0;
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

.count-warn {
  color: var(--amber);
}

.count-limit {
  color: var(--accent);
}

.count-total {
  color: var(--text-2);
}

.error-text {
  color: var(--red);
  font-size: var(--font-size-xs);
  line-height: 1.5;
  word-break: break-word;
}

.skip-text {
  color: var(--amber);
  font-size: var(--font-size-xs);
}

.handle-info {
  display: flex;
  flex-direction: column;
  gap: 1px;
  font-size: var(--font-size-2xs);
  line-height: 1.5;
}

.handle-reason {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  word-break: break-word;
}

.row-actions {
  justify-content: flex-end;
  flex-wrap: nowrap;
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

.drawer-body {
  min-height: 160px;
}

.drawer-error {
  margin: 0 0 var(--space-4);
}

.section-title {
  margin: var(--space-5) 0 var(--space-3);
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.field {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.form-hint {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
}

.form-error {
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-sm);
  background: var(--red-soft);
  border-radius: var(--radius-md);
}

.key-row {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}
</style>
