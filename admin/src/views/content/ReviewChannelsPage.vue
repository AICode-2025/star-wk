<script setup lang="ts">
import { UserFilled } from '@element-plus/icons-vue'
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>渠道复盘</h1>
        <p class="sub">多平台账号与渠道表现对比</p>
      </div>
    </header>

    <div class="card">
      <div class="card-body empty-wrap">
        <el-empty description="渠道数据敬请期待">
          <p class="empty-desc">接入分发数据后将在此处展示各平台表现</p>
          <el-button disabled>即将上线</el-button>
        </el-empty>
        <el-icon class="empty-watermark"><UserFilled /></el-icon>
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
