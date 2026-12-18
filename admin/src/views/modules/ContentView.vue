<script setup lang="ts">
import { useRoute } from 'vue-router'

const route = useRoute()
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>{{ route.meta.title ?? '内容' }}</h1>
        <p class="sub">内容生产与素材管理</p>
      </div>
      <el-tag type="warning" effect="plain">规划中</el-tag>
    </header>

    <div class="card">
      <div class="card-head">
        <h2>内容模块占位</h2>
        <span class="hint">待接入</span>
      </div>
      <div class="card-body">
        <p class="placeholder-text">
          内容生产（文章/信息差/项目拆解/源码、写作模板、人格、草稿）页面尚未接入；资源的上架与发布请前往「资源」模块。
        </p>
        <div class="feature-list">
          <span v-for="item in route.meta.features ?? []" :key="item" class="feature-chip">{{ item }}</span>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.placeholder-text {
  margin: 0 0 var(--space-5);
  color: var(--text-2);
  font-size: var(--font-size-sm);
  line-height: 1.7;
}

.feature-list {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.feature-chip {
  padding: var(--space-1) var(--space-4);
  color: var(--text-2);
  font-size: var(--font-size-sm);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
}
</style>
