<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Delete, Edit, Message, Phone, Plus, Refresh, Search } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  createCustomer,
  deleteCustomer,
  listCustomers,
  updateCustomer,
  type Customer,
} from '@/api/content-flow'
import ContentTagInput from './components/ContentTagInput.vue'

const pageSize = 12
const items = ref<Customer[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const search = ref('')
const drawerOpen = ref(false)
const editing = ref<Customer | null>(null)
const saving = ref(false)
const nameError = ref('')

const form = reactive({
  name: '',
  companyName: '',
  industry: '',
  region: '',
  contactEmail: '',
  contactPhone: '',
  description: '',
  tags: [] as string[],
})

const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize)))

const TONES = ['tone-primary', 'tone-emerald', 'tone-amber', 'tone-rose', 'tone-sky', 'tone-gold']

function avatarTone(seed: string): string {
  let hash = 0
  for (let i = 0; i < seed.length; i += 1) hash = (hash * 31 + seed.charCodeAt(i)) | 0
  return TONES[Math.abs(hash) % TONES.length]
}

function initialsOf(name: string): string {
  const trimmed = (name || '').trim()
  if (!trimmed) return '?'
  if (/[\u4e00-\u9fa5]/.test(trimmed[0])) return trimmed.slice(0, 1)
  const parts = trimmed.split(/\s+/).filter(Boolean)
  return parts.slice(0, 2).map((p) => p[0]?.toUpperCase() ?? '').join('')
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const res = await listCustomers({
      page: page.value,
      page_size: pageSize,
      search: search.value.trim() || undefined,
    })
    items.value = res.items
    total.value = res.total
    loaded.value = true
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载客户列表失败')
  } finally {
    loading.value = false
  }
}

let debounceTimer: ReturnType<typeof setTimeout> | null = null
watch(search, () => {
  if (debounceTimer) clearTimeout(debounceTimer)
  debounceTimer = setTimeout(() => {
    page.value = 1
    void load()
  }, 300)
})

onBeforeUnmount(() => {
  if (debounceTimer) clearTimeout(debounceTimer)
})

function changePage(next: number): void {
  page.value = next
  void load()
}

function openCreate(): void {
  editing.value = null
  form.name = ''
  form.companyName = ''
  form.industry = ''
  form.region = ''
  form.contactEmail = ''
  form.contactPhone = ''
  form.description = ''
  form.tags = []
  nameError.value = ''
  drawerOpen.value = true
}

function openEdit(customer: Customer): void {
  editing.value = customer
  form.name = customer.name
  form.companyName = customer.company_name ?? ''
  form.industry = customer.industry ?? ''
  form.region = customer.region ?? ''
  form.contactEmail = customer.contact_email ?? ''
  form.contactPhone = customer.contact_phone ?? ''
  form.description = customer.description ?? ''
  form.tags = (customer.tags ?? []).filter(Boolean)
  nameError.value = ''
  drawerOpen.value = true
}

async function handleSave(): Promise<void> {
  if (saving.value) return
  const trimmed = form.name.trim()
  if (!trimmed) {
    nameError.value = '请填写客户名称'
    return
  }
  nameError.value = ''
  saving.value = true
  try {
    const payload = {
      name: trimmed,
      company_name: form.companyName.trim() || null,
      industry: form.industry.trim() || null,
      region: form.region.trim() || null,
      contact_email: form.contactEmail.trim() || null,
      contact_phone: form.contactPhone.trim() || null,
      description: form.description.trim() || null,
      tags: form.tags.length ? form.tags : null,
    }
    if (editing.value) {
      await updateCustomer(editing.value.id, payload)
      ElMessage.success('客户已更新')
    } else {
      await createCustomer(payload)
      ElMessage.success('客户已创建')
    }
    drawerOpen.value = false
    await load()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '保存失败，请稍后重试'))
  } finally {
    saving.value = false
  }
}

async function handleDelete(customer: Customer): Promise<void> {
  try {
    await ElMessageBox.confirm(`确定删除客户「${customer.name}」吗？删除后相关信息将无法恢复。`, '删除客户', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
  } catch {
    return
  }
  try {
    await deleteCustomer(customer.id)
    ElMessage.success('客户已删除')
    await load()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败，请稍后重试'))
  }
}

onMounted(() => {
  void load()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>目标客户</h1>
        <p class="sub">管理客户档案，作为 AI 个性化推荐和定向内容生成的依据</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
        <el-button type="primary" :icon="Plus" @click="openCreate">创建客户</el-button>
      </div>
    </header>

    <div class="filter-bar">
      <el-input v-model="search" placeholder="搜索客户名称、公司、行业…" clearable :prefix-icon="Search" class="filter-search" />
      <span class="content-muted">共 {{ total }} 个客户</span>
    </div>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load">重试</el-button>
      </template>
    </el-alert>

    <div v-if="loading && !loaded" class="customer-grid">
      <div v-for="i in 6" :key="i" class="card skeleton-card">
        <el-skeleton :rows="4" animated />
      </div>
    </div>

    <div v-else-if="!error && items.length === 0" class="card">
      <div class="content-state">
        <el-empty :description="search ? '未找到匹配的客户' : '暂无客户'" :image-size="80">
          <el-button v-if="!search" type="primary" :icon="Plus" @click="openCreate">创建客户</el-button>
        </el-empty>
      </div>
    </div>

    <template v-else>
      <div class="customer-grid">
        <article v-for="customer in items" :key="customer.id" class="content-card is-hover customer-card">
          <div class="customer-head">
            <span class="avatar" :class="avatarTone(customer.id || customer.name)">{{ initialsOf(customer.name) }}</span>
            <div class="customer-title">
              <h3 class="customer-name" :title="customer.name">{{ customer.name }}</h3>
              <p v-if="customer.company_name" class="company-line">{{ customer.company_name }}</p>
            </div>
            <div class="row-actions">
              <el-button size="small" :icon="Edit" circle @click="openEdit(customer)" />
              <el-button size="small" type="danger" plain :icon="Delete" circle @click="handleDelete(customer)" />
            </div>
          </div>

          <div v-if="customer.industry || customer.region" class="chip-row">
            <span v-if="customer.industry" class="content-tag">{{ customer.industry }}</span>
            <span v-if="customer.region" class="content-tag">{{ customer.region }}</span>
          </div>

          <p v-if="customer.description" class="customer-desc">{{ customer.description }}</p>

          <div v-if="customer.contact_email || customer.contact_phone" class="contact-list">
            <span v-if="customer.contact_email" class="contact-line">
              <el-icon><Message /></el-icon>{{ customer.contact_email }}
            </span>
            <span v-if="customer.contact_phone" class="contact-line">
              <el-icon><Phone /></el-icon>{{ customer.contact_phone }}
            </span>
          </div>

          <div v-if="(customer.tags ?? []).length > 0" class="tag-row">
            <span v-for="tag in (customer.tags ?? []).slice(0, 4)" :key="tag" class="content-tag">#{{ tag }}</span>
          </div>
        </article>
      </div>

      <div v-if="pages > 1" class="card pager">
        <span>第 {{ page }} / {{ pages }} 页 · 共 {{ total }} 条</span>
        <el-pagination
          :current-page="page"
          :page-size="pageSize"
          :total="total"
          layout="prev, pager, next"
          background
          small
          @current-change="changePage"
        />
      </div>
    </template>

    <el-drawer v-model="drawerOpen" :title="editing ? '编辑客户' : '创建客户'" size="min(520px, 100vw)">
      <el-form label-position="top">
        <el-form-item label="客户名称" required :error="nameError">
          <el-input v-model="form.name" placeholder="请输入客户名称" @input="nameError = ''" />
        </el-form-item>
        <div class="content-form-grid">
          <el-form-item label="公司名称">
            <el-input v-model="form.companyName" />
          </el-form-item>
          <el-form-item label="所属行业">
            <el-input v-model="form.industry" />
          </el-form-item>
        </div>
        <div class="content-form-grid">
          <el-form-item label="所在地区">
            <el-input v-model="form.region" />
          </el-form-item>
          <el-form-item label="联系邮箱">
            <el-input v-model="form.contactEmail" type="email" />
          </el-form-item>
        </div>
        <el-form-item label="联系电话">
          <el-input v-model="form.contactPhone" type="tel" />
        </el-form-item>
        <el-form-item label="客户描述">
          <el-input v-model="form.description" type="textarea" :rows="3" />
        </el-form-item>
        <el-form-item label="标签">
          <ContentTagInput v-model="form.tags" placeholder="输入标签后按回车" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button :disabled="saving" @click="drawerOpen = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="handleSave">保存</el-button>
      </template>
    </el-drawer>
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.filter-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.filter-search {
  width: 320px;
}

.customer-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-5);
}

.skeleton-card {
  padding: var(--space-5);
}

.customer-card {
  gap: var(--space-3);
  padding: var(--space-5);
}

.customer-head {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
}

.avatar {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 44px;
  height: 44px;
  color: var(--on-primary);
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
  border-radius: var(--radius-sm);
}

.avatar.tone-primary {
  background: var(--primary);
}

.avatar.tone-emerald {
  background: var(--green);
}

.avatar.tone-amber {
  background: var(--amber);
}

.avatar.tone-rose {
  background: var(--red);
}

.avatar.tone-sky {
  background: var(--primary-deep);
}

.avatar.tone-gold {
  background: var(--gold);
}

.customer-title {
  flex: 1;
  min-width: 0;
}

.customer-name {
  margin: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.company-line {
  margin: 2px 0 0;
  overflow: hidden;
  color: var(--muted);
  font-size: var(--font-size-xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.row-actions {
  display: flex;
  flex-shrink: 0;
  gap: var(--space-1);
  opacity: 0;
  transition: opacity 0.15s ease;
}

.customer-card:hover .row-actions {
  opacity: 1;
}

.chip-row,
.tag-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-1);
}

.customer-desc {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.6;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.contact-list {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.contact-line {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  overflow: hidden;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.tag-row {
  margin-top: auto;
  padding-top: var(--space-3);
  border-top: 1px solid var(--line-2);
}

@media (max-width: 1200px) {
  .customer-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 900px) {
  .customer-grid {
    grid-template-columns: 1fr;
  }
}
</style>
