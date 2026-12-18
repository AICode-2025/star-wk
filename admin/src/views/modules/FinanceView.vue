<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { Refresh, Search } from '@element-plus/icons-vue'
import { listRebates } from '@/api/rebates'
import UiEmpty from '@/components/UiEmpty.vue'
import { useUserStore } from '@/stores'
import type {
  RebateBeneficiaryType,
  RebateDirection,
  RebateRecord,
  RebateStatus,
} from '@/types'
import { centsToYuanText } from '@/constants/enums'
import { apiErrorText } from '@/utils/errors'
import { formatDateTime } from '@/utils/format'

const userStore = useUserStore()
const canManage = computed(() => userStore.hasPermission('withdraw.approve'))

/* ===================== 分润明细 ===================== */

const REBATE_BENEFICIARY_OPTIONS: { value: RebateBeneficiaryType; label: string }[] = [
  { value: 'creator', label: '创作者' },
  { value: 'platform', label: '平台' },
]
const REBATE_DIRECTION_OPTIONS: { value: RebateDirection; label: string }[] = [
  { value: 'settle', label: '结算' },
  { value: 'reversal', label: '冲正' },
]
const REBATE_STATUS_OPTIONS: { value: RebateStatus; label: string }[] = [
  { value: 'active', label: '有效' },
  { value: 'reversed', label: '已冲正' },
]

const rebateLoading = ref(false)
const rebateError = ref('')
const rebateList = ref<RebateRecord[]>([])
const rebateTotal = ref(0)
const rebateFilters = reactive({
  orderNo: '',
  beneficiaryType: '' as RebateBeneficiaryType | '',
  direction: '' as RebateDirection | '',
  status: '' as RebateStatus | '',
  sort: 'rebate_id:desc',
  page: 1,
  pageSize: 20,
})

const rebateSortOptions = [
  { value: 'rebate_id:desc', label: '最新记录' },
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'rebate_amount:desc', label: '金额从高到低' },
  { value: 'rebate_amount:asc', label: '金额从低到高' },
]

async function fetchRebates(): Promise<void> {
  if (!canManage.value) return
  rebateLoading.value = true
  rebateError.value = ''
  try {
    const data = await listRebates({
      page: rebateFilters.page,
      page_size: rebateFilters.pageSize,
      sort: rebateFilters.sort,
      order_no: rebateFilters.orderNo.trim() || undefined,
      beneficiary_type: rebateFilters.beneficiaryType || undefined,
      direction: rebateFilters.direction || undefined,
      status: rebateFilters.status || undefined,
    })
    rebateList.value = data.list
    rebateTotal.value = data.total
  } catch (error) {
    rebateList.value = []
    rebateTotal.value = 0
    rebateError.value = apiErrorText(error, '加载分润明细失败')
  } finally {
    rebateLoading.value = false
  }
}

function applyRebateFilters(): void {
  rebateFilters.page = 1
  void fetchRebates()
}

function resetRebateFilters(): void {
  rebateFilters.orderNo = ''
  rebateFilters.beneficiaryType = ''
  rebateFilters.direction = ''
  rebateFilters.status = ''
  rebateFilters.sort = 'rebate_id:desc'
  rebateFilters.page = 1
  void fetchRebates()
}

onMounted(() => {
  if (canManage.value) void fetchRebates()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>资金结算</h1>
        <p class="sub">分润明细与冲正记录；金额按整数分展示（¥ 元）</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="rebateLoading" @click="fetchRebates">刷新</el-button>
      </div>
    </header>

    <div v-if="!canManage" class="card">
      <UiEmpty description="当前账号无资金管理权限（withdraw.approve，默认仅超管）" />
    </div>

    <template v-else>
      <el-alert
        type="info"
        :closable="false"
        show-icon
        title="分润汇总与可提现余额（/rebates/summary）及对账任务查询（/reconcile-tasks*）当前为契约 planned、后端尚未实现，本页仅接入已实现的分润明细与冲正记录。"
      />
      <div class="card">
        <div class="toolbar">
          <span class="filter-label">订单号</span>
          <el-input v-model="rebateFilters.orderNo" placeholder="精确匹配" clearable style="width: 170px" @keyup.enter="applyRebateFilters" />
          <span class="filter-label">受益方</span>
          <el-select v-model="rebateFilters.beneficiaryType" placeholder="全部" clearable style="width: 110px" @change="applyRebateFilters">
            <el-option v-for="item in REBATE_BENEFICIARY_OPTIONS" :key="item.value" :value="item.value" :label="item.label" />
          </el-select>
          <span class="filter-label">方向</span>
          <el-select v-model="rebateFilters.direction" placeholder="全部" clearable style="width: 100px" @change="applyRebateFilters">
            <el-option v-for="item in REBATE_DIRECTION_OPTIONS" :key="item.value" :value="item.value" :label="item.label" />
          </el-select>
          <span class="filter-label">状态</span>
          <el-select v-model="rebateFilters.status" placeholder="全部" clearable style="width: 110px" @change="applyRebateFilters">
            <el-option v-for="item in REBATE_STATUS_OPTIONS" :key="item.value" :value="item.value" :label="item.label" />
          </el-select>
          <span class="filter-label">排序</span>
          <el-select v-model="rebateFilters.sort" style="width: 140px" @change="applyRebateFilters">
            <el-option v-for="item in rebateSortOptions" :key="item.value" :value="item.value" :label="item.label" />
          </el-select>
          <el-button type="primary" :icon="Search" @click="applyRebateFilters">查询</el-button>
          <el-button @click="resetRebateFilters">重置</el-button>
        </div>

        <el-table v-loading="rebateLoading" :data="rebateList" row-key="rebate_id" empty-text="暂无分润记录">
          <el-table-column prop="rebate_id" label="ID" width="70">
            <template #default="{ row }"><span class="mono">{{ row.rebate_id }}</span></template>
          </el-table-column>
          <el-table-column prop="order_no" label="订单号" min-width="160">
            <template #default="{ row }"><span class="mono">{{ row.order_no }}</span></template>
          </el-table-column>
          <el-table-column prop="biz_type" label="业务类型" width="100" />
          <el-table-column label="受益方" min-width="130">
            <template #default="{ row }">
              {{ REBATE_BENEFICIARY_OPTIONS.find((i) => i.value === row.beneficiary_type)?.label ?? row.beneficiary_type }}
              <span class="muted mono">#{{ row.beneficiary_user_id }}</span>
            </template>
          </el-table-column>
          <el-table-column label="基数" width="110" align="right">
            <template #default="{ row }"><span class="mono">¥{{ centsToYuanText(row.base_amount_cents) }}</span></template>
          </el-table-column>
          <el-table-column label="分成比例" width="90" align="right">
            <template #default="{ row }"><span class="mono">{{ (row.rate_bps / 100).toFixed(2) }}%</span></template>
          </el-table-column>
          <el-table-column label="分成金额" width="110" align="right">
            <template #default="{ row }"><span class="mono">¥{{ centsToYuanText(row.rebate_amount_cents) }}</span></template>
          </el-table-column>
          <el-table-column label="方向" width="80">
            <template #default="{ row }">
              <el-tag :type="row.direction === 'settle' ? 'success' : 'warning'" size="small" effect="light">
                {{ REBATE_DIRECTION_OPTIONS.find((i) => i.value === row.direction)?.label ?? row.direction }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column label="状态" width="90">
            <template #default="{ row }">
              <el-tag :type="row.status === 'active' ? 'primary' : 'info'" size="small" effect="light">
                {{ REBATE_STATUS_OPTIONS.find((i) => i.value === row.status)?.label ?? row.status }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="reason" label="冲正原因" width="100">
            <template #default="{ row }">{{ row.reason || '—' }}</template>
          </el-table-column>
          <el-table-column label="创建时间" width="150">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </el-table-column>
        </el-table>

        <div v-if="rebateError" class="error-line">
          <span>{{ rebateError }}</span>
          <el-button size="small" @click="fetchRebates">重试</el-button>
        </div>
        <div class="pager">
          <span>共 {{ rebateTotal }} 条</span>
          <el-pagination
            v-model:current-page="rebateFilters.page"
            v-model:page-size="rebateFilters.pageSize"
            :total="rebateTotal"
            :page-sizes="[10, 20, 50]"
            layout="sizes, prev, pager, next"
            @current-change="fetchRebates"
            @size-change="applyRebateFilters"
          />
        </div>
      </div>
    </template>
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
</style>
