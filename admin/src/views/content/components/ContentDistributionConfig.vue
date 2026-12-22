<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { Check, Compass, Refresh, Warning } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  getTlfCategories,
  listTlfAccounts,
  type TlfAccount,
  type TlfCategoryNode,
} from '@/api/content-flow'
import {
  getPlatformName,
  getVisiblePlatforms,
  isOverseaPlatform,
  platformToneClass,
} from '../contentUtils'
import {
  categoryRequirement,
  getKindForPlatform,
  kindLabel,
  platformSupports,
  type DistributionDraft,
  type PublishKind,
} from '../distribution'

const props = withDefaults(
  defineProps<{
    modelValue: DistributionDraft
    allowedKinds: PublishKind[]
    disabled?: boolean
  }>(),
  { disabled: false },
)

const emit = defineEmits<{
  'update:modelValue': [value: DistributionDraft]
}>()

type RegionFilter = 'all' | 'domestic' | 'oversea'

const region = ref<RegionFilter>('all')
const accounts = ref<TlfAccount[]>([])
const accountsLoading = ref(false)
const accountsLoaded = ref(false)
const accountsError = ref('')

const categoryOpts = reactive<Record<string, TlfCategoryNode[]>>({})
const categoryLoading = reactive<Record<string, boolean>>({})
const categoryError = reactive<Record<string, string>>({})
const categoryLoaded = reactive<Record<string, boolean>>({})

const compatiblePlatforms = computed(() =>
  getVisiblePlatforms().filter((p) => props.allowedKinds.some((kind) => platformSupports(p.code, kind))),
)

const shownPlatforms = computed(() =>
  compatiblePlatforms.value.filter((p) => {
    if (region.value === 'domestic') return !isOverseaPlatform(p.code)
    if (region.value === 'oversea') return isOverseaPlatform(p.code)
    return true
  }),
)

const boundPlatforms = computed(() => new Set(accounts.value.map((a) => a.platform_code)))
const selectedPlatforms = computed(() => props.modelValue.platforms)

const kindByPlatform = computed(() => {
  const map: Record<string, PublishKind> = {}
  for (const code of selectedPlatforms.value) {
    const kind = getKindForPlatform(code, props.allowedKinds)
    if (kind) map[code] = kind
  }
  return map
})

const categoryPlatforms = computed(() =>
  selectedPlatforms.value.filter((code) => {
    const kind = kindByPlatform.value[code]
    return !!kind && categoryRequirement(code, kind) !== 'none'
  }),
)

const allOversea = computed(
  () => selectedPlatforms.value.length > 0 && selectedPlatforms.value.every(isOverseaPlatform),
)

function update(patch: Partial<DistributionDraft>): void {
  emit('update:modelValue', { ...props.modelValue, ...patch })
}

function poolOf(code: string): TlfAccount[] {
  return accounts.value.filter((a) => a.platform_code === code)
}

function selectedOf(code: string): string[] {
  return props.modelValue.accounts[code] ?? []
}

async function loadAccounts(): Promise<void> {
  accountsLoading.value = true
  accountsError.value = ''
  try {
    accounts.value = await listTlfAccounts({ status: 'active' })
    accountsLoaded.value = true
  } catch (err) {
    accountsError.value = contentFlowErrorText(err, '加载分发账号失败')
  } finally {
    accountsLoading.value = false
  }
}

function togglePlatform(code: string): void {
  if (props.disabled) return
  const exists = props.modelValue.platforms.includes(code)
  if (exists) {
    const nextPlatforms = props.modelValue.platforms.filter((c) => c !== code)
    const nextAccounts = { ...props.modelValue.accounts }
    delete nextAccounts[code]
    update({ platforms: nextPlatforms, accounts: nextAccounts })
  } else {
    update({ platforms: [...props.modelValue.platforms, code] })
  }
}

function selectAll(): void {
  if (props.disabled) return
  update({ platforms: compatiblePlatforms.value.map((p) => p.code) })
}

function clearAll(): void {
  if (props.disabled) return
  update({ platforms: [], accounts: {}, category: {} })
}

function toggleAccount(code: string, id: string): void {
  if (props.disabled) return
  const cur = selectedOf(code)
  const next = cur.includes(id) ? cur.filter((item) => item !== id) : [...cur, id]
  update({ accounts: { ...props.modelValue.accounts, [code]: next } })
}

function toggleAllAccounts(code: string): void {
  if (props.disabled) return
  const pool = poolOf(code)
  const cur = selectedOf(code)
  const next = cur.length === pool.length ? [] : pool.map((a) => a.id)
  update({ accounts: { ...props.modelValue.accounts, [code]: next } })
}

function setCategory(code: string, l1: TlfCategoryNode | null, l2: TlfCategoryNode | null): void {
  if (props.disabled) return
  update({ category: { ...props.modelValue.category, [code]: { l1, l2 } } })
}

function onL1Change(code: string, id: string): void {
  const node = (categoryOpts[code] ?? []).find((item) => item.yixiaoerId === id) ?? null
  setCategory(code, node, null)
}

function onL2Change(code: string, id: string): void {
  const sel = props.modelValue.category[code]
  if (!sel?.l1) return
  const node = (sel.l1.child ?? []).find((item) => item.yixiaoerId === id) ?? null
  setCategory(code, sel.l1, node)
}

async function loadCategories(code: string): Promise<void> {
  if (categoryLoading[code] || categoryLoaded[code]) return
  const pool = poolOf(code)
  const kind = kindByPlatform.value[code]
  if (pool.length === 0 || !kind) return
  categoryLoading[code] = true
  categoryError[code] = ''
  try {
    const list = await getTlfCategories(pool[0].id, kind)
    categoryOpts[code] = list || []
    categoryLoaded[code] = true
    if (list.length > 0 && categoryRequirement(code, kind) === 'required' && !props.modelValue.category[code]?.l1) {
      const l1 = list[0]
      const l2 = l1.child && l1.child.length > 0 ? l1.child[0] : null
      setCategory(code, l1, l2)
    }
  } catch (err) {
    categoryError[code] = contentFlowErrorText(err, '分类加载失败')
    categoryOpts[code] = []
  } finally {
    categoryLoading[code] = false
  }
}

watch(
  () => [categoryPlatforms.value.join(','), accounts.value.length] as const,
  () => {
    if (!accountsLoaded.value) return
    for (const code of categoryPlatforms.value) {
      void loadCategories(code)
    }
  },
)

function specText(code: string): string {
  const kind = kindByPlatform.value[code]
  if (!kind) return ''
  return kindLabel(kind)
}

onMounted(() => {
  void loadAccounts()
})
</script>

<template>
  <div class="dist-config">
    <div class="dist-block">
      <div class="block-head">
        <div>
          <h3 class="block-title">目标平台（已选 {{ selectedPlatforms.length }} / {{ compatiblePlatforms.length }}）</h3>
          <p class="block-desc">点击卡片切换选中；支持多选，一份内容可一次发布到多个平台</p>
        </div>
        <div class="block-actions">
          <el-button link type="primary" size="small" :disabled="disabled" @click="selectAll">全选</el-button>
          <el-button link size="small" :disabled="disabled || selectedPlatforms.length === 0" @click="clearAll">清空</el-button>
        </div>
      </div>

      <div v-if="accountsError" class="dist-error">
        <span>{{ accountsError }}</span>
        <el-button link type="primary" size="small" @click="loadAccounts">重试</el-button>
      </div>

      <div class="region-tabs">
        <button type="button" class="region-btn" :class="{ 'is-active': region === 'all' }" @click="region = 'all'">全部</button>
        <button type="button" class="region-btn" :class="{ 'is-active': region === 'domestic' }" @click="region = 'domestic'">国内平台</button>
        <button type="button" class="region-btn" :class="{ 'is-active': region === 'oversea' }" @click="region = 'oversea'">
          <el-icon><Compass /></el-icon> 海外平台
        </button>
      </div>

      <div v-if="compatiblePlatforms.length === 0" class="dist-empty">没有支持此内容类型的平台</div>
      <div v-else-if="shownPlatforms.length === 0" class="dist-empty">该区域暂无支持此内容类型的平台</div>
      <div v-else class="platform-grid">
        <button
          v-for="platform in shownPlatforms"
          :key="platform.code"
          type="button"
          class="platform-card"
          :class="{ 'is-active': selectedPlatforms.includes(platform.code) }"
          :disabled="disabled"
          @click="togglePlatform(platform.code)"
        >
          <span class="platform-head">
            <span class="platform-avatar" :class="platformToneClass(platform.code)">
              {{ platform.name.slice(0, 1) }}
            </span>
            <span class="platform-name">{{ platform.name }}</span>
            <span v-if="boundPlatforms.has(platform.code)" class="platform-bound">
              <el-icon><Check /></el-icon> 已绑定
            </span>
            <span v-if="isOverseaPlatform(platform.code)" class="platform-oversea">全球</span>
          </span>
          <span class="platform-kinds">
            <span
              v-for="kind in allowedKinds.filter((k) => platformSupports(platform.code, k))"
              :key="kind"
              class="kind-chip"
              :class="{ 'is-main': kind === allowedKinds[0] }"
            >
              {{ kindLabel(kind) }}
            </span>
          </span>
        </button>
      </div>

      <p v-if="selectedPlatforms.some(isOverseaPlatform)" class="oversea-tip">
        <el-icon><Compass /></el-icon>
        海外平台内容由云端代发，发布无需本地 VPN（仅首次授权账号时需要能访问该平台）。
      </p>
    </div>

    <div v-if="categoryPlatforms.length > 0" class="dist-block">
      <div class="block-head">
        <div>
          <h3 class="block-title">内容分类</h3>
          <p class="block-desc">部分平台发布需选择分类；标「必填」的平台未选无法提交</p>
        </div>
      </div>
      <div class="category-list">
        <div v-for="code in categoryPlatforms" :key="code" class="category-card">
          <div class="category-head">
            <span class="category-name">{{ getPlatformName(code) }}</span>
            <span
              v-if="categoryRequirement(code, kindByPlatform[code]) === 'required' && !modelValue.category[code]?.l1"
              class="category-required"
            >
              <el-icon><Warning /></el-icon> 分类必填，请选择
            </span>
            <span v-else class="content-muted">分类可选</span>
          </div>
          <p v-if="accountsLoading && !accountsLoaded" class="content-muted">账号加载中…</p>
          <p v-else-if="poolOf(code).length === 0" class="content-muted">该平台暂无可用账号，请先到「国内分发账号」授权</p>
          <p v-else-if="categoryLoading[code]" class="content-muted">分类加载中…</p>
          <p v-else-if="(categoryOpts[code] ?? []).length === 0 && categoryError[code]" class="category-error">
            <span>
              分类加载失败：{{ categoryError[code] }}
              <template v-if="categoryRequirement(code, kindByPlatform[code]) === 'required'">
                ，该平台分类必填，请重新授权账号后重试。
              </template>
            </span>
            <el-button link type="primary" size="small" @click="loadCategories(code)">重试</el-button>
          </p>
          <p v-else-if="(categoryOpts[code] ?? []).length === 0" class="content-muted">该平台暂无可选分类</p>
          <div v-else class="category-selects">
            <el-select
              :model-value="modelValue.category[code]?.l1?.yixiaoerId ?? ''"
              placeholder="选择一级分类"
              :disabled="disabled"
              class="category-select"
              @update:model-value="(value: unknown) => onL1Change(code, String(value ?? ''))"
            >
              <el-option v-for="opt in categoryOpts[code] ?? []" :key="opt.yixiaoerId" :label="opt.yixiaoerName" :value="opt.yixiaoerId" />
            </el-select>
            <el-select
              v-if="(modelValue.category[code]?.l1?.child ?? []).length > 0"
              :model-value="modelValue.category[code]?.l2?.yixiaoerId ?? ''"
              placeholder="选择二级分类"
              :disabled="disabled"
              class="category-select"
              @update:model-value="(value: unknown) => onL2Change(code, String(value ?? ''))"
            >
              <el-option
                v-for="opt in modelValue.category[code]?.l1?.child ?? []"
                :key="opt.yixiaoerId"
                :label="opt.yixiaoerName"
                :value="opt.yixiaoerId"
              />
            </el-select>
          </div>
        </div>
      </div>
    </div>

    <div v-if="selectedPlatforms.includes('Reddit')" class="dist-block">
      <div class="block-head">
        <div>
          <h3 class="block-title">Reddit 版块</h3>
          <p class="block-desc">Reddit 发帖必须指定目标版块（subreddit），所有选中的 Reddit 账号都发到这个版块</p>
        </div>
      </div>
      <el-input
        :model-value="modelValue.redditSubreddit"
        placeholder="例如：test（不含 r/ 前缀）"
        :disabled="disabled"
        class="reddit-input"
        @update:model-value="(value: string) => update({ redditSubreddit: value })"
      />
      <p v-if="!modelValue.redditSubreddit.trim()" class="category-error">请填写 Reddit 版块名，否则该平台无法发布</p>
    </div>

    <div class="dist-block">
      <div class="block-head">
        <div>
          <h3 class="block-title">批量设置</h3>
          <p class="block-desc">
            {{ allOversea ? '海外平台按平台默认规则发布' : selectedPlatforms.length > 1 ? '勾选项对所有选中平台生效，不支持的平台后端自动忽略' : '勾选项对该平台生效' }}
          </p>
        </div>
      </div>

      <div v-if="allOversea" class="dist-empty">
        海外平台（X / LinkedIn / Facebook / Reddit / Instagram / YouTube）按平台默认发布，无需可见性 / 原创 / AI 声明等设置。
      </div>
      <template v-else>
        <div class="setting-grid">
          <label class="setting-card">
            <el-checkbox
              :model-value="modelValue.original"
              :disabled="disabled"
              @update:model-value="(value: boolean) => update({ original: Boolean(value) })"
            >
              开启原创声明
            </el-checkbox>
            <span class="setting-hint">视频号、小红书、哔哩哔哩等平台支持，不支持的平台自动忽略。</span>
          </label>
          <label class="setting-card">
            <el-checkbox
              :model-value="modelValue.ai"
              :disabled="disabled"
              @update:model-value="(value: boolean) => update({ ai: Boolean(value) })"
            >
              包含 AI 生成内容
            </el-checkbox>
            <span class="setting-hint">抖音、快手、小红书等平台支持，将自动附加 AI 声明字段。</span>
          </label>
        </div>

        <div class="setting-card visibility-card">
          <span class="setting-label">谁可以看</span>
          <el-radio-group
            :model-value="modelValue.isPublic ? 'public' : 'private'"
            :disabled="disabled"
            @update:model-value="(value: string | number | boolean | undefined) => update({ isPublic: value === 'public' })"
          >
            <el-radio value="public">公开</el-radio>
            <el-radio value="private">私密 / 草稿</el-radio>
          </el-radio-group>
          <span class="setting-hint">部分平台（多多视频、美拍等）不支持私密，将自动回退为公开。</span>
        </div>
      </template>
    </div>

    <div class="dist-block">
      <div class="block-head">
        <div>
          <h3 class="block-title">目标账号</h3>
          <p class="block-desc">
            {{ selectedPlatforms.length === 0 ? '请先选择平台' : `已选 ${selectedPlatforms.reduce((sum, code) => sum + selectedOf(code).length, 0)} 个账号，覆盖 ${selectedPlatforms.length} 个平台` }}
          </p>
        </div>
        <el-button link type="primary" size="small" :loading="accountsLoading" @click="loadAccounts">
          <el-icon><Refresh /></el-icon> 刷新账号
        </el-button>
      </div>

      <div v-if="selectedPlatforms.length === 0" class="dist-empty">请先选择目标平台</div>
      <div v-else-if="accountsLoading && !accountsLoaded" class="dist-empty">账号加载中…</div>
      <div v-else class="account-list">
        <div v-for="code in selectedPlatforms" :key="code" class="account-card">
          <div class="account-head">
            <span class="account-platform">
              <span class="platform-avatar is-sm" :class="platformToneClass(code)">{{ getPlatformName(code).slice(0, 1) }}</span>
              {{ getPlatformName(code) }}
              <span v-if="specText(code)" class="kind-chip">{{ specText(code) }}</span>
            </span>
            <span class="account-count">
              {{ selectedOf(code).length }}/{{ poolOf(code).length }}
              <el-button
                v-if="poolOf(code).length > 0"
                link
                type="primary"
                size="small"
                :disabled="disabled"
                @click="toggleAllAccounts(code)"
              >
                {{ selectedOf(code).length === poolOf(code).length ? '取消全选' : '全选' }}
              </el-button>
            </span>
          </div>
          <p v-if="poolOf(code).length === 0" class="account-empty">没有可用账号，请先到「国内分发账号」授权</p>
          <div v-else class="account-pool">
            <label
              v-for="account in poolOf(code)"
              :key="account.id"
              class="account-row"
              :class="{ 'is-selected': selectedOf(code).includes(account.id) }"
            >
              <el-checkbox
                :model-value="selectedOf(code).includes(account.id)"
                :disabled="disabled"
                @update:model-value="toggleAccount(code, account.id)"
              />
              <span class="account-avatar">
                <img v-if="account.platform_avatar" :src="account.platform_avatar" alt="" class="avatar-img" />
                <template v-else>{{ (account.platform_user_name || account.platform_user_id).slice(0, 1) }}</template>
              </span>
              <span class="account-name">{{ account.platform_user_name || account.platform_user_id }}</span>
            </label>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.dist-config {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.dist-block {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding: var(--space-5);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
}

.block-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-3);
}

.block-title {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.block-desc {
  margin: 3px 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.block-actions {
  display: flex;
  align-items: center;
  flex-shrink: 0;
  gap: var(--space-2);
}

.dist-error {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-2) var(--space-3);
  color: var(--red);
  font-size: var(--font-size-xs);
  background: var(--red-soft);
  border: 1px solid var(--red);
  border-radius: var(--radius-sm);
}

.dist-empty {
  padding: var(--space-6);
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
  background: var(--panel-2);
  border-radius: var(--radius-sm);
}

.region-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.region-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 4px 12px;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.region-btn.is-active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.platform-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-3);
}

.platform-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-3);
  text-align: left;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.platform-card:hover:not(:disabled) {
  border-color: var(--primary);
}

.platform-card.is-active {
  background: var(--primary-soft);
  border-color: var(--primary);
  box-shadow: var(--shadow-focus);
}

.platform-card:disabled {
  cursor: default;
  opacity: 0.7;
}

.platform-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-1);
}

.platform-avatar {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 24px;
  height: 24px;
  color: var(--on-primary);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  border-radius: var(--radius-md);
}

.platform-avatar.is-sm {
  width: 20px;
  height: 20px;
}

.platform-avatar.tone-primary {
  background: var(--primary);
}

.platform-avatar.tone-emerald {
  background: var(--green);
}

.platform-avatar.tone-rose {
  background: var(--red);
}

.platform-avatar.tone-sky {
  background: var(--primary-deep);
}

.platform-avatar.tone-amber {
  background: var(--amber);
}

.platform-name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.platform-bound {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  padding: 0 5px;
  color: var(--green-deep);
  font-size: var(--font-size-2xs);
  background: var(--green-soft);
  border-radius: var(--radius-pill);
}

.platform-oversea {
  padding: 0 5px;
  color: var(--amber-deep);
  font-size: var(--font-size-2xs);
  background: var(--amber-soft);
  border-radius: var(--radius-pill);
}

.platform-kinds {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.kind-chip {
  padding: 1px 6px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

.kind-chip.is-main {
  color: var(--primary-deep);
  background: var(--primary-soft);
}

.oversea-tip {
  display: flex;
  align-items: flex-start;
  gap: var(--space-2);
  margin: 0;
  padding: var(--space-3);
  color: var(--primary-deep);
  font-size: var(--font-size-xs);
  background: var(--blue-soft);
  border-radius: var(--radius-sm);
}

.category-list,
.account-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.category-card,
.account-card {
  padding: var(--space-3) var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.category-head,
.account-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  margin-bottom: var(--space-2);
}

.category-name,
.account-platform {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.category-required {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  color: var(--red);
  font-size: var(--font-size-xs);
}

.category-error {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  margin: 0;
  color: var(--red);
  font-size: var(--font-size-xs);
}

.category-selects {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.category-select {
  width: 220px;
}

.reddit-input {
  max-width: 380px;
}

.setting-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-3);
}

.setting-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-3) var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.setting-label {
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.setting-hint {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.5;
}

.visibility-card {
  margin-top: var(--space-3);
}

.account-count {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
  margin-left: auto;
  color: var(--muted);
  font-size: var(--font-size-xs);
  font-variant-numeric: tabular-nums;
}

.account-empty {
  margin: 0;
  padding: var(--space-3) 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.account-pool {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  max-height: 220px;
  overflow-y: auto;
}

.account-row {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-2);
  background: var(--panel);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.account-row.is-selected {
  background: var(--primary-soft);
  border-color: var(--primary);
}

.account-avatar {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 24px;
  height: 24px;
  overflow: hidden;
  color: var(--on-primary);
  font-size: var(--font-size-2xs);
  background: var(--primary);
  border-radius: 50%;
}

.avatar-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.account-name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

@media (max-width: 1100px) {
  .platform-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 700px) {
  .platform-grid,
  .setting-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
