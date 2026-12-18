<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { takedownPendingResource, takedownResource } from '@/api/resources'
import type { Resource } from '@/types'
import { RESOURCE_STATUS_OPTIONS, optionLabel } from '@/constants/enums'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

export interface TakedownDonePayload {
  resource: Resource
  revoked_entitlement_count?: number
}

const props = defineProps<{
  modelValue: boolean
  resource: Resource | null
  mode: 'pending' | 'confirm'
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', value: boolean): void
  (e: 'done', result: TakedownDonePayload): void
}>()

const visible = computed({
  get: () => props.modelValue,
  set: (value: boolean) => emit('update:modelValue', value),
})

const reason = ref('')
const ticketNo = ref('')
const confirmed = ref(false)
const submitting = ref(false)
const submitError = ref('')
const fieldErrors = ref<FieldErrors>({})

const isPending = computed(() => props.mode === 'pending')
const title = computed(() => (isPending.value ? '标记侵权待下架' : '确认侵权下架'))
const statusLabel = computed(() => optionLabel(RESOURCE_STATUS_OPTIONS, props.resource?.status))

const flowHint = computed(() =>
  isPending.value
    ? '状态流转：published → takedown_pending。标记后清空发布通道、C 端不可见；不修改既有发布任务、不撤销用户权益。该状态需再执行「确认侵权下架」或等待 1B 申诉恢复。'
    : '状态流转：takedown_pending → takedown。确认后置为已侵权下架；同一事务将该资源全部 active 权益置为 revoked（保留记录，不物理删除），不可自动恢复；已撤销权益的退款/补偿先人工处理。',
)

function reset(): void {
  reason.value = ''
  ticketNo.value = ''
  confirmed.value = false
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

function validate(): FieldErrors {
  const errors: FieldErrors = {}
  const trimmedReason = reason.value.trim()
  if (!trimmedReason) {
    errors.reason = ['请输入原因（必填）']
  } else if (trimmedReason.length > 512) {
    errors.reason = ['原因不超过 512 字']
  }
  if (ticketNo.value.trim().length > 64) {
    errors.ticket_no = ['投诉/工单编号不超过 64 字']
  }
  if (!confirmed.value) {
    errors.confirm = ['请勾选确认后再提交']
  }
  return errors
}

async function handleSubmit(): Promise<void> {
  if (!props.resource || submitting.value) return
  submitError.value = ''
  const errors = validate()
  fieldErrors.value = errors
  if (Object.keys(errors).length) return
  const resourceId = props.resource.resource_id
  const reasonText = reason.value.trim()
  const ticket = ticketNo.value.trim()
  submitting.value = true
  try {
    if (isPending.value) {
      const updated = await takedownPendingResource(resourceId, {
        reason: reasonText,
        ...(ticket ? { ticket_no: ticket } : {}),
      })
      ElMessage.success('已标记为侵权待下架（C 端不可见，权益保留）')
      emit('done', { resource: updated })
    } else {
      const result = await takedownResource(resourceId, {
        reason: reasonText,
        ...(ticket ? { ticket_no: ticket } : {}),
        confirm: true,
      })
      ElMessage.success(`已确认侵权下架，撤销 ${result.revoked_entitlement_count} 条有效权益`)
      emit('done', result)
    }
    visible.value = false
  } catch (error) {
    submitError.value = apiErrorText(
      error,
      isPending.value ? '标记侵权待下架失败' : '确认侵权下架失败',
    )
    fieldErrors.value = extractFieldErrors(error)
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <el-dialog v-model="visible" :title="title" width="560px" destroy-on-close>
    <div v-if="resource" class="dialog-body">
      <div class="target-line">
        <span class="dialog-label">资源</span>
        <span>#{{ resource.resource_id }} {{ resource.title }}</span>
      </div>
      <div class="target-line">
        <span class="dialog-label">当前状态</span>
        <span>{{ statusLabel }}（{{ resource.status }}）</span>
      </div>
      <el-alert
        :type="isPending ? 'warning' : 'error'"
        :closable="false"
        show-icon
        :title="isPending ? '侵权待下架（临时下架）' : '确认侵权下架（撤销有效权益）'"
      >
        {{ flowHint }}
      </el-alert>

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
        <el-form-item label="原因（必填，1..512 字，写入审计）" :error="fieldErrorText(fieldErrors, 'reason')">
          <el-input
            v-model="reason"
            type="textarea"
            :rows="3"
            maxlength="512"
            show-word-limit
            placeholder="请输入投诉/侵权说明或确认下架原因"
          />
        </el-form-item>
        <el-form-item label="投诉/工单编号（可选，最多 64 字）" :error="fieldErrorText(fieldErrors, 'ticket_no')">
          <el-input v-model="ticketNo" maxlength="64" placeholder="如 TS-20261216-001" />
        </el-form-item>
        <el-form-item :error="fieldErrorText(fieldErrors, 'confirm')">
          <el-checkbox v-model="confirmed">
            <template v-if="isPending">
              我已确认将该资源标记为侵权待下架（C 端立即不可见，权益保留，不修改发布任务）
            </template>
            <template v-else>
              我已确认执行侵权下架，理解将撤销该资源全部 active 权益且保留记录、退款需人工处理
            </template>
          </el-checkbox>
        </el-form-item>
      </el-form>
    </div>
    <template #footer>
      <el-button @click="visible = false">取消</el-button>
      <el-button
        :type="isPending ? 'warning' : 'danger'"
        :loading="submitting"
        @click="handleSubmit"
      >
        {{ isPending ? '确认标记待下架' : '确认侵权下架' }}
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

.target-line {
  display: flex;
  gap: var(--space-3);
  margin: 0;
  font-size: var(--font-size-sm);
  line-height: 1.5;
}

.dialog-label {
  flex: 0 0 60px;
  color: var(--muted);
}

.field-error-list {
  margin: 0;
  padding-left: 18px;
  line-height: 1.7;
}
</style>
