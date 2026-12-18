<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Refresh, Search } from '@element-plus/icons-vue'
import { listPublishJobs, getPublishJob } from '@/api/publishJobs'
import { listPublishTasks, retryPublishTask } from '@/api/publishTasks'
import PublishJobDetailDrawer from '@/components/PublishJobDetailDrawer.vue'
import RetryPublishJobDialog from '@/components/RetryPublishJobDialog.vue'
import { useUserStore } from '@/stores'
import type {
  Job,
  JobStatus,
  PublishChannel,
  PublishContentType,
  PublishJobAction,
  PublishJobDetail,
  PublishPlatform,
  PublishTask,
  PublishTaskStatus,
} from '@/types'
import {
  JOB_STATUS_OPTIONS,
  JOB_STATUS_TAG,
  PUBLISH_CHANNEL_OPTIONS,
  PUBLISH_CONTENT_TYPE_OPTIONS,
  PUBLISH_JOB_ACTION_OPTIONS,
  PUBLISH_PLATFORM_OPTIONS,
  PUBLISH_TASK_STATUS_OPTIONS,
  PUSH_TASK_STATUS_TAG,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText } from '@/utils/errors'
import {
  resolveJobAction,
  resolveJobChannels,
  resolveJobContentType,
  resolveJobIds,
} from '@/utils/publishJob'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const canResourcePublish = computed(() => userStore.hasPermission('resource.publish'))
const canArticlePublish = computed(() => userStore.hasPermission('article.publish'))
const canCompliance = computed(() => userStore.hasPermission('compliance.view'))

type ActiveTab = 'content' | 'channel'
const activeTab = ref<ActiveTab>('content')

const contentTypeOptions = computed(() =>
  PUBLISH_CONTENT_TYPE_OPTIONS.filter((item) => {
    if (item.value === 'resource') return canResourcePublish.value
    return canArticlePublish.value
  }),
)

/* ===== 内容手动发布任务（content_publish） ===== */

const contentLoading = ref(false)
const contentJobs = ref<Job[]>([])
const contentTotal = ref(0)
const contentError = ref('')

const contentFilters = reactive({
  contentType: '' as PublishContentType | '',
  action: '' as PublishJobAction | '',
  status: '' as JobStatus | '',
  sort: 'job_id:desc',
  page: 1,
  pageSize: 20,
})

const contentSortOptions = [
  { value: 'job_id:desc', label: '任务 ID 倒序' },
  { value: 'job_id:asc', label: '任务 ID 正序' },
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'created_at:asc', label: '最早创建' },
  { value: 'updated_at:desc', label: '最近更新' },
  { value: 'updated_at:asc', label: '最早更新' },
]

function jobContentType(job: Job): PublishContentType | '' {
  return resolveJobContentType(job)
}

function contentTypeText(job: Job): string {
  const type = jobContentType(job)
  return type ? optionLabel(PUBLISH_CONTENT_TYPE_OPTIONS, type) : '—'
}

function actionText(job: Job): string {
  const action = resolveJobAction(job)
  return action ? optionLabel(PUBLISH_JOB_ACTION_OPTIONS, action) : '—'
}

function channelsText(job: Job): string {
  const channels = resolveJobChannels(job)
  if (!channels.length) return '—'
  return channels
    .map((channel) => PUBLISH_CHANNEL_OPTIONS.find((item) => item.value === channel)?.label ?? channel)
    .join('、')
}

function idsText(job: Job): string {
  const ids = resolveJobIds(job)
  if (!ids.length) return '—'
  const preview = ids.slice(0, 5).map((id) => `#${id}`).join('、')
  return ids.length > 5 ? `${preview} 等 ${ids.length} 个` : preview
}

function canOperateJob(job: Job): boolean {
  const type = jobContentType(job)
  if (type === 'resource') return canResourcePublish.value
  if (type === 'article' || type === 'weekly') return canArticlePublish.value
  return canResourcePublish.value || canArticlePublish.value
}

function jobCanRetry(job: Job): boolean {
  return job.failed_count > 0 && canOperateJob(job)
}

async function fetchContentJobs(): Promise<void> {
  contentLoading.value = true
  contentError.value = ''
  try {
    const data = await listPublishJobs({
      page: contentFilters.page,
      page_size: contentFilters.pageSize,
      sort: contentFilters.sort,
      content_type: contentFilters.contentType || undefined,
      action: contentFilters.action || undefined,
      status: contentFilters.status || undefined,
    })
    contentJobs.value = data.list
    contentTotal.value = data.total
  } catch (error) {
    contentJobs.value = []
    contentTotal.value = 0
    contentError.value = apiErrorText(error, '加载内容发布任务失败')
  } finally {
    contentLoading.value = false
  }
}

function applyContentFilters(): void {
  contentFilters.page = 1
  void fetchContentJobs()
}

function resetContentFilters(): void {
  contentFilters.contentType = ''
  contentFilters.action = ''
  contentFilters.status = ''
  contentFilters.sort = 'job_id:desc'
  contentFilters.page = 1
  void fetchContentJobs()
}

function handleContentPageChange(page: number): void {
  contentFilters.page = page
  void fetchContentJobs()
}

function handleContentSizeChange(size: number): void {
  contentFilters.pageSize = size
  contentFilters.page = 1
  void fetchContentJobs()
}

/* ===== 详情抽屉与重试失败项 ===== */

const drawerVisible = ref(false)
const drawerJobId = ref<number | null>(null)
const drawerRefreshKey = ref(0)

function openDetail(jobId: number): void {
  drawerJobId.value = jobId
  drawerVisible.value = true
}

function handleDrawerRetry(detail: PublishJobDetail): void {
  openRetryDialog(detail)
}

const retryVisible = ref(false)
const retryDetail = ref<PublishJobDetail | null>(null)
const retryingJobId = ref<number | null>(null)

function openRetryDialog(detail: PublishJobDetail): void {
  retryDetail.value = detail
  retryVisible.value = true
}

async function openRetryFromRow(job: Job): Promise<void> {
  if (retryingJobId.value !== null || !jobCanRetry(job)) return
  retryingJobId.value = job.job_id
  try {
    const detail = await getPublishJob(job.job_id)
    openRetryDialog(detail)
  } catch {
    // 错误提示由请求层统一处理
  } finally {
    retryingJobId.value = null
  }
}

function handleRetryCompleted(detail: PublishJobDetail): void {
  if (drawerVisible.value && drawerJobId.value === detail.job.job_id) {
    drawerRefreshKey.value += 1
  }
  void fetchContentJobs()
}

/* ===== 分端发布任务（publish_task，既有能力保留） ===== */

const channelLoading = ref(false)
const channelTasks = ref<PublishTask[]>([])
const channelTotal = ref(0)

const channelFilters = reactive({
  resourceId: '',
  channel: '' as PublishChannel | '',
  platform: '' as PublishPlatform | '',
  status: '' as PublishTaskStatus | '',
  sort: 'created_at:desc',
  page: 1,
  pageSize: 20,
})

const channelSortOptions = [
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'created_at:asc', label: '最早创建' },
  { value: 'updated_at:desc', label: '最近更新' },
  { value: 'updated_at:asc', label: '最早更新' },
  { value: 'task_id:desc', label: '任务 ID 倒序' },
  { value: 'task_id:asc', label: '任务 ID 正序' },
]

async function fetchChannelTasks(): Promise<void> {
  channelLoading.value = true
  try {
    const resourceIdText = channelFilters.resourceId.trim()
    const resourceId = /^\d+$/.test(resourceIdText) ? Number(resourceIdText) : undefined
    if (resourceIdText && resourceId === undefined) {
      ElMessage.warning('资源 ID 必须为数字')
      channelLoading.value = false
      return
    }
    const data = await listPublishTasks({
      page: channelFilters.page,
      page_size: channelFilters.pageSize,
      sort: channelFilters.sort,
      resource_id: resourceId,
      channel: channelFilters.channel || undefined,
      platform: channelFilters.platform || undefined,
      status: channelFilters.status || undefined,
    })
    channelTasks.value = data.list
    channelTotal.value = data.total
  } catch {
    channelTasks.value = []
    channelTotal.value = 0
  } finally {
    channelLoading.value = false
  }
}

function applyChannelFilters(): void {
  if (channelFilters.resourceId.trim() && !/^\d+$/.test(channelFilters.resourceId.trim())) {
    ElMessage.warning('资源 ID 必须为数字')
    return
  }
  channelFilters.page = 1
  void fetchChannelTasks()
}

function resetChannelFilters(): void {
  channelFilters.resourceId = ''
  channelFilters.channel = ''
  channelFilters.platform = ''
  channelFilters.status = ''
  channelFilters.sort = 'created_at:desc'
  channelFilters.page = 1
  void fetchChannelTasks()
}

function handleChannelPageChange(page: number): void {
  channelFilters.page = page
  void fetchChannelTasks()
}

function handleChannelSizeChange(size: number): void {
  channelFilters.pageSize = size
  channelFilters.page = 1
  void fetchChannelTasks()
}

const retryingTaskId = ref<number | null>(null)

async function handleChannelRetry(row: PublishTask): Promise<void> {
  if (retryingTaskId.value !== null) return
  try {
    await ElMessageBox.confirm(
      `仅重试任务 #${row.task_id}（资源 #${row.resource_id} · ${optionLabel(PUBLISH_CHANNEL_OPTIONS, row.channel)} / ${optionLabel(PUBLISH_PLATFORM_OPTIONS, row.platform)}），其他端任务不受影响。确认重试？`,
      '重试发布任务',
      {
        confirmButtonText: '确认重试',
        cancelButtonText: '取消',
        type: 'warning',
      },
    )
  } catch {
    return
  }
  retryingTaskId.value = row.task_id
  try {
    await retryPublishTask(row.task_id, { confirm: true })
    ElMessage.success('已重置为待重试（pending）')
    await fetchChannelTasks()
  } catch {
    // 错误（如非 failed 状态 409）提示由请求层统一处理
  } finally {
    retryingTaskId.value = null
  }
}

function switchTab(tab: ActiveTab): void {
  if (activeTab.value === tab) return
  if (tab === 'channel' && !canResourcePublish.value) return
  activeTab.value = tab
  if (tab === 'content') {
    void fetchContentJobs()
  } else {
    void fetchChannelTasks()
  }
}

function refreshActive(): void {
  if (activeTab.value === 'content') {
    void fetchContentJobs()
    if (drawerVisible.value) drawerRefreshKey.value += 1
  } else {
    void fetchChannelTasks()
  }
}

function goResource(resourceId: number): void {
  void router.push(`/resources/${resourceId}`)
}

function openDetailById(jobId: number): void {
  openDetail(jobId)
}

function consumeRouteQuery(): void {
  const tab = route.query.tab
  if (tab === 'channel' && canResourcePublish.value) {
    activeTab.value = 'channel'
  } else if (tab === 'content') {
    activeTab.value = 'content'
  }
  const jobRaw = route.query.job_id
  if (typeof jobRaw === 'string' && /^\d+$/.test(jobRaw)) {
    activeTab.value = 'content'
    openDetailById(Number(jobRaw))
  }
}

watch(
  () => route.query.job_id,
  (jobRaw) => {
    if (typeof jobRaw === 'string' && /^\d+$/.test(jobRaw)) {
      activeTab.value = 'content'
      openDetailById(Number(jobRaw))
    }
  },
)

onMounted(() => {
  consumeRouteQuery()
  if (activeTab.value === 'channel' && canResourcePublish.value) {
    void fetchChannelTasks()
  } else {
    activeTab.value = 'content'
    void fetchContentJobs()
  }
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>发布任务</h1>
        <p class="sub">
          内容手动发布任务（content_publish：素材/资讯/周报批量发布、下线、重新发布）与各端发布任务
        </p>
      </div>
      <div class="tab-nav">
        <button
          class="tab-link"
          :class="{ active: activeTab === 'content' }"
          type="button"
          @click="switchTab('content')"
        >
          内容发布任务
        </button>
        <button
          v-if="canResourcePublish"
          class="tab-link"
          :class="{ active: activeTab === 'channel' }"
          type="button"
          @click="switchTab('channel')"
        >
          分端发布任务
        </button>
      </div>
      <div class="page-actions">
        <el-button v-if="canCompliance" @click="router.push('/compliance/items')">小程序合规状态</el-button>
        <el-button @click="router.push('/resources')">前往资源列表</el-button>
        <el-button :icon="Refresh" @click="refreshActive">刷新</el-button>
      </div>
    </header>

    <div v-if="activeTab === 'content'" class="card">
      <div class="toolbar">
        <el-select
          v-model="contentFilters.contentType"
          class="filter-select"
          placeholder="内容类型"
          clearable
          @change="applyContentFilters"
        >
          <el-option
            v-for="item in contentTypeOptions"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="contentFilters.action"
          class="filter-select"
          placeholder="动作"
          clearable
          @change="applyContentFilters"
        >
          <el-option
            v-for="item in PUBLISH_JOB_ACTION_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="contentFilters.status"
          class="filter-select"
          placeholder="任务状态"
          clearable
          @change="applyContentFilters"
        >
          <el-option
            v-for="item in JOB_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="contentFilters.sort" class="sort-select" @change="applyContentFilters">
          <el-option v-for="item in contentSortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" :icon="Search" @click="applyContentFilters">查询</el-button>
        <el-button @click="resetContentFilters">重置</el-button>
      </div>

      <div v-if="contentError" class="error-banner">
        <span>{{ contentError }}</span>
        <el-button size="small" @click="fetchContentJobs">重试</el-button>
      </div>

      <el-table
        v-loading="contentLoading"
        :data="contentJobs"
        row-key="job_id"
        empty-text="暂无内容发布任务：在资源/资讯/周报列表勾选内容并发布或下线后将在此显示"
      >
        <el-table-column label="任务 ID" width="90">
          <template #default="{ row }">
            <span class="mono">#{{ row.job_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="内容类型" width="90">
          <template #default="{ row }">{{ contentTypeText(row) }}</template>
        </el-table-column>
        <el-table-column label="动作" width="80">
          <template #default="{ row }">{{ actionText(row) }}</template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag :type="JOB_STATUS_TAG[row.status as JobStatus]" size="small" effect="light">
              {{ optionLabel(JOB_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="成功 / 失败 / 总数" width="150">
          <template #default="{ row }">
            <span class="mono">
              {{ row.success_count }} / {{ row.failed_count }} / {{ row.total_count }}
            </span>
          </template>
        </el-table-column>
        <el-table-column label="目标" min-width="150">
          <template #default="{ row }">
            <span class="muted">{{ idsText(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="渠道" width="130">
          <template #default="{ row }">
            <span class="muted">{{ channelsText(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="创建人" width="110">
          <template #default="{ row }">
            <span>{{ row.created_by_name || `#${row.created_by}` }}</span>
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
        <el-table-column label="操作" width="180" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="openDetail(row.job_id)">
                查看详情
              </el-button>
              <el-button
                v-if="jobCanRetry(row)"
                link
                type="warning"
                size="small"
                :loading="retryingJobId === row.job_id"
                @click="openRetryFromRow(row)"
              >
                重试失败项
              </el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager">
        <span>共 {{ contentTotal }} 条</span>
        <el-pagination
          :current-page="contentFilters.page"
          :page-size="contentFilters.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="contentTotal"
          layout="sizes, prev, pager, next"
          background
          @current-change="handleContentPageChange"
          @size-change="handleContentSizeChange"
        />
      </div>
    </div>

    <div v-else class="card">
      <div class="toolbar">
        <el-input
          v-model="channelFilters.resourceId"
          class="id-input"
          placeholder="资源 ID"
          clearable
          @keyup.enter="applyChannelFilters"
          @clear="applyChannelFilters"
        />
        <el-select v-model="channelFilters.channel" class="filter-select" placeholder="通道" clearable @change="applyChannelFilters">
          <el-option
            v-for="item in PUBLISH_CHANNEL_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="channelFilters.platform" class="filter-select" placeholder="平台" clearable @change="applyChannelFilters">
          <el-option
            v-for="item in PUBLISH_PLATFORM_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="channelFilters.status" class="filter-select" placeholder="状态" clearable @change="applyChannelFilters">
          <el-option
            v-for="item in PUBLISH_TASK_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="channelFilters.sort" class="sort-select" @change="applyChannelFilters">
          <el-option v-for="item in channelSortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" :icon="Search" @click="applyChannelFilters">查询</el-button>
        <el-button @click="resetChannelFilters">重置</el-button>
      </div>

      <el-table v-loading="channelLoading" :data="channelTasks" row-key="task_id" empty-text="暂无分端发布任务">
        <el-table-column label="任务 ID" width="90">
          <template #default="{ row }">
            <span class="mono">{{ row.task_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="资源" width="110">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="goResource(row.resource_id)">
              #{{ row.resource_id }}
            </el-button>
          </template>
        </el-table-column>
        <el-table-column label="通道" width="110">
          <template #default="{ row }">{{ optionLabel(PUBLISH_CHANNEL_OPTIONS, row.channel) }}</template>
        </el-table-column>
        <el-table-column label="平台" width="120">
          <template #default="{ row }">{{ optionLabel(PUBLISH_PLATFORM_OPTIONS, row.platform) }}</template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="PUSH_TASK_STATUS_TAG[row.status as PublishTaskStatus]" size="small" effect="light">
              {{ optionLabel(PUBLISH_TASK_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="重试次数" width="90">
          <template #default="{ row }">
            <span class="mono">{{ row.retry_count }}</span>
          </template>
        </el-table-column>
        <el-table-column label="失败原因" min-width="220">
          <template #default="{ row }">
            <span v-if="row.error_message" class="error-text">{{ row.error_message }}</span>
            <span v-else class="muted">—</span>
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
            <el-button
              v-if="canResourcePublish && row.status === 'failed'"
              link
              type="primary"
              size="small"
              :loading="retryingTaskId === row.task_id"
              @click="handleChannelRetry(row)"
            >
              重试
            </el-button>
            <el-button link type="primary" size="small" @click="goResource(row.resource_id)">查看资源</el-button>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager">
        <span>共 {{ channelTotal }} 条</span>
        <el-pagination
          :current-page="channelFilters.page"
          :page-size="channelFilters.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="channelTotal"
          layout="sizes, prev, pager, next"
          background
          @current-change="handleChannelPageChange"
          @size-change="handleChannelSizeChange"
        />
      </div>
    </div>

    <PublishJobDetailDrawer
      v-model="drawerVisible"
      :job-id="drawerJobId"
      :refresh-key="drawerRefreshKey"
      @retry="handleDrawerRetry"
    />

    <RetryPublishJobDialog
      v-model="retryVisible"
      :detail="retryDetail"
      @completed="handleRetryCompleted"
    />
  </section>
</template>

<style scoped>
.id-input {
  width: 120px;
}

.filter-select {
  width: 128px;
}

.sort-select {
  width: 150px;
}

.error-text {
  color: var(--red);
  font-size: var(--font-size-xs);
}

.error-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  margin: var(--space-4) var(--space-6) 0;
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-xs);
  background: var(--red-soft);
  border: 1px solid var(--red);
  border-radius: var(--radius-sm);
}
</style>
