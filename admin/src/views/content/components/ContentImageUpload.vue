<script setup lang="ts">
import { computed, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Delete, Picture, Upload } from '@element-plus/icons-vue'
import { contentFlowErrorText, uploadContentImage } from '@/api/content-flow'

const props = withDefaults(
  defineProps<{
    modelValue: string | null
    disabled?: boolean
    maxSize?: number
    height?: number
  }>(),
  { disabled: false, maxSize: 5 * 1024 * 1024, height: 160 },
)

const emit = defineEmits<{
  'update:modelValue': [value: string | null]
}>()

const inputRef = ref<HTMLInputElement | null>(null)
const uploading = ref(false)
const error = ref('')
const dragActive = ref(false)
const blobPreview = ref<string | null>(null)

const displayUrl = computed(() => blobPreview.value ?? props.modelValue ?? null)

function sizeText(bytes: number): string {
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

function openPicker(): void {
  if (props.disabled || uploading.value) return
  inputRef.value?.click()
}

async function handleFile(file: File): Promise<void> {
  error.value = ''
  if (!file.type.startsWith('image/')) {
    error.value = '请选择图片文件'
    return
  }
  if (file.size > props.maxSize) {
    error.value = `图片大小不能超过 ${sizeText(props.maxSize)}`
    return
  }
  if (blobPreview.value) URL.revokeObjectURL(blobPreview.value)
  blobPreview.value = URL.createObjectURL(file)
  uploading.value = true
  try {
    const result = await uploadContentImage(file)
    if (blobPreview.value) {
      URL.revokeObjectURL(blobPreview.value)
      blobPreview.value = null
    }
    emit('update:modelValue', result.url)
  } catch (err) {
    error.value = contentFlowErrorText(err, '上传失败，请重试')
    if (blobPreview.value) {
      URL.revokeObjectURL(blobPreview.value)
      blobPreview.value = null
    }
  } finally {
    uploading.value = false
  }
}

function onChange(event: Event): void {
  const target = event.target as HTMLInputElement
  const file = target.files?.[0]
  if (file) void handleFile(file)
  target.value = ''
}

function onDrop(event: DragEvent): void {
  dragActive.value = false
  if (props.disabled || uploading.value) return
  const file = event.dataTransfer?.files?.[0]
  if (file) void handleFile(file)
}

function handleRemove(): void {
  error.value = ''
  if (blobPreview.value) {
    URL.revokeObjectURL(blobPreview.value)
    blobPreview.value = null
  }
  emit('update:modelValue', null)
}
</script>

<template>
  <div class="image-upload">
    <div class="upload-row">
      <div
        class="drop-zone"
        :class="{ 'is-active': dragActive, 'is-disabled': disabled || uploading }"
        :style="{ minHeight: `${height}px` }"
        role="button"
        tabindex="0"
        @click="openPicker"
        @keyup.enter="openPicker"
        @dragover.prevent="dragActive = true"
        @dragleave.prevent="dragActive = false"
        @drop.prevent="onDrop"
      >
        <input
          ref="inputRef"
          type="file"
          accept="image/png,image/jpeg,image/gif,image/webp,image/svg+xml"
          class="hidden-input"
          @change="onChange"
        />
        <div v-if="uploading" class="upload-state">
          <el-icon class="is-loading state-icon"><Upload /></el-icon>
          <span>上传中…</span>
        </div>
        <div v-else-if="displayUrl" class="preview-wrap">
          <img :src="displayUrl" alt="预览图" class="preview-img" />
          <span v-if="!disabled" class="preview-mask">点击更换</span>
        </div>
        <div v-else class="upload-state">
          <el-icon class="state-icon"><Picture /></el-icon>
          <span>点击或拖拽上传图片</span>
          <span class="state-hint">支持 PNG / JPG / GIF / WebP / SVG，最大 {{ sizeText(maxSize) }}</span>
        </div>
      </div>
      <el-button
        v-if="displayUrl && !uploading"
        type="danger"
        plain
        size="small"
        :icon="Delete"
        :disabled="disabled"
        @click="handleRemove"
      >
        移除
      </el-button>
    </div>
    <p v-if="error" class="upload-error" role="alert">{{ error }}</p>
  </div>
</template>

<style scoped>
.image-upload {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  width: 100%;
}

.upload-row {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
}

.drop-zone {
  position: relative;
  display: flex;
  flex: 1;
  align-items: center;
  justify-content: center;
  min-width: 0;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px dashed var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
  transition: border-color 0.15s ease, background 0.15s ease;
}

.drop-zone:hover,
.drop-zone.is-active {
  background: var(--primary-soft);
  border-color: var(--primary);
}

.drop-zone.is-disabled {
  cursor: default;
  opacity: 0.7;
}

.hidden-input {
  display: none;
}

.upload-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-7) var(--space-5);
  color: var(--text-2);
  font-size: var(--font-size-sm);
  text-align: center;
}

.state-icon {
  color: var(--primary);
  font-size: 26px;
}

.state-hint {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.preview-wrap {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 100%;
  min-height: inherit;
}

.preview-img {
  display: block;
  max-width: 100%;
  max-height: 220px;
  object-fit: contain;
}

.preview-mask {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--on-primary);
  font-size: var(--font-size-sm);
  background: color-mix(in srgb, var(--scrim) 55%, transparent);
  opacity: 0;
  transition: opacity 0.15s ease;
}

.drop-zone:hover .preview-mask {
  opacity: 1;
}

.upload-error {
  margin: 0;
  color: var(--red);
  font-size: var(--font-size-xs);
}
</style>
