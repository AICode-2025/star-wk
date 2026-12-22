<script setup lang="ts">
import { useRouter } from 'vue-router'
import { Document, HomeFilled } from '@element-plus/icons-vue'

const router = useRouter()
</script>

<template>
  <div class="state-page">
    <span class="blob blob-left" aria-hidden="true" />
    <span class="blob blob-right" aria-hidden="true" />
    <div class="state-card">
      <span class="state-icon"><el-icon><Document /></el-icon></span>
      <p class="code">404</p>
      <h1>页面不存在</h1>
      <p class="desc">您访问的页面不存在或已被移除，请检查地址是否正确。</p>
      <el-button
        type="primary"
        size="large"
        :icon="HomeFilled"
        class="state-action"
        @click="router.replace('/content-creation/workspace/dashboard')"
      >
        返回工作台
      </el-button>
    </div>
  </div>
</template>

<style scoped>
.state-page {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: calc(100vh - var(--topbar-height) - 48px);
  padding: var(--space-8);
  overflow: hidden;
  background: var(--bg);
  border-radius: var(--radius);
}

.blob {
  position: absolute;
  width: 320px;
  height: 320px;
  filter: blur(70px);
  border-radius: 50%;
  pointer-events: none;
  opacity: 0.55;
}

.blob-left {
  top: 8%;
  left: 8%;
  background: var(--primary-soft);
}

.blob-right {
  right: 8%;
  bottom: 8%;
  background: var(--violet-soft);
}

.state-card {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  max-width: 440px;
  text-align: center;
  animation: state-in 0.5s ease both;
}

.state-icon {
  display: grid;
  place-items: center;
  width: 64px;
  height: 64px;
  margin-bottom: var(--space-6);
  color: var(--primary-deep);
  font-size: 30px;
  background: var(--primary-soft);
  border: 1px solid var(--line);
  border-radius: 18px;
}

.code {
  margin: 0;
  font-size: 76px;
  font-weight: var(--font-weight-bold);
  line-height: 1;
  letter-spacing: -2px;
  background: linear-gradient(135deg, var(--primary), var(--gold), var(--red));
  -webkit-background-clip: text;
  background-clip: text;
  color: transparent;
}

.state-card h1 {
  margin: var(--space-5) 0 0;
  color: var(--text);
  font-size: var(--font-size-page);
  font-weight: var(--font-weight-strong);
}

.desc {
  margin: var(--space-3) 0 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  line-height: 1.7;
}

.state-action {
  min-width: 140px;
  margin-top: var(--space-8);
}

@keyframes state-in {
  from {
    opacity: 0;
    transform: translateY(20px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}
</style>
