<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import {
  Calendar,
  Message,
  Phone,
  Refresh,
  Setting,
  User,
  Warning,
} from '@element-plus/icons-vue'
import {
  contentChangePassword,
  contentChangePhone,
  contentGetMe,
  contentSendSmsCode,
  contentUpdateMe,
  contentFlowErrorText,
  type ContentUser,
} from '@/api/content-flow'
import SliderCaptchaDialog from './components/SliderCaptchaDialog.vue'

const PLACEHOLDER_EMAIL_RE = /@(placeholder|example|test)\./i
const PHONE_RE = /^1[3-9]\d{9}$/

const user = ref<ContentUser | null>(null)
const loading = ref(true)
const loadError = ref('')

const nickname = ref('')
const profileSaving = ref(false)

const currentPassword = ref('')
const newPassword = ref('')
const confirmPassword = ref('')
const pwdCode = ref('')
const passwordSaving = ref(false)

const newPhone = ref('')
const phoneCode = ref('')
const phoneSaving = ref(false)

const captchaOpen = ref(false)
const captchaTitle = ref('安全验证')
let pendingSend: ((ticket: string) => Promise<void>) | null = null

const hasRealEmail = computed(
  () => !!user.value?.email && !PLACEHOLDER_EMAIL_RE.test(user.value.email),
)
const hasPhone = computed(() => !!user.value?.phone)
const hasPassword = computed(() => !!user.value?.has_password)
const phoneValid = computed(() => PHONE_RE.test(newPhone.value.trim()))
const displayName = computed(
  () => nickname.value.trim() || (hasRealEmail.value ? user.value?.email ?? '' : '') || '未绑定',
)
const identifier = computed(() =>
  hasRealEmail.value
    ? user.value?.email ?? ''
    : hasPhone.value
      ? formatPhone(user.value?.phone)
      : '未绑定',
)

function formatPhone(phone: string | null | undefined): string {
  if (!phone) return ''
  const digits = phone.replace(/\D/g, '')
  if (digits.startsWith('86') && digits.length === 13) {
    const local = digits.slice(2)
    return `+86 ${local.slice(0, 3)} ${local.slice(3, 7)} ${local.slice(7)}`
  }
  return `+${digits}`
}

function toE164(phone: string): string {
  const digits = phone.replace(/\D/g, '')
  return digits.startsWith('86') ? digits : `86${digits}`
}

function formatDate(value: string | null | undefined): string {
  if (!value) return '-'
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? value : d.toLocaleString()
}

async function loadUser(): Promise<void> {
  loading.value = true
  loadError.value = ''
  try {
    const me = await contentGetMe()
    user.value = me
    nickname.value = me.nickname ?? ''
  } catch (err) {
    loadError.value = contentFlowErrorText(err, '加载账号信息失败')
  } finally {
    loading.value = false
  }
}

function openCaptcha(title: string, sender: (ticket: string) => Promise<void>): void {
  captchaTitle.value = title
  pendingSend = sender
  captchaOpen.value = true
}

async function onCaptchaVerified(ticket: string): Promise<void> {
  const sender = pendingSend
  pendingSend = null
  if (!sender) return
  try {
    await sender(ticket)
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '发送验证码失败'))
  }
}

async function saveProfile(): Promise<void> {
  profileSaving.value = true
  try {
    const updated = await contentUpdateMe({ nickname: nickname.value.trim() || undefined })
    user.value = updated
    ElMessage.success('保存成功')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '保存失败'))
  } finally {
    profileSaving.value = false
  }
}

function requestPwdCode(): void {
  if (!user.value?.phone) {
    ElMessage.error('请先绑定手机号后再设置密码')
    return
  }
  const phone = toE164(user.value.phone)
  openCaptcha('安全验证', async (ticket) => {
    await contentSendSmsCode({ phone, purpose: 'reset_password', captcha_ticket: ticket })
    ElMessage.success('验证码已发送')
  })
}

async function savePassword(): Promise<void> {
  if (!newPassword.value || !confirmPassword.value) {
    ElMessage.error('请填写新密码')
    return
  }
  if (newPassword.value !== confirmPassword.value) {
    ElMessage.error('两次输入的密码不一致')
    return
  }
  if (newPassword.value.length < 6) {
    ElMessage.error('密码长度至少 6 位')
    return
  }
  if (hasPhone.value) {
    if (!/^\d{6}$/.test(pwdCode.value)) {
      ElMessage.error('请输入 6 位验证码')
      return
    }
  } else if (!currentPassword.value.trim()) {
    ElMessage.error('请输入当前密码')
    return
  }
  passwordSaving.value = true
  try {
    const updated = await contentChangePassword(
      hasPhone.value
        ? { new_password: newPassword.value, code: pwdCode.value }
        : { new_password: newPassword.value, current_password: currentPassword.value },
    )
    user.value = updated
    currentPassword.value = ''
    newPassword.value = ''
    confirmPassword.value = ''
    pwdCode.value = ''
    ElMessage.success('保存成功')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '保存失败'))
  } finally {
    passwordSaving.value = false
  }
}

function requestPhoneCode(): void {
  if (!phoneValid.value) {
    ElMessage.error('请输入正确的 11 位手机号')
    return
  }
  const target = toE164(newPhone.value.trim())
  if (user.value?.phone === target) {
    ElMessage.error('新手机号与当前手机号相同')
    return
  }
  openCaptcha('安全验证', async (ticket) => {
    await contentSendSmsCode({ phone: target, purpose: 'change_phone', captcha_ticket: ticket })
    ElMessage.success('验证码已发送')
  })
}

async function savePhone(): Promise<void> {
  if (!phoneValid.value) {
    ElMessage.error('请输入正确的 11 位手机号')
    return
  }
  if (!/^\d{6}$/.test(phoneCode.value)) {
    ElMessage.error('请输入 6 位验证码')
    return
  }
  phoneSaving.value = true
  try {
    const updated = await contentChangePhone({
      phone: toE164(newPhone.value.trim()),
      code: phoneCode.value,
    })
    user.value = updated
    newPhone.value = ''
    phoneCode.value = ''
    ElMessage.success('手机号已更新')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '保存失败'))
  } finally {
    phoneSaving.value = false
  }
}

watch(
  () => user.value,
  (me) => {
    if (me) nickname.value = me.nickname ?? ''
  },
)

onMounted(() => {
  void loadUser()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>账号设置</h1>
        <p class="sub">管理个人资料、手机号与登录密码</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="loadUser">刷新</el-button>
      </div>
    </header>

    <div v-if="loading" class="content-state">
      <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
      <span>加载中…</span>
    </div>

    <div v-else-if="loadError" class="content-state is-error">
      <el-icon class="content-state-icon"><Warning /></el-icon>
      <span>{{ loadError }}</span>
      <el-button :icon="Refresh" @click="loadUser">重试</el-button>
    </div>

    <div v-else class="settings-grid">
      <div class="card profile-card">
        <span class="avatar">
          <img v-if="user?.avatar" :src="user.avatar" alt="" class="avatar-img" />
          <template v-else>{{ displayName.slice(0, 1) }}</template>
        </span>
        <h2 class="profile-name">{{ displayName }}</h2>
        <p class="content-muted">{{ identifier }}</p>

        <div class="info-list">
          <div v-if="hasRealEmail" class="info-item">
            <el-icon><Message /></el-icon>
            <div>
              <p class="info-label">邮箱</p>
              <p class="info-value">{{ user?.email }}</p>
            </div>
          </div>
          <div class="info-item">
            <el-icon><Phone /></el-icon>
            <div>
              <p class="info-label">手机号</p>
              <p class="info-value">{{ hasPhone ? formatPhone(user?.phone) : '未绑定' }}</p>
            </div>
          </div>
          <div class="info-item">
            <el-icon><User /></el-icon>
            <div>
              <p class="info-label">角色</p>
              <p class="info-value">{{ user?.role || '-' }}</p>
            </div>
          </div>
          <div class="info-item">
            <el-icon><Calendar /></el-icon>
            <div>
              <p class="info-label">注册时间</p>
              <p class="info-value">{{ formatDate(user?.created_at) }}</p>
            </div>
          </div>
        </div>
      </div>

      <div class="settings-main">
        <section class="card section-card">
          <div class="section-head">
            <span class="section-icon"><el-icon><User /></el-icon></span>
            <div>
              <h2>个人资料</h2>
              <p>修改显示昵称</p>
            </div>
          </div>
          <el-form label-position="top">
            <el-form-item label="昵称">
              <el-input v-model="nickname" placeholder="请输入昵称" maxlength="50" />
            </el-form-item>
          </el-form>
          <div class="section-actions">
            <el-button type="primary" :loading="profileSaving" @click="saveProfile">保存资料</el-button>
          </div>
        </section>

        <section class="card section-card">
          <div class="section-head">
            <span class="section-icon is-emerald"><el-icon><Phone /></el-icon></span>
            <div>
              <h2>{{ hasPhone ? '修改手机号' : '绑定手机号' }}</h2>
              <p>
                {{
                  hasPhone
                    ? `当前手机号 ${formatPhone(user?.phone)}，使用新号码接收验证码后即可更换`
                    : '绑定手机号后即可使用手机号登录、找回密码'
                }}
              </p>
            </div>
          </div>
          <el-form label-position="top">
            <el-form-item label="新手机号">
              <el-input v-model="newPhone" placeholder="请输入新的 11 位手机号" maxlength="11" />
            </el-form-item>
            <el-form-item label="短信验证码">
              <div class="code-row">
                <el-input v-model="phoneCode" placeholder="6 位验证码" maxlength="6" />
                <el-button :disabled="!phoneValid" @click="requestPhoneCode">发送验证码</el-button>
              </div>
            </el-form-item>
          </el-form>
          <div class="section-actions">
            <el-button
              type="primary"
              :loading="phoneSaving"
              :disabled="!phoneValid || phoneCode.length !== 6"
              @click="savePhone"
            >
              {{ hasPhone ? '更新手机号' : '绑定手机号' }}
            </el-button>
          </div>
        </section>

        <section class="card section-card">
          <div class="section-head">
            <span class="section-icon is-gold"><el-icon><Setting /></el-icon></span>
            <div>
              <h2>{{ hasPassword ? '登录密码' : '设置登录密码' }}</h2>
              <p>
                {{
                  hasPassword
                    ? '定期更换密码可提升账号安全'
                    : '你当前通过手机号验证码登录，设置密码后即可使用「手机号 + 密码」登录'
                }}
              </p>
            </div>
          </div>

          <el-form v-if="hasPhone" label-position="top">
            <el-form-item label="短信验证码">
              <div class="code-row">
                <el-input v-model="pwdCode" placeholder="6 位验证码" maxlength="6" />
                <el-button @click="requestPwdCode">发送验证码</el-button>
              </div>
              <p class="field-hint">验证码将发送至当前手机号 {{ formatPhone(user?.phone) }}</p>
            </el-form-item>
            <div class="content-form-grid">
              <el-form-item label="新密码">
                <el-input
                  v-model="newPassword"
                  type="password"
                  show-password
                  autocomplete="new-password"
                  placeholder="至少 6 位"
                />
              </el-form-item>
              <el-form-item label="确认新密码">
                <el-input
                  v-model="confirmPassword"
                  type="password"
                  show-password
                  autocomplete="new-password"
                  placeholder="再次输入新密码"
                />
              </el-form-item>
            </div>
          </el-form>

          <el-form v-else label-position="top">
            <el-form-item label="当前密码">
              <el-input
                v-model="currentPassword"
                type="password"
                show-password
                autocomplete="current-password"
                placeholder="请输入当前密码"
              />
            </el-form-item>
            <div class="content-form-grid">
              <el-form-item label="新密码">
                <el-input
                  v-model="newPassword"
                  type="password"
                  show-password
                  autocomplete="new-password"
                  placeholder="至少 6 位"
                />
              </el-form-item>
              <el-form-item label="确认新密码">
                <el-input
                  v-model="confirmPassword"
                  type="password"
                  show-password
                  autocomplete="new-password"
                  placeholder="再次输入新密码"
                />
              </el-form-item>
            </div>
          </el-form>

          <div class="section-actions">
            <el-button type="primary" :loading="passwordSaving" @click="savePassword">
              {{ hasPassword ? '更新密码' : '设置密码' }}
            </el-button>
          </div>
        </section>
      </div>
    </div>

    <SliderCaptchaDialog
      v-model="captchaOpen"
      :title="captchaTitle"
      @verified="onCaptchaVerified"
    />
  </section>
</template>

<style scoped>
.settings-grid {
  display: grid;
  grid-template-columns: 300px minmax(0, 1fr);
  gap: var(--space-5);
  align-items: start;
}

.profile-card {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-6);
  text-align: center;
}

.avatar {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 72px;
  height: 72px;
  overflow: hidden;
  color: var(--on-primary);
  font-size: 28px;
  font-weight: var(--font-weight-semibold);
  background: var(--primary);
  border-radius: var(--radius-pill);
}

.avatar-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.profile-name {
  margin: var(--space-2) 0 0;
  color: var(--text);
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
}

.info-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  width: 100%;
  margin-top: var(--space-4);
  text-align: left;
}

.info-item {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-2) var(--space-3);
  background: var(--panel-2);
  border-radius: var(--radius-sm);
  color: var(--muted);
}

.info-item > div {
  min-width: 0;
}

.info-label {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.info-value {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  word-break: break-all;
}

.settings-main {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
  min-width: 0;
}

.section-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  padding: var(--space-6);
}

.section-head {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.section-head h2 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.section-head p {
  margin: 2px 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.section-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  flex-shrink: 0;
  color: var(--primary-deep);
  font-size: 18px;
  background: var(--primary-soft);
  border-radius: var(--radius-sm);
}

.section-icon.is-emerald {
  color: var(--green-deep);
  background: var(--green-soft);
}

.section-icon.is-gold {
  color: var(--gold);
  background: var(--amber-soft);
}

.section-actions {
  display: flex;
  justify-content: flex-end;
}

.code-row {
  display: flex;
  gap: var(--space-2);
  width: 100%;
}

.code-row :deep(.el-input) {
  flex: 1;
}

.field-hint {
  margin: var(--space-1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

@media (max-width: 900px) {
  .settings-grid {
    grid-template-columns: 1fr;
  }
}
</style>
