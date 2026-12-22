<script setup lang="ts">
import { computed } from 'vue'
import { renderContentMarkdown } from '../markdown'

const props = withDefaults(
  defineProps<{
    content: string
    emptyText?: string
  }>(),
  { emptyText: '暂无内容' },
)

const html = computed(() => renderContentMarkdown(props.content || ''))
</script>

<template>
  <div class="md-wrap">
    <div v-if="content && content.trim()" class="md-article" v-html="html" />
    <p v-else class="md-empty">{{ emptyText }}</p>
  </div>
</template>

<style scoped>
.md-wrap {
  min-width: 0;
}

.md-empty {
  margin: 0;
  padding: var(--space-7);
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
}

.md-article {
  color: var(--text-2);
  font-size: var(--font-size-body);
  line-height: 1.8;
  overflow-wrap: anywhere;
}

.md-article :deep(h2) {
  margin: 22px 0 10px;
  color: var(--text);
  font-size: 20px;
  font-weight: var(--font-weight-strong);
}

.md-article :deep(h3) {
  margin: 18px 0 8px;
  color: var(--text);
  font-size: var(--font-size-section);
  font-weight: var(--font-weight-semibold);
}

.md-article :deep(h4) {
  margin: 14px 0 6px;
  color: var(--text);
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
}

.md-article :deep(p) {
  margin: 8px 0;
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
  margin: 8px 0;
  padding-left: 22px;
}

.md-article :deep(li) {
  margin: 4px 0;
}

.md-article :deep(blockquote) {
  margin: 12px 0;
  padding: 8px 14px;
  background: var(--panel-2);
  border-left: 3px solid var(--primary);
  border-radius: 0 var(--radius-sm) var(--radius-sm) 0;
}

.md-article :deep(blockquote p) {
  margin: 0;
}

.md-article :deep(hr) {
  margin: 18px 0;
  border: 0;
  border-top: 1px solid var(--line);
}

.md-article :deep(.md-table-wrap) {
  margin: 12px 0;
  overflow-x: auto;
}

.md-article :deep(table) {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--font-size-sm);
}

.md-article :deep(th),
.md-article :deep(td) {
  padding: 7px 10px;
  text-align: left;
  border: 1px solid var(--line);
}

.md-article :deep(th) {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  background: var(--panel-2);
}
</style>
