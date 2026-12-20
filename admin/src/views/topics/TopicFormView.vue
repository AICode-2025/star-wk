<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox, type UploadFile } from 'element-plus'
import { ArrowLeft, Plus, Refresh, Upload } from '@element-plus/icons-vue'
import {
  createTopic,
  getTopic,
  offlineTopic,
  publishTopic,
  replaceTopicItems,
  updateTopic,
} from '@/api/topics'
import {
  requestUploadSignature,
  uploadCallback,
  uploadLocalBinary,
  uploadToCos,
} from '@/api/uploads'
import { errorMessage } from '@/api/http'
import { useUserStore } from '@/stores'
import type {
  ContentType,
  Topic,
  TopicCreateRequest,
  TopicItem,
  TopicKind,
  TopicUpdateRequest,
} from '@/types'
import {
  TOPIC_CONTENT_STATUS_OPTIONS,
  TOPIC_CONTENT_TYPE_OPTIONS,
  TOPIC_KIND_OPTIONS,
  TOPIC_STATUS_OPTIONS,
  TOPIC_STATUS_TAG,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, type FieldErrors } from '@/utils/errors'

const adminContractVersion = __ADMIN_CONTRACT_VERSION__

interface TopicItemDraft {
  key: string
  content_type: ContentType
  content_id: number
  sort: number
  content_title: string | null
  content_status: string | null
  content_exists: boolean | null
  created_at: string | null
}

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const topicId = computed<number | null>(() => {
  const raw = route.params.id
  if (typeof raw !== 'string' || !/^\d+$/.test(raw)) return null
  return Number(raw)
})
const isEdit = computed(() => topicId.value !== null)

const loading = ref(false)
const loadError = ref('')
const savingBasic = ref(false)
const savingItems = ref(false)
const coverUploading = ref(false)
const actionLoading = ref<'publish' | 'offline' | null>(null)
const submitError = ref('')
const fieldErrors = ref<FieldErrors>({})
const itemsError = ref('')
const itemsFieldErrors = ref<FieldErrors>({})

const topic = ref<Topic | null>(null)
const items = ref<TopicItemDraft[]>([])
const baseline = ref('')
const itemsBaseline = ref('[]')
let itemSeq = 1
let coverObjectUrl = ''

const form = reactive({
  kind: 'topic' as TopicKind,
  title: '',
  subtitle: '',
  summary: '',
  description: '',
  cover_key: '',
  cover_url: '',
  mp_visible: true,
  sort: 0,
})

const addContentType = ref<ContentType>('resource')
const addContentId = ref('')
const addSort = ref(0)

const canEdit = computed(() => userStore.hasPermission('topic.edit'))
const canPublish = computed(() => userStore.hasPermission('topic.publish'))

const pageTitle = computed(() => {
  if (isEdit.value) return '专题/合集编辑'
  return '新建专题/合集'
})

const statusText = computed(() =>
  topic.value ? optionLabel(TOPIC_STATUS_OPTIONS, topic.value.status) : '未保存草稿',
)
const statusTagType = computed(() =>
  topic.value ? TOPIC_STATUS_TAG[topic.value.status] : 'info',
)

function basicSnapshot(): string {
  return JSON.stringify({
    kind: form.kind,
    title: form.title.trim(),
    subtitle: form.subtitle.trim(),
    summary: form.summary.trim(),
    description: form.description,
    cover_key: form.cover_key.trim(),
    mp_visible: form.mp_visible,
    sort: form.sort,
  })
}

function itemsSnapshot(): string {
  return JSON.stringify(
    items.value.map((item) => ({
      content_type: item.content_type,
      content_id: item.content_id,
      sort: item.sort,
    })),
  )
}

const basicDirty = computed(() => basicSnapshot() !== baseline.value)
const itemsDirty = computed(() => itemsSnapshot() !== itemsBaseline.value)

function releaseCoverObjectUrl(): void {
  if (coverObjectUrl) {
    URL.revokeObjectURL(coverObjectUrl)
    coverObjectUrl = ''
  }
}

function resetItems(): void {
  items.value = []
  itemsBaseline.value = '[]'
}

function resetForm(): void {
  releaseCoverObjectUrl()
  form.kind = 'topic'
  form.title = ''
  form.subtitle = ''
  form.summary = ''
  form.description = ''
  form.cover_key = ''
  form.cover_url = ''
  form.mp_visible = true
  form.sort = 0
  baseline.value = basicSnapshot()
  resetItems()
}

function fillItems(list: TopicItem[]): void {
  items.value = list.map((item) => ({
    key: `item-${itemSeq++}`,
    content_type: item.content_type,
    content_id: item.content_id,
    sort: item.sort,
    content_title: item.content_title ?? null,
    content_status: item.content_status ?? null,
    content_exists: item.content_exists,
    created_at: item.created_at ?? null,
  }))
  itemsBaseline.value = itemsSnapshot()
}

function fillForm(data: Topic): void {
  releaseCoverObjectUrl()
  form.kind = data.kind
  form.title = data.title ?? ''
  form.subtitle = data.subtitle ?? ''
  form.summary = data.summary ?? ''
  form.description = data.description ?? ''
  form.cover_key = data.cover_key ?? ''
  form.cover_url = data.cover_url ?? ''
  form.mp_visible = data.mp_visible !== false
  form.sort = typeof data.sort === 'number' ? data.sort : 0
  baseline.value = basicSnapshot()
  fillItems(Array.isArray(data.items) ? data.items : [])
}

function applyTopic(data: Topic): void {
  topic.value = data
  fillForm(data)
  submitError.value = ''
  fieldErrors.value = {}
  itemsError.value = ''
  itemsFieldErrors.value = {}
}

function goList(): void {
  void router.push('/topics')
}

async function loadTopic(): Promise<void> {
  submitError.value = ''
  fieldErrors.value = {}
  itemsError.value = ''
  itemsFieldErrors.value = {}
  loadError.value = ''
  if (topicId.value === null) {
    topic.value = null
    resetForm()
    return
  }
  loading.value = true
  try {
    const data = await getTopic(topicId.value)
    applyTopic(data)
  } catch (error) {
    topic.value = null
    loadError.value = errorMessage(error, '加载专题/合集详情失败')
  } finally {
    loading.value = false
  }
}

watch(
  [() => route.params.id, () => route.path],
  () => {
    void loadTopic()
  },
  { immediate: true },
)

function validateBasic(): string | null {
  const title = form.title.trim()
  if (!title) return '请输入标题'
  if (title.length > 120) return '标题不能超过 120 字符'
  if (form.subtitle.trim().length > 200) return '副标题不能超过 200 字符'
  if (form.summary.trim().length > 500) return '简介不能超过 500 字符'
  if (form.description.length > 20000) return '详细说明不能超过 20000 字符'
  if (form.cover_key.trim().length > 512) return '封面 key 长度不能超过 512 字符'
  if (!Number.isInteger(form.sort)) return '排序值必须为整数'
  return null
}

function validateItems(): string | null {
  if (items.value.length > 200) return '关联内容最多 200 条'
  const seen = new Set<string>()
  for (const item of items.value) {
    if (!Number.isInteger(item.content_id) || item.content_id < 1) {
      return '关联内容 ID 必须为正整数'
    }
    if (!Number.isInteger(item.sort)) return '条目排序值必须为整数'
    const key = `${item.content_type}:${item.content_id}`
    if (seen.has(key)) {
      return `关联内容重复：${optionLabel(TOPIC_CONTENT_TYPE_OPTIONS, item.content_type)} #${item.content_id}`
    }
    seen.add(key)
  }
  return null
}

function buildCreatePayload(): TopicCreateRequest {
  const payload: TopicCreateRequest = {
    kind: form.kind,
    title: form.title.trim(),
    mp_visible: form.mp_visible,
    sort: form.sort,
  }
  const subtitle = form.subtitle.trim()
  if (subtitle) payload.subtitle = subtitle
  const summary = form.summary.trim()
  if (summary) payload.summary = summary
  if (form.description.trim()) payload.description = form.description
  const coverKey = form.cover_key.trim()
  if (coverKey) payload.cover_key = coverKey
  return payload
}

function buildUpdatePayload(): TopicUpdateRequest {
  const current = topic.value
  const payload: TopicUpdateRequest = {}
  if (!current) return payload
  if (form.kind !== current.kind) payload.kind = form.kind
  const title = form.title.trim()
  if (title !== current.title) payload.title = title
  const subtitle = form.subtitle.trim()
  if (subtitle !== (current.subtitle ?? '')) payload.subtitle = subtitle || null
  const summary = form.summary.trim()
  if (summary !== (current.summary ?? '')) payload.summary = summary || null
  if (form.description !== (current.description ?? '')) {
    payload.description = form.description.trim() ? form.description : null
  }
  const coverKey = form.cover_key.trim()
  if (coverKey !== (current.cover_key ?? '')) payload.cover_key = coverKey || null
  const currentMpVisible = current.mp_visible !== false
  if (form.mp_visible !== currentMpVisible) payload.mp_visible = form.mp_visible
  if (form.sort !== current.sort) payload.sort = form.sort
  return payload
}

async function handleSaveBasic(): Promise<void> {
  if (savingBasic.value || !canEdit.value) return
  if (itemsDirty.value) {
    ElMessage.warning('有未保存的关联内容修改，请先保存关联内容后再保存基础信息')
    return
  }
  const message = validateBasic()
  if (message) {
    ElMessage.warning(message)
    return
  }
  savingBasic.value = true
  submitError.value = ''
  fieldErrors.value = {}
  try {
    if (isEdit.value && topicId.value !== null) {
      const payload = buildUpdatePayload()
      if (Object.keys(payload).length === 0) {
        ElMessage.info('没有需要保存的修改')
        return
      }
      const updated = await updateTopic(topicId.value, payload)
      applyTopic(updated)
      ElMessage.success('已保存')
    } else {
      const created = await createTopic(buildCreatePayload())
      applyTopic(created)
      ElMessage.success('已创建草稿，可继续维护关联内容')
      await router.replace({ name: 'topic-detail', params: { id: created.topic_id } })
    }
  } catch (error) {
    submitError.value = apiErrorText(error, '保存失败')
    fieldErrors.value = extractFieldErrors(error)
  } finally {
    savingBasic.value = false
  }
}

function handleAddItem(): void {
  if (!canEdit.value) return
  if (items.value.length >= 200) {
    ElMessage.warning('关联内容最多 200 条')
    return
  }
  const text = addContentId.value.trim()
  if (!/^\d+$/.test(text) || Number(text) < 1) {
    ElMessage.warning('请输入正整数内容 ID')
    return
  }
  const contentId = Number(text)
  if (!Number.isSafeInteger(contentId)) {
    ElMessage.warning('内容 ID 超出安全整数范围')
    return
  }
  if (!Number.isInteger(addSort.value)) {
    ElMessage.warning('排序值必须为整数')
    return
  }
  const duplicate = items.value.some(
    (item) => item.content_type === addContentType.value && item.content_id === contentId,
  )
  if (duplicate) {
    ElMessage.warning('同一专题内该内容已存在（content_type + content_id 不得重复）')
    return
  }
  items.value.push({
    key: `new-${itemSeq++}`,
    content_type: addContentType.value,
    content_id: contentId,
    sort: addSort.value,
    content_title: null,
    content_status: null,
    content_exists: null,
    created_at: null,
  })
  addContentId.value = ''
  addSort.value = 0
  itemsError.value = ''
  itemsFieldErrors.value = {}
}

function handleRemoveItem(key: string): void {
  if (!canEdit.value) return
  items.value = items.value.filter((item) => item.key !== key)
  itemsError.value = ''
  itemsFieldErrors.value = {}
}

async function handleSaveItems(): Promise<void> {
  if (savingItems.value || !canEdit.value || topicId.value === null) return
  if (basicDirty.value) {
    ElMessage.warning('有未保存的基础信息修改，请先保存基础信息后再保存关联内容')
    return
  }
  const message = validateItems()
  if (message) {
    ElMessage.warning(message)
    return
  }
  if (items.value.length === 0 && (topic.value?.item_count ?? 0) > 0) {
    try {
      await ElMessageBox.confirm(
        '当前关联内容将全部清空（items=[]，全量替换），确认清空并保存？',
        '清空关联内容',
        { type: 'warning', confirmButtonText: '确认清空保存', cancelButtonText: '取消' },
      )
    } catch {
      // 用户取消确认，直接返回
      return
    }
  }
  savingItems.value = true
  itemsError.value = ''
  itemsFieldErrors.value = {}
  try {
    const updated = await replaceTopicItems(topicId.value, {
      items: items.value.map((item) => ({
        content_type: item.content_type,
        content_id: item.content_id,
        sort: item.sort,
      })),
    })
    applyTopic(updated)
    ElMessage.success(`关联内容已保存（共 ${updated.item_count} 条）`)
  } catch (error) {
    itemsError.value = apiErrorText(error, '保存关联内容失败')
    itemsFieldErrors.value = extractFieldErrors(error)
  } finally {
    savingItems.value = false
  }
}

async function handlePublish(): Promise<void> {
  if (!topic.value || !canPublish.value || actionLoading.value) return
  if (basicDirty.value || itemsDirty.value) {
    ElMessage.warning('有未保存的修改，请先保存后再发布')
    return
  }
  try {
    await ElMessageBox.confirm(
      `确认发布「${topic.value.title}」？发布后直接生效、C 端立即可见（发布前需标题非空且至少 1 条关联内容），并写入审计日志 topic.publish。`,
      '发布专题/合集',
      { type: 'warning', confirmButtonText: '确认发布', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  actionLoading.value = 'publish'
  try {
    const updated = await publishTopic(topic.value.topic_id)
    applyTopic(updated)
    ElMessage.success('已发布')
  } catch {
    // 错误（如 422/40001 字段 items）提示由请求层统一处理
  } finally {
    actionLoading.value = null
  }
}

async function handleOffline(): Promise<void> {
  if (!topic.value || !canPublish.value || actionLoading.value) return
  try {
    await ElMessageBox.confirm(
      `确认下线「${topic.value.title}」？下线后 C 端立即不可见（保留记录不物理删除），并写入审计日志 topic.offline。`,
      '下线专题/合集',
      { type: 'warning', confirmButtonText: '确认下线', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  actionLoading.value = 'offline'
  try {
    const updated = await offlineTopic(topic.value.topic_id)
    applyTopic(updated)
    ElMessage.success('已下线')
  } catch {
    // 错误（如 409/40902 非 published 状态）提示由请求层统一处理
  } finally {
    actionLoading.value = null
  }
}

function computeSha256(file: File): Promise<string> {
  return file
    .arrayBuffer()
    .then((buffer) => {
      if (!globalThis.crypto?.subtle) {
        throw new Error('当前浏览器不支持 SHA-256 计算')
      }
      return crypto.subtle.digest('SHA-256', buffer)
    })
    .then((digest) =>
      Array.from(new Uint8Array(digest))
        .map((byte) => byte.toString(16).padStart(2, '0'))
        .join(''),
    )
}

async function handleCoverChange(uploadFile: UploadFile): Promise<void> {
  const file = uploadFile.raw
  if (!file || coverUploading.value || savingBasic.value) return
  if (file.size <= 0) {
    ElMessage.warning('封面文件不能为空')
    return
  }
  if (file.type && !file.type.startsWith('image/')) {
    ElMessage.warning('封面请选择图片文件')
    return
  }
  coverUploading.value = true
  try {
    const checksum = await computeSha256(file)
    const signature = await requestUploadSignature({
      filename: file.name,
      content_type: file.type || 'application/octet-stream',
      size_bytes: file.size,
      checksum_sha256: checksum,
      purpose: 'topic_cover',
    })
    const provider = signature.provider ?? 'cos'
    if (provider === 'local') {
      await uploadLocalBinary(signature.upload_url, file)
    } else {
      await uploadToCos(signature, file)
    }
    const callback = await uploadCallback({
      storage_key: signature.storage_key,
      size_bytes: file.size,
      checksum_sha256: checksum,
      mime_type: file.type || undefined,
    })
    if (callback.status !== 'ready') {
      throw new Error(`上传回调状态异常：${callback.status}`)
    }
    releaseCoverObjectUrl()
    coverObjectUrl = URL.createObjectURL(file)
    form.cover_key = callback.storage_key
    form.cover_url = coverObjectUrl
    ElMessage.success('封面已上传，保存后生效')
  } catch (error) {
    ElMessage.error(errorMessage(error, '封面上传失败'))
  } finally {
    coverUploading.value = false
  }
}

function onCoverChange(uploadFile: UploadFile): void {
  void handleCoverChange(uploadFile)
}

function handleCoverKeyInput(): void {
  releaseCoverObjectUrl()
  form.cover_url = ''
}

function clearCover(): void {
  releaseCoverObjectUrl()
  form.cover_key = ''
  form.cover_url = ''
}

function contentStatusTag(status?: string | null): 'info' | 'success' | 'warning' {
  if (status === 'published') return 'success'
  if (status === 'offline') return 'warning'
  return 'info'
}

onBeforeUnmount(() => {
  releaseCoverObjectUrl()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="head-left">
        <el-button text size="small" class="back-btn" @click="goList">
          <el-icon><ArrowLeft /></el-icon>
          返回专题合集
        </el-button>
        <div class="title-row">
          <h1>{{ pageTitle }}</h1>
          <el-tag :type="statusTagType" size="small" effect="light">{{ statusText }}</el-tag>
          <span class="contract-badge">契约 {{ adminContractVersion }}</span>
        </div>
        <p class="sub">
          专题与合集同表（topic.kind=topic|collection）；基础信息走 PATCH，关联内容走 PUT items 全量替换；发布直接生效不设独立审核（D-022）。
        </p>
        <div v-if="isEdit && topic" class="meta-row">
          <span class="meta-chip">ID：<span class="mono">#{{ topic.topic_id }}</span></span>
          <span class="meta-chip">类型：{{ optionLabel(TOPIC_KIND_OPTIONS, topic.kind) }}</span>
          <span class="meta-chip">条目数：<span class="mono">{{ topic.item_count }}</span></span>
          <span class="meta-chip">
            小程序可见：{{ topic.mp_visible === false ? '不可见（仅小程序隐藏）' : '可见' }}
          </span>
          <span class="meta-chip">创建人：<span class="mono">#{{ topic.created_by }}</span></span>
          <span class="meta-chip">发布时间：<span class="mono">{{ formatDateTime(topic.published_at) }}</span></span>
          <span class="meta-chip">最近更新：<span class="mono">{{ formatDateTime(topic.updated_at) }}</span></span>
        </div>
      </div>
      <div class="page-actions">
        <el-button
          v-if="isEdit"
          :icon="Refresh"
          :loading="loading"
          :disabled="savingBasic || savingItems || coverUploading || actionLoading !== null"
          @click="loadTopic"
        >
          刷新
        </el-button>
        <el-button
          v-if="canPublish && topic && topic.status !== 'published'"
          type="success"
          :loading="actionLoading === 'publish'"
          :disabled="savingBasic || savingItems || coverUploading || actionLoading !== null"
          @click="handlePublish"
        >
          发布
        </el-button>
        <el-button
          v-if="canPublish && topic && topic.status === 'published'"
          type="danger"
          plain
          :loading="actionLoading === 'offline'"
          :disabled="savingBasic || savingItems || coverUploading || actionLoading !== null"
          @click="handleOffline"
        >
          下线
        </el-button>
        <el-button
          v-if="canEdit"
          type="primary"
          :loading="savingBasic"
          :disabled="coverUploading || savingItems || actionLoading !== null"
          @click="handleSaveBasic"
        >
          {{ isEdit ? '保存基础信息' : '创建草稿' }}
        </el-button>
      </div>
    </header>

    <div v-if="loadError" class="card message-card error-card">
      <span class="message-text">{{ loadError }}</span>
      <div class="message-actions">
        <el-button size="small" @click="goList">返回列表</el-button>
        <el-button v-if="isEdit" size="small" type="primary" @click="loadTopic">重试加载</el-button>
      </div>
    </div>

    <div v-else-if="isEdit && !topic" class="card message-card" v-loading="true">
      <span class="message-text">正在加载专题详情…</span>
    </div>

    <template v-else>
      <div class="card">
        <div class="card-head">
          <h2>基础信息</h2>
          <span class="hint">POST /topics 创建草稿；PATCH /topics/{topic_id} 局部更新</span>
        </div>
        <div class="card-body">
          <el-alert
            v-if="submitError"
            class="form-alert"
            :title="submitError"
            type="error"
            show-icon
            :closable="false"
          />
          <el-alert
            v-if="Object.keys(fieldErrors).length"
            class="form-alert"
            type="warning"
            show-icon
            :closable="false"
            title="字段校验失败（422 data.fields）"
          >
            <ul class="field-error-list">
              <li v-for="(messages, field) in fieldErrors" :key="field">
                <span class="mono">{{ field }}</span>：{{ messages.join('；') }}
              </li>
            </ul>
          </el-alert>

          <el-form label-position="top" @submit.prevent>
            <div class="form-grid">
              <el-form-item label="类型 kind">
                <el-select v-model="form.kind" :disabled="!canEdit || savingBasic" placeholder="请选择类型">
                  <el-option
                    v-for="item in TOPIC_KIND_OPTIONS"
                    :key="item.value"
                    :label="`${item.label}（${item.value}）`"
                    :value="item.value"
                  />
                </el-select>
                <p class="form-hint">同表 kind 区分专题/合集（推荐口径，待 TP-01 确认）。</p>
              </el-form-item>
              <el-form-item label="排序值 sort">
                <el-input-number
                  v-model="form.sort"
                  :step="1"
                  :precision="0"
                  :disabled="!canEdit || savingBasic"
                />
                <p class="form-hint">越大越靠前；列表默认按 sort desc, topic_id desc 排序。</p>
              </el-form-item>
            </div>

            <el-form-item label="标题" required>
              <el-input
                v-model="form.title"
                maxlength="120"
                show-word-limit
                :disabled="!canEdit || savingBasic"
                placeholder="请输入标题（1–120 字符）"
              />
            </el-form-item>

            <el-form-item label="副标题">
              <el-input
                v-model="form.subtitle"
                maxlength="200"
                show-word-limit
                :disabled="!canEdit || savingBasic"
                placeholder="可选，最长 200 字符"
              />
            </el-form-item>

            <el-form-item label="简介">
              <el-input
                v-model="form.summary"
                type="textarea"
                :rows="3"
                maxlength="500"
                show-word-limit
                :disabled="!canEdit || savingBasic"
                placeholder="可选，最长 500 字符"
              />
            </el-form-item>

            <el-form-item label="详细说明">
              <el-input
                v-model="form.description"
                type="textarea"
                :rows="6"
                maxlength="20000"
                show-word-limit
                :disabled="!canEdit || savingBasic"
                placeholder="纯文本说明（最长 20000 字符，不接受 HTML）"
              />
            </el-form-item>

            <el-form-item label="封面">
              <div class="cover-field">
                <div v-if="form.cover_url" class="cover-preview">
                  <img :src="form.cover_url" alt="封面预览" />
                </div>
                <div class="cover-controls">
                  <div class="cover-actions">
                    <el-upload
                      v-if="canEdit"
                      :show-file-list="false"
                      :auto-upload="false"
                      accept="image/*"
                      :disabled="coverUploading || savingBasic"
                      :on-change="onCoverChange"
                    >
                      <el-button :icon="Upload" :loading="coverUploading" :disabled="savingBasic">
                        {{ form.cover_key ? '更换封面' : '上传封面' }}
                      </el-button>
                    </el-upload>
                    <el-button
                      v-if="canEdit && form.cover_key"
                      text
                      type="danger"
                      :disabled="coverUploading || savingBasic"
                      @click="clearCover"
                    >
                      移除封面
                    </el-button>
                  </div>
                  <el-input
                    v-model="form.cover_key"
                    maxlength="512"
                    :disabled="!canEdit || coverUploading || savingBasic"
                    placeholder="cover_key：上传后自动填充，也可粘贴已上传对象 key"
                    @input="handleCoverKeyInput"
                  />
                </div>
              </div>
              <p class="form-hint">封面走签名直传私有桶，接口只提交 cover_key；列表/详情返回 cover_url 短时签名地址。</p>
            </el-form-item>

            <el-form-item label="小程序可见（mp_visible）">
              <div class="switch-row">
                <el-switch
                  v-model="form.mp_visible"
                  :disabled="!canEdit || savingBasic"
                  active-text="小程序可见"
                  inactive-text="仅小程序隐藏"
                />
                <span class="form-hint">
                  默认开启；关闭仅影响小程序渠道（D-026 口径），APP/H5/WEB 不受影响。
                </span>
              </div>
            </el-form-item>
          </el-form>
        </div>
      </div>

      <div v-if="isEdit" class="card">
        <div class="card-head">
          <h2>关联内容条目</h2>
          <span class="hint">
            PUT /topics/{topic_id}/items 全量替换（0..200 条，空数组清空，按 sort 升序）
          </span>
          <el-button
            class="right"
            type="primary"
            size="small"
            :loading="savingItems"
            :disabled="!canEdit || savingBasic || actionLoading !== null"
            @click="handleSaveItems"
          >
            保存关联内容
          </el-button>
        </div>
        <div class="card-body">
          <el-alert
            v-if="itemsError"
            class="form-alert"
            :title="itemsError"
            type="error"
            show-icon
            :closable="false"
          />
          <el-alert
            v-if="Object.keys(itemsFieldErrors).length"
            class="form-alert"
            type="warning"
            show-icon
            :closable="false"
            title="字段校验失败（422 data.fields）"
          >
            <ul class="field-error-list">
              <li v-for="(messages, field) in itemsFieldErrors" :key="field">
                <span class="mono">{{ field }}</span>：{{ messages.join('；') }}
              </li>
            </ul>
          </el-alert>

          <div v-if="canEdit" class="add-item-row">
            <el-select v-model="addContentType" class="add-type-select" placeholder="内容类型">
              <el-option
                v-for="item in TOPIC_CONTENT_TYPE_OPTIONS"
                :key="item.value"
                :label="`${item.label}（${item.value}）`"
                :value="item.value"
              />
            </el-select>
            <el-input
              v-model="addContentId"
              class="add-id-input"
              maxlength="19"
              placeholder="内容 ID（正整数）"
              @keyup.enter="handleAddItem"
            />
            <el-input-number v-model="addSort" :step="1" :precision="0" controls-position="right" />
            <el-button type="primary" plain :icon="Plus" @click="handleAddItem">添加条目</el-button>
            <span class="form-hint">
              素材对应 resource.resource_id；资讯/周报对应 article.article_id（周报须 type=weekly）
            </span>
          </div>

          <el-table :data="items" row-key="key" empty-text="暂无关联内容（发布前需至少 1 条）">
            <el-table-column label="排序 sort" width="140">
              <template #default="{ row }">
                <el-input-number
                  v-model="row.sort"
                  size="small"
                  :step="1"
                  :precision="0"
                  controls-position="right"
                  :disabled="!canEdit || savingItems"
                />
              </template>
            </el-table-column>
            <el-table-column label="内容类型" width="120">
              <template #default="{ row }">
                <el-tag type="info" size="small" effect="plain">
                  {{ optionLabel(TOPIC_CONTENT_TYPE_OPTIONS, row.content_type) }}
                </el-tag>
              </template>
            </el-table-column>
            <el-table-column label="内容 ID" width="110">
              <template #default="{ row }">
                <span class="mono">#{{ row.content_id }}</span>
              </template>
            </el-table-column>
            <el-table-column label="当前标题" min-width="200">
              <template #default="{ row }">
                <template v-if="row.content_exists === null">
                  <span class="muted">待保存后校验</span>
                </template>
                <template v-else-if="row.content_exists === false">
                  <el-tag type="danger" size="small" effect="light">目标内容不存在</el-tag>
                </template>
                <template v-else>
                  {{ row.content_title || '—' }}
                </template>
              </template>
            </el-table-column>
            <el-table-column label="当前状态" width="110">
              <template #default="{ row }">
                <el-tag
                  v-if="row.content_status"
                  :type="contentStatusTag(row.content_status)"
                  size="small"
                  effect="light"
                >
                  {{ optionLabel(TOPIC_CONTENT_STATUS_OPTIONS, row.content_status) }}
                </el-tag>
                <span v-else class="muted">—</span>
              </template>
            </el-table-column>
            <el-table-column label="关联时间" width="150">
              <template #default="{ row }">
                <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="操作" width="90" fixed="right">
              <template #default="{ row }">
                <el-button
                  link
                  type="danger"
                  size="small"
                  :disabled="!canEdit || savingItems"
                  @click="handleRemoveItem(row.key)"
                >
                  移除
                </el-button>
              </template>
            </el-table-column>
          </el-table>

          <p class="form-hint items-hint">
            共 {{ items.length }} 条（上限 200）；同一请求内 (content_type, content_id) 不得重复；保存时服务端同步
            topic.item_count。C 端仅展示已发布且当前端可见的内容，不要求目标内容已发布。
          </p>
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.head-left {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  min-width: 0;
}

.back-btn {
  padding: 0;
  margin-bottom: var(--space-2);
}

.title-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.title-row h1 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-page);
  font-weight: var(--font-weight-strong);
}

.contract-badge {
  padding: 1px var(--space-2);
  color: var(--accent);
  font-size: var(--font-size-2xs);
  background: var(--primary-soft);
  border-radius: var(--radius-sm);
}

.sub {
  margin: var(--space-1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.meta-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
  margin-top: var(--space-3);
}

.meta-chip {
  padding: 2px var(--space-3);
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
}

.form-alert {
  margin-bottom: var(--space-5);
}

.field-error-list {
  padding-left: var(--space-6);
  margin: var(--space-2) 0 0;
  font-size: var(--font-size-xs);
  line-height: 1.7;
}

.form-hint {
  margin: var(--space-1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
}

.cover-field {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-5);
  width: 100%;
}

.cover-preview {
  flex: 0 0 auto;
  width: 168px;
  height: 104px;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
}

.cover-preview img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.cover-controls {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: var(--space-3);
  min-width: 220px;
}

.cover-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.switch-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.add-item-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
  margin-bottom: var(--space-4);
}

.add-type-select {
  width: 150px;
}

.add-id-input {
  width: 180px;
}

.items-hint {
  margin-top: var(--space-3);
}

.message-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-4);
  padding: var(--space-8) var(--space-6);
  min-height: 120px;
}

.message-text {
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.error-card .message-text {
  color: var(--red);
}

.message-actions {
  display: flex;
  gap: var(--space-3);
}
</style>
