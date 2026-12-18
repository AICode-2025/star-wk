<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { ArrowLeft, Refresh } from '@element-plus/icons-vue'
import ImportStatusTag from '@/components/ImportStatusTag.vue'
import { getLinkCheckJob, retryLinkCheckFailed } from '@/api/links'
import { ApiError } from '@/api/http'
import type {
  JobItemStatus,
  LinkCheckItem,
  LinkCheckJobDetail,
  LinkCheckSnapshot,
  LinkStatus,
} from '@/types'
import {
  JOB_ITEM_STATUS_OPTIONS,
  LINK_CHECK_SCOPE_OPTIONS,
  LINK_STATUS_OPTIONS,
  LINK_STATUS_TAG,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const route = useRoute()
const router = useRouter()

const jobId = computed(() => Number(route.params.job_id))
const loading = ref(false)
const loadingError = ref('')
const detail = ref<LinkCheckJobDetail | null>(null)
const actionLoading = ref<'retry-all' | null>(null)
const retryingItemId = ref<number | null>(null)
const statusFilter = ref<JobItemStatus | ''>('')

const job = computed(() => detail.value?.job ?? null)
const canRetryAll = computed(() => {
  const current = job.value
  if (!current) return false
  return current.failed_count > 0
})
const filteredItems = computed(() => {
  const items = detail.value?.items ?? []
  if (!statusFilter.value) return items
  return items.filter((item) => item.status === statusFilter.value)
})

async function loadDetail(): Promise<void> {
  if (!Number.isInteger(jobId.value) || jobId.value < 1) {
    loadingError.value = '巡检任务 ID 非法'
    detail.value = null
    return
  }
  loading.value = true
  loadingError.value = ''
  try {
    detail.value = await getLinkCheckJob(jobId.value)
  } catch (error) {
    detail.value = null
    loadingError.value = error instanceof ApiError ? error.message : '加载外链巡检任务详情失败'
  } finally {
    loading.value = false
  }
}

function goList(): void {
  void router.push({ name: 'links' })
}

function canRetryItem(item: LinkCheckItem): boolean {
  return item.status === 'failed' && item.retry_count < 3
}

async function handleRetryAll(): Promise<void> {
  const current = job.value
  if (!current || actionLoading.value) return
  try {
    await ElMessageBox.confirm(
      `确认重试巡检任务 #${current.job_id} 的全部失败子项（${current.failed_count} 条）？仅重试 failed 子项，上限 3 次；结果将回写 resource.extra.link_status/fail_count。`,
      '重试巡检失败项',
      { type: 'warning', confirmButtonText: '确认重试', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  actionLoading.value = 'retry-all'
  try {
    detail.value = await retryLinkCheckFailed(current.job_id, { confirm: true })
    ElMessage.success('巡检失败项已重试（本地 Mock 同步完成）')
  } catch (error) {
    ElMessage.error(error instanceof ApiError ? error.message : '重试失败')
  } finally {
    actionLoading.value = null
  }
}

async function handleRetryItem(item: LinkCheckItem): Promise<void> {
  if (actionLoading.value || retryingItemId.value !== null) return
  if (item.status !== 'failed' || item.retry_count >= 3) return
  try {
    await ElMessageBox.confirm(
      `确认仅重试失败子项 #${item.item_id}（资源 #${item.resource_id}）？已重试 ${item.retry_count} 次，上限 3 次。`,
      '重试巡检失败子项',
      { type: 'warning', confirmButtonText: '确认重试', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  retryingItemId.value = item.item_id
  try {
    detail.value = await retryLinkCheckFailed(jobId.value, {
      confirm: true,
      item_ids: [item.item_id],
    })
    ElMessage.success(`子项 #${item.item_id} 已重试（本地 Mock）`)
  } catch (error) {
    ElMessage.error(error instanceof ApiError ? error.message : '重试子项失败')
  } finally {
    retryingItemId.value = null
  }
}

function snapshotText(snapshot: LinkCheckSnapshot | null | undefined): string {
  if (!snapshot) return '—'
  const parts: string[] = []
  if (snapshot.link_status) parts.push(snapshot.link_status)
  if (snapshot.http_status !== null && snapshot.http_status !== undefined) {
    parts.push(`HTTP ${snapshot.http_status}`)
  }
  if (snapshot.fail_count !== undefined) parts.push(`fail_count ${snapshot.fail_count}`)
  return parts.length ? parts.join(' · ') : '—'
}

function snapshotJson(snapshot: LinkCheckSnapshot | null | undefined): string {
  if (!snapshot) return 'null（无快照）'
  return JSON.stringify(snapshot, null, 2)
}

watch(jobId, () => {
  statusFilter.value = ''
  void loadDetail()
})

onMounted(() => {
  void loadDetail()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="head-left">
        <el-button text size="small" class="back-btn" @click="goList">
          <el-icon><ArrowLeft /></el-icon>
          返回外链巡检列表
        </el-button>
        <div class="title-row">
          <h1>外链巡检任务 <span class="mono">#{{ jobId }}</span></h1>
          <ImportStatusTag v-if="detail" :status="detail.job.status" scope="job" />
          <span class="mock-badge">本地 Mock</span>
        </div>
        <p class="sub">
          结果子项单批上限 500；快照已脱敏，不含真实 URL / 提取码；失败项重试上限 3 次。
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" :disabled="!!actionLoading" @click="loadDetail">刷新</el-button>
        <el-button
          v-if="canRetryAll"
          type="warning"
          :loading="actionLoading === 'retry-all'"
          :disabled="!!actionLoading || retryingItemId !== null"
          @click="handleRetryAll"
        >
          重试失败项（{{ job?.failed_count ?? 0 }}）
        </el-button>
      </div>
    </header>

    <div v-if="loadingError" class="card message-card error-card">
      <span class="message-text">{{ loadingError }}</span>
      <div class="message-actions">
        <el-button size="small" @click="goList">返回列表</el-button>
        <el-button v-if="Number.isInteger(jobId) && jobId >= 1" size="small" type="primary" @click="loadDetail">
          重试加载
        </el-button>
      </div>
    </div>

    <template v-else-if="detail && job">
      <div class="card">
        <div class="card-head">
          <h2>任务摘要</h2>
          <span class="head-hint mono">GET /link-checks/{{ job.job_id }}</span>
        </div>
        <div class="summary-body">
          <div class="meta-grid">
            <div class="meta-item">
              <span class="meta-label">任务 ID</span>
              <span class="meta-value mono">#{{ job.job_id }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">巡检范围 scope</span>
              <span class="meta-value">{{ optionLabel(LINK_CHECK_SCOPE_OPTIONS, job.scope) }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">状态</span>
              <span class="meta-value">{{ job.status }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">总数 / 成功 / 失败</span>
              <span class="meta-value mono">
                {{ job.total_count }} / {{ job.success_count }} / {{ job.failed_count }}
              </span>
            </div>
            <div class="meta-item">
              <span class="meta-label">判为失效 invalid_count</span>
              <span class="meta-value mono" :class="{ 'danger-text': (job.invalid_count ?? 0) > 0 }">
                {{ job.invalid_count ?? 0 }}
              </span>
            </div>
            <div class="meta-item">
              <span class="meta-label">创建人</span>
              <span class="meta-value mono">#{{ job.created_by }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">创建时间</span>
              <span class="meta-value mono">{{ formatDateTime(job.created_at) }}</span>
            </div>
            <div class="meta-item">
              <span class="meta-label">更新时间</span>
              <span class="meta-value mono">{{ formatDateTime(job.updated_at) }}</span>
            </div>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head">
          <h2>巡检子项（{{ filteredItems.length }} / {{ detail.items.length }}）</h2>
          <el-select v-model="statusFilter" class="status-filter" placeholder="全部子项状态" clearable size="small">
            <el-option
              v-for="item in JOB_ITEM_STATUS_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </el-select>
        </div>

        <el-table :data="filteredItems" row-key="item_id">
          <el-table-column type="expand" width="38">
            <template #default="{ row }">
              <div class="expand-panel">
                <div class="snapshot-block">
                  <span class="snapshot-title">巡检前 before</span>
                  <pre class="json-block">{{ snapshotJson(row.before) }}</pre>
                </div>
                <div class="snapshot-block">
                  <span class="snapshot-title">巡检后 after</span>
                  <pre class="json-block">{{ snapshotJson(row.after) }}</pre>
                </div>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="子项" width="86">
            <template #default="{ row }">
              <span class="mono">#{{ row.item_id }}</span>
            </template>
          </el-table-column>
          <el-table-column label="资源" width="94">
            <template #default="{ row }">
              <button class="link-btn mono" type="button" @click="router.push(`/resources/${row.resource_id}`)">
                #{{ row.resource_id }}
              </button>
            </template>
          </el-table-column>
          <el-table-column label="状态" width="108">
            <template #default="{ row }">
              <ImportStatusTag :status="row.status" scope="item" />
            </template>
          </el-table-column>
          <el-table-column label="重试次数" width="90">
            <template #default="{ row }">
              <span class="mono">{{ row.retry_count }} / 3</span>
            </template>
          </el-table-column>
          <el-table-column label="巡检前 before" min-width="170">
            <template #default="{ row }">
              <div class="snapshot-cell">
                <el-tag
                  v-if="row.before?.link_status"
                  :type="LINK_STATUS_TAG[row.before.link_status as LinkStatus]"
                  size="small"
                  effect="light"
                >
                  {{ optionLabel(LINK_STATUS_OPTIONS, row.before?.link_status) }}
                </el-tag>
                <span class="snapshot-text mono">{{ snapshotText(row.before) }}</span>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="巡检后 after" min-width="190">
            <template #default="{ row }">
              <div class="snapshot-cell">
                <el-tag
                  v-if="row.after?.link_status"
                  :type="LINK_STATUS_TAG[row.after.link_status as LinkStatus]"
                  size="small"
                  effect="light"
                >
                  {{ optionLabel(LINK_STATUS_OPTIONS, row.after?.link_status) }}
                </el-tag>
                <span class="snapshot-text mono">{{ snapshotText(row.after) }}</span>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="失败摘要（脱敏）" min-width="220">
            <template #default="{ row }">
              <div v-if="row.after?.error || row.error_message" class="reason-cell">
                <span class="reason-text">{{ row.after?.error || row.error_message }}</span>
                <span v-if="row.error_code !== null && row.error_code !== undefined" class="reason-code mono">
                  code {{ row.error_code }}
                </span>
              </div>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>
          <el-table-column label="更新时间" width="150">
            <template #default="{ row }">
              <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="86" align="right">
            <template #default="{ row }">
              <span v-if="row.status === 'failed' && !canRetryItem(row)" class="retry-limit">上限</span>
              <el-button
                v-else-if="row.status === 'failed'"
                link
                type="primary"
                size="small"
                :loading="retryingItemId === row.item_id"
                :disabled="!!actionLoading || (retryingItemId !== null && retryingItemId !== row.item_id)"
                @click="handleRetryItem(row)"
              >
                重试
              </el-button>
              <span v-else class="muted">—</span>
            </template>
          </el-table-column>
          <template #empty>
            <div class="empty">
              {{ statusFilter ? '当前状态筛选下没有巡检子项' : '该任务暂无巡检子项' }}
            </div>
          </template>
        </el-table>
      </div>
    </template>

    <div v-else class="card message-card" v-loading="true">
      <span class="message-text">正在加载外链巡检任务…</span>
    </div>
  </section>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: var(--space-6);
}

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
  gap: var(--space-3);
}

.title-row h1 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-page);
  font-weight: var(--font-weight-strong);
}

.mock-badge {
  padding: 1px var(--space-2);
  color: var(--amber);
  font-size: var(--font-size-2xs);
  background: var(--amber-soft);
  border-radius: var(--radius-sm);
}

.sub {
  margin: var(--space-1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.page-actions {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin-left: auto;
}

.head-hint {
  margin-left: auto;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.status-filter {
  width: 148px;
}

.summary-body {
  padding: var(--space-5) var(--space-6);
}

.meta-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-5) var(--space-6);
}

.meta-item {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.meta-label {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.meta-value {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.danger-text {
  color: var(--red);
  font-weight: var(--font-weight-semibold);
}

.link-btn {
  padding: 0;
  color: var(--accent);
  font-size: var(--font-size-sm);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.link-btn:hover {
  text-decoration: underline;
}

.snapshot-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
  align-items: flex-start;
}

.snapshot-text {
  color: var(--text-2);
  font-size: var(--font-size-2xs);
}

.reason-cell {
  display: flex;
  flex-direction: column;
  gap: 1px;
}

.reason-text {
  color: var(--red);
  font-size: var(--font-size-xs);
  line-height: 1.5;
  word-break: break-word;
}

.reason-code {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.retry-limit,
.muted {
  color: var(--muted);
}

.retry-limit {
  font-size: var(--font-size-2xs);
}

.expand-panel {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-5);
  padding: var(--space-4) var(--space-6);
  background: var(--panel-2);
}

.snapshot-block {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  min-width: 0;
}

.snapshot-title {
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
}

.json-block {
  max-height: 180px;
  padding: var(--space-3);
  margin: 0;
  overflow: auto;
  color: var(--text-2);
  font-family: var(--mono);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
  white-space: pre-wrap;
  word-break: break-all;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
}

.empty {
  padding: var(--space-8) 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
}

.message-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-4);
  padding: var(--space-8) var(--space-6);
  min-height: 120px;
}

.error-card .message-text {
  color: var(--red);
  font-size: var(--font-size-sm);
}

.message-card .message-text {
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.message-actions {
  display: flex;
  gap: var(--space-3);
}

@media (max-width: 1100px) {
  .meta-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .expand-panel {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
