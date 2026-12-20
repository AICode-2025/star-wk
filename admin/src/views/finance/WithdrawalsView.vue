<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Refresh, Search } from '@element-plus/icons-vue'
import {
  approveWithdraw,
  getWithdrawDetail,
  listWithdrawals,
  payWithdraw,
  rejectWithdraw,
} from '@/api/withdrawals'
import UiEmpty from '@/components/UiEmpty.vue'
import { useUserStore } from '@/stores'
import type {
  WithdrawAccountType,
  WithdrawApply,
  WithdrawApplyDetail,
  WithdrawStatus,
  WithdrawTransferStatus,
} from '@/types'
import { centsToYuanText } from '@/constants/enums'
import { apiErrorText } from '@/utils/errors'
import { formatDateTime } from '@/utils/format'

const userStore = useUserStore()
const canManage = computed(() => userStore.hasPermission('withdraw.approve'))

const WITHDRAW_STATUS_OPTIONS: { value: WithdrawStatus; label: string; tag: 'info' | 'warning' | 'success' | 'danger' | 'primary' }[] = [
  { value: 'pending_review', label: '待审核', tag: 'warning' },
  { value: 'approved', label: '审核通过待打款', tag: 'primary' },
  { value: 'rejected', label: '已驳回', tag: 'danger' },
  { value: 'paying', label: '打款中', tag: 'info' },
  { value: 'succeeded', label: '打款成功', tag: 'success' },
  { value: 'failed', label: '打款失败', tag: 'danger' },
]

const ACCOUNT_TYPE_LABELS: Record<WithdrawAccountType, string> = {
  wechat: '微信',
  alipay: '支付宝',
  bank: '银行卡',
}

const TRANSFER_STATUS_LABELS: Record<WithdrawTransferStatus, string> = {
  processing: '处理中',
  success: '成功',
  failed: '失败',
}

function withdrawStatusMeta(status: WithdrawStatus) {
  return WITHDRAW_STATUS_OPTIONS.find((item) => item.value === status) ?? { value: status, label: status, tag: 'info' as const }
}

const withdrawLoading = ref(false)
const withdrawError = ref('')
const withdrawList = ref<WithdrawApply[]>([])
const withdrawTotal = ref(0)
const withdrawFilters = reactive({
  status: '' as WithdrawStatus | '',
  userId: '',
  withdrawNo: '',
  sort: 'created_at:desc',
  page: 1,
  pageSize: 20,
})

const withdrawSortOptions = [
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'created_at:asc', label: '最早创建' },
  { value: 'amount:desc', label: '金额从高到低' },
  { value: 'amount:asc', label: '金额从低到高' },
  { value: 'withdraw_id:desc', label: '提现 ID 倒序' },
]

async function fetchWithdrawals(): Promise<void> {
  if (!canManage.value) return
  withdrawLoading.value = true
  withdrawError.value = ''
  try {
    const userIdText = withdrawFilters.userId.trim()
    if (userIdText && !/^\d+$/.test(userIdText)) {
      ElMessage.warning('用户 ID 必须为数字')
      withdrawLoading.value = false
      return
    }
    const data = await listWithdrawals({
      page: withdrawFilters.page,
      page_size: withdrawFilters.pageSize,
      sort: withdrawFilters.sort,
      status: withdrawFilters.status || undefined,
      user_id: userIdText ? Number(userIdText) : undefined,
      withdraw_no: withdrawFilters.withdrawNo.trim() || undefined,
    })
    withdrawList.value = data.list
    withdrawTotal.value = data.total
  } catch (error) {
    withdrawList.value = []
    withdrawTotal.value = 0
    withdrawError.value = apiErrorText(error, '加载提现申请列表失败')
  } finally {
    withdrawLoading.value = false
  }
}

function applyWithdrawFilters(): void {
  withdrawFilters.page = 1
  void fetchWithdrawals()
}

function resetWithdrawFilters(): void {
  withdrawFilters.status = ''
  withdrawFilters.userId = ''
  withdrawFilters.withdrawNo = ''
  withdrawFilters.sort = 'created_at:desc'
  withdrawFilters.page = 1
  void fetchWithdrawals()
}

/* ===================== 提现详情与操作 ===================== */

const detailVisible = ref(false)
const detailLoading = ref(false)
const detailError = ref('')
const detail = ref<WithdrawApplyDetail | null>(null)
const detailWithdrawId = ref<number | null>(null)
const acting = ref(false)

async function openDetail(withdrawId: number): Promise<void> {
  detailWithdrawId.value = withdrawId
  detailVisible.value = true
  detailLoading.value = true
  detailError.value = ''
  detail.value = null
  try {
    detail.value = await getWithdrawDetail(withdrawId)
  } catch (error) {
    detailError.value = apiErrorText(error, '加载提现详情失败')
  } finally {
    detailLoading.value = false
  }
}

async function refreshCurrent(): Promise<void> {
  if (detailWithdrawId.value !== null) await openDetail(detailWithdrawId.value)
  await fetchWithdrawals()
}

async function handleApprove(row: WithdrawApplyDetail | WithdrawApply): Promise<void> {
  try {
    await ElMessageBox.confirm(
      `确认审核通过提现单 ${row.withdraw_no}（申请 ¥${centsToYuanText(row.amount_cents)}）？通过后进入待打款。`,
      '审核通过确认',
      { type: 'warning', confirmButtonText: '确认通过', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  acting.value = true
  try {
    const updated = await approveWithdraw(row.withdraw_id, { confirm: true })
    ElMessage.success('已审核通过')
    if (detailVisible.value) detail.value = updated
    await fetchWithdrawals()
  } catch (error) {
    ElMessage.error(apiErrorText(error, '审核通过失败'))
  } finally {
    acting.value = false
  }
}

async function handleReject(row: WithdrawApplyDetail | WithdrawApply): Promise<void> {
  let reason = ''
  try {
    const result = await ElMessageBox.prompt('请输入驳回原因（写入审核备注与审计）', '驳回提现申请', {
      confirmButtonText: '确认驳回',
      cancelButtonText: '取消',
      inputType: 'textarea',
      inputPlaceholder: '1–255 字必填',
      inputValidator: (value: string) => {
        const text = value.trim()
        if (!text) return '驳回原因必填'
        if (text.length > 255) return '驳回原因不能超过 255 字'
        return true
      },
    })
    reason = result.value.trim()
  } catch {
    // 用户取消或关闭输入框，直接返回
    return
  }
  acting.value = true
  try {
    const updated = await rejectWithdraw(row.withdraw_id, { confirm: true, reason })
    ElMessage.success('已驳回')
    if (detailVisible.value) detail.value = updated
    await fetchWithdrawals()
  } catch (error) {
    ElMessage.error(apiErrorText(error, '驳回失败'))
  } finally {
    acting.value = false
  }
}

async function handlePay(row: WithdrawApplyDetail | WithdrawApply): Promise<void> {
  try {
    await ElMessageBox.confirm(
      `确认对提现单 ${row.withdraw_no} 发起打款（实际金额 ¥${centsToYuanText(row.actual_amount_cents)}）？阶段 3 仅提供 mock 打款渠道，且失败不自动重试。`,
      '模拟打款确认',
      { type: 'warning', confirmButtonText: '确认打款', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  acting.value = true
  try {
    const updated = await payWithdraw(row.withdraw_id, {
      confirm: true,
      expected_version: row.version,
    })
    ElMessage.success(updated.status === 'succeeded' ? '打款成功（mock）' : '打款已提交，结果请查看详情')
    if (detailVisible.value) detail.value = updated
    await fetchWithdrawals()
  } catch (error) {
    ElMessage.error(apiErrorText(error, '打款失败'))
  } finally {
    acting.value = false
  }
}

onMounted(() => {
  if (canManage.value) void fetchWithdrawals()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>提现审核</h1>
        <p class="sub">提现申请审核、驳回与打款；金额按整数分展示（¥ 元）</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="withdrawLoading" @click="fetchWithdrawals">刷新</el-button>
      </div>
    </header>

    <div v-if="!canManage" class="card">
      <UiEmpty description="当前账号无资金管理权限（withdraw.approve，默认仅超管）" />
    </div>

    <template v-else>
      <el-alert
        type="warning"
        :closable="false"
        show-icon
        title="打款为模拟渠道：阶段 3 仅提供 mock 打款渠道，需后端显式开启 WITHDRAW_MOCK_CHANNEL=true；打款失败不自动重试，需人工核对处理。"
      />

      <div class="card">
        <div class="toolbar">
          <span class="filter-label">状态</span>
          <el-select v-model="withdrawFilters.status" placeholder="全部" clearable style="width: 150px" @change="applyWithdrawFilters">
            <el-option v-for="item in WITHDRAW_STATUS_OPTIONS" :key="item.value" :value="item.value" :label="item.label" />
          </el-select>
          <span class="filter-label">用户 ID</span>
          <el-input v-model="withdrawFilters.userId" placeholder="精确匹配" clearable style="width: 120px" @keyup.enter="applyWithdrawFilters" />
          <span class="filter-label">提现单号</span>
          <el-input v-model="withdrawFilters.withdrawNo" placeholder="精确匹配" clearable style="width: 180px" @keyup.enter="applyWithdrawFilters" />
          <span class="filter-label">排序</span>
          <el-select v-model="withdrawFilters.sort" style="width: 140px" @change="applyWithdrawFilters">
            <el-option v-for="item in withdrawSortOptions" :key="item.value" :value="item.value" :label="item.label" />
          </el-select>
          <el-button type="primary" :icon="Search" @click="applyWithdrawFilters">查询</el-button>
          <el-button @click="resetWithdrawFilters">重置</el-button>
        </div>

        <el-table v-loading="withdrawLoading" :data="withdrawList" row-key="withdraw_id" empty-text="暂无提现申请">
          <el-table-column prop="withdraw_no" label="提现单号" min-width="170">
            <template #default="{ row }">
              <span class="mono">{{ row.withdraw_no }}</span>
            </template>
          </el-table-column>
          <el-table-column prop="user_id" label="用户 ID" width="90">
            <template #default="{ row }"><span class="mono">{{ row.user_id }}</span></template>
          </el-table-column>
          <el-table-column label="申请金额" width="110" align="right">
            <template #default="{ row }"><span class="mono">¥{{ centsToYuanText(row.amount_cents) }}</span></template>
          </el-table-column>
          <el-table-column label="手续费" width="100" align="right">
            <template #default="{ row }"><span class="mono">¥{{ centsToYuanText(row.fee_cents) }}</span></template>
          </el-table-column>
          <el-table-column label="实际打款" width="110" align="right">
            <template #default="{ row }"><span class="mono">¥{{ centsToYuanText(row.actual_amount_cents) }}</span></template>
          </el-table-column>
          <el-table-column label="收款账户" min-width="170">
            <template #default="{ row }">
              {{ ACCOUNT_TYPE_LABELS[row.account_type as WithdrawAccountType] }} · {{ row.account_no }}（{{ row.account_name }}）
            </template>
          </el-table-column>
          <el-table-column label="状态" width="120">
            <template #default="{ row }">
              <el-tag :type="withdrawStatusMeta(row.status).tag" size="small" effect="light">
                {{ withdrawStatusMeta(row.status).label }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column label="创建时间" width="150">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </el-table-column>
          <el-table-column label="操作" width="200" fixed="right">
            <template #default="{ row }">
              <div class="table-actions">
                <el-button link type="primary" size="small" @click="openDetail(row.withdraw_id)">详情</el-button>
                <el-button v-if="row.status === 'pending_review'" link type="success" size="small" :disabled="acting" @click="handleApprove(row)">通过</el-button>
                <el-button v-if="row.status === 'pending_review'" link type="danger" size="small" :disabled="acting" @click="handleReject(row)">驳回</el-button>
                <el-button v-if="row.status === 'approved'" link type="warning" size="small" :disabled="acting" @click="handlePay(row)">打款</el-button>
              </div>
            </template>
          </el-table-column>
        </el-table>

        <div v-if="withdrawError" class="error-line">
          <span>{{ withdrawError }}</span>
          <el-button size="small" @click="fetchWithdrawals">重试</el-button>
        </div>
        <div class="pager">
          <span>共 {{ withdrawTotal }} 条</span>
          <el-pagination
            v-model:current-page="withdrawFilters.page"
            v-model:page-size="withdrawFilters.pageSize"
            :total="withdrawTotal"
            :page-sizes="[10, 20, 50]"
            layout="sizes, prev, pager, next"
            @current-change="fetchWithdrawals"
            @size-change="applyWithdrawFilters"
          />
        </div>
      </div>
    </template>

    <!-- 提现详情抽屉 -->
    <el-drawer v-model="detailVisible" title="提现申请详情" size="520px">
      <div v-if="detailLoading" class="drawer-state">加载中…</div>
      <div v-else-if="detailError" class="drawer-state error-line">
        <span>{{ detailError }}</span>
        <el-button v-if="detailWithdrawId !== null" size="small" @click="refreshCurrent">重试</el-button>
      </div>
      <div v-else-if="detail" class="detail">
        <div class="detail-head">
          <div>
            <b class="mono">{{ detail.withdraw_no }}</b>
            <el-tag :type="withdrawStatusMeta(detail.status).tag" size="small" effect="light" class="detail-tag">
              {{ withdrawStatusMeta(detail.status).label }}
            </el-tag>
          </div>
          <div class="detail-actions">
            <el-button v-if="detail.status === 'pending_review'" size="small" type="success" :loading="acting" @click="handleApprove(detail)">通过</el-button>
            <el-button v-if="detail.status === 'pending_review'" size="small" type="danger" :loading="acting" @click="handleReject(detail)">驳回</el-button>
            <el-button v-if="detail.status === 'approved'" size="small" type="warning" :loading="acting" @click="handlePay(detail)">打款（mock）</el-button>
          </div>
        </div>

        <el-descriptions :column="2" border size="small">
          <el-descriptions-item label="用户 ID"><span class="mono">{{ detail.user_id }}</span></el-descriptions-item>
          <el-descriptions-item label="版本">v{{ detail.version }}</el-descriptions-item>
          <el-descriptions-item label="申请金额"><span class="mono">¥{{ centsToYuanText(detail.amount_cents) }}</span></el-descriptions-item>
          <el-descriptions-item label="手续费"><span class="mono">¥{{ centsToYuanText(detail.fee_cents) }}</span></el-descriptions-item>
          <el-descriptions-item label="实际打款"><span class="mono">¥{{ centsToYuanText(detail.actual_amount_cents) }}</span></el-descriptions-item>
          <el-descriptions-item label="收款方式">{{ ACCOUNT_TYPE_LABELS[detail.account_type] }}</el-descriptions-item>
          <el-descriptions-item label="收款账号">{{ detail.account_no }}</el-descriptions-item>
          <el-descriptions-item label="收款人">{{ detail.account_name }}</el-descriptions-item>
          <el-descriptions-item label="审核备注" :span="2">{{ detail.review_note || '—' }}</el-descriptions-item>
          <el-descriptions-item label="打款失败原因" :span="2">{{ detail.fail_reason || '—' }}</el-descriptions-item>
          <el-descriptions-item label="创建时间">{{ formatDateTime(detail.created_at) }}</el-descriptions-item>
          <el-descriptions-item label="更新时间">{{ formatDateTime(detail.updated_at) }}</el-descriptions-item>
          <el-descriptions-item label="审核时间">{{ formatDateTime(detail.reviewed_at) }}</el-descriptions-item>
          <el-descriptions-item label="打款时间">{{ formatDateTime(detail.paid_at) }}</el-descriptions-item>
        </el-descriptions>

        <h3 class="section-title">打款流水（{{ detail.transfers.length }}）</h3>
        <UiEmpty v-if="detail.transfers.length === 0" size="small" description="暂无打款流水" />
        <el-table v-else :data="detail.transfers" size="small" row-key="transfer_id">
          <el-table-column label="尝试" width="60">
            <template #default="{ row }"><span class="mono">#{{ row.attempt }}</span></template>
          </el-table-column>
          <el-table-column prop="channel" label="渠道" width="70" />
          <el-table-column prop="transfer_no" label="打款单号" min-width="140" />
          <el-table-column label="金额" width="100" align="right">
            <template #default="{ row }"><span class="mono">¥{{ centsToYuanText(row.amount_cents) }}</span></template>
          </el-table-column>
          <el-table-column label="状态" width="80">
            <template #default="{ row }">{{ TRANSFER_STATUS_LABELS[row.status as WithdrawTransferStatus] ?? row.status }}</template>
          </el-table-column>
          <el-table-column label="失败原因" min-width="120">
            <template #default="{ row }">{{ row.fail_reason || '—' }}</template>
          </el-table-column>
          <el-table-column label="时间" width="140">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </el-table-column>
        </el-table>
      </div>
    </el-drawer>
  </section>
</template>

<style scoped>
.error-line {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  padding: 12px;
  color: var(--red);
  font-size: var(--font-size-sm);
}

.drawer-state {
  padding: 24px;
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
}

.detail {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.detail-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
}

.detail-head b {
  font-size: var(--font-size-section);
  color: var(--text);
}

.detail-tag {
  margin-left: 8px;
}

.detail-actions {
  display: flex;
  gap: 6px;
}

.section-title {
  margin: 6px 0 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}
</style>
