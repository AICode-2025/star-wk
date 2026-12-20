<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import {
  createPaymentConfig,
  getPaymentConfig,
  listPaymentConfigs,
  testPaymentConfig,
  updatePaymentConfig,
} from '@/api/paymentConfigs'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  PaymentConfig,
  PaymentConfigCreateRequest,
  PaymentConfigListQuery,
  PaymentConfigTestResult,
  PaymentConfigUpdateRequest,
  PaymentMode,
  PaymentPlatform,
  PaymentProvider,
  PaymentScene,
} from '@/types'
import {
  PAYMENT_MODE_OPTIONS,
  PAYMENT_PLATFORM_OPTIONS,
  PAYMENT_PROVIDER_OPTIONS,
  PAYMENT_SCENE_OPTIONS,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

const userStore = useUserStore()
/** 契约：支付配置 x-permission=setting.payment（仅超管） */
const canManage = computed(() => userStore.hasPermission('setting.payment'))



const filters = reactive({
  provider: '' as PaymentProvider | '',
  scene: '' as PaymentScene | '',
  page: 1,
  pageSize: 20,
})

function maskText(value: string | undefined, has: boolean | undefined): string {
  if (value) return value
  return has ? '已配置（不显示明文）' : '未配置'
}

function platformText(platforms: PaymentPlatform[] | undefined): string {
  if (!platforms || !platforms.length) return '—'
  return platforms.map((item) => optionLabel(PAYMENT_PLATFORM_OPTIONS, item)).join('、')
}

/** 启用的渠道/场景组合（app_* 预留） */
const WECHAT_SCENES: PaymentScene[] = ['mp_weixin_jsapi', 'h5_weixin_jsapi', 'h5_weixin_mweb']
const ALIPAY_SCENES: PaymentScene[] = ['h5_alipay_wap']

function scenesForProvider(provider: PaymentProvider): PaymentScene[] {
  if (provider === 'wechat') return WECHAT_SCENES
  if (provider === 'alipay') return ALIPAY_SCENES
  return []
}

function defaultPlatformsForScene(scene: PaymentScene): PaymentPlatform[] {
  return scene === 'mp_weixin_jsapi' ? ['mp-weixin'] : ['h5']
}

const {
  loading,
  error,
  list: configs,
  total,
  tableEmptyText,
  load: loadConfigs,
  retry: retryList,
} = useListState(
  (query: PaymentConfigListQuery) => listPaymentConfigs(query),
  { emptyText: '暂无支付配置', errorFallback: '加载支付配置失败' },
)

function buildQuery(page = filters.page): PaymentConfigListQuery {
  return {
    page,
    page_size: filters.pageSize,
    provider: filters.provider || undefined,
    scene: filters.scene || undefined,
  }
}

function fetchList(): Promise<void> {
  return loadConfigs(buildQuery())
}

function applyFilters(): void {
  const query = buildQuery(1)
  filters.page = 1
  void loadConfigs(query)
}

function resetFilters(): void {
  filters.provider = ''
  filters.scene = ''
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

// ===== 详情抽屉（脱敏） =====
const drawerVisible = ref(false)
const detailLoading = ref(false)
const detailError = ref('')
const detail = ref<PaymentConfig | null>(null)

async function fetchDetail(configId: number): Promise<void> {
  detailLoading.value = true
  detailError.value = ''
  try {
    detail.value = await getPaymentConfig(configId)
  } catch (error) {
    detailError.value = apiErrorText(error, '支付配置详情加载失败')
  } finally {
    detailLoading.value = false
  }
}

function openDetail(row: PaymentConfig): void {
  detail.value = null
  drawerVisible.value = true
  void fetchDetail(row.config_id)
}

// ===== 新建 =====
const createVisible = ref(false)
const createSubmitting = ref(false)
const createError = ref('')
const createFieldErrors = ref<FieldErrors>({})
const createForm = reactive({
  provider: 'wechat' as PaymentProvider,
  scene: 'mp_weixin_jsapi' as PaymentScene,
  mchId: '',
  appId: '',
  apiV3Key: '',
  privateKeyPem: '',
  certPem: '',
  certSerial: '',
  alipayPublicKeyPem: '',
  notifyUrl: '',
  returnUrl: '',
  enabledPlatforms: ['mp-weixin'] as PaymentPlatform[],
  mode: 'sandbox' as PaymentMode,
  isEnabled: true,
  confirm: false,
})

const createIsAlipay = computed(() => createForm.provider === 'alipay')

const createSceneOptions = computed(() =>
  PAYMENT_SCENE_OPTIONS.map((item) => ({
    ...item,
    disabled: !scenesForProvider(createForm.provider).includes(item.value),
  })),
)

const createNotifyPlaceholder = computed(() =>
  createIsAlipay.value
    ? 'https://<域名>/api/payments/alipay/notify'
    : 'https://<域名>/api/payments/wechat/notify',
)

function handleCreateProviderChange(): void {
  const allowed = scenesForProvider(createForm.provider)
  if (!allowed.includes(createForm.scene)) {
    createForm.scene = allowed[0]
  }
  createForm.enabledPlatforms = defaultPlatformsForScene(createForm.scene)
}

function handleCreateSceneChange(): void {
  createForm.enabledPlatforms = defaultPlatformsForScene(createForm.scene)
}

function resetCreateForm(): void {
  createForm.provider = 'wechat'
  createForm.scene = 'mp_weixin_jsapi'
  createForm.mchId = ''
  createForm.appId = ''
  createForm.apiV3Key = ''
  createForm.privateKeyPem = ''
  createForm.certPem = ''
  createForm.certSerial = ''
  createForm.alipayPublicKeyPem = ''
  createForm.notifyUrl = ''
  createForm.returnUrl = ''
  createForm.enabledPlatforms = ['mp-weixin']
  createForm.mode = 'sandbox'
  createForm.isEnabled = true
  createForm.confirm = false
  createError.value = ''
  createFieldErrors.value = {}
}

function openCreate(): void {
  resetCreateForm()
  createVisible.value = true
}

async function handleCreateSubmit(): Promise<void> {
  if (createSubmitting.value) return
  createError.value = ''
  createFieldErrors.value = {}
  const localErrors: FieldErrors = {}
  const isWechat = createForm.provider === 'wechat'
  const isAlipay = createForm.provider === 'alipay'
  if (!scenesForProvider(createForm.provider).includes(createForm.scene)) {
    localErrors.scene = ['请选择与支付渠道匹配且已启用的场景']
  }
  if (!createForm.appId.trim()) {
    localErrors.app_id = [isAlipay ? '请输入支付宝应用 APPID' : '请输入 AppID']
  }
  if (!createForm.privateKeyPem.trim()) {
    localErrors.private_key_pem = [isAlipay ? '请粘贴应用私钥 PEM' : '请粘贴商户私钥 PEM']
  }
  if (isWechat) {
    if (!createForm.mchId.trim()) localErrors.mch_id = ['请输入商户号']
    if (!createForm.apiV3Key) localErrors.api_v3_key = ['请输入 API v3 Key']
    else if (createForm.apiV3Key.length < 32 || createForm.apiV3Key.length > 64) {
      localErrors.api_v3_key = ['API v3 Key 长度须为 32–64']
    }
    if (!createForm.certPem.trim()) localErrors.cert_pem = ['请粘贴商户证书 PEM']
    if (!createForm.certSerial.trim()) localErrors.cert_serial = ['请输入证书序列号']
  }
  if (isAlipay && !createForm.alipayPublicKeyPem.trim()) {
    localErrors.alipay_public_key_pem = ['请粘贴支付宝公钥 PEM']
  }
  if (!createForm.notifyUrl.trim()) localErrors.notify_url = ['请输入回调地址']
  if (!createForm.confirm) localErrors.confirm = ['请勾选二次确认项']
  if (Object.keys(localErrors).length) {
    createFieldErrors.value = localErrors
    return
  }
  const payload: PaymentConfigCreateRequest = {
    provider: createForm.provider,
    scene: createForm.scene,
    app_id: createForm.appId.trim(),
    private_key_pem: createForm.privateKeyPem.trim(),
    notify_url: createForm.notifyUrl.trim(),
    enabled_platforms: createForm.enabledPlatforms,
    mode: createForm.mode,
    is_enabled: createForm.isEnabled,
    confirm: true,
  }
  if (isWechat) {
    payload.mch_id = createForm.mchId.trim()
    payload.api_v3_key = createForm.apiV3Key
    payload.cert_pem = createForm.certPem.trim()
    payload.cert_serial = createForm.certSerial.trim()
  }
  if (isAlipay) {
    payload.alipay_public_key_pem = createForm.alipayPublicKeyPem.trim()
  }
  if (createForm.returnUrl.trim()) payload.return_url = createForm.returnUrl.trim()

  createSubmitting.value = true
  try {
    const saved = await createPaymentConfig(payload)
    resetCreateForm()
    createVisible.value = false
    ElMessage.success('支付配置已创建：凭据已写入 Vault，仅展示掩码与 secret_ref')
    detail.value = saved
    drawerVisible.value = true
    await fetchList()
  } catch (error) {
    createError.value = apiErrorText(error, '创建失败')
    createFieldErrors.value = extractFieldErrors(error)
  } finally {
    createSubmitting.value = false
  }
}

// ===== 编辑 =====
const editVisible = ref(false)
const editSubmitting = ref(false)
const editError = ref('')
const editFieldErrors = ref<FieldErrors>({})
const editTarget = ref<PaymentConfig | null>(null)
const editIsAlipay = computed(() => editTarget.value?.provider === 'alipay')
const editForm = reactive({
  mchId: '',
  appId: '',
  apiV3Key: '',
  privateKeyPem: '',
  certPem: '',
  certSerial: '',
  alipayPublicKeyPem: '',
  notifyUrl: '',
  returnUrl: '',
  enabledPlatforms: [] as PaymentPlatform[],
  mode: 'sandbox' as PaymentMode,
  isEnabled: true,
  confirm: false,
})

function openEdit(row: PaymentConfig): void {
  editTarget.value = row
  editForm.mchId = ''
  editForm.appId = row.app_id ?? ''
  editForm.apiV3Key = ''
  editForm.privateKeyPem = ''
  editForm.certPem = ''
  editForm.certSerial = row.cert_serial ?? ''
  editForm.alipayPublicKeyPem = ''
  editForm.notifyUrl = row.notify_url ?? ''
  editForm.returnUrl = row.return_url ?? ''
  editForm.enabledPlatforms = [...(row.enabled_platforms ?? [])]
  editForm.mode = row.mode ?? 'sandbox'
  editForm.isEnabled = row.is_enabled ?? true
  editForm.confirm = false
  editError.value = ''
  editFieldErrors.value = {}
  editVisible.value = true
}

async function handleEditSubmit(): Promise<void> {
  if (!editTarget.value || editSubmitting.value) return
  editError.value = ''
  editFieldErrors.value = {}
  if (!editForm.confirm) {
    editFieldErrors.value = { confirm: ['请勾选二次确认项'] }
    return
  }
  const row = editTarget.value
  const payload: PaymentConfigUpdateRequest = { confirm: true }
  let changed = false
  if (editForm.mchId.trim()) {
    payload.mch_id = editForm.mchId.trim()
    changed = true
  }
  if (editForm.appId.trim() !== (row.app_id ?? '')) {
    payload.app_id = editForm.appId.trim()
    changed = true
  }
  if (editForm.certSerial.trim() !== (row.cert_serial ?? '')) {
    payload.cert_serial = editForm.certSerial.trim()
    changed = true
  }
  if (editForm.notifyUrl.trim() !== (row.notify_url ?? '')) {
    payload.notify_url = editForm.notifyUrl.trim()
    changed = true
  }
  if (editForm.returnUrl.trim() !== (row.return_url ?? '')) {
    payload.return_url = editForm.returnUrl.trim() || null
    changed = true
  }
  const platformsChanged =
    [...editForm.enabledPlatforms].sort().join(',') !==
    [...(row.enabled_platforms ?? [])].sort().join(',')
  if (platformsChanged) {
    payload.enabled_platforms = editForm.enabledPlatforms
    changed = true
  }
  if (editForm.mode !== (row.mode ?? 'sandbox')) {
    payload.mode = editForm.mode
    changed = true
  }
  if (editForm.isEnabled !== (row.is_enabled ?? true)) {
    payload.is_enabled = editForm.isEnabled
    changed = true
  }
  if (editForm.apiV3Key) {
    if (editForm.apiV3Key.length < 32 || editForm.apiV3Key.length > 64) {
      editFieldErrors.value = { api_v3_key: ['API v3 Key 长度须为 32–64'] }
      return
    }
    payload.api_v3_key = editForm.apiV3Key
    changed = true
  }
  if (editForm.privateKeyPem.trim()) {
    payload.private_key_pem = editForm.privateKeyPem.trim()
    changed = true
  }
  if (editForm.certPem.trim()) {
    payload.cert_pem = editForm.certPem.trim()
    changed = true
  }
  if (editForm.alipayPublicKeyPem.trim()) {
    payload.alipay_public_key_pem = editForm.alipayPublicKeyPem.trim()
    changed = true
  }
  if (!changed) {
    editError.value = '未检测到字段变更（只写凭据留空表示保持原值）'
    return
  }

  editSubmitting.value = true
  try {
    const saved = await updatePaymentConfig(row.config_id, payload)
    editForm.apiV3Key = ''
    editForm.privateKeyPem = ''
    editForm.certPem = ''
    editForm.alipayPublicKeyPem = ''
    editVisible.value = false
    ElMessage.success('支付配置已更新：凭据已写入 Vault，仅展示掩码与 secret_ref')
    detail.value = saved
    drawerVisible.value = true
    await fetchList()
  } catch (error) {
    editError.value = apiErrorText(error, '更新失败')
    editFieldErrors.value = extractFieldErrors(error)
  } finally {
    editSubmitting.value = false
  }
}

// ===== 连通性测试 =====
const testingId = ref<number | null>(null)
const testVisible = ref(false)
const testResult = ref<PaymentConfigTestResult | null>(null)
const testConfigId = ref<number | null>(null)

async function handleTest(row: PaymentConfig): Promise<void> {
  if (testingId.value !== null) return
  testingId.value = row.config_id
  try {
    const result = await testPaymentConfig(row.config_id)
    testResult.value = result
    testConfigId.value = row.config_id
    testVisible.value = true
    await fetchList()
  } catch {
    // 错误提示由请求层统一处理（409/422 等）
  } finally {
    testingId.value = null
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
        <h1>支付配置</h1>
        <p class="sub">
          仅超管（setting.payment）可见/可编辑 · api_v3_key / 私钥 / 证书只写不读，写入 Vault 后仅展示掩码与 secret_ref
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
        <el-button v-if="canManage" type="primary" :icon="Plus" @click="openCreate">新建配置</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-select v-model="filters.provider" class="filter-select" placeholder="支付渠道" clearable @change="applyFilters">
          <el-option
            v-for="item in PAYMENT_PROVIDER_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.scene" class="scene-select" placeholder="支付场景" clearable @change="applyFilters">
          <el-option
            v-for="item in PAYMENT_SCENE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" :icon="Search" @click="applyFilters">查询</el-button>
        <el-button @click="resetFilters">重置</el-button>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table v-loading="loading" :data="configs" row-key="config_id" :empty-text="tableEmptyText">
        <el-table-column label="ID" width="70">
          <template #default="{ row }"><span class="mono">{{ row.config_id }}</span></template>
        </el-table-column>
        <el-table-column label="渠道 / 场景" min-width="170">
          <template #default="{ row }">
            <div>{{ optionLabel(PAYMENT_PROVIDER_OPTIONS, row.provider) }}</div>
            <div class="sub-line">{{ optionLabel(PAYMENT_SCENE_OPTIONS, row.scene) }}</div>
          </template>
        </el-table-column>
        <el-table-column label="商户号 / AppID" min-width="160">
          <template #default="{ row }">
            <div class="mono">{{ row.mch_id_masked || '—' }}</div>
            <div class="sub-line mono">{{ row.app_id || '—' }}</div>
          </template>
        </el-table-column>
        <el-table-column label="API v3 Key" min-width="130">
          <template #default="{ row }">
            <span class="mono">{{ maskText(row.api_v3_key_masked, row.has_api_v3_key) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="私钥 / 证书 / 公钥" min-width="170">
          <template #default="{ row }">
            <div class="mono">{{ maskText(row.private_key_masked, row.has_private_key) }}</div>
            <div v-if="row.cert_masked || row.has_cert" class="sub-line mono">
              {{ maskText(row.cert_masked, row.has_cert) }}
            </div>
            <div v-if="row.cert_serial" class="sub-line mono">SN {{ row.cert_serial }}</div>
            <div
              v-if="row.alipay_public_key_masked || row.has_alipay_public_key"
              class="sub-line mono"
            >
              公钥 {{ maskText(row.alipay_public_key_masked, row.has_alipay_public_key) }}
            </div>
          </template>
        </el-table-column>
        <el-table-column label="模式 / 启用" width="120">
          <template #default="{ row }">
            <el-tag :type="row.mode === 'production' ? 'danger' : 'info'" size="small" effect="light">
              {{ optionLabel(PAYMENT_MODE_OPTIONS, row.mode) }}
            </el-tag>
            <el-tag
              class="tag-gap"
              :type="row.is_enabled ? 'success' : 'info'"
              size="small"
              effect="light"
            >
              {{ row.is_enabled ? '启用' : '停用' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="启用端" width="120">
          <template #default="{ row }">
            <span>{{ platformText(row.enabled_platforms) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="最近测试" width="130">
          <template #default="{ row }">
            <el-tag
              v-if="row.last_test_result"
              :type="row.last_test_result.success ? 'success' : 'danger'"
              size="small"
              effect="light"
            >
              {{ row.last_test_result.success ? '通过' : '失败' }}
            </el-tag>
            <span v-else class="muted">未测试</span>
            <div class="sub-line mono">{{ formatDateTime(row.last_test_at) }}</div>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="openDetail(row)">详情</el-button>
              <el-button v-if="canManage" link type="primary" size="small" @click="openEdit(row)">编辑</el-button>
              <el-button
                v-if="canManage"
                link
                type="warning"
                size="small"
                :loading="testingId === row.config_id"
                @click="handleTest(row)"
              >
                测试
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

    <el-drawer v-model="drawerVisible" title="支付配置详情（脱敏）" size="620px" destroy-on-close>
      <div v-loading="detailLoading" class="drawer-body">
        <el-alert v-if="detailError" :title="detailError" type="error" show-icon :closable="false" />
        <template v-if="detail">
          <el-alert
            title="密钥/证书/公钥只写不读：以下仅展示掩码、has_* 标记与 Vault secret_ref，不回显任何明文。"
            type="info"
            show-icon
            :closable="false"
          />
          <el-descriptions :column="2" border size="small">
            <el-descriptions-item label="配置 ID">
              <span class="mono">#{{ detail.config_id }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="渠道 / 场景">
              {{ optionLabel(PAYMENT_PROVIDER_OPTIONS, detail.provider) }} /
              {{ optionLabel(PAYMENT_SCENE_OPTIONS, detail.scene) }}
            </el-descriptions-item>
            <el-descriptions-item label="商户号（掩码）">
              <span class="mono">{{ detail.mch_id_masked || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="AppID">
              <span class="mono">{{ detail.app_id || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="API v3 Key">
              <span class="mono">{{ detail.api_v3_key_masked || '—' }}</span>
              <span class="muted">（has_api_v3_key={{ detail.has_api_v3_key ?? false }}）</span>
            </el-descriptions-item>
            <el-descriptions-item label="商户私钥">
              <span class="mono">{{ detail.private_key_masked || '—' }}</span>
              <span class="muted">（has_private_key={{ detail.has_private_key ?? false }}）</span>
            </el-descriptions-item>
            <el-descriptions-item label="商户证书">
              <span class="mono">{{ detail.cert_masked || '—' }}</span>
              <span class="muted">（has_cert={{ detail.has_cert ?? false }}）</span>
            </el-descriptions-item>
            <el-descriptions-item label="证书序列号">
              <span class="mono">{{ detail.cert_serial || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="支付宝公钥">
              <span class="mono">{{ detail.alipay_public_key_masked || '—' }}</span>
              <span class="muted">（has_alipay_public_key={{ detail.has_alipay_public_key ?? false }}）</span>
            </el-descriptions-item>
            <el-descriptions-item label="Vault secret_ref" :span="2">
              <span class="mono">{{ detail.secret_ref || '—（仅引用，响应不含明文）' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="回调地址" :span="2">
              <span class="mono">{{ detail.notify_url || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="跳回地址" :span="2">
              <span class="mono">{{ detail.return_url || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="模式">
              {{ optionLabel(PAYMENT_MODE_OPTIONS, detail.mode) }}
            </el-descriptions-item>
            <el-descriptions-item label="启用状态">
              {{ detail.is_enabled ? '启用' : '停用' }}
            </el-descriptions-item>
            <el-descriptions-item label="启用端" :span="2">
              {{ platformText(detail.enabled_platforms) }}
            </el-descriptions-item>
            <el-descriptions-item label="最近测试时间">
              <span class="mono">{{ formatDateTime(detail.last_test_at) }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="更新时间">
              <span class="mono">{{ formatDateTime(detail.updated_at) }}</span>
            </el-descriptions-item>
          </el-descriptions>

          <template v-if="detail.last_test_result">
            <div class="section-title">最近连通性测试结果</div>
            <el-alert
              :title="`${detail.last_test_result.success ? '通过' : '失败'} · ${detail.last_test_result.message || '无摘要'}`"
              :type="detail.last_test_result.success ? 'success' : 'error'"
              show-icon
              :closable="false"
            />
          </template>
        </template>
      </div>
    </el-drawer>

    <el-dialog v-model="createVisible" title="新建支付配置" width="640px" destroy-on-close>
      <div class="dialog-body">
        <el-alert
          v-if="createError"
          :title="createError"
          type="error"
          show-icon
          :closable="false"
        />
        <el-alert
          title="凭据（API v3 Key / 私钥 / 证书 / 支付宝公钥）只写不读：保存后只返回掩码、has_* 与 Vault secret_ref。"
          type="info"
          show-icon
          :closable="false"
        />
        <el-form label-position="top" @submit.prevent>
          <div class="form-grid">
            <el-form-item label="支付渠道" required :error="fieldErrorText(createFieldErrors, 'provider')">
              <el-select
                v-model="createForm.provider"
                class="full-width"
                @change="handleCreateProviderChange"
              >
                <el-option label="微信支付" value="wechat" />
                <el-option label="支付宝" value="alipay" />
              </el-select>
            </el-form-item>
            <el-form-item label="支付场景" required :error="fieldErrorText(createFieldErrors, 'scene')">
              <el-select
                v-model="createForm.scene"
                class="full-width"
                @change="handleCreateSceneChange"
              >
                <el-option
                  v-for="item in createSceneOptions"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                  :disabled="item.disabled"
                />
              </el-select>
            </el-form-item>
            <el-form-item
              v-if="!createIsAlipay"
              label="微信支付商户号"
              required
              :error="fieldErrorText(createFieldErrors, 'mch_id')"
            >
              <el-input v-model="createForm.mchId" maxlength="32" placeholder="mch_id" />
            </el-form-item>
            <el-form-item
              :label="createIsAlipay ? '支付宝应用 APPID' : '微信 AppID（小程序/服务号）'"
              required
              :error="fieldErrorText(createFieldErrors, 'app_id')"
            >
              <el-input
                v-model="createForm.appId"
                maxlength="64"
                :placeholder="createIsAlipay ? '支付宝应用 APPID' : 'wx...'"
              />
            </el-form-item>
          </div>
          <el-form-item
            v-if="!createIsAlipay"
            label="API v3 Key（只写）"
            required
            :error="fieldErrorText(createFieldErrors, 'api_v3_key')"
          >
            <el-input
              v-model="createForm.apiV3Key"
              type="password"
              show-password
              autocomplete="new-password"
              maxlength="64"
              placeholder="32–64 位；保存后不回显"
            />
          </el-form-item>
          <el-form-item
            :label="createIsAlipay ? '应用私钥 PEM（只写）' : '商户私钥 PEM（只写）'"
            required
            :error="fieldErrorText(createFieldErrors, 'private_key_pem')"
          >
            <el-input
              v-model="createForm.privateKeyPem"
              type="textarea"
              :rows="3"
              autocomplete="off"
              placeholder="-----BEGIN PRIVATE KEY-----；保存后仅显示掩码"
            />
          </el-form-item>
          <template v-if="createIsAlipay">
            <el-form-item
              label="支付宝公钥 PEM（只写）"
              required
              :error="fieldErrorText(createFieldErrors, 'alipay_public_key_pem')"
            >
              <el-input
                v-model="createForm.alipayPublicKeyPem"
                type="textarea"
                :rows="3"
                autocomplete="off"
                placeholder="-----BEGIN PUBLIC KEY-----；仅写入 Vault，保存后仅显示掩码"
              />
              <p class="form-hint">仅用于支付宝验签；任何响应与日志不回显明文。</p>
            </el-form-item>
          </template>
          <template v-else>
            <el-form-item label="商户证书 PEM（只写）" required :error="fieldErrorText(createFieldErrors, 'cert_pem')">
              <el-input
                v-model="createForm.certPem"
                type="textarea"
                :rows="3"
                autocomplete="off"
                placeholder="-----BEGIN CERTIFICATE-----；保存后仅显示掩码/摘要"
              />
            </el-form-item>
          </template>
          <div class="form-grid">
            <el-form-item
              v-if="!createIsAlipay"
              label="证书序列号"
              required
              :error="fieldErrorText(createFieldErrors, 'cert_serial')"
            >
              <el-input v-model="createForm.certSerial" maxlength="64" placeholder="非证书内容，可展示" />
            </el-form-item>
            <el-form-item label="运行模式" required :error="fieldErrorText(createFieldErrors, 'mode')">
              <el-select v-model="createForm.mode" class="full-width">
                <el-option
                  v-for="item in PAYMENT_MODE_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </el-form-item>
          </div>
          <el-form-item label="回调地址 notify_url" required :error="fieldErrorText(createFieldErrors, 'notify_url')">
            <el-input
              v-model="createForm.notifyUrl"
              maxlength="255"
              :placeholder="createNotifyPlaceholder"
            />
            <p class="form-hint">必须为 https 绝对地址（本地 sandbox 例外，见契约 P1B-21）。</p>
          </el-form-item>
          <el-form-item label="跳回地址 return_url" :error="fieldErrorText(createFieldErrors, 'return_url')">
            <el-input v-model="createForm.returnUrl" maxlength="255" placeholder="可选，小程序可为空" />
          </el-form-item>
          <el-form-item label="启用端" :error="fieldErrorText(createFieldErrors, 'enabled_platforms')">
            <el-checkbox-group v-model="createForm.enabledPlatforms">
              <el-checkbox value="mp-weixin" :disabled="createIsAlipay">微信小程序</el-checkbox>
              <el-checkbox value="h5">H5</el-checkbox>
            </el-checkbox-group>
          </el-form-item>
          <el-form-item label="启用状态" :error="fieldErrorText(createFieldErrors, 'is_enabled')">
            <el-switch v-model="createForm.isEnabled" active-text="启用" inactive-text="停用" />
          </el-form-item>
          <el-form-item :error="fieldErrorText(createFieldErrors, 'confirm')">
            <el-checkbox v-model="createForm.confirm">
              我已知晓并确认保存支付配置（写入 Vault 与审计，凭据不回显）
            </el-checkbox>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="createVisible = false">取消</el-button>
        <el-button type="primary" :loading="createSubmitting" @click="handleCreateSubmit">保存</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="editVisible" title="编辑支付配置" width="640px" destroy-on-close>
      <div v-if="editTarget" class="dialog-body">
        <el-alert v-if="editError" :title="editError" type="error" show-icon :closable="false" />
        <el-alert
          title="provider / scene 为不可变键；只写凭据留空表示保持原值，填写则替换 Vault 内密文；任何响应不回显明文。"
          type="info"
          show-icon
          :closable="false"
        />
        <div class="target-box">
          <p class="dialog-line">
            <span class="dialog-label">不可变键</span>
            <span>
              {{ optionLabel(PAYMENT_PROVIDER_OPTIONS, editTarget.provider) }} /
              {{ optionLabel(PAYMENT_SCENE_OPTIONS, editTarget.scene) }}
            </span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">当前掩码</span>
            <span class="mono">
              商户号 {{ editTarget.mch_id_masked || '—' }} · Key {{ editTarget.api_v3_key_masked || '—' }} ·
              私钥 {{ editTarget.private_key_masked || '—' }} · 证书 {{ editTarget.cert_masked || '—' }}
              <template v-if="editTarget.alipay_public_key_masked || editTarget.has_alipay_public_key">
                · 公钥
                {{ maskText(editTarget.alipay_public_key_masked, editTarget.has_alipay_public_key) }}
              </template>
            </span>
          </p>
        </div>
        <el-form label-position="top" @submit.prevent>
          <div class="form-grid">
            <el-form-item
              v-if="!editIsAlipay"
              label="商户号（留空保持原值）"
              :error="fieldErrorText(editFieldErrors, 'mch_id')"
            >
              <el-input v-model="editForm.mchId" maxlength="32" placeholder="留空保持原值" />
            </el-form-item>
            <el-form-item
              :label="editIsAlipay ? '支付宝应用 APPID' : '微信 AppID（小程序/服务号）'"
              :error="fieldErrorText(editFieldErrors, 'app_id')"
            >
              <el-input v-model="editForm.appId" maxlength="64" />
            </el-form-item>
            <el-form-item
              v-if="!editIsAlipay"
              label="证书序列号"
              :error="fieldErrorText(editFieldErrors, 'cert_serial')"
            >
              <el-input v-model="editForm.certSerial" maxlength="64" />
            </el-form-item>
            <el-form-item label="运行模式" :error="fieldErrorText(editFieldErrors, 'mode')">
              <el-select v-model="editForm.mode" class="full-width">
                <el-option
                  v-for="item in PAYMENT_MODE_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </el-form-item>
          </div>
          <el-form-item
            v-if="!editIsAlipay"
            label="API v3 Key（只写，留空保持原值）"
            :error="fieldErrorText(editFieldErrors, 'api_v3_key')"
          >
            <el-input
              v-model="editForm.apiV3Key"
              type="password"
              show-password
              autocomplete="new-password"
              maxlength="64"
              placeholder="留空保持原值；填写则替换"
            />
          </el-form-item>
          <el-form-item
            :label="editIsAlipay ? '应用私钥 PEM（只写，留空保持原值）' : '商户私钥 PEM（只写，留空保持原值）'"
            :error="fieldErrorText(editFieldErrors, 'private_key_pem')"
          >
            <el-input
              v-model="editForm.privateKeyPem"
              type="textarea"
              :rows="2"
              autocomplete="off"
              placeholder="留空保持原值；填写则替换"
            />
          </el-form-item>
          <el-form-item
            v-if="!editIsAlipay"
            label="商户证书 PEM（只写，留空保持原值）"
            :error="fieldErrorText(editFieldErrors, 'cert_pem')"
          >
            <el-input
              v-model="editForm.certPem"
              type="textarea"
              :rows="2"
              autocomplete="off"
              placeholder="留空保持原值；填写则替换"
            />
          </el-form-item>
          <el-form-item
            v-if="editIsAlipay"
            label="支付宝公钥 PEM（只写，留空保持原值）"
            :error="fieldErrorText(editFieldErrors, 'alipay_public_key_pem')"
          >
            <el-input
              v-model="editForm.alipayPublicKeyPem"
              type="textarea"
              :rows="2"
              autocomplete="off"
              placeholder="留空保持原值；填写则替换（仅写入 Vault，不回显明文）"
            />
          </el-form-item>
          <el-form-item label="回调地址 notify_url" :error="fieldErrorText(editFieldErrors, 'notify_url')">
            <el-input v-model="editForm.notifyUrl" maxlength="255" />
          </el-form-item>
          <el-form-item label="跳回地址 return_url" :error="fieldErrorText(editFieldErrors, 'return_url')">
            <el-input v-model="editForm.returnUrl" maxlength="255" placeholder="清空提交 null" />
          </el-form-item>
          <el-form-item label="启用端" :error="fieldErrorText(editFieldErrors, 'enabled_platforms')">
            <el-checkbox-group v-model="editForm.enabledPlatforms">
              <el-checkbox value="mp-weixin" :disabled="editIsAlipay">微信小程序</el-checkbox>
              <el-checkbox value="h5">H5</el-checkbox>
            </el-checkbox-group>
          </el-form-item>
          <el-form-item label="启用状态" :error="fieldErrorText(editFieldErrors, 'is_enabled')">
            <el-switch v-model="editForm.isEnabled" active-text="启用" inactive-text="停用" />
          </el-form-item>
          <el-form-item :error="fieldErrorText(editFieldErrors, 'confirm')">
            <el-checkbox v-model="editForm.confirm">我已知晓并确认更新支付配置（写审计）</el-checkbox>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="editVisible = false">取消</el-button>
        <el-button type="primary" :loading="editSubmitting" @click="handleEditSubmit">保存</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="testVisible" title="支付配置连通性测试结果" width="520px" destroy-on-close>
      <div v-if="testResult" class="dialog-body">
        <el-alert
          :title="testResult.success ? '连通性测试通过' : '连通性测试未通过'"
          :type="testResult.success ? 'success' : 'error'"
          show-icon
          :closable="false"
        />
        <div class="target-box">
          <p class="dialog-line">
            <span class="dialog-label">配置</span>
            <span class="mono">#{{ testConfigId }}</span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">时间</span>
            <span class="mono">{{ formatDateTime(testResult.tested_at) }}</span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">耗时</span>
            <span class="mono">{{ testResult.latency_ms !== undefined ? `${testResult.latency_ms} ms` : '—' }}</span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">摘要</span>
            <span>{{ testResult.message || '—' }}</span>
          </p>
        </div>
        <el-table v-if="testResult.checks?.length" :data="testResult.checks" size="small">
          <el-table-column prop="name" label="检查项" min-width="150" />
          <el-table-column label="结果" width="80">
            <template #default="{ row }">
              <el-tag :type="row.passed ? 'success' : 'danger'" size="small" effect="light">
                {{ row.passed ? '通过' : '失败' }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="detail" label="说明（脱敏）" min-width="180">
            <template #default="{ row }">
              <span class="muted">{{ row.detail || '—' }}</span>
            </template>
          </el-table-column>
        </el-table>
      </div>
      <template #footer>
        <el-button type="primary" @click="testVisible = false">关闭</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.filter-select {
  width: 150px;
}

.scene-select {
  width: 210px;
}

.sort-select {
  width: 150px;
}

.full-width {
  width: 100%;
}

.tag-gap {
  margin-left: var(--space-2);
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
  word-break: break-all;
}

.dialog-label {
  flex: 0 0 72px;
  color: var(--muted);
}
</style>
