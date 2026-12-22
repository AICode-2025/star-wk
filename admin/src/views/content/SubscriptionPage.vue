<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  Coin,
  Crown,
  Document,
  Refresh,
  ShoppingCart,
  Upload,
  Warning,
} from '@element-plus/icons-vue'
import {
  applyInvoice,
  cancelBillingOrder,
  contentFlowErrorText,
  createAddonOrder,
  getSubscriptionMe,
  getTransferConfig,
  listAddons,
  listBillingOrders,
  listInvoices,
  listPlans,
  submitTransfer,
  uploadContentImage,
  type Addon,
  type BillingOrder,
  type Invoice,
  type InvoiceApplyPayload,
  type OrderCreateResult,
  type OrderStatus,
  type PayMethod,
  type Plan,
  type Subscription,
  type TransferConfig,
} from '@/api/content-flow'
import { formatCents, formatContentBytes } from './contentUtils'
import BillingCheckoutDialog from './components/BillingCheckoutDialog.vue'

const router = useRouter()

const PERIOD_LABEL: Record<string, string> = { month: '月付', quarter: '季付', year: '年付' }
const STATUS_LABEL: Record<OrderStatus, string> = {
  pending: '待支付',
  reviewing: '待核销',
  paid: '已支付',
  cancelled: '已取消',
  refunded: '已退款',
}
const PAY_METHOD_LABEL: Record<string, string> = {
  alipay: '支付宝',
  wechat: '微信',
  transfer: '银行转账',
  offline: '线下',
}
const ADDON_UNIT: Record<string, string> = {
  points: '积分',
  storage: 'GB 存储',
  domestic_account: '个国内账号',
  overseas_account: '个国外账号',
}

const subscription = ref<Subscription | null>(null)
const subLoading = ref(true)
const subError = ref('')

const orders = ref<BillingOrder[]>([])
const ordersLoading = ref(true)
const ordersError = ref('')

const plans = ref<Plan[]>([])
const addons = ref<Addon[]>([])
const addonsLoading = ref(true)
const addonsError = ref('')
const invoiceMap = ref<Record<string, Invoice>>({})

const checkoutOpen = ref(false)
const checkoutPlan = ref<Plan | null>(null)
const checkoutPeriod = ref<'month' | 'quarter' | 'year'>('month')

const addonDialogOpen = ref(false)
const purchaseAddon = ref<Addon | null>(null)
const addonQty = ref(1)
const addonPayMethod = ref<PayMethod>('alipay')
const addonCreating = ref(false)
const addonOrder = ref<OrderCreateResult | null>(null)
const addonError = ref('')

const transferDialogOpen = ref(false)
const transferOrder = ref<BillingOrder | null>(null)
const transferConfig = ref<TransferConfig | null>(null)
const transferRemark = ref('')
const transferVoucherUrl = ref('')
const transferUploading = ref(false)
const transferSubmitting = ref(false)
const transferError = ref('')

const invoiceDialogOpen = ref(false)
const invoiceOrder = ref<BillingOrder | null>(null)
const invoiceForm = reactive<InvoiceApplyPayload>({
  title_type: 'personal',
  title: '',
  tax_no: '',
  invoice_kind: 'normal',
  reg_address: '',
  reg_phone: '',
  bank_name: '',
  bank_account: '',
  email: '',
})
const invoiceSubmitting = ref(false)
const invoiceError = ref('')

const subFeatures = computed(() => subscription.value?.features ?? [])
const quotaItems = computed(() => {
  const sub = subscription.value
  if (!sub) return []
  return [
    {
      label: '积分',
      text: `${sub.points.remaining} / ${sub.points.quota + sub.addon_points}`,
      percent: sub.points.percent,
    },
    {
      label: '存储',
      text: `${formatContentBytes(sub.storage_bytes_used)} / ${sub.storage_gb_quota + sub.addon_storage_gb} GB`,
      percent: sub.storage_percent,
    },
    {
      label: '国内账号',
      text: `${sub.domestic_accounts.used} / ${sub.domestic_accounts.quota + sub.addon_domestic_accounts}`,
      percent: sub.domestic_accounts.percent,
    },
    {
      label: '海外账号',
      text: `${sub.overseas_accounts.used} / ${sub.overseas_accounts.quota + sub.addon_overseas_accounts}`,
      percent: sub.overseas_accounts.percent,
    },
  ]
})

function openInvoiceFile(url: string | null): void {
  if (url) window.open(url, '_blank', 'noopener,noreferrer')
}

function formatDate(value: string | null | undefined): string {
  if (!value) return '—'
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? value : d.toLocaleString('zh-CN')
}

function statusTone(status: OrderStatus): string {
  if (status === 'paid') return 'tone-emerald'
  if (status === 'pending') return 'tone-amber'
  if (status === 'reviewing' || status === 'refunded') return 'tone-sky'
  return 'tone-muted'
}

async function loadSubscription(): Promise<void> {
  subLoading.value = true
  subError.value = ''
  try {
    subscription.value = await getSubscriptionMe()
  } catch (err) {
    subError.value = contentFlowErrorText(err, '加载订阅信息失败')
  } finally {
    subLoading.value = false
  }
}

async function loadOrders(): Promise<void> {
  ordersLoading.value = true
  ordersError.value = ''
  try {
    const res = await listBillingOrders(1, 50)
    orders.value = res.items ?? []
  } catch (err) {
    ordersError.value = contentFlowErrorText(err, '加载订单失败')
  } finally {
    ordersLoading.value = false
  }
}

async function loadInvoices(): Promise<void> {
  try {
    const list = await listInvoices()
    const map: Record<string, Invoice> = {}
    for (const inv of list) map[inv.order_no] = inv
    invoiceMap.value = map
  } catch {
    /* 发票列表失败不阻断主流程 */
  }
}

async function loadPlans(): Promise<void> {
  try {
    plans.value = await listPlans()
  } catch {
    plans.value = []
  }
}

async function loadAddons(): Promise<void> {
  addonsLoading.value = true
  addonsError.value = ''
  try {
    addons.value = await listAddons()
  } catch (err) {
    addonsError.value = contentFlowErrorText(err, '加载增量包失败')
  } finally {
    addonsLoading.value = false
  }
}

function handleUpgradeClick(): void {
  const sub = subscription.value
  if (!sub || sub.plan_slug === 'free') {
    void router.push('/content-creation/workspace/pricing')
    return
  }
  const current = plans.value.find((p) => p.slug === sub.plan_slug)
  if (current) {
    checkoutPeriod.value = 'month'
    checkoutPlan.value = current
    checkoutOpen.value = true
  } else {
    void router.push('/content-creation/workspace/pricing')
  }
}

function continuePay(order: BillingOrder): void {
  const plan = plans.value.find((p) => p.slug === order.plan_slug)
  if (!plan) {
    ElMessage.warning('套餐信息不存在，请到价格表重新选择')
    return
  }
  checkoutPeriod.value = 'month'
  checkoutPlan.value = plan
  checkoutOpen.value = true
}

async function onCheckoutPaid(): Promise<void> {
  checkoutOpen.value = false
  await Promise.all([loadSubscription(), loadOrders()])
}

async function handleCancel(order: BillingOrder): Promise<void> {
  try {
    await ElMessageBox.confirm('确定取消该订单吗？', '取消订单', {
      type: 'warning',
      confirmButtonText: '取消订单',
      cancelButtonText: '暂不取消',
    })
  } catch {
    return
  }
  try {
    await cancelBillingOrder(order.order_no)
    ElMessage.success('订单已取消')
    await loadOrders()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '取消失败'))
  }
}

function openAddonPurchase(addon: Addon): void {
  purchaseAddon.value = addon
  addonQty.value = 1
  addonPayMethod.value = 'alipay'
  addonOrder.value = null
  addonError.value = ''
  addonDialogOpen.value = true
}

async function handleAddonOrder(): Promise<void> {
  if (!purchaseAddon.value || addonCreating.value) return
  addonCreating.value = true
  addonError.value = ''
  try {
    addonOrder.value = await createAddonOrder({
      addon_slug: purchaseAddon.value.slug,
      quantity: addonQty.value,
      pay_method: addonPayMethod.value,
    })
    if (addonOrder.value.auto_activated) {
      ElMessage.success('增量包购买成功，额度已到账')
      await Promise.all([loadSubscription(), loadOrders()])
    }
  } catch (err) {
    addonError.value = contentFlowErrorText(err, '创建订单失败')
  } finally {
    addonCreating.value = false
  }
}

async function openTransferDialog(order: BillingOrder): Promise<void> {
  transferOrder.value = order
  transferRemark.value = order.remark ?? ''
  transferVoucherUrl.value = order.voucher_url ?? ''
  transferError.value = ''
  transferDialogOpen.value = true
  if (!transferConfig.value) {
    try {
      transferConfig.value = await getTransferConfig()
    } catch (err) {
      transferError.value = contentFlowErrorText(err, '加载转账信息失败')
    }
  }
}

async function handleVoucherUpload(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  transferUploading.value = true
  try {
    const res = await uploadContentImage(file)
    transferVoucherUrl.value = res.url
    ElMessage.success('凭证已上传')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '上传失败'))
  } finally {
    transferUploading.value = false
    input.value = ''
  }
}

async function handleTransferSubmit(): Promise<void> {
  if (!transferOrder.value || transferSubmitting.value) return
  transferSubmitting.value = true
  transferError.value = ''
  try {
    await submitTransfer(transferOrder.value.order_no, {
      voucher_url: transferVoucherUrl.value || null,
      remark: transferRemark.value.trim() || null,
    })
    ElMessage.success('已提交核销申请')
    transferDialogOpen.value = false
    await loadOrders()
  } catch (err) {
    transferError.value = contentFlowErrorText(err, '提交失败')
  } finally {
    transferSubmitting.value = false
  }
}

function openInvoiceDialog(order: BillingOrder): void {
  const existing = invoiceMap.value[order.order_no]
  invoiceOrder.value = order
  invoiceForm.title_type = existing?.title_type ?? 'personal'
  invoiceForm.title = existing?.title ?? ''
  invoiceForm.tax_no = existing?.tax_no ?? ''
  invoiceForm.invoice_kind = existing?.invoice_kind ?? 'normal'
  invoiceForm.reg_address = existing?.reg_address ?? ''
  invoiceForm.reg_phone = existing?.reg_phone ?? ''
  invoiceForm.bank_name = existing?.bank_name ?? ''
  invoiceForm.bank_account = existing?.bank_account ?? ''
  invoiceForm.email = existing?.email ?? ''
  invoiceError.value = ''
  invoiceDialogOpen.value = true
}

async function handleInvoiceApply(): Promise<void> {
  if (!invoiceOrder.value || invoiceSubmitting.value) return
  if (!invoiceForm.title.trim()) {
    invoiceError.value = '请填写发票抬头'
    return
  }
  if (invoiceForm.title_type === 'company' && !invoiceForm.tax_no?.trim()) {
    invoiceError.value = '企业抬头需填写税号'
    return
  }
  invoiceSubmitting.value = true
  invoiceError.value = ''
  try {
    await applyInvoice(invoiceOrder.value.order_no, {
      ...invoiceForm,
      title: invoiceForm.title.trim(),
      tax_no: invoiceForm.tax_no?.trim() || null,
      reg_address: invoiceForm.reg_address?.trim() || null,
      reg_phone: invoiceForm.reg_phone?.trim() || null,
      bank_name: invoiceForm.bank_name?.trim() || null,
      bank_account: invoiceForm.bank_account?.trim() || null,
      email: invoiceForm.email?.trim() || null,
    })
    ElMessage.success('开票申请已提交')
    invoiceDialogOpen.value = false
    await loadInvoices()
  } catch (err) {
    invoiceError.value = contentFlowErrorText(err, '提交失败')
  } finally {
    invoiceSubmitting.value = false
  }
}

onMounted(() => {
  void loadSubscription()
  void loadOrders()
  void loadPlans()
  void loadAddons()
  void loadInvoices()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>订阅与账单</h1>
        <p class="sub">查看当前套餐、剩余额度与历史订单</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Document" @click="router.push('/content-creation/workspace/billing-details')">
          用量明细
        </el-button>
        <el-button @click="router.push('/content-creation/workspace/pricing')">查看所有套餐</el-button>
        <el-button type="primary" :icon="Crown" @click="handleUpgradeClick">
          {{ subscription?.plan_slug === 'free' ? '升级套餐' : '续费 / 升级' }}
        </el-button>
      </div>
    </header>

    <div v-if="subLoading && !subscription" class="content-state">
      <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
      <span>加载中…</span>
    </div>
    <div v-else-if="subError && !subscription" class="content-state is-error">
      <el-icon class="content-state-icon"><Warning /></el-icon>
      <span>{{ subError }}</span>
      <el-button :icon="Refresh" @click="loadSubscription">重试</el-button>
    </div>
    <div v-else-if="subscription" class="card plan-card">
      <div class="plan-head">
        <div class="plan-main">
          <span class="plan-icon"><el-icon><Crown /></el-icon></span>
          <div>
            <p class="plan-eyebrow">当前套餐</p>
            <h2 class="plan-name">{{ subscription.plan_name }}</h2>
            <p class="content-muted">
              计费周期：{{ PERIOD_LABEL[subscription.period] ?? '月付' }} · 状态：
              {{
                subscription.status === 'active'
                  ? '生效中'
                  : subscription.status === 'expired'
                    ? '已过期'
                    : '已取消'
              }}
            </p>
          </div>
        </div>
        <div class="plan-expire">
          <template v-if="subscription.remaining_days > 30 * 365">
            <span class="content-badge tone-emerald">永久有效</span>
          </template>
          <template v-else>
            <span class="expire-text">到期：{{ formatDate(subscription.expires_at) }}</span>
            <span class="content-muted">剩余 {{ subscription.remaining_days }} 天</span>
          </template>
        </div>
      </div>

      <div class="quota-grid">
        <div v-for="q in quotaItems" :key="q.label" class="quota-item">
          <div class="quota-head">
            <span class="quota-label">{{ q.label }}</span>
            <span class="quota-text content-mono">{{ q.text }}</span>
          </div>
          <div class="quota-bar">
            <div class="quota-fill" :style="{ width: `${Math.min(100, Math.max(0, q.percent))}%` }" />
          </div>
        </div>
      </div>

      <div v-if="subFeatures.length > 0" class="feature-row">
        <span v-for="f in subFeatures" :key="f" class="content-tag">{{ f }}</span>
      </div>
    </div>

    <div class="card addon-card">
      <div class="section-head">
        <div>
          <h2 class="content-section-title">增量包商城</h2>
          <p class="content-muted">
            按需购买，与套餐配额叠加（积分永久有效；存储 / 账号在付费套餐期间有效）
          </p>
        </div>
      </div>
      <div v-if="addonsLoading" class="content-state">
        <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
        <span>加载中…</span>
      </div>
      <div v-else-if="addonsError" class="content-state is-error">
        <span>{{ addonsError }}</span>
        <el-button :icon="Refresh" @click="loadAddons">重试</el-button>
      </div>
      <div v-else-if="addons.length === 0" class="content-state">
        <span>暂无可购买的增量包</span>
      </div>
      <div v-else class="addon-grid">
        <div v-for="addon in addons" :key="addon.id" class="content-card addon-item">
          <div class="addon-head">
            <span class="addon-icon"><el-icon><Coin /></el-icon></span>
            <div class="addon-meta">
              <p class="addon-name">{{ addon.name }}</p>
              <p class="content-muted">
                {{ addon.addon_type === 'points' ? '永久有效' : '付费套餐期间有效' }}
              </p>
            </div>
          </div>
          <p class="addon-quota">
            <strong>{{ addon.quota_amount.toLocaleString() }}</strong>
            <span class="content-muted">{{ ADDON_UNIT[addon.addon_type] ?? addon.unit_label }} / 份</span>
          </p>
          <div class="addon-foot">
            <span class="addon-price content-mono">{{ formatCents(addon.price_cents) }} / 份</span>
            <el-button type="primary" size="small" :icon="ShoppingCart" @click="openAddonPurchase(addon)">
              购买
            </el-button>
          </div>
        </div>
      </div>
    </div>

    <div class="card orders-card">
      <div class="section-head">
        <div>
          <h2 class="content-section-title">订单历史</h2>
          <p class="content-muted">查看历史订单、支付状态与开票进度</p>
        </div>
        <el-button size="small" :icon="Refresh" :loading="ordersLoading" @click="loadOrders">刷新</el-button>
      </div>

      <div v-if="ordersLoading" class="content-state">
        <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
        <span>加载中…</span>
      </div>
      <div v-else-if="ordersError" class="content-state is-error">
        <span>{{ ordersError }}</span>
        <el-button :icon="Refresh" @click="loadOrders">重试</el-button>
      </div>
      <div v-else-if="orders.length === 0" class="content-state">
        <span>暂无订单</span>
      </div>
      <el-table v-else :data="orders" row-key="order_no" class="orders-table">
        <el-table-column label="订单号" min-width="180">
          <template #default="{ row }">
            <span class="content-mono order-no">{{ row.order_no }}</span>
          </template>
        </el-table-column>
        <el-table-column label="套餐 / 类型" min-width="140">
          <template #default="{ row }">
            {{ row.plan_slug || row.addon_slug || row.description || '—' }}
          </template>
        </el-table-column>
        <el-table-column label="金额" width="110">
          <template #default="{ row }">
            <span class="content-mono">{{ formatCents(row.amount_cents) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="支付方式" width="110">
          <template #default="{ row }">
            {{ PAY_METHOD_LABEL[row.pay_method] ?? row.pay_method }}
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <span class="content-badge" :class="statusTone(row.status)">{{ STATUS_LABEL[row.status as OrderStatus] ?? row.status }}</span>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" min-width="160">
          <template #default="{ row }">
            <span class="content-muted">{{ formatDate(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" min-width="260" align="right">
          <template #default="{ row }">
            <div class="order-actions">
              <template v-if="row.pay_method === 'transfer' && row.status === 'pending'">
                <el-button size="small" @click="openTransferDialog(row)">提交核销</el-button>
                <el-button size="small" type="danger" plain @click="handleCancel(row)">取消</el-button>
                <span v-if="row.remark" class="reject-text">驳回：{{ row.remark }}</span>
              </template>
              <template v-else-if="row.status === 'reviewing'">
                <el-button size="small" @click="openTransferDialog(row)">补充凭证</el-button>
                <el-button size="small" type="danger" plain @click="handleCancel(row)">取消</el-button>
              </template>
              <template v-else-if="row.pay_method !== 'transfer' && row.status === 'pending'">
                <el-button size="small" @click="continuePay(row)">继续支付</el-button>
                <el-button size="small" type="danger" plain @click="handleCancel(row)">取消</el-button>
              </template>
              <template v-else-if="row.status === 'paid'">
                <template v-if="!invoiceMap[row.order_no] || invoiceMap[row.order_no].status === 'rejected' || invoiceMap[row.order_no].status === 'voided'">
                  <el-button size="small" @click="openInvoiceDialog(row)">
                    {{ invoiceMap[row.order_no]?.status === 'rejected' ? '重新申请' : '申请开票' }}
                  </el-button>
                  <span v-if="invoiceMap[row.order_no]?.status === 'rejected' && invoiceMap[row.order_no].reject_reason" class="reject-text">
                    驳回：{{ invoiceMap[row.order_no].reject_reason }}
                  </span>
                </template>
                <span v-else-if="invoiceMap[row.order_no].status === 'pending'" class="content-muted">开票中</span>
                <template v-else>
                  <el-button
                    size="small"
                    :disabled="!invoiceMap[row.order_no].invoice_file_url"
                    @click="openInvoiceFile(invoiceMap[row.order_no].invoice_file_url)"
                  >
                    下载发票
                  </el-button>
                  <span v-if="invoiceMap[row.order_no].invoice_no" class="content-muted invoice-no">
                    发票号：{{ invoiceMap[row.order_no].invoice_no }}
                  </span>
                </template>
              </template>
            </div>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <BillingCheckoutDialog
      v-model="checkoutOpen"
      :plan="checkoutPlan"
      :period="checkoutPeriod"
      @paid="onCheckoutPaid"
    />

    <el-dialog v-model="addonDialogOpen" title="购买增量包" width="480px">
      <div v-if="purchaseAddon" class="dialog-body">
        <p class="dialog-title">{{ purchaseAddon.name }}</p>
        <p class="content-muted">
          {{ purchaseAddon.quota_amount.toLocaleString() }} {{ ADDON_UNIT[purchaseAddon.addon_type] ?? purchaseAddon.unit_label }} / 份 ·
          单价 {{ formatCents(purchaseAddon.price_cents) }}
        </p>
        <el-form label-position="top">
          <el-form-item label="购买数量">
            <el-input-number v-model="addonQty" :min="1" :max="99" />
          </el-form-item>
          <el-form-item label="支付方式">
            <el-radio-group v-model="addonPayMethod">
              <el-radio value="alipay">支付宝</el-radio>
              <el-radio value="wechat">微信</el-radio>
              <el-radio value="transfer">银行转账</el-radio>
            </el-radio-group>
          </el-form-item>
        </el-form>
        <p class="dialog-total">应付：{{ formatCents(purchaseAddon.price_cents * addonQty) }}</p>
        <el-alert v-if="addonError" type="error" :closable="false" show-icon :title="addonError" />
        <div v-if="addonOrder" class="order-result">
          <p class="content-mono">订单号：{{ addonOrder.order_no }}</p>
          <img v-if="addonOrder.qrcode_url" :src="addonOrder.qrcode_url" alt="支付二维码" class="qr-img" />
          <p class="content-muted">请完成支付，支付成功后额度自动到账</p>
        </div>
      </div>
      <template #footer>
        <el-button @click="addonDialogOpen = false">关闭</el-button>
        <el-button
          v-if="!addonOrder"
          type="primary"
          :loading="addonCreating"
          @click="handleAddonOrder"
        >
          去支付
        </el-button>
        <el-button
          v-else
          type="primary"
          @click="addonDialogOpen = false; loadSubscription(); loadOrders()"
        >
          完成
        </el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="transferDialogOpen" title="提交转账核销" width="520px">
      <div class="dialog-body">
        <p v-if="transferOrder" class="content-muted">订单号：{{ transferOrder.order_no }}</p>
        <div v-if="transferConfig" class="transfer-info">
          <p><span>公司名称：</span>{{ transferConfig.company_name }}</p>
          <p><span>开户名：</span>{{ transferConfig.account_name }}</p>
          <p><span>开户行：</span>{{ transferConfig.bank_name }} {{ transferConfig.bank_branch }}</p>
          <p><span>账号：</span><code class="content-mono">{{ transferConfig.account_number }}</code></p>
          <p v-if="transferConfig.remark_tip" class="content-muted">{{ transferConfig.remark_tip }}</p>
        </div>
        <el-form label-position="top">
          <el-form-item label="转账备注 / 回单号">
            <el-input v-model="transferRemark" placeholder="选填，便于财务核对" maxlength="255" />
          </el-form-item>
          <el-form-item label="转账凭证">
            <div class="voucher-row">
              <img v-if="transferVoucherUrl" :src="transferVoucherUrl" alt="" class="voucher-img" />
              <label class="upload-btn">
                <input type="file" accept="image/*" class="hidden-input" :disabled="transferUploading" @change="handleVoucherUpload" />
                <el-icon><Upload /></el-icon>
                {{ transferUploading ? '上传中…' : transferVoucherUrl ? '更换凭证' : '上传凭证' }}
              </label>
            </div>
          </el-form-item>
        </el-form>
        <el-alert v-if="transferError" type="error" :closable="false" show-icon :title="transferError" />
      </div>
      <template #footer>
        <el-button @click="transferDialogOpen = false">取消</el-button>
        <el-button type="primary" :loading="transferSubmitting" @click="handleTransferSubmit">提交核销</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="invoiceDialogOpen" title="申请开票" width="560px">
      <div class="dialog-body">
        <p v-if="invoiceOrder" class="content-muted">
          订单号：{{ invoiceOrder.order_no }} · 金额 {{ formatCents(invoiceOrder.amount_cents) }}
        </p>
        <el-form label-position="top">
          <el-form-item label="抬头类型">
            <el-radio-group v-model="invoiceForm.title_type">
              <el-radio value="personal">个人</el-radio>
              <el-radio value="company">企业</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item label="发票抬头" required>
            <el-input v-model="invoiceForm.title" placeholder="请输入发票抬头" />
          </el-form-item>
          <el-form-item v-if="invoiceForm.title_type === 'company'" label="税号" required>
            <el-input v-model="invoiceForm.tax_no" placeholder="请输入纳税人识别号" />
          </el-form-item>
          <el-form-item label="发票类型">
            <el-radio-group v-model="invoiceForm.invoice_kind">
              <el-radio value="normal">普通发票</el-radio>
              <el-radio value="special">专用发票</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item label="接收邮箱">
            <el-input v-model="invoiceForm.email" placeholder="用于接收电子发票" />
          </el-form-item>
          <template v-if="invoiceForm.title_type === 'company'">
            <el-form-item label="注册地址">
              <el-input v-model="invoiceForm.reg_address" />
            </el-form-item>
            <el-form-item label="注册电话">
              <el-input v-model="invoiceForm.reg_phone" />
            </el-form-item>
            <el-form-item label="开户行">
              <el-input v-model="invoiceForm.bank_name" />
            </el-form-item>
            <el-form-item label="银行账号">
              <el-input v-model="invoiceForm.bank_account" />
            </el-form-item>
          </template>
        </el-form>
        <el-alert v-if="invoiceError" type="error" :closable="false" show-icon :title="invoiceError" />
      </div>
      <template #footer>
        <el-button @click="invoiceDialogOpen = false">取消</el-button>
        <el-button type="primary" :loading="invoiceSubmitting" @click="handleInvoiceApply">提交申请</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.plan-card,
.addon-card,
.orders-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  padding: var(--space-5);
}

.plan-head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-4);
}

.plan-main {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
}

.plan-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  color: var(--primary-deep);
  font-size: 22px;
  background: var(--primary-soft);
  border-radius: var(--radius-sm);
}

.plan-eyebrow {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  letter-spacing: 0.06em;
  text-transform: uppercase;
}

.plan-name {
  margin: 2px 0;
  color: var(--text);
  font-size: var(--font-size-xl);
  font-weight: var(--font-weight-semibold);
}

.plan-expire {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 2px;
}

.expire-text {
  color: var(--text);
  font-size: var(--font-size-sm);
}

.quota-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-3);
}

.quota-item {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-3);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.quota-head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: var(--space-2);
}

.quota-label {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.quota-text {
  color: var(--text);
  font-size: var(--font-size-xs);
}

.quota-bar {
  height: 6px;
  overflow: hidden;
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

.quota-fill {
  height: 100%;
  background: var(--primary);
  border-radius: var(--radius-pill);
}

.feature-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.section-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-3);
}

.addon-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-4);
}

.addon-item {
  gap: var(--space-3);
  padding: var(--space-4);
}

.addon-head {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.addon-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 40px;
  height: 40px;
  color: var(--amber-deep);
  font-size: 18px;
  background: var(--amber-soft);
  border-radius: var(--radius-sm);
}

.addon-meta {
  min-width: 0;
}

.addon-name {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.addon-quota {
  display: flex;
  align-items: baseline;
  gap: var(--space-2);
  margin: 0;
}

.addon-quota strong {
  color: var(--text);
  font-size: var(--font-size-xl);
}

.addon-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-top: var(--space-3);
  border-top: 1px solid var(--line-2);
}

.addon-price {
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.order-no {
  font-size: var(--font-size-2xs);
}

.order-actions {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: var(--space-1);
}

.order-actions :deep(.el-button + .el-button) {
  margin-left: 0;
}

.reject-text {
  color: var(--red);
  font-size: var(--font-size-2xs);
}

.invoice-no {
  font-size: var(--font-size-2xs);
}

.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.dialog-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.dialog-total {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.order-result {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-3);
  text-align: center;
  background: var(--panel-2);
  border-radius: var(--radius-sm);
}

.order-result p {
  margin: 0;
}

.qr-img {
  width: 180px;
  height: 180px;
  object-fit: contain;
  background: var(--panel);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.transfer-info {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  padding: var(--space-3);
  font-size: var(--font-size-xs);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.transfer-info p {
  margin: 0;
  color: var(--text-2);
}

.transfer-info span {
  color: var(--muted);
}

.voucher-row {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.voucher-img {
  width: 72px;
  height: 72px;
  object-fit: cover;
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.upload-btn {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  padding: 8px 14px;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-btn);
  cursor: pointer;
}

.hidden-input {
  display: none;
}

@media (max-width: 1000px) {
  .quota-grid,
  .addon-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 640px) {
  .quota-grid,
  .addon-grid {
    grid-template-columns: 1fr;
  }
}
</style>
