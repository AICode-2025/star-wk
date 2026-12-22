<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Delete, Edit, Package, Plus, Refresh, Search } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  createProduct,
  deleteProduct,
  listBrands,
  listProducts,
  updateProduct,
  type Brand,
  type Product,
} from '@/api/content-flow'
import ContentTagInput from './components/ContentTagInput.vue'
import ContentImageUpload from './components/ContentImageUpload.vue'

const pageSize = 30
const items = ref<Product[]>([])
const total = ref(0)
const page = ref(1)
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const brands = ref<Brand[]>([])
const brandFilter = ref('')
const search = ref('')
const drawerOpen = ref(false)
const editing = ref<Product | null>(null)
const saving = ref(false)
const deleting = ref(false)
const nameError = ref('')

const form = reactive({
  name: '',
  description: '',
  category: '',
  brandId: '',
  coverImage: null as string | null,
  features: [] as string[],
  tags: [] as string[],
})

const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize)))
const brandNameById = computed(() => new Map(brands.value.map((b) => [b.id, b.name])))
const filteredItems = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return items.value
  return items.value.filter(
    (p) =>
      p.name.toLowerCase().includes(q) ||
      (p.description ?? '').toLowerCase().includes(q) ||
      (p.features ?? []).some((f) => f.toLowerCase().includes(q)) ||
      (p.tags ?? []).some((t) => t.toLowerCase().includes(q)),
  )
})

async function loadBrands(): Promise<void> {
  try {
    const res = await listBrands({ page: 1, page_size: 500 })
    brands.value = res.items
  } catch {
    brands.value = []
  }
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const res = await listProducts({
      page: page.value,
      page_size: pageSize,
      brand_id: brandFilter.value || undefined,
    })
    items.value = res.items
    total.value = res.total
    loaded.value = true
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载产品列表失败')
  } finally {
    loading.value = false
  }
}

function changeBrand(value: string): void {
  brandFilter.value = value
  page.value = 1
  void load()
}

function changePage(next: number): void {
  page.value = next
  void load()
}

function openCreate(): void {
  editing.value = null
  form.name = ''
  form.description = ''
  form.category = ''
  form.brandId = ''
  form.coverImage = null
  form.features = []
  form.tags = []
  nameError.value = ''
  drawerOpen.value = true
}

function openEdit(product: Product): void {
  editing.value = product
  form.name = product.name
  form.description = product.description ?? ''
  form.category = product.category ?? ''
  form.brandId = product.brand_id ?? ''
  form.coverImage = product.cover_image ?? null
  form.features = (product.features ?? []).filter(Boolean)
  form.tags = (product.tags ?? []).filter(Boolean)
  nameError.value = ''
  drawerOpen.value = true
}

async function handleSave(): Promise<void> {
  if (saving.value) return
  const trimmed = form.name.trim()
  if (!trimmed) {
    nameError.value = '请填写产品名称'
    return
  }
  nameError.value = ''
  saving.value = true
  try {
    const payload = {
      name: trimmed,
      description: form.description.trim() || null,
      category: form.category.trim() || null,
      features: form.features.length ? form.features : null,
      brand_id: form.brandId || null,
      cover_image: form.coverImage ?? null,
      tags: form.tags.length ? form.tags : null,
    }
    if (editing.value) {
      await updateProduct(editing.value.id, payload)
      ElMessage.success('产品已更新')
    } else {
      await createProduct(payload)
      ElMessage.success('产品已创建')
    }
    drawerOpen.value = false
    await load()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '保存失败，请稍后重试'))
  } finally {
    saving.value = false
  }
}

async function handleDelete(product: Product): Promise<void> {
  if (deleting.value) return
  try {
    await ElMessageBox.confirm(`确定删除产品「${product.name}」吗？删除后相关信息将无法恢复。`, '删除产品', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
  } catch {
    return
  }
  deleting.value = true
  try {
    await deleteProduct(product.id)
    ElMessage.success('产品已删除')
    await load()
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败，请稍后重试'))
  } finally {
    deleting.value = false
  }
}

onMounted(() => {
  void loadBrands()
  void load()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>产品管理</h1>
        <p class="sub">维护产品信息，作为内容生成与营销素材的基础数据</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="load">刷新</el-button>
        <el-button type="primary" :icon="Plus" @click="openCreate">创建产品</el-button>
      </div>
    </header>

    <div class="filter-bar">
      <el-input v-model="search" placeholder="搜索产品名称、描述、卖点…" clearable :prefix-icon="Search" class="filter-search" />
      <el-select :model-value="brandFilter" placeholder="全部品牌" clearable class="filter-select" @change="changeBrand">
        <el-option label="全部品牌" value="" />
        <el-option v-for="brand in brands" :key="brand.id" :label="brand.name" :value="brand.id" />
      </el-select>
      <span class="content-muted">共 {{ total }} 个产品</span>
    </div>

    <el-alert v-if="error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ error }}</span>
        <el-button link type="primary" class="alert-retry" @click="load">重试</el-button>
      </template>
    </el-alert>

    <div v-if="loading && !loaded" class="product-grid">
      <div v-for="i in 8" :key="i" class="card skeleton-card">
        <el-skeleton :rows="4" animated />
      </div>
    </div>

    <div v-else-if="!error && items.length === 0" class="card">
      <div class="content-state">
        <el-empty description="暂无产品" :image-size="80">
          <el-button type="primary" :icon="Plus" @click="openCreate">创建产品</el-button>
        </el-empty>
      </div>
    </div>

    <div v-else-if="filteredItems.length === 0" class="card">
      <div class="content-state">
        <el-empty description="无匹配产品，尝试调整搜索关键词" :image-size="70" />
      </div>
    </div>

    <template v-else>
      <div class="product-grid">
        <article v-for="product in filteredItems" :key="product.id" class="content-card is-hover product-card">
          <div class="cover">
            <img v-if="product.cover_image" :src="product.cover_image" :alt="product.name" class="cover-img" />
            <el-icon v-else class="cover-icon"><Package /></el-icon>
            <span v-if="product.category" class="category-chip">{{ product.category }}</span>
            <div class="card-actions">
              <el-button size="small" :icon="Edit" circle @click="openEdit(product)" />
              <el-button size="small" type="danger" plain :icon="Delete" circle @click="handleDelete(product)" />
            </div>
          </div>
          <div class="product-body">
            <h3 class="product-name" :title="product.name">{{ product.name }}</h3>
            <p v-if="product.description" class="product-desc">{{ product.description }}</p>
            <div v-if="(product.features ?? []).length > 0" class="feature-row">
              <span v-for="feature in (product.features ?? []).slice(0, 3)" :key="feature" class="feature-chip">
                {{ feature }}
              </span>
              <span v-if="(product.features ?? []).length > 3" class="feature-more">
                +{{ (product.features ?? []).length - 3 }}
              </span>
            </div>
            <div class="product-meta">
              <span v-if="product.brand_id && brandNameById.get(product.brand_id)" class="brand-chip">
                {{ brandNameById.get(product.brand_id) }}
              </span>
              <span v-for="tag in (product.tags ?? []).slice(0, 3)" :key="tag" class="content-tag">#{{ tag }}</span>
            </div>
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

    <el-drawer v-model="drawerOpen" :title="editing ? '编辑产品' : '创建产品'" size="min(520px, 100vw)">
      <el-form label-position="top">
        <el-form-item label="产品名称" required :error="nameError">
          <el-input v-model="form.name" placeholder="请输入产品名称" @input="nameError = ''" />
        </el-form-item>
        <el-form-item label="产品描述">
          <el-input v-model="form.description" type="textarea" :rows="3" placeholder="产品定位、核心卖点……" />
        </el-form-item>
        <div class="content-form-grid">
          <el-form-item label="分类">
            <el-input v-model="form.category" maxlength="20" show-word-limit placeholder="最长 20 个字符" />
          </el-form-item>
          <el-form-item label="所属品牌">
            <el-select v-model="form.brandId" placeholder="选择品牌" clearable style="width: 100%">
              <el-option v-for="brand in brands" :key="brand.id" :label="brand.name" :value="brand.id" />
            </el-select>
          </el-form-item>
        </div>
        <el-form-item label="产品封面">
          <ContentImageUpload v-model="form.coverImage" />
        </el-form-item>
        <el-form-item label="核心卖点">
          <ContentTagInput v-model="form.features" placeholder="输入卖点后按回车" />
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

.product-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-5);
}

.skeleton-card {
  padding: var(--space-5);
}

.product-card {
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

.product-card:hover .card-actions {
  opacity: 1;
}

.product-body {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4);
}

.product-name {
  margin: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.product-desc {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.5;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.feature-row {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.feature-chip {
  padding: 1px 7px;
  color: var(--primary-deep);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-radius: var(--radius-pill);
}

.feature-more {
  padding: 1px 7px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

.product-meta {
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
  background: var(--primary);
  border-radius: 50%;
  opacity: 0.6;
}

@media (max-width: 1200px) {
  .product-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 900px) {
  .product-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 600px) {
  .product-grid {
    grid-template-columns: 1fr;
  }
}
</style>
