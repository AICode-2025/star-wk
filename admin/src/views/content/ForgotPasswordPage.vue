<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import AuthShell from './components/AuthShell.vue'

const PHONE_RE = /^1[3-9]\d{9}$/
const PASSWORD_RE = /^(?=.*[A-Za-z])(?=.*\d).{8,20}$/

const router = useRouter()
const phone = ref('')
const code = ref('')
const newPassword = ref('')
const loading = ref(false)

const phoneValid = computed(() => PHONE_RE.test(phone.value.trim()))

function handleSubmit(): void {
  if (!phoneValid.value) {
    ElMessage.error('请输入正确的 11 位手机号')
    return
  }
  if (!/^\d{6}$/.test(code.value.trim())) {
    ElMessage.error('请输入 6 位验证码')
    return
  }
  if (!PASSWORD_RE.test(newPassword.value)) {
    ElMessage.error('密码需为 8–20 位，且同时包含字母和数字')
    return
  }
  ElMessage.info('页面还原模式：未接入真实找回密码流程')
  void router.push('/content-creation/workspace/login')
}

function goLogin(): void {
  void router.push('/content-creation/workspace/login')
}
</script>

<template>
  <AuthShell title="找回密码" subtitle="通过注册手机号重置登录密码">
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
      <div class="field">
        <label class="field-label">新密码</label>
        <el-input
          v-model="newPassword"
          type="password"
          show-password
          placeholder="请输入新密码"
          autocomplete="new-password"
        />
        <p class="field-hint">8–20 位，需同时包含字母和数字</p>
      </div>
      <el-button type="primary" size="large" class="submit-btn" native-type="submit" :loading="loading">
        重置密码
      </el-button>
    </form>

    <p class="auth-foot">
      <button type="button" class="text-link" @click="goLogin">返回登录</button>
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
