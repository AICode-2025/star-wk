<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage } from 'element-plus'
import {
  ChatLineSquare,
  CirclePlus,
  Refresh,
  Upload,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  listFeedbacks,
  submitFeedback,
  uploadContentImage,
  type FeedbackCategory,
  type FeedbackItem,
} from '@/api/content-flow'
import { FEEDBACK_CATEGORY_LABEL } from './contentUtils'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'

const MAX_IMAGE_SIZE = 5 * 1024 * 1024
const MAX_IMAGES = 9
const ALLOWED_IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif']

const categories: { value: FeedbackCategory; label: string }[] = [
  { value: 'suggestion', label: '功能建议' },
  { value: 'bug', label: '问题反馈' },
  { value: 'other', label: '其他' },
]

const category = ref<FeedbackCategory>('suggestion')
const content = ref('')
const contact = ref('')
const images = ref<string[]>([])
const uploading = ref(false)
const submitting = ref(false)
const fileInput = ref<HTMLInputElement | null>(null)

const history = ref<FeedbackItem[]>([])
const historyLoading = ref(true)
const historyError = ref('')

const preview = ref<{ items: MediaPreviewItem[]; startIndex: number } | null>(null)

const pasteKey = computed(() => {
  const platform = typeof navigator !== 'undefined' ? navigator.platform || navigator.userAgent : ''
  return /Mac|iPhone|iPad|iPod/i.test(platform) ? 'Command + V' : 'Ctrl + V'
})

async function loadHistory(): Promise<void> {
  historyLoading.value = true
  historyError.value = ''
  try {
    const res = await listFeedbacks(1, 20)
    history.value = res.items ?? []
  } catch (err) {
    historyError.value = contentFlowErrorText(err, '加载反馈记录失败')
  } finally {
    historyLoading.value = false
  }
}

async function uploadFiles(files: File[]): Promise<void> {
  const imgs = files.filter((f) => f.type.startsWith('image/'))
  if (imgs.length === 0) return
  const room = MAX_IMAGES - images.value.length
  if (room <= 0) {
    ElMessage.error(`最多上传 ${MAX_IMAGES} 张图片`)
    return
  }
  const accepted: File[] = []
  for (const f of imgs.slice(0, room)) {
    if (!ALLOWED_IMAGE_TYPES.includes(f.type)) {
      ElMessage.error('仅支持 PNG / JPG / WebP / GIF 图片')
      continue
    }
    if (f.size > MAX_IMAGE_SIZE) {
      ElMessage.error('单张图片不能超过 5MB')
      continue
    }
    accepted.push(f)
  }
  if (accepted.length === 0) return
  uploading.value = true
  try {
    for (const f of accepted) {
      const res = await uploadContentImage(f)
      if (images.value.length < MAX_IMAGES) images.value = [...images.value, res.url]
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '图片上传失败'))
  } finally {
    uploading.value = false
  }
}

function handlePaste(event: ClipboardEvent): void {
  const items = event.clipboardData?.items
  if (!items) return
  const files: File[] = []
  for (let i = 0; i < items.length; i += 1) {
    const item = items[i]
    if (item.type.startsWith('image/')) {
      const f = item.getAsFile()
      if (f) files.push(f)
    }
  }
  if (files.length > 0) {
    event.preventDefault()
    void uploadFiles(files)
  }
}

function handleFilePick(event: Event): void {
  const input = event.target as HTMLInputElement
  const files = Array.from(input.files ?? [])
  if (files.length > 0) void uploadFiles(files)
  input.value = ''
}

function removeImage(index: number): void {
  images.value = images.value.filter((_, i) => i !== index)
}

function openPreview(urls: string[], index: number): void {
  preview.value = {
    items: urls.map((url) => ({ url, type: 'image' as const })),
    startIndex: index,
  }
}

async function handleSubmit(): Promise<void> {
  if (!content.value.trim()) {
    ElMessage.error('请填写反馈内容')
    return
  }
  submitting.value = true
  try {
    await submitFeedback({
      category: category.value,
      content: content.value.trim(),
      images: images.value,
      contact: contact.value.trim() || undefined,
    })
    ElMessage.success('感谢您的反馈，我们会尽快处理！')
    content.value = ''
    contact.value = ''
    images.value = []
    category.value = 'suggestion'
    await loadHistory()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '提交失败'))
  } finally {
    submitting.value = false
  }
}

function formatDate(value: string | null): string {
  if (!value) return '-'
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? value : d.toLocaleString()
}

onMounted(() => {
  void loadHistory()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>意见反馈</h1>
        <p class="sub">功能建议、问题反馈都可以告诉我们，可上传截图（支持 {{ pasteKey }} 粘贴）</p>
      </div>
    </header>

    <div class="card form-card" @paste="handlePaste">
      <div class="field">
        <label class="field-label">反馈类型</label>
        <div class="category-row">
          <button
            v-for="c in categories"
            :key="c.value"
            type="button"
            class="category-btn"
            :class="{ 'is-active': category === c.value }"
            @click="category = c.value"
          >
            {{ c.label }}
          </button>
        </div>
      </div>

      <div class="field">
        <label class="field-label">反馈内容 <span class="required-mark">*</span></label>
        <el-input
          v-model="content"
          type="textarea"
          :rows="6"
          maxlength="5000"
          placeholder="请详细描述您遇到的问题或建议，可直接粘贴截图…"
        />
        <p class="char-count">{{ content.length }}/5000</p>
      </div>

      <div class="field">
        <label class="field-label">
          截图
          <span class="field-hint">可选，最多 {{ MAX_IMAGES }} 张</span>
        </label>
        <div class="image-row">
          <div v-for="(url, idx) in images" :key="`${url}-${idx}`" class="image-cell">
            <img :src="url" alt="" class="image-thumb" @click="openPreview(images, idx)" />
            <button type="button" class="image-remove" @click="removeImage(idx)">×</button>
          </div>
          <button
            v-if="images.length < MAX_IMAGES"
            type="button"
            class="image-add"
            :disabled="uploading"
            @click="fileInput?.click()"
          >
            <el-icon :class="{ 'is-loading': uploading }">
              <Upload v-if="uploading" />
              <CirclePlus v-else />
            </el-icon>
            <span>添加</span>
          </button>
          <input
            ref="fileInput"
            type="file"
            accept="image/*"
            multiple
            class="hidden-input"
            @change="handleFilePick"
          />
        </div>
      </div>

      <div class="field">
        <label class="field-label">联系方式（可选）</label>
        <el-input v-model="contact" placeholder="留下手机号 / 微信 / 邮箱，方便我们与您联系" maxlength="255" />
      </div>

      <div class="form-actions">
        <el-button type="primary" :loading="submitting" @click="handleSubmit">提交反馈</el-button>
      </div>
    </div>

    <div class="card history-card">
      <div class="history-head">
        <div>
          <h2 class="content-section-title">我的反馈</h2>
          <p class="content-muted">查看提交记录与处理进度</p>
        </div>
        <el-button size="small" :icon="Refresh" :loading="historyLoading" @click="loadHistory">刷新</el-button>
      </div>

      <div v-if="historyLoading" class="content-state">
        <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
        <span>加载中…</span>
      </div>
      <div v-else-if="historyError" class="content-state is-error">
        <span>{{ historyError }}</span>
        <el-button :icon="Refresh" @click="loadHistory">重试</el-button>
      </div>
      <div v-else-if="history.length === 0" class="content-state">
        <el-icon class="content-state-icon"><ChatLineSquare /></el-icon>
        <span>还没有提交过反馈</span>
      </div>
      <ul v-else class="history-list">
        <li v-for="fb in history" :key="fb.id" class="history-item">
          <div class="history-top">
            <span class="content-badge tone-sky">{{ FEEDBACK_CATEGORY_LABEL[fb.category] ?? fb.category }}</span>
            <p class="history-content">{{ fb.content }}</p>
            <span class="content-badge" :class="fb.status === 'resolved' ? 'tone-emerald' : 'tone-amber'">
              {{ fb.status === 'resolved' ? '已处理' : '待处理' }}
            </span>
          </div>
          <div v-if="fb.images && fb.images.length > 0" class="history-images">
            <button
              v-for="(url, i) in fb.images"
              :key="`${url}-${i}`"
              type="button"
              class="history-image-btn"
              @click="openPreview(fb.images ?? [], i)"
            >
              <img :src="url" alt="" class="history-image" />
            </button>
          </div>
          <div v-if="fb.reply" class="history-reply">
            <span class="reply-label">官方回复：</span>{{ fb.reply }}
          </div>
          <p class="content-muted history-date">{{ formatDate(fb.created_at) }}</p>
        </li>
      </ul>
    </div>

    <ContentMediaPreview
      v-if="preview"
      :items="preview.items"
      :start-index="preview.startIndex"
      @close="preview = null"
    />
  </section>
</template>

<style scoped>
.form-card,
.history-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  padding: var(--space-5);
}

.field {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.field-hint {
  margin-left: var(--space-1);
  color: var(--muted);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-regular);
}

.required-mark {
  color: var(--red);
}

.char-count {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  text-align: right;
}

.category-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.category-btn {
  padding: 7px 14px;
  color: var(--muted);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-medium);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.category-btn.is-active {
  color: var(--primary-deep);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.image-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.image-cell {
  position: relative;
  width: 96px;
  height: 96px;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.image-thumb {
  width: 100%;
  height: 100%;
  object-fit: cover;
  cursor: pointer;
}

.image-remove {
  position: absolute;
  top: 4px;
  right: 4px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  color: var(--on-primary);
  font-size: 14px;
  line-height: 1;
  background: var(--scrim);
  border: 0;
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.image-add {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-1);
  width: 96px;
  height: 96px;
  color: var(--muted);
  font-size: var(--font-size-xs);
  background: var(--panel);
  border: 1px dashed var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.image-add:hover:not(:disabled) {
  color: var(--primary);
  border-color: var(--primary);
}

.image-add:disabled {
  cursor: not-allowed;
  opacity: 0.6;
}

.hidden-input {
  display: none;
}

.form-actions {
  display: flex;
  justify-content: flex-end;
}

.history-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-3);
}

.history-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.history-item {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.history-top {
  display: flex;
  align-items: flex-start;
  gap: var(--space-2);
}

.history-content {
  flex: 1;
  min-width: 0;
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  white-space: pre-wrap;
  word-break: break-word;
}

.history-images {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.history-image-btn {
  width: 56px;
  height: 56px;
  overflow: hidden;
  padding: 0;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.history-image {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.history-reply {
  padding: var(--space-2) var(--space-3);
  color: var(--text-2);
  font-size: var(--font-size-sm);
  background: var(--primary-soft);
  border-radius: var(--radius-sm);
  white-space: pre-wrap;
}

.reply-label {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
}

.history-date {
  margin: 0;
}
</style>
