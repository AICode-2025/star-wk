<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import { listTopics, offlineTopic, publishTopic } from '@/api/topics'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type { TopicKind, TopicListItem, TopicListQuery, TopicStatus } from '@/types'
import {
  MP_VISIBLE_FILTER_OPTIONS,
  TOPIC_KIND_OPTIONS,
  TOPIC_STATUS_OPTIONS,
  TOPIC_STATUS_TAG,
  mpVisibleFilterToBool,
  optionLabel,
  type MpVisibleFilter,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const router = useRouter()
const userStore = useUserStore()

const actionId = ref<number | null>(null)

const filters = reactive({
  keyword: '',
  kind: '' as TopicKind | '',
  status: '' as TopicStatus | '',
  mpVisible: '' as MpVisibleFilter,
  sort: 'sort:desc,topic_id:desc',
  page: 1,
  pageSize: 20,
})

/** 排序白名单：topic_id / sort / updated_at / published_at（contracts/admin.yaml:7690-7694） */
const sortOptions = [
  { value: 'sort:desc,topic_id:desc', label: '默认（排序值倒序）' },
  { value: 'sort:asc,topic_id:desc', label: '排序值正序' },
  { value: 'updated_at:desc', label: '最近更新' },
  { value: 'updated_at:asc', label: '最早更新' },
  { value: 'published_at:desc', label: '最新发布' },
  { value: 'published_at:asc', label: '最早发布' },
  { value: 'topic_id:desc', label: 'ID 倒序' },
  { value: 'topic_id:asc', label: 'ID 正序' },
]

const canEdit = computed(() => userStore.hasPermission('topic.edit'))
const canPublish = computed(() => userStore.hasPermission('topic.publish'))

const {
  loading,
  error,
  list: topics,
  total,
  tableEmptyText,
  load: loadTopics,
  retry: retryList,
} = useListState(
  (query: TopicListQuery) => listTopics(query),
  {
    emptyText: '暂无专题/合集',
    errorFallback: '加载专题合集失败',
    onSuccess: (data) => {
      if (typeof data.page === 'number') filters.page = data.page
      if (typeof data.page_size === 'number') filters.pageSize = data.page_size
    },
  },
)

function buildQuery(page = filters.page): TopicListQuery {
  return {
    page,
    page_size: filters.pageSize,
    sort: filters.sort,
    keyword: filters.keyword.trim() || undefined,
    kind: filters.kind || undefined,
    status: filters.status || undefined,
    mp_visible: mpVisibleFilterToBool(filters.mpVisible),
  }
}

function fetchList(): Promise<void> {
  return loadTopics(buildQuery())
}

function applyFilters(): void {
  const query = buildQuery(1)
  filters.page = 1
  void loadTopics(query)
}

function resetFilters(): void {
  filters.keyword = ''
  filters.kind = ''
  filters.status = ''
  filters.mpVisible = ''
  filters.sort = 'sort:desc,topic_id:desc'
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
  void router.push('/topics/new')
}

function goDetail(row: TopicListItem): void {
  void router.push(`/topics/${row.topic_id}`)
}

async function handlePublish(row: TopicListItem): Promise<void> {
  if (!canPublish.value || actionId.value !== null) return
  try {
    await ElMessageBox.confirm(
      `确认发布「${row.title}」？发布后直接生效、C 端立即可见（发布前需至少 1 条关联内容），并写入审计日志 topic.publish。`,
      '发布专题/合集',
      { type: 'warning', confirmButtonText: '确认发布', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  actionId.value = row.topic_id
  try {
    await publishTopic(row.topic_id)
    ElMessage.success('已发布')
    await fetchList()
  } catch {
    // 错误（如 422/40001 字段 items）提示由请求层统一处理
  } finally {
    actionId.value = null
  }
}

async function handleOffline(row: TopicListItem): Promise<void> {
  if (!canPublish.value || actionId.value !== null) return
  try {
    await ElMessageBox.confirm(
      `确认下线「${row.title}」？下线后 C 端立即不可见（保留记录不物理删除），并写入审计日志 topic.offline。`,
      '下线专题/合集',
      { type: 'warning', confirmButtonText: '确认下线', cancelButtonText: '取消' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  actionId.value = row.topic_id
  try {
    await offlineTopic(row.topic_id)
    ElMessage.success('已下线')
    await fetchList()
  } catch {
    // 错误（如 409/40902 非 published 状态）提示由请求层统一处理
  } finally {
    actionId.value = null
  }
}

onMounted(() => {
  void fetchList()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>专题合集</h1>
        <p class="sub">
          专题与合集同表（topic，kind 区分）；支持条目编排、发布/下线与小程序可见性；共 {{ total }} 条
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="fetchList">刷新</el-button>
        <el-button v-if="canEdit" type="primary" :icon="Plus" @click="goCreate">新建专题/合集</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.keyword"
          class="keyword-input"
          maxlength="50"
          placeholder="搜索标题 / 副标题 / 简介"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select v-model="filters.kind" class="filter-select" placeholder="类型" clearable @change="applyFilters">
          <el-option v-for="item in TOPIC_KIND_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <el-select v-model="filters.status" class="filter-select" placeholder="状态" clearable @change="applyFilters">
          <el-option v-for="item in TOPIC_STATUS_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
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

      <el-table v-loading="loading" :data="topics" row-key="topic_id" :empty-text="tableEmptyText">
        <el-table-column label="ID" width="76">
          <template #default="{ row }">
            <span class="mono">{{ row.topic_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="封面" width="84">
          <template #default="{ row }">
            <div v-if="row.cover_url" class="cover-thumb">
              <img :src="row.cover_url" alt="封面" />
            </div>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="标题" min-width="240">
          <template #default="{ row }">
            <div class="topic-title">{{ row.title }}</div>
            <div v-if="row.subtitle" class="topic-sub">{{ row.subtitle }}</div>
            <div v-else-if="row.summary" class="topic-sub">{{ row.summary }}</div>
          </template>
        </el-table-column>
        <el-table-column label="类型" width="90">
          <template #default="{ row }">
            <el-tag :type="row.kind === 'collection' ? 'warning' : 'info'" size="small" effect="plain">
              {{ optionLabel(TOPIC_KIND_OPTIONS, row.kind) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="TOPIC_STATUS_TAG[row.status as TopicStatus]" size="small" effect="light">
              {{ optionLabel(TOPIC_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="小程序可见" width="110">
          <template #default="{ row }">
            <el-tag :type="row.mp_visible === false ? 'warning' : 'success'" size="small" effect="plain">
              {{ row.mp_visible === false ? '不可见' : '可见' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="排序值" width="80">
          <template #default="{ row }">
            <span class="mono">{{ row.sort }}</span>
          </template>
        </el-table-column>
        <el-table-column label="条目数" width="80">
          <template #default="{ row }">
            <span class="mono">{{ row.item_count }}</span>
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
                v-if="canPublish && row.status !== 'published'"
                link
                type="success"
                size="small"
                :loading="actionId === row.topic_id"
                @click="handlePublish(row)"
              >
                发布
              </el-button>
              <el-button
                v-if="canPublish && row.status === 'published'"
                link
                type="danger"
                size="small"
                :loading="actionId === row.topic_id"
                @click="handleOffline(row)"
              >
                下线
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
  </section>
</template>

<style scoped>
.keyword-input {
  width: 220px;
}

.filter-select {
  width: 132px;
}

.sort-select {
  width: 190px;
}

.topic-title {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  line-height: 1.4;
}

.topic-sub {
  margin-top: 2px;
  overflow: hidden;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.cover-thumb {
  width: 56px;
  height: 36px;
  overflow: hidden;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.cover-thumb img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}
</style>
