<script lang="ts">
export interface RiskAccountRef {
  id: string
  platform_code: string
  platform_user_name?: string | null
  platform_user_id?: string | null
}
</script>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { CircleCheck, Lock, Refresh } from '@element-plus/icons-vue'
import {
  confirmTlfRisk,
  contentFlowErrorText,
  getTlfRiskStatus,
  sendTlfRiskSms,
} from '@/api/content-flow'

const props = defineProps<{
  modelValue: boolean
  account: RiskAccountRef | null
}>()

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  resolved: []
}>()

type Method = 'password' | 'smscode'
type Phase = 'loading' | 'error' | 'clean' | 'form' | 'done'

const phase = ref<Phase>('loading')
const errMsg = ref('')
const methods = ref<Method[]>(['password'])
const method = ref<Method>('password')
const password = ref('')
const code = ref('')
const maskedMobile = ref('')
const sendingSms = ref(false)
const submitting = ref(false)

const accountName = computed(
  () => props.account?.platform_user_name || props.account?.platform_user_id || '抖音账号',
)

function reset(): void {
  phase.value = 'loading'
  errMsg.value = ''
  methods.value = ['password']
  method.value = 'password'
  password.value = ''
  code.value = ''
  maskedMobile.value = ''
}

async function loadStatus(): Promise<void> {
  if (!props.account?.id) return
  phase.value = 'loading'
  errMsg.value = ''
  try {
    const status = await getTlfRiskStatus(props.account.id)
    if (!status.risk_status) {
      phase.value = 'clean'
      return
    }
    const raw = (status.check_methods ?? [])
      .map((item) => item.type)
      .filter((type): type is Method => type === 'password' || type === 'smscode')
    const available = raw.length > 0 ? Array.from(new Set(raw)) : (['password', 'smscode'] as Method[])
    methods.value = available
    method.value = available[0]
    phase.value = 'form'
  } catch (err) {
    errMsg.value = contentFlowErrorText(err, '查询风控状态失败')
    phase.value = 'error'
  }
}

watch(
  () => [props.modelValue, props.account?.id] as const,
  ([open]) => {
    if (open && props.account?.id) {
      reset()
      void loadStatus()
    }
  },
)

async function handleSendSms(): Promise<void> {
  if (!props.account?.id || sendingSms.value) return
  sendingSms.value = true
  try {
    const res = await sendTlfRiskSms(props.account.id)
    maskedMobile.value = res?.mobile ?? ''
    ElMessage.success(res?.mobile ? `验证码已发送至 ${res.mobile}` : '验证码已发送')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '发送验证码失败'))
  } finally {
    sendingSms.value = false
  }
}

async function handleConfirm(): Promise<void> {
  if (!props.account?.id || submitting.value) return
  if (method.value === 'password' && !password.value.trim()) {
    ElMessage.error('请输入抖音登录密码')
    return
  }
  if (method.value === 'smscode' && !code.value.trim()) {
    ElMessage.error('请输入短信验证码')
    return
  }
  submitting.value = true
  try {
    await confirmTlfRisk(props.account.id, {
      method: method.value,
      password: method.value === 'password' ? password.value : undefined,
      code: method.value === 'smscode' ? code.value : undefined,
    })
    phase.value = 'done'
    ElMessage.success('风控解除请求已提交')
    emit('resolved')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '解除失败，请核对密码/验证码后重试'))
  } finally {
    submitting.value = false
  }
}

function close(): void {
  emit('update:modelValue', false)
}
</script>

<template>
  <el-dialog
    :model-value="modelValue"
    title="解除发布风控"
    width="440px"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="risk-body">
      <p class="risk-account">{{ accountName }} · 抖音</p>

      <div v-if="phase === 'loading'" class="state-box">
        <el-icon class="is-loading spin"><Refresh /></el-icon>
        <span>正在检测风控状态…</span>
      </div>

      <div v-else-if="phase === 'error'" class="state-box">
        <p class="error-text">{{ errMsg }}</p>
        <p class="content-muted">若提示登录态失效，请先到「账号管理」重新扫码授权该账号后再试。</p>
        <el-button :icon="Refresh" @click="loadStatus">重试</el-button>
      </div>

      <div v-else-if="phase === 'clean'" class="state-box">
        <el-icon class="ok-icon"><CircleCheck /></el-icon>
        <p class="state-title">该账号当前无发布风控</p>
        <p class="content-muted">可以正常发布；若发布仍失败，请查看具体失败原因。</p>
        <el-button type="primary" @click="close">知道了</el-button>
      </div>

      <div v-else-if="phase === 'done'" class="state-box">
        <el-icon class="ok-icon"><CircleCheck /></el-icon>
        <p class="state-title">已提交解除请求</p>
        <p class="content-muted">稍候即可重新发布；如仍被拦截，可再次检测并解除。</p>
        <el-button type="primary" @click="close">完成</el-button>
      </div>

      <template v-else>
        <el-alert type="warning" :closable="false" show-icon>
          检测到该账号处于发布风控，需完成验证后才能正常发布。
        </el-alert>

        <div v-if="methods.length > 1" class="method-switch">
          <button
            type="button"
            class="method-btn"
            :class="{ 'is-active': method === 'password' }"
            @click="method = 'password'"
          >
            登录密码
          </button>
          <button
            type="button"
            class="method-btn"
            :class="{ 'is-active': method === 'smscode' }"
            @click="method = 'smscode'"
          >
            短信验证码
          </button>
        </div>

        <div v-if="method === 'password'" class="field">
          <label class="field-label">抖音登录密码</label>
          <el-input
            v-model="password"
            type="password"
            autocomplete="off"
            placeholder="输入该抖音号的登录密码"
            show-password
          />
          <p class="field-hint">密码仅用于本次解除验证，不会被保存。</p>
        </div>

        <div v-else class="field">
          <label class="field-label">短信验证码</label>
          <div class="sms-row">
            <el-input v-model="code" autocomplete="off" placeholder="输入收到的验证码" />
            <el-button :loading="sendingSms" @click="handleSendSms">发送验证码</el-button>
          </div>
          <p v-if="maskedMobile" class="field-hint">验证码已发送至 {{ maskedMobile }}</p>
        </div>

        <el-button type="primary" class="confirm-btn" :loading="submitting" @click="handleConfirm">
          <el-icon><Lock /></el-icon>
          解除风控
        </el-button>
      </template>
    </div>
  </el-dialog>
</template>

<style scoped>
.risk-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.risk-account {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.state-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-6) var(--space-4);
  text-align: center;
}

.spin {
  color: var(--primary);
  font-size: 28px;
}

.ok-icon {
  color: var(--green);
  font-size: 42px;
}

.state-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.error-text {
  margin: 0;
  color: var(--red);
  font-size: var(--font-size-sm);
}

.method-switch {
  display: flex;
  padding: 2px;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-btn);
}

.method-btn {
  flex: 1;
  padding: 6px 10px;
  color: var(--muted);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.method-btn.is-active {
  color: var(--primary-deep);
  background: var(--panel);
  box-shadow: var(--shadow-card);
}

.field {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.field-hint {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.sms-row {
  display: flex;
  gap: var(--space-2);
}

.sms-row :deep(.el-input) {
  flex: 1;
}

.confirm-btn {
  width: 100%;
}
</style>
