<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Refresh, Search } from '@element-plus/icons-vue'
import {
  applyOrderRefund,
  closeOrder,
  completeRefund,
  getOrderDetail,
  listOrders,
} from '@/api/orders'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useIsMobile } from '@/composables/useIsMobile'
import { useListState } from '@/composables/useListState'
import type {
  Order,
  OrderBizType,
  OrderDetail,
  OrderStatus,
  RefundRecord,
} from '@/types'
import {
  ORDER_BIZ_TYPE_OPTIONS,
  ORDER_STATUS_OPTIONS,
  ORDER_STATUS_TAG,
  PAYMENT_PROVIDER_OPTIONS,
  PAYMENT_RECORD_STATUS_OPTIONS,
  REFUND_RECORD_STATUS_OPTIONS,
  REFUND_RECORD_STATUS_TAG,
  centsToYuanText,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

const userStore = useUserStore()
/** 断点与 MainLayout / useIsMobile 一致（900px）：仅用于收窄分页数字个数与尺寸 */
const isMobile = useIsMobile()
const canManageOrder = computed(() => userStore.hasPermission('order.manage'))
const canRefund = computed(() => userStore.hasPermission('refund.approve'))



const filters = reactive({
  orderNo: '',
  userId: '',
  bizType: '' as OrderBizType | '',
  status: '' as OrderStatus | '',
  dateRange: null as string[] | null,
  sort: 'order_id:desc',
  page: 1,
  pageSize: 20,
})

const sortOptions = [
  { value: 'order_id:desc', label: '订单 ID 倒序' },
  { value: 'order_id:asc', label: '订单 ID 正序' },
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'created_at:asc', label: '最早创建' },
  { value: 'updated_at:desc', label: '最近更新' },
  { value: 'amount:desc', label: '金额从高到低' },
  { value: 'amount:asc', label: '金额从低到高' },
]

function amountText(cents: number | null | undefined): string {
  if (cents === null || cents === undefined) return '—'
  return `¥${centsToYuanText(cents)}`
}

function parsePositiveId(raw: string): number | null {
  const text = raw.trim()
  if (!/^\d+$/.test(text)) return null
  const value = Number(text)
  return Number.isSafeInteger(value) && value > 0 ? value : null
}

const {
  loading,
  error,
  list: orders,
  total,
  tableEmptyText,
  load: loadOrders,
  retry: retryList,
} = useListState(
  async () => {
    const userId = filters.userId.trim() ? parsePositiveId(filters.userId) : null
    const createdFrom = filters.dateRange?.[0] || undefined
    const createdTo = filters.dateRange?.[1] || undefined
    return listOrders({
      page: filters.page,
      page_size: filters.pageSize,
      sort: filters.sort,
      order_no: filters.orderNo.trim() || undefined,
      user_id: userId ?? undefined,
      biz_type: filters.bizType || undefined,
      status: filters.status || undefined,
      created_from: createdFrom,
      created_to: createdTo,
    })
  },
  { emptyText: '暂无订单', errorFallback: '加载订单列表失败' },
)

function fetchList(): Promise<void> {
  if (filters.userId.trim() && parsePositiveId(filters.userId) === null) {
    ElMessage.warning('用户 ID 必须为正整数')
    return Promise.resolve()
  }
  return loadOrders()
}

function applyFilters(): void {
  if (filters.userId.trim() && parsePositiveId(filters.userId) === null) {
    ElMessage.warning('用户 ID 必须为正整数')
    return
  }
  filters.page = 1
  void fetchList()
}

function resetFilters(): void {
  filters.orderNo = ''
  filters.userId = ''
  filters.bizType = ''
  filters.status = ''
  filters.dateRange = null
  filters.sort = 'order_id:desc'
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
const detail = ref<OrderDetail | null>(null)
let currentOrderId: number | null = null

async function fetchDetail(orderId: number): Promise<void> {
  detailLoading.value = true
  detailError.value = ''
  try {
    detail.value = await getOrderDetail(orderId)
  } catch (error) {
    detailError.value = apiErrorText(error, '订单详情加载失败')
  } finally {
    detailLoading.value = false
  }
}

function openDetail(row: Order): void {
  currentOrderId = row.order_id
  detail.value = null
  drawerVisible.value = true
  void fetchDetail(row.order_id)
}

async function refreshAfterAction(): Promise<void> {
  if (currentOrderId !== null) await fetchDetail(currentOrderId)
  await fetchList()
}

// ===== 关闭订单 =====
const closeVisible = ref(false)
const closeSubmitting = ref(false)
const closeTarget = ref<Order | null>(null)
const closeError = ref('')
const closeFieldErrors = ref<FieldErrors>({})
const closeForm = reactive({ reason: '', confirm: false })

function openClose(target: Order): void {
  closeTarget.value = target
  closeForm.reason = ''
  closeForm.confirm = false
  closeError.value = ''
  closeFieldErrors.value = {}
  closeVisible.value = true
}

async function handleCloseSubmit(): Promise<void> {
  if (!closeTarget.value || closeSubmitting.value) return
  closeError.value = ''
  closeFieldErrors.value = {}
  if (!closeForm.confirm) {
    closeFieldErrors.value = { confirm: ['请勾选二次确认项'] }
    return
  }
  closeSubmitting.value = true
  try {
    await closeOrder(closeTarget.value.order_id, {
      reason: closeForm.reason.trim() || undefined,
      confirm: true,
    })
    ElMessage.success('订单已关闭（写审计）')
    closeVisible.value = false
    await refreshAfterAction()
  } catch (error) {
    closeError.value = apiErrorText(error, '关闭订单失败')
    closeFieldErrors.value = extractFieldErrors(error)
  } finally {
    closeSubmitting.value = false
  }
}

// ===== 登记人工退款 =====
const refundVisible = ref(false)
const refundSubmitting = ref(false)
const refundTarget = ref<Order | null>(null)
const refundError = ref('')
const refundFieldErrors = ref<FieldErrors>({})
const refundForm = reactive({ reason: '', remark: '', confirm: false })

function openRefund(target: Order): void {
  refundTarget.value = target
  refundForm.reason = ''
  refundForm.remark = ''
  refundForm.confirm = false
  refundError.value = ''
  refundFieldErrors.value = {}
  refundVisible.value = true
}

async function handleRefundSubmit(): Promise<void> {
  if (!refundTarget.value || refundSubmitting.value) return
  refundError.value = ''
  refundFieldErrors.value = {}
  const localErrors: FieldErrors = {}
  if (!refundForm.reason.trim()) localErrors.reason = ['请填写退款原因']
  if (!refundForm.confirm) localErrors.confirm = ['请勾选二次确认项']
  if (Object.keys(localErrors).length) {
    refundFieldErrors.value = localErrors
    return
  }
  refundSubmitting.value = true
  try {
    await applyOrderRefund(refundTarget.value.order_id, {
      reason: refundForm.reason.trim(),
      remark: refundForm.remark.trim() || undefined,
      confirm: true,
    })
    ElMessage.success('已登记人工退款申请，订单进入退款中（refunding）')
    refundVisible.value = false
    await refreshAfterAction()
  } catch (error) {
    refundError.value = apiErrorText(error, '登记退款失败')
    refundFieldErrors.value = extractFieldErrors(error)
  } finally {
    refundSubmitting.value = false
  }
}

// ===== 确认人工退款结果 =====
const completeVisible = ref(false)
const completeSubmitting = ref(false)
const completeTarget = ref<RefundRecord | null>(null)
const completeError = ref('')
const completeFieldErrors = ref<FieldErrors>({})
const completeForm = reactive({
  result: 'success' as 'success' | 'failed',
  providerRefundNo: '',
  remark: '',
  confirm: false,
})

function openComplete(row: RefundRecord): void {
  completeTarget.value = row
  completeForm.result = 'success'
  completeForm.providerRefundNo = ''
  completeForm.remark = ''
  completeForm.confirm = false
  completeError.value = ''
  completeFieldErrors.value = {}
  completeVisible.value = true
}

async function handleCompleteSubmit(): Promise<void> {
  if (!completeTarget.value || completeSubmitting.value) return
  completeError.value = ''
  completeFieldErrors.value = {}
  if (!completeForm.confirm) {
    completeFieldErrors.value = { confirm: ['请勾选二次确认项'] }
    return
  }
  completeSubmitting.value = true
  try {
    await completeRefund(completeTarget.value.refund_id, {
      result: completeForm.result,
      provider_refund_no: completeForm.providerRefundNo.trim() || undefined,
      remark: completeForm.remark.trim() || undefined,
      confirm: true,
    })
    ElMessage.success(
      completeForm.result === 'success'
        ? '已登记退款成功，订单置 refunded 并撤销本订单权益'
        : '已登记退款失败，订单恢复原状态',
    )
    completeVisible.value = false
    await refreshAfterAction()
  } catch (error) {
    completeError.value = apiErrorText(error, '确认退款结果失败')
    completeFieldErrors.value = extractFieldErrors(error)
  } finally {
    completeSubmitting.value = false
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
        <h1>订单管理</h1>
        <p class="sub">订单筛选、详情、关闭与人工退款登记/确认（1B 不调用自动退款 API）；共 {{ total }} 条</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.orderNo"
          class="order-input"
          placeholder="订单号（精确）"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-input
          v-model="filters.userId"
          class="id-input"
          placeholder="用户 ID"
          inputmode="numeric"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select v-model="filters.bizType" class="filter-select" placeholder="业务类型" clearable @change="applyFilters">
          <el-option
            v-for="item in ORDER_BIZ_TYPE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.status" class="filter-select" placeholder="订单状态" clearable @change="applyFilters">
          <el-option
            v-for="item in ORDER_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-date-picker
          v-model="filters.dateRange"
          class="date-range"
          type="datetimerange"
          start-placeholder="创建时间起"
          end-placeholder="创建时间止"
          value-format="YYYY-MM-DDTHH:mm:ssZ"
          clearable
        />
        <el-select v-model="filters.sort" class="sort-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <el-button type="primary" :icon="Search" @click="applyFilters">查询</el-button>
        <el-button @click="resetFilters">重置</el-button>

        <!-- 分页并入工具栏右侧：与条件组同一操作栏，宽度不足时整块换行并保持右对齐 -->
        <div class="toolbar-pager">
          <span class="pager-total">共 {{ total }} 条</span>
          <el-pagination
            :current-page="filters.page"
            :page-size="filters.pageSize"
            :page-sizes="[10, 20, 50, 100]"
            :total="total"
            :pager-count="isMobile ? 5 : 7"
            :small="isMobile"
            layout="sizes, prev, pager, next"
            background
            @current-change="handlePageChange"
            @size-change="handleSizeChange"
          />
        </div>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table v-loading="loading" :data="orders" row-key="order_id" :empty-text="tableEmptyText">
        <el-table-column label="订单号" min-width="190">
          <template #default="{ row }">
            <span class="mono">{{ row.order_no }}</span>
          </template>
        </el-table-column>
        <el-table-column label="用户" width="130">
          <template #default="{ row }">
            <span class="mono">#{{ row.user_id }}</span>
            <span v-if="row.user_nickname" class="muted"> {{ row.user_nickname }}</span>
          </template>
        </el-table-column>
        <el-table-column label="业务" min-width="180">
          <template #default="{ row }">
            <span>{{ optionLabel(ORDER_BIZ_TYPE_OPTIONS, row.biz_type) }}</span>
            <span class="muted mono"> #{{ row.biz_id }}</span>
            <div v-if="row.biz_title" class="sub-line">{{ row.biz_title }}</div>
          </template>
        </el-table-column>
        <el-table-column label="金额" width="110">
          <template #default="{ row }">
            <span class="mono">{{ amountText(row.amount_cents) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="ORDER_STATUS_TAG[row.status as OrderStatus]" size="small" effect="light">
              {{ optionLabel(ORDER_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="支付时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.paid_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="200" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="openDetail(row)">详情</el-button>
              <el-button
                v-if="canManageOrder && row.status === 'created'"
                link
                type="danger"
                size="small"
                @click="openClose(row)"
              >
                关闭
              </el-button>
              <el-button
                v-if="canRefund && (row.status === 'paid' || row.status === 'fulfilled')"
                link
                type="warning"
                size="small"
                @click="openRefund(row)"
              >
                退款登记
              </el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <el-drawer v-model="drawerVisible" title="订单详情" size="760px" destroy-on-close>
      <div v-loading="detailLoading" class="drawer-body">
        <el-alert v-if="detailError" :title="detailError" type="error" show-icon :closable="false" />
        <template v-if="detail">
          <div class="drawer-actions">
            <el-button
              v-if="canManageOrder && detail.status === 'created'"
              type="danger"
              plain
              size="small"
              @click="openClose(detail)"
            >
              关闭订单
            </el-button>
            <el-button
              v-if="canRefund && (detail.status === 'paid' || detail.status === 'fulfilled')"
              type="warning"
              plain
              size="small"
              @click="openRefund(detail)"
            >
              登记人工退款
            </el-button>
          </div>

          <el-descriptions :column="2" border size="small">
            <el-descriptions-item label="订单号">
              <span class="mono">{{ detail.order_no }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="订单 ID">
              <span class="mono">#{{ detail.order_id }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="用户">
              <span class="mono">#{{ detail.user_id }}</span>
              <span v-if="detail.user_nickname"> {{ detail.user_nickname }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="金额">
              <span class="mono">{{ amountText(detail.amount_cents) }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="业务类型">
              {{ optionLabel(ORDER_BIZ_TYPE_OPTIONS, detail.biz_type) }}
            </el-descriptions-item>
            <el-descriptions-item label="业务对象">
              <span class="mono">#{{ detail.biz_id }}</span>
              <span v-if="detail.biz_title"> {{ detail.biz_title }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="状态">
              <el-tag :type="ORDER_STATUS_TAG[detail.status]" size="small" effect="light">
                {{ optionLabel(ORDER_STATUS_OPTIONS, detail.status) }}
              </el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="支付时间">
              <span class="mono">{{ formatDateTime(detail.paid_at) }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="创建时间">
              <span class="mono">{{ formatDateTime(detail.created_at) }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="更新时间">
              <span class="mono">{{ formatDateTime(detail.updated_at) }}</span>
            </el-descriptions-item>
          </el-descriptions>

          <div class="section-title">支付记录（{{ detail.payments?.length ?? 0 }}）</div>
          <el-table :data="detail.payments ?? []" size="small" empty-text="暂无支付记录">
            <el-table-column label="ID" width="70">
              <template #default="{ row }"><span class="mono">{{ row.payment_id }}</span></template>
            </el-table-column>
            <el-table-column label="渠道" width="100">
              <template #default="{ row }">{{ optionLabel(PAYMENT_PROVIDER_OPTIONS, row.provider) }}</template>
            </el-table-column>
            <el-table-column label="交易号" min-width="180">
              <template #default="{ row }">
                <span v-if="row.transaction_id" class="mono">{{ row.transaction_id }}</span>
                <span v-else class="muted">—</span>
              </template>
            </el-table-column>
            <el-table-column label="金额" width="100">
              <template #default="{ row }"><span class="mono">{{ amountText(row.amount_cents) }}</span></template>
            </el-table-column>
            <el-table-column label="状态" width="90">
              <template #default="{ row }">
                {{ optionLabel(PAYMENT_RECORD_STATUS_OPTIONS, row.status) }}
              </template>
            </el-table-column>
            <el-table-column label="支付时间" width="140">
              <template #default="{ row }"><span class="mono muted">{{ formatDateTime(row.paid_at) }}</span></template>
            </el-table-column>
          </el-table>

          <div class="section-title">退款记录（{{ detail.refunds?.length ?? 0 }}）</div>
          <el-table :data="detail.refunds ?? []" size="small" empty-text="暂无退款记录">
            <el-table-column label="ID" width="70">
              <template #default="{ row }"><span class="mono">{{ row.refund_id }}</span></template>
            </el-table-column>
            <el-table-column label="金额" width="100">
              <template #default="{ row }"><span class="mono">{{ amountText(row.amount_cents) }}</span></template>
            </el-table-column>
            <el-table-column label="状态" width="110">
              <template #default="{ row }">
                <el-tag :type="REFUND_RECORD_STATUS_TAG[row.status as RefundRecord['status']]" size="small" effect="light">
                  {{ optionLabel(REFUND_RECORD_STATUS_OPTIONS, row.status) }}
                </el-tag>
              </template>
            </el-table-column>
            <el-table-column label="原因 / 备注" min-width="180">
              <template #default="{ row }">
                <div>{{ row.reason || '—' }}</div>
                <div v-if="row.remark" class="sub-line">{{ row.remark }}</div>
                <div v-if="row.provider_refund_no" class="sub-line mono">凭证 {{ row.provider_refund_no }}</div>
              </template>
            </el-table-column>
            <el-table-column label="创建时间" width="140">
              <template #default="{ row }"><span class="mono muted">{{ formatDateTime(row.created_at) }}</span></template>
            </el-table-column>
            <el-table-column label="操作" width="90" fixed="right">
              <template #default="{ row }">
                <el-button
                  v-if="canRefund && row.status === 'pending'"
                  link
                  type="primary"
                  size="small"
                  @click="openComplete(row)"
                >
                  确认结果
                </el-button>
                <span v-else class="muted">—</span>
              </template>
            </el-table-column>
          </el-table>

          <div class="section-title">已发权益（{{ detail.entitlements?.length ?? 0 }}）</div>
          <el-table :data="detail.entitlements ?? []" size="small" empty-text="暂无本订单权益">
            <el-table-column label="ID" width="70">
              <template #default="{ row }"><span class="mono">{{ row.entitlement_id }}</span></template>
            </el-table-column>
            <el-table-column label="用户" width="90">
              <template #default="{ row }"><span class="mono">#{{ row.user_id }}</span></template>
            </el-table-column>
            <el-table-column label="资源" width="90">
              <template #default="{ row }"><span class="mono">#{{ row.resource_id }}</span></template>
            </el-table-column>
            <el-table-column label="来源" width="130">
              <template #default="{ row }">
                {{ row.source_type }}
                <span class="muted mono"> #{{ row.source_id }}</span>
              </template>
            </el-table-column>
            <el-table-column label="状态" width="90">
              <template #default="{ row }">{{ row.status }}</template>
            </el-table-column>
            <el-table-column label="到期" min-width="130">
              <template #default="{ row }">
                <span class="mono muted">{{ row.expire_at ? formatDateTime(row.expire_at) : '不过期' }}</span>
              </template>
            </el-table-column>
          </el-table>
        </template>
      </div>
    </el-drawer>

    <el-dialog v-model="closeVisible" title="关闭订单" width="460px" destroy-on-close>
      <div v-if="closeTarget" class="dialog-body">
        <el-alert v-if="closeError" :title="closeError" type="error" show-icon :closable="false" />
        <div class="target-box">
          <p class="dialog-line">
            <span class="dialog-label">订单</span>
            <span class="mono">{{ closeTarget.order_no }}</span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">金额</span>
            <span class="mono">{{ amountText(closeTarget.amount_cents) }}</span>
          </p>
        </div>
        <p class="form-hint">仅 created（待支付）订单可关闭；关闭不删除记录，写审计 order.close。</p>
        <el-form label-position="top" @submit.prevent>
          <el-form-item label="关闭原因" :error="fieldErrorText(closeFieldErrors, 'reason')">
            <el-input v-model="closeForm.reason" maxlength="255" placeholder="仅写审计（可选）" />
          </el-form-item>
          <el-form-item :error="fieldErrorText(closeFieldErrors, 'confirm')">
            <el-checkbox v-model="closeForm.confirm">我已知晓并确认关闭该订单</el-checkbox>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="closeVisible = false">取消</el-button>
        <el-button type="danger" :loading="closeSubmitting" @click="handleCloseSubmit">确认关闭</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="refundVisible" title="登记人工退款" width="500px" destroy-on-close>
      <div v-if="refundTarget" class="dialog-body">
        <el-alert v-if="refundError" :title="refundError" type="error" show-icon :closable="false" />
        <div class="target-box">
          <p class="dialog-line">
            <span class="dialog-label">订单</span>
            <span class="mono">{{ refundTarget.order_no }}</span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">金额</span>
            <span class="mono">{{ amountText(refundTarget.amount_cents) }}（1B 仅支持全额退款）</span>
          </p>
        </div>
        <p class="form-hint">
          本接口仅登记人工退款申请并将订单置为 refunding，不调用微信退款 API、暂不撤销权益；人工退款完成后在详情抽屉「退款记录」确认结果。
        </p>
        <el-form label-position="top" @submit.prevent>
          <el-form-item label="退款原因" required :error="fieldErrorText(refundFieldErrors, 'reason')">
            <el-input
              v-model="refundForm.reason"
              type="textarea"
              :rows="2"
              maxlength="255"
              show-word-limit
              placeholder="必填，1–255 字"
            />
          </el-form-item>
          <el-form-item label="备注" :error="fieldErrorText(refundFieldErrors, 'remark')">
            <el-input v-model="refundForm.remark" maxlength="255" placeholder="可选" />
          </el-form-item>
          <el-form-item :error="fieldErrorText(refundFieldErrors, 'confirm')">
            <el-checkbox v-model="refundForm.confirm">我已知晓并确认登记人工退款（写审计）</el-checkbox>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="refundVisible = false">取消</el-button>
        <el-button type="warning" :loading="refundSubmitting" @click="handleRefundSubmit">确认登记</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="completeVisible" title="确认人工退款结果" width="500px" destroy-on-close>
      <div v-if="completeTarget" class="dialog-body">
        <el-alert v-if="completeError" :title="completeError" type="error" show-icon :closable="false" />
        <div class="target-box">
          <p class="dialog-line">
            <span class="dialog-label">退款</span>
            <span class="mono">#{{ completeTarget.refund_id }}</span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">订单</span>
            <span class="mono">{{ completeTarget.order_no }}</span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">金额</span>
            <span class="mono">{{ amountText(completeTarget.amount_cents) }}</span>
          </p>
        </div>
        <el-form label-position="top" @submit.prevent>
          <el-form-item label="人工退款结果" required :error="fieldErrorText(completeFieldErrors, 'result')">
            <el-radio-group v-model="completeForm.result">
              <el-radio value="success">退款成功</el-radio>
              <el-radio value="failed">退款失败</el-radio>
            </el-radio-group>
            <p class="form-hint">
              成功：订单置 refunded，撤销本订单发放的 active 权益（保留记录）；失败：订单恢复 refunding 前状态，不撤销权益。
            </p>
          </el-form-item>
          <el-form-item label="退款凭证号" :error="fieldErrorText(completeFieldErrors, 'provider_refund_no')">
            <el-input v-model="completeForm.providerRefundNo" maxlength="128" placeholder="线下/渠道退款凭证号（可选）" />
          </el-form-item>
          <el-form-item label="备注" :error="fieldErrorText(completeFieldErrors, 'remark')">
            <el-input v-model="completeForm.remark" maxlength="255" placeholder="可选" />
          </el-form-item>
          <el-form-item :error="fieldErrorText(completeFieldErrors, 'confirm')">
            <el-checkbox v-model="completeForm.confirm">我已知晓并确认登记该退款结果（写审计）</el-checkbox>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="completeVisible = false">取消</el-button>
        <el-button type="primary" :loading="completeSubmitting" @click="handleCompleteSubmit">确认结果</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
/* 工具栏：条件组宽度按内容收敛，查询/重置紧随其后，分页固定右对齐 */
.order-input {
  width: 180px;
}

.id-input {
  width: 88px;
}

.filter-select {
  width: 104px;
}

.sort-select {
  width: 140px;
}

.date-range {
  width: 320px;
}

.toolbar-pager {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin-left: auto;
  color: var(--muted);
  font-size: var(--font-size-xs);
  white-space: nowrap;
}

.pager-total {
  flex: 0 0 auto;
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
  min-height: 200px;
}

.drawer-actions {
  display: flex;
  gap: var(--space-3);
}

.section-title {
  margin-top: var(--space-2);
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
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
  flex: 0 0 44px;
  color: var(--muted);
}

/* 移动端（< 900px）：条件两列自适应换行，分页独占一行右对齐，不横向溢出 */
@media (max-width: 900px) {
  .order-input,
  .date-range {
    width: 100%;
  }

  .id-input,
  .filter-select,
  .sort-select {
    flex: 1 1 calc(50% - var(--space-1));
    width: auto;
    min-width: 0;
  }

  .toolbar-pager {
    flex: 1 1 100%;
    justify-content: flex-end;
    margin-left: 0;
  }
}
</style>
