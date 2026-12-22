<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import AuthShell from './components/AuthShell.vue'
import AgreementConsent from './components/AgreementConsent.vue'

const REMEMBER_KEY = 'content-flow:remember_me'
const ACCOUNT_KEY = 'content-flow:login_account'
const PHONE_RE = /^1[3-9]\d{9}$/
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

const router = useRouter()
const tab = ref<'password' | 'sms'>('password')
const agreed = ref(false)
const loading = ref(false)

const account = ref('')
const password = ref('')
const remember = ref(false)
const smsPhone = ref('')
const smsCode = ref('')

function identifyAccount(value: string): 'email' | 'phone' | 'invalid' {
  const v = value.trim()
  if (EMAIL_RE.test(v)) return 'email'
  if (PHONE_RE.test(v)) return 'phone'
  return 'invalid'
}

function handlePasswordLogin(): void {
  if (!agreed.value) {
    ElMessage.error('请先阅读并同意用户协议和隐私政策')
    return
  }
  const kind = identifyAccount(account.value)
  if (kind === 'invalid') {
    ElMessage.error('请输入正确的邮箱或 11 位手机号')
    return
  }
  if (!password.value) {
    ElMessage.error('请输入密码')
    return
  }
  if (remember.value) {
    try {
      window.localStorage.setItem(ACCOUNT_KEY, account.value.trim())
      window.localStorage.setItem(REMEMBER_KEY, '1')
    } catch {
      /* ignore */
    }
  } else {
    try {
      window.localStorage.removeItem(ACCOUNT_KEY)
      window.localStorage.removeItem(REMEMBER_KEY)
    } catch {
      /* ignore */
    }
  }
  ElMessage.info('页面还原模式：未接入真实登录，请使用管理后台既有账号登录')
}

function handleSmsLogin(): void {
  if (!agreed.value) {
    ElMessage.error('请先阅读并同意用户协议和隐私政策')
    return
  }
  if (!PHONE_RE.test(smsPhone.value.trim())) {
    ElMessage.error('请输入正确的 11 位手机号')
    return
  }
  if (!/^\d{6}$/.test(smsCode.value.trim())) {
    ElMessage.error('请输入 6 位验证码')
    return
  }
  ElMessage.info('页面还原模式：未接入真实登录，请使用管理后台既有账号登录')
}

function goPage(path: string): void {
  void router.push(`/content-creation${path}`)
}

onMounted(() => {
  try {
    const saved = window.localStorage.getItem(ACCOUNT_KEY)
    if (saved) {
      account.value = saved
      remember.value = window.localStorage.getItem(REMEMBER_KEY) === '1'
    }
  } catch {
    /* ignore */
  }
  loading.value = false
})
</script>

<template>
  <AuthShell title="登录" subtitle="登录星辰微库，开始你的内容创作">
    <div class="auth-tabs">
      <button
        type="button"
        class="auth-tab"
        :class="{ 'is-active': tab === 'password' }"
        @click="tab = 'password'"
      >
        密码登录
      </button>
      <button
        type="button"
        class="auth-tab"
        :class="{ 'is-active': tab === 'sms' }"
        @click="tab = 'sms'"
      >
        验证码登录
      </button>
    </div>

    <form v-if="tab === 'password'" class="auth-form" @submit.prevent="handlePasswordLogin">
      <div class="field">
        <label class="field-label">邮箱 / 手机号</label>
        <el-input v-model="account" placeholder="请输入邮箱或手机号" autocomplete="username" />
      </div>
      <div class="field">
        <label class="field-label">密码</label>
        <el-input
          v-model="password"
          type="password"
          show-password
          placeholder="请输入密码"
          autocomplete="current-password"
        />
      </div>
      <div class="form-row">
        <label class="remember-label">
          <input v-model="remember" type="checkbox" class="remember-check" />
          记住我
        </label>
        <button type="button" class="text-link" @click="goPage('/workspace/forgot-password')">
          忘记密码？
        </button>
      </div>
      <AgreementConsent v-model="agreed" action="login" />
      <el-button type="primary" size="large" class="submit-btn" native-type="submit" :loading="loading">
        登录
      </el-button>
    </form>

    <form v-else class="auth-form" @submit.prevent="handleSmsLogin">
      <div class="field">
        <label class="field-label">手机号</label>
        <el-input v-model="smsPhone" placeholder="请输入 11 位手机号" maxlength="11" autocomplete="tel" />
      </div>
      <div class="field">
        <label class="field-label">短信验证码</label>
        <div class="code-row">
          <el-input v-model="smsCode" placeholder="6 位验证码" maxlength="6" />
          <el-button disabled>发送验证码</el-button>
        </div>
      </div>
      <p class="field-hint">未注册的手机号将自动注册并登录（页面还原模式不发送短信）</p>
      <AgreementConsent v-model="agreed" action="login" />
      <el-button type="primary" size="large" class="submit-btn" native-type="submit" :loading="loading">
        登录
      </el-button>
    </form>

    <p class="auth-foot">
      还没有账号？
      <button type="button" class="text-link is-strong" @click="goPage('/workspace/register')">
        立即注册
      </button>
    </p>
  </AuthShell>
</template>

<style scoped>
.auth-tabs {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  padding: 3px;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-btn);
}

.auth-tab {
  padding: 7px 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-medium);
  background: transparent;
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.auth-tab.is-active {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  background: var(--panel);
  box-shadow: var(--shadow-card);
}

.auth-form {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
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

.form-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
}

.remember-label {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
  color: var(--muted);
  font-size: var(--font-size-xs);
  cursor: pointer;
}

.remember-check {
  accent-color: var(--primary);
}

.text-link {
  padding: 0;
  color: var(--primary);
  font-size: var(--font-size-xs);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.text-link.is-strong {
  font-weight: var(--font-weight-semibold);
}

.text-link:hover {
  text-decoration: underline;
}

.code-row {
  display: flex;
  gap: var(--space-2);
}

.code-row :deep(.el-input) {
  flex: 1;
}

.submit-btn {
  width: 100%;
}

.auth-foot {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
}
</style>
