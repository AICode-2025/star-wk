<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { Refresh } from '@element-plus/icons-vue'
import { listArticles, listWeeklies } from '@/api/articles'
import { listResources } from '@/api/resources'
import type {
  ArticleListItem,
  ArticleStatus,
  Resource,
  ResourceStatus,
} from '@/types'
import {
  ARTICLE_STATUS_OPTIONS,
  ARTICLE_STATUS_TAG,
  RESOURCE_STATUS_OPTIONS,
  RESOURCE_STATUS_TAG,
  RESOURCE_TYPE_OPTIONS,
  optionLabel,
} from '@/constants/enums'
import { apiErrorText } from '@/utils/errors'
import { formatDateTime } from '@/utils/format'

type SourceTab = 'resource' | 'article' | 'weekly'

const router = useRouter()

const tabs: { key: SourceTab; label: string }[] = [
  { key: 'resource', label: '资源' },
  { key: 'article', label: '资讯' },
  { key: 'weekly', label: '周报' },
]

const activeTab = ref<SourceTab>('resource')
const loading = ref(false)
const loadError = ref('')
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)

const resources = ref<Resource[]>([])
const articles = ref<ArticleListItem[]>([])
const weeklies = ref<ArticleListItem[]>([])

function clearList(): void {
  resources.value = []
  articles.value = []
  weeklies.value = []
}

async function fetchList(): Promise<void> {
  loading.value = true
  loadError.value = ''
  try {
    if (activeTab.value === 'resource') {
      const data = await listResources({
        page: page.value,
        page_size: pageSize.value,
        sort: 'updated_at:desc',
        mp_visible: false,
      })
      resources.value = data.list
      total.value = data.total
      page.value = data.page
      pageSize.value = data.page_size
    } else if (activeTab.value === 'article') {
      const data = await listArticles({
        page: page.value,
        page_size: pageSize.value,
        sort: 'updated_at:desc',
        type: 'article',
        mp_visible: false,
      })
      articles.value = data.list
      total.value = data.total
      page.value = data.page
      pageSize.value = data.page_size
    } else {
      const data = await listWeeklies({
        page: page.value,
        page_size: pageSize.value,
        sort: 'issue_no:desc',
        mp_visible: false,
      })
      weeklies.value = data.list
      total.value = data.total
      page.value = data.page
      pageSize.value = data.page_size
    }
  } catch (error) {
    clearList()
    total.value = 0
    loadError.value = apiErrorText(error, '加载渠道可见性列表失败')
  } finally {
    loading.value = false
  }
}

function switchTab(tab: SourceTab): void {
  if (activeTab.value === tab) return
  activeTab.value = tab
  page.value = 1
  clearList()
  total.value = 0
  void fetchList()
}

function handlePageChange(nextPage: number): void {
  page.value = nextPage
  void fetchList()
}

function handleSizeChange(nextSize: number): void {
  pageSize.value = nextSize
  page.value = 1
  void fetchList()
}

function goResourceEdit(resourceId: number): void {
  void router.push(`/resources/${resourceId}`)
}

function goArticleEdit(articleId: number): void {
  void router.push(`/articles/${articleId}`)
}

function goWeeklyEdit(articleId: number): void {
  void router.push(`/weeklies/${articleId}`)
}

function periodText(row: ArticleListItem): string {
  if (!row.period_start && !row.period_end) return '—'
  return `${row.period_start ?? '—'} ~ ${row.period_end ?? '—'}`
}

onMounted(() => {
  void fetchList()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>渠道可见性</h1>
        <p class="sub">
          只读总览：筛选小程序不可见（mp_visible=false，继承后有效值）的资源、资讯与周报，可跳转对应编辑页
        </p>
      </div>
      <div class="tab-nav">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          class="tab-link"
          :class="{ active: activeTab === tab.key }"
          type="button"
          @click="switchTab(tab.key)"
        >
          {{ tab.label }}
        </button>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="fetchList">刷新</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <span class="muted">仅展示 mp_visible=false（小程序不可见）条目，共 {{ total }} 条</span>
      </div>

      <div v-if="loadError" class="error-banner">
        <span>{{ loadError }}</span>
        <el-button size="small" @click="fetchList">重试</el-button>
      </div>

      <el-table
        v-if="activeTab === 'resource'"
        v-loading="loading"
        :data="resources"
        row-key="resource_id"
        empty-text="暂无小程序不可见的资源"
      >
        <el-table-column label="资源 ID" width="100">
          <template #default="{ row }">
            <span class="mono">#{{ row.resource_id }}</span>
          </template>
        </el-table-column>
        <el-table-column prop="title" label="标题" min-width="240">
          <template #default="{ row }">
            <span class="title-text">{{ row.title }}</span>
          </template>
        </el-table-column>
        <el-table-column label="类型" width="110">
          <template #default="{ row }">
            {{ optionLabel(RESOURCE_TYPE_OPTIONS, row.type) }}
          </template>
        </el-table-column>
        <el-table-column label="状态" width="120">
          <template #default="{ row }">
            <el-tag :type="RESOURCE_STATUS_TAG[row.status as ResourceStatus]" size="small" effect="light">
              {{ optionLabel(RESOURCE_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="小程序可见" width="120">
          <template #default="{ row }">
            <el-tag :type="row.mp_visible === false ? 'warning' : 'success'" size="small" effect="light">
              {{ row.mp_visible === false ? '继承不可见' : '可见' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="90" fixed="right" align="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="goResourceEdit(row.resource_id)">
              编辑
            </el-button>
          </template>
        </el-table-column>
      </el-table>

      <el-table
        v-else-if="activeTab === 'article'"
        v-loading="loading"
        :data="articles"
        row-key="article_id"
        empty-text="暂无小程序不可见的资讯"
      >
        <el-table-column label="资讯 ID" width="100">
          <template #default="{ row }">
            <span class="mono">#{{ row.article_id }}</span>
          </template>
        </el-table-column>
        <el-table-column prop="title" label="标题" min-width="260">
          <template #default="{ row }">
            <span class="title-text">{{ row.title }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag :type="ARTICLE_STATUS_TAG[row.status as ArticleStatus]" size="small" effect="light">
              {{ optionLabel(ARTICLE_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="小程序可见" width="120">
          <template #default="{ row }">
            <el-tag :type="row.mp_visible === false ? 'warning' : 'success'" size="small" effect="light">
              {{ row.mp_visible === false ? '继承不可见' : '可见' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="90" fixed="right" align="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="goArticleEdit(row.article_id)">
              编辑
            </el-button>
          </template>
        </el-table-column>
      </el-table>

      <el-table
        v-else
        v-loading="loading"
        :data="weeklies"
        row-key="article_id"
        empty-text="暂无小程序不可见的周报"
      >
        <el-table-column label="周报 ID" width="100">
          <template #default="{ row }">
            <span class="mono">#{{ row.article_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="期号" width="110">
          <template #default="{ row }">
            <span class="mono">{{ row.issue_no || '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column prop="title" label="标题" min-width="220">
          <template #default="{ row }">
            <span class="title-text">{{ row.title }}</span>
          </template>
        </el-table-column>
        <el-table-column label="周期" width="190">
          <template #default="{ row }">
            <span class="mono muted">{{ periodText(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag :type="ARTICLE_STATUS_TAG[row.status as ArticleStatus]" size="small" effect="light">
              {{ optionLabel(ARTICLE_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="小程序可见" width="120">
          <template #default="{ row }">
            <el-tag :type="row.mp_visible === false ? 'warning' : 'success'" size="small" effect="light">
              {{ row.mp_visible === false ? '继承不可见' : '可见' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="90" fixed="right" align="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="goWeeklyEdit(row.article_id)">
              编辑
            </el-button>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager">
        <span>共 {{ total }} 条</span>
        <el-pagination
          :current-page="page"
          :page-size="pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="total"
          layout="sizes, prev, pager, next"
          background
          @current-change="handlePageChange"
          @size-change="handleSizeChange"
        />
      </div>
    </div>
  </section>
</template>

<style scoped>
.error-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-4);
  margin: var(--space-4) var(--space-6) 0;
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-sm);
  background: var(--red-soft);
  border-radius: var(--radius-md);
}

.title-text {
  color: var(--text);
  font-size: var(--font-size-sm);
}
</style>
