<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'

const route = useRoute()
const title = computed(() => route.meta.title ?? '模块')
const features = computed(() => route.meta.features ?? [])
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>{{ title }}</h1>
        <p class="sub">阶段 1A 占位页 · 路由、布局与导航已就位</p>
      </div>
      <el-button disabled>功能待后续阶段接入</el-button>
    </header>

    <div class="card">
      <div class="card-head">
        <h2>规划功能</h2>
        <span class="hint">来源：星辰微库新项目规划 §7.1 信息架构</span>
      </div>
      <div class="feature-list">
        <span v-for="item in features" :key="item" class="feature-chip">{{ item }}</span>
      </div>
      <p class="note">
        当前为占位页：未接入本模块接口。后续按 contracts/admin.yaml 与后台 V2 原型逐步实现本模块页面。
      </p>
    </div>
  </section>
</template>

<style scoped>
.page {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.page-head {
  display: flex;
  align-items: center;
  gap: var(--space-6);
}

.page-title h1 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-page);
  font-weight: var(--font-weight-strong);
  letter-spacing: -0.2px;
}

.sub {
  margin: var(--space-1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.card {
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
}

.card-head {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: 11px var(--space-6);
  border-bottom: 1px solid var(--line-2);
}

.card-head h2 {
  margin: 0;
  color: var(--text);
  font-size: 12.5px;
  font-weight: var(--font-weight-strong);
}

.hint {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.feature-list {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
  padding: var(--space-6);
}

.feature-chip {
  padding: var(--space-1) var(--space-4);
  color: var(--text-2);
  font-size: var(--font-size-sm);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
}

.note {
  margin: 0;
  padding: 0 var(--space-6) var(--space-6);
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.7;
}
</style>
