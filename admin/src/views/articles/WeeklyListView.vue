<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import { listWeeklies } from '@/api/articles'
import ListErrorBar from '@/components/ListErrorBar.vue'
import PublishJobDialog from '@/components/PublishJobDialog.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type { ArticleListItem, ArticleStatus, PublishJobTarget, WeeklyListQuery } from '@/types'
import {
  ARTICLE_SOURCE_TYPE_OPTIONS,
  ARTICLE_STATUS_OPTIONS,
  ARTICLE_STATUS_TAG,
  MP_VISIBLE_FILTER_OPTIONS,
  mpVisibleFilterToBool,
  optionLabel,
  type MpVisibleFilter,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const tableRef = ref<{ clearSelection: () => void } | null>(null)
const selectedWeeklies = ref<ArticleListItem[]>([])

const filters = reactive({
  keyword: '',
  status: '' as ArticleStatus | '',
  periodFrom: '',
  periodTo: '',
  mpVisible: '' as MpVisibleFilter,
  sort: 'issue_no:desc',
  page: 1,
  pageSize: 20,
})

const sortOptions = [
  { value: 'issue_no:desc', label: '期号倒序' },
  { value: 'issue_no:asc', label: '期号正序' },
  { value: 'period_start:desc', label: '周期最新' },
  { value: 'period_start:asc', label: '周期最早' },
  { value: 'published_at:desc', label: '最新发布' },
  { value: 'article_id:desc', label: 'ID 倒序' },
]

const canEdit = computed(() => userStore.hasPermission('article.edit'))
const canPublish = computed(() => userStore.hasPermission('article.publish'))

const {
  loading,
  error,
  list: weeklies,
  total,
  tableEmptyText,
  load: loadWeeklies,
  retry: retryList,
} = useListState(
  (query: WeeklyListQuery) => listWeeklies(query),
  {
    emptyText: '暂无周报',
    errorFallback: '加载周报列表失败',
    onSuccess: () => {
      tableRef.value?.clearSelection()
      selectedWeeklies.value = []
    },
  },
)

function buildQuery(page = filters.page): WeeklyListQuery | null {
  if (filters.periodFrom && filters.periodTo && filters.periodFrom > filters.periodTo) {
    ElMessage.warning('周期起始日期不能晚于结束日期')
    return null
  }
  return {
    page,
    page_size: filters.pageSize,
    sort: filters.sort,
    keyword: filters.keyword.trim() || undefined,
    status: filters.status || undefined,
    period_from: filters.periodFrom || undefined,
    period_to: filters.periodTo || undefined,
    mp_visible: mpVisibleFilterToBool(filters.mpVisible),
  }
}

function fetchList(): Promise<void> {
  const query = buildQuery()
  if (!query) return Promise.resolve()
  return loadWeeklies(query)
}

function applyFilters(): void {
  const query = buildQuery(1)
  if (!query) return
  filters.page = 1
  void loadWeeklies(query)
}

function resetFilters(): void {
  filters.keyword = ''
  filters.status = ''
  filters.periodFrom = ''
  filters.periodTo = ''
  filters.mpVisible = ''
  filters.sort = 'issue_no:desc'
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
  void router.push('/weeklies/new')
}

function goDetail(row: ArticleListItem): void {
  void router.push(`/weeklies/${row.article_id}`)
}

function goTab(path: string): void {
  if (route.path !== path) void router.push(path)
}

function periodText(row: ArticleListItem): string {
  if (!row.period_start && !row.period_end) return '—'
  return `${row.period_start ?? '—'} ~ ${row.period_end ?? '—'}`
}

// 手动发布/下线/重新发布（统一走 POST /publish-jobs）
type PublishJobMode = 'publish' | 'offline' | 'republish'

const publishJobVisible = ref(false)
const publishJobMode = ref<PublishJobMode>('publish')
const publishJobTargets = ref<PublishJobTarget[]>([])

function handleSelectionChange(rows: ArticleListItem[]): void {
  selectedWeeklies.value = rows
}

function toPublishTarget(row: ArticleListItem): PublishJobTarget {
  return {
    id: row.article_id,
    title: row.title,
    status: row.status,
    mp_compliance: row.mp_compliance ?? null,
  }
}

function openPublishJob(rows: ArticleListItem[], mode: PublishJobMode): void {
  if (!canPublish.value) {
    ElMessage.warning('需要 article.publish 权限')
    return
  }
  if (!rows.length) {
    ElMessage.warning('请先勾选至少一期周报')
    return
  }
  if (rows.length > 100) {
    ElMessage.warning(`单次最多操作 100 条，当前已选 ${rows.length} 条，请减少选择后分批提交`)
    return
  }
  publishJobTargets.value = rows.map(toPublishTarget)
  publishJobMode.value = mode
  publishJobVisible.value = true
}

function openBatchJob(mode: PublishJobMode): void {
  openPublishJob(selectedWeeklies.value, mode)
}

function openSingleJob(row: ArticleListItem, mode: PublishJobMode): void {
  openPublishJob([row], mode)
}

function handlePublishJobCompleted(): void {
  void fetchList()
}

onMounted(() => {
  void fetchList()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>周报管理</h1>
        <p class="sub">type=weekly 周报按期刊号管理，运营轻编辑 Markdown 正文并发布；共 {{ total }} 期</p>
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
          <el-button type="primary" @click="openBatchJob('publish')">发布（{{ selectedWeeklies.length }}）</el-button>
          <el-button type="danger" plain @click="openBatchJob('offline')">下线（{{ selectedWeeklies.length }}）</el-button>
          <el-button @click="openBatchJob('republish')">重新发布（{{ selectedWeeklies.length }}）</el-button>
        </template>
        <el-button :icon="Refresh" :loading="loading" @click="fetchList">刷新</el-button>
        <el-button v-if="canEdit" type="primary" :icon="Plus" @click="goCreate">新建周报</el-button>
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
        <el-select v-model="filters.status" class="filter-select" placeholder="状态" clearable @change="applyFilters">
          <el-option v-for="item in ARTICLE_STATUS_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <el-date-picker
          v-model="filters.periodFrom"
          class="date-filter"
          type="date"
          value-format="YYYY-MM-DD"
          placeholder="周期起"
          clearable
          @change="applyFilters"
        />
        <span class="range-sep muted">~</span>
        <el-date-picker
          v-model="filters.periodTo"
          class="date-filter"
          type="date"
          value-format="YYYY-MM-DD"
          placeholder="周期止"
          clearable
          @change="applyFilters"
        />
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
        :data="weeklies"
        row-key="article_id"
        :empty-text="tableEmptyText"
        @selection-change="handleSelectionChange"
      >
        <el-table-column v-if="canPublish" type="selection" width="44" fixed="left" />
        <el-table-column label="期号" width="120">
          <template #default="{ row }">
            <span v-if="row.issue_no" class="mono issue-no">{{ row.issue_no }}</span>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="标题" min-width="240">
          <template #default="{ row }">
            <div class="article-title">{{ row.title }}</div>
            <div v-if="row.summary" class="article-sub">{{ row.summary }}</div>
          </template>
        </el-table-column>
        <el-table-column label="覆盖周期" width="190">
          <template #default="{ row }">
            <span class="mono muted">{{ periodText(row) }}</span>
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
        <span>共 {{ total }} 期</span>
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
      content-type="weekly"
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

.sort-select {
  width: 140px;
}

.date-filter {
  width: 142px;
}

.range-sep {
  font-size: var(--font-size-sm);
}

.issue-no {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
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
</style>
