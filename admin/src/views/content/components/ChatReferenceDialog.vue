<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { Upload } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  listBrands,
  listCases,
  listCompanies,
  listCustomers,
  listDocuments,
  listImages,
  listProducts,
  uploadDocument,
  uploadImageAsset,
  type Brand,
  type ContentDocument,
  type Customer,
  type ImageItem,
  type KnowledgeCase,
  type Product,
  type Company,
} from '@/api/content-flow'
import {
  MAX_REFS,
  refKey,
  refKindLabel,
  type SelectedReference,
} from '../chatUtils'

type TabKey = 'document' | 'image' | 'brand' | 'product' | 'company' | 'customer' | 'case'

const props = withDefaults(
  defineProps<{
    modelValue: boolean
    selected: SelectedReference[]
    hideDocument?: boolean
  }>(),
  { hideDocument: false },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  confirm: [refs: SelectedReference[]]
}>()

const activeTab = ref<TabKey>('document')
const loading = ref(false)
const loaded = ref(false)
const error = ref('')
const picked = ref<SelectedReference[]>([...props.selected])
const uploading = ref(false)
const docInputRef = ref<HTMLInputElement | null>(null)
const imgInputRef = ref<HTMLInputElement | null>(null)

const docs = ref<ContentDocument[]>([])
const images = ref<ImageItem[]>([])
const brands = ref<Brand[]>([])
const products = ref<Product[]>([])
const companies = ref<Company[]>([])
const customers = ref<Customer[]>([])
const cases = ref<KnowledgeCase[]>([])

const tabs = computed(() => {
  const all: { key: TabKey; label: string; count: number }[] = [
    { key: 'document', label: '文档', count: docs.value.length },
    { key: 'image', label: '图片', count: images.value.length },
    { key: 'brand', label: '品牌', count: brands.value.length },
    { key: 'product', label: '产品', count: products.value.length },
    { key: 'company', label: '企业', count: companies.value.length },
    { key: 'customer', label: '客户', count: customers.value.length },
    { key: 'case', label: '案例', count: cases.value.length },
  ]
  return props.hideDocument ? all.filter((tab) => tab.key !== 'document') : all
})

const pickedKeys = computed(() => new Set(picked.value.map(refKey)))

async function loadAll(): Promise<void> {
  loading.value = true
  error.value = ''
  const tasks = [
    listDocuments({ page: 1, page_size: 100, status: 'completed' }).then((r) => (docs.value = r.items)),
    listImages({ page: 1, page_size: 100 }).then((r) => (images.value = r.items.filter((i) => i.status === 'completed'))),
    listBrands({ page: 1, page_size: 100 }).then((r) => (brands.value = r.items)),
    listProducts({ page: 1, page_size: 100 }).then((r) => (products.value = r.items)),
    listCompanies({ page: 1, page_size: 100 }).then((r) => (companies.value = r.items)),
    listCustomers({ page: 1, page_size: 100 }).then((r) => (customers.value = r.items)),
    listCases({ page: 1, page_size: 100 }).then((r) => (cases.value = r.items)),
  ]
  const results = await Promise.allSettled(tasks)
  const failed = results.filter((r) => r.status === 'rejected')
  if (failed.length === results.length) {
    error.value = contentFlowErrorText((failed[0] as PromiseRejectedResult).reason, '加载参考素材失败')
  } else if (failed.length > 0) {
    ElMessage.warning('部分参考素材加载失败，已展示可用内容')
  }
  loaded.value = true
  loading.value = false
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) {
      picked.value = [...props.selected]
      if (!loaded.value && !loading.value) void loadAll()
    }
  },
)

function isPicked(ref: SelectedReference): boolean {
  return pickedKeys.value.has(refKey(ref))
}

function toggle(ref: SelectedReference): void {
  const key = refKey(ref)
  if (pickedKeys.value.has(key)) {
    picked.value = picked.value.filter((item) => refKey(item) !== key)
    return
  }
  if (picked.value.length >= MAX_REFS) {
    ElMessage.warning(`参考素材最多选择 ${MAX_REFS} 个`)
    return
  }
  picked.value = [...picked.value, ref]
}

function removePicked(key: string): void {
  picked.value = picked.value.filter((item) => refKey(item) !== key)
}

async function onUploadDoc(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  uploading.value = true
  try {
    const doc = await uploadDocument(file, { title: file.name })
    docs.value = [doc, ...docs.value]
    const ref: SelectedReference = { kind: 'document', id: doc.id, title: doc.title, fileType: doc.file_type }
    if (!isPicked(ref)) toggle(ref)
    ElMessage.success('文档已上传并加入参考')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '文档上传失败'))
  } finally {
    uploading.value = false
  }
}

async function onUploadImage(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  uploading.value = true
  try {
    const img = await uploadImageAsset(file)
    images.value = [img, ...images.value]
    const ref: SelectedReference = {
      kind: 'image',
      id: img.id,
      url: img.file_path,
      title: img.title || img.file_name || file.name,
    }
    if (!isPicked(ref)) toggle(ref)
    ElMessage.success('图片已上传并加入参考')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '图片上传失败'))
  } finally {
    uploading.value = false
  }
}

function confirm(): void {
  emit('confirm', [...picked.value])
  emit('update:modelValue', false)
}

function retry(): void {
  void loadAll()
}
</script>

<template>
  <el-dialog
    :model-value="modelValue"
    title="选择参考素材"
    width="820px"
    destroy-on-close
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="ref-dialog">
      <div class="ref-tabs">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          type="button"
          class="ref-tab"
          :class="{ 'is-active': activeTab === tab.key }"
          @click="activeTab = tab.key"
        >
          {{ tab.label }}
          <span class="tab-count">{{ tab.count }}</span>
        </button>
      </div>

      <div v-if="picked.length > 0" class="picked-bar">
        <span class="picked-title">已选 {{ picked.length }} / {{ MAX_REFS }}</span>
        <span v-for="ref in picked" :key="refKey(ref)" class="picked-chip">
          <span class="chip-kind">{{ refKindLabel(ref.kind) }}</span>
          {{ ref.kind === 'document' || ref.kind === 'case' ? ref.title : ref.kind === 'image' ? ref.title || '图片' : ref.name }}
          <button type="button" class="chip-remove" @click="removePicked(refKey(ref))">×</button>
        </span>
      </div>

      <div v-if="error" class="ref-error">
        <span>{{ error }}</span>
        <el-button link type="primary" size="small" @click="retry">重试</el-button>
      </div>

      <div v-loading="loading" class="ref-body">
        <div v-if="!loading && !error && loaded && tabs.find((t) => t.key === activeTab)?.count === 0" class="ref-empty">
          <el-empty :description="`暂无${refKindLabel(activeTab)}素材`" :image-size="64" />
        </div>

        <template v-if="activeTab === 'document'">
          <div class="upload-row">
            <el-button size="small" :icon="Upload" :loading="uploading" @click="docInputRef?.click()">
              上传新文档
            </el-button>
            <span class="content-muted">上传后自动解析并加入参考</span>
            <input ref="docInputRef" type="file" accept=".pdf,.docx,.doc,.xlsx,.xls,.csv,.pptx,.ppt,.md,.html,.htm,.txt" class="hidden-input" @change="onUploadDoc" />
          </div>
          <div class="check-list">
            <label v-for="doc in docs" :key="doc.id" class="check-row" :class="{ 'is-picked': pickedKeys.has(`document:${doc.id}`) }">
              <el-checkbox :model-value="isPicked({ kind: 'document', id: doc.id, title: doc.title })" @update:model-value="toggle({ kind: 'document', id: doc.id, title: doc.title, fileType: doc.file_type })" />
              <span class="row-title">{{ doc.title }}</span>
              <span class="row-meta">{{ doc.file_name }}</span>
            </label>
          </div>
        </template>

        <template v-else-if="activeTab === 'image'">
          <div class="upload-row">
            <el-button size="small" :icon="Upload" :loading="uploading" @click="imgInputRef?.click()">
              上传新图片
            </el-button>
            <span class="content-muted">图片作为多模态参考图发送给模型</span>
            <input ref="imgInputRef" type="file" accept="image/png,image/jpeg,image/webp,image/gif" class="hidden-input" @change="onUploadImage" />
          </div>
          <div class="image-grid">
            <button
              v-for="img in images"
              :key="img.id"
              type="button"
              class="image-card"
              :class="{ 'is-picked': pickedKeys.has(`image:${img.id}`) }"
              @click="toggle({ kind: 'image', id: img.id, url: img.file_path, title: img.title || img.file_name || '图片' })"
            >
              <img :src="img.thumbnail_path || img.file_path" alt="" class="image-thumb" />
              <span class="image-title">{{ img.title || img.file_name || '未命名图片' }}</span>
            </button>
          </div>
        </template>

        <template v-else>
          <div class="check-list">
            <template v-if="activeTab === 'brand'">
              <label v-for="item in brands" :key="item.id" class="check-row" :class="{ 'is-picked': pickedKeys.has(`brand:${item.id}`) }">
                <el-checkbox :model-value="isPicked({ kind: 'brand', id: item.id, name: item.name })" @update:model-value="toggle({ kind: 'brand', id: item.id, name: item.name })" />
                <span class="row-title">{{ item.name }}</span>
                <span class="row-meta">{{ item.slogan || '' }}</span>
              </label>
            </template>
            <template v-else-if="activeTab === 'product'">
              <label v-for="item in products" :key="item.id" class="check-row" :class="{ 'is-picked': pickedKeys.has(`product:${item.id}`) }">
                <el-checkbox :model-value="isPicked({ kind: 'product', id: item.id, name: item.name })" @update:model-value="toggle({ kind: 'product', id: item.id, name: item.name })" />
                <span class="row-title">{{ item.name }}</span>
                <span class="row-meta">{{ item.category || '' }}</span>
              </label>
            </template>
            <template v-else-if="activeTab === 'company'">
              <label v-for="item in companies" :key="item.id" class="check-row" :class="{ 'is-picked': pickedKeys.has(`company:${item.id}`) }">
                <el-checkbox :model-value="isPicked({ kind: 'company', id: item.id, name: item.name })" @update:model-value="toggle({ kind: 'company', id: item.id, name: item.name })" />
                <span class="row-title">{{ item.name }}</span>
                <span class="row-meta">{{ item.industry || '' }}</span>
              </label>
            </template>
            <template v-else-if="activeTab === 'customer'">
              <label v-for="item in customers" :key="item.id" class="check-row" :class="{ 'is-picked': pickedKeys.has(`customer:${item.id}`) }">
                <el-checkbox :model-value="isPicked({ kind: 'customer', id: item.id, name: item.name })" @update:model-value="toggle({ kind: 'customer', id: item.id, name: item.name })" />
                <span class="row-title">{{ item.name }}</span>
                <span class="row-meta">{{ item.company_name || '' }}</span>
              </label>
            </template>
            <template v-else-if="activeTab === 'case'">
              <label v-for="item in cases" :key="item.id" class="check-row" :class="{ 'is-picked': pickedKeys.has(`case:${item.id}`) }">
                <el-checkbox :model-value="isPicked({ kind: 'case', id: item.id, title: item.title })" @update:model-value="toggle({ kind: 'case', id: item.id, title: item.title })" />
                <span class="row-title">{{ item.title }}</span>
                <span class="row-meta">{{ item.category || '' }}</span>
              </label>
            </template>
          </div>
        </template>
      </div>
    </div>

    <template #footer>
      <el-button @click="emit('update:modelValue', false)">取消</el-button>
      <el-button type="primary" @click="confirm">确定（{{ picked.length }}）</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.ref-dialog {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.ref-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.ref-tab {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 4px 11px;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.ref-tab.is-active {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.tab-count {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.picked-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  padding: var(--space-3);
  background: var(--panel-2);
  border-radius: var(--radius-sm);
}

.picked-title {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.picked-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 1px 6px;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
}

.chip-kind {
  color: var(--primary-deep);
  font-weight: var(--font-weight-semibold);
}

.chip-remove {
  padding: 0 2px;
  color: var(--muted);
  font-size: 13px;
  background: transparent;
  border: 0;
  cursor: pointer;
}

.chip-remove:hover {
  color: var(--red);
}

.ref-error {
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

.ref-body {
  min-height: 220px;
  max-height: 50vh;
  overflow-y: auto;
}

.ref-empty {
  display: grid;
  place-items: center;
  min-height: 180px;
}

.upload-row {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin-bottom: var(--space-3);
}

.hidden-input {
  display: none;
}

.check-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
}

.check-row {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  padding: var(--space-2) var(--space-3);
  background: var(--panel);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.check-row.is-picked {
  background: var(--primary-soft);
  border-color: var(--primary);
}

.row-title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.row-meta {
  flex-shrink: 0;
  max-width: 180px;
  overflow: hidden;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.image-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--space-3);
}

.image-card {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: var(--space-2);
  text-align: left;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.image-card.is-picked {
  background: var(--primary-soft);
  border-color: var(--primary);
}

.image-thumb {
  width: 100%;
  height: 92px;
  object-fit: cover;
  border-radius: var(--radius-md);
  background: var(--panel-2);
}

.image-title {
  overflow: hidden;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

@media (max-width: 700px) {
  .image-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
