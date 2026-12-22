<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Delete, Refresh, Upload, VideoCamera, View } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  deleteVideoAsset,
  listVideos,
  uploadVideoAsset,
  type VideoItem,
} from '@/api/content-flow'
import ContentBatchUpload from './components/ContentBatchUpload.vue'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'
import { formatContentBytes, formatContentDuration } from './contentUtils'

const pageSize = 16
const items = ref<VideoItem[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const uploadOpen = ref(false)
const preview = ref<{ items: MediaPreviewItem[]; startIndex: number } | null>(null)
const actionId = ref('')

const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize)))

const statusMeta: Record<string, { label: string; tone: string }> = {
  completed: { label: '可用', tone: 'tone-emerald' },
  processing: { label: '处理中', tone: 'tone-sky' },
  failed: { label: '处理失败', tone: 'tone-rose' },
  pending: { label: '待处理', tone: 'tone-amber' },
}

function statusOf(status: string): { label: string; tone: string } {
  return statusMeta[status] ?? { label: status, tone: 'tone-muted' }
}

function sourceLabel(source: string): string {
  const map: Record<string, string> = {
    generated: 'AI 生成',
    uploaded: '上传',
  }
  return map[source] ?? source
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const res = await listVideos({ page: page.value, page_size: pageSize })
    items.value = res.items
    total.value = res.total
    loaded.value = true
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载视频库失败')
  } finally {
    loading.value = false
  }
}

function changePage(next: number): void {
  page.value = next
  void load()
}

function openPreview(_item: VideoItem, index: number): void {
  preview.value = {
    items: items.value.map((video) => ({
      url: video.file_path,
      type: 'video',
      label: video.title || video.file_name || '视频',
      coverUrl: video.cover_path ?? undefined,
    })),
    startIndex: index,
  }
}

async function handleDelete(item: VideoItem): Promise<void> {
  if (actionId.value) return
  try {
    await ElMessageBox.confirm(
      `确定删除视频「${item.title || item.file_name || item.id}」吗？删除后无法恢复。`,
      '删除视频',
      { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  actionId.value = item.id
  try {
    await deleteVideoAsset(item.id)
    ElMessage.success('视频已删除')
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

watch(items, () => {
  /* 列表变化时保持预览数据最新 */
})

onMounted(() => {
  void load()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>视频库</h1>
        <p class="sub">管理 AI 生成与上传的视频素材，支持在线预览与复用</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
        <el-button type="primary" :icon="Upload" @click="uploadOpen = true">上传视频</el-button>
      </div>
    </header>

    <div class="filter-bar">
      <span class="content-muted">共 {{ total }} 个视频</span>
    </div>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load">重试</el-button>
      </template>
    </el-alert>

    <div v-if="loading && !loaded" class="video-grid">
      <div v-for="i in 6" :key="i" class="card skeleton-card">
        <el-skeleton :rows="5" animated />
      </div>
    </div>

    <div v-else-if="!error && items.length === 0" class="card">
      <div class="content-state">
        <el-empty description="视频库暂无视频，点击右上角上传" :image-size="80">
          <el-button type="primary" :icon="Upload" @click="uploadOpen = true">上传视频</el-button>
        </el-empty>
      </div>
    </div>

    <template v-else>
      <div class="video-grid">
        <article v-for="(item, index) in items" :key="item.id" class="content-card is-hover video-card">
          <button type="button" class="cover-btn" @click="openPreview(item, index)">
            <img v-if="item.cover_path" :src="item.cover_path" :alt="item.title || item.file_name || '视频'" class="cover-img" />
            <span v-else class="cover-placeholder"><el-icon><VideoCamera /></el-icon></span>
            <span class="play-mask">
              <span class="play-circle"><el-icon><View /></el-icon></span>
            </span>
            <span v-if="item.duration" class="duration-chip">{{ formatContentDuration(item.duration) }}</span>
          </button>
          <div class="video-body">
            <div class="video-title-row">
              <span class="video-title" :title="item.title || item.file_name || ''">
                {{ item.title || item.file_name || '未命名视频' }}
              </span>
              <el-button
                type="danger"
                link
                size="small"
                :icon="Delete"
                :loading="actionId === item.id"
                @click="handleDelete(item)"
              />
            </div>
            <div class="video-meta">
              <span class="content-badge" :class="statusOf(item.status).tone">{{ statusOf(item.status).label }}</span>
              <span class="content-badge tone-primary">{{ sourceLabel(item.source) }}</span>
              <span v-if="item.resolution" class="content-tag">{{ item.resolution }}</span>
              <span v-if="item.file_size" class="content-muted">{{ formatContentBytes(item.file_size) }}</span>
            </div>
            <span class="video-date">{{ item.created_at }}</span>
          </div>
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

    <el-dialog v-model="uploadOpen" title="上传视频" width="600px" destroy-on-close>
      <ContentBatchUpload
        accept="video/mp4,video/webm,video/quicktime,video/x-matroska"
        hint="支持 MP4 / WebM / MOV / MKV，上传后自动生成封面与时长信息"
        :max-files="5"
        :max-size="500 * 1024 * 1024"
        :concurrency="2"
        :upload-one="(file: File) => uploadVideoAsset(file)"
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

.video-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-5);
}

.skeleton-card {
  padding: var(--space-4);
}

.video-card {
  overflow: hidden;
}

.cover-btn {
  position: relative;
  display: block;
  width: 100%;
  padding: 0;
  aspect-ratio: 16 / 9;
  overflow: hidden;
  background: var(--panel-2);
  border: 0;
  cursor: pointer;
}

.cover-img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.cover-placeholder {
  display: grid;
  place-items: center;
  width: 100%;
  height: 100%;
  color: var(--line);
  font-size: 40px;
}

.play-mask {
  position: absolute;
  inset: 0;
  display: grid;
  place-items: center;
  background: color-mix(in srgb, var(--scrim) 28%, transparent);
  opacity: 0.85;
  transition: opacity 0.15s ease;
}

.cover-btn:hover .play-mask {
  opacity: 1;
}

.play-circle {
  display: grid;
  place-items: center;
  width: 44px;
  height: 44px;
  color: var(--on-primary);
  font-size: 18px;
  background: color-mix(in srgb, var(--primary) 85%, transparent);
  border-radius: 50%;
}

.duration-chip {
  position: absolute;
  right: var(--space-2);
  bottom: var(--space-2);
  padding: 1px 7px;
  color: var(--on-primary);
  font-size: var(--font-size-2xs);
  font-variant-numeric: tabular-nums;
  background: color-mix(in srgb, var(--scrim) 70%, transparent);
  border-radius: var(--radius-pill);
}

.video-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4);
}

.video-title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
}

.video-title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.video-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.video-date {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

@media (max-width: 1200px) {
  .video-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 900px) {
  .video-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 600px) {
  .video-grid {
    grid-template-columns: 1fr;
  }
}
</style>
