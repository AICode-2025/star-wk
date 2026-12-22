<script setup lang="ts">
import { ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Delete, Picture, Plus } from '@element-plus/icons-vue'
import { contentFlowErrorText, uploadContentImage } from '@/api/content-flow'
import type { RefImage } from '../genConfig'
import ContentImageLibraryPicker from './ContentImageLibraryPicker.vue'

const props = withDefaults(
  defineProps<{
    modelValue: RefImage[]
    max?: number
    library?: boolean
  }>(),
  { max: 4, library: true },
)

const emit = defineEmits<{
  'update:modelValue': [value: RefImage[]]
}>()

const inputRef = ref<HTMLInputElement | null>(null)
const uploading = ref(false)
const pickerOpen = ref(false)

function openPicker(): void {
  if (props.modelValue.length >= props.max) {
    ElMessage.warning(`最多添加 ${props.max} 张图片`)
    return
  }
  inputRef.value?.click()
}

async function onChange(event: Event): Promise<void> {
  const target = event.target as HTMLInputElement
  const files = Array.from(target.files ?? [])
  target.value = ''
  if (files.length === 0) return
  const remain = Math.max(0, props.max - props.modelValue.length)
  const accepted = files.slice(0, remain)
  if (accepted.length === 0) return
  uploading.value = true
  const added: RefImage[] = []
  try {
    for (const file of accepted) {
      try {
        const result = await uploadContentImage(file)
        added.push({ key: `up:${result.url}`, url: result.url, previewUrl: result.url })
      } catch (err) {
        ElMessage.error(contentFlowErrorText(err, '图片上传失败'))
      }
    }
    if (added.length > 0) emit('update:modelValue', [...props.modelValue, ...added])
  } finally {
    uploading.value = false
  }
}

function handleLibrarySelect(urls: string[]): void {
  const remain = Math.max(0, props.max - props.modelValue.length)
  const added = urls.slice(0, remain).map((url) => ({
    key: `lib:${url}`,
    url,
    previewUrl: url,
  }))
  if (added.length > 0) emit('update:modelValue', [...props.modelValue, ...added])
}

function remove(index: number): void {
  emit(
    'update:modelValue',
    props.modelValue.filter((_, i) => i !== index),
  )
}
</script>

<template>
  <div class="ref-images">
    <div class="ref-grid">
      <div v-for="(item, index) in modelValue" :key="item.key || index" class="ref-item">
        <img :src="item.previewUrl" alt="参考图" class="ref-img" />
        <button type="button" class="ref-remove" title="移除" @click="remove(index)">
          <el-icon><Delete /></el-icon>
        </button>
      </div>
      <button
        v-if="modelValue.length < max"
        type="button"
        class="ref-add"
        :disabled="uploading"
        @click="openPicker"
      >
        <el-icon class="add-icon"><Plus /></el-icon>
        <span>{{ uploading ? '上传中…' : '上传参考图' }}</span>
      </button>
    </div>
    <div v-if="library && modelValue.length < max" class="ref-actions">
      <el-button link type="primary" size="small" :icon="Picture" @click="pickerOpen = true">
        从图片库选择
      </el-button>
      <span class="ref-hint">已选 {{ modelValue.length }} / {{ max }}</span>
    </div>
    <input
      ref="inputRef"
      type="file"
      accept="image/png,image/jpeg,image/webp,image/gif"
      multiple
      class="hidden-input"
      @change="onChange"
    />
    <ContentImageLibraryPicker v-model="pickerOpen" multiple @select="handleLibrarySelect" />
  </div>
</template>

<style scoped>
.ref-images {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.ref-grid {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.ref-item {
  position: relative;
  width: 78px;
  height: 78px;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.ref-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.ref-remove {
  position: absolute;
  top: 2px;
  right: 2px;
  display: grid;
  place-items: center;
  width: 20px;
  height: 20px;
  color: var(--on-primary);
  font-size: 11px;
  background: color-mix(in srgb, var(--red) 82%, transparent);
  border: 0;
  border-radius: 50%;
  cursor: pointer;
}

.ref-add {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 4px;
  width: 78px;
  height: 78px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  background: var(--panel-2);
  border: 1px dashed var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.ref-add:hover:not(:disabled) {
  color: var(--primary-deep);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.add-icon {
  font-size: 16px;
}

.ref-actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.ref-hint {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.hidden-input {
  display: none;
}
</style>
