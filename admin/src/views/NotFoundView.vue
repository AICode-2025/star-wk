<script setup lang="ts">
import { useRouter } from 'vue-router'

const router = useRouter()
</script>

<template>
  <div class="state-page">
    <div class="state-card">
      <span class="code">404</span>
      <h1>页面不存在</h1>
      <p>访问的地址不存在或已被移除，请检查链接是否正确。</p>
      <el-button type="primary" @click="router.replace('/dashboard')">返回工作台</el-button>
    </div>
  </div>
</template>

<style scoped>
.state-page {
  display: grid;
  place-items: center;
  min-height: 100vh;
  padding: var(--space-8);
  background: var(--bg);
}

.state-card {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-4);
  width: 420px;
  max-width: 100%;
  padding: 32px 24px;
  text-align: center;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
}

.code {
  color: var(--muted);
  font-family: var(--mono);
  font-size: 36px;
  font-weight: var(--font-weight-strong);
}

.state-card h1 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-page);
  font-weight: var(--font-weight-strong);
}

.state-card p {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
}
</style>
