<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Close, Download, Document, Loading } from '@element-plus/icons-vue'
import { contentFlowErrorText, fetchContentText } from '@/api/content-flow'
import { extOf, fileTypeLabel } from '../contentUtils'
import ContentMarkdown from './ContentMarkdown.vue'

const props = withDefaults(
  defineProps<{
    url: string
    fileName: string
    fileType?: string
    title?: string
  }>(),
  { fileType: undefined, title: undefined },
)

const emit = defineEmits<{ close: [] }>()

type Mode = 'pdf' | 'md' | 'txt' | 'csv' | 'html' | 'fallback'

const loading = ref(false)
const error = ref('')
const text = ref('')
const csvRows = ref<string[][]>([])

const ext = computed(() => (props.fileType || extOf(props.fileName)).toLowerCase().replace(/^\./, ''))
const mode = computed<Mode>(() => {
  if (ext.value === 'pdf') return 'pdf'
  if (ext.value === 'md' || ext.value === 'markdown') return 'md'
  if (ext.value === 'txt' || ext.value === 'rtf') return 'txt'
  if (ext.value === 'csv') return 'csv'
  if (ext.value === 'html' || ext.value === 'htm') return 'html'
  return 'fallback'
})
const displayTitle = computed(() => props.title || props.fileName)
const typeLabel = computed(() => fileTypeLabel(ext.value))

function parseCsv(source: string): string[][] {
  return source
    .replace(/\r\n/g, '\n')
    .split('\n')
    .filter((line) => line.trim() !== '')
    .map((line) => line.split(',').map((cell) => cell.trim().replace(/^"|"$/g, '')))
}

async function loadText(): Promise<void> {
  loading.value = true
  error.value = ''
  text.value = ''
  csvRows.value = []
  try {
    const content = await fetchContentText(props.url)
    text.value = content
    if (mode.value === 'csv') csvRows.value = parseCsv(content)
  } catch (err) {
    error.value = contentFlowErrorText(err, '文件加载失败，请检查文件是否可访问')
  } finally {
    loading.value = false
  }
}

watch(
  () => [props.url, mode.value] as const,
  () => {
    if (mode.value === 'pdf' || mode.value === 'fallback') {
      loading.value = false
      error.value = ''
      return
    }
    void loadText()
  },
  { immediate: true },
)

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') emit('close')
}

onMounted(() => {
  document.addEventListener('keydown', onKeydown)
  document.body.style.overflow = 'hidden'
})

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKeydown)
  document.body.style.overflow = ''
})
</script>

<template>
  <Teleport to="body">
    <div class="doc-overlay" @click.self="emit('close')">
      <div class="doc-dialog">
        <header class="doc-head">
          <el-icon class="doc-icon"><Document /></el-icon>
          <span class="doc-title">{{ displayTitle }}</span>
          <span class="doc-badge">{{ typeLabel }}</span>
          <a :href="url" :download="fileName" class="doc-download" @click.stop>
            <el-icon><Download /></el-icon>
            下载
          </a>
          <button type="button" class="doc-close" title="关闭" @click="emit('close')">
            <el-icon><Close /></el-icon>
          </button>
        </header>

        <div class="doc-body">
          <div v-if="mode === 'pdf'" class="doc-fill">
            <iframe :src="url" class="doc-frame" title="PDF 预览" />
          </div>

          <div v-else-if="mode === 'fallback'" class="doc-fallback">
            <el-icon class="fallback-icon"><Document /></el-icon>
            <p class="fallback-title">{{ typeLabel }} 格式暂不支持在线预览</p>
            <p class="fallback-desc">请下载后使用对应软件打开</p>
            <a :href="url" :download="fileName" class="fallback-btn">下载文件</a>
          </div>

          <div v-else-if="loading" class="doc-state">
            <el-icon class="is-loading state-spin"><Loading /></el-icon>
            <span>加载中…</span>
          </div>

          <div v-else-if="error" class="doc-state is-error">
            <el-icon class="state-icon"><Document /></el-icon>
            <span>{{ error }}</span>
          </div>

          <div v-else class="doc-scroll">
            <ContentMarkdown v-if="mode === 'md'" :content="text" />
            <iframe
              v-else-if="mode === 'html'"
              :srcdoc="text"
              sandbox="allow-same-origin"
              class="doc-frame"
              title="HTML 预览"
            />
            <table v-else-if="mode === 'csv'" class="csv-table">
              <thead v-if="csvRows.length > 0">
                <tr>
                  <th v-for="(cell, i) in csvRows[0]" :key="`h-${i}`">{{ cell }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(row, ri) in csvRows.slice(1)" :key="`r-${ri}`">
                  <td v-for="(cell, ci) in row" :key="`c-${ci}`">{{ cell }}</td>
                </tr>
              </tbody>
            </table>
            <pre v-else class="doc-pre">{{ text }}</pre>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.doc-overlay {
  position: fixed;
  inset: 0;
  z-index: 2000;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--space-5);
  background: color-mix(in srgb, var(--scrim) 72%, transparent);
}

.doc-dialog {
  display: flex;
  flex-direction: column;
  width: 100%;
  max-width: 1040px;
  height: 86vh;
  overflow: hidden;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
  box-shadow: var(--shadow-modal);
}

.doc-head {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  flex-shrink: 0;
  padding: var(--space-4) var(--space-5);
  border-bottom: 1px solid var(--line-2);
}

.doc-icon {
  color: var(--primary);
  font-size: 18px;
}

.doc-title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.doc-badge {
  flex-shrink: 0;
  padding: 1px 8px;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

.doc-download {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  flex-shrink: 0;
  padding: 5px 10px;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  text-decoration: none;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-btn);
}

.doc-download:hover {
  color: var(--primary-deep);
  border-color: var(--primary);
}

.doc-close {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 30px;
  height: 30px;
  color: var(--text-2);
  font-size: 16px;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-btn);
  cursor: pointer;
}

.doc-close:hover {
  color: var(--red);
  border-color: var(--red);
}

.doc-body {
  display: flex;
  flex: 1;
  min-height: 0;
  overflow: hidden;
}

.doc-fill,
.doc-frame {
  width: 100%;
  height: 100%;
  border: 0;
}

.doc-frame {
  flex: 1;
  min-height: 0;
}

.doc-scroll {
  flex: 1;
  padding: var(--space-6) var(--space-8);
  overflow-y: auto;
  background: var(--panel);
}

.doc-pre {
  margin: 0;
  padding: var(--space-5);
  color: var(--text-2);
  font-family: var(--mono);
  font-size: var(--font-size-sm);
  line-height: 1.7;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.csv-table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--font-size-sm);
}

.csv-table th,
.csv-table td {
  padding: 7px 10px;
  text-align: left;
  border: 1px solid var(--line);
}

.csv-table th {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  background: var(--panel-2);
}

.csv-table td {
  color: var(--text-2);
}

.doc-state {
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-3);
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.doc-state.is-error {
  color: var(--red);
}

.state-spin {
  color: var(--primary);
  font-size: 30px;
}

.state-icon {
  font-size: 40px;
  opacity: 0.5;
}

.doc-fallback {
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-3);
  padding: var(--space-8);
}

.fallback-icon {
  color: var(--muted);
  font-size: 52px;
  opacity: 0.5;
}

.fallback-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.fallback-desc {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.fallback-btn {
  display: inline-flex;
  align-items: center;
  padding: 7px 16px;
  color: var(--on-primary);
  font-size: var(--font-size-sm);
  text-decoration: none;
  background: var(--primary);
  border-radius: var(--radius-btn);
}
</style>
