<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import {
  ArrowLeft,
  ArrowRight,
  Check,
  CircleCheck,
  Delete,
  Document,
  FolderOpened,
  Picture,
  Refresh,
  Upload,
  VideoCamera,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  getGeneration,
  listGenerations,
  listImages,
  listVideos,
  prefillTlf,
  publishTlf,
  uploadImageAsset,
  uploadVideoAsset,
  type ContentType,
  type GeneratedContent,
  type ImageItem,
  type TlfPrefillWarning,
  type TlfPublishRequest,
  type VideoItem,
} from '@/api/content-flow'
import {
  GENERATION_TYPE_LABEL,
  getPlatformName,
  platformToneClass,
} from './contentUtils'
import {
  allowedKindsForContentType,
  articleSupportsHtml,
  defaultDistributionDraft,
  getKindForPlatform,
  inferPublishKind,
  kindLabel,
  serializeDistributionWithKinds,
  tagsFieldName,
  validateDistribution,
  type DistributionDraft,
  type PublishKind,
} from './distribution'
import ContentDistributionConfig from './components/ContentDistributionConfig.vue'
import ContentMediaPreview, { type MediaPreviewItem } from './components/ContentMediaPreview.vue'
import ContentMarkdown from './components/ContentMarkdown.vue'
import ContentTagInput from './components/ContentTagInput.vue'

interface RetryState {
  contentId: string | null
  platform: string
  accountIds: string[]
  kind?: string
}

type PickerTarget = 'video' | 'cover' | 'image' | null

const PAGE_SIZE = 12

const router = useRouter()

const retryState = (window.history.state as { retry?: RetryState } | null)?.retry ?? null
let retryApplied = false

const step = ref<1 | 2 | 3>(1)

const contents = ref<GeneratedContent[]>([])
const contentsLoading = ref(false)
const contentsError = ref('')
const selectedContent = ref<GeneratedContent | null>(null)
const previewItem = ref<GeneratedContent | null>(null)
const articlePreview = ref<GeneratedContent | null>(null)
const mediaPreview = ref<MediaPreviewItem | null>(null)
const typeFilter = ref<'all' | ContentType>('all')
const step1Mode = ref<'library' | 'custom'>('library')
const customKind = ref<PublishKind | null>(null)
const contentPage = ref(1)
const contentTotal = ref(0)

const title = ref('')
const desc = ref('')
const videoUrl = ref('')
const covers = ref<string[]>([])
const images = ref<string[]>([])
const tags = ref<string[]>([])
const autoFillWarnings = ref<TlfPrefillWarning[]>([])
const submitting = ref(false)
const submitError = ref('')

const draft = ref<DistributionDraft>(defaultDistributionDraft())

const pickerTarget = ref<PickerTarget>(null)
const pickerLoading = ref(false)
const pickerError = ref('')
const pickerImages = ref<ImageItem[]>([])
const pickerVideos = ref<VideoItem[]>([])
const pickerSelected = ref<string[]>([])
const pickerUploading = ref(false)

let fillSeq = 0

const inferredKind = computed<PublishKind>(() => {
  if (customKind.value) return customKind.value
  return inferPublishKind(selectedContent.value?.type, selectedContent.value?.layout)
})

const allowedKinds = computed<PublishKind[]>(() => {
  if (customKind.value) return [customKind.value]
  return allowedKindsForContentType(selectedContent.value?.type, selectedContent.value?.layout)
})

const kindByPlatform = computed<Record<string, PublishKind>>(() => {
  const map: Record<string, PublishKind> = {}
  for (const code of draft.value.platforms) {
    const kind = getKindForPlatform(code, allowedKinds.value)
    if (kind) map[code] = kind
  }
  return map
})

const dominantKind = computed<PublishKind>(() => {
  const codes = draft.value.platforms
  if (codes.length === 1) return kindByPlatform.value[codes[0]] ?? inferredKind.value
  const counts: Record<PublishKind, number> = { video: 0, article: 0, dynamic: 0 }
  for (const code of codes) {
    const k = kindByPlatform.value[code]
    if (k) counts[k] += 1
  }
  const order: PublishKind[] = ['video', 'article', 'dynamic']
  return order.sort((a, b) => counts[b] - counts[a])[0] ?? inferredKind.value
})

const totalSelectedAccounts = computed(() =>
  draft.value.platforms.reduce((sum, code) => sum + (draft.value.accounts[code]?.length ?? 0), 0),
)

const allPlatformsHaveAccount = computed(() =>
  draft.value.platforms.every((code) => (draft.value.accounts[code]?.length ?? 0) > 0),
)

const validationMessage = computed(() => {
  if (draft.value.platforms.length === 0) return '请至少选择一个分发平台'
  const distErr = validateDistribution(draft.value, allowedKinds.value)
  if (distErr) return distErr
  if (!title.value.trim()) return '请填写标题'
  if (dominantKind.value === 'video' && !videoUrl.value.trim()) return '视频必填'
  if (dominantKind.value === 'dynamic' && images.value.length === 0) return '请至少选择一张图片'
  if (dominantKind.value === 'article' && !desc.value.trim()) return '请填写文章正文'
  if (!allPlatformsHaveAccount.value) return '每个平台至少需要选择 1 个账号'
  return ''
})

const canSubmit = computed(() => !validationMessage.value && !submitting.value)

const pages = computed(() => Math.max(1, Math.ceil(contentTotal.value / PAGE_SIZE)))

async function loadContents(): Promise<void> {
  contentsLoading.value = true
  contentsError.value = ''
  try {
    const data = await listGenerations({
      page: contentPage.value,
      page_size: PAGE_SIZE,
      type: typeFilter.value === 'all' ? undefined : typeFilter.value,
    })
    contents.value = data.items ?? []
    contentTotal.value = data.total ?? 0
  } catch (err) {
    contentsError.value = contentFlowErrorText(err, '加载内容失败')
  } finally {
    contentsLoading.value = false
  }
}

function switchTypeFilter(value: 'all' | ContentType): void {
  typeFilter.value = value
  contentPage.value = 1
  void loadContents()
}

function switchPage(next: number): void {
  if (next < 1 || next > pages.value) return
  contentPage.value = next
  void loadContents()
}

function selectContent(item: GeneratedContent): void {
  if (selectedContent.value?.id === item.id) {
    selectedContent.value = null
    return
  }
  selectedContent.value = item
  step1Mode.value = 'library'
  customKind.value = null
}

function enterCustom(): void {
  step1Mode.value = 'custom'
  selectedContent.value = null
  customKind.value = null
}

function chooseCustomKind(kind: PublishKind): void {
  customKind.value = kind
  selectedContent.value = null
}

function backToLibrary(): void {
  step1Mode.value = 'library'
  customKind.value = null
}

function nextToPlatforms(): void {
  if (!selectedContent.value && !customKind.value) return
  const compatible = draft.value.platforms.filter((code) =>
    allowedKinds.value.some((kind) => getKindForPlatform(code, [kind])),
  )
  if (compatible.length !== draft.value.platforms.length) {
    const nextAccounts = { ...draft.value.accounts }
    const nextCategory = { ...draft.value.category }
    for (const code of draft.value.platforms) {
      if (!compatible.includes(code)) {
        delete nextAccounts[code]
        delete nextCategory[code]
      }
    }
    draft.value = {
      ...draft.value,
      platforms: compatible,
      accounts: nextAccounts,
      category: nextCategory,
    }
  }
  step.value = 2
}

function nextToConfig(): void {
  if (draft.value.platforms.length === 0) return
  step.value = 3
}

async function loadPrefill(): Promise<void> {
  const content = selectedContent.value
  if (!content || draft.value.platforms.length === 0) return
  const codes = [...draft.value.platforms].sort()
  const fillKind = kindByPlatform.value[codes[0]] ?? inferredKind.value
  const seq = ++fillSeq
  try {
    const filled = await prefillTlf({
      content_id: content.id,
      platform_codes: draft.value.platforms,
      kind: fillKind,
    })
    if (seq !== fillSeq) return
    title.value = filled.title ?? ''
    desc.value = filled.body ?? ''
    videoUrl.value = filled.videoUrl ?? ''
    covers.value = filled.covers ?? []
    images.value = filled.images ?? []
    tags.value = filled.tags ?? []
    autoFillWarnings.value = filled.warnings ?? []
  } catch {
    /* 预填失败保留现有表单，不打断用户 */
  }
}

watch(
  () => [selectedContent.value?.id, draft.value.platforms.slice().sort().join(',')] as const,
  ([contentId]) => {
    if (!contentId || draft.value.platforms.length === 0) return
    if (customKind.value) return
    void loadPrefill()
  },
)

watch(customKind, (kind) => {
  if (!kind) return
  title.value = ''
  desc.value = ''
  videoUrl.value = ''
  covers.value = []
  images.value = []
  tags.value = []
  autoFillWarnings.value = []
  fillSeq += 1
})

function applyRetry(): void {
  if (!retryState || retryApplied) return
  retryApplied = true
  draft.value = {
    ...draft.value,
    platforms: [retryState.platform],
    accounts: { [retryState.platform]: [...retryState.accountIds] },
  }
  if (!retryState.contentId) {
    ElMessage.error('原任务无关联素材，请重新选择内容')
    return
  }
  void (async () => {
    try {
      const content = await getGeneration(retryState.contentId as string)
      selectedContent.value = content
      step.value = 3
    } catch {
      ElMessage.error('原内容已不存在，请重新选择内容')
      step.value = 1
    }
  })()
}

function removeAt(list: string[], index: number): string[] {
  return list.filter((_, i) => i !== index)
}

function mergeUrls(prev: string[], added: string[], max?: number): string[] {
  const merged = Array.from(new Set([...prev, ...added]))
  return max ? merged.slice(0, max) : merged
}

function openPicker(target: Exclude<PickerTarget, null>): void {
  pickerTarget.value = target
  pickerSelected.value = []
  pickerError.value = ''
  void loadPicker()
}

async function loadPicker(): Promise<void> {
  pickerLoading.value = true
  pickerError.value = ''
  try {
    if (pickerTarget.value === 'video') {
      const res = await listVideos({ page: 1, page_size: 40 })
      pickerVideos.value = res.items ?? []
    } else {
      const res = await listImages({ page: 1, page_size: 40 })
      pickerImages.value = (res.items ?? []).filter((item) => item.status === 'completed')
    }
  } catch (err) {
    pickerError.value = contentFlowErrorText(err, '加载媒体库失败')
  } finally {
    pickerLoading.value = false
  }
}

function togglePickerItem(url: string): void {
  if (pickerTarget.value === 'video') {
    pickerSelected.value = [url]
    return
  }
  pickerSelected.value = pickerSelected.value.includes(url)
    ? pickerSelected.value.filter((item) => item !== url)
    : [...pickerSelected.value, url]
}

function confirmPicker(): void {
  const target = pickerTarget.value
  if (!target || pickerSelected.value.length === 0) return
  if (target === 'video') {
    videoUrl.value = pickerSelected.value[0]
  } else if (target === 'cover') {
    covers.value = mergeUrls(covers.value, pickerSelected.value)
  } else {
    images.value = mergeUrls(images.value, pickerSelected.value)
  }
  pickerTarget.value = null
}

async function handlePickerUpload(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  pickerUploading.value = true
  try {
    if (pickerTarget.value === 'video') {
      const res = await uploadVideoAsset(file)
      videoUrl.value = res.file_path
      pickerTarget.value = null
      ElMessage.success('已上传到媒体库并选用')
    } else {
      const res = await uploadImageAsset(file)
      if (pickerTarget.value === 'cover') {
        covers.value = mergeUrls(covers.value, [res.file_path])
      } else {
        images.value = mergeUrls(images.value, [res.file_path])
      }
      ElMessage.success('已上传到媒体库并选用')
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '上传失败'))
  } finally {
    pickerUploading.value = false
    input.value = ''
  }
}

function buildPayload(code: string, kind: PublishKind): TlfPublishRequest {
  const dist = serializeDistributionWithKinds(draft.value, allowedKinds.value)
  const extras = (dist.extras?.[code] ?? {}) as Record<string, unknown>
  const payload: TlfPublishRequest = {
    content_id: selectedContent.value?.id,
    platform_code: code,
    publish_kind: kind,
    account_ids: [...(draft.value.accounts[code] ?? [])],
    title: title.value.trim(),
    body: desc.value.trim() || undefined,
  }
  if (kind === 'video') {
    payload.video_url = videoUrl.value.trim()
    payload.cover_urls = [...covers.value]
  } else if (kind === 'article') {
    payload.html_content = articleSupportsHtml(code) ? desc.value : desc.value
    payload.cover_urls = [...covers.value]
  } else {
    payload.media_urls = [...images.value]
  }
  if (extras.visible_type !== undefined) payload.visible_type = extras.visible_type as number
  if (extras.statement !== undefined) payload.statement = extras.statement as number
  if (extras.create_type !== undefined) payload.create_type = extras.create_type as number
  if (extras.category) payload.category = extras.category as TlfPublishRequest['category']
  if (extras.sub_category) payload.sub_category = extras.sub_category as TlfPublishRequest['sub_category']
  if (extras.extra) payload.extra = extras.extra as Record<string, unknown>
  if (tags.value.length > 0) {
    const field = tagsFieldName(code, kind)
    if (field === 'topics') payload.topics = [...tags.value]
    else payload.tags = [...tags.value]
  }
  return payload
}

async function handleSubmit(): Promise<void> {
  if (!canSubmit.value) return
  submitting.value = true
  submitError.value = ''
  const codes = [...draft.value.platforms]
  const results = await Promise.allSettled(
    codes.map(async (code) => {
      const kind = kindByPlatform.value[code]
      if (!kind) throw new Error(`「${getPlatformName(code)}」不支持当前内容的发布类型`)
      return publishTlf(buildPayload(code, kind))
    }),
  )
  const ok = results.filter((r) => r.status === 'fulfilled').length
  const failed = results
    .map((r, i) => ({ r, code: codes[i] }))
    .filter(({ r }) => r.status === 'rejected') as Array<{ r: PromiseRejectedResult; code: string }>
  submitting.value = false

  if (failed.length === 0) {
    ElMessage.success(`已提交 ${ok} 个发布任务`)
    void router.push('/content-creation/tlf/tasks')
  } else if (ok > 0) {
    const reasons = failed
      .map(({ r, code }) => `${getPlatformName(code)}: ${contentFlowErrorText(r.reason, '提交失败')}`)
      .join('；')
    ElMessage.error(`成功 ${ok} 个，失败 ${failed.length} 个 —— ${reasons}`)
    void router.push('/content-creation/tlf/tasks')
  } else {
    const reasons = failed
      .map(({ r, code }) => `${getPlatformName(code)}: ${contentFlowErrorText(r.reason, '提交失败')}`)
      .join('；')
    submitError.value = `全部平台提交失败：${reasons}`
    ElMessage.error(submitError.value)
  }
}

function previewOf(item: GeneratedContent): void {
  previewItem.value = item
  if (item.type === 'article') {
    articlePreview.value = item
    return
  }
  const url = item.type === 'video' ? item.thumbnail_path || item.file_path : item.file_path
  if (!url) return
  mediaPreview.value = {
    url,
    type: item.type === 'video' ? 'video' : 'image',
    label: item.title || '预览',
  }
}

function closePreview(): void {
  previewItem.value = null
  articlePreview.value = null
  mediaPreview.value = null
}

function typeIcon(type: string): typeof Document {
  if (type === 'video') return VideoCamera
  if (type === 'image') return Picture
  return Document
}

function typeTone(type: string): string {
  if (type === 'article') return 'tone-sky'
  if (type === 'image') return 'tone-emerald'
  return 'tone-rose'
}

onMounted(() => {
  void loadContents()
  applyRetry()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>国内分发发布</h1>
        <p class="sub">选择内容 → 选择平台 → 配置发布，一键提交至云端</p>
      </div>
    </header>

    <div class="steps">
      <template v-for="(item, i) in [
        { n: 1, label: '选择内容' },
        { n: 2, label: '选择平台' },
        { n: 3, label: '配置发布' },
      ]" :key="item.n">
        <span v-if="i > 0" class="step-line" :class="{ 'is-done': step > i }" />
        <span class="step-item">
          <span class="step-dot" :class="{ 'is-active': step === item.n, 'is-done': step > item.n }">
            <el-icon v-if="step > item.n"><Check /></el-icon>
            <template v-else>{{ item.n }}</template>
          </span>
          <span class="step-label" :class="{ 'is-active': step === item.n }">{{ item.label }}</span>
        </span>
      </template>
    </div>

    <!-- Step 1 -->
    <div v-if="step === 1" class="step-body">
      <template v-if="step1Mode === 'custom'">
        <button type="button" class="back-link" @click="backToLibrary">
          <el-icon><ArrowLeft /></el-icon>
          返回选择已生成内容
        </button>
        <p class="content-muted">选择要发布的内容类型，下一步选择平台并手动填写内容（可上传图片 / 视频到资产管理）</p>
        <div class="custom-grid">
          <button
            v-for="opt in [
              { k: 'video' as const, label: '视频', desc: '上传视频 + 封面发布', tone: 'tone-rose' },
              { k: 'dynamic' as const, label: '图文', desc: '上传多张图片 + 文案发布', tone: 'tone-emerald' },
              { k: 'article' as const, label: '文章', desc: '手写正文发布', tone: 'tone-sky' },
            ]"
            :key="opt.k"
            type="button"
            class="custom-card"
            :class="{ 'is-active': customKind === opt.k }"
            @click="chooseCustomKind(opt.k)"
          >
            <span class="type-icon" :class="opt.tone">
              <el-icon>
                <VideoCamera v-if="opt.k === 'video'" />
                <Picture v-else-if="opt.k === 'dynamic'" />
                <Document v-else />
              </el-icon>
            </span>
            <span class="custom-meta">
              <span class="custom-title">{{ opt.label }}</span>
              <span class="content-muted">{{ opt.desc }}</span>
            </span>
            <el-icon v-if="customKind === opt.k" class="custom-check"><CircleCheck /></el-icon>
          </button>
        </div>
      </template>

      <template v-else>
        <div class="step1-bar">
          <div class="type-tabs">
            <button
              v-for="tp in ['all', 'article', 'image', 'video'] as const"
              :key="tp"
              type="button"
              class="type-tab"
              :class="{ 'is-active': typeFilter === tp }"
              @click="switchTypeFilter(tp)"
            >
              {{ tp === 'all' ? '全部' : GENERATION_TYPE_LABEL[tp] }}
            </button>
          </div>
          <el-button :icon="FolderOpened" @click="enterCustom">自定义发布内容</el-button>
        </div>

        <div v-if="contentsLoading" class="content-state">
          <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
          <span>加载中…</span>
        </div>
        <div v-else-if="contentsError" class="content-state is-error">
          <el-icon class="content-state-icon"><Refresh /></el-icon>
          <span>{{ contentsError }}</span>
          <el-button :icon="Refresh" @click="loadContents">重试</el-button>
        </div>
        <div v-else-if="contents.length === 0" class="content-state">
          <el-icon class="content-state-icon"><Document /></el-icon>
          <p class="empty-title">暂无可发布内容</p>
          <p class="content-muted">先去「内容库」生成 / 上传内容</p>
        </div>
        <div v-else class="content-grid content-grid--publish">
          <div
            v-for="item in contents"
            :key="item.id"
            class="content-card is-hover pick-card"
            :class="{ 'is-selected': selectedContent?.id === item.id }"
            @click="selectContent(item)"
          >
            <div class="pick-thumb">
              <img
                v-if="item.type !== 'article' && (item.thumbnail_path || item.file_path)"
                :src="item.type === 'video' ? item.thumbnail_path || item.file_path || '' : item.file_path || ''"
                alt=""
                class="pick-image"
                @click.stop="previewOf(item)"
              />
              <div
                v-else-if="item.type === 'article'"
                class="pick-article"
                @click.stop="previewOf(item)"
              >
                {{ item.content || item.title || '（无正文）' }}
              </div>
              <span v-else class="type-icon" :class="typeTone(item.type)">
                <el-icon><component :is="typeIcon(item.type)" /></el-icon>
              </span>
            </div>
            <div class="pick-meta">
              <span class="type-icon is-sm" :class="typeTone(item.type)">
                <el-icon><component :is="typeIcon(item.type)" /></el-icon>
              </span>
              <div class="pick-text">
                <p class="pick-title">{{ item.title || '未命名' }}</p>
                <p class="content-muted">{{ GENERATION_TYPE_LABEL[item.type] ?? item.type }}</p>
              </div>
              <el-icon v-if="selectedContent?.id === item.id" class="pick-check"><CircleCheck /></el-icon>
            </div>
          </div>
        </div>

        <div v-if="contentTotal > PAGE_SIZE" class="pager">
          <el-button size="small" :disabled="contentPage <= 1" @click="switchPage(contentPage - 1)">上一页</el-button>
          <span class="content-muted content-mono">{{ contentPage }} / {{ pages }}</span>
          <el-button size="small" :disabled="contentPage >= pages" @click="switchPage(contentPage + 1)">下一页</el-button>
        </div>
      </template>

      <div class="step-footer">
        <el-button type="primary" :disabled="!selectedContent && !customKind" @click="nextToPlatforms">
          下一步：选择平台
          <el-icon class="el-icon--right"><ArrowRight /></el-icon>
        </el-button>
      </div>
    </div>

    <!-- Step 2 -->
    <div v-else-if="step === 2" class="step-body">
      <div v-if="selectedContent" class="summary-card">
        <span class="type-icon" :class="typeTone(selectedContent.type)">
          <el-icon><component :is="typeIcon(selectedContent.type)" /></el-icon>
        </span>
        <div class="summary-meta">
          <p class="summary-title">{{ selectedContent.title || '未命名' }}</p>
          <p class="content-muted">
            内容类型 {{ GENERATION_TYPE_LABEL[selectedContent.type] ?? selectedContent.type }} · 推荐发布 {{ kindLabel(inferredKind) }}
          </p>
        </div>
      </div>
      <div v-else-if="customKind" class="summary-card">
        <span class="type-icon" :class="typeTone(customKind === 'video' ? 'video' : customKind === 'article' ? 'article' : 'image')">
          <el-icon>
            <VideoCamera v-if="customKind === 'video'" />
            <Document v-else-if="customKind === 'article'" />
            <Picture v-else />
          </el-icon>
        </span>
        <div class="summary-meta">
          <p class="summary-title">自定义内容</p>
          <p class="content-muted">发布类型 {{ kindLabel(customKind) }} · 下一步手动填写</p>
        </div>
      </div>

      <ContentDistributionConfig v-model="draft" :allowed-kinds="allowedKinds" />

      <div class="step-footer is-between">
        <el-button :icon="ArrowLeft" @click="step = 1">返回选择内容</el-button>
        <el-button type="primary" :disabled="draft.platforms.length === 0" @click="nextToConfig">
          下一步：配置发布
          <el-icon class="el-icon--right"><ArrowRight /></el-icon>
        </el-button>
      </div>
    </div>

    <!-- Step 3 -->
    <div v-else class="step-body">
      <div class="platform-summary">
        <div class="platform-summary-main">
          <span class="content-muted">已选 {{ draft.platforms.length }} 个平台：</span>
          <span
            v-for="code in draft.platforms"
            :key="code"
            class="platform-pill"
          >
            <span class="platform-dot" :class="platformToneClass(code)">{{ getPlatformName(code).slice(0, 1) }}</span>
            {{ getPlatformName(code) }} · {{ kindLabel(kindByPlatform[code] ?? inferredKind) }}
          </span>
        </div>
        <el-button size="small" @click="step = 2">修改</el-button>
      </div>

      <el-alert v-if="autoFillWarnings.length > 0" type="warning" :closable="false" show-icon>
        <template #title>
          已根据所选平台规范自动适配内容
        </template>
        <ul class="warning-list">
          <li v-for="(w, i) in autoFillWarnings" :key="i">{{ w.message }}</li>
        </ul>
      </el-alert>

      <div class="config-grid">
        <div class="config-main">
          <div class="card config-card">
            <h2 class="content-section-title">文案</h2>
            <el-form label-position="top">
              <el-form-item label="标题" required>
                <el-input v-model="title" placeholder="抓人眼球的标题" maxlength="200" show-word-limit />
              </el-form-item>
              <el-form-item label="正文" :required="dominantKind === 'article'">
                <el-input
                  v-model="desc"
                  type="textarea"
                  :rows="8"
                  placeholder="支持 emoji 和 #话题，不同平台字数上限不同"
                />
              </el-form-item>
            </el-form>
          </div>

          <div v-if="dominantKind === 'video'" class="card config-card">
            <h2 class="content-section-title">视频（必填）</h2>
            <div v-if="videoUrl" class="video-slot">
              <video :src="videoUrl" controls class="video-player" />
              <el-button size="small" type="danger" plain class="video-remove" @click="videoUrl = ''">移除</el-button>
            </div>
            <div v-else class="slot-empty">尚未选择视频</div>
            <div class="slot-actions">
              <el-button :icon="FolderOpened" @click="openPicker('video')">从媒体库选择</el-button>
            </div>
          </div>

          <div v-if="dominantKind === 'video' || dominantKind === 'article'" class="card config-card">
            <h2 class="content-section-title">封面（可选）</h2>
            <p class="content-muted">多张缩略图；从媒体库选取或上传</p>
            <div v-if="covers.length > 0" class="media-grid">
              <div v-for="(url, i) in covers" :key="`${url}-${i}`" class="media-cell">
                <img :src="url" alt="" class="media-thumb" />
                <button type="button" class="media-remove" @click="covers = removeAt(covers, i)">×</button>
              </div>
            </div>
            <div class="slot-actions">
              <el-button :icon="FolderOpened" @click="openPicker('cover')">从媒体库选择</el-button>
              <el-button v-if="covers.length > 0" :icon="Delete" @click="covers = []">清空</el-button>
            </div>
          </div>

          <div v-if="dominantKind === 'dynamic'" class="card config-card">
            <h2 class="content-section-title">图片（必填）</h2>
            <p class="content-muted">多张缩略图；从媒体库选取或上传</p>
            <div v-if="images.length > 0" class="media-grid">
              <div v-for="(url, i) in images" :key="`${url}-${i}`" class="media-cell">
                <img :src="url" alt="" class="media-thumb" />
                <button type="button" class="media-remove" @click="images = removeAt(images, i)">×</button>
              </div>
            </div>
            <div class="slot-actions">
              <el-button :icon="FolderOpened" @click="openPicker('image')">从媒体库选择</el-button>
              <el-button v-if="images.length > 0" :icon="Delete" @click="images = []">清空</el-button>
            </div>
          </div>

          <div class="card config-card">
            <h2 class="content-section-title">标签（可选）</h2>
            <ContentTagInput v-model="tags" placeholder="输入标签后回车添加" />
          </div>
        </div>

        <aside class="config-side">
          <div class="card config-card">
            <h2 class="content-section-title">提交</h2>
            <p class="content-muted">
              已选 {{ draft.platforms.length }} 个平台 · {{ totalSelectedAccounts }} 个账号
            </p>
            <el-alert v-if="validationMessage" type="warning" :closable="false" show-icon class="submit-tip">
              {{ validationMessage }}
            </el-alert>
            <el-alert v-if="submitError" type="error" :closable="false" show-icon class="submit-tip">
              {{ submitError }}
            </el-alert>
            <el-button
              type="primary"
              size="large"
              class="submit-btn"
              :loading="submitting"
              :disabled="!canSubmit"
              @click="handleSubmit"
            >
              提交发布（{{ draft.platforms.length }} 平台 · {{ totalSelectedAccounts }} 个账号）
            </el-button>
          </div>
        </aside>
      </div>

      <div class="step-footer">
        <el-button :icon="ArrowLeft" @click="step = 2">返回选择平台</el-button>
      </div>
    </div>

    <el-dialog
      :model-value="!!pickerTarget"
      :title="pickerTarget === 'video' ? '选择视频' : pickerTarget === 'cover' ? '选择封面' : '选择图片'"
      width="760px"
      @update:model-value="(v: boolean) => !v && (pickerTarget = null)"
    >
      <div class="picker-toolbar">
        <el-button :icon="Refresh" :loading="pickerLoading" @click="loadPicker">刷新</el-button>
        <label class="upload-btn">
          <input
            type="file"
            :accept="pickerTarget === 'video' ? 'video/*' : 'image/*'"
            class="hidden-input"
            :disabled="pickerUploading"
            @change="handlePickerUpload"
          />
          <el-icon><Upload /></el-icon>
          {{ pickerUploading ? '上传中…' : '上传到媒体库' }}
        </label>
      </div>
      <div v-if="pickerError" class="picker-error">
        <span>{{ pickerError }}</span>
        <el-button link type="primary" @click="loadPicker">重试</el-button>
      </div>
      <div v-loading="pickerLoading" class="picker-grid">
        <template v-if="pickerTarget === 'video'">
          <p v-if="!pickerLoading && pickerVideos.length === 0" class="content-muted picker-empty">视频库暂无可用视频</p>
          <button
            v-for="item in pickerVideos"
            :key="item.id"
            type="button"
            class="picker-item"
            :class="{ 'is-active': pickerSelected.includes(item.file_path) }"
            @click="togglePickerItem(item.file_path)"
          >
            <img v-if="item.cover_path" :src="item.cover_path" alt="" class="picker-thumb" />
            <span v-else class="picker-fallback"><el-icon><VideoCamera /></el-icon></span>
            <span class="picker-name">{{ item.title || item.file_name || '未命名视频' }}</span>
          </button>
        </template>
        <template v-else>
          <p v-if="!pickerLoading && pickerImages.length === 0" class="content-muted picker-empty">图片库暂无可用图片</p>
          <button
            v-for="item in pickerImages"
            :key="item.id"
            type="button"
            class="picker-item"
            :class="{ 'is-active': pickerSelected.includes(item.file_path) }"
            @click="togglePickerItem(item.file_path)"
          >
            <img :src="item.thumbnail_path || item.file_path" alt="" class="picker-thumb" />
            <span class="picker-name">{{ item.title || item.file_name || '未命名图片' }}</span>
          </button>
        </template>
      </div>
      <template #footer>
        <el-button @click="pickerTarget = null">取消</el-button>
        <el-button type="primary" :disabled="pickerSelected.length === 0" @click="confirmPicker">
          确定{{ pickerSelected.length > 0 ? `（${pickerSelected.length}）` : '' }}
        </el-button>
      </template>
    </el-dialog>

    <el-dialog
      :model-value="!!articlePreview"
      :title="articlePreview?.title || '文章预览'"
      width="760px"
      top="6vh"
      @update:model-value="(v: boolean) => !v && closePreview()"
    >
      <div class="article-preview">
        <ContentMarkdown :content="articlePreview?.content || ''" />
      </div>
    </el-dialog>

    <ContentMediaPreview
      v-if="mediaPreview"
      :items="[mediaPreview]"
      :start-index="0"
      @close="closePreview"
    />
  </section>
</template>

<style scoped>
.steps {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.step-item {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
}

.step-line {
  width: 48px;
  height: 1px;
  background: var(--line);
}

.step-line.is-done {
  background: var(--primary);
}

.step-dot {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  color: var(--muted);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
}

.step-dot.is-active {
  color: var(--on-primary);
  background: var(--primary);
  border-color: var(--primary);
}

.step-dot.is-done {
  color: var(--on-primary);
  background: var(--green);
  border-color: var(--green);
}

.step-label {
  color: var(--muted);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-medium);
}

.step-label.is-active {
  color: var(--text);
}

.step-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.back-link {
  display: inline-flex;
  align-items: center;
  align-self: flex-start;
  gap: var(--space-1);
  padding: 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.back-link:hover {
  color: var(--text);
}

.custom-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-3);
}

.custom-card {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
  padding: var(--space-4);
  text-align: left;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
  cursor: pointer;
}

.custom-card.is-active {
  border-color: var(--primary);
  box-shadow: var(--shadow-focus);
}

.custom-meta {
  display: flex;
  flex-direction: column;
  gap: 2px;
  flex: 1;
  min-width: 0;
}

.custom-title {
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.custom-check {
  color: var(--primary);
}

.step1-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
}

.type-tabs {
  display: inline-flex;
  padding: 3px;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-btn);
}

.type-tab {
  padding: 5px 14px;
  color: var(--muted);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-medium);
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.type-tab.is-active {
  color: var(--primary-deep);
  background: var(--primary-soft);
}

.content-grid--publish {
  grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
}

.pick-card {
  padding: var(--space-3);
  cursor: pointer;
}

.pick-card.is-selected {
  border-color: var(--primary);
  box-shadow: var(--shadow-focus);
}

.pick-thumb {
  display: flex;
  align-items: center;
  justify-content: center;
  aspect-ratio: 16 / 9;
  overflow: hidden;
  margin-bottom: var(--space-2);
  background: var(--panel-2);
  border-radius: var(--radius-sm);
}

.pick-image {
  width: 100%;
  height: 100%;
  object-fit: cover;
  cursor: pointer;
}

.pick-article {
  width: 100%;
  height: 100%;
  padding: var(--space-3);
  overflow: hidden;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
  cursor: pointer;
}

.pick-meta {
  display: flex;
  align-items: flex-start;
  gap: var(--space-2);
}

.pick-text {
  flex: 1;
  min-width: 0;
}

.pick-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pick-check {
  color: var(--primary);
}

.type-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  width: 36px;
  height: 36px;
  font-size: 18px;
  border-radius: var(--radius-sm);
  background: var(--primary-soft);
  color: var(--primary-deep);
}

.type-icon.is-sm {
  width: 20px;
  height: 20px;
  font-size: 12px;
}

.type-icon.tone-sky {
  color: var(--primary-deep);
  background: var(--blue-soft);
}

.type-icon.tone-emerald {
  color: var(--green-deep);
  background: var(--green-soft);
}

.type-icon.tone-rose {
  color: var(--red);
  background: var(--red-soft);
}

.pager {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-3);
}

.step-footer {
  display: flex;
  justify-content: flex-end;
}

.step-footer.is-between {
  justify-content: space-between;
}

.summary-card,
.platform-summary {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-3) var(--space-4);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
  box-shadow: var(--shadow-card);
}

.platform-summary {
  justify-content: space-between;
}

.platform-summary-main {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-2);
  min-width: 0;
}

.platform-pill {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  padding: 3px 8px;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.platform-dot {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  color: var(--on-primary);
  font-size: 9px;
  font-weight: var(--font-weight-semibold);
  background: var(--primary);
  border-radius: var(--radius-pill);
}

.summary-meta {
  min-width: 0;
  flex: 1;
}

.summary-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.warning-list {
  margin: var(--space-1) 0 0;
  padding-left: 18px;
}

.config-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: var(--space-5);
  align-items: start;
}

.config-main,
.config-side {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  min-width: 0;
}

.config-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding: var(--space-5);
}

.config-card :deep(.el-form-item:last-child) {
  margin-bottom: 0;
}

.video-slot {
  position: relative;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.video-player {
  display: block;
  width: 100%;
  max-height: 320px;
}

.video-remove {
  position: absolute;
  top: var(--space-2);
  right: var(--space-2);
}

.slot-empty {
  padding: var(--space-8) var(--space-3);
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
  background: var(--panel-2);
  border: 1px dashed var(--line);
  border-radius: var(--radius-sm);
}

.slot-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.media-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(96px, 1fr));
  gap: var(--space-2);
}

.media-cell {
  position: relative;
  aspect-ratio: 1;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.media-thumb {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.media-remove {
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

.submit-tip {
  margin-top: var(--space-2);
}

.submit-btn {
  width: 100%;
  margin-top: var(--space-3);
}

.picker-toolbar {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  margin-bottom: var(--space-3);
}

.upload-btn {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  padding: 8px 15px;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-btn);
  cursor: pointer;
}

.hidden-input {
  display: none;
}

.picker-error {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  margin-bottom: var(--space-3);
  color: var(--red);
  font-size: var(--font-size-xs);
}

.picker-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-3);
  min-height: 180px;
}

.picker-empty {
  grid-column: 1 / -1;
  padding: var(--space-6) 0;
  text-align: center;
}

.picker-item {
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

.picker-item.is-active {
  background: var(--primary-soft);
  border-color: var(--primary);
}

.picker-thumb {
  width: 100%;
  aspect-ratio: 1;
  object-fit: cover;
  border-radius: var(--radius-sm);
  background: var(--panel-2);
}

.picker-fallback {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  aspect-ratio: 1;
  color: var(--muted);
  font-size: 28px;
  background: var(--panel-2);
  border-radius: var(--radius-sm);
}

.picker-name {
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.article-preview {
  max-height: 70vh;
  overflow-y: auto;
}

.empty-title {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

@media (max-width: 1000px) {
  .config-grid {
    grid-template-columns: 1fr;
  }

  .custom-grid {
    grid-template-columns: 1fr;
  }
}
</style>
