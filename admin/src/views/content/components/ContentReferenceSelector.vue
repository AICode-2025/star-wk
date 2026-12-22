<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import {
  contentFlowErrorText,
  listBrands,
  listCases,
  listCompanies,
  listCustomers,
  listDocuments,
  listProducts,
  type ReferenceConfig,
} from '@/api/content-flow'

const props = defineProps<{
  modelValue: ReferenceConfig
}>()

const emit = defineEmits<{
  'update:modelValue': [value: ReferenceConfig]
}>()

interface RefOption {
  id: string
  label: string
}

const loading = ref(false)
const error = ref('')
const loaded = ref(false)
const options = reactive({
  companies: [] as RefOption[],
  brands: [] as RefOption[],
  products: [] as RefOption[],
  customers: [] as RefOption[],
  cases: [] as RefOption[],
  documents: [] as RefOption[],
})

const mode = computed({
  get: () => props.modelValue.mode ?? 'none',
  set: (value: 'auto' | 'custom' | 'none') => update({ mode: value }),
})

function update(patch: Partial<ReferenceConfig>): void {
  emit('update:modelValue', { ...props.modelValue, ...patch })
}

async function loadOptions(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const [companies, brands, products, customers, cases, documents] = await Promise.all([
      listCompanies({ page: 1, page_size: 100 }),
      listBrands({ page: 1, page_size: 100 }),
      listProducts({ page: 1, page_size: 100 }),
      listCustomers({ page: 1, page_size: 100 }),
      listCases({ page: 1, page_size: 100 }),
      listDocuments({ page: 1, page_size: 100 }),
    ])
    options.companies = companies.items.map((item) => ({ id: item.id, label: item.name }))
    options.brands = brands.items.map((item) => ({ id: item.id, label: item.name }))
    options.products = products.items.map((item) => ({ id: item.id, label: item.name }))
    options.customers = customers.items.map((item) => ({ id: item.id, label: item.name }))
    options.cases = cases.items.map((item) => ({ id: item.id, label: item.title }))
    options.documents = documents.items.map((item) => ({ id: item.id, label: item.title }))
    loaded.value = true
  } catch (err) {
    error.value = contentFlowErrorText(err, '加载参考素材失败')
    ElMessage.error(error.value)
  } finally {
    loading.value = false
  }
}

watch(
  () => props.modelValue.mode,
  (next) => {
    if (next === 'custom' && !loaded.value && !loading.value) void loadOptions()
  },
  { immediate: true },
)

const groups = computed(() => [
  { key: 'company_ids' as const, title: '企业信息', items: options.companies },
  { key: 'brand_ids' as const, title: '品牌', items: options.brands },
  { key: 'product_ids' as const, title: '产品', items: options.products },
  { key: 'customer_ids' as const, title: '目标客户', items: options.customers },
  { key: 'case_ids' as const, title: '案例', items: options.cases },
  { key: 'document_ids' as const, title: '文档', items: options.documents },
])

function selectedOf(key: keyof ReferenceConfig): string[] {
  const value = props.modelValue[key]
  return Array.isArray(value) ? (value as string[]) : []
}

function setSelected(key: keyof ReferenceConfig, value: string[]): void {
  update({ [key]: value } as Partial<ReferenceConfig>)
}

function retry(): void {
  void loadOptions()
}
</script>

<template>
  <div class="ref-selector">
    <el-radio-group v-model="mode" size="small">
      <el-radio-button value="none">不参考</el-radio-button>
      <el-radio-button value="auto">检索知识库</el-radio-button>
      <el-radio-button value="custom">自定义素材</el-radio-button>
    </el-radio-group>

    <p v-if="mode === 'auto'" class="ref-hint">生成时自动检索知识库中与提示词最相关的内容作为参考。</p>

    <div v-if="mode === 'custom'" class="custom-panel">
      <div v-if="error" class="ref-error">
        <span>{{ error }}</span>
        <el-button size="small" @click="retry">重试</el-button>
      </div>
      <div v-loading="loading" class="custom-groups">
        <div v-if="!loading && !error && loaded" class="custom-groups-inner">
          <div v-for="group in groups" :key="group.key" class="ref-group">
            <p class="group-title">{{ group.title }}（{{ group.items.length }}）</p>
            <p v-if="group.items.length === 0" class="group-empty">暂无数据</p>
            <el-checkbox-group
              v-else
              :model-value="selectedOf(group.key)"
              class="group-checks"
              @update:model-value="(value) => setSelected(group.key, value as string[])"
            >
              <el-checkbox v-for="item in group.items" :key="item.id" :value="item.id" class="group-check">
                {{ item.label }}
              </el-checkbox>
            </el-checkbox-group>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.ref-selector {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.ref-hint {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.6;
}

.custom-panel {
  padding: var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-sm);
}

.ref-error {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  margin-bottom: var(--space-3);
  padding: var(--space-2) var(--space-3);
  color: var(--red);
  font-size: var(--font-size-xs);
  background: var(--red-soft);
  border: 1px solid var(--red);
  border-radius: var(--radius-sm);
}

.custom-groups {
  min-height: 60px;
}

.custom-groups-inner {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-4);
}

.ref-group {
  min-width: 0;
}

.group-title {
  margin: 0 0 var(--space-2);
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.group-empty {
  margin: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.group-checks {
  display: flex;
  flex-direction: column;
  gap: 2px;
  max-height: 160px;
  overflow-y: auto;
}

.group-check {
  height: 26px;
  margin-right: 0;
}

@media (max-width: 900px) {
  .custom-groups-inner {
    grid-template-columns: 1fr;
  }
}
</style>
