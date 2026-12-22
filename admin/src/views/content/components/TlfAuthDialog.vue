<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { CircleCheck, Close, Refresh, Search } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  getTlfAuthStatus,
  listTlfAccounts,
  probeTlfAccounts,
  startTlfAuthorization,
  type TlfAccount,
} from '@/api/content-flow'
import {
  getPlatformName,
  getVisiblePlatforms,
  isOverseaPlatform,
  platformNeedsPassword,
  platformToneClass,
} from '../contentUtils'

const props = withDefaults(
  defineProps<{
    modelValue: boolean
    existingAccountIds: string[]
    defaultPlatformCode?: string
    region?: string
  }>(),
  { defaultPlatformCode: '', region: '' },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  success: [account: TlfAccount]
}>()

type Stage = 'select' | 'pending' | 'success' | 'failed'
type RegionValue = 'all' | 'domestic' | 'oversea'

const POLL_INTERVAL_MS = 3_000
const POLL_TIMEOUT_MS = 5 * 60 * 1000

const visiblePlatforms = getVisiblePlatforms()
const stage = ref<Stage>('select')
const platformCode = ref(visiblePlatforms[0]?.code ?? 'DouYin')
const regionFilter = ref<RegionValue>('all')
const loading = ref(false)
const qrCode = ref<string | null>(null)
const newAccount = ref<TlfAccount | null>(null)
const probing = ref(false)
const password = ref('')
const scanStatus = ref<'pending' | 'scanned'>('pending')
const failMessage = ref<string | null>(null)
const showProbeButton = ref(false)

let pollTimer: ReturnType<typeof setInterval> | null = null
let timeoutTimer: ReturnType<typeof setTimeout> | null = null
let probeRevealTimer: ReturnType<typeof setTimeout> | null = null

const isOversea = computed(() => isOverseaPlatform(platformCode.value))
const needsPassword = computed(() => platformNeedsPassword(platformCode.value))
const canStart = computed(
  () => !!platformCode.value && (!needsPassword.value || password.value.trim().length > 0),
)
const domesticPlatforms = computed(() =>
  visiblePlatforms.filter((p) => {
    if (regionFilter.value === 'oversea') return false
    return !isOverseaPlatform(p.code)
  }),
)
const overseaPlatforms = computed(() =>
  visiblePlatforms.filter((p) => {
    if (regionFilter.value === 'domestic') return false
    return isOverseaPlatform(p.code)
  }),
)

function clearTimers(): void {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
  if (timeoutTimer) {
    clearTimeout(timeoutTimer)
    timeoutTimer = null
  }
  if (probeRevealTimer) {
    clearTimeout(probeRevealTimer)
    probeRevealTimer = null
  }
}

function stopPolling(): void {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
  if (timeoutTimer) {
    clearTimeout(timeoutTimer)
    timeoutTimer = null
  }
}

function reset(): void {
  clearTimers()
  stage.value = 'select'
  qrCode.value = null
  newAccount.value = null
  probing.value = false
  password.value = ''
  scanStatus.value = 'pending'
  failMessage.value = null
  showProbeButton.value = false
}

function startPolling(opId: string): void {
  stopPolling()
  const tick = async (): Promise<void> => {
    try {
      const st = await getTlfAuthStatus(opId)
      if (st.status === 'scanned') {
        scanStatus.value = 'scanned'
        showProbeButton.value = true
      } else if (st.status === 'failed') {
        stopPolling()
        failMessage.value = st.errorMessage || '云端代登录失败'
        stage.value = 'failed'
        return
      } else if (st.status === 'success') {
        stopPolling()
        const list = await listTlfAccounts({ platform_code: platformCode.value })
        const acc =
          list.find((a) => !props.existingAccountIds.includes(a.id) && a.status === 'active') ??
          list.find((a) => a.id === st.accountId) ??
          list.find((a) => a.status === 'active')
        if (acc) {
          newAccount.value = acc
          emit('success', acc)
        }
        stage.value = 'success'
        return
      }
      const list = await listTlfAccounts({ platform_code: platformCode.value })
      const fresh = list.find((a) => !props.existingAccountIds.includes(a.id) && a.status === 'active')
      if (fresh) {
        stopPolling()
        newAccount.value = fresh
        stage.value = 'success'
        emit('success', fresh)
      }
    } catch {
      /* 轮询瞬时错误忽略 */
    }
  }
  pollTimer = setInterval(() => void tick(), POLL_INTERVAL_MS)
  timeoutTimer = setTimeout(() => {
    stopPolling()
    ElMessage.error('授权超时，请重新发起')
    reset()
  }, POLL_TIMEOUT_MS)
}

function selectRegionFilter(value: RegionValue): void {
  if (stage.value === 'pending') return
  regionFilter.value = value
  const list = visiblePlatforms.filter((p) => {
    if (value === 'domestic') return !isOverseaPlatform(p.code)
    if (value === 'oversea') return isOverseaPlatform(p.code)
    return true
  })
  if (list.length && !list.some((p) => p.code === platformCode.value)) {
    platformCode.value = list[0].code
    password.value = ''
  }
}

async function handleStart(): Promise<void> {
  if (needsPassword.value && !password.value.trim()) {
    ElMessage.error(`${getPlatformName(platformCode.value)}云授权需要账号密码`)
    return
  }
  loading.value = true
  try {
    const data = await startTlfAuthorization({
      platform_code: platformCode.value,
      password: password.value.trim() || undefined,
      region: props.region || undefined,
    })
    if (data.redirect_url) {
      window.open(data.redirect_url, '_blank', 'noopener,noreferrer')
    }
    qrCode.value = data.qr_code
    stage.value = 'pending'
    scanStatus.value = 'pending'
    failMessage.value = null
    showProbeButton.value = false
    if (probeRevealTimer) clearTimeout(probeRevealTimer)
    probeRevealTimer = setTimeout(() => {
      showProbeButton.value = true
    }, 60_000)
    startPolling(data.operation_id)
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '发起授权失败'))
  } finally {
    loading.value = false
  }
}

async function handleProbe(): Promise<void> {
  probing.value = true
  try {
    const created = await probeTlfAccounts({ platform_code: platformCode.value })
    const fresh = created.find((a) => !props.existingAccountIds.includes(a.id))
    if (fresh) {
      stopPolling()
      newAccount.value = fresh
      stage.value = 'success'
      emit('success', fresh)
    } else {
      ElMessage.error('暂未发现新账号，请确认已在 App 内完成授权后稍后再试')
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '同步失败'))
  } finally {
    probing.value = false
  }
}

function close(): void {
  emit('update:modelValue', false)
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) {
      reset()
      if (props.defaultPlatformCode) {
        platformCode.value = props.defaultPlatformCode
        regionFilter.value = isOverseaPlatform(props.defaultPlatformCode) ? 'oversea' : 'domestic'
      }
    } else {
      reset()
    }
  },
)

onBeforeUnmount(clearTimers)
</script>

<template>
  <el-dialog
    :model-value="modelValue"
    title="添加授权账号"
    width="460px"
    :close-on-click-modal="false"
    :close-on-press-escape="false"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <p class="auth-desc">选择目标平台后扫码授权，账号将托管在云端，可一键发布内容。</p>

    <div v-if="stage === 'select' || stage === 'pending'" class="auth-body">
      <div class="qr-wrap">
        <div class="qr-box">
          <template v-if="stage === 'pending' && qrCode">
            <img
              v-if="qrCode.startsWith('http') || qrCode.startsWith('data:')"
              :src="qrCode"
              alt="授权二维码"
              class="qr-img"
              :class="{ 'qr-img--shorth': platformCode === 'ShiPinHao' }"
            />
            <p v-else class="qr-text">{{ qrCode }}</p>
          </template>
          <template v-else-if="isOversea">
            <el-icon class="qr-icon"><Search /></el-icon>
            <span class="qr-hint">
              {{
                stage === 'pending'
                  ? '已在新标签打开授权页，完成授权后自动返回'
                  : `点击「发起授权」将打开 ${getPlatformName(platformCode)} 授权页`
              }}
            </span>
          </template>
          <template v-else>
            <el-icon class="qr-icon"><Search /></el-icon>
            <span class="qr-hint">配置下方信息后生成二维码</span>
          </template>
        </div>
        <p v-if="stage === 'pending'" class="qr-status">
          <el-icon class="is-loading"><Refresh /></el-icon>
          {{
            isOversea
              ? '等待授权完成…'
              : scanStatus === 'scanned'
                ? '已扫码，正在云端完成登录…'
                : '等待用户扫码授权…'
          }}
        </p>
      </div>

      <div class="field">
        <div class="field-head">
          <label class="field-label">选择平台</label>
          <div class="region-tabs">
            <button
              v-for="item in [
                { value: 'all' as const, label: '全部' },
                { value: 'domestic' as const, label: '国内' },
                { value: 'oversea' as const, label: '全球' },
              ]"
              :key="item.value"
              type="button"
              class="region-tab"
              :class="{ 'is-active': regionFilter === item.value }"
              :disabled="stage === 'pending'"
              @click="selectRegionFilter(item.value)"
            >
              {{ item.label }}
            </button>
          </div>
        </div>
        <el-select
          v-model="platformCode"
          :disabled="stage === 'pending'"
          placeholder="选择平台"
          @change="password = ''"
        >
          <el-option-group v-if="domesticPlatforms.length" label="国内平台">
            <el-option
              v-for="p in domesticPlatforms"
              :key="p.code"
              :value="p.code"
              :label="p.name"
            >
              <span class="platform-option">
                <span class="platform-avatar" :class="platformToneClass(p.code)">
                  {{ p.name.slice(0, 1) }}
                </span>
                {{ p.name }}
              </span>
            </el-option>
          </el-option-group>
          <el-option-group v-if="overseaPlatforms.length" label="全球平台（需 VPN）">
            <el-option
              v-for="p in overseaPlatforms"
              :key="p.code"
              :value="p.code"
              :label="p.name"
            >
              <span class="platform-option">
                <span class="platform-avatar" :class="platformToneClass(p.code)">
                  {{ p.name.slice(0, 1) }}
                </span>
                {{ p.name }}
              </span>
            </el-option>
          </el-option-group>
        </el-select>
      </div>

      <el-alert v-if="isOversea" type="warning" :closable="false" show-icon>
        海外平台<strong>授权登录</strong>需在能正常访问该平台的网络环境（VPN / 代理）下完成授权；
        授权后<strong>发布无需 VPN</strong>（内容由云端代发）。
      </el-alert>

      <div v-if="needsPassword" class="field">
        <label class="field-label">
          {{ getPlatformName(platformCode) }}账号密码
          <span class="required-mark">*</span>
        </label>
        <el-input
          v-model="password"
          type="password"
          autocomplete="off"
          placeholder="请输入您的账号登录密码"
          show-password
          :disabled="stage === 'pending'"
        />
        <p class="field-hint">密码仅用于云端模拟登录你的账号，请求转发后本平台不存储。</p>
      </div>
    </div>

    <div v-else-if="stage === 'success' && newAccount" class="state-box">
      <el-icon class="ok-icon"><CircleCheck /></el-icon>
      <p class="state-title">授权成功</p>
      <p class="content-muted">
        已绑定账号：{{ newAccount.platform_user_name ?? newAccount.platform_user_id }}
      </p>
    </div>

    <div v-else-if="stage === 'failed'" class="state-box">
      <el-icon class="fail-icon"><Close /></el-icon>
      <p class="state-title">授权失败</p>
      <p class="fail-text">{{ failMessage || '云端代登录未完成' }}</p>
      <div class="fail-tips">
        <p class="fail-tips-title">常见原因：</p>
        <ul>
          <li>账号密码不正确（云端用此密码代登录）</li>
          <li>未配置 SOCKS5 代理（DouYin 强制要求）</li>
          <li>平台异地登录风控拦截</li>
        </ul>
      </div>
    </div>

    <template #footer>
      <div class="auth-footer">
        <template v-if="stage === 'select'">
          <el-button @click="close">取消</el-button>
          <el-button type="primary" :loading="loading" :disabled="!canStart" @click="handleStart">
            发起授权
          </el-button>
        </template>
        <template v-else-if="stage === 'pending'">
          <el-button :icon="Refresh" @click="reset">重新选择</el-button>
          <el-button v-if="showProbeButton" :loading="probing" @click="handleProbe">
            我已扫码
          </el-button>
          <el-button type="primary" @click="close">关闭</el-button>
        </template>
        <template v-else-if="stage === 'success'">
          <el-button type="primary" @click="close">完成</el-button>
        </template>
        <template v-else>
          <el-button @click="close">关闭</el-button>
          <el-button type="primary" :icon="Refresh" @click="reset">重新发起授权</el-button>
        </template>
      </div>
    </template>
  </el-dialog>
</template>

<style scoped>
.auth-desc {
  margin: 0 0 var(--space-4);
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.auth-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.qr-wrap {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-2);
}

.qr-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-2);
  width: 224px;
  height: 224px;
  padding: var(--space-3);
  background: var(--panel);
  border: 1px dashed var(--line);
  border-radius: var(--radius-md);
  text-align: center;
}

.qr-img {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.qr-img--shorth {
  filter: contrast(0) brightness(0.1);
}

.qr-text {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  word-break: break-all;
}

.qr-icon {
  color: var(--muted);
  font-size: 44px;
}

.qr-hint {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.qr-status {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.field {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.field-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.required-mark {
  color: var(--red);
}

.field-hint {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.region-tabs {
  display: inline-flex;
  padding: 2px;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-btn);
}

.region-tab {
  padding: 3px 10px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.region-tab.is-active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--panel);
}

.region-tab:disabled {
  cursor: not-allowed;
  opacity: 0.6;
}

.platform-option {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
}

.platform-avatar {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 18px;
  height: 18px;
  font-size: 10px;
  font-weight: var(--font-weight-semibold);
  border-radius: var(--radius-sm);
  background: var(--primary-soft);
  color: var(--primary-deep);
}

.state-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-5) var(--space-4);
  text-align: center;
}

.ok-icon {
  color: var(--green);
  font-size: 42px;
}

.fail-icon {
  color: var(--red);
  font-size: 42px;
}

.state-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.fail-text {
  margin: 0;
  color: var(--red);
  font-size: var(--font-size-sm);
}

.fail-tips {
  width: 100%;
  padding: var(--space-3);
  text-align: left;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.fail-tips-title {
  margin: 0 0 var(--space-1);
  color: var(--text-2);
  font-weight: var(--font-weight-semibold);
}

.fail-tips ul {
  margin: 0;
  padding-left: 18px;
}

.auth-footer {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-2);
}
</style>
