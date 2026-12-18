<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { errorMessage } from '@/api/http'
import { useAppStore, useUserStore } from '@/stores'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()
const appStore = useAppStore()

const username = ref('')
const password = ref('')
const loading = ref(false)
const errorText = ref('')

function resolveRedirect(raw: unknown): string {
  if (typeof raw === 'string' && raw.startsWith('/') && !raw.startsWith('//') && raw !== '/login') {
    return raw
  }
  return '/dashboard'
}

async function handleSubmit(): Promise<void> {
  if (loading.value) return
  errorText.value = ''
  if (!username.value.trim() || !password.value) {
    errorText.value = '请输入账号和密码'
    return
  }
  loading.value = true
  try {
    await userStore.login({ username: username.value.trim(), password: password.value })
    await router.replace(resolveRedirect(route.query.redirect))
  } catch (error) {
    errorText.value = errorMessage(error, '登录失败，请重试')
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <div class="login-page">
    <div class="login-card">
      <div class="brand">
        <div class="brand-mark">星</div>
        <div class="brand-text">
          <span class="brand-name">{{ appStore.siteTitle }}</span>
          <span class="brand-sub">管理后台</span>
        </div>
      </div>

      <form class="form" @submit.prevent="handleSubmit">
        <label class="field">
          <span class="field-label">账号</span>
          <el-input v-model="username" placeholder="请输入管理员账号" autocomplete="username" />
        </label>
        <label class="field">
          <span class="field-label">密码</span>
          <el-input
            v-model="password"
            type="password"
            placeholder="请输入密码"
            autocomplete="current-password"
            show-password
          />
        </label>
        <p v-if="errorText" class="error">{{ errorText }}</p>
        <el-button class="submit" type="primary" native-type="submit" :loading="loading">登录</el-button>
      </form>

      <p class="login-hint">登录状态由后台 Session 维护，连续失败 5 次将临时锁定。</p>
    </div>
  </div>
</template>

<style scoped>
.login-page {
  display: grid;
  place-items: center;
  min-height: 100vh;
  padding: var(--space-8);
  background: var(--bg);
}

.login-card {
  width: 360px;
  max-width: 100%;
  padding: 24px;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
}

.brand {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin-bottom: var(--space-8);
}

.brand-mark {
  display: grid;
  place-items: center;
  width: 32px;
  height: 32px;
  color: var(--panel);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-bold);
  background: var(--ink);
  border-radius: 6px;
}

.brand-text {
  display: flex;
  flex-direction: column;
  line-height: 1.3;
}

.brand-name {
  color: var(--text);
  font-size: var(--font-size-section);
  font-weight: var(--font-weight-strong);
}

.brand-sub {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.form {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.field {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.error {
  margin: 0;
  color: var(--red);
  font-size: var(--font-size-xs);
}

.submit {
  width: 100%;
}

.login-hint {
  margin: var(--space-6) 0 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.7;
}
</style>
