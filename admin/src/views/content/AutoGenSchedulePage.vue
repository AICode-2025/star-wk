<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  Calendar,
  Check,
  Close,
  Delete,
  Edit,
  Picture,
  VideoPlay,
  Plus,
  Refresh,
  VideoCamera,
  Document,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  deleteSchedule,
  listSchedules,
  runScheduleNow,
  toggleSchedule,
  type GenerationSchedule,
  type ScheduleContentType,
} from '@/api/content-flow'
import { getPlatformName } from './contentUtils'

const router = useRouter()
const schedules = ref<GenerationSchedule[]>([])
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const actionId = ref('')
const refreshTimers: ReturnType<typeof setTimeout>[] = []

const DOW_NAMES = ['周一', '周二', '周三', '周四', '周五', '周六', '周日']

const typeMeta: Record<ScheduleContentType, { label: string; tone: string; icon: typeof Document }> = {
  article: { label: '文章', tone: 'tone-sky', icon: Document },
  image: { label: '图片', tone: 'tone-emerald', icon: Picture },
  video: { label: '视频', tone: 'tone-rose', icon: VideoCamera },
}

function metaOf(type: string): { label: string; tone: string; icon: typeof Document } {
  return typeMeta[type as ScheduleContentType] ?? { label: type, tone: 'tone-primary', icon: Document }
}

function formatFreq(schedule: GenerationSchedule): string {
  const time = `${String(schedule.cron_hour).padStart(2, '0')}:${String(schedule.cron_minute).padStart(2, '0')}`
  if (!schedule.cron_days_of_week) return `每天 ${time}`
  const days = schedule.cron_days_of_week
    .split(',')
    .map((d) => DOW_NAMES[Number(d)])
    .filter(Boolean)
    .join('、')
  return `每周${days} ${time}`
}

function distributeText(schedule: GenerationSchedule): string {
  const platforms = schedule.distribute_config?.platforms
  if (platforms && platforms.length > 1) return `自动分发 · ${platforms.length} 个平台`
  const code = platforms?.[0] ?? schedule.distribute_platform_code
  const accounts = code
    ? (schedule.distribute_config?.accounts?.[code]?.length ?? schedule.distribute_account_ids?.length ?? 0)
    : 0
  return `自动分发 · ${code ? getPlatformName(code) : ''} · ${accounts} 账号`
}

function hasDistribute(s: GenerationSchedule): boolean {
  return Boolean(s.auto_distribute_enabled && (s.distribute_config?.platforms?.length || s.distribute_platform_code))
}

async function load(silent = false): Promise<void> {
  if (!silent) {
    loading.value = true
    error.value = ''
  }
  try {
    const data = await listSchedules({ page: 1, page_size: 100 })
    schedules.value = data.items
    loaded.value = true
  } catch (err) {
    if (!silent) error.value = contentFlowErrorText(err, '加载调度规则失败')
  } finally {
    if (!silent) loading.value = false
  }
}

function openCreate(): void {
  void router.push('/content-creation/generation/auto-schedule/new')
}

function openEdit(schedule: GenerationSchedule): void {
  void router.push(`/content-creation/generation/auto-schedule/edit/${schedule.id}`)
}

async function handleToggle(schedule: GenerationSchedule): Promise<void> {
  if (actionId.value) return
  actionId.value = schedule.id
  try {
    const updated = await toggleSchedule(schedule.id)
    schedules.value = schedules.value.map((item) => (item.id === schedule.id ? updated : item))
    ElMessage.success(updated.is_active ? '已启用' : '已暂停')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '操作失败'))
  } finally {
    actionId.value = ''
  }
}

async function handleRunNow(schedule: GenerationSchedule): Promise<void> {
  if (actionId.value) return
  actionId.value = schedule.id
  try {
    await runScheduleNow(schedule.id)
    ElMessage.success('已触发，内容稍后写入内容库')
    for (const ms of [1500, 5000, 12000]) {
      const timer = setTimeout(() => void load(true), ms)
      refreshTimers.push(timer)
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '触发失败'))
  } finally {
    actionId.value = ''
  }
}

async function handleDelete(schedule: GenerationSchedule): Promise<void> {
  try {
    await ElMessageBox.confirm(
      `删除规则「${schedule.name}」后，该规则将停止自动生成，已生成的内容不受影响。`,
      '确认删除',
      { type: 'warning', confirmButtonText: '确认删除', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  actionId.value = schedule.id
  try {
    await deleteSchedule(schedule.id)
    schedules.value = schedules.value.filter((item) => item.id !== schedule.id)
    ElMessage.success('已删除')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败'))
  } finally {
    actionId.value = ''
  }
}

onMounted(() => {
  void load()
})

onBeforeUnmount(() => {
  refreshTimers.forEach((timer) => clearTimeout(timer))
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>自动任务</h1>
        <p class="sub">设置调度规则，365 天自动生成内容到内容库</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="load()">刷新</el-button>
        <el-button type="primary" :icon="Plus" @click="openCreate">新建规则</el-button>
      </div>
    </header>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load()">重试</el-button>
      </template>
    </el-alert>

    <div v-if="loading && !loaded" class="schedule-grid">
      <div v-for="i in 4" :key="i" class="card skeleton-card">
        <el-skeleton :rows="5" animated />
      </div>
    </div>

    <div v-else-if="!error && schedules.length === 0" class="card">
      <div class="content-state">
        <el-icon class="empty-icon"><Calendar /></el-icon>
        <p class="empty-title">还没有自动生成规则</p>
        <p class="content-muted">创建规则后，系统将在指定时间自动为你生成内容</p>
        <el-button type="primary" :icon="Plus" @click="openCreate">创建第一条规则</el-button>
      </div>
    </div>

    <div v-else class="schedule-grid">
      <article
        v-for="schedule in schedules"
        :key="schedule.id"
        class="content-card schedule-card"
        :class="{ 'is-inactive': !schedule.is_active }"
      >
        <div class="card-top">
          <div class="card-title-wrap">
            <span class="type-icon" :class="metaOf(schedule.type).tone">
              <el-icon><component :is="metaOf(schedule.type).icon" /></el-icon>
            </span>
            <div class="title-main">
              <div class="title-badges">
                <span class="content-badge" :class="metaOf(schedule.type).tone">{{ metaOf(schedule.type).label }}</span>
                <span v-if="!schedule.is_active" class="content-badge tone-muted">已暂停</span>
              </div>
              <h3 class="schedule-name" :title="schedule.name">{{ schedule.name }}</h3>
            </div>
          </div>
          <el-switch
            :model-value="schedule.is_active"
            :loading="actionId === schedule.id"
            :disabled="actionId === schedule.id"
            @change="handleToggle(schedule)"
          />
        </div>

        <div class="stat-grid">
          <div class="stat-line">
            <el-icon><Calendar /></el-icon>
            <span>{{ formatFreq(schedule) }}</span>
          </div>
          <div class="stat-line">
            <el-icon><VideoPlay /></el-icon>
            <span>已执行 {{ schedule.run_count }} 次</span>
          </div>
          <div v-if="schedule.next_run_at && schedule.is_active" class="stat-line is-wide">
            <el-icon><Calendar /></el-icon>
            <span>下次：{{ schedule.next_run_at }}</span>
          </div>
          <div v-if="schedule.last_run_at" class="stat-line is-wide">
            <el-icon v-if="schedule.last_status === 'failed'" class="is-failed"><Close /></el-icon>
            <el-icon v-else-if="schedule.last_status === 'running'" class="is-running"><Refresh /></el-icon>
            <el-icon v-else class="is-ok"><Check /></el-icon>
            <span>
              上次：{{ schedule.last_run_at }}
              <span v-if="schedule.last_status === 'failed'" class="is-failed"> · 失败</span>
              <span v-if="schedule.last_status === 'running'" class="is-running"> · 执行中</span>
            </span>
          </div>
        </div>

        <div v-if="hasDistribute(schedule)" class="dist-badge">
          <span>{{ distributeText(schedule) }}</span>
        </div>

        <p class="prompt-preview">{{ (schedule.gen_config?.prompt as string | undefined) ?? '' }}</p>

        <div class="card-actions">
          <el-button size="small" :icon="VideoPlay" :loading="actionId === schedule.id" @click="handleRunNow(schedule)">
            立即执行
          </el-button>
          <el-button size="small" :icon="Edit" @click="openEdit(schedule)">编辑</el-button>
          <el-button
            size="small"
            type="danger"
            plain
            :icon="Delete"
            class="delete-btn"
            :loading="actionId === schedule.id"
            @click="handleDelete(schedule)"
          >
            删除
          </el-button>
        </div>
      </article>
    </div>
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.schedule-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-4);
}

.skeleton-card {
  padding: var(--space-4);
}

.empty-icon {
  color: var(--primary);
  font-size: 44px;
  opacity: 0.55;
}

.empty-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.schedule-card {
  gap: var(--space-3);
  padding: var(--space-5);
}

.schedule-card.is-inactive {
  opacity: 0.65;
}

.card-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-3);
}

.card-title-wrap {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
  min-width: 0;
}

.type-icon {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 36px;
  height: 36px;
  font-size: 16px;
  border-radius: var(--radius-md);
}

.type-icon.tone-sky {
  color: var(--primary-deep);
  background: var(--blue-soft);
}

.type-icon.tone-emerald {
  color: var(--green-deep);
  background: var(--green-soft);
}

.type-icon.tone-rose {
  color: var(--red);
  background: var(--red-soft);
}

.title-main {
  min-width: 0;
}

.title-badges {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-1);
  margin-bottom: 3px;
}

.schedule-name {
  margin: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.stat-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-2);
}

.stat-line {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  min-width: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.stat-line.is-wide {
  grid-column: 1 / -1;
}

.stat-line span {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.stat-line .el-icon {
  flex-shrink: 0;
  opacity: 0.7;
}

.stat-line .is-failed {
  color: var(--red);
  opacity: 1;
}

.stat-line .is-running {
  color: var(--primary);
  opacity: 1;
}

.stat-line .is-ok {
  color: var(--green);
  opacity: 1;
}

.dist-badge {
  display: inline-flex;
  align-self: flex-start;
  padding: 2px 8px;
  color: var(--primary-deep);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-radius: var(--radius-sm);
}

.prompt-preview {
  flex: 1;
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.6;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.card-actions {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  padding-top: var(--space-3);
  border-top: 1px solid var(--line-2);
}

.delete-btn {
  margin-left: auto;
}

@media (max-width: 1200px) {
  .schedule-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 900px) {
  .schedule-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 600px) {
  .schedule-grid {
    grid-template-columns: 1fr;
  }
}
</style>
