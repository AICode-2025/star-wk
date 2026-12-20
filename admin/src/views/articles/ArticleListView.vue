<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import { listArticles } from '@/api/articles'
import { listAllArticleCategories } from '@/api/articleCategories'
import ListErrorBar from '@/components/ListErrorBar.vue'
import PublishJobDialog from '@/components/PublishJobDialog.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  ArticleCategory,
  ArticleListItem,
  ArticleListQuery,
  ArticleSourceType,
  ArticleStatus,
  ArticleType,
  PublishContentType,
  PublishJobTarget,
} from '@/types'
import {
  ARTICLE_SOURCE_TYPE_OPTIONS,
  ARTICLE_STATUS_OPTIONS,
  ARTICLE_STATUS_TAG,
  ARTICLE_TYPE_OPTIONS,
  MP_VISIBLE_FILTER_OPTIONS,
  mpVisibleFilterToBool,
  optionLabel,
  type MpVisibleFilter,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const categories = ref<ArticleCategory[]>([])
const tableRef = ref<{ clearSelection: () => void } | null>(null)
const selectedArticles = ref<ArticleListItem[]>([])

const filters = reactive({
  keyword: '',
  type: '' as ArticleType | '',
  status: '' as ArticleStatus | '',
  sourceType: '' as ArticleSourceType | '',
  tag: '',
  categoryId: '' as number | '',
  mpVisible: '' as MpVisibleFilter,
  sort: 'updated_at:desc',
  page: 1,
  pageSize: 20,
})

const categoryNameMap = computed(
  () => new Map(categories.value.map((item) => [item.category_id, item.name])),
)

function categoryName(row: ArticleListItem): string {
  if (!row.category_id) return '未归类'
  return categoryNameMap.value.get(row.category_id) ?? `#${row.category_id}`
}

async function loadCategories(): Promise<void> {
  try {
    categories.value = await listAllArticleCategories()
  } catch {
    // 分类加载失败提示由请求层统一处理，清空后按未归类展示
    categories.value = []
  }
}

const sortOptions = [
  { value: 'updated_at:desc', label: '最近更新' },
  { value: 'updated_at:asc', label: '最早更新' },
  { value: 'published_at:desc', label: '最新发布' },
  { value: 'published_at:asc', label: '最早发布' },
  { value: 'article_id:desc', label: 'ID 倒序' },
  { value: 'article_id:asc', label: 'ID 正序' },
]

const canEdit = computed(() => userStore.hasPermission('article.edit'))
const canPublish = computed(() => userStore.hasPermission('article.publish'))

const {
  loading,
  error,
  list: articles,
  total,
  tableEmptyText,
  load: loadArticles,
  retry: retryList,
} = useListState(
  (query: ArticleListQuery) => listArticles(query),
  {
    emptyText: '暂无资讯',
    errorFallback: '加载资讯列表失败',
    onSuccess: () => {
      tableRef.value?.clearSelection()
      selectedArticles.value = []
    },
  },
)

function buildQuery(page = filters.page): ArticleListQuery {
  return {
    page,
    page_size: filters.pageSize,
    sort: filters.sort,
    keyword: filters.keyword.trim() || undefined,
    type: filters.type || undefined,
    status: filters.status || undefined,
    source_type: filters.sourceType || undefined,
    tag: filters.tag.trim() || undefined,
    category_id: filters.categoryId === '' ? undefined : filters.categoryId,
    mp_visible: mpVisibleFilterToBool(filters.mpVisible),
  }
}

function fetchList(): Promise<void> {
  return loadArticles(buildQuery())
}

function applyFilters(): void {
  const query = buildQuery(1)
  filters.page = 1
  void loadArticles(query)
}

function resetFilters(): void {
  filters.keyword = ''
  filters.type = ''
  filters.status = ''
  filters.sourceType = ''
  filters.tag = ''
  filters.categoryId = ''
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
  void router.push('/articles/new')
}

function goDetail(row: ArticleListItem): void {
  void router.push(`/articles/${row.article_id}`)
}

function goTab(path: string): void {
  if (route.path !== path) void router.push(path)
}

// 手动发布/下线/重新发布（统一走 POST /publish-jobs）
type PublishJobMode = 'publish' | 'offline' | 'republish'

const publishJobVisible = ref(false)
const publishJobMode = ref<PublishJobMode>('publish')
const publishJobContentType = ref<PublishContentType>('article')
const publishJobTargets = ref<PublishJobTarget[]>([])

function handleSelectionChange(rows: ArticleListItem[]): void {
  selectedArticles.value = rows
}

function toPublishTarget(row: ArticleListItem): PublishJobTarget {
  return {
    id: row.article_id,
    title: row.title,
    status: row.status,
    mp_compliance: row.mp_compliance ?? null,
  }
}

function resolveContentType(rows: ArticleListItem[]): PublishContentType | null {
  const types = new Set(rows.map((row) => row.type))
  if (types.size > 1) return null
  return types.has('weekly') ? 'weekly' : 'article'
}

function openPublishJob(rows: ArticleListItem[], mode: PublishJobMode): void {
  if (!canPublish.value) {
    ElMessage.warning('需要 article.publish 权限')
    return
  }
  if (!rows.length) {
    ElMessage.warning('请先勾选至少一个资讯或周报')
    return
  }
  if (rows.length > 100) {
    ElMessage.warning(`单次最多操作 100 条，当前已选 ${rows.length} 条，请减少选择后分批提交`)
    return
  }
  const contentType = resolveContentType(rows)
  if (!contentType) {
    ElMessage.warning('所选条目同时包含资讯与周报，请按内容类型分别选择后再操作')
    return
  }
  publishJobContentType.value = contentType
  publishJobTargets.value = rows.map(toPublishTarget)
  publishJobMode.value = mode
  publishJobVisible.value = true
}

function openBatchJob(mode: PublishJobMode): void {
  openPublishJob(selectedArticles.value, mode)
}

function openSingleJob(row: ArticleListItem, mode: PublishJobMode): void {
  openPublishJob([row], mode)
}

function handlePublishJobCompleted(): void {
  void fetchList()
}

onMounted(() => {
  void loadCategories()
  void fetchList()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>资讯中心</h1>
        <p class="sub">资讯列表、Markdown 编辑、服务端预览与发布/下线；共 {{ total }} 条</p>
      </div>
      <div class="tab-nav">
        <button
          class="tab-link"
          :class="{ active: route.path === '/articles' }"
          type="button"
          @click="goTab('/articles')"
        >
          资讯列表
        </button>
        <button
          class="tab-link"
          :class="{ active: route.path === '/weeklies' }"
          type="button"
          @click="goTab('/weeklies')"
        >
          周报管理
        </button>
        <button
          class="tab-link"
          :class="{ active: route.path === '/article-categories' }"
          type="button"
          @click="goTab('/article-categories')"
        >
          资讯分类
        </button>
        <button
          class="tab-link"
          :class="{ active: route.path === '/article-tags' }"
          type="button"
          @click="goTab('/article-tags')"
        >
          资讯标签
        </button>
      </div>
      <div class="page-actions">
        <template v-if="canPublish">
          <el-button type="primary" @click="openBatchJob('publish')">发布（{{ selectedArticles.length }}）</el-button>
          <el-button type="danger" plain @click="openBatchJob('offline')">下线（{{ selectedArticles.length }}）</el-button>
          <el-button @click="openBatchJob('republish')">重新发布（{{ selectedArticles.length }}）</el-button>
        </template>
        <el-button :icon="Refresh" :loading="loading" @click="fetchList">刷新</el-button>
        <el-button v-if="canEdit" type="primary" :icon="Plus" @click="goCreate">新建资讯</el-button>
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
        <el-select v-model="filters.type" class="filter-select" placeholder="类型" clearable @change="applyFilters">
          <el-option v-for="item in ARTICLE_TYPE_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <el-select v-model="filters.status" class="filter-select" placeholder="状态" clearable @change="applyFilters">
          <el-option v-for="item in ARTICLE_STATUS_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <el-select
          v-model="filters.sourceType"
          class="filter-select"
          placeholder="来源"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in ARTICLE_SOURCE_TYPE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-input
          v-model="filters.tag"
          class="tag-input"
          placeholder="标签精确匹配"
          maxlength="32"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select
          v-model="filters.categoryId"
          class="filter-select"
          placeholder="资讯分类"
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
        ref="tableRef"
        v-loading="loading"
        :data="articles"
        row-key="article_id"
        :empty-text="tableEmptyText"
        @selection-change="handleSelectionChange"
      >
        <el-table-column v-if="canPublish" type="selection" width="44" fixed="left" />
        <el-table-column label="ID" width="76">
          <template #default="{ row }">
            <span class="mono">{{ row.article_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="标题" min-width="240">
          <template #default="{ row }">
            <div class="article-title">{{ row.title }}</div>
            <div v-if="row.summary" class="article-sub">{{ row.summary }}</div>
          </template>
        </el-table-column>
        <el-table-column label="类型" width="100">
          <template #default="{ row }">
            <el-tag :type="row.type === 'weekly' ? 'warning' : 'info'" size="small" effect="plain">
              {{ optionLabel(ARTICLE_TYPE_OPTIONS, row.type) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="资讯分类" min-width="120">
          <template #default="{ row }">
            <span class="muted">{{ categoryName(row) }}</span>
          </template>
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
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="ARTICLE_STATUS_TAG[row.status as ArticleStatus]" size="small" effect="light">
              {{ optionLabel(ARTICLE_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="来源" width="130">
          <template #default="{ row }">
            <span>{{ optionLabel(ARTICLE_SOURCE_TYPE_OPTIONS, row.source_type) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="标签" min-width="150">
          <template #default="{ row }">
            <div v-if="row.tags.length" class="tag-list">
              <el-tag v-for="tag in row.tags.slice(0, 2)" :key="tag" size="small" type="info" effect="plain">
                {{ tag }}
              </el-tag>
              <span v-if="row.tags.length > 2" class="muted">+{{ row.tags.length - 2 }}</span>
            </div>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="发布时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.published_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="goDetail(row)">
                {{ canEdit ? '编辑' : '查看' }}
              </el-button>
              <el-button
                v-if="canPublish && row.status === 'draft'"
                link
                type="success"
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
      :content-type="publishJobContentType"
      :mode="publishJobMode"
      :targets="publishJobTargets"
      @completed="handlePublishJobCompleted"
    />
  </section>
</template>

<style scoped>
.keyword-input {
  width: 200px;
}

.filter-select {
  width: 122px;
}

.tag-input {
  width: 148px;
}

.sort-select {
  width: 150px;
}

.article-title {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  line-height: 1.4;
}

.article-sub {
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
</style>
