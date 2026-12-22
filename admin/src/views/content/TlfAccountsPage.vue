<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  Check,
  CirclePlus,
  Link,
  Refresh,
  Setting,
  User,
  Warning,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  getTlfProxyRegions,
  listTlfAccounts,
  probeTlfAccounts,
  revokeTlfAccount,
  syncTlfAccount,
  syncTlfAccountsBatch,
  type TlfAccount,
  type TlfAccountStatus,
  type TlfProxyRegionsResponse,
} from '@/api/content-flow'
import {
  getPlatformName,
  getVisiblePlatforms,
  isOverseaPlatform,
  platformToneClass,
} from './contentUtils'
import TlfAuthDialog from './components/TlfAuthDialog.vue'
import TlfRegionDialog from './components/TlfRegionDialog.vue'
import TlfRiskDialog, { type RiskAccountRef } from './components/TlfRiskDialog.vue'

type Filter = 'all' | 'domestic' | 'oversea' | string
type RegionBehavior = 'remember' | 'ask'

const REGION_BEHAVIOR_KEY = 'content-flow:region-behavior'
const REGION_BEHAVIOR_DEFAULT: RegionBehavior = 'ask'

const STATUS_LABEL: Record<TlfAccountStatus, string> = {
  active: '正常',
  expired: '登录过期',
  revoked: '已撤销',
}

function getRegionBehavior(): RegionBehavior {
  try {
    const raw = window.localStorage.getItem(REGION_BEHAVIOR_KEY)
    return raw === 'remember' ? 'remember' : 'ask'
  } catch {
    return REGION_BEHAVIOR_DEFAULT
  }
}

function setRegionBehavior(value: RegionBehavior): void {
  try {
    window.localStorage.setItem(REGION_BEHAVIOR_KEY, value)
  } catch {
    /* 本地存储不可用时忽略 */
  }
}

const visiblePlatforms = getVisiblePlatforms()

const accounts = ref<TlfAccount[]>([])
const loading = ref(false)
const error = ref('')
const filter = ref<Filter>('all')

const authOpen = ref(false)
const reauthPlatform = ref<string | undefined>(undefined)
const authRegion = ref<string | undefined>(undefined)

const regionDialogOpen = ref(false)
const regionData = ref<TlfProxyRegionsResponse | null>(null)
const pendingPlatform = ref<string | undefined>(undefined)
const preparingAuth = ref(false)

const settingsOpen = ref(false)
const behavior = ref<RegionBehavior>(getRegionBehavior())

const syncingIds = ref<Set<string>>(new Set())
const checkingAll = ref(false)
const checkProgress = ref<{ done: number; total: number } | null>(null)
const revokeTarget = ref<TlfAccount | null>(null)
const revoking = ref(false)
const riskAccount = ref<RiskAccountRef | null>(null)

const filtered = computed(() =>
  accounts.value.filter((a) => {
    if (filter.value === 'all') return true
    const oversea = isOverseaPlatform(a.platform_code)
    if (filter.value === 'domestic') return !oversea
    if (filter.value === 'oversea') return oversea
    return a.platform_code === filter.value
  }),
)

const authDefaultPlatform = computed(() => {
  if (reauthPlatform.value) return reauthPlatform.value
  if (filter.value === 'all' || filter.value === 'domestic' || filter.value === 'oversea') {
    return visiblePlatforms.find((p) => {
      if (filter.value === 'domestic') return !isOverseaPlatform(p.code)
      if (filter.value === 'oversea') return isOverseaPlatform(p.code)
      return true
    })?.code
  }
  return filter.value
})

async function loadAccounts(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    accounts.value = await listTlfAccounts()
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载账号失败')
  } finally {
    loading.value = false
  }
}

async function handleCheckAll(): Promise<void> {
  const ids = accounts.value.map((a) => a.id)
  if (ids.length === 0) {
    ElMessage.error('暂无账号可检查')
    return
  }
  checkingAll.value = true
  checkProgress.value = { done: 0, total: ids.length }
  const CHUNK = 20
  let expiredCnt = 0
  let errorCnt = 0
  try {
    for (let i = 0; i < ids.length; i += CHUNK) {
      const chunk = ids.slice(i, i + CHUNK)
      const results = await syncTlfAccountsBatch(chunk)
      const byId = new Map(results.map((r) => [r.id, r]))
      accounts.value = accounts.value.map((a) => {
        const fresh = byId.get(a.id)
        return fresh ? { ...a, ...fresh } : a
      })
      for (const r of results) {
        if (r.login_check === 'expired') expiredCnt += 1
        else if (r.login_check === 'error') errorCnt += 1
      }
      checkProgress.value = { done: Math.min(i + CHUNK, ids.length), total: ids.length }
    }
    ElMessage.success(
      `已检查 ${ids.length} 个账号：${expiredCnt} 个登录失效` +
        (errorCnt ? `，${errorCnt} 个检测异常（可稍后重试）` : ''),
    )
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '批量检查失败'))
  } finally {
    checkingAll.value = false
    checkProgress.value = null
  }
}

async function handleSync(id: string): Promise<void> {
  const next = new Set(syncingIds.value)
  next.add(id)
  syncingIds.value = next
  try {
    const fresh = await syncTlfAccount(id)
    accounts.value = accounts.value.map((a) => (a.id === fresh.id ? fresh : a))
    if (fresh.login_check === 'expired') {
      ElMessage.error('该账号登录已失效，请重新扫码授权')
    } else if (fresh.login_check === 'error') {
      ElMessage.error('登录态检测异常（可能被平台风控临时限制），当前状态未更新，请稍后重试')
    } else {
      ElMessage.success('已同步')
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '同步失败'))
  } finally {
    const rest = new Set(syncingIds.value)
    rest.delete(id)
    syncingIds.value = rest
  }
}

function openAuth(platform: string | undefined, region: string | undefined): void {
  reauthPlatform.value = platform
  authRegion.value = region
  authOpen.value = true
}

async function startAddAccount(platform: string | undefined): Promise<void> {
  if (platform && isOverseaPlatform(platform)) {
    openAuth(platform, undefined)
    return
  }
  preparingAuth.value = true
  try {
    const data = await getTlfProxyRegions()
    if (!data.regions || data.regions.length === 0) {
      openAuth(platform, undefined)
      return
    }
    const lastUsable =
      !!data.last_selected_region && data.regions.includes(data.last_selected_region)
    if (getRegionBehavior() === 'remember' && lastUsable) {
      openAuth(platform, data.last_selected_region ?? undefined)
      return
    }
    regionData.value = data
    pendingPlatform.value = platform
    regionDialogOpen.value = true
  } catch {
    openAuth(platform, undefined)
  } finally {
    preparingAuth.value = false
  }
}

function handleRegionConfirm(region: string, remember: boolean): void {
  const beh: RegionBehavior = remember ? 'remember' : 'ask'
  setRegionBehavior(beh)
  behavior.value = beh
  regionDialogOpen.value = false
  openAuth(pendingPlatform.value, region)
}

function handleBehaviorChange(value: RegionBehavior): void {
  behavior.value = value
  setRegionBehavior(value)
}

function onAuthSuccess(acc: TlfAccount): void {
  accounts.value = [acc, ...accounts.value.filter((a) => a.id !== acc.id)]
}

async function handleRevoke(): Promise<void> {
  if (!revokeTarget.value || revoking.value) return
  const target = revokeTarget.value
  revoking.value = true
  try {
    await revokeTlfAccount(target.id)
    accounts.value = accounts.value.filter((a) => a.id !== target.id)
    ElMessage.success('账号已删除')
    revokeTarget.value = null
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败'))
  } finally {
    revoking.value = false
  }
}

async function confirmRevoke(account: TlfAccount): Promise<void> {
  try {
    await ElMessageBox.confirm(
      '将同步撤销云端授权并从本地列表移除，无法用于后续发布。历史发布任务的账号快照保留不受影响。',
      '删除该账号？',
      { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  revokeTarget.value = account
  await handleRevoke()
}

function openRisk(account: TlfAccount): void {
  riskAccount.value = {
    id: account.id,
    platform_code: account.platform_code,
    platform_user_name: account.platform_user_name,
    platform_user_id: account.platform_user_id,
  }
}

function formatDate(value: string | null): string {
  if (!value) return '-'
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? value : d.toLocaleString()
}

function statusTone(status: TlfAccountStatus): string {
  if (status === 'active') return 'tone-emerald'
  if (status === 'expired') return 'tone-amber'
  return 'tone-rose'
}

onMounted(() => {
  void loadAccounts()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>国内分发账号</h1>
        <p class="sub">扫码授权抖音、小红书等社媒账号，支持云端托管</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Setting" title="授权设置" @click="settingsOpen = true" />
        <el-button
          :icon="Refresh"
          :loading="checkingAll"
          :disabled="accounts.length === 0"
          @click="handleCheckAll"
        >
          {{
            checkingAll
              ? `检查中 ${checkProgress ? `${checkProgress.done}/${checkProgress.total}` : ''}`
              : '批量检查状态'
          }}
        </el-button>
        <el-button type="primary" :icon="CirclePlus" :loading="preparingAuth" @click="startAddAccount(undefined)">
          添加账号
        </el-button>
      </div>
    </header>

    <div class="card account-card">
      <div class="filter-block">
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
            :class="{ 'is-active': filter === item.value }"
            @click="filter = item.value"
          >
            {{ item.label }}
          </button>
        </div>
        <div class="platform-chips">
          <button
            v-for="p in visiblePlatforms"
            :key="p.code"
            type="button"
            class="platform-chip"
            :class="{ 'is-active': filter === p.code }"
            @click="filter = p.code"
          >
            <span class="platform-dot" :class="platformToneClass(p.code)">
              {{ p.name.slice(0, 1) }}
            </span>
            {{ p.name }}
          </button>
        </div>
      </div>

      <div v-if="loading" class="content-state">
        <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
        <span>加载中…</span>
      </div>

      <div v-else-if="error" class="content-state is-error">
        <el-icon class="content-state-icon"><Warning /></el-icon>
        <span>{{ error }}</span>
        <el-button :icon="Refresh" @click="loadAccounts">重试</el-button>
      </div>

      <div v-else-if="filtered.length === 0" class="content-state">
        <el-icon class="content-state-icon"><User /></el-icon>
        <p class="empty-title">还没有账号</p>
        <p class="content-muted">
          {{ filter === 'all' ? '点击右上角「添加账号」发起首次授权。' : '该平台下还没有授权账号。' }}
        </p>
      </div>

      <el-table v-else :data="filtered" row-key="id" class="account-table">
        <el-table-column label="账号" min-width="220">
          <template #default="{ row }">
            <div class="account-cell">
              <img v-if="row.platform_avatar" :src="row.platform_avatar" alt="" class="account-avatar" />
              <span v-else class="account-avatar account-avatar--fallback">
                {{ (row.platform_user_name ?? row.platform_user_id ?? '?').slice(0, 1) }}
              </span>
              <div class="account-meta">
                <p class="account-name">{{ row.platform_user_name ?? row.platform_user_id }}</p>
                <p class="account-id">{{ row.platform_user_id }}</p>
              </div>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="平台" min-width="150">
          <template #default="{ row }">
            <div class="platform-cell">
              <span class="content-badge" :class="platformToneClass(row.platform_code)">
                {{ getPlatformName(row.platform_code) }}
              </span>
              <span v-if="isOverseaPlatform(row.platform_code)" class="content-badge tone-amber">海外</span>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="120">
          <template #default="{ row }">
            <span class="content-badge" :class="statusTone(row.status)">
              {{ STATUS_LABEL[row.status as TlfAccountStatus] ?? row.status }}
            </span>
          </template>
        </el-table-column>
        <el-table-column label="最近授权" min-width="170">
          <template #default="{ row }">
            <span class="content-muted">{{ formatDate(row.last_authed_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" min-width="360" align="right">
          <template #default="{ row }">
            <div class="row-actions">
              <el-link
                v-if="row.platform_home_url"
                :href="row.platform_home_url"
                target="_blank"
                rel="noopener noreferrer"
                type="primary"
              >
                <el-icon><Link /></el-icon>
                {{ row.home_url_is_profile ? '主页' : '平台' }}
              </el-link>
              <el-button
                v-if="row.status === 'expired'"
                size="small"
                :icon="Refresh"
                :disabled="preparingAuth"
                @click="startAddAccount(row.platform_code)"
              >
                重新授权
              </el-button>
              <el-button
                v-if="row.platform_code === 'DouYin' && row.status === 'active'"
                size="small"
                :icon="Warning"
                @click="openRisk(row)"
              >
                风控
              </el-button>
              <el-button
                v-if="row.status !== 'revoked'"
                size="small"
                :icon="Refresh"
                :loading="syncingIds.has(row.id)"
                @click="handleSync(row.id)"
              >
                检查状态
              </el-button>
              <el-button size="small" type="danger" plain @click="confirmRevoke(row)">删除</el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <TlfRiskDialog
      :model-value="!!riskAccount"
      :account="riskAccount"
      @update:model-value="(v: boolean) => !v && (riskAccount = null)"
    />

    <TlfRegionDialog
      v-model="regionDialogOpen"
      :regions="regionData?.regions ?? []"
      :last-selected-region="regionData?.last_selected_region ?? null"
      :default-remember="behavior === 'remember'"
      @confirm="handleRegionConfirm"
    />

    <TlfAuthDialog
      v-model="authOpen"
      :default-platform-code="authDefaultPlatform"
      :region="authRegion"
      :existing-account-ids="accounts.map((a) => a.id)"
      @success="onAuthSuccess"
    />

    <el-dialog v-model="settingsOpen" title="授权设置" width="440px">
      <p class="content-muted settings-desc">添加新授权账号时是否每次选择代理网络区域。</p>
      <p class="settings-label">添加新授权账号行为</p>
      <div class="behavior-list">
        <button
          v-for="opt in [
            {
              value: 'remember' as const,
              label: '使用上次选择的网络区域',
              desc: '有可用的上次区域则直接使用，不再弹窗',
            },
            {
              value: 'ask' as const,
              label: '弹窗选择网络区域',
              desc: '每次添加账号都弹窗选择',
            },
          ]"
          :key="opt.value"
          type="button"
          class="behavior-option"
          :class="{ 'is-active': behavior === opt.value }"
          @click="handleBehaviorChange(opt.value)"
        >
          <span class="behavior-radio" :class="{ 'is-active': behavior === opt.value }">
            <el-icon v-if="behavior === opt.value"><Check /></el-icon>
          </span>
          <span class="behavior-text">
            <span class="behavior-label">{{ opt.label }}</span>
            <span class="behavior-desc">{{ opt.desc }}</span>
          </span>
        </button>
      </div>
      <template #footer>
        <el-button type="primary" @click="settingsOpen = false">完成</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.account-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.filter-block {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.region-tabs {
  display: inline-flex;
  align-self: flex-start;
  padding: 2px;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-btn);
}

.region-tab {
  padding: 4px 12px;
  color: var(--muted);
  font-size: var(--font-size-xs);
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

.platform-chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.platform-chip {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  padding: 4px 10px;
  color: var(--muted);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-medium);
  background: transparent;
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.platform-chip.is-active {
  color: var(--primary-deep);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.platform-dot {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  font-size: 9px;
  font-weight: var(--font-weight-semibold);
  border-radius: var(--radius-pill);
  background: var(--primary-soft);
  color: var(--primary-deep);
}

.empty-title {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.account-cell {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.account-avatar {
  width: 36px;
  height: 36px;
  border-radius: var(--radius-pill);
  object-fit: cover;
  flex-shrink: 0;
}

.account-avatar--fallback {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
}

.account-meta {
  min-width: 0;
}

.account-name {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.account-id {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.platform-cell {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.row-actions {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: var(--space-2);
}

.settings-desc {
  margin: 0 0 var(--space-3);
}

.settings-label {
  margin: 0 0 var(--space-2);
  color: var(--text-2);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.behavior-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.behavior-option {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
  width: 100%;
  padding: var(--space-3);
  text-align: left;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.behavior-option.is-active {
  border-color: var(--primary);
  background: var(--primary-soft);
}

.behavior-radio {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  margin-top: 2px;
  flex-shrink: 0;
  color: var(--on-primary);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
}

.behavior-radio.is-active {
  background: var(--primary);
  border-color: var(--primary);
}

.behavior-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.behavior-label {
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.behavior-desc {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}
</style>
