<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Refresh } from '@element-plus/icons-vue'
import { getMembershipSetting, updateMembershipSetting } from '@/api/membership'
import { useUserStore } from '@/stores'
import type { MembershipSetting, MembershipSettingUpdateRequest } from '@/types'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

const userStore = useUserStore()
const canManage = computed(() => userStore.hasPermission('setting.manage'))

const DEFAULT_DISCOUNT_PERCENT = 80

const loading = ref(false)
const loadError = ref('')
const settings = ref<MembershipSetting | null>(null)

const saving = ref(false)
const formError = ref('')
const fieldErrors = ref<FieldErrors>({})

const form = reactive({
  memberDiscountPercent: String(DEFAULT_DISCOUNT_PERCENT),
  monthlyFreeQuota: '0',
  freeQuotaEnabled: false,
})

function parseIntegerInput(raw: string): number | null {
  const text = raw.trim()
  if (!/^\d+$/.test(text)) return null
  const value = Number(text)
  return Number.isSafeInteger(value) ? value : null
}

function applySettings(data: MembershipSetting): void {
  settings.value = data
  form.memberDiscountPercent = String(data.member_discount_percent ?? DEFAULT_DISCOUNT_PERCENT)
  form.monthlyFreeQuota = String(data.monthly_free_quota ?? 0)
  form.freeQuotaEnabled = Boolean(data.free_quota_enabled)
}

async function fetchSettings(): Promise<void> {
  loading.value = true
  loadError.value = ''
  formError.value = ''
  fieldErrors.value = {}
  try {
    const data = await getMembershipSetting()
    applySettings(data)
  } catch (error) {
    settings.value = null
    loadError.value = apiErrorText(error, '会员设置读取失败')
  } finally {
    loading.value = false
  }
}

async function handleSave(): Promise<void> {
  if (saving.value) return
  formError.value = ''
  fieldErrors.value = {}

  const localErrors: FieldErrors = {}
  const discount = parseIntegerInput(form.memberDiscountPercent)
  const quota = parseIntegerInput(form.monthlyFreeQuota)

  if (discount === null || discount < 1 || discount > 100) {
    localErrors.member_discount_percent = ['member_discount_percent 须为 1–100 的整数']
  }
  if (quota === null) {
    localErrors.monthly_free_quota = ['monthly_free_quota 须为大于等于 0 的整数']
  }

  if (Object.keys(localErrors).length) {
    fieldErrors.value = localErrors
    return
  }

  saving.value = true
  try {
    const payload: MembershipSettingUpdateRequest = {
      member_discount_percent: discount as number,
      monthly_free_quota: quota as number,
      free_quota_enabled: form.freeQuotaEnabled,
      confirm: true,
    }
    if (settings.value?.version !== undefined) {
      payload.expected_version = settings.value.version
    }
    const data = await updateMembershipSetting(payload)
    applySettings(data)
    ElMessage.success('会员设置已保存')
  } catch (error) {
    formError.value = apiErrorText(error, '保存失败')
    fieldErrors.value = extractFieldErrors(error)
  } finally {
    saving.value = false
  }
}

onMounted(() => {
  void fetchSettings()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>会员设置</h1>
        <p class="sub">会员单篇折扣与每月免费额度 · GET/PATCH /adminapi/settings/membership（权限 setting.manage）</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="fetchSettings">重新读取</el-button>
      </div>
    </header>

    <el-alert v-if="loadError" :title="loadError" type="error" show-icon :closable="false" />

    <div class="card">
      <div class="card-head">
        <h2>会员权益设置</h2>
        <span class="hint">
          版本 {{ settings?.version ?? '—' }} · 更新 {{ formatDateTime(settings?.updated_at) }}
        </span>
      </div>
      <div v-loading="loading" class="card-body settings-body">
        <el-alert v-if="formError" :title="formError" type="error" show-icon :closable="false" />
        <el-form label-position="top" @submit.prevent>
          <div class="form-grid">
            <el-form-item
              label="折扣百分比"
              required
              :error="fieldErrorText(fieldErrors, 'member_discount_percent')"
            >
              <el-input
                v-model="form.memberDiscountPercent"
                inputmode="numeric"
                placeholder="1–100，默认 80"
              >
                <template #append>%</template>
              </el-input>
              <p class="form-hint">
                1–100 的整数，80 表示 8 折；仅作用于会员单篇购买，不与活动价叠加。
              </p>
            </el-form-item>
            <el-form-item
              label="每月免费额度"
              required
              :error="fieldErrorText(fieldErrors, 'monthly_free_quota')"
            >
              <el-input
                v-model="form.monthlyFreeQuota"
                inputmode="numeric"
                placeholder="大于等于 0，0 表示关闭"
              >
                <template #append>篇</template>
              </el-input>
              <p class="form-hint">大于等于 0 的整数；0 表示未配置/不启用。</p>
            </el-form-item>
          </div>
          <el-form-item label="免费额度开关" :error="fieldErrorText(fieldErrors, 'free_quota_enabled')">
            <el-switch
              v-model="form.freeQuotaEnabled"
              active-text="启用"
              inactive-text="关闭"
            />
            <p class="form-hint">免费额度开关（默认关闭）；仅定义配置与展示，不定义领取或消耗规则。</p>
          </el-form-item>
        </el-form>
        <div class="settings-actions">
          <el-button
            type="primary"
            :loading="saving"
            :disabled="!canManage || loading || !!loadError"
            @click="handleSave"
          >
            保存设置
          </el-button>
          <span class="muted">保存需具有 setting.manage 权限</span>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.settings-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.settings-actions {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  padding-top: var(--space-2);
  border-top: 1px solid var(--line-2);
}
</style>
