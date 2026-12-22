<script setup lang="ts">
defineProps<{
  title: string
  subtitle?: string
}>()
</script>

<template>
  <div class="auth-shell">
    <div class="auth-panel">
      <div class="auth-brand">
        <span class="auth-logo">星</span>
        <span class="auth-brand-name">星辰微库</span>
      </div>
      <div class="auth-card">
        <h1 class="auth-title">{{ title }}</h1>
        <p v-if="subtitle" class="auth-subtitle">{{ subtitle }}</p>
        <slot />
      </div>
      <p class="auth-copy">© {{ new Date().getFullYear() }} 星辰微库 · 内容创作与分发平台</p>
    </div>
  </div>
</template>

<style scoped>
.auth-shell {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 100%;
  padding: var(--space-8) var(--space-4);
  background: var(--panel-2);
}

.auth-panel {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-5);
  width: 100%;
  max-width: 420px;
}

.auth-brand {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.auth-logo {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 40px;
  height: 40px;
  color: var(--on-primary);
  font-size: 20px;
  font-weight: var(--font-weight-semibold);
  background: var(--primary);
  border-radius: var(--radius-sm);
}

.auth-brand-name {
  color: var(--text);
  font-size: var(--font-size-xl);
  font-weight: var(--font-weight-semibold);
}

.auth-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  width: 100%;
  padding: var(--space-7, 32px);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-lg, 16px);
  box-shadow: var(--shadow-card);
}

.auth-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-xl);
  font-weight: var(--font-weight-semibold);
  text-align: center;
}

.auth-subtitle {
  margin: calc(var(--space-2) * -1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
}

.auth-copy {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  text-align: center;
}
</style>
