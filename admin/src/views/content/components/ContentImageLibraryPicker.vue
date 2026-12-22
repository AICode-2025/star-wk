<script setup lang="ts">
import { ref, watch } from 'vue'
import { Picture, Refresh } from '@element-plus/icons-vue'
import { contentFlowErrorText, listImages, type ImageItem } from '@/api/content-flow'
import ListErrorBar from '@/components/ListErrorBar.vue'

const props = withDefaults(
  defineProps<{
    modelValue: boolean
    multiple?: boolean
  }>(),
  { multiple: false },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  select: [urls: string[]]
}>()

const loading = ref(false)
const error = ref('')
const items = ref<ImageItem[]>([])
const page = ref(1)
const total = ref(0)
const pageSize = 24
const selected = ref<string[]>([])

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const res = await listImages({ page: page.value, page_size: pageSize })
    items.value = res.items.filter((item) => item.status === 'completed')
    total.value = res.total
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载图片库失败')
  } finally {
    loading.value = false
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) {
      page.value = 1
      selected.value = []
      void load()
    }
  },
)

function toggle(url: string): void {
  if (!props.multiple) {
    selected.value = [url]
    return
  }
  selected.value = selected.value.includes(url)
    ? selected.value.filter((item) => item !== url)
    : [...selected.value, url]
}

function confirm(): void {
  if (selected.value.length === 0) return
  emit('select', [...selected.value])
  emit('update:modelValue', false)
}

function changePage(next: number): void {
  page.value = next
  void load()
}
</script>

<template>
  <el-dialog
    :model-value="modelValue"
    title="从图片库选择"
    width="820px"
    destroy-on-close
    @update:model-value="emit('update:modelValue', $event)"
  >
    <ListErrorBar v-if="error" :message="error" :loading="loading" @retry="load" />
    <div v-loading="loading" class="picker-body">
      <div v-if="!loading && !error && items.length === 0" class="picker-empty">
        <el-empty description="图片库暂无可用图片" :image-size="70" />
      </div>
      <div v-else class="image-grid">
        <button
          v-for="item in items"
          :key="item.id"
          type="button"
          class="image-card"
          :class="{ 'is-active': selected.includes(item.file_path) }"
          @click="toggle(item.file_path)"
        >
          <img :src="item.thumbnail_path || item.file_path" :alt="item.title || item.file_name || ''" class="image-thumb" />
          <span class="image-name">{{ item.title || item.file_name || '未命名图片' }}</span>
        </button>
      </div>
    </div>
    <template #footer>
      <div class="picker-footer">
        <el-pagination
          v-if="total > pageSize"
          :current-page="page"
          :page-size="pageSize"
          :total="total"
          layout="prev, pager, next"
          small
          background
          @current-change="changePage"
        />
        <div class="footer-actions">
          <span v-if="multiple" class="selected-count">已选 {{ selected.length }} 张</span>
          <el-button @click="emit('update:modelValue', false)">取消</el-button>
          <el-button type="primary" :disabled="selected.length === 0" :icon="Refresh" @click="confirm">
            确认选择
          </el-button>
        </div>
      </div>
    </template>
  </el-dialog>
</template>

<style scoped>
.picker-body {
  min-height: 200px;
  max-height: 56vh;
  overflow-y: auto;
}

.image-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-3);
}

.image-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  padding: var(--space-2);
  text-align: left;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.image-card:hover,
.image-card.is-active {
  background: var(--primary-soft);
  border-color: var(--primary);
}

.image-thumb {
  width: 100%;
  height: 96px;
  object-fit: cover;
  border-radius: var(--radius-md);
  background: var(--panel-2);
}

.image-name {
  overflow: hidden;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.picker-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
}

.footer-actions {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  margin-left: auto;
}

.selected-count {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.picker-empty {
  display: grid;
  place-items: center;
  min-height: 200px;
}

@media (max-width: 900px) {
  .image-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
