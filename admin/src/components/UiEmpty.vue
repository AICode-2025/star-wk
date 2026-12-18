<script setup lang="ts">
/**
 * 管理后台统一空态组件。
 * 封装 Element Plus `<el-empty>`，复用设计令牌与中性风格，
 * 避免各业务页各自硬编码文案与尺寸。
 */
defineProps<{
  /** 空态说明文案，默认 "暂无数据" */
  description?: string
  /** 显示尺寸：small（紧凑，用于表格内） / default（通用） */
  size?: 'small' | 'default'
}>()
</script>

<template>
  <el-empty :description="description ?? '暂无数据'" class="ui-empty" :class="{ 'ui-empty--sm': size === 'small' }" />
</template>

<style scoped>
.ui-empty {
  padding: var(--space-8) var(--space-6);
  color: var(--muted);
}

.ui-empty :deep(.el-empty__description p) {
  font-size: var(--font-size-sm);
}

.ui-empty--sm :deep(.el-empty__image) {
  width: 80px;
  height: auto;
}

.ui-empty--sm :deep(.el-empty__description p) {
  font-size: var(--font-size-xs);
}
</style>
