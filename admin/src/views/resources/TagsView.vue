<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import { createTag, deleteTag, listAllTags, listTags, updateTag } from '@/api/tags'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type { AccountStatus, Tag, TagCreateRequest, TagUpdateRequest } from '@/types'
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
  mpVisible: '' as MpVisibleFilter,
  page: 1,
  pageSize: 20,
})

interface TagQuery {
  keyword?: string
  mpVisible: MpVisibleFilter
  page: number
  pageSize: number
}

const canEdit = computed(() => userStore.hasPermission('resource.edit'))
const togglingId = ref<number | null>(null)

const {
  loading,
  error,
  list: tags,
  total,
  tableEmptyText,
  load: loadTags,
  retry: retryList,
} = useListState(
  async (args: TagQuery) => {
    if (args.mpVisible) {
      // 契约 GET /tags 未定义 mp_visible 查询参数：筛选时拉取全部后本地过滤分页
      const all = await listAllTags(args.keyword)
      const want = args.mpVisible === 'true'
      const filtered = all.filter((item) => (item.mp_visible !== false) === want)
      const start = (args.page - 1) * args.pageSize
      return { list: filtered.slice(start, start + args.pageSize), total: filtered.length }
    }
    return listTags({
      page: args.page,
      page_size: args.pageSize,
      keyword: args.keyword,
    })
  },
  { emptyText: '暂无标签', errorFallback: '加载标签列表失败' },
)

function buildQuery(page = query.page): TagQuery {
  return {
    keyword: query.keyword.trim() || undefined,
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

async function handleMpVisibleChange(row: Tag, value: string | number | boolean): Promise<void> {
  if (!canEdit.value || togglingId.value !== null) return
  const next = Boolean(value)
  togglingId.value = row.tag_id
  try {
    await updateTag(row.tag_id, { mp_visible: next })
    ElMessage.success(next ? '已设为小程序可见' : '已设为小程序不可见（仅影响小程序）')
    await fetchList()
  } catch {
    // 更新失败提示由请求层统一处理，重新拉取以还原开关状态
    await fetchList()
  } finally {
    togglingId.value = null
  }
}

// 新建 / 编辑弹窗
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

function openEdit(row: Tag): void {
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
    ElMessage.warning('请输入标签名称')
    return
  }
  submitting.value = true
  try {
    if (editingId.value === null) {
      const payload: TagCreateRequest = {
        name: form.name.trim(),
        status: form.status,
        mp_visible: form.mp_visible,
      }
      if (form.slug.trim()) payload.slug = form.slug.trim()
      await createTag(payload)
      ElMessage.success('标签已创建')
    } else {
      const payload: TagUpdateRequest = {
        name: form.name.trim(),
        status: form.status,
        mp_visible: form.mp_visible,
      }
      if (form.slug.trim()) payload.slug = form.slug.trim()
      await updateTag(editingId.value, payload)
      ElMessage.success('标签已更新')
    }
    dialogVisible.value = false
    await fetchList()
  } catch {
    // 错误提示由请求层统一处理
  } finally {
    submitting.value = false
  }
}

async function handleDelete(row: Tag): Promise<void> {
  try {
    await ElMessageBox.confirm(`确认删除标签「${row.name}」？被资源引用时将无法删除。`, '删除标签', {
      confirmButtonText: '确认删除',
      cancelButtonText: '取消',
      type: 'warning',
    })
  } catch {
    // 用户取消确认，直接返回
    return
  }
  try {
    await deleteTag(row.tag_id)
    ElMessage.success('标签已删除')
    await fetchList()
  } catch {
    // 错误（如 409 冲突）提示由请求层统一处理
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
        <h1>素材标签</h1>
        <p class="sub">资源标签列表、新建、编辑与删除；小程序可见仅影响小程序；共 {{ total }} 个</p>
      </div>
      <div class="tab-nav">
        <button
          class="tab-link"
          :class="{ active: route.path === '/resources' }"
          type="button"
          @click="goPath('/resources')"
        >
          资源列表
        </button>
        <button
          class="tab-link"
          :class="{ active: route.path === '/categories' }"
          type="button"
          @click="goPath('/categories')"
        >
          素材分类
        </button>
        <button
          class="tab-link"
          :class="{ active: route.path === '/tags' }"
          type="button"
          @click="goPath('/tags')"
        >
          素材标签
        </button>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
        <el-button v-if="canEdit" type="primary" :icon="Plus" @click="openCreate">新建标签</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="query.keyword"
          class="keyword-input"
          placeholder="搜索标签名"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applySearch"
          @clear="applySearch"
        />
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
        <el-button type="primary" @click="applySearch">查询</el-button>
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
        <el-table-column label="创建时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column v-if="canEdit" label="操作" width="130" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="openEdit(row)">编辑</el-button>
              <el-button link type="danger" size="small" @click="handleDelete(row)">删除</el-button>
            </div>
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
      :title="editingId === null ? '新建标签' : '编辑标签'"
      width="420px"
      destroy-on-close
    >
      <el-form label-position="top" @submit.prevent>
        <el-form-item label="名称" required>
          <el-input v-model="form.name" maxlength="64" show-word-limit placeholder="标签名称" />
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
          <p class="form-hint">仅影响小程序渠道，APP/H5/WEB 不受影响。</p>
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
  width: 180px;
}

.tag-name {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}
</style>
