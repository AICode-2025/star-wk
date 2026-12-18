<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { createPublishJob } from '@/api/publishJobs'
import ComplianceHitsTable from '@/components/ComplianceHitsTable.vue'
import { useUserStore } from '@/stores'
import type {
  ComplianceBlockData,
  ComplianceStatus,
  JobItemStatus,
  PublishChannel,
  PublishChannelOutcome,
  PublishContentType,
  PublishJobAction,
  PublishJobCreateRequest,
  PublishJobDetail,
  PublishJobTarget,
} from '@/types'
import {
  COMPLIANCE_STATUS_OPTIONS,
  COMPLIANCE_STATUS_TAG,
  JOB_ITEM_STATUS_OPTIONS,
  JOB_ITEM_STATUS_TAG,
  PUBLISH_CHANNEL_OPTIONS,
  PUBLISH_CHANNEL_OUTCOME_OPTIONS,
  PUBLISH_CHANNEL_OUTCOME_TAG,
  PUBLISH_CONTENT_STATUS_OPTIONS,
  PUBLISH_CONTENT_TYPE_OPTIONS,
  optionLabel,
} from '@/constants/enums'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'
import { complianceErrorLabel, extractComplianceBlock } from '@/utils/compliance'
import {
  channelIssueTexts,
  generateIdempotencyKey,
  itemNeedsComplianceOverride,
} from '@/utils/publishJob'

type PublishMode = 'publish' | 'offline' | 'republish'

interface ComplianceRow {
  target: PublishJobTarget
  status: ComplianceStatus
  reason: string
  scanId: number | null
}

const props = defineProps<{
  modelValue: boolean
  contentType: PublishContentType
  mode: PublishMode
  targets: PublishJobTarget[]
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', value: boolean): void
  (e: 'completed', detail: PublishJobDetail): void
}>()

const router = useRouter()
const userStore = useUserStore()

const visible = computed({
  get: () => props.modelValue,
  set: (value: boolean) => emit('update:modelValue', value),
})

const channels = ref<PublishChannel[]>(['h5'])
const reason = ref('')
const overrideReason = ref('')
const submitting = ref(false)
const submitError = ref('')
const complianceBlock = ref<ComplianceBlockData | null>(null)
const fieldErrors = ref<FieldErrors>({})
const result = ref<PublishJobDetail | null>(null)
const idempotencyKey = ref('')

const isOffline = computed(() => props.mode === 'offline')
const action = computed<PublishJobAction>(() => (isOffline.value ? 'offline' : 'publish'))
const actionLabel = computed(() => {
  if (props.mode === 'offline') return '下线'
  if (props.mode === 'republish') return '重新发布'
  return '发布'
})
const contentLabel = computed(() => optionLabel(PUBLISH_CONTENT_TYPE_OPTIONS, props.contentType))
const dialogTitle = computed(() => `${actionLabel.value}${contentLabel.value}`)
const showChannels = computed(() => !isOffline.value)
const showCompliance = computed(() => showChannels.value && channels.value.includes('mp-weixin'))

const canOverride = computed(() => userStore.hasPermission('compliance.override'))

const linkOnlyTargets = computed(() =>
  props.targets.filter((target) => target.storage_kind === 'link_only'),
)
const allLinkOnly = computed(
  () => props.targets.length > 0 && linkOnlyTargets.value.length === props.targets.length,
)

const complianceRows = computed<ComplianceRow[]>(() =>
  props.targets.map((target) => {
    const summary = target.mp_compliance
    return {
      target,
      status: (summary?.status ?? 'not_scanned') as ComplianceStatus,
      reason: summary?.reason?.trim() || '',
      scanId: summary?.latest_scan_id ?? null,
    }
  }),
)
const hardRows = computed(() => complianceRows.value.filter((row) => row.status === 'block'))
const warnRows = computed(() => complianceRows.value.filter((row) => row.status === 'warn'))

const complianceAlertTitle = computed(() => {
  if (hardRows.value.length) {
    return `合规扫描结果：${hardRows.value.length} 条命中 hard 硬拦截（不可放行）`
  }
  if (warnRows.value.length) {
    return `合规扫描结果：${warnRows.value.length} 条命中 warn 灰区（需填写放行理由）`
  }
  return `合规扫描结果：未发现 hard/warn 命中（共 ${complianceRows.value.length} 条）`
})

const complianceAlertType = computed<'error' | 'warning' | 'success'>(() => {
  if (hardRows.value.length) return 'error'
  if (warnRows.value.length) return 'warning'
  return 'success'
})

const targetTitleMap = computed(
  () => new Map(props.targets.map((target) => [target.id, target.title])),
)

const targetPreview = computed(() => {
  const preview = props.targets.slice(0, 5).map((target) => `#${target.id} ${target.title}`)
  const suffix = props.targets.length > 5 ? ` 等 ${props.targets.length} 条` : ''
  return preview.join('、') + suffix
})

const resultNeedsOverride = computed(
  () =>
    result.value?.items.some(
      (item) => item.status === 'failed' && itemNeedsComplianceOverride(item),
    ) ?? false,
)

const resultHasBlockedChannels = computed(
  () =>
    result.value?.items.some(
      (item) =>
        (item.blocked_channels?.length ?? 0) > 0 ||
        (item.channel_results?.some((channel) => channel.result === 'blocked') ?? false),
    ) ?? false,
)

function reset(): void {
  channels.value = ['h5']
  reason.value = ''
  overrideReason.value = ''
  submitting.value = false
  submitError.value = ''
  complianceBlock.value = null
  fieldErrors.value = {}
  result.value = null
  idempotencyKey.value = generateIdempotencyKey()
}

watch(
  () => props.modelValue,
  (opened) => {
    if (opened) reset()
  },
)

watch(
  [channels, reason, overrideReason],
  () => {
    if (!visible.value || submitting.value || result.value) return
    idempotencyKey.value = generateIdempotencyKey()
  },
  { deep: true },
)

function targetTitle(targetId: number): string {
  return targetTitleMap.value.get(targetId) ?? '—'
}

function channelLabel(channel: string): string {
  return PUBLISH_CHANNEL_OPTIONS.find((item) => item.value === channel)?.label ?? channel
}

function outcomeLabel(outcome: PublishChannelOutcome): string {
  return optionLabel(PUBLISH_CHANNEL_OUTCOME_OPTIONS, outcome)
}

function validate(): FieldErrors {
  const errors: FieldErrors = {}
  const ids = props.targets.map((target) => target.id)
  if (!ids.length) {
    errors.ids = ['请至少选择一个目标内容']
  } else if (ids.length > 100) {
    errors.ids = [`单次最多操作 100 条，当前已选 ${ids.length} 条，请减少选择后分批提交`]
  } else if (new Set(ids).size !== ids.length) {
    errors.ids = ['目标 ID 不能重复，请重新选择']
  }
  if (!isOffline.value && !channels.value.length) {
    errors.channels = ['请至少选择一个发布渠道']
  }
  if (reason.value.trim().length > 512) {
    errors.reason = ['备注/下线原因不超过 512 字']
  }
  if (showCompliance.value) {
    const overrideText = overrideReason.value.trim()
    if (warnRows.value.length) {
      if (!canOverride.value) {
        errors['compliance_override.reason'] = [
          '存在 warn 灰区命中，需 compliance.override 权限并填写 4–500 字放行理由；请取消勾选微信小程序或由超管处理',
        ]
      } else if (overrideText.length < 4 || overrideText.length > 500) {
        errors['compliance_override.reason'] = ['存在 warn 灰区命中，必须填写 4–500 字放行理由']
      }
    } else if (overrideText && (overrideText.length < 4 || overrideText.length > 500)) {
      errors['compliance_override.reason'] = ['放行理由需为 4–500 字']
    }
  }
  return errors
}

async function handleSubmit(): Promise<void> {
  if (submitting.value) return
  submitError.value = ''
  complianceBlock.value = null
  const errors = validate()
  fieldErrors.value = errors
  if (Object.keys(errors).length) {
    const firstMessage = errors[Object.keys(errors)[0]]?.[0]
    if (firstMessage) ElMessage.warning(firstMessage)
    return
  }
  const payload: PublishJobCreateRequest = {
    content_type: props.contentType,
    action: action.value,
    ids: props.targets.map((target) => target.id),
  }
  if (!isOffline.value) {
    payload.channels = [...channels.value]
  }
  const reasonText = reason.value.trim()
  if (reasonText) payload.reason = reasonText
  const overrideText = overrideReason.value.trim()
  if (showCompliance.value && overrideText) {
    payload.compliance_override = { reason: overrideText }
  }
  if (!idempotencyKey.value) {
    idempotencyKey.value = generateIdempotencyKey()
  }
  submitting.value = true
  try {
    const detail = await createPublishJob(payload, idempotencyKey.value)
    result.value = detail
    emit('completed', detail)
    if (detail.job.failed_count === 0) {
      ElMessage.success(
        `${actionLabel.value}完成：任务 #${detail.job.job_id}，成功 ${detail.job.success_count} 条`,
      )
    } else {
      ElMessage.warning(
        `${actionLabel.value}完成：任务 #${detail.job.job_id}，成功 ${detail.job.success_count} 条，失败 ${detail.job.failed_count} 条`,
      )
    }
  } catch (error) {
    submitError.value = apiErrorText(error, `${actionLabel.value}失败`)
    fieldErrors.value = extractFieldErrors(error)
    complianceBlock.value = extractComplianceBlock(error)
  } finally {
    submitting.value = false
  }
}

function goTaskDetail(): void {
  if (!result.value) return
  const jobId = result.value.job.job_id
  visible.value = false
  void router.push({ path: '/publish', query: { tab: 'content', job_id: String(jobId) } })
}
</script>

<template>
  <el-dialog v-model="visible" :title="dialogTitle" width="720px" destroy-on-close>
    <div v-if="result" class="dialog-body">
      <el-alert
        :type="result.job.failed_count === 0 ? 'success' : 'warning'"
        :closable="false"
        show-icon
        :title="`任务 #${result.job.job_id} 已执行（${result.job.status}）：共 ${result.job.total_count} 条，成功 ${result.job.success_count} 条，失败 ${result.job.failed_count} 条`"
      >
        <p v-if="resultHasBlockedChannels" class="block-hint">
          存在被合规拦截的渠道：仅微信小程序渠道受影响，H5/App/WEB 不受手机端合规规则影响；详见逐条结果。
        </p>
        <p v-if="resultNeedsOverride" class="block-hint">
          存在 42214 warn 灰区拦截的失败项：请前往发布任务详情填写放行理由后执行「重试失败项」。
        </p>
      </el-alert>

      <el-table :data="result.items" row-key="item_id" size="small" empty-text="暂无逐条结果">
        <el-table-column type="expand">
          <template #default="{ row }">
            <div class="item-expand">
              <div v-if="row.channel_results?.length" class="channel-list">
                <div v-for="channel in row.channel_results" :key="channel.channel" class="channel-block">
                  <div class="channel-head">
                    <el-tag
                      :type="PUBLISH_CHANNEL_OUTCOME_TAG[channel.result as PublishChannelOutcome]"
                      size="small"
                      effect="light"
                    >
                      {{ channelLabel(channel.channel) }} · {{ outcomeLabel(channel.result) }}
                    </el-tag>
                    <span v-if="channel.error_code" class="error-text">
                      {{ channel.error_code }} {{ channel.reason || '' }}
                    </span>
                    <span v-else-if="channel.reason" class="muted">{{ channel.reason }}</span>
                    <span v-if="channel.scan_id" class="mono muted">scan_id={{ channel.scan_id }}</span>
                  </div>
                  <ComplianceHitsTable v-if="channel.hits?.length" :hits="channel.hits" />
                </div>
              </div>
              <div v-if="row.blocked_channels?.length && !row.channel_results?.length" class="channel-list">
                <div v-for="blocked in row.blocked_channels" :key="blocked.channel" class="channel-block">
                  <div class="channel-head">
                    <el-tag type="danger" size="small" effect="light">
                      {{ channelLabel(blocked.channel) }} · 被拦截
                    </el-tag>
                    <span class="error-text">{{ complianceErrorLabel(blocked.error_code) }}：{{ blocked.reason }}</span>
                    <span class="mono muted">scan_id={{ blocked.scan_id }}</span>
                  </div>
                  <ComplianceHitsTable v-if="blocked.hits.length" :hits="blocked.hits" />
                </div>
              </div>
              <div v-if="row.mp_compliance" class="mp-summary">
                小程序合规：{{ optionLabel(COMPLIANCE_STATUS_OPTIONS, row.mp_compliance.status) }}
                <span v-if="row.mp_compliance.reason">（{{ row.mp_compliance.reason }}）</span>
                <span v-if="row.mp_compliance.latest_scan_id" class="mono muted">
                  scan_id={{ row.mp_compliance.latest_scan_id }}
                </span>
              </div>
              <p
                v-if="!row.channel_results?.length && !row.blocked_channels?.length && !row.mp_compliance"
                class="muted"
              >
                无逐渠道结果
              </p>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="目标" min-width="170">
          <template #default="{ row }">
            <span class="mono">#{{ row.target_id }}</span>
            <span class="target-title">{{ targetTitle(row.target_id) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="86">
          <template #default="{ row }">
            <el-tag :type="JOB_ITEM_STATUS_TAG[row.status as JobItemStatus]" size="small" effect="light">
              {{ optionLabel(JOB_ITEM_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="失败/成功原因" min-width="200">
          <template #default="{ row }">
            <template v-if="row.error_code || row.error_message">
              <span class="error-text">
                <span v-if="row.error_code" class="mono">{{ row.error_code }}</span>
                {{ row.error_message || '' }}
              </span>
            </template>
            <span v-else class="muted">成功</span>
          </template>
        </el-table-column>
        <el-table-column label="逐渠道结果" min-width="150">
          <template #default="{ row }">
            <div v-if="row.channel_results?.length" class="outcome-tags">
              <el-tag
                v-for="channel in row.channel_results"
                :key="channel.channel"
                :type="PUBLISH_CHANNEL_OUTCOME_TAG[channel.result as PublishChannelOutcome]"
                size="small"
                effect="plain"
              >
                {{ channelLabel(channel.channel) }}:{{ outcomeLabel(channel.result) }}
              </el-tag>
              <p
                v-for="message in channelIssueTexts(row.channel_results)"
                :key="message"
                class="error-text channel-issue"
              >
                {{ message }}
              </p>
            </div>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="内容状态" width="86">
          <template #default="{ row }">
            <span class="muted">{{ optionLabel(PUBLISH_CONTENT_STATUS_OPTIONS, row.content_status) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="重试" width="60">
          <template #default="{ row }">
            <span class="mono">{{ row.retry_count }}</span>
          </template>
        </el-table-column>
      </el-table>
      <p class="form-hint">展开任意条目可查看逐渠道结果、合规命中明细与 scan_id。</p>
    </div>

    <div v-else class="dialog-body">
      <p class="dialog-line">
        <span class="dialog-label">目标</span>
        <span>{{ contentLabel }} 共 {{ targets.length }} 条：{{ targetPreview || '未选择' }}</span>
      </p>

      <el-alert
        v-if="isOffline"
        type="warning"
        :closable="false"
        show-icon
        title="下线复用既有下架语义，不撤销用户权益"
      >
        仅已发布（published）内容可下线，其他状态该条失败 409/40902；下线不撤销 entitlement；渠道参数忽略。
      </el-alert>

      <template v-if="showChannels">
        <div class="channel-section">
          <p class="section-label">发布渠道（多选）</p>
          <p class="form-hint">
            默认仅勾选 H5；微信小程序需显式勾选；WEB 对应 PC 浏览器出口。
          </p>
          <el-checkbox-group v-model="channels" class="channel-group">
            <el-checkbox
              v-for="item in PUBLISH_CHANNEL_OPTIONS"
              :key="item.value"
              :value="item.value"
              :disabled="allLinkOnly && item.value === 'mp-weixin'"
            >
              {{ item.label }}
            </el-checkbox>
          </el-checkbox-group>
          <p v-if="fieldErrorText(fieldErrors, 'channels')" class="field-error">
            {{ fieldErrorText(fieldErrors, 'channels') }}
          </p>
          <p v-if="linkOnlyTargets.length" class="form-hint">
            仅外链资源（link_only）不进入微信小程序；相关条目勾选小程序将失败（42202/40002）。
          </p>
          <p v-if="contentType !== 'resource'" class="form-hint">
            资讯/周报沿用既有全端发布语义（D-024），不按渠道拆分 publish_task；渠道随请求提交校验。
          </p>
        </div>

        <template v-if="showCompliance">
          <el-alert :type="complianceAlertType" :closable="false" show-icon :title="complianceAlertTitle">
            <p class="block-hint">
              以下为最近一次合规扫描结果（发布时服务端按最新规则同步扫描）；仅微信小程序渠道受手机端合规规则约束，H5/App/WEB 不受影响；hard 不可放行，warn 需具备 compliance.override 权限并填写理由。
            </p>
            <div class="compliance-list">
              <div v-for="row in complianceRows" :key="row.target.id" class="compliance-row">
                <span class="compliance-target">#{{ row.target.id }} {{ row.target.title }}</span>
                <el-tag :type="COMPLIANCE_STATUS_TAG[row.status]" size="small" effect="light">
                  {{ optionLabel(COMPLIANCE_STATUS_OPTIONS, row.status) }}
                </el-tag>
                <span v-if="row.reason || row.status === 'block'" :class="row.status === 'block' ? 'error-text' : 'muted'">
                  {{ row.reason || '命中 hard 硬拦截规则' }}
                </span>
                <span v-if="row.scanId" class="mono muted">scan_id={{ row.scanId }}</span>
              </div>
            </div>
          </el-alert>

          <p v-if="hardRows.length" class="form-hint error-text">
            hard 硬拦截不可放行：仅勾选微信小程序时该条失败（42213）；混合渠道时将剔除小程序渠道并继续发布其他渠道。
          </p>

          <div v-if="warnRows.length" class="override-box">
            <template v-if="canOverride">
              <p class="form-hint">
                warn 灰区放行（compliance.override）：必须填写 4–500 字理由，提交时随请求发送并写入审计；不填写将无法提交。
              </p>
              <el-input
                v-model="overrideReason"
                type="textarea"
                :rows="3"
                maxlength="500"
                show-word-limit
                placeholder="放行理由（必填，4–500 字）"
              />
              <p v-if="fieldErrorText(fieldErrors, 'compliance_override.reason')" class="field-error">
                {{ fieldErrorText(fieldErrors, 'compliance_override.reason') }}
              </p>
            </template>
            <p v-else class="form-hint error-text">
              当前账号无 compliance.override 权限，无法放行 warn 灰区；请取消勾选微信小程序，或由超管放行后再提交。
            </p>
          </div>
        </template>
      </template>

      <el-form label-position="top" @submit.prevent>
        <el-form-item :label="isOffline ? '下线原因（可选，≤512 字，写入审计）' : '备注（可选，≤512 字）'">
          <el-input
            v-model="reason"
            type="textarea"
            :rows="2"
            maxlength="512"
            show-word-limit
            :placeholder="isOffline ? '请输入下线原因（可选，用于审计）' : '请输入任务备注（可选）'"
          />
        </el-form-item>
      </el-form>

      <el-alert v-if="submitError" type="error" :closable="false" show-icon :title="submitError" />

      <el-alert
        v-if="complianceBlock"
        :type="complianceBlock.error_code === 42213 ? 'error' : 'warning'"
        :closable="false"
        show-icon
        :title="`${complianceErrorLabel(complianceBlock.error_code)}：${complianceBlock.reason || '命中合规规则'}`"
      >
        <ComplianceHitsTable :hits="complianceBlock.hits" />
      </el-alert>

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
      <template v-if="result">
        <el-button @click="visible = false">关闭</el-button>
        <el-button type="primary" @click="goTaskDetail">在发布任务中查看</el-button>
      </template>
      <template v-else>
        <el-button @click="visible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="handleSubmit">
          确认{{ actionLabel }}（{{ targets.length }} 条）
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

.dialog-line {
  display: flex;
  gap: var(--space-3);
  margin: 0;
  font-size: var(--font-size-sm);
  line-height: 1.5;
}

.dialog-label {
  flex: 0 0 44px;
  color: var(--muted);
}

.section-label {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.channel-section {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.channel-group {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.block-hint {
  margin: 0 0 var(--space-2);
  font-size: var(--font-size-xs);
  line-height: 1.6;
}

.compliance-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  max-height: 180px;
  overflow-y: auto;
}

.compliance-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  font-size: var(--font-size-xs);
}

.compliance-target {
  color: var(--text);
}

.override-box {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.field-error {
  margin: 0;
  color: var(--red);
  font-size: var(--font-size-xs);
}

.field-error-list {
  margin: 0;
  padding-left: 18px;
  line-height: 1.7;
}

.error-text {
  color: var(--red);
  font-size: var(--font-size-xs);
}

.item-expand {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding: var(--space-2) var(--space-4);
}

.channel-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.channel-block {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.channel-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  font-size: var(--font-size-xs);
}

.outcome-tags {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-1);
}

.channel-issue {
  flex-basis: 100%;
  margin: 0;
  line-height: 1.5;
}

.target-title {
  margin-left: var(--space-2);
  color: var(--text);
}

.mp-summary {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}
</style>
