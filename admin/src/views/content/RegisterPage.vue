<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import AuthShell from './components/AuthShell.vue'
import AgreementConsent from './components/AgreementConsent.vue'

const PHONE_RE = /^1[3-9]\d{9}$/

const router = useRouter()
const phone = ref('')
const code = ref('')
const agreed = ref(false)
const loading = ref(false)
const storedInvitation = ref<string | null>(null)
const showCodeInput = ref(false)
const manualCode = ref('')

const phoneValid = computed(() => PHONE_RE.test(phone.value.trim()))

function handleSubmit(): void {
  if (!agreed.value) {
    ElMessage.error('请先阅读并同意用户协议和隐私政策')
    return
  }
  if (!phoneValid.value) {
    ElMessage.error('请输入正确的 11 位手机号')
    return
  }
  if (!/^\d{6}$/.test(code.value.trim())) {
    ElMessage.error('请输入 6 位验证码')
    return
  }
  ElMessage.info('页面还原模式：未接入真实注册，请使用管理后台既有账号登录')
}

function goLogin(): void {
  void router.push('/content-creation/workspace/login')
}

onMounted(() => {
  try {
    const saved = window.localStorage.getItem('invitation_code')
    if (saved) storedInvitation.value = saved
  } catch {
    /* ignore */
  }
  loading.value = false
})
</script>

<template>
  <AuthShell title="注册" subtitle="创建账号，开启内容创作之旅">
    <form class="auth-form" @submit.prevent="handleSubmit">
      <div class="field">
        <label class="field-label">手机号</label>
        <el-input v-model="phone" placeholder="请输入 11 位手机号" maxlength="11" autocomplete="tel" />
      </div>
      <div class="field">
        <label class="field-label">短信验证码</label>
        <div class="code-row">
          <el-input v-model="code" placeholder="6 位验证码" maxlength="6" />
          <el-button disabled>发送验证码</el-button>
        </div>
      </div>
      <p class="field-hint">注册后可在「账号设置」设置昵称和登录密码（页面还原模式不发送短信）</p>

      <p v-if="storedInvitation" class="invitation-bound">已通过邀请链接绑定专属顾问</p>
      <div v-else-if="showCodeInput" class="field">
        <label class="field-label">
          邀请码
          <span class="field-optional">（可选）</span>
        </label>
        <el-input
          v-model="manualCode"
          placeholder="如有邀请码请输入"
          class="content-mono"
          @input="manualCode = manualCode.toUpperCase()"
        />
      </div>
      <button v-else type="button" class="invitation-toggle" @click="showCodeInput = true">
        有邀请码？点此填写（可选）
      </button>

      <AgreementConsent v-model="agreed" action="register" />
      <el-button type="primary" size="large" class="submit-btn" native-type="submit" :loading="loading">
        注册
      </el-button>
    </form>

    <p class="auth-foot">
      已有账号？
      <button type="button" class="text-link" @click="goLogin">去登录</button>
    </p>
  </AuthShell>
</template>

<style scoped>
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

.field-optional {
  color: var(--muted);
  font-weight: var(--font-weight-regular);
}

.field-hint {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.code-row {
  display: flex;
  gap: var(--space-2);
}

.code-row :deep(.el-input) {
  flex: 1;
}

.invitation-bound {
  margin: 0;
  color: var(--green-deep);
  font-size: var(--font-size-2xs);
}

.invitation-toggle {
  align-self: flex-start;
  padding: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.invitation-toggle:hover {
  color: var(--primary);
  text-decoration: underline;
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

.text-link {
  padding: 0;
  color: var(--primary);
  font-size: inherit;
  font-weight: var(--font-weight-semibold);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.text-link:hover {
  text-decoration: underline;
}
</style>
