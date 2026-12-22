<script setup lang="ts">
import { computed, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Check, CircleClose, Document, Loading, Refresh, Upload } from '@element-plus/icons-vue'
import { contentFlowErrorText } from '@/api/content-flow'

type ItemStatus = 'queued' | 'uploading' | 'success' | 'error'

const props = withDefaults(
  defineProps<{
    accept: string
    maxSize?: number
    hint?: string
    maxFiles?: number
    concurrency?: number
    uploadOne: (file: File) => Promise<unknown>
  }>(),
  {
    maxSize: 50 * 1024 * 1024,
    hint: '',
    maxFiles: 20,
    concurrency: 3,
  },
)

const emit = defineEmits<{
  uploaded: [successCount: number]
  close: []
}>()

const inputRef = ref<HTMLInputElement | null>(null)
const files = ref<File[]>([])
const statuses = ref<ItemStatus[]>([])
const errors = ref<(string | null)[]>([])
const uploading = ref(false)
const done = ref(false)
const dragActive = ref(false)

const extensions = computed(() =>
  props.accept
    .split(',')
    .map((part) => part.trim())
    .filter((part) => part.startsWith('.'))
    .map((part) => part.slice(1).toUpperCase()),
)

const showList = computed(() => uploading.value || done.value)
const finishedCount = computed(
  () => statuses.value.filter((s) => s === 'success' || s === 'error').length,
)
const hasFailed = computed(() => done.value && statuses.value.some((s) => s === 'error'))

function sizeText(bytes: number): string {
  if (bytes >= 1024 ** 3) return `${(bytes / 1024 ** 3).toFixed(1)} GB`
  if (bytes >= 1024 ** 2) return `${Math.round(bytes / 1024 ** 2)} MB`
  return `${Math.round(bytes / 1024)} KB`
}

function pickFiles(selected: File[]): void {
  if (selected.length === 0) return
  let accepted = selected
  const oversized = accepted.filter((file) => props.maxSize > 0 && file.size > props.maxSize)
  if (oversized.length > 0) {
    ElMessage.error(
      oversized.length === 1
        ? `「${oversized[0].name}」超过最大 ${sizeText(props.maxSize)} 限制，无法上传`
        : `${oversized.length} 个文件超过最大 ${sizeText(props.maxSize)} 限制`,
    )
    accepted = accepted.filter((file) => file.size <= props.maxSize)
  }
  if (accepted.length === 0) return
  const next = [...files.value, ...accepted]
  if (next.length > props.maxFiles) {
    ElMessage.warning(`单次最多选择 ${props.maxFiles} 个文件，已截断`)
    files.value = next.slice(0, props.maxFiles)
  } else {
    files.value = next
  }
  done.value = false
  statuses.value = []
  errors.value = []
}

function onChange(event: Event): void {
  const target = event.target as HTMLInputElement
  pickFiles(Array.from(target.files ?? []))
  target.value = ''
}

function onDrop(event: DragEvent): void {
  dragActive.value = false
  pickFiles(Array.from(event.dataTransfer?.files ?? []))
}

function removeFile(index: number): void {
  if (uploading.value) return
  files.value = files.value.filter((_, i) => i !== index)
}

async function runBatch(targets: number[]): Promise<void> {
  uploading.value = true
  done.value = false
  let success = 0
  let cursor = 0
  const worker = async (): Promise<void> => {
    while (cursor < targets.length) {
      const index = targets[cursor]
      cursor += 1
      statuses.value[index] = 'uploading'
      try {
        await props.uploadOne(files.value[index])
        statuses.value[index] = 'success'
        errors.value[index] = null
        success += 1
      } catch (err) {
        statuses.value[index] = 'error'
        errors.value[index] = contentFlowErrorText(err, '上传失败')
      }
    }
  }
  await Promise.all(
    Array.from({ length: Math.min(props.concurrency, targets.length) }, () => worker()),
  )
  uploading.value = false
  done.value = true
  if (success > 0) emit('uploaded', success)
  const failed = targets.length - success
  if (failed === 0) {
    ElMessage.success(`成功上传 ${success} 个文件`)
    emit('close')
  } else if (success > 0) {
    ElMessage.error(`${success} 个成功，${failed} 个失败，可重试失败项`)
  } else {
    ElMessage.error('上传失败，请重试')
  }
}

function startAll(): void {
  if (files.value.length === 0 || uploading.value) return
  statuses.value = files.value.map(() => 'queued')
  errors.value = files.value.map(() => null)
  void runBatch(files.value.map((_, i) => i))
}

function retryFailed(): void {
  const failed = statuses.value.flatMap((status, index) => (status === 'error' ? [index] : []))
  if (failed.length === 0) return
  for (const index of failed) statuses.value[index] = 'queued'
  void runBatch(failed)
}
</script>

<template>
  <div class="batch-upload">
    <div v-if="!showList" class="upload-box">
      <div
        class="drop-zone"
        :class="{ 'is-active': dragActive }"
        role="button"
        tabindex="0"
        @click="inputRef?.click()"
        @keyup.enter="inputRef?.click()"
        @dragover.prevent="dragActive = true"
        @dragleave.prevent="dragActive = false"
        @drop.prevent="onDrop"
      >
        <input
          ref="inputRef"
          type="file"
          multiple
          :accept="accept"
          class="hidden-input"
          @change="onChange"
        />
        <span class="drop-icon"><el-icon><Upload /></el-icon></span>
        <p class="drop-title">点击选择文件，或将文件拖放到此处</p>
        <p v-if="hint" class="drop-hint">{{ hint }}</p>
        <div v-if="extensions.length > 0" class="ext-list">
          <span v-for="ext in extensions" :key="ext" class="ext-chip">{{ ext }}</span>
        </div>
        <p class="drop-meta">
          单文件最大 {{ sizeText(maxSize) }} · 最多 {{ maxFiles }} 个
        </p>
      </div>

      <ul v-if="files.length > 0" class="file-list">
        <li v-for="(file, index) in files" :key="`${file.name}-${index}`" class="file-row">
          <el-icon class="file-icon"><Document /></el-icon>
          <div class="file-main">
            <span class="file-name">{{ file.name }}</span>
            <span class="file-size">{{ sizeText(file.size) }}</span>
          </div>
          <el-button link size="small" @click="removeFile(index)">移除</el-button>
        </li>
      </ul>
    </div>

    <ul v-else class="file-list is-progress">
      <li
        v-for="(file, index) in files"
        :key="`${file.name}-${index}`"
        class="file-row"
        :class="{ 'is-error': statuses[index] === 'error' }"
      >
        <el-icon v-if="statuses[index] === 'uploading'" class="is-loading status-icon is-uploading">
          <Loading />
        </el-icon>
        <el-icon v-else-if="statuses[index] === 'success'" class="status-icon is-success">
          <Check />
        </el-icon>
        <el-icon v-else-if="statuses[index] === 'error'" class="status-icon is-error">
          <CircleClose />
        </el-icon>
        <el-icon v-else class="status-icon"><Document /></el-icon>
        <div class="file-main">
          <span class="file-name">{{ file.name }}</span>
          <span class="file-size">
            {{ statuses[index] === 'error' && errors[index] ? errors[index] : sizeText(file.size) }}
          </span>
        </div>
      </li>
    </ul>

    <div class="batch-footer">
      <template v-if="!showList">
        <el-button type="primary" :disabled="files.length === 0" @click="startAll">
          开始上传{{ files.length > 0 ? `（${files.length}）` : '' }}
        </el-button>
      </template>
      <template v-else>
        <span v-if="uploading" class="progress-text">
          <el-icon class="is-loading"><Loading /></el-icon>
          正在上传 {{ finishedCount }}/{{ files.length }}…
        </span>
        <template v-if="done">
          <el-button v-if="hasFailed" :icon="Refresh" @click="retryFailed">重试失败项</el-button>
          <el-button type="primary" @click="emit('close')">完成</el-button>
        </template>
      </template>
    </div>
  </div>
</template>

<style scoped>
.batch-upload {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.drop-zone {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-9) var(--space-6);
  text-align: center;
  cursor: pointer;
  background: var(--panel-2);
  border: 1px dashed var(--line);
  border-radius: var(--radius-sm);
  transition: border-color 0.15s ease, background 0.15s ease;
}

.drop-zone:hover,
.drop-zone.is-active {
  background: var(--primary-soft);
  border-color: var(--primary);
}

.hidden-input {
  display: none;
}

.drop-icon {
  display: grid;
  place-items: center;
  width: 46px;
  height: 46px;
  color: var(--primary);
  font-size: 22px;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.drop-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.drop-hint,
.drop-meta {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.ext-list {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: var(--space-1);
}

.ext-chip {
  padding: 1px 7px;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
}

.file-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  max-height: 46vh;
  margin: 0;
  padding: 0;
  overflow-y: auto;
  list-style: none;
}

.file-row {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-3) var(--space-4);
  background: var(--panel);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.file-row.is-error {
  border-color: var(--red);
}

.file-icon {
  flex-shrink: 0;
  color: var(--text-2);
  font-size: 16px;
}

.status-icon {
  flex-shrink: 0;
  font-size: 16px;
  color: var(--muted);
}

.status-icon.is-uploading {
  color: var(--primary);
}

.status-icon.is-success {
  color: var(--green);
}

.status-icon.is-error {
  color: var(--red);
}

.file-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.file-name {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.file-size {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.batch-footer {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: var(--space-3);
  padding-top: var(--space-3);
  border-top: 1px solid var(--line-2);
}

.progress-text {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
  color: var(--muted);
  font-size: var(--font-size-sm);
}
</style>
