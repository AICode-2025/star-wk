<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { createBatchPricing, retryBatchJobFailed } from '@/api/batchJobs'
import type { AccessMode, BatchJobDetail, BatchPricingRequest, Resource } from '@/types'
import {
  ACCESS_MODE_OPTIONS,
  JOB_ITEM_STATUS_OPTIONS,
  JOB_ITEM_STATUS_TAG,
  JOB_STATUS_OPTIONS,
  JOB_STATUS_TAG,
  centsToYuanText,
  optionLabel,
  yuanInputToCents,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

const PRICE_CENTS_MAX = 9999999999

const props = defineProps<{
  modelValue: boolean
  resources: Resource[]
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', value: boolean): void
  (e: 'completed'): void
}>()

const visible = computed({
  get: () => props.modelValue,
  set: (value: boolean) => emit('update:modelValue', value),
})

const submitting = ref(false)
const retrying = ref(false)
const result = ref<BatchJobDetail | null>(null)
const submitError = ref('')
const retryError = ref('')
const fieldErrors = ref<FieldErrors>({})
const retryFieldErrors = ref<FieldErrors>({})

const form = reactive({
  accessMode: '' as AccessMode | '',
  isPaid: '' as '' | 'true' | 'false',
  priceYuan: '',
  reason: '',
  confirmed: false,
})

const resourceTitleMap = computed(
  () => new Map(props.resources.map((item) => [item.resource_id, item.title])),
)

const failedItems = computed(
  () => result.value?.items.filter((item) => item.status === 'failed') ?? [],
)

const maxRetryReached = computed(() => failedItems.value.some((item) => item.retry_count >= 3))

const hasAnyPricingField = computed(
  () => form.accessMode !== '' || form.isPaid !== '' || form.priceYuan.trim() !== '',
)

function reset(): void {
  form.accessMode = ''
  form.isPaid = ''
  form.priceYuan = ''
  form.reason = ''
  form.confirmed = false
  submitting.value = false
  retrying.value = false
  result.value = null
  submitError.value = ''
  retryError.value = ''
  fieldErrors.value = {}
  retryFieldErrors.value = {}
}

watch(
  () => props.modelValue,
  (opened) => {
    if (opened) reset()
  },
)

function resourceTitle(resourceId: number): string {
  return resourceTitleMap.value.get(resourceId) ?? '—'
}

function formatSnapshot(snapshot?: Record<string, unknown> | null): string {
  if (!snapshot) return '—'
  const parts: string[] = []
  if (typeof snapshot.access_mode === 'string') {
    parts.push(`模式 ${optionLabel(ACCESS_MODE_OPTIONS, snapshot.access_mode as AccessMode)}`)
  }
  if (typeof snapshot.is_paid === 'boolean') {
    parts.push(`付费 ${snapshot.is_paid ? '是' : '否'}`)
  }
  if (typeof snapshot.price_cents === 'number') {
    parts.push(`¥${centsToYuanText(snapshot.price_cents)}`)
  }
  return parts.length ? parts.join(' / ') : '—'
}

function validateForm(): { payload: BatchPricingRequest | null; errors: FieldErrors } {
  const errors: FieldErrors = {}
  const ids = props.resources.map((item) => item.resource_id)
  if (!ids.length) {
    errors.resource_ids = ['请先在资源列表选择至少一个资源']
  }
  if (!hasAnyPricingField.value) {
    errors.access_mode = ['请至少设置付费模式、是否付费或价格中的一项']
  }
  let priceCents: number | null = null
  if (form.priceYuan.trim() !== '') {
    priceCents = yuanInputToCents(form.priceYuan)
    if (priceCents === null) {
      errors.price_cents = ['请输入不小于 0 且最多两位小数的金额（元）']
    } else if (priceCents > PRICE_CENTS_MAX) {
      errors.price_cents = [`价格不能超过 ${centsToYuanText(PRICE_CENTS_MAX)} 元`]
      priceCents = null
    }
  }
  if (form.reason.trim().length > 255) {
    errors.reason = ['变更原因不超过 255 字']
  }
  if (!form.confirmed) {
    errors.confirm = ['请勾选二次确认后再提交']
  }
  if (Object.keys(errors).length) return { payload: null, errors }

  const payload: BatchPricingRequest = {
    resource_ids: ids,
    confirm: true,
  }
  if (form.accessMode !== '') payload.access_mode = form.accessMode
  if (form.isPaid !== '') payload.is_paid = form.isPaid === 'true'
  if (priceCents !== null) payload.price_cents = priceCents
  if (form.reason.trim()) payload.reason = form.reason.trim()
  return { payload, errors }
}

async function handleSubmit(): Promise<void> {
  if (submitting.value) return
  submitError.value = ''
  const { payload, errors } = validateForm()
  fieldErrors.value = errors
  if (!payload) return
  submitting.value = true
  try {
    const detail = await createBatchPricing(payload)
    result.value = detail
    emit('completed')
    if (detail.job.failed_count === 0) {
      ElMessage.success(`批量改价完成：成功 ${detail.job.success_count} 条`)
    } else {
      ElMessage.warning(
        `批量改价完成：成功 ${detail.job.success_count} 条，失败 ${detail.job.failed_count} 条`,
      )
    }
  } catch (error) {
    submitError.value = apiErrorText(error, '批量改价失败')
    fieldErrors.value = extractFieldErrors(error)
  } finally {
    submitting.value = false
  }
}

async function handleRetry(): Promise<void> {
  if (!result.value || retrying.value || maxRetryReached.value) return
  const jobId = result.value.job.job_id
  const retryCount = failedItems.value.length
  try {
    await ElMessageBox.confirm(
      `将按原任务参数重试 ${retryCount} 个失败项（重试上限 3 次），确认继续？`,
      '重试失败项',
      {
        confirmButtonText: '确认重试',
        cancelButtonText: '取消',
        type: 'warning',
      },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  retrying.value = true
  retryError.value = ''
  retryFieldErrors.value = {}
  try {
    const detail = await retryBatchJobFailed(jobId, { confirm: true })
    result.value = detail
    emit('completed')
    if (detail.job.failed_count === 0) {
      ElMessage.success('失败项已全部重试成功')
    } else {
      ElMessage.warning(
        `重试完成：成功 ${detail.job.success_count} 条，仍失败 ${detail.job.failed_count} 条`,
      )
    }
  } catch (error) {
    retryError.value = apiErrorText(error, '重试失败')
    retryFieldErrors.value = extractFieldErrors(error)
  } finally {
    retrying.value = false
  }
}

function close(): void {
  visible.value = false
}
</script>

<template>
  <el-dialog v-model="visible" title="批量改价" width="820px" destroy-on-close>
    <div v-if="!result" class="dialog-body">
      <div class="selected-summary">
        <span class="summary-label">已选资源（{{ resources.length }}）</span>
        <div class="selected-tags">
          <el-tag
            v-for="item in resources.slice(0, 8)"
            :key="item.resource_id"
            size="small"
            type="info"
            effect="plain"
          >
            #{{ item.resource_id }} {{ item.title }}
          </el-tag>
          <span v-if="resources.length > 8" class="muted">等 {{ resources.length }} 个</span>
        </div>
      </div>

      <el-alert
        v-if="submitError"
        type="error"
        show-icon
        :closable="false"
        :title="submitError"
      />
      <el-alert
        v-if="Object.keys(fieldErrors).length"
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
          <el-form-item label="付费模式" :error="fieldErrorText(fieldErrors, 'access_mode')">
            <el-select v-model="form.accessMode" clearable placeholder="不修改">
              <el-option
                v-for="item in ACCESS_MODE_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </el-form-item>
          <el-form-item label="是否付费" :error="fieldErrorText(fieldErrors, 'is_paid')">
            <el-select v-model="form.isPaid" clearable placeholder="不修改">
              <el-option label="是" value="true" />
              <el-option label="否" value="false" />
            </el-select>
          </el-form-item>
          <el-form-item label="价格（元）" :error="fieldErrorText(fieldErrors, 'price_cents')">
            <el-input
              v-model="form.priceYuan"
              placeholder="不修改；如 12.90（最多两位小数）"
              clearable
            />
          </el-form-item>
        </div>
        <el-form-item label="变更原因（可选，写入审计）" :error="fieldErrorText(fieldErrors, 'reason')">
          <el-input
            v-model="form.reason"
            type="textarea"
            :rows="2"
            maxlength="255"
            show-word-limit
            placeholder="如 成本下调 / 活动调价"
          />
        </el-form-item>
        <p class="form-hint">
          至少设置付费模式、是否付费、价格中的一项；价格按元录入，提交时换算为整数分（price_cents）。
          需同时具备 resource.edit 与 resource.price 权限，逐条独立事务执行，失败项不影响其他项。
        </p>
        <el-form-item :error="fieldErrorText(fieldErrors, 'confirm')">
          <el-checkbox v-model="form.confirmed">
            我已确认改价将立即影响 C 端展示与购买，并写入审计日志
          </el-checkbox>
        </el-form-item>
      </el-form>
    </div>

    <div v-else class="dialog-body">
      <div class="job-summary">
        <div class="job-summary-item">
          <span class="summary-label">任务</span>
          <span class="mono">#{{ result.job.job_id }}</span>
        </div>
        <div class="job-summary-item">
          <span class="summary-label">状态</span>
          <el-tag :type="JOB_STATUS_TAG[result.job.status]" size="small" effect="light">
            {{ optionLabel(JOB_STATUS_OPTIONS, result.job.status) }}
          </el-tag>
        </div>
        <div class="job-summary-item">
          <span class="summary-label">总数</span>
          <span class="mono">{{ result.job.total_count }}</span>
        </div>
        <div class="job-summary-item">
          <span class="summary-label">成功</span>
          <span class="mono success-text">{{ result.job.success_count }}</span>
        </div>
        <div class="job-summary-item">
          <span class="summary-label">失败</span>
          <span class="mono danger-text">{{ result.job.failed_count }}</span>
        </div>
        <div class="job-summary-item">
          <span class="summary-label">更新时间</span>
          <span class="mono muted">{{ formatDateTime(result.job.updated_at) }}</span>
        </div>
      </div>

      <el-alert v-if="retryError" type="error" show-icon :closable="false" :title="retryError" />
      <el-alert
        v-if="Object.keys(retryFieldErrors).length"
        type="warning"
        show-icon
        :closable="false"
        title="字段校验失败（422 data.fields）"
      >
        <ul class="field-error-list">
          <li v-for="(messages, field) in retryFieldErrors" :key="field">
            <span class="mono">{{ field }}</span>：{{ messages.join('；') }}
          </li>
        </ul>
      </el-alert>

      <el-table :data="result.items" row-key="item_id" max-height="360" empty-text="暂无子项">
        <el-table-column label="资源" min-width="200">
          <template #default="{ row }">
            <div class="item-title">#{{ row.resource_id }} {{ resourceTitle(row.resource_id) }}</div>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="90">
          <template #default="{ row }">
            <el-tag :type="JOB_ITEM_STATUS_TAG[row.status as 'success' | 'failed']" size="small" effect="light">
              {{ optionLabel(JOB_ITEM_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="重试" width="70">
          <template #default="{ row }">
            <span class="mono">{{ row.retry_count }}/3</span>
          </template>
        </el-table-column>
        <el-table-column label="失败原因" min-width="220">
          <template #default="{ row }">
            <template v-if="row.status === 'failed'">
              <div v-if="row.error_code !== null && row.error_code !== undefined" class="mono error-code">
                错误码 {{ row.error_code }}
              </div>
              <div class="error-message">{{ row.error_message || '未知原因' }}</div>
            </template>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="变更前 → 后" min-width="260">
          <template #default="{ row }">
            <div class="snapshot">
              <span class="muted">{{ formatSnapshot(row.before) }}</span>
              <span class="snapshot-arrow">→</span>
              <span>{{ formatSnapshot(row.after) }}</span>
            </div>
          </template>
        </el-table-column>
      </el-table>

      <p v-if="failedItems.length" class="form-hint">
        失败项可按原任务参数重试，重试上限 3 次（任一失败项 retry_count 达到 3 时不可再重试）。
        <span v-if="maxRetryReached" class="danger-text">已达重试上限。</span>
      </p>
    </div>

    <template #footer>
      <template v-if="!result">
        <el-button @click="close">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="handleSubmit">确认批量改价</el-button>
      </template>
      <template v-else>
        <el-button @click="close">关闭</el-button>
        <el-button
          v-if="result.job.failed_count > 0"
          type="warning"
          :loading="retrying"
          :disabled="maxRetryReached || failedItems.length === 0"
          @click="handleRetry"
        >
          重试失败项（{{ failedItems.length }}）
        </el-button>
      </template>
    </template>
  </el-dialog>
</template>

<style scoped>
.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.selected-summary,
.job-summary {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-3);
}

.job-summary {
  padding: var(--space-3) var(--space-4);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
  background: var(--bg);
  flex-wrap: wrap;
}

.job-summary-item {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
  font-size: var(--font-size-sm);
}

.summary-label {
  color: var(--muted);
  font-size: var(--font-size-xs, 12px);
}

.selected-tags {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-1);
  flex: 1;
}

.form-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-4);
}

.form-hint {
  margin: 0 0 var(--space-3);
  color: var(--muted);
  font-size: var(--font-size-xs, 12px);
  line-height: 1.6;
}

.field-error-list {
  margin: 0;
  padding-left: 18px;
  line-height: 1.7;
}

.item-title {
  color: var(--text);
  line-height: 1.4;
}

.error-code {
  color: var(--red);
  font-size: var(--font-size-xs, 12px);
}

.error-message {
  color: var(--muted);
  font-size: var(--font-size-xs, 12px);
  line-height: 1.4;
}

.snapshot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-1);
  font-size: var(--font-size-xs, 12px);
  line-height: 1.5;
}

.snapshot-arrow {
  color: var(--muted);
}

.success-text {
  color: var(--green);
}

.danger-text {
  color: var(--red);
}
</style>
