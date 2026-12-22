<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { Document, Loading } from '@element-plus/icons-vue'
import { useAppStore } from '@/stores'
import { contentFlowErrorText, fetchLegalMarkdown, type LegalDocKey } from '@/api/content-flow'
import { renderContentMarkdown } from './markdown'

const route = useRoute()
const appStore = useAppStore()

const docParam = computed(() => String(route.params.doc ?? ''))
const legalDoc = computed<LegalDocKey | null>(() => {
  if (docParam.value === 'privacy') return 'privacy'
  if (docParam.value === 'agreement') return 'agreement'
  return null
})
const docTitle = computed(() => {
  if (legalDoc.value === 'privacy') return '隐私政策'
  if (legalDoc.value === 'agreement') return '用户协议'
  return '协议文档'
})

const loading = ref(false)
const error = ref('')
const text = ref('')

const html = computed(() => renderContentMarkdown(text.value))

async function load(): Promise<void> {
  const doc = legalDoc.value
  if (!doc) {
    loading.value = false
    text.value = ''
    error.value = '未找到对应的协议文档'
    return
  }
  loading.value = true
  error.value = ''
  try {
    text.value = await fetchLegalMarkdown(doc)
  } catch (err) {
    text.value = ''
    error.value = contentFlowErrorText(err, '协议文档加载失败')
  } finally {
    loading.value = false
  }
}

watch(legalDoc, () => void load(), { immediate: true })

let previousTitle = ''
watch(
  docTitle,
  (title) => {
    if (!previousTitle) previousTitle = document.title
    document.title = `${title} · ${appStore.siteTitle}`
  },
  { immediate: true },
)

onUnmounted(() => {
  if (previousTitle) document.title = previousTitle
})
</script>

<template>
  <div class="legal-page">
    <header class="legal-bar">
      <span class="brand-mark">星</span>
      <span class="brand-name">{{ appStore.siteTitle }}</span>
      <span class="bar-slash">/</span>
      <span class="doc-name">{{ docTitle }}</span>
    </header>

    <main class="legal-main">
      <div v-if="loading" class="legal-state">
        <el-icon class="is-loading state-spin"><Loading /></el-icon>
      </div>
      <div v-else-if="error" class="legal-state">
        <el-icon class="state-icon"><Document /></el-icon>
        <p>{{ error }}</p>
      </div>
      <article v-else class="legal-article md-article" v-html="html" />
    </main>
  </div>
</template>

<style scoped>
.legal-page {
  display: flex;
  flex-direction: column;
  min-height: calc(100vh - var(--topbar-height));
  margin: calc(var(--space-6) * -1);
  background: var(--bg);
}

.legal-bar {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  flex-shrink: 0;
  padding: var(--space-5) var(--space-8);
  background: var(--panel);
  border-bottom: 1px solid var(--line);
}

.brand-mark {
  display: grid;
  place-items: center;
  width: 28px;
  height: 28px;
  color: var(--panel);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-bold);
  background: var(--ink);
  border-radius: 6px;
}

.brand-name {
  color: var(--text);
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-strong);
}

.bar-slash {
  color: var(--line);
}

.doc-name {
  color: var(--text-2);
  font-size: var(--font-size-sm);
}

.legal-main {
  flex: 1;
  overflow-y: auto;
  background: var(--panel);
}

.legal-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-4);
  min-height: 360px;
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.state-spin {
  color: var(--primary);
  font-size: 32px;
}

.state-icon {
  color: var(--muted);
  font-size: 48px;
  opacity: 0.5;
}

.legal-article {
  max-width: 860px;
  margin: 0 auto;
  padding: 36px 32px 56px;
}

.md-article :deep(h2) {
  margin: 28px 0 12px;
  color: var(--text);
  font-size: 21px;
  font-weight: var(--font-weight-strong);
}

.md-article :deep(h3) {
  margin: 22px 0 10px;
  color: var(--text);
  font-size: var(--font-size-section);
  font-weight: var(--font-weight-semibold);
}

.md-article :deep(h4) {
  margin: 18px 0 8px;
  color: var(--text);
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
}

.md-article :deep(p) {
  margin: 10px 0;
  color: var(--text-2);
  font-size: var(--font-size-body);
  line-height: 1.8;
}

.md-article :deep(strong) {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}

.md-article :deep(a) {
  color: var(--primary-deep);
  text-decoration: none;
}

.md-article :deep(code) {
  padding: 1px 5px;
  font-family: var(--mono);
  font-size: var(--font-size-xs);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: 4px;
}

.md-article :deep(ul),
.md-article :deep(ol) {
  margin: 10px 0;
  padding-left: 22px;
}

.md-article :deep(li) {
  margin: 5px 0;
  color: var(--text-2);
  font-size: var(--font-size-body);
  line-height: 1.75;
}

.md-article :deep(blockquote) {
  margin: 14px 0;
  padding: 10px 16px;
  background: var(--panel-2);
  border-left: 3px solid var(--primary);
  border-radius: 0 var(--radius-sm) var(--radius-sm) 0;
}

.md-article :deep(blockquote p) {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
}

.md-article :deep(hr) {
  margin: 22px 0;
  border: 0;
  border-top: 1px solid var(--line);
}

.md-article :deep(.md-table-wrap) {
  margin: 14px 0;
  overflow-x: auto;
}

.md-article :deep(table) {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--font-size-sm);
}

.md-article :deep(th),
.md-article :deep(td) {
  padding: 9px 12px;
  text-align: left;
  border: 1px solid var(--line);
}

.md-article :deep(th) {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  background: var(--panel-2);
}

.md-article :deep(td) {
  color: var(--text-2);
}

@media (max-width: 900px) {
  .legal-article {
    padding: 24px 18px 40px;
  }
}
</style>
