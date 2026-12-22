<script setup lang="ts">
import { computed, onMounted, type Component } from 'vue'
import { useRouter } from 'vue-router'
import {
  ArrowRight,
  ChatDotRound,
  CircleCheck,
  CircleClose,
  Collection,
  Document,
  EditPen,
  Loading,
  MagicStick,
  Picture,
  Plus,
  Refresh,
  Upload,
  VideoCamera,
} from '@element-plus/icons-vue'
import StatCard from '@/components/stat/StatCard.vue'
import { useContentDashboardStore } from '@/stores/content'
import { useUserStore } from '@/stores'
import { formatContentFileSize, formatContentRelativeTime } from './contentFormat'

const router = useRouter()
const store = useContentDashboardStore()
const userStore = useUserStore()

const displayName = computed(() => userStore.displayName)
const today = new Date().toLocaleDateString('zh-CN', {
  weekday: 'long',
  year: 'numeric',
  month: 'long',
  day: 'numeric',
})

const greeting = computed(() => (displayName.value ? `欢迎回来，${displayName.value}` : '欢迎回来'))

const summary = computed(() => store.summary)
const recent = computed(() => summary.value?.recentDocuments ?? [])

type StatTone = 'primary' | 'green' | 'amber' | 'red' | 'gold'

interface DashboardStatItem {
  label: string
  value: string | number
  icon: Component
  tone: StatTone
  to: string
}

const statItems = computed<DashboardStatItem[]>(() => {
  const s = summary.value
  return [
    { label: '文档', value: s ? s.documents : '—', icon: Document, tone: 'primary', to: '/content-creation/documents' },
    { label: '图片', value: s ? s.images : '—', icon: Picture, tone: 'green', to: '/content-creation/media/images' },
    { label: '视频', value: s ? s.videos : '—', icon: VideoCamera, tone: 'red', to: '/content-creation/media/videos' },
    { label: '对话', value: s ? s.chats : '—', icon: ChatDotRound, tone: 'amber', to: '/content-creation/chat' },
    { label: '生成', value: s ? s.generations : '—', icon: Collection, tone: 'gold', to: '/content-creation/generation/library' },
  ]
})

const quickActions = [
  { title: '上传文档', desc: '上传 PDF / Word / Markdown 等', icon: Upload, to: '/content-creation/documents' },
  { title: '新建对话', desc: 'AI 助手对话，知识检索', icon: Plus, to: '/content-creation/chat' },
  { title: '生成文章', desc: '基于知识库一键生成', icon: EditPen, to: '/content-creation/generation/article' },
  { title: '生成图片', desc: 'AI 文生图，多样风格', icon: Picture, to: '/content-creation/generation/image' },
]

const AI_TIPS = [
  { title: '完善产品资料', desc: '上传更多产品文档可显著提升 AI 内容生成质量' },
  { title: '尝试视频生成', desc: '体验基于现有素材一键生成宣传视频' },
]

interface StatusMeta {
  label: string
  className: string
  icon: Component
  spin: boolean
}

function statusMeta(status: string): StatusMeta {
  const map: Record<string, StatusMeta> = {
    pending: { label: '待处理', className: 'status-pending', icon: Loading, spin: true },
    processing: { label: '处理中', className: 'status-processing', icon: Loading, spin: true },
    completed: { label: '已完成', className: 'status-completed', icon: CircleCheck, spin: false },
    failed: { label: '失败', className: 'status-failed', icon: CircleClose, spin: false },
  }
  return map[status] ?? map.pending
}

function go(path: string): void {
  void router.push(path)
}

onMounted(() => {
  void store.load(5)
})
</script>

<template>
  <section class="page">
    <div class="hero">
      <div class="hero-copy">
        <span class="hero-eyebrow">{{ today }}</span>
        <h1>{{ greeting }}</h1>
        <p>继续您的创作工作，今天计划要做些什么？</p>
      </div>
      <div class="hero-actions">
        <el-button :icon="Upload" @click="go('/content-creation/documents')">上传文档</el-button>
        <el-button type="primary" :icon="MagicStick" @click="go('/content-creation/chat')">
          打开 AI 助手
        </el-button>
      </div>
    </div>

    <el-alert v-if="store.error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ store.error }}</span>
        <el-button link type="primary" class="alert-retry" @click="store.load(5)">重试</el-button>
      </template>
    </el-alert>

    <div class="stat-grid">
      <div
        v-for="item in statItems"
        :key="item.label"
        class="stat-clickable"
        role="button"
        tabindex="0"
        @click="go(item.to)"
        @keyup.enter="go(item.to)"
      >
        <StatCard
          :label="item.label"
          :value="item.value"
          :icon="item.icon"
          :tone="item.tone"
          :loading="store.loading && !store.loaded"
        />
      </div>
    </div>

    <section class="block">
      <div class="block-head">
        <h2>快捷操作</h2>
      </div>
      <div class="quick-grid">
        <button
          v-for="action in quickActions"
          :key="action.to"
          type="button"
          class="quick-card"
          @click="go(action.to)"
        >
          <span class="quick-icon"><el-icon><component :is="action.icon" /></el-icon></span>
          <span class="quick-title">{{ action.title }}</span>
          <span class="quick-desc">{{ action.desc }}</span>
          <span class="quick-go">
            前往
            <el-icon><ArrowRight /></el-icon>
          </span>
        </button>
      </div>
    </section>

    <section class="card">
      <div class="card-head">
        <span class="head-icon"><el-icon><MagicStick /></el-icon></span>
        <div class="head-text">
          <h2>AI 今日建议</h2>
          <span class="hint">根据您的内容资产推荐的下一步动作</span>
        </div>
        <el-button link type="primary" class="right" @click="go('/content-creation/chat')">
          问问 AI
        </el-button>
      </div>
      <div class="card-body tips-grid">
        <div v-for="tip in AI_TIPS" :key="tip.title" class="tip-item">
          <p class="tip-title">{{ tip.title }}</p>
          <p class="tip-desc">{{ tip.desc }}</p>
        </div>
      </div>
    </section>

    <section class="card">
      <div class="card-head">
        <span class="head-icon"><el-icon><Document /></el-icon></span>
        <div class="head-text">
          <h2>最近文档</h2>
        </div>
        <el-button link type="primary" class="right" @click="go('/content-creation/documents')">
          查看全部
          <el-icon class="btn-icon"><ArrowRight /></el-icon>
        </el-button>
      </div>
      <div class="recent-body">
        <div v-if="store.loading && !store.loaded" class="recent-state">
          <el-icon class="is-loading"><Loading /></el-icon>
          <span>加载中…</span>
        </div>
        <div v-else-if="store.error" class="recent-state">
          <span>{{ store.error }}</span>
          <el-button size="small" :icon="Refresh" @click="store.load(5)">重试</el-button>
        </div>
        <div v-else-if="recent.length === 0" class="recent-empty">
          <el-empty description="上传或生成内容后会在此处显示">
            <el-button type="primary" :icon="Upload" @click="go('/content-creation/documents')">
              上传文档
            </el-button>
          </el-empty>
        </div>
        <div v-else class="recent-list">
          <button
            v-for="doc in recent"
            :key="doc.id"
            type="button"
            class="recent-row"
            @click="go(`/content-creation/documents/${doc.id}`)"
          >
            <span class="doc-icon"><el-icon><Document /></el-icon></span>
            <span class="doc-main">
              <span class="doc-title">{{ doc.title || '未命名文档' }}</span>
              <span class="doc-meta">
                <span :class="['doc-status', statusMeta(doc.status).className]">
                  <el-icon :class="{ 'is-loading': statusMeta(doc.status).spin }">
                    <component :is="statusMeta(doc.status).icon" />
                  </el-icon>
                  {{ statusMeta(doc.status).label }}
                </span>
                <span>·</span>
                <span>{{ formatContentFileSize(doc.fileSize) }}</span>
                <template v-if="doc.createdAt">
                  <span>·</span>
                  <span>{{ formatContentRelativeTime(doc.createdAt) }}</span>
                </template>
              </span>
            </span>
            <el-icon class="row-arrow"><ArrowRight /></el-icon>
          </button>
        </div>
      </div>
    </section>
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.hero {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--space-6);
  padding: var(--space-8);
  background: var(--hero-bg);
  border: 1px solid var(--line);
  border-radius: var(--radius);
  box-shadow: var(--shadow-card);
}

.hero-eyebrow {
  display: inline-block;
  padding: 2px 10px;
  color: var(--primary-deep);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-radius: var(--radius-pill);
}

.hero-copy h1 {
  margin: var(--space-3) 0 0;
  color: var(--text);
  font-size: var(--font-size-page);
  font-weight: var(--font-weight-strong);
}

.hero-copy p {
  margin: var(--space-2) 0 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
}

.hero-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.stat-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: var(--space-5);
}

.stat-clickable {
  cursor: pointer;
  transition: transform 0.15s ease, box-shadow 0.15s ease;
}

.stat-clickable:hover {
  transform: translateY(-2px);
  box-shadow: var(--shadow-float);
}

.block {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.block-head h2 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-section);
  font-weight: var(--font-weight-semibold);
}

.quick-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-5);
}

.quick-card {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-2);
  padding: var(--space-7);
  text-align: left;
  cursor: pointer;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
  box-shadow: var(--shadow-card);
  transition: transform 0.15s ease, border-color 0.15s ease;
}

.quick-card:hover {
  border-color: var(--primary);
  transform: translateY(-2px);
}

.quick-icon {
  display: grid;
  place-items: center;
  width: 36px;
  height: 36px;
  margin-bottom: var(--space-2);
  color: var(--primary-deep);
  font-size: 18px;
  background: var(--primary-soft);
  border-radius: var(--radius-sm);
}

.quick-title {
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.quick-desc {
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.5;
}

.quick-go {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  margin-top: var(--space-2);
  color: var(--primary-deep);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.head-icon {
  display: grid;
  place-items: center;
  width: 28px;
  height: 28px;
  color: var(--primary-deep);
  font-size: 14px;
  background: var(--primary-soft);
  border-radius: var(--radius-md);
}

.head-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.btn-icon {
  margin-left: var(--space-1);
}

.tips-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-5);
}

.tip-item {
  padding: var(--space-5);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.tip-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.tip-desc {
  margin: var(--space-2) 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.6;
}

.recent-body {
  padding: var(--space-2);
}

.recent-state {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-3);
  padding: var(--space-9);
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.recent-empty {
  padding: var(--space-5) 0;
}

.recent-list {
  display: flex;
  flex-direction: column;
}

.recent-row {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  width: 100%;
  padding: var(--space-4);
  text-align: left;
  cursor: pointer;
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm);
}

.recent-row:hover {
  background: var(--panel-2);
}

.doc-icon {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 36px;
  height: 36px;
  color: var(--text-2);
  font-size: 16px;
  background: var(--line-2);
  border-radius: var(--radius-sm);
}

.doc-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
}

.doc-title {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.doc-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.doc-status {
  display: inline-flex;
  align-items: center;
  gap: 3px;
}

.status-completed {
  color: var(--green);
}

.status-failed {
  color: var(--red);
}

.status-pending,
.status-processing {
  color: var(--amber);
}

.row-arrow {
  flex-shrink: 0;
  color: var(--muted);
}

@media (max-width: 1200px) {
  .stat-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
  .quick-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 900px) {
  .stat-grid,
  .quick-grid,
  .tips-grid {
    grid-template-columns: 1fr;
  }
}
</style>
