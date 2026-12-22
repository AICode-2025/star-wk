<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import {
  Bell,
  Check,
  Delete,
  Refresh,
  Warning,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  deleteNotification,
  getUnreadNotificationCount,
  listNotifications,
  markAllNotificationsRead,
  markNotificationRead,
  type ContentNotification,
} from '@/api/content-flow'
import { NOTIFICATION_TYPE_LABEL } from './contentUtils'
import ContentMarkdown from './components/ContentMarkdown.vue'

const router = useRouter()
const PAGE_SIZE = 20

const TABS = [
  { key: '', label: '全部' },
  { key: 'content', label: '内容生成' },
  { key: 'distribution', label: '分发' },
  { key: 'subscription', label: '订阅' },
  { key: 'account', label: '账号' },
]

const TAB_PREFIX: Record<string, string[]> = {
  '': [],
  content: ['content.generated', 'content.generation_failed'],
  distribution: ['distribution.published', 'distribution.failed', 'distribution.scheduled'],
  subscription: ['subscription.expired', 'subscription.expiring_soon'],
  account: ['account.expiring_soon'],
}

const tab = ref('')
const page = ref(1)
const total = ref(0)
const items = ref<ContentNotification[]>([])
const loading = ref(false)
const error = ref('')
const unreadCount = ref(0)
const detailItem = ref<ContentNotification | null>(null)
const markingAll = ref(false)

const pages = computed(() => Math.max(1, Math.ceil(total.value / PAGE_SIZE)))

async function fetchList(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const prefixes = TAB_PREFIX[tab.value] ?? []
    const useServerFilter = prefixes.length === 1
    const data = await listNotifications({
      page: page.value,
      pageSize: PAGE_SIZE,
      type: useServerFilter ? prefixes[0] : undefined,
    })
    let rows = data.items ?? []
    if (prefixes.length > 1) {
      const set = new Set(prefixes)
      rows = rows.filter((r) => set.has(r.type))
    }
    items.value = rows
    total.value = data.total ?? 0
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载通知失败')
  } finally {
    loading.value = false
  }
}

async function loadUnread(): Promise<void> {
  try {
    const res = await getUnreadNotificationCount()
    unreadCount.value = res.count ?? 0
  } catch {
    /* 未读数失败不阻断列表 */
  }
}

async function refresh(): Promise<void> {
  await Promise.all([fetchList(), loadUnread()])
}

function switchTab(key: string): void {
  if (key === tab.value) return
  tab.value = key
  page.value = 1
  void fetchList()
}

function changePage(next: number): void {
  if (next < 1 || next > pages.value) return
  page.value = next
  void fetchList()
}

function typeLabel(type: string): string {
  return NOTIFICATION_TYPE_LABEL[type] ?? type
}

function typeTone(type: string): string {
  if (type.startsWith('content.')) return 'tone-sky'
  if (type.startsWith('distribution.')) return 'tone-emerald'
  if (type.startsWith('subscription.')) return 'tone-amber'
  if (type.startsWith('account.')) return 'tone-rose'
  return 'tone-primary'
}

function formatDate(value: string | null): string {
  if (!value) return ''
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? value : d.toLocaleString()
}

async function handleOpen(item: ContentNotification): Promise<void> {
  if (!item.readAt) {
    try {
      await markNotificationRead(item.id)
      item.readAt = new Date().toISOString()
      unreadCount.value = Math.max(0, unreadCount.value - 1)
    } catch {
      /* 标记失败不阻断打开 */
    }
  }
  if (item.type === 'admin.broadcast') {
    detailItem.value = item
    return
  }
  const url = (item.linkUrl ?? '').trim()
  if (!url) return
  if (/^https?:\/\//i.test(url)) {
    window.open(url, '_blank', 'noopener,noreferrer')
  } else if (url.startsWith('/')) {
    void router.push(url)
  }
}

async function handleMarkAll(): Promise<void> {
  if (markingAll.value) return
  markingAll.value = true
  try {
    await markAllNotificationsRead()
    ElMessage.success('已全部标为已读')
    await refresh()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '操作失败'))
  } finally {
    markingAll.value = false
  }
}

async function handleDelete(item: ContentNotification): Promise<void> {
  const wasUnread = !item.readAt
  items.value = items.value.filter((it) => it.id !== item.id)
  total.value = Math.max(0, total.value - 1)
  if (wasUnread) unreadCount.value = Math.max(0, unreadCount.value - 1)
  try {
    await deleteNotification(item.id)
    ElMessage.success('已删除')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败'))
    await refresh()
  }
}

function openDetailLink(url: string): void {
  const trimmed = url.trim()
  detailItem.value = null
  if (/^https?:\/\//i.test(trimmed)) {
    window.open(trimmed, '_blank', 'noopener,noreferrer')
  } else if (trimmed.startsWith('/')) {
    void router.push(trimmed)
  }
}

onMounted(() => {
  void refresh()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>消息通知</h1>
        <p class="sub">查看所有系统消息与业务事件提醒</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="refresh">刷新</el-button>
        <el-button :icon="Check" :loading="markingAll" @click="handleMarkAll">
          全部已读{{ unreadCount > 0 ? `（${unreadCount}）` : '' }}
        </el-button>
      </div>
    </header>

    <div class="tab-bar">
      <button
        v-for="t in TABS"
        :key="t.key || 'all'"
        type="button"
        class="tab-btn"
        :class="{ 'is-active': tab === t.key }"
        @click="switchTab(t.key)"
      >
        {{ t.label }}
      </button>
    </div>

    <div class="card notice-card">
      <div v-if="loading" class="content-state">
        <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
        <span>加载中…</span>
      </div>
      <div v-else-if="error" class="content-state is-error">
        <el-icon class="content-state-icon"><Warning /></el-icon>
        <span>{{ error }}</span>
        <el-button :icon="Refresh" @click="fetchList">重试</el-button>
      </div>
      <div v-else-if="items.length === 0" class="content-state">
        <el-icon class="content-state-icon"><Bell /></el-icon>
        <span>暂无通知</span>
      </div>
      <ul v-else class="notice-list">
        <li
          v-for="item in items"
          :key="item.id"
          class="notice-item"
          :class="{ 'is-unread': !item.readAt }"
        >
          <button type="button" class="notice-main" @click="handleOpen(item)">
            <span class="notice-dot" :class="typeTone(item.type)">
              <el-icon><Bell /></el-icon>
            </span>
            <span class="notice-content">
              <span class="notice-head">
                <span class="notice-title">{{ item.title }}</span>
                <span class="content-badge" :class="typeTone(item.type)">{{ typeLabel(item.type) }}</span>
                <span v-if="!item.readAt" class="unread-tag">未读</span>
              </span>
              <span v-if="item.message" class="notice-message">{{ item.message }}</span>
              <span class="content-muted">{{ formatDate(item.createdAt) }}</span>
            </span>
          </button>
          <el-button
            size="small"
            type="danger"
            plain
            :icon="Delete"
            class="notice-delete"
            @click="handleDelete(item)"
          >
            删除
          </el-button>
        </li>
      </ul>
    </div>

    <div v-if="!loading && !error && items.length > 0 && pages > 1" class="pager">
      <span class="content-muted">共 {{ total }} 条 · 第 {{ page }} / {{ pages }} 页</span>
      <div class="pager-actions">
        <el-button size="small" :disabled="page <= 1" @click="changePage(page - 1)">上一页</el-button>
        <el-button size="small" :disabled="page >= pages" @click="changePage(page + 1)">下一页</el-button>
      </div>
    </div>

    <el-dialog
      :model-value="!!detailItem"
      :title="detailItem?.title || '系统通知'"
      width="680px"
      top="8vh"
      @update:model-value="(v: boolean) => !v && (detailItem = null)"
    >
      <div class="detail-body">
        <p class="content-muted">{{ formatDate(detailItem?.createdAt ?? null) }}</p>
        <ContentMarkdown v-if="detailItem?.message" :content="detailItem.message" />
        <p v-else class="content-muted">（无正文内容）</p>
      </div>
      <template #footer>
        <el-button @click="detailItem = null">关闭</el-button>
        <el-button
          v-if="detailItem?.linkUrl"
          type="primary"
          @click="openDetailLink(detailItem.linkUrl)"
        >
          立即跳转
        </el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.tab-bar {
  display: inline-flex;
  align-self: flex-start;
  padding: 3px;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-btn);
}

.tab-btn {
  padding: 5px 14px;
  color: var(--muted);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-medium);
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.tab-btn.is-active {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  background: var(--panel);
  box-shadow: var(--shadow-card);
}

.notice-card {
  padding: 0;
  overflow: hidden;
}

.notice-list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.notice-item {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-3) var(--space-4);
  border-bottom: 1px solid var(--line-2);
}

.notice-item:last-child {
  border-bottom: 0;
}

.notice-item.is-unread {
  background: var(--primary-soft);
}

.notice-main {
  display: flex;
  align-items: flex-start;
  flex: 1;
  gap: var(--space-3);
  min-width: 0;
  padding: 0;
  text-align: left;
  background: transparent;
  border: 0;
  cursor: pointer;
}

.notice-dot {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  flex-shrink: 0;
  font-size: 16px;
  background: var(--primary-soft);
  color: var(--primary-deep);
  border-radius: var(--radius-sm);
}

.notice-content {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
  flex: 1;
}

.notice-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-2);
}

.notice-title {
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.unread-tag {
  padding: 0 6px;
  color: var(--on-primary);
  font-size: var(--font-size-2xs);
  background: var(--primary);
  border-radius: var(--radius-pill);
}

.notice-message {
  color: var(--muted);
  font-size: var(--font-size-xs);
  overflow: hidden;
  text-overflow: ellipsis;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  word-break: break-word;
}

.notice-delete {
  flex-shrink: 0;
}

.pager {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
}

.pager-actions {
  display: flex;
  gap: var(--space-2);
}

.detail-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  max-height: 60vh;
  min-height: 200px;
  overflow-y: auto;
}
</style>
