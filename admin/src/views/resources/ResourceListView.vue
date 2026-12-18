<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { Plus, Refresh, Search, Warning } from '@element-plus/icons-vue'
import { listResources } from '@/api/resources'
import { listAllCategories } from '@/api/categories'
import { listAllTags } from '@/api/tags'
import BatchPricingDialog from '@/components/BatchPricingDialog.vue'
import PublishJobDialog from '@/components/PublishJobDialog.vue'
import TakedownDialog from '@/components/TakedownDialog.vue'
import { useUserStore } from '@/stores'
import type {
  Category,
  PublishJobTarget,
  Resource,
  ResourceStatus,
  ResourceType,
  Tag,
} from '@/types'
import {
  ACCESS_MODE_OPTIONS,
  MP_VISIBLE_FILTER_OPTIONS,
  PUBLISH_CHANNEL_OPTIONS,
  RESOURCE_STATUS_OPTIONS,
  RESOURCE_STATUS_TAG,
  RESOURCE_TYPE_OPTIONS,
  STORAGE_KIND_OPTIONS,
  formatPrice,
  getResourceChannels,
  mpVisibleFilterToBool,
  optionLabel,
  type MpVisibleFilter,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const router = useRouter()
const userStore = useUserStore()

const loading = ref(false)
const resources = ref<Resource[]>([])
const total = ref(0)
const categories = ref<Category[]>([])
const tags = ref<Tag[]>([])

const filters = reactive({
  keyword: '',
  type: '' as ResourceType | '',
  status: '' as ResourceStatus | '',
  categoryId: '' as number | '',
  tagId: '' as number | '',
  accessMode: '' as '' | (typeof ACCESS_MODE_OPTIONS)[number]['value'],
  sourceType: '',
  mpVisible: '' as MpVisibleFilter,
  sort: 'updated_at:desc',
  page: 1,
  pageSize: 20,
})

const sourceTypeOptions = [{ value: 'import_biji', label: '得到大脑导入' }]

const sortOptions = [
  { value: 'updated_at:desc', label: '最近更新' },
  { value: 'updated_at:asc', label: '最早更新' },
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'created_at:asc', label: '最早创建' },
  { value: 'price:asc', label: '价格从低到高' },
  { value: 'price:desc', label: '价格从高到低' },
  { value: 'resource_id:desc', label: 'ID 倒序' },
  { value: 'resource_id:asc', label: 'ID 正序' },
]

const canEdit = computed(() => userStore.hasPermission('resource.edit'))
const canPublish = computed(() => userStore.hasPermission('resource.publish'))
const canPrice = computed(() => userStore.hasPermission('resource.price'))
const canTakedown = computed(() => userStore.hasPermission('resource.takedown'))
const canBatchPrice = computed(() => canEdit.value && canPrice.value)

const categoryNameMap = computed(() => new Map(categories.value.map((item) => [item.category_id, item.name])))
const tagNameMap = computed(() => new Map(tags.value.map((item) => [item.tag_id, item.name])))

function categoryNames(row: Resource): string {
  const ids = row.category_ids ?? []
  const names = ids.map((id) => categoryNameMap.value.get(id)).filter((name): name is string => Boolean(name))
  return names.length ? names.join('、') : '—'
}

function tagNames(row: Resource): string[] {
  const ids = row.tag_ids ?? []
  return ids.map((id) => tagNameMap.value.get(id)).filter((name): name is string => Boolean(name))
}

function channelText(row: Resource): string {
  const channels = getResourceChannels(row)
  if (!channels.length) return '—'
  return channels
    .map((channel) => PUBLISH_CHANNEL_OPTIONS.find((item) => item.value === channel)?.label ?? channel)
    .join('、')
}

async function fetchList(): Promise<void> {
  loading.value = true
  try {
    const data = await listResources({
      page: filters.page,
      page_size: filters.pageSize,
      sort: filters.sort,
      keyword: filters.keyword.trim() || undefined,
      type: filters.type || undefined,
      status: filters.status || undefined,
      access_mode: filters.accessMode || undefined,
      source_type: filters.sourceType || undefined,
      category_id: filters.categoryId === '' ? undefined : filters.categoryId,
      tag_id: filters.tagId === '' ? undefined : filters.tagId,
      mp_visible: mpVisibleFilterToBool(filters.mpVisible),
    })
    resources.value = data.list
    total.value = data.total
    tableRef.value?.clearSelection()
    selectedResources.value = []
  } catch {
    resources.value = []
    total.value = 0
  } finally {
    loading.value = false
  }
}

async function fetchOptions(): Promise<void> {
  const [categoryResult, tagResult] = await Promise.allSettled([listAllCategories(), listAllTags()])
  if (categoryResult.status === 'fulfilled') categories.value = categoryResult.value
  if (tagResult.status === 'fulfilled') tags.value = tagResult.value
}

function applyFilters(): void {
  filters.page = 1
  void fetchList()
}

function resetFilters(): void {
  filters.keyword = ''
  filters.type = ''
  filters.status = ''
  filters.categoryId = ''
  filters.tagId = ''
  filters.accessMode = ''
  filters.sourceType = ''
  filters.mpVisible = ''
  filters.sort = 'updated_at:desc'
  filters.page = 1
  void fetchList()
}

function handlePageChange(page: number): void {
  filters.page = page
  void fetchList()
}

function handleSizeChange(size: number): void {
  filters.pageSize = size
  filters.page = 1
  void fetchList()
}

function goCreate(): void {
  void router.push('/resources/new')
}

function goDetail(row: Resource): void {
  void router.push(`/resources/${row.resource_id}`)
}

// 批量选择与批量改价
const tableRef = ref<{ clearSelection: () => void } | null>(null)
const selectedResources = ref<Resource[]>([])
const batchVisible = ref(false)
const batchDialogResources = ref<Resource[]>([])

function handleSelectionChange(rows: Resource[]): void {
  selectedResources.value = rows
}

function openBatchPricing(): void {
  if (!canBatchPrice.value) {
    ElMessage.warning('批量改价需要 resource.edit 与 resource.price 权限')
    return
  }
  if (!selectedResources.value.length) {
    ElMessage.warning('请先在资源列表选择至少一个资源')
    return
  }
  batchDialogResources.value = [...selectedResources.value]
  batchVisible.value = true
}

function handleBatchCompleted(): void {
  void fetchList()
}

// 侵权待下架 / 确认侵权下架
const takedownVisible = ref(false)
const takedownMode = ref<'pending' | 'confirm'>('pending')
const takedownTarget = ref<Resource | null>(null)

function openTakedown(row: Resource, mode: 'pending' | 'confirm'): void {
  takedownTarget.value = row
  takedownMode.value = mode
  takedownVisible.value = true
}

function handleTakedownDone(): void {
  void fetchList()
}

// 手动发布/下线/重新发布（统一走 POST /publish-jobs）
type PublishJobMode = 'publish' | 'offline' | 'republish'

const publishJobVisible = ref(false)
const publishJobMode = ref<PublishJobMode>('publish')
const publishJobTargets = ref<PublishJobTarget[]>([])

function toPublishTarget(row: Resource): PublishJobTarget {
  return {
    id: row.resource_id,
    title: row.title,
    status: row.status,
    storage_kind: row.storage_kind,
    mp_compliance: row.mp_compliance ?? null,
  }
}

function openPublishJob(targets: Resource[], mode: PublishJobMode): void {
  if (!canPublish.value) {
    ElMessage.warning('需要 resource.publish 权限')
    return
  }
  if (!targets.length) {
    ElMessage.warning('请先勾选至少一个资源')
    return
  }
  if (targets.length > 100) {
    ElMessage.warning(`单次最多操作 100 条，当前已选 ${targets.length} 条，请减少选择后分批提交`)
    return
  }
  publishJobTargets.value = targets.map(toPublishTarget)
  publishJobMode.value = mode
  publishJobVisible.value = true
}

function openBatchJob(mode: PublishJobMode): void {
  openPublishJob(selectedResources.value, mode)
}

function openSingleJob(row: Resource, mode: PublishJobMode): void {
  openPublishJob([row], mode)
}

function handlePublishJobCompleted(): void {
  void fetchList()
}

onMounted(() => {
  void fetchOptions()
  void fetchList()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>资源</h1>
        <p class="sub">资源列表、创建/编辑、发布与下架；共 {{ total }} 条</p>
      </div>
      <div class="page-actions">
        <el-button
          v-if="canBatchPrice"
          type="warning"
          plain
          :disabled="!selectedResources.length"
          @click="openBatchPricing"
        >
          批量改价（{{ selectedResources.length }}）
        </el-button>
        <template v-if="canPublish">
          <el-button type="primary" @click="openBatchJob('publish')">发布（{{ selectedResources.length }}）</el-button>
          <el-button type="danger" plain @click="openBatchJob('offline')">下线（{{ selectedResources.length }}）</el-button>
          <el-button @click="openBatchJob('republish')">重新发布（{{ selectedResources.length }}）</el-button>
        </template>
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
        <el-button v-if="canEdit" type="primary" :icon="Plus" @click="goCreate">新建资源</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.keyword"
          class="keyword-input"
          placeholder="搜索标题 / 摘要"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select v-model="filters.type" class="filter-select" placeholder="资源类型" clearable @change="applyFilters">
          <el-option v-for="item in RESOURCE_TYPE_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <el-select v-model="filters.status" class="filter-select" placeholder="状态" clearable @change="applyFilters">
          <el-option
            v-for="item in RESOURCE_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="filters.categoryId"
          class="filter-select"
          placeholder="分类"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in categories"
            :key="item.category_id"
            :label="item.name"
            :value="item.category_id"
          />
        </el-select>
        <el-select v-model="filters.tagId" class="filter-select" placeholder="标签" clearable @change="applyFilters">
          <el-option v-for="item in tags" :key="item.tag_id" :label="item.name" :value="item.tag_id" />
        </el-select>
        <el-select
          v-model="filters.accessMode"
          class="filter-select"
          placeholder="付费模式"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in ACCESS_MODE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="filters.sourceType"
          class="filter-select"
          placeholder="来源"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in sourceTypeOptions"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="filters.mpVisible"
          class="filter-select"
          placeholder="小程序可见性"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in MP_VISIBLE_FILTER_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.sort" class="filter-select sort-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <el-table
        ref="tableRef"
        v-loading="loading"
        :data="resources"
        row-key="resource_id"
        empty-text="暂无资源"
        @selection-change="handleSelectionChange"
      >
        <el-table-column v-if="canBatchPrice || canPublish" type="selection" width="44" fixed="left" />
        <el-table-column label="ID" width="80">
          <template #default="{ row }">
            <span class="mono">{{ row.resource_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="标题" min-width="240">
          <template #default="{ row }">
            <div class="res-title">{{ row.title }}</div>
            <div v-if="row.subtitle || row.summary" class="res-sub">{{ row.subtitle || row.summary }}</div>
          </template>
        </el-table-column>
        <el-table-column label="类型" width="90">
          <template #default="{ row }">{{ optionLabel(RESOURCE_TYPE_OPTIONS, row.type) }}</template>
        </el-table-column>
        <el-table-column label="分类" min-width="130">
          <template #default="{ row }">{{ categoryNames(row) }}</template>
        </el-table-column>
        <el-table-column label="标签" min-width="140">
          <template #default="{ row }">
            <div v-if="tagNames(row).length" class="tag-list">
              <el-tag v-for="name in tagNames(row).slice(0, 2)" :key="name" size="small" type="info" effect="plain">
                {{ name }}
              </el-tag>
              <span v-if="tagNames(row).length > 2" class="muted">+{{ tagNames(row).length - 2 }}</span>
            </div>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="价格" width="96">
          <template #default="{ row }">
            <span class="mono price-text">{{ formatPrice(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag :type="RESOURCE_STATUS_TAG[row.status as ResourceStatus]" size="small" effect="light">
              {{ optionLabel(RESOURCE_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="存储" width="96">
          <template #default="{ row }">{{ optionLabel(STORAGE_KIND_OPTIONS, row.storage_kind) }}</template>
        </el-table-column>
        <el-table-column label="小程序可见" width="120">
          <template #default="{ row }">
            <el-tag
              :type="row.mp_visible === false ? 'warning' : 'success'"
              size="small"
              effect="plain"
            >
              {{ row.mp_visible === false ? '继承不可见' : '可见' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="通道" width="120">
          <template #default="{ row }">
            <span class="muted">{{ channelText(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="360" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="goDetail(row)">详情</el-button>
              <el-button v-if="canEdit" link type="primary" size="small" @click="goDetail(row)">编辑</el-button>
              <el-button
                v-if="canPublish && (row.status === 'draft' || row.status === 'published')"
                link
                type="primary"
                size="small"
                @click="openSingleJob(row, 'publish')"
              >
                发布
              </el-button>
              <el-button
                v-if="canPublish && row.status === 'published'"
                link
                type="danger"
                size="small"
                @click="openSingleJob(row, 'offline')"
              >
                下线
              </el-button>
              <el-button
                v-if="canPublish && row.status === 'offline'"
                link
                type="primary"
                size="small"
                @click="openSingleJob(row, 'republish')"
              >
                重新发布
              </el-button>
              <el-tooltip content="侵权待下架" placement="top">
                <el-button
                  v-if="canTakedown && row.status === 'published'"
                  link
                  type="warning"
                  size="small"
                  :icon="Warning"
                  aria-label="侵权待下架"
                  @click="openTakedown(row, 'pending')"
                />
              </el-tooltip>
              <el-button
                v-if="canTakedown && row.status === 'takedown_pending'"
                link
                type="danger"
                size="small"
                @click="openTakedown(row, 'confirm')"
              >
                确认侵权下架
              </el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager">
        <span>共 {{ total }} 条</span>
        <el-pagination
          :current-page="filters.page"
          :page-size="filters.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="total"
          layout="sizes, prev, pager, next"
          background
          @current-change="handlePageChange"
          @size-change="handleSizeChange"
        />
      </div>
    </div>

    <PublishJobDialog
      v-model="publishJobVisible"
      content-type="resource"
      :mode="publishJobMode"
      :targets="publishJobTargets"
      @completed="handlePublishJobCompleted"
    />

    <BatchPricingDialog
      v-model="batchVisible"
      :resources="batchDialogResources"
      @completed="handleBatchCompleted"
    />

    <TakedownDialog
      v-model="takedownVisible"
      :resource="takedownTarget"
      :mode="takedownMode"
      @done="handleTakedownDone"
    />
  </section>
</template>

<style scoped>
.keyword-input {
  width: 210px;
}

.filter-select {
  width: 128px;
}

.sort-select {
  width: 150px;
}

.res-title {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  line-height: 1.4;
}

.res-sub {
  margin-top: 2px;
  overflow: hidden;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.tag-list {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-1);
}

.price-text {
  color: var(--text);
}
</style>
