<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage } from 'element-plus'
import {
  Coin,
  CopyDocument,
  Present,
  Link,
  Refresh,
  User,
  UserFilled,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  getReferralMe,
  listReferrals,
  type ReferralListItem,
  type ReferralOverview,
} from '@/api/content-flow'

const overview = ref<ReferralOverview | null>(null)
const loading = ref(true)
const error = ref('')

const list = ref<ReferralListItem[]>([])
const listLoading = ref(true)
const listError = ref('')

const code = computed(() => overview.value?.invitation_code ?? '')
const inviteLink = computed(() =>
  code.value ? `${window.location.origin}/register?invitation_code=${code.value}` : '',
)
const registerReward = computed(() => overview.value?.register_reward ?? null)
const rechargeReward = computed(() => overview.value?.recharge_reward ?? null)

async function copyText(text: string, label: string): Promise<void> {
  if (!text) return
  try {
    await navigator.clipboard.writeText(text)
    ElMessage.success(`${label}已复制`)
  } catch {
    ElMessage.error('复制失败，请手动复制')
  }
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    overview.value = await getReferralMe()
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载邀请信息失败')
  } finally {
    loading.value = false
  }
}

async function loadList(): Promise<void> {
  listLoading.value = true
  listError.value = ''
  try {
    const res = await listReferrals(1, 50)
    list.value = res.items ?? []
  } catch (err) {
    listError.value = contentFlowErrorText(err, '加载邀请列表失败')
  } finally {
    listLoading.value = false
  }
}

function formatDate(value: string | null): string {
  if (!value) return ''
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? value : d.toLocaleString('zh-CN', { hour12: false })
}

onMounted(() => {
  void load()
  void loadList()
})
</script>

<template>
  <section class="page">
    <div class="hero-card">
      <span class="hero-eyebrow">
        <el-icon><Present /></el-icon>
        邀请有礼
      </span>
      <h1 class="hero-title">邀请好友注册，领取一阶与二阶奖励</h1>
      <p class="hero-desc">
        好友通过你的专属链接注册后可领取一阶奖励；好友后续充值后，将按活动规则触发二阶充值奖励。
      </p>
    </div>

    <div class="card invite-card">
      <div v-if="loading" class="content-state">
        <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
        <span>加载中…</span>
      </div>
      <div v-else-if="error" class="content-state is-error">
        <span>{{ error }}</span>
        <el-button :icon="Refresh" @click="load">重试</el-button>
      </div>
      <div v-else class="invite-grid">
        <div class="code-block">
          <p class="block-label">专属邀请码</p>
          <div class="code-row">
            <span class="code-value content-mono">{{ code || '—' }}</span>
            <el-button size="small" :icon="CopyDocument" :disabled="!code" @click="copyText(code, '邀请码')">
              复制
            </el-button>
          </div>
        </div>
        <div class="code-block">
          <p class="block-label">邀请链接</p>
          <div class="link-value">{{ inviteLink || '—' }}</div>
          <div class="link-actions">
            <el-button
              type="primary"
              size="small"
              :icon="Link"
              :disabled="!inviteLink"
              @click="copyText(inviteLink, '邀请链接')"
            >
              复制链接
            </el-button>
          </div>
        </div>
      </div>
    </div>

    <div v-if="registerReward || rechargeReward" class="rule-grid">
      <div class="rule-card">
        <span class="rule-icon"><el-icon><Link /></el-icon></span>
        <p class="rule-title">分享专属链接</p>
        <p class="rule-desc">好友通过你的链接注册后自动绑定邀请关系</p>
      </div>
      <div class="rule-card" :class="{ 'is-highlight': !!registerReward }">
        <span class="rule-icon"><el-icon><UserFilled /></el-icon></span>
        <p class="rule-title">注册领取一阶奖励</p>
        <p class="rule-desc">
          {{
            registerReward
              ? `好友完成注册即发放 ${registerReward.name}（+${registerReward.points} 积分）`
              : '好友完成注册即可领取一阶奖励'
          }}
        </p>
      </div>
      <div v-if="rechargeReward" class="rule-card is-highlight">
        <span class="rule-icon"><el-icon><Coin /></el-icon></span>
        <p class="rule-title">充值领取二阶奖励</p>
        <p class="rule-desc">
          好友首次充值后发放 {{ rechargeReward.name }}（+{{ rechargeReward.points }} 积分）
        </p>
      </div>
    </div>

    <div class="stat-row">
      <div class="stat-card">
        <span class="stat-label">已邀请</span>
        <span class="stat-value">{{ overview?.stats.invited_count ?? 0 }}</span>
      </div>
      <div class="stat-card">
        <span class="stat-label">已发放奖励</span>
        <span class="stat-value is-amber">{{ overview?.stats.rewarded_count ?? 0 }}</span>
      </div>
    </div>

    <div class="card list-card">
      <div class="list-head">
        <div>
          <h2 class="content-section-title">邀请列表</h2>
          <p class="content-muted">好友注册 / 充值后才会出现一条记录</p>
        </div>
        <el-button size="small" :icon="Refresh" :loading="listLoading" @click="loadList">刷新</el-button>
      </div>

      <div v-if="listLoading" class="content-state">
        <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
        <span>加载中…</span>
      </div>
      <div v-else-if="listError" class="content-state is-error">
        <span>{{ listError }}</span>
        <el-button :icon="Refresh" @click="loadList">重试</el-button>
      </div>
      <div v-else-if="list.length === 0" class="content-state">
        <el-icon class="content-state-icon"><User /></el-icon>
        <span>还没有邀请记录，快分享你的链接吧</span>
      </div>
      <ul v-else class="invite-list">
        <li v-for="it in list" :key="it.id" class="invite-item">
          <div class="invite-user">
            <span class="user-avatar">{{ (it.nickname || it.identity || '友').charAt(0).toUpperCase() }}</span>
            <div class="user-meta">
              <p class="user-name">{{ it.nickname || '好友' }}</p>
              <p class="user-sub">
                {{ it.identity || '—' }}{{ it.created_at ? ` · ${formatDate(it.created_at)}` : '' }}
              </p>
            </div>
          </div>
          <span
            v-if="it.recharge_granted"
            class="content-badge tone-sky"
          >
            二阶奖励已发放
          </span>
          <span
            v-else-if="it.register_granted"
            class="content-badge tone-emerald"
          >
            一阶奖励已发放
          </span>
          <span v-else class="content-badge tone-muted">已注册</span>
        </li>
      </ul>
    </div>
  </section>
</template>

<style scoped>
.hero-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-6);
  background: var(--primary-soft);
  border: 1px solid var(--line);
  border-radius: var(--radius);
}

.hero-eyebrow {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  color: var(--amber-deep);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.hero-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-xl);
  font-weight: var(--font-weight-semibold);
}

.hero-desc {
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-sm);
  line-height: 1.7;
}

.invite-card,
.list-card {
  padding: var(--space-5);
}

.invite-grid {
  display: grid;
  grid-template-columns: minmax(0, 280px) minmax(0, 1fr);
  gap: var(--space-5);
}

.code-block {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.block-label {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.code-row {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.code-value {
  flex: 1;
  padding: var(--space-2) var(--space-3);
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
  letter-spacing: 0.08em;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.link-value {
  padding: var(--space-2) var(--space-3);
  color: var(--text-2);
  font-size: var(--font-size-xs);
  word-break: break-all;
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.link-actions {
  display: flex;
  gap: var(--space-2);
}

.rule-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-4);
}

.rule-card {
  padding: var(--space-4);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
}

.rule-card.is-highlight {
  border-color: var(--amber);
  background: var(--amber-soft);
}

.rule-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  color: var(--amber-deep);
  font-size: 18px;
  background: var(--amber-soft);
  border-radius: var(--radius-sm);
}

.rule-title {
  margin: var(--space-2) 0 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.rule-desc {
  margin: var(--space-1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.6;
}

.list-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-3);
  margin-bottom: var(--space-4);
}

.invite-list {
  display: flex;
  flex-direction: column;
  margin: 0;
  padding: 0;
  list-style: none;
}

.invite-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  padding: var(--space-3) 0;
  border-bottom: 1px solid var(--line-2);
}

.invite-item:last-child {
  border-bottom: 0;
}

.invite-user {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  min-width: 0;
}

.user-avatar {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  flex-shrink: 0;
  color: var(--amber-deep);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  background: var(--amber-soft);
  border-radius: var(--radius-pill);
}

.user-meta {
  min-width: 0;
}

.user-name {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.user-sub {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.is-amber {
  color: var(--amber-deep);
}

@media (max-width: 900px) {
  .invite-grid,
  .rule-grid {
    grid-template-columns: 1fr;
  }
}
</style>
