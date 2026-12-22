<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Briefcase, Delete, Edit, Plus, Refresh, Search } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  createCase,
  deleteCase,
  listBrands,
  listCases,
  listProducts,
  updateCase,
  type Brand,
  type KnowledgeCase,
  type Product,
} from '@/api/content-flow'
import ContentTagInput from './components/ContentTagInput.vue'

const items = ref<KnowledgeCase[]>([])
const brands = ref<Brand[]>([])
const products = ref<Product[]>([])
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const search = ref('')
const brandFilter = ref('')
const drawerOpen = ref(false)
const editing = ref<KnowledgeCase | null>(null)
const saving = ref(false)
const titleError = ref('')

const form = reactive({
  title: '',
  description: '',
  category: '',
  brandId: '',
  productId: '',
  tags: [] as string[],
})

const brandNameById = computed(() => new Map(brands.value.map((b) => [b.id, b.name])))
const productOptions = computed(() =>
  form.brandId
    ? products.value.filter((p) => p.brand_id === form.brandId || p.id === form.productId)
    : products.value,
)
const filteredItems = computed(() => {
  const q = search.value.trim().toLowerCase()
  return items.value.filter((item) => {
    if (brandFilter.value && item.brand_id !== brandFilter.value) return false
    if (!q) return true
    return (
      item.title.toLowerCase().includes(q) ||
      (item.description ?? '').replace(/<[^>]*>/g, '').toLowerCase().includes(q) ||
      (item.industry ?? '').toLowerCase().includes(q) ||
      (item.category ?? '').toLowerCase().includes(q) ||
      (item.tags ?? []).some((tag) => tag.toLowerCase().includes(q))
    )
  })
})

async function loadRefs(): Promise<void> {
  try {
    const [brandRes, productRes] = await Promise.all([
      listBrands({ page: 1, page_size: 500 }),
      listProducts({ page: 1, page_size: 500 }),
    ])
    brands.value = brandRes.items
    products.value = productRes.items
  } catch {
    brands.value = []
    products.value = []
  }
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const res = await listCases({ page: 1, page_size: 500 })
    items.value = res.items
    loaded.value = true
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载案例列表失败')
  } finally {
    loading.value = false
  }
}

function stripHtml(value: string): string {
  return value.replace(/<[^>]*>/g, '').trim()
}

function openCreate(): void {
  editing.value = null
  form.title = ''
  form.description = ''
  form.category = ''
  form.brandId = ''
  form.productId = ''
  form.tags = []
  titleError.value = ''
  drawerOpen.value = true
}

function openEdit(item: KnowledgeCase): void {
  editing.value = item
  form.title = item.title
  form.description = item.description ?? ''
  form.category = item.category ?? ''
  form.brandId = item.brand_id ?? ''
  form.productId = item.product_id ?? ''
  form.tags = (item.tags ?? []).filter(Boolean)
  titleError.value = ''
  drawerOpen.value = true
}

function onBrandChange(): void {
  form.productId = ''
}

async function handleSave(): Promise<void> {
  if (saving.value) return
  const trimmed = form.title.trim()
  if (!trimmed) {
    titleError.value = '请填写案例标题'
    return
  }
  titleError.value = ''
  saving.value = true
  try {
    const isEmptyHtml = stripHtml(form.description).length === 0
    const payload = {
      title: trimmed,
      description: isEmptyHtml ? null : form.description,
      category: form.category.trim() || null,
      brand_id: form.brandId || null,
      product_id: form.productId || null,
      tags: form.tags.length ? form.tags : null,
    }
    if (editing.value) {
      await updateCase(editing.value.id, payload)
      ElMessage.success('案例已更新')
    } else {
      await createCase(payload)
      ElMessage.success('案例已创建')
    }
    drawerOpen.value = false
    await load()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '保存失败，请稍后重试'))
  } finally {
    saving.value = false
  }
}

async function handleDelete(item: KnowledgeCase): Promise<void> {
  try {
    await ElMessageBox.confirm(`确定删除案例「${item.title}」吗？删除后相关信息将无法恢复。`, '删除案例', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
  } catch {
    return
  }
  try {
    await deleteCase(item.id)
    ElMessage.success('案例已删除')
    await load()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败，请稍后重试'))
  }
}

onMounted(() => {
  void loadRefs()
  void load()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>案例库</h1>
        <p class="sub">沉淀客户案例、行业故事，作为 AI 内容生成的灵感来源</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
        <el-button type="primary" :icon="Plus" @click="openCreate">创建案例</el-button>
      </div>
    </header>

    <div class="filter-bar">
      <el-input v-model="search" placeholder="搜索案例标题、行业、标签…" clearable :prefix-icon="Search" class="filter-search" />
      <el-select v-model="brandFilter" placeholder="全部品牌" clearable class="filter-select">
        <el-option label="全部品牌" value="" />
        <el-option v-for="brand in brands" :key="brand.id" :label="brand.name" :value="brand.id" />
      </el-select>
      <span class="content-muted">
        共 {{ filteredItems.length }}<template v-if="filteredItems.length !== items.length"> / {{ items.length }}</template> 个案例
      </span>
    </div>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load">重试</el-button>
      </template>
    </el-alert>

    <div v-if="loading && !loaded" class="case-grid">
      <div v-for="i in 8" :key="i" class="card skeleton-card">
        <el-skeleton :rows="4" animated />
      </div>
    </div>

    <div v-else-if="!error && items.length === 0" class="card">
      <div class="content-state">
        <el-empty description="暂无案例" :image-size="80">
          <el-button type="primary" :icon="Plus" @click="openCreate">创建案例</el-button>
        </el-empty>
      </div>
    </div>

    <div v-else-if="filteredItems.length === 0" class="card">
      <div class="content-state">
        <el-empty description="无匹配案例，尝试调整搜索关键词或筛选条件" :image-size="70" />
      </div>
    </div>

    <div v-else class="case-grid">
      <article v-for="item in filteredItems" :key="item.id" class="content-card is-hover case-card">
        <div class="cover">
          <img v-if="item.cover_image" :src="item.cover_image" :alt="item.title" class="cover-img" />
          <el-icon v-else class="cover-icon"><Briefcase /></el-icon>
          <span v-if="item.category" class="category-chip">{{ item.category }}</span>
          <div class="card-actions">
            <el-button size="small" :icon="Edit" circle @click="openEdit(item)" />
            <el-button size="small" type="danger" plain :icon="Delete" circle @click="handleDelete(item)" />
          </div>
        </div>
        <div class="case-body">
          <h3 class="case-title" :title="item.title">{{ item.title }}</h3>
          <p v-if="item.description" class="case-desc">{{ stripHtml(item.description) }}</p>
          <div class="case-meta">
            <span v-if="item.brand_id && brandNameById.get(item.brand_id)" class="brand-chip">
              {{ brandNameById.get(item.brand_id) }}
            </span>
            <span v-if="item.industry" class="content-tag">{{ item.industry }}</span>
            <span v-for="tag in (item.tags ?? []).slice(0, 3)" :key="tag" class="content-tag">#{{ tag }}</span>
          </div>
        </div>
      </article>
    </div>

    <el-drawer v-model="drawerOpen" :title="editing ? '编辑案例' : '创建案例'" size="min(760px, 100vw)">
      <el-form label-position="top">
        <el-form-item label="案例标题" required :error="titleError">
          <el-input v-model="form.title" placeholder="请输入案例标题" @input="titleError = ''" />
        </el-form-item>
        <el-form-item label="案例描述 / 正文（支持纯文本或 HTML）">
          <el-input
            v-model="form.description"
            type="textarea"
            :rows="10"
            placeholder="案例背景、做法、成果……（无内置富文本编辑器，支持纯文本 / HTML / Markdown 源文本）"
          />
        </el-form-item>
        <div class="content-form-grid">
          <el-form-item label="分类">
            <el-input v-model="form.category" />
          </el-form-item>
          <el-form-item label="关联品牌">
            <el-select v-model="form.brandId" placeholder="选择品牌" clearable style="width: 100%" @change="onBrandChange">
              <el-option v-for="brand in brands" :key="brand.id" :label="brand.name" :value="brand.id" />
            </el-select>
          </el-form-item>
        </div>
        <el-form-item label="关联产品">
          <el-select v-model="form.productId" placeholder="选择产品" clearable style="width: 100%">
            <el-option v-for="product in productOptions" :key="product.id" :label="product.name" :value="product.id" />
          </el-select>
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
  width: 280px;
}

.filter-select {
  width: 180px;
}

.case-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-5);
}

.skeleton-card {
  padding: var(--space-5);
}

.case-card {
  overflow: hidden;
}

.cover {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  aspect-ratio: 16 / 10;
  overflow: hidden;
  background: var(--panel-2);
  border-bottom: 1px solid var(--line-2);
}

.cover-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.cover-icon {
  color: var(--line);
  font-size: 42px;
}

.category-chip {
  position: absolute;
  top: var(--space-3);
  left: var(--space-3);
  max-width: calc(100% - 84px);
  overflow: hidden;
  padding: 1px 8px;
  color: var(--text);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
}

.card-actions {
  position: absolute;
  top: var(--space-2);
  right: var(--space-2);
  display: flex;
  gap: var(--space-1);
  opacity: 0;
  transition: opacity 0.15s ease;
}

.case-card:hover .card-actions {
  opacity: 1;
}

.case-body {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4);
}

.case-title {
  margin: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.case-desc {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.5;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.case-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-1);
  margin-top: auto;
  padding-top: var(--space-2);
  border-top: 1px solid var(--line-2);
}

.brand-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 120px;
  overflow: hidden;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.brand-chip::before {
  content: '';
  width: 6px;
  height: 6px;
  background: var(--gold);
  border-radius: 50%;
}

@media (max-width: 1200px) {
  .case-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 900px) {
  .case-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 600px) {
  .case-grid {
    grid-template-columns: 1fr;
  }
}
</style>
