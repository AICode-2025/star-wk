<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { ApiError } from '@/api/http'
import { retryPublishJobFailed } from '@/api/publishJobs'
import { useUserStore } from '@/stores'
import type { PublishJobDetail, PublishJobRetryRequest } from '@/types'
import { apiErrorText, extractFieldErrors, type FieldErrors } from '@/utils/errors'
import {
  detailHasMaxRetryFailed,
  detailNeedsComplianceOverride,
  resolveJobContentType,
} from '@/utils/publishJob'
import { PUBLISH_CONTENT_TYPE_OPTIONS, optionLabel } from '@/constants/enums'

const props = defineProps<{
  modelValue: boolean
  detail: PublishJobDetail | null
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', value: boolean): void
  (e: 'completed', detail: PublishJobDetail): void
}>()

const userStore = useUserStore()

const visible = computed({
  get: () => props.modelValue,
  set: (value: boolean) => emit('update:modelValue', value),
})

const overrideReason = ref('')
const reason = ref('')
const submitting = ref(false)
const submitError = ref('')
const fieldErrors = ref<FieldErrors>({})

const canOverride = computed(() => userStore.hasPermission('compliance.override'))
const contentType = computed(() => resolveJobContentType(props.detail?.job, props.detail?.items))
const contentTypeLabel = computed(() =>
  contentType.value ? optionLabel(PUBLISH_CONTENT_TYPE_OPTIONS, contentType.value) : '内容',
)

const failedItems = computed(
  () => props.detail?.items.filter((item) => item.status === 'failed') ?? [],
)
const needsOverride = computed(() => detailNeedsComplianceOverride(props.detail))
const maxRetryReached = computed(() => detailHasMaxRetryFailed(props.detail))
const blockedReason = computed(() => {
  if (!needsOverride.value) return ''
  if (!canOverride.value) {
    return '存在 42214 warn 灰区拦截失败项，需要 compliance.override 权限并填写放行理由；当前账号无权限。'
  }
  return ''
})

const overrideFieldError = computed(
  () =>
    fieldErrors.value['compliance_override.reason']?.join('；') ||
    fieldErrors.value['compliance_override']?.join('；') ||
    '',
)

function reset(): void {
  overrideReason.value = ''
  reason.value = ''
  submitting.value = false
  submitError.value = ''
  fieldErrors.value = {}
}

watch(
  () => props.modelValue,
  (opened) => {
    if (opened) reset()
  },
)

async function handleSubmit(): Promise<void> {
  if (!props.detail || submitting.value) return
  submitError.value = ''
  const errors: FieldErrors = {}
  const jobId = props.detail.job.job_id
  if (!failedItems.value.length) {
    errors.ids = ['当前任务没有失败项，无需重试']
  }
  if (maxRetryReached.value) {
    errors.ids = ['存在重试次数已达上限（3 次）的失败项，服务端将拒绝重试（409/40902）']
  }
  const overrideText = overrideReason.value.trim()
  if (needsOverride.value) {
    if (!canOverride.value) {
      errors['compliance_override.reason'] = [blockedReason.value]
    } else if (overrideText.length < 4 || overrideText.length > 500) {
      errors['compliance_override.reason'] = ['存在 warn 灰区失败项，必须填写 4–500 字放行理由']
    }
  } else if (overrideText && (overrideText.length < 4 || overrideText.length > 500)) {
    errors['compliance_override.reason'] = ['放行理由需为 4–500 字']
  }
  if (reason.value.trim().length > 255) {
    errors.reason = ['重试原因不超过 255 字']
  }
  fieldErrors.value = errors
  if (Object.keys(errors).length) {
    const firstMessage = errors[Object.keys(errors)[0]]?.[0]
    if (firstMessage) ElMessage.warning(firstMessage)
    return
  }

  const payload: PublishJobRetryRequest = {}
  if (overrideText) payload.compliance_override = { reason: overrideText }
  if (reason.value.trim()) payload.reason = reason.value.trim()

  submitting.value = true
  try {
    const updated = await retryPublishJobFailed(jobId, payload)
    emit('completed', updated)
    if (updated.job.failed_count === 0) {
      ElMessage.success(`重试完成：全部 ${updated.job.success_count} 条成功`)
    } else {
      ElMessage.warning(
        `重试完成：成功 ${updated.job.success_count} 条，仍有 ${updated.job.failed_count} 条失败`,
      )
    }
    visible.value = false
  } catch (error) {
    submitError.value = apiErrorText(error, '重试失败项失败')
    fieldErrors.value = extractFieldErrors(error)
    if (error instanceof ApiError && (error.code === 42213 || error.code === 42214)) {
      submitError.value = `错误码 ${error.code}：${error.message || '合规拦截'}`
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <el-dialog v-model="visible" :title="`重试失败项 · ${contentTypeLabel}任务 #${detail?.job.job_id ?? ''}`" width="560px" destroy-on-close>
    <div v-if="detail" class="dialog-body">
      <p class="dialog-line">
        <span class="dialog-label">任务</span>
        <span>
          #{{ detail.job.job_id }}，失败 {{ failedItems.length }} / 共 {{ detail.job.total_count }} 条
        </span>
      </p>
      <p class="form-hint">
        仅对失败的子项按原参数重新同步执行；单条失败不中断其他条目；重试后按最新子项结果重算任务状态；重试上限 3 次。
      </p>

      <el-alert
        v-if="maxRetryReached"
        type="error"
        :closable="false"
        show-icon
        title="存在重试次数已达上限（3 次）的失败项，无法继续重试"
      />
      <el-alert
        v-if="needsOverride"
        :type="canOverride ? 'warning' : 'error'"
        :closable="false"
        show-icon
        :title="canOverride ? '失败项包含 42214 warn 灰区拦截，需填写放行理由' : blockedReason"
      >
        <p v-if="canOverride" class="block-hint">
          需具备 compliance.override 权限（默认仅超管），填写 4–500 字理由随重试请求提交；hard 硬拦截不可放行。
        </p>
      </el-alert>

      <el-form label-position="top" @submit.prevent>
        <el-form-item
          label="合规灰区放行理由（warn 失败项必填，4–500 字；可选覆盖原任务理由）"
          :error="overrideFieldError"
        >
          <el-input
            v-model="overrideReason"
            type="textarea"
            :rows="3"
            maxlength="500"
            show-word-limit
            :disabled="needsOverride && !canOverride"
            placeholder="说明为何该内容可放行（将写入审计）"
          />
        </el-form-item>
        <el-form-item label="重试原因（可选，≤255 字，写入审计）">
          <el-input
            v-model="reason"
            maxlength="255"
            show-word-limit
            placeholder="如：已修改内容后重试"
          />
        </el-form-item>
      </el-form>

      <el-alert v-if="submitError" type="error" :closable="false" show-icon :title="submitError" />
      <el-alert
        v-if="Object.keys(fieldErrors).length"
        type="warning"
        :closable="false"
        show-icon
        title="请求校验失败（422 data.fields）"
      >
        <ul class="field-error-list">
          <li v-for="(messages, field) in fieldErrors" :key="field">
            <span class="mono">{{ field }}</span>：{{ messages.join('；') }}
          </li>
        </ul>
      </el-alert>
    </div>
    <template #footer>
      <el-button @click="visible = false">取消</el-button>
      <el-button
        type="warning"
        :loading="submitting"
        :disabled="maxRetryReached || (needsOverride && !canOverride)"
        @click="handleSubmit"
      >
        确认重试失败项
      </el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.dialog-line {
  display: flex;
  gap: var(--space-3);
  margin: 0;
  font-size: var(--font-size-sm);
}

.dialog-label {
  flex: 0 0 44px;
  color: var(--muted);
}

.block-hint {
  margin: 0;
  font-size: var(--font-size-xs);
  line-height: 1.6;
}

.field-error-list {
  margin: 0;
  padding-left: 18px;
  line-height: 1.7;
}
</style>
