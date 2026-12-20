<script setup lang="ts">
defineProps<{
  /** 错误提示文案；为空时不渲染 */
  message: string
  /** 重试请求进行中 */
  loading?: boolean
}>()

defineEmits<{
  retry: []
}>()
</script>

<template>
  <div v-if="message" class="list-error-bar" role="alert">
    <span class="list-error-text">{{ message }}</span>
    <el-button size="small" :loading="loading" @click="$emit('retry')">重试</el-button>
  </div>
</template>

<style scoped>
.list-error-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--space-3);
  margin: var(--space-4) var(--space-6) 0;
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-xs);
  background: var(--red-soft);
  border: 1px solid var(--red);
  border-radius: var(--radius-sm);
}

.list-error-text {
  flex: 1 1 180px;
  min-width: 0;
  line-height: 1.5;
  overflow-wrap: anywhere;
}

@media (max-width: 900px) {
  .list-error-bar {
    margin: var(--space-3) var(--space-4) 0;
    padding: var(--space-3);
  }
}
</style>
