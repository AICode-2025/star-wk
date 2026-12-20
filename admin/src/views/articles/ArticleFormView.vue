<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox, type UploadFile } from 'element-plus'
import { ArrowLeft, Refresh, Upload, View } from '@element-plus/icons-vue'
import {
  createArticle,
  getArticle,
  offlineArticle,
  previewArticle,
  publishArticle,
  updateArticle,
} from '@/api/articles'
import { listAllArticleCategories } from '@/api/articleCategories'
import {
  requestUploadSignature,
  uploadCallback,
  uploadLocalBinary,
  uploadToCos,
} from '@/api/uploads'
import { errorMessage } from '@/api/http'
import { useUserStore } from '@/stores'
import type {
  Article,
  ArticleCategory,
  ArticleCreateRequest,
  ArticleType,
  ArticleUpdateRequest,
} from '@/types'
import {
  ARTICLE_SOURCE_TYPE_OPTIONS,
  ARTICLE_STATUS_OPTIONS,
  ARTICLE_STATUS_TAG,
  ARTICLE_TYPE_OPTIONS,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, type FieldErrors } from '@/utils/errors'
import { articleComplianceNotice, complianceErrorLabel, extractComplianceBlock } from '@/utils/compliance'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()
const adminContractVersion = __ADMIN_CONTRACT_VERSION__

const articleId = computed<number | null>(() => {
  const raw = route.params.id
  if (typeof raw !== 'string' || !/^\d+$/.test(raw)) return null
  return Number(raw)
})
const isEdit = computed(() => articleId.value !== null)
const isWeeklyRoute = computed(() => route.path.startsWith('/weeklies'))

const loading = ref(false)
const loadError = ref('')
const saving = ref(false)
const previewLoading = ref(false)
const coverUploading = ref(false)
const actionLoading = ref<'publish' | 'offline' | null>(null)
const submitError = ref('')
const fieldErrors = ref<FieldErrors>({})

const article = ref<Article | null>(null)
const articleCategories = ref<ArticleCategory[]>([])
const previewHtml = ref('')
const previewMd = ref('')
const baseline = ref('')
let coverObjectUrl = ''

const form = reactive({
  category_id: '' as number | '',
  title: '',
  summary: '',
  cover_key: '',
  cover_url: '',
  tags: [] as string[],
  content_md: '',
  issue_no: '',
  period_start: '',
  period_end: '',
})

const canEdit = computed(() => userStore.hasPermission('article.edit'))
const canPublish = computed(() => userStore.hasPermission('article.publish'))
const weeklyContext = computed(() =>
  article.value ? article.value.type === 'weekly' : isWeeklyRoute.value,
)
const formType = computed<ArticleType>(() =>
  article.value?.type ?? (isWeeklyRoute.value ? 'weekly' : 'article'),
)

const pageTitle = computed(() => {
  if (isEdit.value) return weeklyContext.value ? '周报编辑' : '资讯编辑'
  return isWeeklyRoute.value ? '新建周报' : '新建资讯'
})
const statusText = computed(() =>
  article.value ? optionLabel(ARTICLE_STATUS_OPTIONS, article.value.status) : '未保存草稿',
)
const statusTagType = computed(() =>
  article.value ? ARTICLE_STATUS_TAG[article.value.status] : 'info',
)
const previewStale = computed(() =>
  previewHtml.value.length > 0 && previewMd.value !== form.content_md,
)

function normalizedTags(): string[] {
  const result: string[] = []
  for (const raw of form.tags) {
    const tag = String(raw).trim()
    if (!tag) continue
    if (!result.includes(tag)) result.push(tag)
  }
  return result
}

function snapshot(): string {
  return JSON.stringify({
    category_id: form.category_id === '' ? null : form.category_id,
    title: form.title.trim(),
    summary: form.summary.trim(),
    cover_key: form.cover_key.trim(),
    tags: normalizedTags(),
    content_md: form.content_md,
    issue_no: form.issue_no.trim(),
    period_start: form.period_start || '',
    period_end: form.period_end || '',
  })
}

const dirty = computed(() => snapshot() !== baseline.value)

function releaseCoverObjectUrl(): void {
  if (coverObjectUrl) {
    URL.revokeObjectURL(coverObjectUrl)
    coverObjectUrl = ''
  }
}

function resetForm(): void {
  releaseCoverObjectUrl()
  form.category_id = ''
  form.title = ''
  form.summary = ''
  form.cover_key = ''
  form.cover_url = ''
  form.tags = []
  form.content_md = ''
  form.issue_no = ''
  form.period_start = ''
  form.period_end = ''
  previewHtml.value = ''
  previewMd.value = ''
  baseline.value = snapshot()
}

function fillForm(data: Article): void {
  releaseCoverObjectUrl()
  form.category_id = typeof data.category_id === 'number' ? data.category_id : ''
  form.title = data.title ?? ''
  form.summary = data.summary ?? ''
  form.cover_key = data.cover_key ?? ''
  form.cover_url = data.cover_url ?? ''
  form.tags = Array.isArray(data.tags) ? [...data.tags] : []
  form.content_md = data.content_md ?? ''
  form.issue_no = data.issue_no ?? ''
  form.period_start = data.period_start ?? ''
  form.period_end = data.period_end ?? ''
  previewHtml.value = data.content_html ?? ''
  previewMd.value = data.content_md ?? ''
  baseline.value = snapshot()
}

async function loadCategories(): Promise<void> {
  try {
    articleCategories.value = await listAllArticleCategories()
  } catch {
    // 分类加载失败提示由请求层统一处理，清空后按未归类展示
    articleCategories.value = []
  }
}

function goList(): void {
  void router.push(weeklyContext.value ? '/weeklies' : '/articles')
}

async function loadArticle(): Promise<void> {
  submitError.value = ''
  fieldErrors.value = {}
  loadError.value = ''
  if (articleId.value === null) {
    article.value = null
    resetForm()
    return
  }
  loading.value = true
  try {
    const data = await getArticle(articleId.value)
    article.value = data
    fillForm(data)
  } catch (error) {
    article.value = null
    loadError.value = errorMessage(error, '加载资讯详情失败')
  } finally {
    loading.value = false
  }
}

watch(
  [() => route.params.id, () => route.path],
  () => {
    void loadArticle()
  },
  { immediate: true },
)

function validate(): string | null {
  const title = form.title.trim()
  if (!title) return '请输入标题'
  if (title.length > 255) return '标题不能超过 255 字符'
  if (form.summary.length > 500) return '摘要不能超过 500 字符'
  if (!form.content_md.trim()) return '请输入 Markdown 正文'
  const tags = normalizedTags()
  if (tags.length > 20) return '标签最多 20 个'
  if (tags.some((tag) => tag.length > 32)) return '单个标签长度不能超过 32 字符'
  if (form.cover_key.trim().length > 512) return '封面 key 长度不能超过 512 字符'
  if (formType.value === 'weekly') {
    const issueNo = form.issue_no.trim()
    if (!issueNo) return '周报必须填写期号 issue_no'
    if (issueNo.length > 32) return '周报期号不能超过 32 字符'
    const hasStart = Boolean(form.period_start)
    const hasEnd = Boolean(form.period_end)
    if (hasStart !== hasEnd) return '周期开始日期与结束日期必须成对提供'
    if (hasStart && hasEnd && form.period_start > form.period_end) {
      return '周期开始日期不能晚于结束日期'
    }
  }
  return null
}

function buildCreatePayload(): ArticleCreateRequest {
  const payload: ArticleCreateRequest = {
    type: formType.value,
    title: form.title.trim(),
    content_md: form.content_md,
    tags: normalizedTags(),
  }
  if (form.category_id !== '') payload.category_id = form.category_id
  const summary = form.summary.trim()
  if (summary) payload.summary = summary
  const coverKey = form.cover_key.trim()
  if (coverKey) payload.cover_key = coverKey
  if (formType.value === 'weekly') {
    payload.issue_no = form.issue_no.trim()
    if (form.period_start && form.period_end) {
      payload.period_start = form.period_start
      payload.period_end = form.period_end
    }
  }
  return payload
}

function buildUpdatePayload(): ArticleUpdateRequest {
  const current = article.value
  const payload: ArticleUpdateRequest = {}
  const categoryId = form.category_id === '' ? null : form.category_id
  if (!current || categoryId !== (current.category_id ?? null)) payload.category_id = categoryId
  const title = form.title.trim()
  if (!current || title !== current.title) payload.title = title
  const summary = form.summary.trim()
  if (!current || summary !== (current.summary ?? '')) payload.summary = summary
  const coverKey = form.cover_key.trim()
  if (!current || coverKey !== (current.cover_key ?? '')) payload.cover_key = coverKey
  const tags = normalizedTags()
  if (!current || JSON.stringify(tags) !== JSON.stringify(current.tags ?? [])) payload.tags = tags
  if (!current || form.content_md !== current.content_md) payload.content_md = form.content_md
  if (formType.value === 'weekly') {
    const issueNo = form.issue_no.trim()
    if (!current || issueNo !== (current.issue_no ?? '')) payload.issue_no = issueNo
    const periodStart = form.period_start || null
    const periodEnd = form.period_end || null
    if (!current || periodStart !== (current.period_start ?? null)) payload.period_start = periodStart
    if (!current || periodEnd !== (current.period_end ?? null)) payload.period_end = periodEnd
  }
  return payload
}

async function handleSubmit(): Promise<void> {
  if (saving.value || !canEdit.value) return
  const message = validate()
  if (message) {
    ElMessage.warning(message)
    return
  }
  saving.value = true
  submitError.value = ''
  fieldErrors.value = {}
  try {
    if (isEdit.value && articleId.value !== null) {
      const payload = buildUpdatePayload()
      if (Object.keys(payload).length === 0) {
        ElMessage.info('没有需要保存的修改')
        return
      }
      const updated = await updateArticle(articleId.value, payload)
      article.value = updated
      fillForm(updated)
      ElMessage.success('已保存')
    } else {
      const created = await createArticle(buildCreatePayload())
      article.value = created
      fillForm(created)
      ElMessage.success(formType.value === 'weekly' ? '周报已创建（草稿）' : '资讯已创建（草稿）')
      const targetName = formType.value === 'weekly' ? 'weekly-detail' : 'article-detail'
      await router.replace({ name: targetName, params: { id: created.article_id } })
    }
  } catch (error) {
    submitError.value = apiErrorText(error, '保存失败')
    fieldErrors.value = extractFieldErrors(error)
  } finally {
    saving.value = false
  }
}

async function handlePreview(): Promise<void> {
  if (previewLoading.value || !canEdit.value) return
  if (!form.content_md.trim()) {
    ElMessage.warning('请先输入 Markdown 正文')
    return
  }
  previewLoading.value = true
  try {
    const data = await previewArticle({ content_md: form.content_md })
    previewHtml.value = data.content_html
    previewMd.value = form.content_md
  } catch {
    // 错误提示由请求层统一处理
  } finally {
    previewLoading.value = false
  }
}

function computeSha256(file: File): Promise<string> {
  return file.arrayBuffer().then((buffer) => {
    if (!globalThis.crypto?.subtle) {
      throw new Error('当前浏览器不支持 SHA-256 计算')
    }
    return crypto.subtle.digest('SHA-256', buffer)
  }).then((digest) =>
    Array.from(new Uint8Array(digest))
      .map((byte) => byte.toString(16).padStart(2, '0'))
      .join(''),
  )
}

async function handleCoverChange(uploadFile: UploadFile): Promise<void> {
  const file = uploadFile.raw
  if (!file || coverUploading.value || saving.value) return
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
      purpose: 'article_cover',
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

async function handlePublish(): Promise<void> {
  if (!article.value || !canPublish.value || actionLoading.value) return
  if (dirty.value) {
    ElMessage.warning('有未保存的修改，请先保存后再发布')
    return
  }
  try {
    await ElMessageBox.confirm(
      `确认发布「${article.value.title}」？发布后直接生效、C 端立即可见，并写入审计日志。`,
      weeklyContext.value ? '发布周报' : '发布资讯',
      { type: 'warning', confirmButtonText: '确认发布', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  actionLoading.value = 'publish'
  try {
    const updated = await publishArticle(article.value.article_id)
    article.value = updated
    fillForm(updated)
    const notice = articleComplianceNotice(updated)
    if (notice) {
      ElMessage({
        type: notice.type,
        message: notice.text,
        duration: 8000,
        showClose: true,
      })
    } else {
      ElMessage.success('已发布')
    }
  } catch (error) {
    const block = extractComplianceBlock(error)
    if (block) {
      ElMessage.error(
        `${complianceErrorLabel(block.error_code)}：${block.reason || '命中合规规则'}（命中 ${block.hits.length} 条）`,
      )
    }
    // 其他错误提示由请求层统一处理
  } finally {
    actionLoading.value = null
  }
}

async function handleOffline(): Promise<void> {
  if (!article.value || !canPublish.value || actionLoading.value) return
  try {
    await ElMessageBox.confirm(
      `确认下线「${article.value.title}」？下线后 C 端立即不可见（保留记录不物理删除），并写入审计日志。`,
      weeklyContext.value ? '下线周报' : '下线资讯',
      { type: 'warning', confirmButtonText: '确认下线', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  actionLoading.value = 'offline'
  try {
    const updated = await offlineArticle(article.value.article_id)
    article.value = updated
    fillForm(updated)
    ElMessage.success('已下线')
  } catch {
    // 错误提示由请求层统一处理
  } finally {
    actionLoading.value = null
  }
}

onMounted(() => {
  void loadCategories()
})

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
          返回{{ weeklyContext ? '周报管理' : '资讯列表' }}
        </el-button>
        <div class="title-row">
          <h1>{{ pageTitle }}</h1>
          <el-tag :type="statusTagType" size="small" effect="light">{{ statusText }}</el-tag>
          <span class="contract-badge">契约 {{ adminContractVersion }}</span>
        </div>
        <p class="sub">
          {{
            weeklyContext
              ? '周报（type=weekly）：期号唯一 + 覆盖周期成对校验；Markdown 正文保存/预览由服务端统一渲染。'
              : '资讯（type=article）：Markdown 正文为编辑真源，发布直接生效不设独立审核。'
          }}
        </p>
        <div v-if="isEdit && article" class="meta-row">
          <span class="meta-chip">类型：{{ optionLabel(ARTICLE_TYPE_OPTIONS, article.type) }}</span>
          <span class="meta-chip">来源：{{ optionLabel(ARTICLE_SOURCE_TYPE_OPTIONS, article.source_type) }}</span>
          <span class="meta-chip">
            小程序可见：{{ article.mp_visible === false ? '继承不可见' : '可见' }}
          </span>
          <span v-if="article.mp_compliance" class="meta-chip">
            小程序合规：{{ article.mp_compliance.status }}
          </span>
          <span v-if="article.source_ref" class="meta-chip">
            来源引用：<span class="mono">{{ article.source_ref }}</span>
          </span>
          <span class="meta-chip">发布时间：<span class="mono">{{ formatDateTime(article.published_at) }}</span></span>
          <span class="meta-chip">最近更新：<span class="mono">{{ formatDateTime(article.updated_at) }}</span></span>
        </div>
      </div>
      <div class="page-actions">
        <el-button
          v-if="isEdit"
          :icon="Refresh"
          :loading="loading"
          :disabled="saving || coverUploading || actionLoading !== null"
          @click="loadArticle"
        >
          刷新
        </el-button>
        <el-button
          v-if="canPublish && article && article.status !== 'published'"
          type="success"
          :loading="actionLoading === 'publish'"
          :disabled="saving || coverUploading || actionLoading !== null"
          @click="handlePublish"
        >
          发布
        </el-button>
        <el-button
          v-if="canPublish && article && article.status === 'published'"
          type="danger"
          plain
          :loading="actionLoading === 'offline'"
          :disabled="saving || coverUploading || actionLoading !== null"
          @click="handleOffline"
        >
          下线
        </el-button>
        <el-button
          v-if="canEdit"
          type="primary"
          :loading="saving"
          :disabled="coverUploading || actionLoading !== null"
          @click="handleSubmit"
        >
          {{ isEdit ? '保存修改' : '创建草稿' }}
        </el-button>
      </div>
    </header>

    <div v-if="loadError" class="card message-card error-card">
      <span class="message-text">{{ loadError }}</span>
      <div class="message-actions">
        <el-button size="small" @click="goList">返回列表</el-button>
        <el-button v-if="isEdit" size="small" type="primary" @click="loadArticle">重试加载</el-button>
      </div>
    </div>

    <div v-else-if="isEdit && !article" class="card message-card" v-loading="true">
      <span class="message-text">正在加载内容…</span>
    </div>

    <template v-else>
      <div class="card">
        <div class="card-head">
          <h2>基础信息</h2>
          <span class="hint">
            {{ weeklyContext ? 'type=weekly' : 'type=article' }}；标题与 Markdown 正文必填
          </span>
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
              <el-form-item label="标题" required>
                <el-input
                  v-model="form.title"
                  maxlength="255"
                  show-word-limit
                  :disabled="!canEdit || saving"
                  placeholder="请输入标题"
                />
              </el-form-item>
              <el-form-item label="标签">
                <el-select
                  v-model="form.tags"
                  multiple
                  filterable
                  allow-create
                  default-first-option
                  :reserve-keyword="false"
                  :disabled="!canEdit || saving"
                  placeholder="输入标签后回车，最多 20 个"
                />
                <p class="form-hint">字符串数组，单项 1–32 字符，最多 20 个；保存时自动去重。</p>
              </el-form-item>
            </div>

            <el-form-item label="所属资讯分类/栏目（category_id，D-026）">
              <el-select
                v-model="form.category_id"
                class="category-select"
                clearable
                filterable
                :disabled="!canEdit || saving"
                placeholder="未归类（可选）"
              >
                <el-option label="未归类（不设置）" value="" />
                <el-option
                  v-for="item in articleCategories"
                  :key="item.category_id"
                  :label="item.name"
                  :value="item.category_id"
                />
              </el-select>
              <p class="form-hint">
                可选；分类设为小程序不可见时，归属该分类的内容在小程序端继承隐藏，APP/H5/WEB 不受影响。
              </p>
            </el-form-item>

            <el-form-item label="摘要">
              <el-input
                v-model="form.summary"
                type="textarea"
                :rows="3"
                maxlength="500"
                show-word-limit
                :disabled="!canEdit || saving"
                placeholder="可选，用于列表与检索（最长 500 字符）"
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
                      :disabled="coverUploading || saving"
                      :on-change="onCoverChange"
                    >
                      <el-button :icon="Upload" :loading="coverUploading" :disabled="saving">
                        {{ form.cover_key ? '更换封面' : '上传封面' }}
                      </el-button>
                    </el-upload>
                    <el-button
                      v-if="canEdit && form.cover_key"
                      text
                      type="danger"
                      :disabled="coverUploading || saving"
                      @click="clearCover"
                    >
                      移除封面
                    </el-button>
                  </div>
                  <el-input
                    v-model="form.cover_key"
                    maxlength="512"
                    :disabled="!canEdit || coverUploading || saving"
                    placeholder="cover_key：上传后自动填充，也可粘贴已上传对象 key"
                    @input="handleCoverKeyInput"
                  />
                </div>
              </div>
              <p class="form-hint">封面走签名直传私有桶，接口只提交 cover_key；列表/详情返回 cover_url 短时签名地址。</p>
            </el-form-item>

            <template v-if="weeklyContext">
              <div class="card-head sub-head">
                <h2>周报信息</h2>
                <span class="hint">type=weekly 时 issue_no 必填且唯一；period_start / period_end 成对提供</span>
              </div>
              <div class="form-grid-3">
                <el-form-item label="期号 issue_no" required>
                  <el-input
                    v-model="form.issue_no"
                    maxlength="32"
                    :disabled="!canEdit || saving"
                    placeholder="如 2026-W51"
                  />
                </el-form-item>
                <el-form-item label="周期开始 period_start">
                  <el-date-picker
                    v-model="form.period_start"
                    type="date"
                    value-format="YYYY-MM-DD"
                    placeholder="YYYY-MM-DD"
                    :disabled="!canEdit || saving"
                  />
                </el-form-item>
                <el-form-item label="周期结束 period_end">
                  <el-date-picker
                    v-model="form.period_end"
                    type="date"
                    value-format="YYYY-MM-DD"
                    placeholder="YYYY-MM-DD"
                    :disabled="!canEdit || saving"
                  />
                </el-form-item>
              </div>
            </template>
          </el-form>
        </div>
      </div>

      <div class="card">
        <div class="card-head">
          <h2>Markdown 正文</h2>
          <span class="hint">content_md 为编辑真源；保存时服务端同步重渲染 content_html</span>
          <el-button
            class="preview-btn"
            size="small"
            :icon="View"
            :loading="previewLoading"
            :disabled="!canEdit || saving"
            @click="handlePreview"
          >
            更新预览
          </el-button>
        </div>
        <div class="editor-grid">
          <div class="editor-pane">
            <el-input
              v-model="form.content_md"
              type="textarea"
              :rows="24"
              resize="vertical"
              :disabled="!canEdit || saving"
              placeholder="# 标题&#10;&#10;在此编写 Markdown 正文..."
            />
          </div>
          <div class="preview-pane">
            <div class="preview-head">
              <span class="preview-title">预览（content_html）</span>
              <span v-if="previewStale" class="preview-stale">正文已修改，预览可能过期</span>
              <span v-else-if="previewHtml" class="preview-fresh">与服务端渲染一致</span>
            </div>
            <div v-if="previewHtml" class="markdown-body" v-html="previewHtml" />
            <div v-else class="preview-empty">
              暂无预览；点击右上角「更新预览」调用 POST /articles/preview 生成 content_html（不落库）。
            </div>
          </div>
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

.sub-head {
  margin: var(--space-5) 0 var(--space-5);
  padding-left: 0;
  padding-right: 0;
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

.preview-btn {
  margin-left: auto;
}

.category-select {
  width: 100%;
  max-width: 420px;
}

.editor-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: var(--space-6);
  padding: var(--space-6);
}

.editor-pane {
  min-width: 0;
}

.editor-pane :deep(.el-textarea__inner) {
  font-family: var(--mono);
  font-size: var(--font-size-sm);
  line-height: 1.7;
}

.preview-pane {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 360px;
  padding: var(--space-4) var(--space-5);
  overflow: auto;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-md);
}

.preview-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
  padding-bottom: var(--space-3);
  margin-bottom: var(--space-4);
  border-bottom: 1px solid var(--line);
}

.preview-title {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.preview-stale {
  color: var(--amber);
  font-size: var(--font-size-2xs);
}

.preview-fresh {
  color: var(--green);
  font-size: var(--font-size-2xs);
}

.preview-empty {
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 1;
  min-height: 240px;
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
  line-height: 1.7;
}

.markdown-body {
  color: var(--text);
  font-size: var(--font-size-body);
  line-height: 1.8;
  word-break: break-word;
}

.markdown-body :deep(h1),
.markdown-body :deep(h2),
.markdown-body :deep(h3),
.markdown-body :deep(h4) {
  margin: 1.1em 0 0.5em;
  color: var(--text);
  line-height: 1.4;
}

.markdown-body :deep(h1) {
  font-size: var(--font-size-section);
}

.markdown-body :deep(h2) {
  font-size: var(--font-size-lg);
}

.markdown-body :deep(h3) {
  font-size: var(--font-size-body);
}

.markdown-body :deep(p) {
  margin: 0 0 0.8em;
}

.markdown-body :deep(ul),
.markdown-body :deep(ol) {
  padding-left: 1.4em;
  margin: 0 0 0.8em;
}

.markdown-body :deep(blockquote) {
  padding: var(--space-2) var(--space-4);
  margin: 0 0 0.8em;
  color: var(--text-2);
  background: var(--panel);
  border-left: 3px solid var(--gold);
  border-radius: 0 var(--radius-sm) var(--radius-sm) 0;
}

.markdown-body :deep(pre) {
  padding: var(--space-4);
  overflow: auto;
  font-family: var(--mono);
  font-size: var(--font-size-xs);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
}

.markdown-body :deep(code) {
  padding: 1px 4px;
  font-family: var(--mono);
  font-size: 0.92em;
  background: var(--primary-soft);
  border-radius: 4px;
}

.markdown-body :deep(pre code) {
  padding: 0;
  background: transparent;
}

.markdown-body :deep(img) {
  max-width: 100%;
  height: auto;
  border-radius: var(--radius-md);
}

.markdown-body :deep(table) {
  width: 100%;
  margin-bottom: 0.8em;
  border-collapse: collapse;
  font-size: var(--font-size-xs);
}

.markdown-body :deep(th),
.markdown-body :deep(td) {
  padding: var(--space-2) var(--space-3);
  border: 1px solid var(--line);
  text-align: left;
}

.markdown-body :deep(a) {
  color: var(--primary);
  text-decoration: underline;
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

@media (max-width: 1100px) {
  .editor-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
