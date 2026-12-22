<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { ArrowDown, ArrowUp, Delete, Headset, Refresh, Upload, View } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  deleteAudioAsset,
  listAudios,
  uploadAudioAsset,
  type AudioItem,
} from '@/api/content-flow'
import ContentBatchUpload from './components/ContentBatchUpload.vue'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'
import { formatContentBytes, formatContentDuration } from './contentUtils'

const pageSize = 12
const items = ref<AudioItem[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const uploadOpen = ref(false)
const preview = ref<{ items: MediaPreviewItem[]; startIndex: number } | null>(null)
const actionId = ref('')
const expanded = ref<Record<string, boolean>>({})

const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize)))

const statusMeta: Record<string, { label: string; tone: string }> = {
  completed: { label: '已转写', tone: 'tone-emerald' },
  processing: { label: '转写中', tone: 'tone-sky' },
  failed: { label: '转写失败', tone: 'tone-rose' },
  pending: { label: '待处理', tone: 'tone-amber' },
}

function statusOf(status: string): { label: string; tone: string } {
  return statusMeta[status] ?? { label: status, tone: 'tone-muted' }
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const res = await listAudios({ page: page.value, page_size: pageSize })
    items.value = res.items
    total.value = res.total
    loaded.value = true
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载音频库失败')
  } finally {
    loading.value = false
  }
}

function changePage(next: number): void {
  page.value = next
  void load()
}

function openPreview(_item: AudioItem, index: number): void {
  preview.value = {
    items: items.value.map((audio) => ({
      url: audio.file_path,
      type: 'audio',
      label: audio.title || audio.file_name || '音频',
    })),
    startIndex: index,
  }
}

function toggleTranscript(id: string): void {
  expanded.value = { ...expanded.value, [id]: !expanded.value[id] }
}

async function handleDelete(item: AudioItem): Promise<void> {
  if (actionId.value) return
  try {
    await ElMessageBox.confirm(
      `确定删除音频「${item.title || item.file_name || item.id}」吗？删除后无法恢复。`,
      '删除音频',
      { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  actionId.value = item.id
  try {
    await deleteAudioAsset(item.id)
    ElMessage.success('音频已删除')
    if (items.value.length === 1 && page.value > 1) page.value -= 1
    await load()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败，请稍后重试'))
  } finally {
    actionId.value = ''
  }
}

function onUploadClose(): void {
  uploadOpen.value = false
  void load()
}

onMounted(() => {
  void load()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>音频库</h1>
        <p class="sub">管理上传的音频素材，自动转写文本并可用于内容生成与检索</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
        <el-button type="primary" :icon="Upload" @click="uploadOpen = true">上传音频</el-button>
      </div>
    </header>

    <div class="filter-bar">
      <span class="content-muted">共 {{ total }} 个音频</span>
    </div>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load">重试</el-button>
      </template>
    </el-alert>

    <div v-if="loading && !loaded" class="card list-loading">
      <el-skeleton :rows="6" animated />
    </div>

    <div v-else-if="!error && items.length === 0" class="card">
      <div class="content-state">
        <el-empty description="音频库暂无音频，点击右上角上传" :image-size="80">
          <el-button type="primary" :icon="Upload" @click="uploadOpen = true">上传音频</el-button>
        </el-empty>
      </div>
    </div>

    <template v-else>
      <div class="audio-list">
        <article v-for="(item, index) in items" :key="item.id" class="content-card audio-card">
          <div class="audio-main">
            <span class="audio-icon"><el-icon><Headset /></el-icon></span>
            <div class="audio-info">
              <div class="audio-title-row">
                <h3 class="audio-title">{{ item.title || item.file_name || '未命名音频' }}</h3>
                <span class="content-badge" :class="statusOf(item.status).tone">{{ statusOf(item.status).label }}</span>
                <span v-if="item.language" class="content-tag">{{ item.language }}</span>
              </div>
              <p class="audio-meta">
                <span v-if="item.duration">{{ formatContentDuration(item.duration) }}</span>
                <span v-if="item.file_size">{{ formatContentBytes(item.file_size) }}</span>
                <span>{{ item.created_at }}</span>
              </p>
            </div>
            <div class="audio-actions">
              <el-button size="small" :icon="View" @click="openPreview(item, index)">播放</el-button>
              <el-button
                size="small"
                type="danger"
                plain
                :icon="Delete"
                :loading="actionId === item.id"
                @click="handleDelete(item)"
              />
            </div>
          </div>

          <p v-if="item.error_message" class="audio-error">{{ item.error_message }}</p>

          <div v-if="item.transcript" class="transcript-block">
            <div class="transcript-head">
              <span class="transcript-label">转写文本</span>
              <button type="button" class="expand-btn" @click="toggleTranscript(item.id)">
                <el-icon><component :is="expanded[item.id] ? ArrowUp : ArrowDown" /></el-icon>
                {{ expanded[item.id] ? '收起' : '展开' }}
              </button>
            </div>
            <p class="transcript-text" :class="{ 'is-expanded': expanded[item.id] }">{{ item.transcript }}</p>
          </div>
          <p v-else-if="item.status === 'processing' || item.status === 'pending'" class="content-muted transcript-pending">
            音频正在转写中，完成后将自动展示转写文本。
          </p>
        </article>
      </div>

      <div v-if="pages > 1" class="card pager">
        <span>第 {{ page }} / {{ pages }} 页 · 共 {{ total }} 条</span>
        <el-pagination
          :current-page="page"
          :page-size="pageSize"
          :total="total"
          layout="prev, pager, next"
          background
          small
          @current-change="changePage"
        />
      </div>
    </template>

    <el-dialog v-model="uploadOpen" title="上传音频" width="600px" destroy-on-close>
      <ContentBatchUpload
        accept="audio/mpeg,audio/wav,audio/x-wav,audio/mp4,audio/m4a,audio/ogg,audio/webm,audio/flac"
        hint="支持 MP3 / WAV / M4A / OGG / FLAC，上传后自动转写文本"
        :max-files="10"
        :max-size="200 * 1024 * 1024"
        :concurrency="2"
        :upload-one="(file: File) => uploadAudioAsset(file)"
        @uploaded="onUploadClose"
        @close="onUploadClose"
      />
    </el-dialog>

    <ContentMediaPreview
      v-if="preview"
      :items="preview.items"
      :start-index="preview.startIndex"
      @close="preview = null"
    />
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.filter-bar {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.list-loading {
  padding: var(--space-6);
}

.audio-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.audio-card {
  gap: var(--space-3);
  padding: var(--space-4) var(--space-5);
}

.audio-main {
  display: flex;
  align-items: center;
  gap: var(--space-4);
}

.audio-icon {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 42px;
  height: 42px;
  color: var(--primary-deep);
  font-size: 19px;
  background: var(--primary-soft);
  border-radius: var(--radius-md);
}

.audio-info {
  flex: 1;
  min-width: 0;
}

.audio-title-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.audio-title {
  margin: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.audio-meta {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-3);
  margin: 4px 0 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.audio-actions {
  display: flex;
  flex-shrink: 0;
  gap: var(--space-2);
}

.audio-error {
  margin: 0;
  padding: var(--space-2) var(--space-3);
  color: var(--red);
  font-size: var(--font-size-xs);
  background: var(--red-soft);
  border-radius: var(--radius-sm);
}

.transcript-block {
  padding: var(--space-3) var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.transcript-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: var(--space-2);
}

.transcript-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.expand-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 0;
  color: var(--primary-deep);
  font-size: var(--font-size-xs);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.transcript-text {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  line-height: 1.7;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.transcript-text.is-expanded {
  display: block;
}

.transcript-pending {
  margin: 0;
  padding: var(--space-2) 0;
}

@media (max-width: 700px) {
  .audio-main {
    flex-wrap: wrap;
  }
  .audio-actions {
    width: 100%;
    justify-content: flex-end;
  }
}
</style>
