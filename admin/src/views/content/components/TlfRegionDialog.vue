<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Check, Search } from '@element-plus/icons-vue'

const props = withDefaults(
  defineProps<{
    modelValue: boolean
    regions: string[]
    lastSelectedRegion?: string | null
    defaultRemember?: boolean
  }>(),
  { lastSelectedRegion: null, defaultRemember: false },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  confirm: [region: string, remember: boolean]
}>()

const selected = ref('')
const remember = ref(false)
const query = ref('')

const last = computed(() =>
  props.lastSelectedRegion && props.regions.includes(props.lastSelectedRegion)
    ? props.lastSelectedRegion
    : null,
)
const shown = computed(() => {
  const q = query.value.trim().toLowerCase()
  return q ? props.regions.filter((r) => r.toLowerCase().includes(q)) : props.regions
})

watch(
  () => props.modelValue,
  (open) => {
    if (open) {
      selected.value = last.value ?? ''
      remember.value = props.defaultRemember
      query.value = ''
    }
  },
)

function confirm(): void {
  if (!selected.value) return
  emit('confirm', selected.value, remember.value)
  emit('update:modelValue', false)
}
</script>

<template>
  <el-dialog
    :model-value="modelValue"
    title="选择授权账号的网络区域"
    width="560px"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="region-body">
      <p class="region-tip">网络区域仅适用于<strong>国内平台</strong>。</p>

      <div class="region-panel">
        <div class="panel-title">选择网络区域</div>
        <el-input v-model="query" placeholder="搜索省份或城市" :prefix-icon="Search" clearable />
        <div class="region-chips">
          <p v-if="shown.length === 0" class="region-empty">
            {{ regions.length === 0 ? '当前无可用网络区域' : '没有匹配的网络区域' }}
          </p>
          <button
            v-for="item in shown"
            :key="item"
            type="button"
            class="region-chip"
            :class="{ 'is-active': selected === item }"
            @click="selected = item"
          >
            {{ item }}
          </button>
        </div>
      </div>

      <div v-if="last" class="last-block">
        <p class="last-label">最近使用</p>
        <button
          type="button"
          class="last-btn"
          :class="{ 'is-active': selected === last }"
          @click="selected = last"
        >
          <span>{{ last }}</span>
          <el-icon v-if="selected === last"><Check /></el-icon>
        </button>
      </div>
    </div>

    <template #footer>
      <div class="region-footer">
        <el-checkbox v-model="remember">记住选择，不再提示</el-checkbox>
        <div class="footer-actions">
          <el-button @click="emit('update:modelValue', false)">取消</el-button>
          <el-button type="primary" :disabled="!selected" @click="confirm">下一步</el-button>
        </div>
      </div>
    </template>
  </el-dialog>
</template>

<style scoped>
.region-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.region-tip {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.region-panel {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding: var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.panel-title {
  color: var(--primary-deep);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.region-chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
  max-height: 200px;
  overflow-y: auto;
}

.region-empty {
  width: 100%;
  margin: 0;
  padding: var(--space-5) 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
}

.region-chip {
  padding: 5px 12px;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.region-chip.is-active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.last-label {
  margin: 0 0 var(--space-2);
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.last-btn {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  padding: var(--space-3);
  color: var(--text-2);
  font-size: var(--font-size-sm);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.last-btn.is-active {
  color: var(--primary-deep);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.region-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
}

.footer-actions {
  display: flex;
  gap: var(--space-2);
}
</style>
