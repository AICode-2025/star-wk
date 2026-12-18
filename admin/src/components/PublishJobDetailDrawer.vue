<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { Refresh } from '@element-plus/icons-vue'
import { getPublishJob } from '@/api/publishJobs'
import ComplianceHitsTable from '@/components/ComplianceHitsTable.vue'
import { useUserStore } from '@/stores'
import type {
  JobItemStatus,
  PublishChannelOutcome,
  PublishJobDetail,
  PublishJobItem,
} from '@/types'
import {
  COMPLIANCE_STATUS_OPTIONS,
  JOB_ITEM_STATUS_OPTIONS,
  JOB_ITEM_STATUS_TAG,
  JOB_STATUS_OPTIONS,
  JOB_STATUS_TAG,
  PUBLISH_CHANNEL_OPTIONS,
  PUBLISH_CHANNEL_OUTCOME_OPTIONS,
  PUBLISH_CHANNEL_OUTCOME_TAG,
  PUBLISH_CONTENT_STATUS_OPTIONS,
  PUBLISH_CONTENT_TYPE_OPTIONS,
  PUBLISH_JOB_ACTION_OPTIONS,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText } from '@/utils/errors'
import { complianceErrorLabel } from '@/utils/compliance'
import {
  channelIssueTexts,
  detailHasMaxRetryFailed,
  resolveJobAction,
  resolveJobChannels,
  resolveJobContentType,
  resolveJobIds,
} from '@/utils/publishJob'

const props = withDefaults(
  defineProps<{
    modelValue: boolean
    jobId: number | null
    refreshKey?: number
  }>(),
  { refreshKey: 0 },
)

const emit = defineEmits<{
  (e: 'update:modelValue', value: boolean): void
  (e: 'retry', detail: PublishJobDetail): void
}>()

const router = useRouter()
const userStore = useUserStore()

const visible = computed({
  get: () => props.modelValue,
  set: (value: boolean) => emit('update:modelValue', value),
})

const loading = ref(false)
const loadError = ref('')
const detail = ref<PublishJobDetail | null>(null)

const drawerTitle = computed(() =>
  props.jobId ? `内容发布任务 #${props.jobId}` : '内容发布任务详情',
)

const contentType = computed(() => resolveJobContentType(detail.value?.job, detail.value?.items))
const action = computed(() => resolveJobAction(detail.value?.job))
const channels = computed(() => resolveJobChannels(detail.value?.job))
const targetIds = computed(() => resolveJobIds(detail.value?.job))

const failedItems = computed(
  () => detail.value?.items.filter((item) => item.status === 'failed') ?? [],
)
const maxRetryReached = computed(() => detailHasMaxRetryFailed(detail.value))

const canOperate = computed(() => {
  const type = contentType.value
  if (type === 'resource') return userStore.hasPermission('resource.publish')
  if (type === 'article' || type === 'weekly') return userStore.hasPermission('article.publish')
  return false
})

const paramsReason = computed(() => {
  const value = detail.value?.job.params?.reason
  return typeof value === 'string' ? value : ''
})

const overrideReason = computed(() => {
  const raw = detail.value?.job.params?.compliance_override
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return ''
  const value = (raw as Record<string, unknown>).reason
  return typeof value === 'string' ? value : ''
})

const idsPreview = computed(() => {
  if (!targetIds.value.length) return '—'
  const preview = targetIds.value.slice(0, 10).map((id) => `#${id}`).join('、')
  return targetIds.value.length > 10 ? `${preview} 等 ${targetIds.value.length} 个` : preview
})

const channelsText = computed(() =>
  channels.value.length ? channels.value.map((channel) => channelLabel(channel)).join('、') : '—',
)

async function fetchDetail(): Promise<void> {
  if (!props.jobId) return
  loading.value = true
  loadError.value = ''
  try {
    detail.value = await getPublishJob(props.jobId)
  } catch (error) {
    detail.value = null
    loadError.value = apiErrorText(error, '加载内容发布任务详情失败')
  } finally {
    loading.value = false
  }
}

watch(
  [() => props.modelValue, () => props.jobId, () => props.refreshKey],
  ([opened, jobId]) => {
    if (!opened || !jobId) return
    void fetchDetail()
  },
)

function channelLabel(channel: string): string {
  return PUBLISH_CHANNEL_OPTIONS.find((item) => item.value === channel)?.label ?? channel
}

function taskIdsText(ids?: number[] | null): string {
  if (!ids?.length) return '—'
  return ids.map((id) => `#${id}`).join('、')
}

function outcomeLabel(outcome: PublishChannelOutcome): string {
  return optionLabel(PUBLISH_CHANNEL_OUTCOME_OPTIONS, outcome)
}

function goTarget(item: PublishJobItem): void {
  if (item.content_type === 'resource') {
    visible.value = false
    void router.push(`/resources/${item.target_id}`)
  } else if (item.content_type === 'weekly') {
    visible.value = false
    void router.push(`/weeklies/${item.target_id}`)
  } else {
    visible.value = false
    void router.push(`/articles/${item.target_id}`)
  }
}

function handleRetry(): void {
  if (!detail.value || !canOperate.value || maxRetryReached.value) return
  emit('retry', detail.value)
}
</script>

<template>
  <el-drawer v-model="visible" :title="drawerTitle" size="920px" destroy-on-close>
    <div v-loading="loading" class="drawer-body">
      <div v-if="loadError" class="error-banner">
        <span>{{ loadError }}</span>
        <el-button size="small" :icon="Refresh" @click="fetchDetail">重试</el-button>
      </div>

      <template v-if="detail">
        <div class="drawer-head">
          <div class="head-tags">
            <el-tag :type="JOB_STATUS_TAG[detail.job.status]" size="small" effect="light">
              {{ optionLabel(JOB_STATUS_OPTIONS, detail.job.status) }}
            </el-tag>
            <span class="muted">
              成功 {{ detail.job.success_count }} / 失败 {{ detail.job.failed_count }} / 共
              {{ detail.job.total_count }} 条
            </span>
          </div>
          <div class="head-actions">
            <el-tooltip
              v-if="failedItems.length && canOperate && maxRetryReached"
              content="存在重试次数已达上限（3 次）的失败项，无法重试"
              placement="top"
            >
              <span>
                <el-button type="warning" size="small" disabled>重试失败项</el-button>
              </span>
            </el-tooltip>
            <el-button
              v-else-if="failedItems.length && canOperate"
              type="warning"
              size="small"
              @click="handleRetry"
            >
              重试失败项（{{ failedItems.length }}）
            </el-button>
            <el-button size="small" :icon="Refresh" @click="fetchDetail">刷新</el-button>
          </div>
        </div>

        <el-descriptions :column="3" border size="small">
          <el-descriptions-item label="任务 ID">
            <span class="mono">{{ detail.job.job_id }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="内容类型">
            {{ contentType ? optionLabel(PUBLISH_CONTENT_TYPE_OPTIONS, contentType) : '—' }}
          </el-descriptions-item>
          <el-descriptions-item label="动作">
            {{ action ? optionLabel(PUBLISH_JOB_ACTION_OPTIONS, action) : '—' }}
          </el-descriptions-item>
          <el-descriptions-item label="创建人">
            {{ detail.job.created_by_name || `#${detail.job.created_by}` }}
          </el-descriptions-item>
          <el-descriptions-item label="创建时间">
            <span class="mono">{{ formatDateTime(detail.job.created_at) }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="更新时间">
            <span class="mono">{{ formatDateTime(detail.job.updated_at) }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="目标数量">
            <span class="mono">{{ detail.items.length || detail.job.total_count }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="目标 ID">
            {{ idsPreview }}
          </el-descriptions-item>
          <el-descriptions-item label="渠道">
            {{ channelsText }}
          </el-descriptions-item>
          <el-descriptions-item v-if="paramsReason" label="任务备注" :span="3">
            {{ paramsReason }}
          </el-descriptions-item>
          <el-descriptions-item v-if="overrideReason" label="合规放行理由" :span="3">
            {{ overrideReason }}
          </el-descriptions-item>
        </el-descriptions>

        <el-alert
          v-if="maxRetryReached"
          type="warning"
          :closable="false"
          show-icon
          title="存在重试次数已达上限（3 次）的失败项；无失败项或任一失败项达到上限时服务端拒绝重试（409/40902）。"
        />

        <h3 class="section-title">逐条结果（{{ detail.items.length }} 条）</h3>
        <el-table :data="detail.items" row-key="item_id" size="small" empty-text="暂无逐条结果">
          <el-table-column type="expand">
            <template #default="{ row }">
              <div class="item-expand">
                <div v-if="row.before || row.after" class="snapshot-line">
                  <span class="snapshot-label">执行前</span>
                  <span class="mono muted">{{ row.before ? JSON.stringify(row.before) : '—' }}</span>
                  <span class="snapshot-label">执行后</span>
                  <span class="mono muted">{{ row.after ? JSON.stringify(row.after) : '—' }}</span>
                </div>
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
                      <span class="error-text">
                        {{ complianceErrorLabel(blocked.error_code) }}：{{ blocked.reason }}
                      </span>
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
          <el-table-column label="子项" width="70">
            <template #default="{ row }">
              <span class="mono">{{ row.item_id }}</span>
            </template>
          </el-table-column>
          <el-table-column label="目标" min-width="150">
            <template #default="{ row }">
              <el-button link type="primary" size="small" @click="goTarget(row)">
                {{ optionLabel(PUBLISH_CONTENT_TYPE_OPTIONS, row.content_type) }} #{{ row.target_id }}
              </el-button>
            </template>
          </el-table-column>
          <el-table-column label="状态" width="86">
            <template #default="{ row }">
              <el-tag :type="JOB_ITEM_STATUS_TAG[row.status as JobItemStatus]" size="small" effect="light">
                {{ optionLabel(JOB_ITEM_STATUS_OPTIONS, row.status) }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column label="失败/成功原因" min-width="220">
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
          <el-table-column label="逐渠道结果" min-width="160">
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
          <el-table-column label="重试" width="70">
            <template #default="{ row }">
              <span class="mono">{{ row.retry_count }}/3</span>
            </template>
          </el-table-column>
          <el-table-column label="publish_task" width="110">
            <template #default="{ row }">
              <span v-if="row.task_ids?.length" class="mono">{{ taskIdsText(row.task_ids) }}</span>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>
        </el-table>
        <p class="form-hint">展开子项可查看逐渠道结果、合规命中明细、scan_id 与执行前后快照。</p>
      </template>
    </div>
  </el-drawer>
</template>

<style scoped>
.drawer-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  min-height: 160px;
}

.drawer-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  flex-wrap: wrap;
}

.head-tags {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  font-size: var(--font-size-xs);
}

.head-actions {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.section-title {
  margin: var(--space-2) 0 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.error-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-xs);
  background: var(--red-soft);
  border: 1px solid var(--red);
  border-radius: var(--radius-sm);
}

.item-expand {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding: var(--space-2) var(--space-4);
}

.snapshot-line {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  font-size: var(--font-size-xs);
  word-break: break-all;
}

.snapshot-label {
  color: var(--muted);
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

.mp-summary {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.error-text {
  color: var(--red);
  font-size: var(--font-size-xs);
}
</style>
