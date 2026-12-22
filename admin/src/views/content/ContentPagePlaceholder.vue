<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { contentGroups, type ContentComplexity } from '@/router/contentRoutes'

const route = useRoute()

const COMPLEXITY_TEXT: Record<ContentComplexity, string> = {
  S: '纯展示表格 / 表单',
  M: '含交互状态、文件上传或编辑器',
  L: '复杂工作流、实时对话或画布类',
}

const COMPLEXITY_TAG: Record<ContentComplexity, 'info' | 'warning' | 'danger'> = {
  S: 'info',
  M: 'warning',
  L: 'danger',
}

const title = computed(() => (typeof route.meta.title === 'string' ? route.meta.title : '内容创作页面'))
const groupKey = computed(() => route.meta.contentGroup ?? '')
const groupLabel = computed(() => route.meta.contentGroupLabel ?? '')
const complexity = computed<ContentComplexity>(() =>
  route.meta.complexity === 'S' || route.meta.complexity === 'M' || route.meta.complexity === 'L'
    ? route.meta.complexity
    : 'S',
)
const batch = computed(() => route.meta.batch ?? 0)
const reactPath = computed(() => route.meta.reactPath ?? '—')
const status = computed(() => route.meta.pageStatus ?? '待迁移')
const apiSummary = computed(() => route.meta.apiSummary ?? '—')
const pageKey = computed(() => route.meta.contentKey ?? '')
const permission = computed(() => {
  const required = route.meta.permission
  if (Array.isArray(required)) return required.join(' / ')
  return required ?? '—'
})
const complexityText = computed(() => COMPLEXITY_TEXT[complexity.value])
const currentGroup = computed(() => contentGroups.find((group) => group.key === groupKey.value))
const groupPages = computed(() => currentGroup.value?.pages ?? [])
</script>

<template>
  <section class="page content-placeholder">
    <header class="page-head">
      <div class="page-title">
        <h1>{{ title }}</h1>
        <p class="sub">BullFlow 内容创作迁移占位页 · 当前仅登记路由与施工信息，尚未接入业务页面</p>
      </div>
      <div class="page-actions">
        <el-tag type="info">{{ status }}</el-tag>
        <el-tag v-if="batch" type="warning">批次 {{ batch }}</el-tag>
      </div>
    </header>

    <div class="card">
      <div class="card-head">
        <h2>页面信息</h2>
        <span class="hint">来自施工图登记信息，不含示例数据</span>
      </div>
      <div class="card-body">
        <el-descriptions :column="2" border>
          <el-descriptions-item label="页面名称">{{ title }}</el-descriptions-item>
          <el-descriptions-item label="归属分组">{{ groupLabel || '—' }}（{{ groupKey || '—' }}）</el-descriptions-item>
          <el-descriptions-item label="复杂度">
            <el-tag :type="COMPLEXITY_TAG[complexity]" size="small">{{ complexity }}</el-tag>
            <span class="complexity-text">{{ complexityText }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="迁移批次">{{ batch ? `批次 ${batch}` : '—' }}</el-descriptions-item>
          <el-descriptions-item label="React 原文件" :span="2">
            <code class="mono">{{ reactPath }}</code>
          </el-descriptions-item>
          <el-descriptions-item label="权限码"><code class="mono">{{ permission }}</code></el-descriptions-item>
          <el-descriptions-item label="当前状态">{{ status }}</el-descriptions-item>
          <el-descriptions-item label="API 摘要" :span="2">{{ apiSummary }}</el-descriptions-item>
        </el-descriptions>
      </div>
    </div>

    <div class="card">
      <div class="card-head">
        <h2>本组页面 · {{ groupLabel || '未分组' }}</h2>
        <span class="hint">共 {{ groupPages.length }} 页</span>
      </div>
      <div class="card-body group-links">
        <router-link
          v-for="page in groupPages"
          :key="page.key"
          :to="page.routePath"
          class="group-link"
          :class="{ active: page.key === pageKey }"
        >
          <span class="link-title">{{ page.title }}</span>
          <span class="link-meta">{{ page.complexity }} · 批次 {{ page.batch }} · {{ page.status }}</span>
        </router-link>
      </div>
    </div>
  </section>
</template>

<style scoped>
.complexity-text {
  margin-left: var(--space-3);
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.mono {
  color: var(--text-2);
  font-family: var(--mono);
  font-size: var(--font-size-xs);
  word-break: break-all;
}

.group-links {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: var(--space-4);
}

.group-link {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4) var(--space-5);
  color: var(--text);
  text-decoration: none;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  transition: border-color 0.15s ease, background 0.15s ease;
}

.group-link:hover {
  background: var(--nav-hover-bg);
  border-color: var(--line-2);
}

.group-link.active {
  background: var(--nav-active-bg);
  border-color: var(--primary);
}

.link-title {
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.link-meta {
  color: var(--muted);
  font-size: var(--font-size-xs);
}
</style>
