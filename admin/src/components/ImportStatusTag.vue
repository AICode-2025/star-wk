<script setup lang="ts">
import { computed } from 'vue'
import type { JobItemStatus, JobStatus } from '@/types/import'
import { ITEM_STATUS_META, JOB_STATUS_META } from '@/utils/import'

const props = withDefaults(
  defineProps<{
    status: JobStatus | JobItemStatus
    scope?: 'job' | 'item'
  }>(),
  { scope: 'job' },
)

const meta = computed(() => {
  if (props.scope === 'item') {
    return ITEM_STATUS_META[props.status as JobItemStatus] ?? { label: props.status, tone: 'neutral' as const }
  }
  return JOB_STATUS_META[props.status as JobStatus] ?? { label: props.status, tone: 'neutral' as const }
})
</script>

<template>
  <span class="status-tag" :class="`status-tag--${meta.tone}`">
    <span class="status-dot" />
    <span>{{ meta.label }}</span>
  </span>
</template>

<style scoped>
.status-tag {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 7px;
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  line-height: 1.5;
  white-space: nowrap;
  border: 1px solid transparent;
  border-radius: var(--radius-pill);
}

.status-dot {
  width: 5px;
  height: 5px;
  background: currentColor;
  border-radius: 50%;
}

.status-tag--neutral {
  color: var(--text-2);
  background: var(--panel-2);
  border-color: var(--line);
}

.status-tag--info {
  color: var(--accent);
  background: var(--blue-soft);
}

.status-tag--success {
  color: var(--green);
  background: var(--green-soft);
}

.status-tag--warning {
  color: var(--amber);
  background: var(--amber-soft);
}

.status-tag--danger {
  color: var(--red);
  background: var(--red-soft);
}
</style>
