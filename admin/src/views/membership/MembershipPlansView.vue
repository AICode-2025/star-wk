<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import {
  createMembershipPlan,
  deleteMembershipPlan,
  listMembershipPlans,
  updateMembershipPlan,
} from '@/api/membership'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  MembershipPlan,
  MembershipPlanCreateRequest,
  MembershipPlanListQuery,
  MembershipPlanUpdateRequest,
  VipDurationUnit,
} from '@/types'
import {
  PLAN_SALE_OPTIONS,
  VIP_DURATION_UNIT_OPTIONS,
  centsToYuanText,
  optionLabel,
  yuanInputToCents,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

const userStore = useUserStore()
const canManage = computed(() => userStore.hasPermission('membership_plan.manage'))



const filters = reactive({
  keyword: '',
  isOnSale: '' as '' | 'true' | 'false',
  sort: 'plan_id:desc',
  page: 1,
  pageSize: 20,
})

/** 排序白名单仅含 plan_id/price/duration_days/created_at/updated_at；
 *  新周期字段不支持排序，前端不提供周期排序，避免发送无效排序参数。 */
const sortOptions = [
  { value: 'plan_id:desc', label: 'ID 倒序' },
  { value: 'plan_id:asc', label: 'ID 正序' },
  { value: 'price:desc', label: '价格从高到低' },
  { value: 'price:asc', label: '价格从低到高' },
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'updated_at:desc', label: '最近更新' },
]

const DURATION_FACTOR: Record<VipDurationUnit, number> = {
  day: 1,
  week: 7,
  month: 30,
  year: 365,
}

function isVipDurationUnit(value: unknown): value is VipDurationUnit {
  return value === 'day' || value === 'week' || value === 'month' || value === 'year'
}

function priceText(cents: number): string {
  return `¥${centsToYuanText(cents)}`
}

function durationText(row: MembershipPlan): string {
  if (row.is_lifetime) return '终身'
  if (
    typeof row.duration_value === 'number' &&
    row.duration_value > 0 &&
    isVipDurationUnit(row.duration_unit)
  ) {
    return `${row.duration_value} ${optionLabel(VIP_DURATION_UNIT_OPTIONS, row.duration_unit)}`
  }
  // duration_days 仅作兼容读取，不作为主展示与排序依据
  if (typeof row.duration_days === 'number' && row.duration_days > 0) {
    return `${row.duration_days} 天`
  }
  return '—'
}

const {
  loading,
  error,
  list: plans,
  total,
  tableEmptyText,
  load: loadPlans,
  retry: retryList,
} = useListState(
  (query: MembershipPlanListQuery) => listMembershipPlans(query),
  { emptyText: '暂无 VIP 套餐', errorFallback: '加载 VIP 套餐失败' },
)

function buildQuery(page = filters.page): MembershipPlanListQuery {
  return {
    page,
    page_size: filters.pageSize,
    sort: filters.sort,
    keyword: filters.keyword.trim() || undefined,
    is_on_sale:
      filters.isOnSale === '' ? undefined : filters.isOnSale === 'true',
  }
}

function fetchList(): Promise<void> {
  return loadPlans(buildQuery())
}

function applyFilters(): void {
  const query = buildQuery(1)
  filters.page = 1
  void loadPlans(query)
}

function resetFilters(): void {
  filters.keyword = ''
  filters.isOnSale = ''
  filters.sort = 'plan_id:desc'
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

// ===== 新建 / 编辑 =====
const dialogVisible = ref(false)
const editingRow = ref<MembershipPlan | null>(null)
const submitting = ref(false)
const formError = ref('')
const fieldErrors = ref<FieldErrors>({})

const form = reactive({
  name: '',
  level: '',
  priceYuan: '',
  durationValue: '1',
  durationUnit: 'month' as VipDurationUnit,
  isLifetime: false,
  benefits: '',
  isOnSale: false,
  reason: '',
  confirm: false,
})

const originalDurationValue = ref('1')
const originalDurationUnit = ref<VipDurationUnit>('month')

function openCreate(): void {
  editingRow.value = null
  form.name = ''
  form.level = ''
  form.priceYuan = ''
  form.durationValue = '1'
  form.durationUnit = 'month'
  originalDurationValue.value = '1'
  originalDurationUnit.value = 'month'
  form.isLifetime = false
  form.benefits = ''
  form.isOnSale = false
  form.reason = ''
  form.confirm = false
  formError.value = ''
  fieldErrors.value = {}
  dialogVisible.value = true
}

function openEdit(row: MembershipPlan): void {
  editingRow.value = row
  form.name = row.name
  form.level = row.level ?? ''
  form.priceYuan = centsToYuanText(row.price_cents)
  form.isLifetime = row.is_lifetime
  let durationValueText = '1'
  if (typeof row.duration_value === 'number' && row.duration_value > 0) {
    durationValueText = String(row.duration_value)
  } else if (typeof row.duration_days === 'number' && row.duration_days > 0) {
    // 兼容读取旧字段 duration_days（按天）
    durationValueText = String(row.duration_days)
  }
  const durationUnitValue: VipDurationUnit = isVipDurationUnit(row.duration_unit)
    ? row.duration_unit
    : 'day'
  form.durationValue = durationValueText
  form.durationUnit = durationUnitValue
  originalDurationValue.value = durationValueText
  originalDurationUnit.value = durationUnitValue
  form.benefits = row.benefits ?? ''
  form.isOnSale = row.is_on_sale
  form.reason = ''
  form.confirm = false
  formError.value = ''
  fieldErrors.value = {}
  dialogVisible.value = true
}

function handleLifetimeChange(): void {
  if (!form.isLifetime && !/^\d+$/.test(form.durationValue.trim())) {
    form.durationValue = '1'
  }
}

async function handleSubmit(): Promise<void> {
  if (submitting.value) return
  formError.value = ''
  fieldErrors.value = {}

  const localErrors: FieldErrors = {}
  const name = form.name.trim()
  const level = form.level.trim()
  const benefits = form.benefits.trim()
  const priceCents = yuanInputToCents(form.priceYuan)
  let durationValue = 0

  if (!name) localErrors.name = ['请输入套餐名称']
  else if (name.length > 128) localErrors.name = ['名称不超过 128 字']
  if (level.length > 32) localErrors.level = ['等级标识不超过 32 字']
  if (priceCents === null) localErrors.price_cents = ['价格格式非法（非负，最多两位小数）']
  else if (priceCents > 9999999999) localErrors.price_cents = ['价格超过上限']

  if (!form.isLifetime) {
    const durationText = form.durationValue.trim()
    if (!/^\d+$/.test(durationText)) {
      localErrors.duration_value = ['周期数值须为正整数']
    } else {
      durationValue = Number(durationText)
      if (!Number.isSafeInteger(durationValue) || durationValue < 1) {
        localErrors.duration_value = ['周期数值须为正整数']
      } else if (durationValue * DURATION_FACTOR[form.durationUnit] > 36500) {
        localErrors.duration_value = ['周期折算天数不能超过 36500 天']
      }
    }
    if (!VIP_DURATION_UNIT_OPTIONS.some((item) => item.value === form.durationUnit)) {
      localErrors.duration_unit = ['周期单位须为 day/week/month/year']
    }
  }

  if (!form.confirm) localErrors.confirm = ['请勾选二次确认项']
  if (Object.keys(localErrors).length) {
    fieldErrors.value = localErrors
    return
  }

  submitting.value = true
  try {
    if (editingRow.value === null) {
      const payload: MembershipPlanCreateRequest = {
        name,
        level,
        price_cents: priceCents as number,
        is_lifetime: form.isLifetime,
        benefits: benefits || null,
        is_on_sale: form.isOnSale,
        confirm: true,
      }
      if (!form.isLifetime) {
        payload.duration_value = durationValue
        payload.duration_unit = form.durationUnit
      }
      if (form.reason.trim()) payload.reason = form.reason.trim()
      await createMembershipPlan(payload)
      ElMessage.success('VIP 套餐已创建')
    } else {
      const row = editingRow.value
      const payload: MembershipPlanUpdateRequest = { confirm: true }
      let changed = false
      if (name !== row.name) {
        payload.name = name
        changed = true
      }
      if (level !== (row.level ?? '')) {
        payload.level = level
        changed = true
      }
      if ((priceCents as number) !== row.price_cents) {
        payload.price_cents = priceCents as number
        changed = true
      }
      const durationChanged =
        form.isLifetime !== row.is_lifetime ||
        (!form.isLifetime &&
          (String(durationValue) !== originalDurationValue.value ||
            form.durationUnit !== originalDurationUnit.value))
      if (durationChanged) {
        payload.is_lifetime = form.isLifetime
        if (!form.isLifetime) {
          payload.duration_value = durationValue
          payload.duration_unit = form.durationUnit
        }
        changed = true
      }
      if (benefits !== (row.benefits ?? '')) {
        payload.benefits = benefits || null
        changed = true
      }
      if (form.isOnSale !== row.is_on_sale) {
        payload.is_on_sale = form.isOnSale
        changed = true
      }
      if (form.reason.trim()) payload.reason = form.reason.trim()
      if (!changed) {
        formError.value = '未检测到字段变更'
        submitting.value = false
        return
      }
      await updateMembershipPlan(row.plan_id, payload)
      ElMessage.success('VIP 套餐已更新（写审计）')
    }
    dialogVisible.value = false
    await fetchList()
  } catch (error) {
    formError.value = apiErrorText(error, '保存失败')
    fieldErrors.value = extractFieldErrors(error)
  } finally {
    submitting.value = false
  }
}

async function handleDelete(row: MembershipPlan): Promise<void> {
  try {
    await ElMessageBox.confirm(
      `确认删除 VIP 套餐「${row.name}」（#${row.plan_id}）？存在关联订单时将拒绝（409/40902）；已上架套餐建议先下架。`,
      '删除 VIP 套餐',
      { confirmButtonText: '确认删除', cancelButtonText: '取消', type: 'warning' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  try {
    await deleteMembershipPlan(row.plan_id)
    ElMessage.success('VIP 套餐已删除')
    await fetchList()
  } catch {
    // 错误提示由请求层统一处理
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
        <h1>VIP 套餐管理</h1>
        <p class="sub">VIP 套餐列表、价格（元↔分）与有效期；共 {{ total }} 条</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
        <el-button v-if="canManage" type="primary" :icon="Plus" @click="openCreate">新建套餐</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.keyword"
          class="filter-input"
          placeholder="套餐名称"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select
          v-model="filters.isOnSale"
          class="filter-select"
          placeholder="上架状态"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in PLAN_SALE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.sort" class="sort-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" :icon="Search" @click="applyFilters">查询</el-button>
        <el-button @click="resetFilters">重置</el-button>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table v-loading="loading" :data="plans" row-key="plan_id" :empty-text="tableEmptyText">
        <el-table-column label="套餐 ID" width="90">
          <template #default="{ row }">
            <span class="mono">{{ row.plan_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="名称" min-width="180">
          <template #default="{ row }">
            <span>{{ row.name }}</span>
            <span v-if="row.level" class="muted mono"> · {{ row.level }}</span>
          </template>
        </el-table-column>
        <el-table-column label="价格" width="120">
          <template #default="{ row }">
            <span class="mono">{{ priceText(row.price_cents) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="有效期" width="120">
          <template #default="{ row }">
            <span :class="row.is_lifetime ? '' : 'mono'">{{ durationText(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="权益说明" min-width="200">
          <template #default="{ row }">
            <span v-if="row.benefits">{{ row.benefits }}</span>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="上架" width="90">
          <template #default="{ row }">
            <el-tag :type="row.is_on_sale ? 'success' : 'info'" size="small" effect="light">
              {{ row.is_on_sale ? '已上架' : '未上架' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column v-if="canManage" label="操作" width="130" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="openEdit(row)">编辑</el-button>
            <el-button link type="danger" size="small" @click="handleDelete(row)">删除</el-button>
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

    <el-dialog
      v-model="dialogVisible"
      :title="editingRow ? `编辑 VIP 套餐 #${editingRow.plan_id}` : '新建 VIP 套餐'"
      width="540px"
      destroy-on-close
    >
      <div class="dialog-body">
        <el-alert v-if="formError" :title="formError" type="error" show-icon :closable="false" />
        <el-form label-position="top" @submit.prevent>
          <div class="form-grid">
            <el-form-item label="名称" required :error="fieldErrorText(fieldErrors, 'name')">
              <el-input v-model="form.name" maxlength="128" placeholder="如：年度会员" />
            </el-form-item>
            <el-form-item label="等级标识" :error="fieldErrorText(fieldErrors, 'level')">
              <el-input v-model="form.level" maxlength="32" placeholder="可选，默认空串" />
            </el-form-item>
            <el-form-item label="价格（元）" required :error="fieldErrorText(fieldErrors, 'price_cents')">
              <el-input v-model="form.priceYuan" inputmode="decimal" placeholder="如：99.00（提交按整数分）" />
            </el-form-item>
            <el-form-item label="上架状态" :error="fieldErrorText(fieldErrors, 'is_on_sale')">
              <el-switch v-model="form.isOnSale" active-text="已上架" inactive-text="未上架" />
            </el-form-item>
          </div>
          <el-form-item
            label="周期设置"
            :error="
              fieldErrorText(fieldErrors, 'is_lifetime') ||
              fieldErrorText(fieldErrors, 'duration_value') ||
              fieldErrorText(fieldErrors, 'duration_unit')
            "
          >
            <div class="duration-row">
              <el-checkbox v-model="form.isLifetime" @change="handleLifetimeChange">终身有效</el-checkbox>
              <el-input
                v-model="form.durationValue"
                class="duration-value"
                inputmode="numeric"
                :disabled="form.isLifetime"
                placeholder="周期数值"
              />
              <el-select
                v-model="form.durationUnit"
                class="duration-unit"
                :disabled="form.isLifetime"
              >
                <el-option
                  v-for="item in VIP_DURATION_UNIT_OPTIONS"
                  :key="item.value"
                  :label="`${item.label}（${item.value}）`"
                  :value="item.value"
                />
              </el-select>
            </div>
            <p class="form-hint">
              勾选终身后禁用周期输入；非终身须填写正整数周期与单位（day/week/month/year）。
            </p>
          </el-form-item>
          <el-form-item label="权益说明" :error="fieldErrorText(fieldErrors, 'benefits')">
            <el-input
              v-model="form.benefits"
              type="textarea"
              :rows="3"
              maxlength="500"
              placeholder="可选；保存为空时提交 null"
            />
          </el-form-item>
          <el-form-item label="操作原因" :error="fieldErrorText(fieldErrors, 'reason')">
            <el-input v-model="form.reason" maxlength="255" placeholder="仅写入审计（可选）" />
          </el-form-item>
          <el-form-item :error="fieldErrorText(fieldErrors, 'confirm')">
            <el-checkbox v-model="form.confirm">
              我已知晓并确认保存该 VIP 套餐（写入审计日志）
            </el-checkbox>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="handleSubmit">保存</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.filter-input {
  width: 190px;
}

.filter-select {
  width: 130px;
}

.sort-select {
  width: 160px;
}

.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.duration-row {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  width: 100%;
}

.duration-value {
  flex: 1;
}

.duration-unit {
  flex: 1;
}
</style>
