<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  Delete,
  Lock,
  Plus,
  Search,
  Check,
  Refresh,
} from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  createBrand,
  deleteBrand,
  listBrands,
  updateBrand,
  type Brand,
} from '@/api/content-flow'
import ContentTagInput from './components/ContentTagInput.vue'
import ContentImageUpload from './components/ContentImageUpload.vue'
import { resolveCssColor } from './contentUtils'

type TabKey = 'basic' | 'visual' | 'voice'

const items = ref<Brand[]>([])
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const search = ref('')
const selectedId = ref<string | null>(null)
const activeTab = ref<TabKey>('basic')
const saving = ref(false)
const deleting = ref(false)
const nameError = ref('')
const defaultColor = ref(resolveCssColor('--primary') || '')

const form = reactive({
  name: '',
  description: '',
  logoUrl: null as string | null,
  brandColor: '',
  slogan: '',
  tags: [] as string[],
  guidelines: '',
})

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return items.value
  return items.value.filter(
    (item) =>
      item.name.toLowerCase().includes(q) ||
      (item.slogan ?? '').toLowerCase().includes(q) ||
      (item.tags ?? []).some((tag) => tag.toLowerCase().includes(q)),
  )
})

const selected = computed(() =>
  selectedId.value && selectedId.value !== 'new'
    ? items.value.find((item) => item.id === selectedId.value) ?? null
    : null,
)
const isNewMode = computed(() => selectedId.value === 'new')
const locked = computed(() => Boolean(selected.value?.is_locked))

function initialLetter(name: string): string {
  const trimmed = name.trim()
  return trimmed ? trimmed[0].toUpperCase() : '?'
}

function brandColorOf(brand: Brand): string {
  return brand.brand_color?.trim() || defaultColor.value
}

function fillForm(brand: Brand | null): void {
  form.name = brand?.name ?? ''
  form.description = brand?.description ?? ''
  form.logoUrl = brand?.logo_url ?? null
  form.brandColor = brand?.brand_color?.trim() || defaultColor.value
  form.slogan = brand?.slogan ?? ''
  form.tags = (brand?.tags ?? []).filter(Boolean)
  form.guidelines = brand?.guidelines ?? ''
  nameError.value = ''
  activeTab.value = 'basic'
}

watch(selectedId, () => {
  fillForm(selected.value)
  if (selected.value) form.brandColor = brandColorOf(selected.value)
})

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const res = await listBrands({ page: 1, page_size: 500 })
    items.value = res.items
    loaded.value = true
    if (!selectedId.value || (selectedId.value !== 'new' && !res.items.some((b) => b.id === selectedId.value))) {
      selectedId.value = res.items[0]?.id ?? null
    }
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载品牌列表失败')
  } finally {
    loading.value = false
  }
}

async function handleSave(): Promise<void> {
  if (saving.value) return
  const trimmed = form.name.trim()
  if (!trimmed) {
    nameError.value = '请填写品牌名称'
    activeTab.value = 'basic'
    return
  }
  nameError.value = ''
  saving.value = true
  try {
    const payload = {
      name: trimmed,
      description: form.description.trim() || undefined,
      slogan: form.slogan.trim() || undefined,
      guidelines: form.guidelines.trim() || undefined,
      ...(locked.value
        ? {}
        : {
            logo_url: form.logoUrl ?? undefined,
            brand_color: form.brandColor || undefined,
            tags: form.tags.length ? form.tags : undefined,
          }),
    }
    if (selected.value) {
      const saved = await updateBrand(selected.value.id, payload)
      ElMessage.success('品牌已更新')
      selectedId.value = saved.id
      await load()
      fillForm(saved)
    } else {
      const created = await createBrand(payload)
      ElMessage.success('品牌已创建')
      selectedId.value = created.id
      await load()
      fillForm(created)
    }
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '保存失败，请稍后重试'))
  } finally {
    saving.value = false
  }
}

async function handleDelete(): Promise<void> {
  const target = selected.value
  if (!target || deleting.value) return
  try {
    await ElMessageBox.confirm(
      `确定删除品牌「${target.name}」吗？删除后相关信息将无法恢复。`,
      '删除品牌',
      { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  deleting.value = true
  try {
    await deleteBrand(target.id)
    ElMessage.success('品牌已删除')
    selectedId.value = null
    await load()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败，请稍后重试'))
  } finally {
    deleting.value = false
  }
}

function startNew(): void {
  selectedId.value = 'new'
  fillForm(null)
}

onMounted(() => {
  void load()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>品牌管理</h1>
        <p class="sub">维护品牌定位、视觉与营销规范，作为 AI 内容生成的语调与品牌基因</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
        <el-button type="primary" :icon="Plus" @click="startNew">新建品牌</el-button>
      </div>
    </header>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load">重试</el-button>
      </template>
    </el-alert>

    <div class="brand-layout">
      <aside class="card brand-list">
        <div class="list-search">
          <el-input v-model="search" placeholder="搜索品牌名称、口号、标签…" clearable :prefix-icon="Search" />
        </div>
        <div v-if="loading && !loaded" class="list-state">
          <el-skeleton :rows="6" animated />
        </div>
        <div v-else-if="filtered.length === 0" class="list-empty">
          <el-empty :description="search ? '无匹配品牌' : '尚未创建任何品牌'" :image-size="64" />
        </div>
        <div v-else class="list-rows">
          <button
            v-for="brand in filtered"
            :key="brand.id"
            type="button"
            class="brand-row"
            :class="{ 'is-active': selectedId === brand.id }"
            @click="selectedId = brand.id"
          >
            <span class="brand-avatar" :style="brand.logo_url ? undefined : { background: brandColorOf(brand) }">
              <img v-if="brand.logo_url" :src="brand.logo_url" :alt="brand.name" class="brand-logo" />
              <template v-else>{{ initialLetter(brand.name) }}</template>
            </span>
            <span class="brand-main">
              <span class="brand-name">
                {{ brand.name }}
                <el-icon v-if="brand.is_locked" class="lock-icon"><Lock /></el-icon>
              </span>
              <span v-if="brand.slogan" class="brand-slogan">{{ brand.slogan }}</span>
            </span>
          </button>
        </div>
        <div class="list-footer">共 {{ items.length }} 个品牌</div>
      </aside>

      <main class="card brand-detail">
        <div v-if="!selectedId" class="content-state">
          <el-empty description="选择左侧品牌查看详情，或点击「新建品牌」录入新的品牌资料" :image-size="80">
            <el-button type="primary" :icon="Plus" @click="startNew">新建品牌</el-button>
          </el-empty>
        </div>
        <template v-else>
          <div class="detail-head">
            <span
              class="brand-avatar is-lg"
              :style="form.logoUrl ? undefined : { background: form.brandColor || defaultColor }"
            >
              <img v-if="form.logoUrl" :src="form.logoUrl" :alt="form.name" class="brand-logo" />
              <template v-else>{{ initialLetter(form.name || '?') }}</template>
            </span>
            <div class="detail-title">
              <h2>{{ isNewMode ? '新建品牌' : form.name || selected?.name || '品牌详情' }}</h2>
              <p>{{ isNewMode ? '填写品牌资料并保存到知识库' : '编辑品牌资料' }}</p>
            </div>
            <div class="detail-actions">
              <el-button
                v-if="selected"
                type="danger"
                plain
                :icon="Delete"
                :disabled="saving || deleting"
                :loading="deleting"
                @click="handleDelete"
              >
                删除
              </el-button>
              <el-button type="primary" :icon="Check" :loading="saving" @click="handleSave">保存</el-button>
            </div>
          </div>

          <el-tabs v-model="activeTab" class="detail-tabs">
            <el-tab-pane label="基础信息" name="basic">
              <el-form label-position="top" class="detail-form">
                <el-form-item label="品牌名称" required :error="nameError">
                  <el-input v-model="form.name" placeholder="例如：示例品牌 / Sample Brand" @input="nameError = ''" />
                </el-form-item>
                <el-form-item label="品牌口号">
                  <el-input v-model="form.slogan" placeholder="一句话品牌口号" />
                </el-form-item>
                <el-form-item label="品牌描述">
                  <el-input
                    v-model="form.description"
                    type="textarea"
                    :rows="6"
                    placeholder="品牌定位、目标人群、价值主张……"
                  />
                </el-form-item>
              </el-form>
            </el-tab-pane>

            <el-tab-pane label="视觉规范" name="visual">
              <el-form label-position="top" class="detail-form">
                <el-form-item>
                  <template #label>
                    <span class="label-lock">品牌 Logo <el-icon v-if="locked"><Lock /></el-icon></span>
                  </template>
                  <ContentImageUpload v-model="form.logoUrl" :disabled="locked" />
                </el-form-item>
                <el-form-item>
                  <template #label>
                    <span class="label-lock">品牌主色 <el-icon v-if="locked"><Lock /></el-icon></span>
                  </template>
                  <div class="color-row" :class="{ 'is-disabled': locked }">
                    <el-color-picker v-model="form.brandColor" :disabled="locked" />
                    <span class="content-mono color-text">{{ form.brandColor || '未设置' }}</span>
                  </div>
                </el-form-item>
              </el-form>
            </el-tab-pane>

            <el-tab-pane label="营销规范" name="voice">
              <el-form label-position="top" class="detail-form">
                <el-form-item>
                  <template #label>
                    <span class="label-lock">品牌标签 <el-icon v-if="locked"><Lock /></el-icon></span>
                  </template>
                  <div v-if="locked" class="tag-readonly">
                    <span v-if="form.tags.length === 0" class="content-muted">—</span>
                    <span v-for="tag in form.tags" :key="tag" class="content-tag">#{{ tag }}</span>
                  </div>
                  <ContentTagInput v-else v-model="form.tags" placeholder="输入品牌标签后按回车" />
                </el-form-item>
                <el-form-item label="营销规范">
                  <el-input
                    v-model="form.guidelines"
                    type="textarea"
                    :rows="10"
                    placeholder="品牌语调、禁用词汇、目标受众等营销规范……"
                  />
                </el-form-item>
              </el-form>
            </el-tab-pane>
          </el-tabs>
        </template>
      </main>
    </div>
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.brand-layout {
  display: grid;
  grid-template-columns: 300px minmax(0, 1fr);
  gap: var(--space-5);
  align-items: start;
}

.brand-list {
  display: flex;
  flex-direction: column;
  min-height: 520px;
  max-height: calc(100vh - 210px);
  padding: var(--space-4);
}

.list-search {
  margin-bottom: var(--space-3);
}

.list-state,
.list-empty {
  padding: var(--space-5) var(--space-2);
}

.list-rows {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: var(--space-1);
  overflow-y: auto;
}

.brand-row {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  width: 100%;
  padding: var(--space-3);
  text-align: left;
  background: transparent;
  border: 1px solid transparent;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.brand-row:hover {
  background: var(--panel-2);
}

.brand-row.is-active {
  background: var(--primary-soft);
  border-color: var(--line);
}

.brand-avatar {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 36px;
  height: 36px;
  overflow: hidden;
  color: var(--on-primary);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
  background: var(--primary);
  border-radius: var(--radius-sm);
}

.brand-avatar.is-lg {
  width: 42px;
  height: 42px;
  font-size: var(--font-size-lg);
}

.brand-logo {
  width: 100%;
  height: 100%;
  object-fit: contain;
  background: var(--panel);
}

.brand-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.brand-name {
  display: flex;
  align-items: center;
  gap: var(--space-1);
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.lock-icon {
  color: var(--amber);
  font-size: 12px;
}

.brand-slogan {
  overflow: hidden;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.list-footer {
  padding-top: var(--space-3);
  margin-top: var(--space-2);
  color: var(--muted);
  font-size: var(--font-size-xs);
  text-align: center;
  border-top: 1px solid var(--line-2);
}

.brand-detail {
  min-height: 520px;
}

.detail-head {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  padding: var(--space-5) var(--space-6);
  border-bottom: 1px solid var(--line-2);
}

.detail-title {
  flex: 1;
  min-width: 0;
}

.detail-title h2 {
  margin: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.detail-title p {
  margin: 2px 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.detail-actions {
  display: flex;
  flex-shrink: 0;
  gap: var(--space-2);
}

.detail-tabs {
  padding: 0 var(--space-6) var(--space-6);
}

.detail-form {
  max-width: 680px;
}

.label-lock {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
}

.label-lock .el-icon {
  color: var(--amber);
}

.color-row {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.color-row.is-disabled {
  pointer-events: none;
  opacity: 0.7;
}

.color-text {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.tag-readonly {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

@media (max-width: 900px) {
  .brand-layout {
    grid-template-columns: 1fr;
  }
  .brand-list {
    max-height: 300px;
  }
}
</style>
