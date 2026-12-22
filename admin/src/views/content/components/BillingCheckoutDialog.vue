<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { Refresh } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  createBillingOrder,
  getBillingOrder,
  quotePlan,
  type OrderCreateResult,
  type PayMethod,
  type Plan,
  type PlanPeriod,
  type Quote,
} from '@/api/content-flow'
import { formatCents } from '../contentUtils'

const props = withDefaults(
  defineProps<{
    modelValue: boolean
    plan: Plan | null
    period?: PlanPeriod
    initialPayMethod?: PayMethod
  }>(),
  { period: 'month', initialPayMethod: 'alipay' },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  paid: []
}>()

const PERIOD_LABEL: Record<PlanPeriod, string> = { month: '月付', quarter: '季付', year: '年付' }
const ACTION_LABEL: Record<string, string> = {
  new: '新购',
  upgrade: '升级',
  downgrade: '降级',
  renew: '续费',
}

const loadingQuote = ref(false)
const quoteError = ref('')
const quote = ref<Quote | null>(null)
const period = ref<PlanPeriod>(props.period)
const payMethod = ref<PayMethod>(props.initialPayMethod)
const creating = ref(false)
const createError = ref('')
const order = ref<OrderCreateResult | null>(null)
const checking = ref(false)

const periodOptions = computed(() => {
  const plan = props.plan
  if (!plan) return []
  const list: { value: PlanPeriod; label: string; price: number | null }[] = [
    { value: 'month', label: PERIOD_LABEL.month, price: plan.monthly_price_cents },
    { value: 'quarter', label: PERIOD_LABEL.quarter, price: plan.quarterly_price_cents },
    { value: 'year', label: PERIOD_LABEL.year, price: plan.yearly_price_cents },
  ]
  return list.filter((item) => item.value === 'month' || (item.price !== null && item.price > 0))
})

async function loadQuote(): Promise<void> {
  if (!props.plan) return
  loadingQuote.value = true
  quoteError.value = ''
  quote.value = null
  try {
    quote.value = await quotePlan(props.plan.slug, period.value)
  } catch (err) {
    quoteError.value = contentFlowErrorText(err, '获取报价失败')
  } finally {
    loadingQuote.value = false
  }
}

function reset(): void {
  quote.value = null
  quoteError.value = ''
  createError.value = ''
  order.value = null
  period.value = props.period
  payMethod.value = props.initialPayMethod
}

async function handleCreate(): Promise<void> {
  if (!props.plan || creating.value) return
  creating.value = true
  createError.value = ''
  try {
    order.value = await createBillingOrder({
      plan_slug: props.plan.slug,
      billing_period: period.value,
      pay_method: payMethod.value,
    })
    if (order.value.auto_activated) {
      ElMessage.success('订单已自动开通')
      emit('paid')
    }
  } catch (err) {
    createError.value = contentFlowErrorText(err, '创建订单失败')
  } finally {
    creating.value = false
  }
}

async function refreshOrder(): Promise<void> {
  if (!order.value || checking.value) return
  checking.value = true
  try {
    const fresh = await getBillingOrder(order.value.order_no)
    if (fresh.status === 'paid') {
      ElMessage.success('支付成功，套餐已生效')
      emit('paid')
    } else if (fresh.status === 'cancelled') {
      ElMessage.warning('订单已取消')
    } else {
      ElMessage.info('订单尚未支付完成，请稍后再试')
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '查询订单失败'))
  } finally {
    checking.value = false
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) {
      reset()
      void loadQuote()
    }
  },
)

watch(period, () => {
  if (props.modelValue) void loadQuote()
})

watch(
  () => props.plan?.slug,
  () => {
    if (props.modelValue) void loadQuote()
  },
)
</script>

<template>
  <el-dialog
    :model-value="modelValue"
    title="确认订单"
    width="520px"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div v-if="plan" class="checkout-body">
      <div class="plan-row">
        <div>
          <p class="plan-name">{{ plan.name }}</p>
          <p class="content-muted">{{ quote ? ACTION_LABEL[quote.action] ?? quote.action : '' }}</p>
        </div>
        <div class="period-tabs">
          <button
            v-for="opt in periodOptions"
            :key="opt.value"
            type="button"
            class="period-btn"
            :class="{ 'is-active': period === opt.value }"
            @click="period = opt.value"
          >
            {{ opt.label }}
          </button>
        </div>
      </div>

      <div v-if="loadingQuote" class="content-state is-compact">
        <el-icon class="is-loading"><Refresh /></el-icon>
        <span>正在计算价格…</span>
      </div>
      <div v-else-if="quoteError" class="content-state is-compact is-error">
        <span>{{ quoteError }}</span>
        <el-button :icon="Refresh" size="small" @click="loadQuote">重试</el-button>
      </div>
      <div v-else-if="quote" class="quote-box">
        <div class="quote-row">
          <span>套餐价格</span>
          <span class="content-mono">{{ formatCents(quote.target_price_cents) }}</span>
        </div>
        <div v-if="quote.remaining_value_cents > 0" class="quote-row">
          <span>当前套餐剩余价值抵扣</span>
          <span class="content-mono">-{{ formatCents(quote.remaining_value_cents) }}</span>
        </div>
        <div class="quote-row is-total">
          <span>应付金额</span>
          <strong class="content-mono">{{ formatCents(quote.payable_cents) }}</strong>
        </div>
        <p v-if="quote.note" class="content-muted quote-note">{{ quote.note }}</p>
      </div>

      <template v-if="!order">
        <div class="pay-row">
          <span class="field-label">支付方式</span>
          <el-radio-group v-model="payMethod">
            <el-radio value="alipay">支付宝</el-radio>
            <el-radio value="wechat">微信</el-radio>
            <el-radio value="transfer">银行转账</el-radio>
          </el-radio-group>
        </div>
        <el-alert v-if="createError" type="error" :closable="false" show-icon :title="createError" />
      </template>

      <div v-else class="order-box">
        <p class="order-no content-mono">订单号：{{ order.order_no }}</p>
        <p class="content-muted">应付 {{ formatCents(order.amount_cents) }} · 请完成支付</p>
        <div v-if="order.qrcode_url" class="qr-box">
          <img :src="order.qrcode_url" alt="支付二维码" class="qr-img" />
          <p class="content-muted">请使用对应 App 扫码支付</p>
        </div>
        <p v-else class="content-muted">
          已创建订单，请按所选支付方式完成支付；如为银行转账请到订单历史提交核销凭证。
        </p>
      </div>
    </div>

    <template #footer>
      <div class="checkout-footer">
        <el-button @click="emit('update:modelValue', false)">关闭</el-button>
        <template v-if="!order">
          <el-button
            type="primary"
            :loading="creating"
            :disabled="!quote || loadingQuote"
            @click="handleCreate"
          >
            去支付
          </el-button>
        </template>
        <template v-else>
          <el-button :icon="Refresh" :loading="checking" @click="refreshOrder">刷新订单状态</el-button>
          <el-button type="primary" @click="emit('update:modelValue', false)">完成</el-button>
        </template>
      </div>
    </template>
  </el-dialog>
</template>

<style scoped>
.checkout-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.plan-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
}

.plan-name {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.period-tabs {
  display: inline-flex;
  padding: 2px;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-btn);
}

.period-btn {
  padding: 4px 12px;
  color: var(--muted);
  font-size: var(--font-size-xs);
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.period-btn.is-active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--panel);
}

.quote-box {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.quote-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  color: var(--text-2);
  font-size: var(--font-size-sm);
}

.quote-row.is-total {
  padding-top: var(--space-2);
  color: var(--text);
  font-size: var(--font-size-body);
  border-top: 1px solid var(--line-2);
}

.quote-note {
  margin: 0;
}

.pay-row {
  display: flex;
  align-items: center;
  gap: var(--space-4);
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.order-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-4);
  text-align: center;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.order-no {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-xs);
}

.qr-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-2);
}

.qr-img {
  width: 180px;
  height: 180px;
  object-fit: contain;
  background: var(--panel);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.content-state.is-compact {
  min-height: 100px;
  padding: var(--space-4);
}

.checkout-footer {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-2);
}
</style>
