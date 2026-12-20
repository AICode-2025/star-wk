<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Refresh, Search } from '@element-plus/icons-vue'
import {
  getReconcileDiff,
  listReconcileDiffs,
  resolveReconcileDiff,
} from '@/api/reconcile'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  PaymentProvider,
  ReconcileDiff,
  ReconcileDiffListQuery,
  ReconcileDiffStatus,
  ReconcileDiffType,
} from '@/types'
import {
  PAYMENT_PROVIDER_OPTIONS,
  RECONCILE_DIFF_STATUS_OPTIONS,
  RECONCILE_DIFF_STATUS_TAG,
  RECONCILE_DIFF_TYPE_OPTIONS,
  centsToYuanText,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

const userStore = useUserStore()
const canManage = computed(() => userStore.hasPermission('reconcile.manage'))



const filters = reactive({
  provider: '' as PaymentProvider | '',
  bizDate: '' as string | null,
  diffType: '' as ReconcileDiffType | '',
  status: '' as ReconcileDiffStatus | '',
  orderNo: '',
  sort: 'diff_id:desc',
  page: 1,
  pageSize: 20,
})

const sortOptions = [
  { value: 'diff_id:desc', label: '差异 ID 倒序' },
  { value: 'diff_id:asc', label: '差异 ID 正序' },
  { value: 'biz_date:desc', label: '业务日期倒序' },
  { value: 'biz_date:asc', label: '业务日期正序' },
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'updated_at:desc', label: '最近更新' },
]

function amountText(cents: number | null | undefined): string {
  if (cents === null || cents === undefined) return '—'
  return `¥${centsToYuanText(cents)}`
}

function txText(local: string | null | undefined, provider: string | null | undefined): string {
  if (!local && !provider) return '—'
  return `本地 ${local || '—'} / 渠道 ${provider || '—'}`
}

const {
  loading,
  error,
  list: diffs,
  total,
  tableEmptyText,
  load: loadDiffs,
  retry: retryList,
} = useListState(
  (query: ReconcileDiffListQuery) => listReconcileDiffs(query),
  { emptyText: '暂无对账差异', errorFallback: '加载对账差异失败' },
)

function buildQuery(page = filters.page): ReconcileDiffListQuery {
  return {
    page,
    page_size: filters.pageSize,
    sort: filters.sort,
    provider: filters.provider || undefined,
    biz_date: filters.bizDate || undefined,
    diff_type: filters.diffType || undefined,
    status: filters.status || undefined,
    order_no: filters.orderNo.trim() || undefined,
  }
}

function fetchList(): Promise<void> {
  return loadDiffs(buildQuery())
}

function applyFilters(): void {
  const query = buildQuery(1)
  filters.page = 1
  void loadDiffs(query)
}

function resetFilters(): void {
  filters.provider = ''
  filters.bizDate = ''
  filters.diffType = ''
  filters.status = ''
  filters.orderNo = ''
  filters.sort = 'diff_id:desc'
  filters.page = 1
  void fetchList()
}

function handlePageChange(page: number): void {
  filters.page = page
  void fetchList()
}

function handleSizeChange(size: number): void {
  filters.pageSize = size
  filters.page = 1
  void fetchList()
}

// ===== 详情抽屉 =====
const drawerVisible = ref(false)
const detailLoading = ref(false)
const detailError = ref('')
const detail = ref<ReconcileDiff | null>(null)

async function fetchDetail(diffId: number): Promise<void> {
  detailLoading.value = true
  detailError.value = ''
  try {
    detail.value = await getReconcileDiff(diffId)
  } catch (error) {
    detailError.value = apiErrorText(error, '对账差异详情加载失败')
  } finally {
    detailLoading.value = false
  }
}

function openDetail(row: ReconcileDiff): void {
  detail.value = row
  drawerVisible.value = true
  void fetchDetail(row.diff_id)
}

// ===== 处理（标记 resolved / ignored） =====
const resolveVisible = ref(false)
const resolveSubmitting = ref(false)
const resolveTarget = ref<ReconcileDiff | null>(null)
const resolveError = ref('')
const resolveFieldErrors = ref<FieldErrors>({})
const resolveForm = reactive({
  action: 'resolved' as 'resolved' | 'ignored',
  note: '',
  confirm: false,
})

function openResolve(row: ReconcileDiff): void {
  resolveTarget.value = row
  resolveForm.action = 'resolved'
  resolveForm.note = ''
  resolveForm.confirm = false
  resolveError.value = ''
  resolveFieldErrors.value = {}
  resolveVisible.value = true
}

async function handleResolveSubmit(): Promise<void> {
  if (!resolveTarget.value || resolveSubmitting.value) return
  resolveError.value = ''
  resolveFieldErrors.value = {}
  const localErrors: FieldErrors = {}
  const note = resolveForm.note.trim()
  if (!note) localErrors.note = ['请填写处理说明']
  else if (note.length > 255) localErrors.note = ['处理说明不超过 255 字']
  if (!resolveForm.confirm) localErrors.confirm = ['请勾选二次确认项']
  if (Object.keys(localErrors).length) {
    resolveFieldErrors.value = localErrors
    return
  }
  resolveSubmitting.value = true
  try {
    const updated = await resolveReconcileDiff(resolveTarget.value.diff_id, {
      action: resolveForm.action,
      note,
      confirm: true,
    })
    ElMessage.success('对账差异已标记（写审计 reconcile.resolve）')
    resolveVisible.value = false
    if (detail.value?.diff_id === updated.diff_id) detail.value = updated
    await fetchList()
  } catch (error) {
    resolveError.value = apiErrorText(error, '标记失败')
    resolveFieldErrors.value = extractFieldErrors(error)
  } finally {
    resolveSubmitting.value = false
  }
}

onMounted(() => {
  void fetchList()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>对账差异</h1>
        <p class="sub">
          每日微信支付账单与本地订单/支付记录比对差异（pay_reconcile_diff）；处理仅标记，不自动改账；共 {{ total }} 条
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-select v-model="filters.provider" class="filter-select" placeholder="渠道" clearable @change="applyFilters">
          <el-option
            v-for="item in PAYMENT_PROVIDER_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-date-picker
          v-model="filters.bizDate"
          class="date-input"
          type="date"
          placeholder="业务日期"
          value-format="YYYY-MM-DD"
          clearable
          @change="applyFilters"
        />
        <el-select v-model="filters.diffType" class="type-select" placeholder="差异类型" clearable @change="applyFilters">
          <el-option
            v-for="item in RECONCILE_DIFF_TYPE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.status" class="filter-select" placeholder="处理状态" clearable @change="applyFilters">
          <el-option
            v-for="item in RECONCILE_DIFF_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-input
          v-model="filters.orderNo"
          class="order-input"
          placeholder="订单号（精确）"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select v-model="filters.sort" class="sort-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" :icon="Search" @click="applyFilters">查询</el-button>
        <el-button @click="resetFilters">重置</el-button>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table v-loading="loading" :data="diffs" row-key="diff_id" :empty-text="tableEmptyText">
        <el-table-column label="ID" width="70">
          <template #default="{ row }"><span class="mono">{{ row.diff_id }}</span></template>
        </el-table-column>
        <el-table-column label="业务日期" width="110">
          <template #default="{ row }"><span class="mono">{{ row.biz_date }}</span></template>
        </el-table-column>
        <el-table-column label="渠道" width="90">
          <template #default="{ row }">{{ optionLabel(PAYMENT_PROVIDER_OPTIONS, row.provider) }}</template>
        </el-table-column>
        <el-table-column label="差异类型" width="130">
          <template #default="{ row }">
            <el-tag type="warning" size="small" effect="light">
              {{ optionLabel(RECONCILE_DIFF_TYPE_OPTIONS, row.diff_type) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="订单" min-width="170">
          <template #default="{ row }">
            <span v-if="row.order_no" class="mono">{{ row.order_no }}</span>
            <span v-else class="muted">—</span>
            <div v-if="row.order_id" class="sub-line mono">#{{ row.order_id }}</div>
          </template>
        </el-table-column>
        <el-table-column label="金额（本地 / 渠道）" width="170">
          <template #default="{ row }">
            <div class="mono">{{ amountText(row.local_amount_cents) }} / {{ amountText(row.provider_amount_cents) }}</div>
          </template>
        </el-table-column>
        <el-table-column label="状态（本地 / 渠道）" min-width="150">
          <template #default="{ row }">
            <div class="mono">
              {{ row.local_status || '—' }} / {{ row.provider_status || '—' }}
            </div>
          </template>
        </el-table-column>
        <el-table-column label="处理状态" width="100">
          <template #default="{ row }">
            <el-tag :type="RECONCILE_DIFF_STATUS_TAG[row.status as ReconcileDiffStatus]" size="small" effect="light">
              {{ optionLabel(RECONCILE_DIFF_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="处理信息" min-width="150">
          <template #default="{ row }">
            <span v-if="row.resolution_note">{{ row.resolution_note }}</span>
            <span v-else class="muted">—</span>
            <div v-if="row.resolved_at" class="sub-line mono">
              {{ formatDateTime(row.resolved_at) }} · 管理员 #{{ row.resolved_by ?? '—' }}
            </div>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="130" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="openDetail(row)">详情</el-button>
              <el-button
                v-if="canManage && row.status === 'pending'"
                link
                type="warning"
                size="small"
                @click="openResolve(row)"
              >
                处理
              </el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager">
        <span>共 {{ total }} 条</span>
        <el-pagination
          :current-page="filters.page"
          :page-size="filters.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="total"
          layout="sizes, prev, pager, next"
          background
          @current-change="handlePageChange"
          @size-change="handleSizeChange"
        />
      </div>
    </div>

    <el-drawer v-model="drawerVisible" title="对账差异详情" size="620px" destroy-on-close>
      <div v-loading="detailLoading" class="drawer-body">
        <el-alert v-if="detailError" :title="detailError" type="error" show-icon :closable="false" />
        <template v-if="detail">
          <el-descriptions :column="2" border size="small">
            <el-descriptions-item label="差异 ID">
              <span class="mono">#{{ detail.diff_id }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="业务日期">
              <span class="mono">{{ detail.biz_date }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="渠道">
              {{ optionLabel(PAYMENT_PROVIDER_OPTIONS, detail.provider) }}
            </el-descriptions-item>
            <el-descriptions-item label="差异类型">
              {{ optionLabel(RECONCILE_DIFF_TYPE_OPTIONS, detail.diff_type) }}
            </el-descriptions-item>
            <el-descriptions-item label="处理状态">
              <el-tag :type="RECONCILE_DIFF_STATUS_TAG[detail.status]" size="small" effect="light">
                {{ optionLabel(RECONCILE_DIFF_STATUS_OPTIONS, detail.status) }}
              </el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="订单">
              <span class="mono">{{ detail.order_no || '—' }}</span>
              <span v-if="detail.order_id" class="muted mono"> #{{ detail.order_id }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="金额（本地 / 渠道）" :span="2">
              <span class="mono">
                {{ amountText(detail.local_amount_cents) }} / {{ amountText(detail.provider_amount_cents) }}
              </span>
            </el-descriptions-item>
            <el-descriptions-item label="状态（本地 / 渠道）" :span="2">
              <span class="mono">{{ detail.local_status || '—' }} / {{ detail.provider_status || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="交易号（本地 / 渠道）" :span="2">
              <span class="mono">{{ txText(detail.local_transaction_id, detail.provider_transaction_id) }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="差异说明" :span="2">
              <span>{{ detail.note || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="处理备注" :span="2">
              <span>{{ detail.resolution_note || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="处理人">
              <span class="mono">{{ detail.resolved_by ? `#${detail.resolved_by}` : '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="处理时间">
              <span class="mono">{{ formatDateTime(detail.resolved_at) }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="创建时间">
              <span class="mono">{{ formatDateTime(detail.created_at) }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="更新时间">
              <span class="mono">{{ formatDateTime(detail.updated_at) }}</span>
            </el-descriptions-item>
          </el-descriptions>
          <div v-if="canManage && detail.status === 'pending'" class="drawer-actions">
            <el-button type="warning" size="small" @click="openResolve(detail)">标记处理结果</el-button>
          </div>
        </template>
      </div>
    </el-drawer>

    <el-dialog v-model="resolveVisible" title="标记对账差异处理结果" width="500px" destroy-on-close>
      <div v-if="resolveTarget" class="dialog-body">
        <el-alert v-if="resolveError" :title="resolveError" type="error" show-icon :closable="false" />
        <div class="target-box">
          <p class="dialog-line">
            <span class="dialog-label">差异</span>
            <span class="mono">#{{ resolveTarget.diff_id }}</span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">日期 / 类型</span>
            <span>
              {{ resolveTarget.biz_date }} · {{ optionLabel(RECONCILE_DIFF_TYPE_OPTIONS, resolveTarget.diff_type) }}
            </span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">订单</span>
            <span class="mono">{{ resolveTarget.order_no || '—' }}</span>
          </p>
        </div>
        <p class="form-hint">
          仅 pending 差异可标记，标记后不可改回 pending；本操作不自动修改订单或权益，人工核对处理另走订单/权益接口。
        </p>
        <el-form label-position="top" @submit.prevent>
          <el-form-item label="处理结果" required :error="fieldErrorText(resolveFieldErrors, 'action')">
            <el-radio-group v-model="resolveForm.action">
              <el-radio value="resolved">已处理（resolved）</el-radio>
              <el-radio value="ignored">已忽略（ignored）</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item label="处理说明" required :error="fieldErrorText(resolveFieldErrors, 'note')">
            <el-input
              v-model="resolveForm.note"
              type="textarea"
              :rows="3"
              maxlength="255"
              show-word-limit
              placeholder="必填，1–255 字（写审计）"
            />
          </el-form-item>
          <el-form-item :error="fieldErrorText(resolveFieldErrors, 'confirm')">
            <el-checkbox v-model="resolveForm.confirm">我已知晓并确认标记该差异（写审计）</el-checkbox>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="resolveVisible = false">取消</el-button>
        <el-button type="primary" :loading="resolveSubmitting" @click="handleResolveSubmit">确认标记</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.filter-select {
  width: 120px;
}

.date-input {
  width: 140px;
}

.type-select {
  width: 160px;
}

.order-input {
  width: 180px;
}

.sort-select {
  width: 150px;
}

.sub-line {
  margin-top: 2px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.drawer-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  min-height: 160px;
}

.drawer-actions {
  display: flex;
  gap: var(--space-3);
}

.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.target-box {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-md);
}

.dialog-line {
  display: flex;
  gap: var(--space-3);
  margin: 0;
  font-size: var(--font-size-sm);
}

.dialog-label {
  flex: 0 0 72px;
  color: var(--muted);
}
</style>
