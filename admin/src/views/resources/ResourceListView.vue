<script setup lang="ts">
import { computed, onActivated, onBeforeUnmount, onDeactivated, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { ArrowDown, Close, Filter, MoreFilled, Plus, Refresh, Search } from '@element-plus/icons-vue'
import { listResources } from '@/api/resources'
import { listAllCategories } from '@/api/categories'
import { listAllTags } from '@/api/tags'
import BatchPricingDialog from '@/components/BatchPricingDialog.vue'
import ListErrorBar from '@/components/ListErrorBar.vue'
import PublishJobDialog from '@/components/PublishJobDialog.vue'
import TakedownDialog from '@/components/TakedownDialog.vue'
import { useUserStore } from '@/stores'
import { useIsMobile } from '@/composables/useIsMobile'
import { useListState } from '@/composables/useListState'
import type {
  Category,
  PublishJobTarget,
  Resource,
  ResourceListQuery,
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

const loadingMore = ref(false)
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

/** 移动端（< 900px）：筛选面板下沉为底部抽屉，列表改卡片 + 滚动加载 */
const isMobile = useIsMobile()
const mobileFilterOpen = ref(false)
const hasMore = computed(() => resources.value.length < total.value)
/** 「筛选」按钮角标：不含关键词与排序，与效果图口径一致 */
const activeFilterCount = computed(
  () =>
    [filters.type, filters.status, filters.categoryId, filters.tagId, filters.accessMode, filters.sourceType, filters.mpVisible]
      .filter((value) => value !== '' && value !== null && value !== undefined).length,
)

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

function buildQuery(page: number): ResourceListQuery {
  return {
    page,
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
  }
}

const {
  loading,
  error,
  list: resources,
  total,
  isEmpty,
  tableEmptyText,
  load: loadResources,
  retry: retryList,
} = useListState(
  (query: ResourceListQuery) => listResources(query),
  {
    emptyText: '暂无资源',
    errorFallback: '加载资源列表失败',
    onSuccess: (data) => {
      if (typeof data.page === 'number' && data.page !== filters.page) filters.page = data.page
      tableRef.value?.clearSelection()
      selectedResources.value = []
    },
  },
)

function fetchList(page = 1): Promise<void> {
  filters.page = page
  return loadResources(buildQuery(page))
}

/** 刷新当前页（保持桌面分页位置） */
function refreshList(): void {
  void fetchList(filters.page)
}

/** 移动端滚动到底加载下一页，追加到现有列表 */
async function loadMore(): Promise<void> {
  if (!isMobile.value || loading.value || loadingMore.value || !hasMore.value) return
  loadingMore.value = true
  try {
    const next = filters.page + 1
    const data = await listResources(buildQuery(next))
    filters.page = next
    resources.value = [...resources.value, ...data.list]
    total.value = data.total
  } catch {
    // 加载失败保留已加载数据，滚动到底可重试
  } finally {
    loadingMore.value = false
  }
}

let scrollBound = false

function onWindowScroll(): void {
  if (!isMobile.value) return
  const doc = document.documentElement
  if (window.innerHeight + window.scrollY < doc.scrollHeight - 240) return
  void loadMore()
}

function bindScroll(): void {
  if (scrollBound) return
  window.addEventListener('scroll', onWindowScroll, { passive: true })
  scrollBound = true
}

function unbindScroll(): void {
  if (!scrollBound) return
  window.removeEventListener('scroll', onWindowScroll)
  scrollBound = false
}

async function fetchOptions(): Promise<void> {
  const [categoryResult, tagResult] = await Promise.allSettled([listAllCategories(), listAllTags()])
  if (categoryResult.status === 'fulfilled') categories.value = categoryResult.value
  if (tagResult.status === 'fulfilled') tags.value = tagResult.value
}

function applyFilters(): void {
  void fetchList(1)
}

/** 移动端筛选面板：查询即收起抽屉 */
function applyMobileFilters(): void {
  mobileFilterOpen.value = false
  applyFilters()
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
  void fetchList(1)
}

function handlePageChange(page: number): void {
  void fetchList(page)
}

function handleSizeChange(size: number): void {
  filters.pageSize = size
  void fetchList(1)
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
  refreshList()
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
  refreshList()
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
  refreshList()
}

/** 行内「更多」下拉（桌面表格与移动卡片共用） */
function handleRowAction(row: Resource, command: string): void {
  if (command === 'publish' || command === 'offline' || command === 'republish') {
    openSingleJob(row, command)
    return
  }
  if (command === 'takedown_pending') {
    openTakedown(row, 'pending')
    return
  }
  if (command === 'takedown_confirm') openTakedown(row, 'confirm')
}

/** 移动卡片时间省空间：MM-DD HH:mm */
function shortDateTime(value?: string | null): string {
  const text = formatDateTime(value)
  return /^\d{4}-/.test(text) ? text.slice(5) : text
}

onMounted(() => {
  bindScroll()
  void fetchOptions()
  void fetchList(1)
})

onActivated(bindScroll)
onDeactivated(unbindScroll)
onBeforeUnmount(unbindScroll)

/** 断点切换（卡片累加 ↔ 表格分页）时回到第一页，避免两种视图共用一份错位的页码 */
watch(isMobile, () => {
  void fetchList(1)
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>资源</h1>
        <p class="sub">
          资源列表、创建/编辑、发布与下架；共 {{ total }} 条<template v-if="isMobile && activeFilterCount"> · 已筛选 {{ activeFilterCount }} 项</template>
        </p>
      </div>
      <div class="page-actions">
        <template v-if="!isMobile">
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
          <el-button :icon="Refresh" @click="refreshList">刷新</el-button>
        </template>
        <el-button v-if="canEdit" type="primary" :icon="Plus" @click="goCreate">新建资源</el-button>
      </div>
    </header>

    <div class="card">
      <!-- 移动端首屏：搜索 + 筛选（角标）+ 新建，其余条件收进底部面板 -->
      <div v-if="isMobile" class="m-toolbar">
        <el-input
          v-model="filters.keyword"
          class="m-search"
          placeholder="搜索标题 / 摘要"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <button class="m-filter-btn" type="button" @click="mobileFilterOpen = true">
          <el-icon><Filter /></el-icon>
          <span>筛选</span>
          <i v-if="activeFilterCount" class="m-filter-badge">{{ activeFilterCount }}</i>
        </button>
      </div>

      <div v-else class="toolbar">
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

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table
        v-if="!isMobile"
        ref="tableRef"
        v-loading="loading"
        :data="resources"
        row-key="resource_id"
        :empty-text="tableEmptyText"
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
        <el-table-column label="操作" width="160" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="goDetail(row)">详情</el-button>
              <el-button v-if="canEdit" link type="primary" size="small" @click="goDetail(row)">编辑</el-button>
              <el-dropdown
                v-if="canPublish || canTakedown"
                trigger="click"
                @command="(command: string) => handleRowAction(row, command)"
              >
                <el-button link type="primary" size="small">
                  更多
                  <el-icon class="more-caret"><ArrowDown /></el-icon>
                </el-button>
                <template #dropdown>
                  <el-dropdown-menu>
                    <el-dropdown-item
                      v-if="canPublish && (row.status === 'draft' || row.status === 'published')"
                      command="publish"
                    >
                      发布
                    </el-dropdown-item>
                    <el-dropdown-item v-if="canPublish && row.status === 'offline'" command="republish">
                      重新发布
                    </el-dropdown-item>
                    <el-dropdown-item v-if="canPublish && row.status === 'published'" command="offline" divided>
                      下线
                    </el-dropdown-item>
                    <el-dropdown-item
                      v-if="canTakedown && row.status === 'published'"
                      command="takedown_pending"
                    >
                      侵权待下架
                    </el-dropdown-item>
                    <el-dropdown-item
                      v-if="canTakedown && row.status === 'takedown_pending'"
                      command="takedown_confirm"
                    >
                      确认侵权下架
                    </el-dropdown-item>
                  </el-dropdown-menu>
                </template>
              </el-dropdown>
            </div>
          </template>
        </el-table-column>
      </el-table>

      <!-- 移动端卡片列表：状态在标题右侧，键值对只留判断状态必需的 4 项 -->
      <div v-if="isMobile" v-loading="loading" class="m-cards">
        <article v-for="row in resources" :key="row.resource_id" class="mcard">
          <div class="mcard-top">
            <h3 class="mcard-title">{{ row.title }}</h3>
            <el-tag :type="RESOURCE_STATUS_TAG[row.status as ResourceStatus]" size="small" effect="light">
              {{ optionLabel(RESOURCE_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </div>
          <div class="mcard-kv">
            <div>
              <span>存储</span>
              <b>{{ optionLabel(STORAGE_KIND_OPTIONS, row.storage_kind) }}</b>
            </div>
            <div>
              <span>小程序可见</span>
              <b :class="row.mp_visible === false ? 'warn' : 'ok'">
                {{ row.mp_visible === false ? '继承不可见' : '可见' }}
              </b>
            </div>
            <div>
              <span>渠道</span>
              <b>{{ channelText(row) }}</b>
            </div>
            <div>
              <span>更新时间</span>
              <b class="mono">{{ shortDateTime(row.updated_at) }}</b>
            </div>
          </div>
          <div class="mcard-actions">
            <button class="m-act" type="button" @click="goDetail(row)">详情</button>
            <button v-if="canEdit" class="m-act" type="button" @click="goDetail(row)">编辑</button>
            <el-dropdown
              v-if="canPublish || canTakedown"
              class="m-more"
              trigger="click"
              placement="top-end"
              @command="(command: string) => handleRowAction(row, command)"
            >
              <button class="m-act m-act-more" type="button">
                更多
                <el-icon><MoreFilled /></el-icon>
              </button>
              <template #dropdown>
                <el-dropdown-menu>
                  <el-dropdown-item
                    v-if="canPublish && (row.status === 'draft' || row.status === 'published')"
                    command="publish"
                  >
                    发布
                  </el-dropdown-item>
                  <el-dropdown-item v-if="canPublish && row.status === 'offline'" command="republish">
                    重新发布
                  </el-dropdown-item>
                  <el-dropdown-item v-if="canPublish && row.status === 'published'" command="offline">
                    下线
                  </el-dropdown-item>
                  <el-dropdown-item
                    v-if="canTakedown && row.status === 'published'"
                    command="takedown_pending"
                  >
                    侵权待下架
                  </el-dropdown-item>
                  <el-dropdown-item
                    v-if="canTakedown && row.status === 'takedown_pending'"
                    command="takedown_confirm"
                  >
                    确认侵权下架
                  </el-dropdown-item>
                </el-dropdown-menu>
              </template>
            </el-dropdown>
          </div>
        </article>
        <div v-if="isEmpty" class="empty-hint">暂无资源</div>
      </div>

      <!-- 移动端不做分页：滚动到底自动加载，末尾一行进度/到底提示 -->
      <div v-if="isMobile" class="m-load-state">
        <template v-if="loadingMore">加载中…</template>
        <template v-else-if="hasMore">已显示 {{ resources.length }} / 共 {{ total }}</template>
        <template v-else-if="resources.length">没有更多了</template>
      </div>

      <div v-if="!isMobile" class="pager">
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

    <!-- 移动端筛选底部面板：条件默认收起，点遮罩 / × 关闭 -->
    <template v-if="isMobile">
      <div class="m-sheet-mask" :class="{ show: mobileFilterOpen }" @click="mobileFilterOpen = false" />
      <div class="m-sheet" :class="{ show: mobileFilterOpen }">
        <div class="m-sheet-head">
          <b>筛选</b>
          <button class="m-sheet-close" type="button" aria-label="关闭筛选" @click="mobileFilterOpen = false">
            <el-icon><Close /></el-icon>
          </button>
        </div>
        <div class="m-sheet-grid">
          <label class="m-field">
            <span>资源类型</span>
            <el-select v-model="filters.type" placeholder="全部" clearable @change="applyFilters">
              <el-option v-for="item in RESOURCE_TYPE_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
            </el-select>
          </label>
          <label class="m-field">
            <span>状态</span>
            <el-select v-model="filters.status" placeholder="全部" clearable @change="applyFilters">
              <el-option
                v-for="item in RESOURCE_STATUS_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </label>
          <label class="m-field">
            <span>分类</span>
            <el-select v-model="filters.categoryId" placeholder="全部" clearable @change="applyFilters">
              <el-option
                v-for="item in categories"
                :key="item.category_id"
                :label="item.name"
                :value="item.category_id"
              />
            </el-select>
          </label>
          <label class="m-field">
            <span>标签</span>
            <el-select v-model="filters.tagId" placeholder="全部" clearable @change="applyFilters">
              <el-option v-for="item in tags" :key="item.tag_id" :label="item.name" :value="item.tag_id" />
            </el-select>
          </label>
          <label class="m-field">
            <span>付费模式</span>
            <el-select v-model="filters.accessMode" placeholder="全部" clearable @change="applyFilters">
              <el-option
                v-for="item in ACCESS_MODE_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </label>
          <label class="m-field">
            <span>来源</span>
            <el-select v-model="filters.sourceType" placeholder="全部" clearable @change="applyFilters">
              <el-option
                v-for="item in sourceTypeOptions"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </label>
          <label class="m-field">
            <span>小程序可见</span>
            <el-select v-model="filters.mpVisible" placeholder="全部" clearable @change="applyFilters">
              <el-option
                v-for="item in MP_VISIBLE_FILTER_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </label>
          <label class="m-field">
            <span>排序</span>
            <el-select v-model="filters.sort" @change="applyFilters">
              <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
            </el-select>
          </label>
        </div>
        <div class="m-sheet-foot">
          <el-button class="m-sheet-reset" @click="resetFilters">重置</el-button>
          <el-button type="primary" class="m-sheet-submit" @click="applyMobileFilters">
            查询（{{ total }}）
          </el-button>
        </div>
      </div>
    </template>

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

.more-caret {
  margin-left: 2px;
  font-size: 11px;
}

/* ===================== 移动端（< 900px）：搜索 + 筛选下沉 + 卡片列表 + 滚动加载 =====================
   断点与 tokens.css 的 --bp-md、composables/useIsMobile.ts 的 MOBILE_BREAKPOINT 一致 */

.m-toolbar {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-4) var(--space-4);
  border-bottom: 1px solid var(--line-2);
}

.m-search {
  flex: 1;
  min-width: 0;
}

.m-search :deep(.el-input__wrapper) {
  min-height: var(--touch-target);
}

.m-filter-btn {
  position: relative;
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  gap: 5px;
  height: var(--touch-target);
  padding: 0 var(--space-5);
  color: var(--text-2);
  font-size: 12.5px;
  font-weight: 500;
  white-space: nowrap;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.m-filter-btn:hover {
  color: var(--primary-deep);
  border-color: var(--primary);
}

.m-filter-badge {
  position: absolute;
  top: -5px;
  right: -5px;
  display: grid;
  place-items: center;
  min-width: 17px;
  height: 17px;
  padding: 0 4px;
  color: var(--on-primary);
  font-size: 10px;
  font-style: normal;
  font-weight: 600;
  background: var(--primary);
  border: 2px solid var(--bg);
  border-radius: var(--radius-pill);
}

.m-cards {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  min-height: 120px;
  padding: var(--space-5);
}

.mcard {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
  padding: var(--space-5);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  box-shadow: 0 1px 2px color-mix(in srgb, var(--scrim) 3%, transparent);
}

.mcard-top {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
}

.mcard-title {
  display: -webkit-box;
  flex: 1;
  margin: 0;
  overflow: hidden;
  color: var(--text);
  font-size: 13px;
  font-weight: var(--font-weight-strong);
  line-height: 1.45;
  letter-spacing: 0.1px;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.mcard-kv {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 6px var(--space-4);
  padding: var(--space-3) 0 2px;
  border-top: 1px dashed var(--line-2);
}

.mcard-kv div {
  display: flex;
  align-items: baseline;
  gap: 6px;
  min-width: 0;
}

.mcard-kv span {
  flex: 0 0 auto;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.mcard-kv b {
  overflow: hidden;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: 500;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.mcard-kv b.ok {
  color: var(--green-deep);
  font-weight: 600;
}

.mcard-kv b.warn {
  color: var(--amber-deep);
  font-weight: 600;
}

.mcard-actions {
  display: flex;
  align-items: center;
  gap: var(--space-1);
  margin: 0 -4px -4px;
  padding-top: 4px;
  border-top: 1px solid var(--line-2);
}

.m-act {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 3px;
  height: var(--touch-target);
  padding: 0 var(--space-4);
  color: var(--primary-deep);
  font-size: 12.5px;
  font-weight: 500;
  background: transparent;
  border: 0;
  border-radius: var(--radius-md);
  cursor: pointer;
}

.m-act:active {
  background: var(--primary-soft);
}

.m-act-more {
  color: var(--text-2);
}

/* 更多下拉整体靠右（el-dropdown 是 mcard-actions 的直接子项） */
.mcard-actions .m-more {
  margin-left: auto;
}

.m-load-state {
  padding: var(--space-5) 0 6px;
  color: var(--muted);
  font-size: var(--font-size-xs);
  letter-spacing: 0.2px;
  text-align: center;
}

.m-sheet-mask {
  position: fixed;
  inset: 0;
  z-index: 44;
  background: color-mix(in srgb, var(--scrim) 44%, transparent);
  opacity: 0;
  pointer-events: none;
  transition: opacity 0.2s ease;
}

.m-sheet-mask.show {
  opacity: 1;
  pointer-events: auto;
}

.m-sheet {
  position: fixed;
  right: 0;
  bottom: 0;
  left: 0;
  z-index: 45;
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
  max-height: 84vh;
  padding: 10px 16px 16px;
  pointer-events: none;
  visibility: hidden;
  background: var(--panel);
  border-radius: 18px 18px 0 0;
  box-shadow: 0 -24px 60px -30px color-mix(in srgb, var(--scrim) 45%, transparent);
  transform: translateY(108%);
  transition: transform 0.26s cubic-bezier(0.22, 0.8, 0.3, 1), visibility 0.26s;
}

.m-sheet.show {
  pointer-events: auto;
  visibility: visible;
  transform: translateY(0);
}

.m-sheet-head {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.m-sheet-head b {
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-strong);
}

.m-sheet-close {
  display: grid;
  place-items: center;
  width: 40px;
  height: 40px;
  margin-left: auto;
  color: var(--text-2);
  background: transparent;
  border: 0;
  border-radius: var(--radius-md);
  cursor: pointer;
}

.m-sheet-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px var(--space-5);
  overflow-y: auto;
  padding: 2px;
}

.m-field {
  display: flex;
  flex-direction: column;
  gap: 5px;
  min-width: 0;
}

.m-field > span {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.m-field :deep(.el-select) {
  width: 100%;
}

.m-field :deep(.el-select__wrapper) {
  min-height: var(--touch-target);
}

.m-sheet-foot {
  display: flex;
  gap: var(--space-4);
  padding-top: var(--space-4);
  border-top: 1px solid var(--line-2);
}

.m-sheet-foot :deep(.el-button) {
  height: var(--touch-target);
  margin: 0;
}

.m-sheet-reset {
  flex: 0 0 108px;
}

.m-sheet-submit {
  flex: 1;
}
</style>
