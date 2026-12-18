<script setup lang="ts">
import type { Component } from 'vue'

const props = withDefaults(
  defineProps<{
    label: string
    value: string | number
    hint?: string
    icon?: Component
    tone?: 'primary' | 'green' | 'amber' | 'red' | 'gold'
    loading?: boolean
  }>(),
  { hint: '', icon: undefined, tone: 'primary', loading: false },
)

void props
</script>

<template>
  <div class="stat-card" :class="`tone-${tone}`">
    <div class="stat-head">
      <span class="stat-label">{{ label }}</span>
      <span v-if="icon" class="stat-icon"><component :is="icon" /></span>
    </div>
    <div class="stat-value mono">
      <span v-if="loading" class="stat-skeleton" />
      <template v-else>{{ value }}</template>
    </div>
    <p v-if="hint" class="stat-hint">{{ hint }}</p>
  </div>
</template>

<style scoped>
.stat-card {
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-height: 112px;
  padding: 16px 18px;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
  box-shadow: var(--shadow-card);
}

.stat-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
}

.stat-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.stat-icon {
  display: grid;
  place-items: center;
  width: 28px;
  height: 28px;
  font-size: 15px;
  color: var(--primary-deep);
  background: var(--primary-soft);
  border-radius: 9px;
}

.tone-green .stat-icon {
  color: var(--green);
  background: var(--green-soft);
}

.tone-amber .stat-icon {
  color: var(--amber);
  background: var(--amber-soft);
}

.tone-red .stat-icon {
  color: var(--red);
  background: var(--red-soft);
}

.tone-gold .stat-icon {
  color: var(--gold);
  background: var(--violet-soft);
}

.stat-value {
  color: var(--text);
  font-size: var(--font-size-kpi);
  font-weight: var(--font-weight-strong);
  line-height: 1.2;
  letter-spacing: -0.3px;
}

.stat-skeleton {
  display: inline-block;
  width: 72px;
  height: 22px;
  background: var(--line-2);
  border-radius: 6px;
}

.stat-hint {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.5;
}
</style>