<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  CircleCheck,
  CircleClose,
  Clock,
  Delete,
  Document,
  Refresh,
  RefreshRight,
  Warning,
} from '@element-plus/icons-vue'
import {
  cancelTlfTask,
  contentFlowErrorText,
  deleteTlfTask,
  listTlfTasks,
  type TlfAccountSnapshot,
  type TlfResultItem,
  type TlfTask,
  type TlfTaskStatus,
} from '@/api/content-flow'
import {
  getPlatformName,
  getPublishFailureHint,
  platformToneClass,
  tlfTaskStatusLabel,
  tlfTaskStatusTone,
} from './contentUtils'

const POLL_INTERVAL = 10_000

const route = useRoute()
const router = useRouter()
const highlightId = computed(() => (typeof route.query.highlight === 'string' ? route.query.highlight : ''))

const tasks = ref<TlfTask[]>([])
const loading = ref(false)
const error = ref('')
const expandedId = ref<string | null>(null)
const cancelLoading = ref(false)
const deleteLoading = ref(false)
let pollTimer: ReturnType<typeof setInterval> | null = null

const stats = computed(() => {
  const counts = { total: tasks.value.length, success: 0, failed: 0, ongoing: 0 }
  for (const t of tasks.value) {
    if (t.status === 'success') counts.success += 1
    else if (t.status === 'failed') counts.failed += 1
    else if (t.status === 'pending' || t.status === 'publishing') counts.ongoing += 1
  }
  return counts
})

function failedLocalAccountIds(task: TlfTask): string[] {
  const snap = task.account_snapshot ?? []
  const tlfToLocal = new Map(
    snap.filter((s) => s.tlfAccountId).map((s) => [s.tlfAccountId as string, s.id]),
  )
  const failed = (task.result_summary ?? []).filter((r) => r.status === 'failed')
  if (failed.length > 0) {
    const ids = new Set<string>()
    for (const r of failed) {
      const localId = r.accountId || (r.tlfAccountId ? tlfToLocal.get(r.tlfAccountId) : undefined)
      if (localId) ids.add(localId)
    }
    if (ids.size > 0) return [...ids]
  }
  if (task.status === 'failed') return task.target_account_ids ?? []
  return []
}

async function fetchTasks(showLoading = false): Promise<void> {
  if (showLoading) loading.value = true
  error.value = ''
  try {
    const data = await listTlfTasks({ page: 1, page_size: 50 })
    tasks.value = data.items ?? []
  } catch (err) {
    if (showLoading) error.value = contentFlowErrorText(err, '加载任务失败')
    else ElMessage.error(contentFlowErrorText(err, '加载任务失败'))
  } finally {
    if (showLoading) loading.value = false
  }
}

function hasOngoing(): boolean {
  return tasks.value.some((t) => t.status === 'pending' || t.status === 'publishing')
}

function handleRetry(task: TlfTask): void {
  const accountIds = failedLocalAccountIds(task)
  if (accountIds.length === 0) {
    ElMessage.error('未找到可重试的失败账号')
    return
  }
  void router.push({
    path: '/content-creation/tlf/publish',
    state: {
      retry: {
        contentId: task.content_id,
        platform: task.platform_code,
        accountIds,
        kind:
          typeof task.content_snapshot?.publish_kind === 'string'
            ? task.content_snapshot.publish_kind
            : undefined,
      },
    },
  })
}

async function handleCancel(task: TlfTask): Promise<void> {
  try {
    await ElMessageBox.confirm('确定要取消该发布任务吗？已上传的内容将停止发布。', '取消任务', {
      type: 'warning',
      confirmButtonText: '取消任务',
      cancelButtonText: '暂不取消',
    })
  } catch {
    return
  }
  cancelLoading.value = true
  try {
    await cancelTlfTask(task.id)
    ElMessage.success('任务已取消')
    await fetchTasks()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '取消失败'))
  } finally {
    cancelLoading.value = false
  }
}

async function handleDelete(task: TlfTask): Promise<void> {
  try {
    await ElMessageBox.confirm(
      '确定删除该任务记录吗？仅清理本地记录，已在平台发布的内容不会被撤回。',
      '删除任务',
      { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  deleteLoading.value = true
  try {
    await deleteTlfTask(task.id)
    tasks.value = tasks.value.filter((t) => t.id !== task.id)
    ElMessage.success('任务已删除')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败'))
  } finally {
    deleteLoading.value = false
  }
}

function openDetail(id: string): void {
  void router.push(`/content-creation/tlf/tasks/${id}`)
}

function failItemsOf(task: TlfTask): TlfResultItem[] {
  return (task.result_summary ?? []).filter((r) => r.status === 'failed')
}

function accountLink(task: TlfTask, fail: TlfResultItem): { url: string; isProfile: boolean } | null {
  const snap = (task.account_snapshot ?? []) as TlfAccountSnapshot[]
  const acc = snap.find(
    (s) =>
      (fail.tlfAccountId && s.tlfAccountId === fail.tlfAccountId) ||
      (fail.accountId && s.id === fail.accountId),
  )
  if (!acc?.platformHomeUrl) return null
  return { url: acc.platformHomeUrl, isProfile: !!acc.platformHomeUrlIsProfile }
}

function failAccountLabel(fail: TlfResultItem): string {
  return fail.tlfAccountId ?? fail.accountId ?? '账号'
}

function formatDate(value: string | number | null | undefined): string {
  if (value === null || value === undefined || value === '') return '-'
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? String(value) : d.toLocaleString()
}

function statusIcon(status: TlfTaskStatus): typeof Clock {
  if (status === 'publishing') return RefreshRight
  if (status === 'success') return CircleCheck
  if (status === 'failed') return CircleClose
  if (status === 'partial') return Warning
  return Clock
}

onMounted(() => {
  void fetchTasks(true)
  pollTimer = setInterval(() => {
    if (hasOngoing()) void fetchTasks()
  }, POLL_INTERVAL)
})

onBeforeUnmount(() => {
  if (pollTimer) clearInterval(pollTimer)
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>国内分发任务监控</h1>
        <p class="sub">跟踪每次发布任务的最终结果与每账号子状态</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="fetchTasks(true)">刷新</el-button>
      </div>
    </header>

    <div class="stat-row">
      <div class="stat-card">
        <span class="stat-label">总任务</span>
        <span class="stat-value">{{ stats.total }}</span>
      </div>
      <div class="stat-card">
        <span class="stat-label">成功</span>
        <span class="stat-value is-emerald">{{ stats.success }}</span>
      </div>
      <div class="stat-card">
        <span class="stat-label">失败</span>
        <span class="stat-value is-rose">{{ stats.failed }}</span>
      </div>
      <div class="stat-card">
        <span class="stat-label">进行中</span>
        <span class="stat-value is-amber">{{ stats.ongoing }}</span>
      </div>
    </div>

    <div class="card task-card">
      <div v-if="loading && tasks.length === 0" class="content-state">
        <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
        <span>加载中…</span>
      </div>

      <div v-else-if="error" class="content-state is-error">
        <el-icon class="content-state-icon"><Warning /></el-icon>
        <span>{{ error }}</span>
        <el-button :icon="Refresh" @click="fetchTasks(true)">重试</el-button>
      </div>

      <div v-else-if="tasks.length === 0" class="content-state">
        <el-icon class="content-state-icon"><Document /></el-icon>
        <p class="empty-title">还没有发布任务</p>
        <p class="content-muted">先去「发布内容」提交一次试试。</p>
        <el-button type="primary" @click="router.push('/content-creation/tlf/publish')">去发布</el-button>
      </div>

      <div v-else class="task-list">
        <div class="task-head">
          <span>内容</span>
          <span>平台</span>
          <span>账号</span>
          <span>状态</span>
          <span>结果</span>
          <span>操作</span>
        </div>

        <div
          v-for="task in tasks"
          :key="task.id"
          class="task-item"
          :class="{ 'is-highlight': highlightId && task.id === highlightId }"
        >
          <div class="task-row">
            <div class="task-content">
              <button type="button" class="task-title" title="查看详情" @click="openDetail(task.id)">
                {{ (task.content_snapshot?.title as string) || '（未命名）' }}
              </button>
              <div class="task-sub">
                <span class="content-muted">{{ formatDate(task.created_at) }}</span>
                <span
                  v-if="task.pre_pub_time != null"
                  class="content-badge"
                  :class="task.pre_pub_time > Date.now() ? 'tone-sky' : 'tone-muted'"
                  :title="task.pre_pub_time > Date.now() ? '定时发布 · 计划时间' : '计划发布时间已过'"
                >
                  <el-icon><Clock /></el-icon>
                  定时 {{ formatDate(task.pre_pub_time) }}
                </span>
              </div>
            </div>

            <div class="task-cell">
              <span class="content-badge" :class="platformToneClass(task.platform_code)">
                {{ getPlatformName(task.platform_code) }}
              </span>
            </div>

            <div class="task-cell content-mono">{{ task.success_count }}/{{ task.total_count }}</div>

            <div class="task-cell">
              <span class="content-badge" :class="tlfTaskStatusTone(task.status)">
                <el-icon :class="{ 'is-loading': task.status === 'publishing' }">
                  <component :is="statusIcon(task.status)" />
                </el-icon>
                {{ tlfTaskStatusLabel(task.status) }}
              </span>
            </div>

            <div class="task-cell task-result">
              <span class="content-muted">成功</span>
              <strong class="is-emerald">{{ task.success_count }}</strong>
              <span class="sep">/</span>
              <span class="content-muted">失败</span>
              <strong class="is-rose">{{ task.failed_count }}</strong>
              <span class="sep">/</span>
              <span class="content-muted">总分发</span>
              <strong>{{ task.total_count }}</strong>
            </div>

            <div class="task-actions">
              <el-button size="small" :icon="Document" title="查看详情" @click="openDetail(task.id)" />
              <el-button
                v-if="failItemsOf(task).length > 0"
                size="small"
                :icon="Warning"
                @click="expandedId = expandedId === task.id ? null : task.id"
              >
                失败
              </el-button>
              <el-button
                v-if="task.status === 'failed' || task.status === 'partial'"
                size="small"
                :icon="RefreshRight"
                title="带内容/平台/失败账号跳转发布页，复核后重新发布"
                @click="handleRetry(task)"
              >
                重试
              </el-button>
              <el-button
                v-if="task.status === 'pending' || task.status === 'publishing'"
                size="small"
                :loading="cancelLoading"
                @click="handleCancel(task)"
              >
                取消
              </el-button>
              <el-button size="small" type="danger" plain :icon="Delete" :loading="deleteLoading" @click="handleDelete(task)">
                删除
              </el-button>
            </div>
          </div>

          <div v-if="expandedId === task.id && failItemsOf(task).length > 0" class="fail-panel">
            <p class="fail-title">失败详情</p>
            <div v-for="(f, idx) in failItemsOf(task)" :key="idx" class="fail-row">
              <div class="fail-main">
                <span class="content-badge tone-rose">{{ failAccountLabel(f) }}</span>
                <span class="fail-msg">{{ f.errorMessage ?? '未知错误' }}</span>
                <el-link
                  v-if="accountLink(task, f)"
                  :href="accountLink(task, f)?.url"
                  target="_blank"
                  rel="noopener noreferrer"
                  type="primary"
                >
                  前往平台
                </el-link>
              </div>
              <p v-if="getPublishFailureHint(task.platform_code, f.errorMessage)" class="fail-hint">
                建议：{{ getPublishFailureHint(task.platform_code, f.errorMessage) }}
              </p>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.task-card {
  padding: 0;
  overflow: hidden;
}

.task-list {
  display: flex;
  flex-direction: column;
}

.task-head,
.task-row {
  display: grid;
  grid-template-columns: 36% 7rem 5rem 8rem minmax(0, 1fr) max-content;
  gap: var(--space-4);
  align-items: center;
  padding: var(--space-3) var(--space-4);
}

.task-head {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  background: var(--panel-2);
  border-bottom: 1px solid var(--line-2);
}

.task-item {
  border-bottom: 1px solid var(--line-2);
}

.task-item.is-highlight {
  background: var(--primary-soft);
}

.task-row:hover {
  background: var(--panel-2);
}

.task-content {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
}

.task-title {
  padding: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  text-align: left;
  background: transparent;
  border: 0;
  cursor: pointer;
  overflow: hidden;
  text-overflow: ellipsis;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}

.task-title:hover {
  color: var(--primary);
}

.task-sub {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-2);
}

.task-cell {
  min-width: 0;
  font-size: var(--font-size-xs);
}

.task-result {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
}

.sep {
  color: var(--muted);
}

.task-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--space-1);
}

.task-actions :deep(.el-button + .el-button) {
  margin-left: 0;
}

.empty-title {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.fail-panel {
  padding: var(--space-3) var(--space-6);
  background: var(--red-soft);
  border-top: 1px solid var(--line-2);
}

.fail-title {
  margin: 0 0 var(--space-2);
  color: var(--red);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.fail-row {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  padding: var(--space-1) 0;
}

.fail-main {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: var(--space-2);
  font-size: var(--font-size-xs);
}

.fail-msg {
  flex: 1;
  color: var(--red);
  word-break: break-all;
}

.fail-hint {
  margin: 0;
  color: var(--amber-deep);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
}

.is-emerald {
  color: var(--green-deep);
}

.is-rose {
  color: var(--red);
}

.is-amber {
  color: var(--amber-deep);
}

@media (max-width: 1100px) {
  .task-head {
    display: none;
  }

  .task-row {
    grid-template-columns: 1fr;
    gap: var(--space-2);
  }

  .task-actions {
    justify-content: flex-start;
  }
}
</style>
