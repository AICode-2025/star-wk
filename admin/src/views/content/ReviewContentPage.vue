<script setup lang="ts">
import { PieChart } from '@element-plus/icons-vue'
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>内容复盘</h1>
        <p class="sub">按内容类型、发布平台分析效果</p>
      </div>
    </header>

    <div class="card">
      <div class="card-body empty-wrap">
        <el-empty description="内容复盘数据即将到来">
          <p class="empty-desc">接入数据后将在此处展示内容效果分析</p>
          <el-button disabled>即将上线</el-button>
        </el-empty>
        <el-icon class="empty-watermark"><PieChart /></el-icon>
      </div>
    </div>
  </section>
</template>

<style scoped>
.empty-wrap {
  position: relative;
  overflow: hidden;
}

.empty-desc {
  margin: 0 0 var(--space-5);
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.empty-watermark {
  position: absolute;
  right: var(--space-8);
  bottom: var(--space-6);
  color: var(--line);
  font-size: 96px;
  pointer-events: none;
}
</style>
