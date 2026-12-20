<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { ArrowLeft } from '@element-plus/icons-vue'
import {
  createResource,
  getResource,
  offlineResource,
  publishResource,
  updateResource,
} from '@/api/resources'
import { listAllCategories } from '@/api/categories'
import { listAllTags } from '@/api/tags'
import ComplianceHitsTable from '@/components/ComplianceHitsTable.vue'
import TakedownDialog from '@/components/TakedownDialog.vue'
import { useUserStore } from '@/stores'
import type {
  AccessMode,
  Category,
  ComplianceBlockData,
  ComplianceBlockedChannel,
  LicenseStatus,
  LicenseType,
  PublishChannel,
  Resource,
  ResourceCreateRequest,
  ResourcePublishRequest,
  ResourceType,
  ResourceUpdateRequest,
  StorageKind,
  StorageProvider,
  Tag,
} from '@/types'
import {
  ACCESS_MODE_OPTIONS,
  LICENSE_STATUS_OPTIONS,
  LICENSE_TYPE_OPTIONS,
  PUBLISH_CHANNEL_OPTIONS,
  RESOURCE_STATUS_OPTIONS,
  RESOURCE_STATUS_TAG,
  RESOURCE_TYPE_OPTIONS,
  STORAGE_KIND_OPTIONS,
  centsToYuanText,
  optionLabel,
  yuanInputToCents,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, type FieldErrors } from '@/utils/errors'
import { complianceErrorLabel, extractComplianceBlock } from '@/utils/compliance'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const resourceId = computed<number | null>(() => {
  const raw = route.params.id
  if (typeof raw !== 'string' || !/^\d+$/.test(raw)) return null
  return Number(raw)
})
const isEdit = computed(() => resourceId.value !== null)

const loading = ref(false)
const saving = ref(false)
const resource = ref<Resource | null>(null)
const submitError = ref('')
const fieldErrors = ref<FieldErrors>({})
const categories = ref<Category[]>([])
const tags = ref<Tag[]>([])

const canEdit = computed(() => userStore.hasPermission('resource.edit'))
const canPublish = computed(() => userStore.hasPermission('resource.publish'))
const canPrice = computed(() => userStore.hasPermission('resource.price'))
const canTakedown = computed(() => userStore.hasPermission('resource.takedown'))
const publishableStatuses = ['draft', 'published', 'offline']
const canPublishCurrent = computed(
  () => canPublish.value && resource.value !== null && publishableStatuses.includes(resource.value.status),
)

const storageProviderOptions: { value: StorageProvider; label: string }[] = [
  { value: 'cos', label: 'COS' },
  { value: 'local', label: 'local（本地开发占位）' },
  { value: 'oss', label: 'OSS（旧枚举保留）' },
  { value: 'qiniu', label: 'qiniu（旧枚举保留）' },
]

const form = reactive({
  type: 'document' as ResourceType,
  title: '',
  subtitle: '',
  summary: '',
  format: '',
  storage_kind: 'hosted' as StorageKind,
  access_mode: 'free' as AccessMode,
  is_paid: false,
  priceYuan: '',
  category_ids: [] as number[],
  tag_ids: [] as number[],
  license_type: '' as LicenseType | '',
  license_status: '' as LicenseStatus | '',
  license_expire_at: '',
  source_type: '',
  source_ref: '',
  size_bytes: 0,
  storage_key: '',
  storage_provider: '' as StorageProvider | '',
  preview_key: '',
  extraText: '',
})

function resetForm(): void {
  form.type = 'document'
  form.title = ''
  form.subtitle = ''
  form.summary = ''
  form.format = ''
  form.storage_kind = 'hosted'
  form.access_mode = 'free'
  form.is_paid = false
  form.priceYuan = ''
  form.category_ids = []
  form.tag_ids = []
  form.license_type = ''
  form.license_status = ''
  form.license_expire_at = ''
  form.source_type = ''
  form.source_ref = ''
  form.size_bytes = 0
  form.storage_key = ''
  form.storage_provider = ''
  form.preview_key = ''
  form.extraText = ''
}

function fillForm(data: Resource): void {
  form.type = data.type
  form.title = data.title
  form.subtitle = data.subtitle ?? ''
  form.summary = data.summary ?? ''
  form.format = data.format ?? ''
  form.storage_kind = data.storage_kind
  form.access_mode = data.access_mode ?? (data.is_paid ? 'single_purchase' : 'free')
  form.is_paid = Boolean(data.is_paid)
  form.priceYuan = typeof data.price_cents === 'number' ? centsToYuanText(data.price_cents) : ''
  form.category_ids = data.category_ids ? [...data.category_ids] : []
  form.tag_ids = data.tag_ids ? [...data.tag_ids] : []
  form.license_type = data.license_type ?? ''
  form.license_status = data.license_status ?? ''
  form.license_expire_at = data.license_expire_at ?? ''
  form.source_type = data.source_type ?? ''
  form.source_ref = data.source_ref ?? ''
  form.size_bytes = data.size_bytes ?? 0
  form.storage_key = data.storage_key ?? ''
  form.storage_provider = data.storage_provider ?? ''
  form.preview_key = data.preview_key ?? ''
  form.extraText = data.extra ? JSON.stringify(data.extra, null, 2) : ''
}

async function loadOptions(): Promise<void> {
  const [categoryResult, tagResult] = await Promise.allSettled([listAllCategories(), listAllTags()])
  if (categoryResult.status === 'fulfilled') categories.value = categoryResult.value
  if (tagResult.status === 'fulfilled') tags.value = tagResult.value
}

function applyQueryPrefill(): void {
  const storageKey = route.query.storage_key
  if (typeof storageKey === 'string' && storageKey.trim()) {
    form.storage_kind = 'hosted'
    form.storage_key = storageKey.trim()
  }
  const sizeRaw = route.query.size_bytes
  if (typeof sizeRaw === 'string' && /^\d+$/.test(sizeRaw)) {
    form.size_bytes = Number(sizeRaw)
  }
  const provider = route.query.storage_provider
  if (provider === 'cos' || provider === 'local' || provider === 'oss' || provider === 'qiniu') {
    form.storage_provider = provider
  }
  const format = route.query.format
  if (typeof format === 'string' && format.trim()) {
    form.format = format.trim()
  }
}

async function loadResource(): Promise<void> {
  resource.value = null
  submitError.value = ''
  fieldErrors.value = {}
  if (resourceId.value === null) {
    resetForm()
    applyQueryPrefill()
    return
  }
  loading.value = true
  try {
    const data = await getResource(resourceId.value)
    resource.value = data
    fillForm(data)
  } catch {
    // 资源详情加载失败提示由请求层统一处理，清空详情
    resource.value = null
  } finally {
    loading.value = false
  }
}

watch(
  () => route.params.id,
  () => {
    void loadOptions()
    void loadResource()
  },
  { immediate: true },
)

function parseExtra(): Record<string, unknown> | undefined | null {
  const raw = form.extraText.trim()
  if (!raw) return undefined
  try {
    const parsed: unknown = JSON.parse(raw)
    if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
      ElMessage.warning('extra 必须是 JSON 对象')
      return null
    }
    return parsed as Record<string, unknown>
  } catch {
    ElMessage.warning('extra 不是合法的 JSON')
    return null
  }
}

function parsePrice(): number | null {
  const raw = form.priceYuan.trim()
  if (raw === '') return 0
  return yuanInputToCents(raw)
}

function buildCreatePayload(
  extra: Record<string, unknown> | undefined,
  nextIsPaid: boolean,
  nextPriceCents: number,
): ResourceCreateRequest {
  const payload: ResourceCreateRequest = {
    type: form.type,
    title: form.title.trim(),
    storage_kind: form.storage_kind,
    access_mode: form.access_mode,
    category_ids: [...form.category_ids],
    tag_ids: [...form.tag_ids],
    is_paid: nextIsPaid,
    price_cents: nextPriceCents,
  }
  if (form.subtitle.trim()) payload.subtitle = form.subtitle.trim()
  if (form.summary.trim()) payload.summary = form.summary.trim()
  if (form.format.trim()) payload.format = form.format.trim()
  if (form.license_type) payload.license_type = form.license_type
  if (form.license_status) payload.license_status = form.license_status
  if (form.license_expire_at) payload.license_expire_at = form.license_expire_at
  if (form.source_type.trim()) payload.source_type = form.source_type.trim()
  if (form.source_ref.trim()) payload.source_ref = form.source_ref.trim()
  if (form.storage_kind === 'link_only') {
    payload.size_bytes = 0
  } else {
    payload.size_bytes = form.size_bytes
    if (form.storage_key.trim()) payload.storage_key = form.storage_key.trim()
    if (form.storage_provider) payload.storage_provider = form.storage_provider
    if (form.preview_key.trim()) payload.preview_key = form.preview_key.trim()
  }
  if (extra) payload.extra = extra
  return payload
}

function buildUpdatePayload(
  extra: Record<string, unknown> | undefined,
  nextIsPaid: boolean,
  nextPriceCents: number,
): ResourceUpdateRequest {
  const payload: ResourceUpdateRequest = {
    type: form.type,
    title: form.title.trim(),
    subtitle: form.subtitle.trim(),
    summary: form.summary.trim(),
    format: form.format.trim(),
    storage_kind: form.storage_kind,
    access_mode: form.access_mode,
    is_paid: nextIsPaid,
    price_cents: nextPriceCents,
    category_ids: [...form.category_ids],
    tag_ids: [...form.tag_ids],
  }
  if (form.license_type) payload.license_type = form.license_type
  if (form.license_status) payload.license_status = form.license_status
  if (form.license_expire_at) payload.license_expire_at = form.license_expire_at
  if (form.source_type.trim()) payload.source_type = form.source_type.trim()
  if (form.source_ref.trim()) payload.source_ref = form.source_ref.trim()
  if (form.storage_kind === 'link_only') {
    payload.size_bytes = 0
  } else {
    payload.size_bytes = form.size_bytes
    if (form.storage_key.trim()) payload.storage_key = form.storage_key.trim()
    if (form.storage_provider) payload.storage_provider = form.storage_provider
    if (form.preview_key.trim()) payload.preview_key = form.preview_key.trim()
  }
  if (extra !== undefined) payload.extra = extra
  if (resource.value?.version !== undefined) payload.version = resource.value.version
  return payload
}

async function handleSubmit(): Promise<void> {
  if (saving.value) return
  if (!form.title.trim()) {
    ElMessage.warning('请输入资源标题')
    return
  }
  const priceCents = parsePrice()
  if (priceCents === null) {
    ElMessage.warning('价格格式不正确：请输入不小于 0 且最多两位小数的金额（元）')
    return
  }
  const extra = parseExtra()
  if (extra === null) return

  const nextIsPaid = form.access_mode === 'free' ? false : form.is_paid
  const nextPriceCents = form.access_mode === 'free' ? 0 : priceCents

  if (isEdit.value && resource.value) {
    const prevIsPaid = Boolean(resource.value.is_paid)
    const prevPriceCents = resource.value.price_cents ?? 0
    const prevAccessMode = resource.value.access_mode ?? 'free'
    const sensitiveChanged =
      nextPriceCents !== prevPriceCents || nextIsPaid !== prevIsPaid || form.access_mode !== prevAccessMode
    if (sensitiveChanged && !canPrice.value) {
      ElMessage.warning('修改价格 / 付费模式需要 resource.price 权限')
      return
    }
    if (sensitiveChanged) {
      try {
        await ElMessageBox.confirm(
          '价格或付费模式变更将立即影响 C 端展示与购买，确认保存？',
          '确认改价',
          {
            confirmButtonText: '确认保存',
            cancelButtonText: '取消',
            type: 'warning',
          },
        )
      } catch {
        // 用户取消确认，直接返回
        return
      }
    }
  }

  saving.value = true
  submitError.value = ''
  fieldErrors.value = {}
  try {
    if (isEdit.value && resourceId.value !== null) {
      const updated = await updateResource(
        resourceId.value,
        buildUpdatePayload(extra, nextIsPaid, nextPriceCents),
      )
      resource.value = updated
      fillForm(updated)
      ElMessage.success('资源已保存')
    } else {
      const created = await createResource(buildCreatePayload(extra, nextIsPaid, nextPriceCents))
      ElMessage.success('资源已创建（草稿）')
      await router.replace(`/resources/${created.resource_id}`)
    }
  } catch (error) {
    submitError.value = apiErrorText(error, '保存失败')
    fieldErrors.value = extractFieldErrors(error)
  } finally {
    saving.value = false
  }
}

// 发布 / 下架
const actionLoading = ref(false)

const publishVisible = ref(false)
const publishChannels = ref<PublishChannel[]>(['h5'])
const publishLinkOnly = computed(() => form.storage_kind === 'link_only')
const publishBlock = ref<ComplianceBlockData | null>(null)
const publishBlockedChannels = ref<ComplianceBlockedChannel[]>([])
const publishOverrideReason = ref('')
const canOverride = computed(() => userStore.hasPermission('compliance.override'))
const publishWarnBlocked = computed(
  () =>
    publishBlock.value?.error_code === 42214 ||
    publishBlockedChannels.value.some((item) => item.error_code === 42214),
)

function openPublish(): void {
  publishChannels.value = ['h5']
  publishBlock.value = null
  publishBlockedChannels.value = []
  publishOverrideReason.value = ''
  publishVisible.value = true
}

async function confirmPublish(): Promise<void> {
  if (!resource.value || actionLoading.value) return
  const channels = publishChannels.value.filter((channel) => !(publishLinkOnly.value && channel === 'mp-weixin'))
  if (!channels.length) {
    ElMessage.warning('请至少选择一个发布端')
    return
  }
  const overrideReason = publishOverrideReason.value.trim()
  if (overrideReason && (overrideReason.length < 4 || overrideReason.length > 500)) {
    ElMessage.warning('放行理由需为 4–500 字')
    return
  }
  const payload: ResourcePublishRequest = { channels }
  if (overrideReason) payload.compliance_override = { reason: overrideReason }
  actionLoading.value = true
  publishBlock.value = null
  publishBlockedChannels.value = []
  try {
    const result = await publishResource(resource.value.resource_id, payload)
    resource.value = result.resource
    fillForm(result.resource)
    if (result.blocked_channels?.length) {
      publishBlockedChannels.value = result.blocked_channels
      const first = result.blocked_channels[0]
      ElMessage({
        type: 'warning',
        message: `混合渠道：其余渠道已正常发布，仅剔除微信小程序（${complianceErrorLabel(first.error_code)}：${first.reason}）`,
        duration: 8000,
        showClose: true,
      })
    } else {
      publishVisible.value = false
      ElMessage.success(`发布完成，涉及 ${result.tasks.length} 个发布任务`)
    }
  } catch (error) {
    const block = extractComplianceBlock(error)
    if (block) {
      publishBlock.value = block
    }
    // 其他错误提示由请求层统一处理
  } finally {
    actionLoading.value = false
  }
}

async function handleOffline(): Promise<void> {
  if (!resource.value || actionLoading.value) return
  try {
    const result = await ElMessageBox.prompt('下架后 C 端不可见，请输入下架原因（可选，用于审计）', '下架资源', {
      confirmButtonText: '确认下架',
      cancelButtonText: '取消',
      inputPlaceholder: '下架原因',
      inputValidator: (value) => (value && value.length > 255 ? '原因不超过 255 字' : true),
      type: 'warning',
    })
    actionLoading.value = true
    const updated = await offlineResource(resource.value.resource_id, {
      reason: result.value?.trim() || undefined,
      confirm: true,
    })
    resource.value = updated
    fillForm(updated)
    ElMessage.success('资源已下架')
  } catch {
    // 取消确认或请求失败（请求失败提示由请求层处理）
  } finally {
    actionLoading.value = false
  }
}

// 侵权待下架 / 确认侵权下架
const takedownVisible = ref(false)
const takedownMode = ref<'pending' | 'confirm'>('pending')

function openTakedown(mode: 'pending' | 'confirm'): void {
  takedownMode.value = mode
  takedownVisible.value = true
}

function handleTakedownDone(payload: { resource: Resource }): void {
  resource.value = payload.resource
  fillForm(payload.resource)
}

function goBack(): void {
  void router.push('/resources')
}
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>{{ isEdit ? `资源详情 #${resourceId}` : '新建资源' }}</h1>
        <p class="sub">
          {{ isEdit ? '编辑资源信息并执行发布、下架等状态流转' : '创建后初始状态为草稿（draft）' }}
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="ArrowLeft" @click="goBack">返回列表</el-button>
        <template v-if="isEdit && resource">
          <el-tag :type="RESOURCE_STATUS_TAG[resource.status]" effect="light">
            {{ optionLabel(RESOURCE_STATUS_OPTIONS, resource.status) }}
          </el-tag>
          <el-tag
            :type="resource.mp_visible === false ? 'warning' : 'success'"
            effect="plain"
          >
            {{ resource.mp_visible === false ? '小程序继承不可见' : '小程序可见' }}
          </el-tag>
          <el-tag v-if="resource.mp_compliance" effect="plain">
            小程序合规：{{ resource.mp_compliance.status }}
          </el-tag>
          <el-button v-if="canPublishCurrent" :loading="actionLoading" @click="openPublish">发布</el-button>
          <el-button
            v-if="canPublish && resource.status === 'published'"
            type="danger"
            plain
            :loading="actionLoading"
            @click="handleOffline"
          >
            下架
          </el-button>
          <el-button
            v-if="canTakedown && resource.status === 'published'"
            type="warning"
            plain
            :loading="actionLoading"
            @click="openTakedown('pending')"
          >
            侵权待下架
          </el-button>
          <el-button
            v-if="canTakedown && resource.status === 'takedown_pending'"
            type="danger"
            plain
            :loading="actionLoading"
            @click="openTakedown('confirm')"
          >
            确认侵权下架
          </el-button>
          <el-button v-if="canEdit" type="primary" :loading="saving" @click="handleSubmit">保存更改</el-button>
        </template>
        <el-button v-else-if="!isEdit && canEdit" type="primary" :loading="saving" @click="handleSubmit">
          创建资源
        </el-button>
      </div>
    </header>

    <div v-if="isEdit && !loading && !resource" class="card">
      <div class="empty-hint">未找到该资源，或当前账号无权访问（数据范围限制）。</div>
    </div>

    <div v-else v-loading="loading" class="card">
      <div class="card-head">
        <h2>基本信息</h2>
        <span v-if="!isEdit && form.storage_key" class="hint">已从上传页带入 storage_key</span>
        <span v-if="resource?.version !== undefined" class="hint">版本 v{{ resource.version }}</span>
        <span v-if="isEdit && resource" class="hint">最近更新 {{ formatDateTime(resource.updated_at) }}</span>
      </div>
      <div class="card-body">
        <el-alert
          v-if="resource?.status === 'takedown_pending'"
          class="form-alert"
          type="warning"
          show-icon
          :closable="false"
          title="侵权待下架：C 端已不可见、权益保留；请确认侵权下架，或等待 1B 申诉恢复路径（published → takedown_pending）"
        />
        <el-alert
          v-if="resource?.status === 'takedown'"
          class="form-alert"
          type="error"
          show-icon
          :closable="false"
          title="已侵权下架：active 权益已撤销（保留记录，不物理删除）；退款/补偿先人工处理（takedown_pending → takedown）"
        />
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
            <el-form-item label="资源类型" required>
              <el-select v-model="form.type" placeholder="选择资源类型">
                <el-option
                  v-for="item in RESOURCE_TYPE_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </el-form-item>
            <el-form-item label="标题" required>
              <el-input v-model="form.title" maxlength="200" show-word-limit placeholder="请输入资源标题" />
            </el-form-item>
          </div>

          <el-form-item label="副标题">
            <el-input v-model="form.subtitle" placeholder="可选" />
          </el-form-item>
          <el-form-item label="摘要">
            <el-input v-model="form.summary" type="textarea" :rows="3" placeholder="资源摘要，用于列表与检索" />
          </el-form-item>

          <div class="form-grid-3">
            <el-form-item label="存储形态" required>
              <el-select v-model="form.storage_kind">
                <el-option
                  v-for="item in STORAGE_KIND_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </el-form-item>
            <el-form-item label="付费模式" required>
              <el-select v-model="form.access_mode">
                <el-option
                  v-for="item in ACCESS_MODE_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </el-form-item>
            <el-form-item label="文件格式">
              <el-input v-model="form.format" placeholder="如 pdf / mp4 / zip / url" />
            </el-form-item>
          </div>

          <div class="form-grid-3">
            <el-form-item label="是否付费">
              <el-switch v-model="form.is_paid" :disabled="form.access_mode === 'free'" />
              <p class="form-hint">free 模式下固定为否</p>
            </el-form-item>
            <el-form-item label="价格（元）">
              <el-input
                v-model="form.priceYuan"
                :disabled="form.access_mode === 'free'"
                placeholder="0.00（最多两位小数，保存为整数分）"
              />
              <p class="form-hint">
                {{ form.access_mode === 'free' ? '免费资源价格为 0' : '按元录入，提交时换算为 price_cents（整数分）' }}
              </p>
            </el-form-item>
            <el-form-item label="分类">
              <el-select v-model="form.category_ids" multiple collapse-tags placeholder="选择分类">
                <el-option
                  v-for="item in categories"
                  :key="item.category_id"
                  :label="item.name"
                  :value="item.category_id"
                />
              </el-select>
            </el-form-item>
          </div>

          <el-form-item label="标签">
            <el-select v-model="form.tag_ids" multiple collapse-tags placeholder="选择标签">
              <el-option v-for="item in tags" :key="item.tag_id" :label="item.name" :value="item.tag_id" />
            </el-select>
          </el-form-item>

          <template v-if="form.storage_kind === 'hosted'">
            <div class="card-head sub-head">
              <h2>托管文件</h2>
              <span class="hint">资产上传（签名直传/回调）在 2/2 接入，当前可填写既有 storage_key</span>
            </div>
            <div class="form-grid-3">
              <el-form-item label="大小（字节）">
                <el-input-number v-model="form.size_bytes" :min="0" :step="1" controls-position="right" />
              </el-form-item>
              <el-form-item label="存储 key">
                <el-input v-model="form.storage_key" placeholder="对象存储 key" />
              </el-form-item>
              <el-form-item label="存储供应商">
                <el-select v-model="form.storage_provider" clearable placeholder="未设置">
                  <el-option
                    v-for="item in storageProviderOptions"
                    :key="item.value"
                    :label="item.label"
                    :value="item.value"
                  />
                </el-select>
              </el-form-item>
            </div>
            <el-form-item label="预览图 / 样章 key">
              <el-input v-model="form.preview_key" placeholder="可选" />
            </el-form-item>
          </template>
          <p v-else class="form-hint link-only-hint">
            仅外链（link_only）：不存文件本体、size_bytes 固定为 0，不进入微信小程序；外链地址等扩展字段写入 extra。
          </p>

          <div class="card-head sub-head">
            <h2>授权与来源</h2>
          </div>
          <div class="form-grid-3">
            <el-form-item label="授权类型">
              <el-select v-model="form.license_type" clearable placeholder="未设置">
                <el-option
                  v-for="item in LICENSE_TYPE_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </el-form-item>
            <el-form-item label="授权状态">
              <el-select v-model="form.license_status" clearable placeholder="未设置">
                <el-option
                  v-for="item in LICENSE_STATUS_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </el-form-item>
            <el-form-item label="授权到期时间">
              <el-date-picker
                v-model="form.license_expire_at"
                type="datetime"
                placeholder="可选"
                value-format="YYYY-MM-DDTHH:mm:ssZ"
              />
            </el-form-item>
          </div>
          <div class="form-grid">
            <el-form-item label="来源类型">
              <el-input v-model="form.source_type" placeholder="如 知识库 / 导入 / 第三方 / 外链" />
            </el-form-item>
            <el-form-item label="来源引用">
              <el-input v-model="form.source_ref" placeholder="可选" />
            </el-form-item>
          </div>

          <el-form-item label="扩展字段 extra（JSON 对象）">
            <el-input
              v-model="form.extraText"
              type="textarea"
              :rows="5"
              placeholder='如 {"subtype":"source_code","link":"https://..."}；留空表示不设置'
            />
            <p class="form-hint">外链地址、子类型、渠道等扩展字段按契约写入 extra；须为合法 JSON 对象。</p>
          </el-form-item>
        </el-form>
      </div>
    </div>

    <el-dialog v-model="publishVisible" title="发布资源" width="460px" destroy-on-close>
      <div class="dialog-body">
        <p class="form-hint">
          默认仅 H5 可见；微信小程序需显式勾选。仅外链资源（link_only）不进入小程序。
        </p>
        <el-checkbox-group v-model="publishChannels" class="channel-group">
          <el-checkbox
            v-for="item in PUBLISH_CHANNEL_OPTIONS"
            :key="item.value"
            :value="item.value"
            :disabled="publishLinkOnly && item.value === 'mp-weixin'"
          >
            {{ item.label }}
          </el-checkbox>
        </el-checkbox-group>

        <el-alert
          v-if="publishBlock"
          :type="publishBlock.error_code === 42213 ? 'error' : 'warning'"
          :closable="false"
          show-icon
          :title="`${complianceErrorLabel(publishBlock.error_code)}：${publishBlock.reason || '命中合规规则'}`"
        >
          <p class="block-hint">
            {{
              publishBlock.error_code === 42213
                ? 'hard 硬拦截不可放行；APP/H5/WEB 不受合规规则影响，可取消勾选小程序后发布其他渠道。'
                : 'warn 灰区默认拦截小程序；需具备 compliance.override 权限（默认仅超管）带理由放行，否则仅剔除小程序渠道。'
            }}
          </p>
          <ComplianceHitsTable :hits="publishBlock.hits" />
        </el-alert>

        <template v-if="publishBlockedChannels.length">
          <el-alert
            type="warning"
            :closable="false"
            show-icon
            title="混合渠道提示：仅剔除微信小程序，其他已选渠道已正常发布"
          >
            <p class="block-hint">
              被剔除渠道：{{ publishBlockedChannels.map((item) => item.channel).join('、') }}；APP/H5/WEB 不受影响。
            </p>
          </el-alert>
          <div v-for="item in publishBlockedChannels" :key="item.channel" class="blocked-item">
            <p class="block-hint">
              {{ complianceErrorLabel(item.error_code) }}：{{ item.reason }}（scan_id={{ item.scan_id }}，
              result={{ item.result }}）
            </p>
            <ComplianceHitsTable :hits="item.hits" />
          </div>
        </template>

        <template v-if="publishWarnBlocked">
          <div v-if="canOverride" class="override-box">
            <p class="form-hint">
              超管灰区放行（compliance.override）：填写 4–500 字理由后重新确认发布，将写审计并置为 overridden。
            </p>
            <el-input
              v-model="publishOverrideReason"
              type="textarea"
              :rows="3"
              maxlength="500"
              show-word-limit
              placeholder="放行理由（必填，4–500 字）"
            />
          </div>
          <p v-else class="form-hint">
            当前账号无 compliance.override 权限，无法放行；请由超管在「合规巡检 / 合规状态」页带理由放行后再发布。
          </p>
        </template>
      </div>
      <template #footer>
        <el-button @click="publishVisible = false">取消</el-button>
        <el-button type="primary" :loading="actionLoading" @click="confirmPublish">
          {{ publishWarnBlocked && publishOverrideReason.trim() ? '带理由放行并重试' : '确认发布' }}
        </el-button>
      </template>
    </el-dialog>

    <TakedownDialog
      v-model="takedownVisible"
      :resource="resource"
      :mode="takedownMode"
      @done="handleTakedownDone"
    />
  </section>
</template>

<style scoped>
.sub-head {
  margin: var(--space-5) 0 var(--space-5);
  padding-left: 0;
  padding-right: 0;
}

.link-only-hint {
  margin: 0 0 var(--space-5);
}

.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.form-alert {
  margin-bottom: var(--space-4);
}

.field-error-list {
  margin: 0;
  padding-left: 18px;
  line-height: 1.7;
}

.channel-group {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.block-hint {
  margin: 0 0 var(--space-2);
  font-size: var(--font-size-xs);
  line-height: 1.6;
}

.blocked-item {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.override-box {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}
</style>
