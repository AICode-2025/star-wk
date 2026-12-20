<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import {
  createArticleTag,
  listArticleTags,
  updateArticleTag,
} from '@/api/articleTags'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  AccountStatus,
  ArticleTag,
  ArticleTagCreateRequest,
  ArticleTagListQuery,
  ArticleTagUpdateRequest,
} from '@/types'
import {
  ACCOUNT_STATUS_OPTIONS,
  MP_VISIBLE_FILTER_OPTIONS,
  type MpVisibleFilter,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const query = reactive({
  keyword: '',
  status: '' as AccountStatus | '',
  mpVisible: '' as MpVisibleFilter,
  page: 1,
  pageSize: 20,
})

interface ArticleTagQuery {
  keyword?: string
  status?: AccountStatus | ''
  mpVisible: MpVisibleFilter
  page: number
  pageSize: number
}

const canEdit = computed(() => userStore.hasPermission('article.edit'))
const togglingId = ref<number | null>(null)

async function fetchAllMatching(keyword?: string, status?: AccountStatus | ''): Promise<ArticleTag[]> {
  const result: ArticleTag[] = []
  const pageSize = 100
  for (let page = 1; page <= 20; page += 1) {
    const data = await listArticleTags({
      page,
      page_size: pageSize,
      keyword,
      status,
    })
    result.push(...data.list)
    if (result.length >= data.total || data.list.length < pageSize) break
  }
  return result
}

const {
  loading,
  error,
  list: tags,
  total,
  tableEmptyText,
  load: loadTags,
  retry: retryList,
} = useListState(
  async (args: ArticleTagQuery) => {
    const params: ArticleTagListQuery = {
      keyword: args.keyword,
      status: args.status,
    }
    if (args.mpVisible) {
      // 契约 GET /article-tags 未定义 mp_visible 查询参数：筛选时拉取全部后本地过滤分页
      const all = await fetchAllMatching(params.keyword, params.status)
      const want = args.mpVisible === 'true'
      const filtered = all.filter((item) => (item.mp_visible !== false) === want)
      const start = (args.page - 1) * args.pageSize
      return { list: filtered.slice(start, start + args.pageSize), total: filtered.length }
    }
    return listArticleTags({
      ...params,
      page: args.page,
      page_size: args.pageSize,
    })
  },
  { emptyText: '暂无资讯标签', errorFallback: '加载资讯标签失败' },
)

function buildQuery(page = query.page): ArticleTagQuery {
  return {
    keyword: query.keyword.trim() || undefined,
    status: query.status || undefined,
    mpVisible: query.mpVisible,
    page,
    pageSize: query.pageSize,
  }
}

function fetchList(): Promise<void> {
  return loadTags(buildQuery())
}

function applySearch(): void {
  const args = buildQuery(1)
  query.page = 1
  void loadTags(args)
}

function resetFilters(): void {
  query.keyword = ''
  query.status = ''
  query.mpVisible = ''
  query.page = 1
  void fetchList()
}

function handlePageChange(page: number): void {
  query.page = page
  void fetchList()
}

function handleSizeChange(size: number): void {
  query.pageSize = size
  query.page = 1
  void fetchList()
}

function goPath(path: string): void {
  if (route.path !== path) void router.push(path)
}

async function handleMpVisibleChange(row: ArticleTag, value: string | number | boolean): Promise<void> {
  if (!canEdit.value || togglingId.value !== null) return
  const next = Boolean(value)
  togglingId.value = row.tag_id
  try {
    await updateArticleTag(row.tag_id, { mp_visible: next })
    ElMessage.success(next ? '已设为小程序可见' : '已设为小程序不可见（仅影响小程序）')
    await fetchList()
  } catch {
    // 更新失败提示由请求层统一处理，重新拉取以还原开关状态
    await fetchList()
  } finally {
    togglingId.value = null
  }
}

const dialogVisible = ref(false)
const editingId = ref<number | null>(null)
const submitting = ref(false)
const form = reactive({
  name: '',
  slug: '',
  status: 'active' as AccountStatus,
  mp_visible: true,
})

function openCreate(): void {
  editingId.value = null
  form.name = ''
  form.slug = ''
  form.status = 'active'
  form.mp_visible = true
  dialogVisible.value = true
}

function openEdit(row: ArticleTag): void {
  editingId.value = row.tag_id
  form.name = row.name
  form.slug = row.slug ?? ''
  form.status = row.status ?? 'active'
  form.mp_visible = row.mp_visible !== false
  dialogVisible.value = true
}

async function handleSubmit(): Promise<void> {
  if (submitting.value) return
  if (!form.name.trim()) {
    ElMessage.warning('请输入资讯标签名称')
    return
  }
  if (form.name.trim().length > 32) {
    ElMessage.warning('资讯标签名称不能超过 32 字符')
    return
  }
  submitting.value = true
  try {
    if (editingId.value === null) {
      const payload: ArticleTagCreateRequest = {
        name: form.name.trim(),
        status: form.status,
        mp_visible: form.mp_visible,
      }
      if (form.slug.trim()) payload.slug = form.slug.trim()
      await createArticleTag(payload)
      ElMessage.success('资讯标签已创建')
    } else {
      const payload: ArticleTagUpdateRequest = {
        name: form.name.trim(),
        status: form.status,
        mp_visible: form.mp_visible,
      }
      if (form.slug.trim()) payload.slug = form.slug.trim()
      await updateArticleTag(editingId.value, payload)
      ElMessage.success('资讯标签已更新')
    }
    dialogVisible.value = false
    await fetchList()
  } catch {
    // 错误提示由请求层统一处理
  } finally {
    submitting.value = false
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
        <h1>资讯标签管理</h1>
        <p class="sub">
          资讯标签词典（article_tag），按名称与文章 tags 精确匹配；重命名不回写既有文章标签；共 {{ total }} 个
        </p>
      </div>
      <div class="tab-nav">
        <button
          class="tab-link"
          :class="{ active: route.path === '/articles' }"
          type="button"
          @click="goPath('/articles')"
        >
          资讯列表
        </button>
        <button
          class="tab-link"
          :class="{ active: route.path === '/weeklies' }"
          type="button"
          @click="goPath('/weeklies')"
        >
          周报管理
        </button>
        <button
          class="tab-link"
          :class="{ active: route.path === '/article-categories' }"
          type="button"
          @click="goPath('/article-categories')"
        >
          资讯分类
        </button>
        <button
          class="tab-link"
          :class="{ active: route.path === '/article-tags' }"
          type="button"
          @click="goPath('/article-tags')"
        >
          资讯标签
        </button>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="fetchList">刷新</el-button>
        <el-button v-if="canEdit" type="primary" :icon="Plus" @click="openCreate">新建资讯标签</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="query.keyword"
          class="keyword-input"
          placeholder="搜索标签名"
          maxlength="32"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applySearch"
          @clear="applySearch"
        />
        <el-select v-model="query.status" class="filter-select" placeholder="状态" clearable @change="applySearch">
          <el-option
            v-for="item in ACCOUNT_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="query.mpVisible"
          class="filter-select"
          placeholder="小程序可见性"
          clearable
          @change="applySearch"
        >
          <el-option
            v-for="item in MP_VISIBLE_FILTER_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link @click="applySearch">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table v-loading="loading" :data="tags" row-key="tag_id" :empty-text="tableEmptyText">
        <el-table-column label="ID" width="80">
          <template #default="{ row }">
            <span class="mono">{{ row.tag_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="名称" min-width="180">
          <template #default="{ row }">
            <span class="tag-name">{{ row.name }}</span>
          </template>
        </el-table-column>
        <el-table-column label="Slug" min-width="140">
          <template #default="{ row }">
            <span class="mono muted">{{ row.slug || '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="小程序可见" width="160">
          <template #default="{ row }">
            <el-switch
              :model-value="row.mp_visible !== false"
              :disabled="!canEdit || togglingId === row.tag_id"
              inline-prompt
              active-text="可见"
              inactive-text="隐藏"
              @change="(value: string | number | boolean) => handleMpVisibleChange(row, value)"
            />
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="row.status === 'disabled' ? 'info' : 'success'" size="small" effect="light">
              {{ row.status === 'disabled' ? '停用' : '启用' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column v-if="canEdit" label="操作" width="100" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="openEdit(row)">编辑</el-button>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager">
        <span>共 {{ total }} 条</span>
        <el-pagination
          :current-page="query.page"
          :page-size="query.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="total"
          layout="sizes, prev, pager, next"
          background
          @current-change="handlePageChange"
          @size-change="handleSizeChange"
        />
      </div>
    </div>

    <el-dialog
      v-model="dialogVisible"
      :title="editingId === null ? '新建资讯标签' : '编辑资讯标签'"
      width="440px"
      destroy-on-close
    >
      <el-form label-position="top" @submit.prevent>
        <el-form-item label="名称" required>
          <el-input v-model="form.name" maxlength="32" show-word-limit placeholder="标签名称（≤32 字符）" />
        </el-form-item>
        <el-form-item label="Slug">
          <el-input v-model="form.slug" maxlength="64" placeholder="英文标识（可选）" />
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="form.status">
            <el-option
              v-for="item in ACCOUNT_STATUS_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="小程序可见（D-026）">
          <el-switch v-model="form.mp_visible" active-text="可见" inactive-text="不可见" />
          <p class="form-hint">仅影响小程序渠道；重命名不回写既有 article.tags（按名称匹配）。</p>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="handleSubmit">保存</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.keyword-input {
  width: 220px;
}

.filter-select {
  width: 160px;
}

.tag-name {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}
</style>
