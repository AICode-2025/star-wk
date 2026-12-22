<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  ArrowLeft,
  CircleCheck,
  CircleClose,
  Document,
  Picture,
  Refresh,
  VideoPlay,
  Warning,
} from '@element-plus/icons-vue'
import {
  cancelTlfTask,
  contentFlowErrorText,
  getGeneration,
  getTlfTask,
  type GeneratedContent,
  type TlfAccountSnapshot,
  type TlfResultItem,
  type TlfTask,
  type TlfTaskStatus,
} from '@/api/content-flow'
import {
  getPlatformName,
  getPublishFailureHint,
  isDouyinPublishRiskError,
  platformToneClass,
  tlfTaskStatusLabel,
  tlfTaskStatusTone,
} from './contentUtils'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'
import ContentMarkdown from './components/ContentMarkdown.vue'
import TlfRiskDialog, { type RiskAccountRef } from './components/TlfRiskDialog.vue'

const STAGE_LABEL: Record<string, string> = {
  upload: '上传',
  push: '推送',
  transcoding: '转码',
  review: '审核',
  scheduled: '定时',
  success: '已发布',
  notfound: '未找到作品',
  doing: '进行中',
  fail: '失败',
}

const route = useRoute()
const router = useRouter()
const taskId = computed(() => String(route.params.id ?? ''))

const task = ref<TlfTask | null>(null)
const content = ref<GeneratedContent | null>(null)
const loading = ref(true)
const loadError = ref('')
const notFound = ref(false)
const actionLoading = ref(false)
const riskAccount = ref<RiskAccountRef | null>(null)
const showArticlePreview = ref(false)
const showMediaPreview = ref(false)
let pollTimer: ReturnType<typeof setInterval> | null = null

const accountRows = computed(() => {
  if (!task.value) return []
  const snapshot = (task.value.account_snapshot ?? []) as TlfAccountSnapshot[]
  const results = (task.value.result_summary ?? []) as TlfResultItem[]
  return snapshot.map((s) => {
    const r = results.find(
      (x) => x.subTaskId === s.subTaskId || x.accountId === s.id || x.tlfAccountId === s.tlfAccountId,
    )
    return { snapshot: s, result: r }
  })
})

const snapshot = computed(() => task.value?.content_snapshot ?? null)
const contentType = computed(() => {
  const t = snapshot.value?.type
  if (typeof t === 'string') return t
  return content.value?.type ?? ''
})
const isArticle = computed(() => contentType.value === 'article')
const isImage = computed(() => contentType.value === 'image')
const isVideo = computed(() => contentType.value === 'video')
const filePath = computed(() => {
  if (content.value?.file_path) return content.value.file_path
  const p = snapshot.value?.file_path
  return typeof p === 'string' ? p : ''
})
const thumbPath = computed(() => {
  if (content.value?.thumbnail_path) return content.value.thumbnail_path
  const p = snapshot.value?.thumbnail_path
  return typeof p === 'string' ? p : ''
})
const articleText = computed(() => {
  if (content.value?.content) return content.value.content
  const s = snapshot.value?.summary
  return typeof s === 'string' ? s : ''
})
const taskTitle = computed(() => {
  const t = snapshot.value?.title
  if (typeof t === 'string' && t) return t
  return content.value?.title || '无标题'
})
const canCancel = computed(
  () => task.value?.status === 'pending' || task.value?.status === 'publishing',
)
const previewItems = computed<MediaPreviewItem[]>(() => {
  if (!filePath.value) return []
  return [
    {
      url: filePath.value,
      type: isVideo.value ? 'video' : 'image',
      label: taskTitle.value,
      coverUrl: thumbPath.value || undefined,
    },
  ]
})

function statusTone(status: TlfTaskStatus): string {
  return tlfTaskStatusTone(status)
}

function formatDate(value: string | number | null | undefined): string {
  if (value === null || value === undefined || value === '') return '-'
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? String(value) : d.toLocaleString()
}

function contentTypeLabel(t: string): string {
  if (t === 'article') return '文章'
  if (t === 'image') return '图片'
  if (t === 'video') return '视频'
  return '—'
}

function stageLabel(stage: string | undefined): string {
  if (!stage) return '—'
  return STAGE_LABEL[stage] ?? stage
}

async function loadTask(showError = false): Promise<void> {
  if (!taskId.value) return
  loadError.value = ''
  notFound.value = false
  try {
    const t = await getTlfTask(taskId.value)
    task.value = t
    if (t.content_id) {
      try {
        content.value = await getGeneration(t.content_id)
      } catch {
        /* 内容已删除，使用 snapshot */
      }
    }
  } catch (err) {
    if (showError || !task.value) {
      loadError.value = contentFlowErrorText(err, '加载任务失败')
    }
  }
}

async function handleCancel(): Promise<void> {
  if (!task.value || actionLoading.value) return
  try {
    await ElMessageBox.confirm(
      '将仅在本地标记 cancelled；已提交至云端的发布可能继续执行（暂不支持远端取消）。',
      '取消此任务？',
      { type: 'warning', confirmButtonText: '确认取消', cancelButtonText: '关闭' },
    )
  } catch {
    return
  }
  actionLoading.value = true
  try {
    await cancelTlfTask(task.value.id)
    ElMessage.success('任务已取消')
    task.value = { ...task.value, status: 'cancelled' }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '取消失败'))
  } finally {
    actionLoading.value = false
  }
}

function finalStatusOf(result: TlfResultItem | undefined): string {
  if (result?.status) return result.status
  if (task.value?.status === 'publishing') return 'publishing'
  return '—'
}

function accountJump(
  s: TlfAccountSnapshot,
  r: TlfResultItem | undefined,
): { href: string; label: string } | null {
  const openUrl = r?.openUrl || r?.audit?.openUrl
  if (openUrl) return { href: openUrl, label: '查看作品' }
  const status = finalStatusOf(r)
  if (status === 'success' || status === 'failed' || status === 'fail') {
    if (s.platformHomeUrl) {
      return {
        href: s.platformHomeUrl,
        label: s.platformHomeUrlIsProfile ? '查看主页' : '前往平台',
      }
    }
  }
  return null
}

function errorTextOf(r: TlfResultItem | undefined): string {
  return r?.errorMessage || r?.audit?.errorMessage || ''
}

function openRisk(s: TlfAccountSnapshot): void {
  riskAccount.value = {
    id: s.id,
    platform_code: task.value?.platform_code ?? '',
    platform_user_name: s.platformUserName,
    platform_user_id: s.platformUserId,
  }
}

function goBack(): void {
  void router.push('/content-creation/tlf/tasks')
}

function openContent(): void {
  if (task.value?.content_id) {
    void router.push(`/content-creation/generation/library/${task.value.content_id}`)
  }
}

watch(task, (next) => {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
  if (!next) return
  if (next.status !== 'pending' && next.status !== 'publishing') return
  pollTimer = setInterval(() => {
    void loadTask()
  }, 10_000)
})

onMounted(async () => {
  loading.value = true
  await loadTask(true)
  loading.value = false
})

onBeforeUnmount(() => {
  if (pollTimer) clearInterval(pollTimer)
})
</script>

<template>
  <section class="page">
    <button type="button" class="back-btn" @click="goBack">
      <el-icon><ArrowLeft /></el-icon>
      返回任务监控
    </button>

    <div v-if="loading" class="content-state">
      <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
      <span>加载中…</span>
    </div>

    <div v-else-if="loadError || notFound || !task" class="content-state is-error">
      <el-icon class="content-state-icon"><Warning /></el-icon>
      <span>{{ loadError || '任务不存在或已被删除' }}</span>
      <el-button :icon="Refresh" @click="loadTask(true)">重试</el-button>
    </div>

    <template v-else>
      <header class="detail-head">
        <div class="head-main">
          <div class="head-badges">
            <span class="content-badge" :class="statusTone(task.status)">
              <el-icon><CircleCheck /></el-icon>
              {{ tlfTaskStatusLabel(task.status) }}
            </span>
            <span class="content-badge" :class="platformToneClass(task.platform_code)">
              {{ getPlatformName(task.platform_code) }}
            </span>
            <span
              v-if="task.pre_pub_time != null"
              class="content-badge"
              :class="task.pre_pub_time > Date.now() ? 'tone-sky' : 'tone-muted'"
              :title="task.pre_pub_time > Date.now() ? '定时发布 · 等待时间到达' : '计划发布时间已过'"
            >
              定时 {{ formatDate(task.pre_pub_time) }}
            </span>
          </div>
          <h1 class="detail-title">{{ taskTitle }}</h1>
          <p class="content-muted">
            创建于 {{ formatDate(task.created_at) }} · id <code class="content-mono">{{ task.id.slice(0, 8) }}</code>
          </p>
        </div>
        <div class="head-actions">
          <el-button size="small" :icon="Refresh" @click="loadTask(true)">刷新</el-button>
          <el-button
            v-if="isArticle && articleText"
            size="small"
            :icon="Document"
            @click="showArticlePreview = true"
          >
            预览文章
          </el-button>
          <el-button
            v-if="(isImage || isVideo) && filePath"
            size="small"
            :icon="VideoPlay"
            @click="showMediaPreview = true"
          >
            {{ isImage ? '预览图片' : '播放视频' }}
          </el-button>
          <el-button
            v-if="canCancel"
            size="small"
            type="danger"
            :loading="actionLoading"
            @click="handleCancel"
          >
            取消任务
          </el-button>
        </div>
      </header>

      <div class="detail-grid">
        <div class="detail-main">
          <div v-if="(isImage || isVideo) && filePath" class="card detail-card">
            <h2 class="card-title">{{ isImage ? '图片预览' : '视频预览' }}</h2>
            <div class="media-box">
              <img
                v-if="isImage"
                :src="thumbPath || filePath"
                alt=""
                class="media-image"
                @click="showMediaPreview = true"
              />
              <template v-else-if="thumbPath">
                <img :src="thumbPath" alt="" class="media-video-cover" @click="showMediaPreview = true" />
                <span class="play-overlay" @click="showMediaPreview = true">
                  <el-icon><VideoPlay /></el-icon>
                </span>
              </template>
              <video v-else :src="filePath" controls preload="metadata" class="media-video" />
            </div>
          </div>

          <div v-if="isArticle" class="card detail-card">
            <div class="card-head">
              <h2 class="card-title">文章正文</h2>
              <el-button
                v-if="articleText"
                size="small"
                :icon="Document"
                @click="showArticlePreview = true"
              >
                全屏预览
              </el-button>
            </div>
            <div v-if="articleText" class="article-body">
              <ContentMarkdown :content="articleText" />
            </div>
            <p v-else class="content-muted">暂无文章内容</p>
          </div>

          <div v-if="task.error_message" class="task-error">
            <p class="task-error-title">
              <el-icon><CircleClose /></el-icon>
              任务错误
            </p>
            <p class="task-error-text">{{ task.error_message }}</p>
          </div>

          <div class="card detail-card">
            <h2 class="card-title">账号发布详情（{{ accountRows.length }}）</h2>
            <p v-if="accountRows.length === 0" class="content-muted">暂无账号信息</p>
            <ul v-else class="account-list">
              <li
                v-for="row in accountRows"
                :key="row.snapshot.id"
                class="account-item"
                :class="{
                  'is-ok': finalStatusOf(row.result) === 'success',
                  'is-fail':
                    finalStatusOf(row.result) === 'failed' || finalStatusOf(row.result) === 'fail',
                }"
              >
                <div class="account-head">
                  <img
                    v-if="row.snapshot.platformAvatar"
                    :src="row.snapshot.platformAvatar"
                    alt=""
                    class="account-avatar"
                  />
                  <span v-else class="account-avatar account-avatar--fallback">
                    {{ (row.snapshot.platformUserName ?? row.snapshot.platformUserId).slice(0, 1) }}
                  </span>
                  <div class="account-info">
                    <div class="account-name-row">
                      <span class="account-name">
                        {{ row.snapshot.platformUserName ?? row.snapshot.platformUserId }}
                      </span>
                      <el-link
                        v-if="accountJump(row.snapshot, row.result)"
                        :href="accountJump(row.snapshot, row.result)?.href"
                        target="_blank"
                        rel="noopener noreferrer"
                        type="primary"
                      >
                        {{ accountJump(row.snapshot, row.result)?.label }}
                      </el-link>
                    </div>
                    <p class="account-id">{{ row.snapshot.platformUserId }}</p>
                  </div>
                  <span class="content-badge" :class="statusTone(finalStatusOf(row.result) as TlfTaskStatus)">
                    {{
                      finalStatusOf(row.result) === 'success'
                        ? '成功'
                        : finalStatusOf(row.result) === 'failed' || finalStatusOf(row.result) === 'fail'
                          ? '失败'
                          : finalStatusOf(row.result) === 'publishing'
                            ? '发布中'
                            : '等待'
                    }}
                  </span>
                </div>

                <div
                  v-if="row.result?.progress && finalStatusOf(row.result) !== 'success' && finalStatusOf(row.result) !== 'failed' && finalStatusOf(row.result) !== 'fail'"
                  class="progress-line"
                >
                  阶段：{{ stageLabel(row.result.progress.stage) }} /
                  {{ stageLabel(row.result.progress.stageStatus) }}
                  <span v-if="row.result.progress.totalParts && row.result.progress.totalParts > 0">
                    {{ row.result.progress.uploadedParts ?? 0 }} / {{ row.result.progress.totalParts }}
                  </span>
                </div>

                <div
                  v-if="row.result?.audit && finalStatusOf(row.result) !== 'failed' && finalStatusOf(row.result) !== 'fail'"
                  class="progress-line"
                >
                  审核：{{ stageLabel(row.result.audit.stage) }} /
                  {{ stageLabel(row.result.audit.stageStatus) }}
                </div>

                <p v-if="errorTextOf(row.result)" class="account-error">
                  {{ errorTextOf(row.result) }}
                </p>

                <el-button
                  v-if="isDouyinPublishRiskError(task.platform_code, errorTextOf(row.result))"
                  size="small"
                  type="warning"
                  plain
                  class="risk-btn"
                  @click="openRisk(row.snapshot)"
                >
                  解除发布风控
                </el-button>

                <p v-if="getPublishFailureHint(task.platform_code, errorTextOf(row.result))" class="account-hint">
                  建议：{{ getPublishFailureHint(task.platform_code, errorTextOf(row.result)) }}
                </p>

                <p v-if="row.result?.publishId" class="publish-id">
                  publishId: <code class="content-mono">{{ row.result.publishId }}</code>
                </p>
              </li>
            </ul>
          </div>
        </div>

        <aside class="detail-side">
          <div v-if="task.status !== 'pending' && task.status !== 'cancelled'" class="side-stats">
            <div class="side-stat">
              <strong>{{ task.total_count }}</strong>
              <span>总账号</span>
            </div>
            <div class="side-stat">
              <strong class="is-emerald">{{ task.success_count }}</strong>
              <span>成功</span>
            </div>
            <div class="side-stat">
              <strong class="is-rose">{{ task.failed_count }}</strong>
              <span>失败</span>
            </div>
          </div>

          <div class="card detail-card">
            <h2 class="card-title">任务信息</h2>
            <dl class="meta-list">
              <div class="meta-row">
                <dt>目标平台</dt>
                <dd>{{ getPlatformName(task.platform_code) }}</dd>
              </div>
              <div class="meta-row">
                <dt>内容类型</dt>
                <dd>{{ contentTypeLabel(contentType) }}</dd>
              </div>
              <div class="meta-row">
                <dt>创建时间</dt>
                <dd>{{ formatDate(task.created_at) }}</dd>
              </div>
              <div class="meta-row">
                <dt>更新时间</dt>
                <dd>{{ formatDate(task.updated_at) }}</dd>
              </div>
              <div class="meta-row">
                <dt>发布时间</dt>
                <dd>
                  {{
                    task.pre_pub_time != null
                      ? `${formatDate(task.pre_pub_time)}（定时${task.pre_pub_time > Date.now() ? '·等待中' : '·已到时'}）`
                      : '立即发布'
                  }}
                </dd>
              </div>
              <div v-if="task.tlf_operation_id" class="meta-row">
                <dt>云端操作 ID</dt>
                <dd><code class="content-mono">{{ task.tlf_operation_id }}</code></dd>
              </div>
              <div class="meta-row">
                <dt>本地 ID</dt>
                <dd><code class="content-mono">{{ task.id }}</code></dd>
              </div>
            </dl>
          </div>

          <div class="card detail-card">
            <h2 class="card-title">关联账号（{{ accountRows.length }}）</h2>
            <ul class="brief-list">
              <li v-for="row in accountRows" :key="row.snapshot.id" class="brief-item">
                <span class="brief-avatar">
                  {{ (row.snapshot.platformUserName ?? row.snapshot.platformUserId).slice(0, 1) }}
                </span>
                <span class="brief-name">
                  {{ row.snapshot.platformUserName ?? row.snapshot.platformUserId }}
                </span>
              </li>
            </ul>
          </div>

          <div class="card detail-card">
            <h2 class="card-title">内容来源</h2>
            <template v-if="task.content_id">
              <button v-if="content" type="button" class="source-card" @click="openContent">
                <el-icon class="source-icon">
                  <Picture v-if="content.type === 'image'" />
                  <VideoPlay v-else-if="content.type === 'video'" />
                  <Document v-else />
                </el-icon>
                <span class="source-meta">
                  <span class="source-title">{{ content.title || '未命名' }}</span>
                  <span class="content-muted">{{ contentTypeLabel(content.type) }} · 点击查看</span>
                </span>
              </button>
              <p v-else class="content-muted">
                原始内容已删除，以下为发布时快照：
                <br />
                <span class="source-snapshot">{{ taskTitle }}</span>
              </p>
            </template>
            <p v-else class="content-muted">未关联内容库</p>
          </div>
        </aside>
      </div>

      <el-dialog v-model="showArticlePreview" :title="taskTitle" width="760px" top="6vh">
        <div class="article-preview">
          <ContentMarkdown :content="articleText" />
        </div>
      </el-dialog>

      <ContentMediaPreview
        v-if="showMediaPreview && previewItems.length > 0"
        :items="previewItems"
        :start-index="0"
        @close="showMediaPreview = false"
      />

      <TlfRiskDialog
        :model-value="!!riskAccount"
        :account="riskAccount"
        @update:model-value="(v: boolean) => !v && (riskAccount = null)"
        @resolved="loadTask()"
      />
    </template>
  </section>
</template>

<style scoped>
.back-btn {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  align-self: flex-start;
  padding: 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.back-btn:hover {
  color: var(--primary);
}

.detail-head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-4);
}

.head-main {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  min-width: 0;
  flex: 1;
}

.head-badges {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.detail-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-xl);
  font-weight: var(--font-weight-semibold);
  line-height: 1.35;
  word-break: break-all;
}

.head-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.detail-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 360px;
  gap: var(--space-5);
  align-items: start;
}

.detail-main,
.detail-side {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  min-width: 0;
}

.detail-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding: var(--space-5);
}

.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
}

.card-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.media-box {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.media-image,
.media-video-cover {
  display: block;
  max-height: 440px;
  max-width: 100%;
  object-fit: contain;
  cursor: pointer;
}

.media-video {
  max-height: 360px;
  width: 100%;
  border-radius: var(--radius-sm);
}

.play-overlay {
  position: absolute;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 56px;
  height: 56px;
  color: var(--on-primary);
  font-size: 26px;
  background: var(--scrim);
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.article-body {
  max-height: 440px;
  overflow-y: auto;
}

.task-error {
  padding: var(--space-4);
  background: var(--red-soft);
  border: 1px solid var(--line-2);
  border-radius: var(--radius);
}

.task-error-title {
  display: flex;
  align-items: center;
  gap: var(--space-1);
  margin: 0 0 var(--space-1);
  color: var(--red);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.task-error-text {
  margin: 0;
  color: var(--red);
  font-size: var(--font-size-xs);
  white-space: pre-wrap;
  word-break: break-all;
}

.account-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.account-item {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-3);
  background: var(--panel);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.account-item.is-ok {
  border-color: var(--green);
  background: var(--green-soft);
}

.account-item.is-fail {
  border-color: var(--red);
  background: var(--red-soft);
}

.account-head {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.account-avatar {
  width: 36px;
  height: 36px;
  flex-shrink: 0;
  border-radius: var(--radius-pill);
  object-fit: cover;
}

.account-avatar--fallback {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
}

.account-info {
  flex: 1;
  min-width: 0;
}

.account-name-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-2);
}

.account-name {
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.account-id {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.progress-line {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-1) var(--space-2);
  color: var(--muted);
  font-size: var(--font-size-2xs);
  background: var(--panel-2);
  border-radius: var(--radius-sm);
}

.account-error {
  margin: 0;
  color: var(--red);
  font-size: var(--font-size-xs);
  word-break: break-all;
}

.account-hint {
  margin: 0;
  padding: var(--space-1) var(--space-2);
  color: var(--amber-deep);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
  background: var(--amber-soft);
  border-radius: var(--radius-sm);
}

.risk-btn {
  align-self: flex-start;
}

.publish-id {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.side-stats {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-3);
}

.side-stat {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
  padding: var(--space-3);
  background: var(--panel);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.side-stat strong {
  font-size: var(--font-size-xl);
  font-variant-numeric: tabular-nums;
}

.side-stat span {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.meta-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  margin: 0;
}

.meta-row {
  display: flex;
  align-items: flex-start;
  gap: var(--space-2);
  font-size: var(--font-size-xs);
}

.meta-row dt {
  width: 88px;
  flex-shrink: 0;
  color: var(--muted);
}

.meta-row dd {
  flex: 1;
  margin: 0;
  color: var(--text-2);
  word-break: break-all;
}

.brief-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  max-height: 240px;
  overflow-y: auto;
  margin: 0;
  padding: 0;
  list-style: none;
}

.brief-item {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  font-size: var(--font-size-xs);
}

.brief-avatar {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  flex-shrink: 0;
  color: var(--primary-deep);
  font-size: 10px;
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-radius: var(--radius-pill);
}

.brief-name {
  flex: 1;
  min-width: 0;
  color: var(--text-2);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.source-card {
  display: flex;
  align-items: flex-start;
  gap: var(--space-2);
  width: 100%;
  padding: var(--space-2) var(--space-3);
  text-align: left;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.source-card:hover {
  border-color: var(--primary);
  background: var(--primary-soft);
}

.source-icon {
  margin-top: 2px;
  color: var(--primary);
  font-size: 16px;
}

.source-meta {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.source-title {
  color: var(--text);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.source-snapshot {
  color: var(--text-2);
}

.article-preview {
  max-height: 70vh;
  overflow-y: auto;
}

.is-emerald {
  color: var(--green-deep);
}

.is-rose {
  color: var(--red);
}

@media (max-width: 1000px) {
  .detail-grid {
    grid-template-columns: 1fr;
  }
}
</style>
