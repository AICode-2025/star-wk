<script lang="ts">
export interface MediaPreviewItem {
  url: string
  type: 'image' | 'video' | 'audio'
  label?: string
  coverUrl?: string
  prompt?: string
}
</script>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { ArrowLeft, ArrowRight, Close, Download, ZoomIn, ZoomOut } from '@element-plus/icons-vue'
import { contentFlowErrorText, fetchContentBlob } from '@/api/content-flow'

const props = withDefaults(
  defineProps<{
    items: MediaPreviewItem[]
    startIndex?: number
  }>(),
  { startIndex: 0 },
)

const emit = defineEmits<{ close: [] }>()

const index = ref(Math.min(props.startIndex, Math.max(props.items.length - 1, 0)))
const scale = ref(1)
const downloading = ref(false)

const current = computed(() => props.items[index.value])
const isMulti = computed(() => props.items.length > 1)

watch(
  () => props.startIndex,
  (next) => {
    index.value = Math.min(next, Math.max(props.items.length - 1, 0))
  },
)

watch(index, () => {
  scale.value = 1
})

function prev(): void {
  if (index.value > 0) index.value -= 1
}

function next(): void {
  if (index.value < props.items.length - 1) index.value += 1
}

function zoom(delta: number): void {
  scale.value = Math.min(3, Math.max(0.5, scale.value + delta))
}

async function download(): Promise<void> {
  const item = current.value
  if (!item || downloading.value) return
  downloading.value = true
  try {
    const blob = await fetchContentBlob(item.url)
    const objectUrl = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = objectUrl
    link.download = item.label?.trim() || 'download'
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(objectUrl)
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '下载失败，请稍后重试'))
  } finally {
    downloading.value = false
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') emit('close')
  if (event.key === 'ArrowLeft' && isMulti.value) prev()
  if (event.key === 'ArrowRight' && isMulti.value) next()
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
    <div v-if="current" class="media-overlay" @click.self="emit('close')">
      <header class="media-bar">
        <div class="media-title">
          <span v-if="current.label" class="title-text">{{ current.label }}</span>
          <span v-if="isMulti" class="title-count">{{ index + 1 }} / {{ items.length }}</span>
        </div>
        <div class="media-tools">
          <template v-if="current.type === 'image'">
            <button type="button" class="tool-btn" title="缩小" @click="zoom(-0.25)">
              <el-icon><ZoomOut /></el-icon>
            </button>
            <button type="button" class="tool-btn" title="放大" @click="zoom(0.25)">
              <el-icon><ZoomIn /></el-icon>
            </button>
          </template>
          <button type="button" class="tool-btn" title="下载" :disabled="downloading" @click="download">
            <el-icon><Download /></el-icon>
          </button>
          <button type="button" class="tool-btn" title="关闭" @click="emit('close')">
            <el-icon><Close /></el-icon>
          </button>
        </div>
      </header>

      <div class="media-stage">
        <button
          v-if="isMulti"
          type="button"
          class="nav-btn is-left"
          :disabled="index === 0"
          title="上一项"
          @click="prev"
        >
          <el-icon><ArrowLeft /></el-icon>
        </button>

        <div class="media-content">
          <video
            v-if="current.type === 'video'"
            :key="`video-${current.url}`"
            :src="current.url"
            :poster="current.coverUrl"
            class="media-video"
            controls
            autoplay
          />
          <div v-else-if="current.type === 'audio'" class="audio-box">
            <div class="audio-disc">♪</div>
            <p class="audio-label">{{ current.label || '音频' }}</p>
            <audio :key="`audio-${current.url}`" :src="current.url" class="media-audio" controls autoplay />
          </div>
          <img
            v-else
            :src="current.url"
            :alt="current.label || ''"
            class="media-image"
            :style="{ transform: `scale(${scale})` }"
            draggable="false"
          />
        </div>

        <button
          v-if="isMulti"
          type="button"
          class="nav-btn is-right"
          :disabled="index === items.length - 1"
          title="下一项"
          @click="next"
        >
          <el-icon><ArrowRight /></el-icon>
        </button>
      </div>

      <footer v-if="isMulti && items.length <= 20" class="thumb-bar">
        <button
          v-for="(item, i) in items"
          :key="`${item.url}-${i}`"
          type="button"
          class="thumb-btn"
          :class="{ 'is-active': i === index }"
          @click="index = i"
        >
          <img
            v-if="item.type !== 'audio' && (item.coverUrl || item.type === 'image')"
            :src="item.coverUrl || item.url"
            alt=""
            class="thumb-img"
          />
          <span v-else class="thumb-placeholder">{{ item.type === 'audio' ? '♪' : '▶' }}</span>
        </button>
      </footer>
    </div>
  </Teleport>
</template>

<style scoped>
.media-overlay {
  position: fixed;
  inset: 0;
  z-index: 2000;
  display: flex;
  flex-direction: column;
  color: var(--on-primary);
  background: color-mix(in srgb, var(--scrim) 92%, transparent);
}

.media-bar {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  flex-shrink: 0;
  padding: var(--space-3) var(--space-5);
}

.media-title {
  display: flex;
  flex: 1;
  align-items: center;
  gap: var(--space-3);
  min-width: 0;
}

.title-text {
  overflow: hidden;
  font-size: var(--font-size-sm);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.title-count {
  flex-shrink: 0;
  padding: 2px 8px;
  font-size: var(--font-size-xs);
  background: color-mix(in srgb, var(--on-primary) 10%, transparent);
  border-radius: var(--radius-pill);
}

.media-tools {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.tool-btn,
.nav-btn {
  display: grid;
  place-items: center;
  width: 36px;
  height: 36px;
  color: var(--on-primary);
  font-size: 17px;
  background: color-mix(in srgb, var(--on-primary) 10%, transparent);
  border: 0;
  border-radius: var(--radius-md);
  cursor: pointer;
}

.tool-btn:hover,
.nav-btn:hover:not(:disabled) {
  background: color-mix(in srgb, var(--on-primary) 22%, transparent);
}

.tool-btn:disabled,
.nav-btn:disabled {
  cursor: default;
  opacity: 0.35;
}

.media-stage {
  position: relative;
  display: flex;
  flex: 1;
  align-items: center;
  justify-content: center;
  min-height: 0;
  padding: var(--space-4) 64px;
}

.media-content {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 100%;
  min-height: 0;
}

.media-image,
.media-video {
  max-width: 100%;
  max-height: 78vh;
  object-fit: contain;
  border-radius: var(--radius);
  box-shadow: var(--shadow-modal);
  transition: transform 0.2s ease;
}

.audio-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-5);
}

.audio-disc {
  display: grid;
  place-items: center;
  width: 120px;
  height: 120px;
  color: var(--on-primary);
  font-size: 48px;
  background: color-mix(in srgb, var(--primary) 45%, transparent);
  border: 1px solid color-mix(in srgb, var(--on-primary) 20%, transparent);
  border-radius: 50%;
}

.audio-label {
  margin: 0;
  font-size: var(--font-size-sm);
  opacity: 0.75;
}

.media-audio {
  width: 320px;
  max-width: 80vw;
}

.nav-btn {
  position: absolute;
  top: 50%;
  width: 44px;
  height: 44px;
  font-size: 20px;
  border-radius: 50%;
  transform: translateY(-50%);
}

.nav-btn.is-left {
  left: 16px;
}

.nav-btn.is-right {
  right: 16px;
}

.thumb-bar {
  display: flex;
  justify-content: center;
  flex-shrink: 0;
  padding: var(--space-4);
}

.thumb-btn {
  width: 52px;
  height: 52px;
  margin: 0 4px;
  padding: 0;
  overflow: hidden;
  background: color-mix(in srgb, var(--on-primary) 8%, transparent);
  border: 2px solid transparent;
  border-radius: var(--radius-sm);
  opacity: 0.55;
  cursor: pointer;
}

.thumb-btn.is-active {
  border-color: var(--primary);
  opacity: 1;
}

.thumb-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.thumb-placeholder {
  display: grid;
  place-items: center;
  width: 100%;
  height: 100%;
  color: var(--on-primary);
  font-size: 18px;
}
</style>
