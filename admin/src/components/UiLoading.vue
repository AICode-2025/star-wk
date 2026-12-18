<script setup lang="ts">
/**
 * 管理后台统一加载态组件。
 * 封装 Element Plus `<el-icon>` + 文本，供列表 / 抽屉 / 详情页复用，
 * 避免每页各自写 `<el-icon class="is-loading" />` 造成视觉不一致。
 */
import { Loading } from '@element-plus/icons-vue'

defineProps<{
  /** 加载提示文案，默认 "加载中…" */
  text?: string
}>()
</script>

<template>
  <div class="ui-loading">
    <el-icon class="ui-loading__icon"><Loading /></el-icon>
    <span class="ui-loading__text">{{ text ?? '加载中…' }}</span>
  </div>
</template>

<style scoped>
.ui-loading {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-3);
  padding: var(--space-8);
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.ui-loading__icon {
  animation: ui-loading-spin 1s linear infinite;
}

@keyframes ui-loading-spin {
  from {
    transform: rotate(0deg);
  }
  to {
    transform: rotate(360deg);
  }
}
</style>
