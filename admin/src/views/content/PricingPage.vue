<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { Check, Refresh, Warning } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  getContentFlowToken,
  getSubscriptionMe,
  listPlans,
  type Plan,
  type PlanPeriod,
  type Subscription,
} from '@/api/content-flow'
import { formatCents } from './contentUtils'
import BillingCheckoutDialog from './components/BillingCheckoutDialog.vue'

const PERIOD_LABEL: Record<PlanPeriod, string> = { month: '月付', quarter: '季付', year: '年付' }

const router = useRouter()
const plans = ref<Plan[]>([])
const loading = ref(true)
const error = ref('')
const subscription = ref<Subscription | null>(null)
const checkoutOpen = ref(false)
const selectedPlan = ref<Plan | null>(null)
const selectedPeriod = ref<PlanPeriod>('month')

const recommendedSlug = computed(() => {
  if (plans.value.length === 0) return ''
  if (plans.value.some((p) => p.slug === 'pro')) return 'pro'
  const paid = plans.value
    .filter((p) => p.monthly_price_cents > 0)
    .sort((a, b) => a.monthly_price_cents - b.monthly_price_cents)
  if (paid.length === 0) return ''
  return paid[Math.floor(paid.length / 2)].slug
})

const currentPlanTier = computed<number | null>(() => {
  const slug = subscription.value?.plan_slug
  if (!slug) return null
  return plans.value.find((p) => p.slug === slug)?.tier ?? null
})

function isAuthenticated(): boolean {
  return !!getContentFlowToken()
}

async function loadPlans(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    plans.value = await listPlans()
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载价格表失败')
  } finally {
    loading.value = false
  }
}

async function loadSubscription(): Promise<void> {
  if (!isAuthenticated()) return
  try {
    subscription.value = await getSubscriptionMe()
  } catch {
    subscription.value = null
  }
}

function periodOptions(plan: Plan): { value: PlanPeriod; label: string; price: number }[] {
  const list: { value: PlanPeriod; label: string; price: number }[] = [
    { value: 'month', label: PERIOD_LABEL.month, price: plan.monthly_price_cents },
  ]
  if (plan.quarterly_price_cents && plan.quarterly_price_cents > 0) {
    list.push({ value: 'quarter', label: PERIOD_LABEL.quarter, price: plan.quarterly_price_cents })
  }
  if (plan.yearly_price_cents && plan.yearly_price_cents > 0) {
    list.push({ value: 'year', label: PERIOD_LABEL.year, price: plan.yearly_price_cents })
  }
  return list
}

function handleSelect(plan: Plan, period: PlanPeriod): void {
  if (!isAuthenticated()) {
    void router.push({ path: '/content-creation/workspace/login', query: { redirect: '/content-creation/workspace/pricing' } })
    return
  }
  if (plan.slug === subscription.value?.plan_slug) return
  if (plan.monthly_price_cents === 0) {
    ElMessage.error('当前不支持自助降级到 Free，请联系客服。')
    return
  }
  selectedPeriod.value = period
  selectedPlan.value = plan
  checkoutOpen.value = true
}

function onPaid(): void {
  checkoutOpen.value = false
  ElMessage.success('订阅升级成功！')
  void loadSubscription()
  void router.push('/content-creation/workspace/subscription')
}

function isDisabled(plan: Plan): boolean {
  if (plan.slug === subscription.value?.plan_slug) return true
  if (currentPlanTier.value === null) return false
  return plan.tier < currentPlanTier.value
}

onMounted(() => {
  void loadPlans()
  void loadSubscription()
})
</script>

<template>
  <section class="page">
    <div class="hero-card">
      <span class="hero-eyebrow">Pricing</span>
      <h1 class="hero-title">一人撑起全域内容矩阵</h1>
      <p class="hero-desc">
        灵活的订阅方案，从个人创作者到企业团队，按需选择。所有套餐均支持随时升级，按剩余天数补差价立即生效。
      </p>
    </div>

    <div v-if="loading" class="content-state">
      <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
      <span>加载中…</span>
    </div>
    <div v-else-if="error" class="content-state is-error">
      <el-icon class="content-state-icon"><Warning /></el-icon>
      <span>{{ error }}</span>
      <el-button :icon="Refresh" @click="loadPlans">重试</el-button>
    </div>
    <div v-else-if="plans.length === 0" class="content-state">
      <span>暂无可购买的套餐</span>
    </div>
    <div v-else class="plan-grid">
      <div
        v-for="plan in plans"
        :key="plan.id"
        class="card plan-card"
        :class="{
          'is-current': plan.slug === subscription?.plan_slug,
          'is-recommended': plan.slug === recommendedSlug,
        }"
      >
        <div class="plan-head">
          <div>
            <h2 class="plan-name">{{ plan.name }}</h2>
            <p class="content-muted">档位 {{ plan.tier }}</p>
          </div>
          <span v-if="plan.slug === subscription?.plan_slug" class="content-badge tone-emerald">当前套餐</span>
          <span v-else-if="plan.slug === recommendedSlug" class="content-badge tone-amber">推荐</span>
        </div>

        <div class="price-list">
          <div v-for="opt in periodOptions(plan)" :key="opt.value" class="price-row">
            <span class="content-muted">{{ opt.label }}</span>
            <strong class="content-mono">{{ formatCents(opt.price) }}</strong>
          </div>
        </div>

        <div class="quota-list">
          <p class="quota-line">
            <span>积分额度</span>
            <strong>{{ plan.points_quota.toLocaleString() }}</strong>
          </p>
          <p class="quota-line">
            <span>存储空间</span>
            <strong>{{ plan.storage_gb }} GB</strong>
          </p>
          <p class="quota-line">
            <span>国内账号</span>
            <strong>{{ plan.domestic_accounts }} 个</strong>
          </p>
          <p class="quota-line">
            <span>海外账号</span>
            <strong>{{ plan.overseas_accounts }} 个</strong>
          </p>
        </div>

        <ul v-if="plan.features.length > 0" class="feature-list">
          <li v-for="f in plan.features" :key="f">
            <el-icon><Check /></el-icon>
            {{ f }}
          </li>
        </ul>

        <div class="plan-actions">
          <template v-if="plan.monthly_price_cents === 0">
            <el-button class="plan-btn" disabled>
              {{ plan.slug === subscription?.plan_slug ? '当前套餐' : '免费版' }}
            </el-button>
          </template>
          <template v-else>
            <el-button
              v-for="opt in periodOptions(plan)"
              :key="opt.value"
              class="plan-btn"
              :type="plan.slug === recommendedSlug && opt.value === 'month' ? 'primary' : 'default'"
              :disabled="isDisabled(plan)"
              @click="handleSelect(plan, opt.value)"
            >
              {{ plan.slug === subscription?.plan_slug ? `续费${opt.label}` : `选择${opt.label}` }}
            </el-button>
          </template>
        </div>
      </div>
    </div>

    <p class="pricing-note">支持支付宝 / 微信扫码 · 升级按剩余天数补差价 · 如需开具发票请联系客服</p>

    <BillingCheckoutDialog
      v-model="checkoutOpen"
      :plan="selectedPlan"
      :period="selectedPeriod"
      @paid="onPaid"
    />
  </section>
</template>

<style scoped>
.hero-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-6);
  background: var(--primary-soft);
  border: 1px solid var(--line);
  border-radius: var(--radius);
}

.hero-eyebrow {
  color: var(--primary-deep);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  letter-spacing: 0.08em;
  text-transform: uppercase;
}

.hero-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-xl);
  font-weight: var(--font-weight-semibold);
}

.hero-desc {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  line-height: 1.7;
}

.plan-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-5);
  align-items: stretch;
}

.plan-card {
  gap: var(--space-4);
  padding: var(--space-5);
}

.plan-card.is-current {
  border-color: var(--green);
}

.plan-card.is-recommended {
  border-color: var(--primary);
  box-shadow: var(--shadow-focus);
}

.plan-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-2);
}

.plan-name {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
}

.price-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-3);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.price-row {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  font-size: var(--font-size-sm);
}

.price-row strong {
  color: var(--text);
  font-size: var(--font-size-body);
}

.quota-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
}

.quota-line {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.quota-line strong {
  color: var(--text-2);
}

.feature-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  margin: 0;
  padding: 0;
  list-style: none;
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.feature-list li {
  display: flex;
  align-items: center;
  gap: var(--space-1);
}

.feature-list .el-icon {
  color: var(--green);
}

.plan-actions {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  margin-top: auto;
}

.plan-btn {
  width: 100%;
}

.pricing-note {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  text-align: center;
}

@media (max-width: 900px) {
  .plan-grid {
    grid-template-columns: 1fr;
  }
}
</style>
