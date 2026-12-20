<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Plus, Refresh } from '@element-plus/icons-vue'
import {
  createCategory,
  deleteCategory,
  listAllCategories,
  updateCategory,
} from '@/api/categories'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type { AccountStatus, Category, CategoryCreateRequest, CategoryUpdateRequest } from '@/types'
import {
  ACCOUNT_STATUS_OPTIONS,
  MP_VISIBLE_FILTER_OPTIONS,
  type MpVisibleFilter,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

interface CategoryNode extends Category {
  children: CategoryNode[]
}

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const {
  loading,
  error,
  list: categories,
  loaded,
  load: loadCategories,
  retry: retryList,
} = useListState(
  async () => {
    const data = await listAllCategories()
    return { list: data, total: data.length }
  },
  { errorFallback: '加载分类列表失败' },
)
const canEdit = computed(() => userStore.hasPermission('resource.edit'))
const mpVisibleFilter = ref<MpVisibleFilter>('')

function mpEffective(item: Category): boolean {
  if (typeof item.mp_visible_effective === 'boolean') return item.mp_visible_effective
  return item.mp_visible !== false
}

function sortNodes(nodes: CategoryNode[]): CategoryNode[] {
  nodes.sort((a, b) => (a.sort ?? 0) - (b.sort ?? 0) || a.category_id - b.category_id)
  nodes.forEach((node) => sortNodes(node.children))
  return nodes
}

const treeData = computed<CategoryNode[]>(() => {
  const map = new Map<number, CategoryNode>()
  categories.value.forEach((item) => {
    map.set(item.category_id, { ...item, children: [] })
  })
  const roots: CategoryNode[] = []
  map.forEach((node) => {
    const parentId = node.parent_id ?? 0
    const parent = parentId ? map.get(parentId) : undefined
    if (parent) {
      parent.children.push(node)
    } else {
      roots.push(node)
    }
  })
  const sorted = sortNodes(roots)
  if (!mpVisibleFilter.value) return sorted
  const want = mpVisibleFilter.value === 'true'
  const filterNodes = (nodes: CategoryNode[]): CategoryNode[] => {
    const result: CategoryNode[] = []
    for (const node of nodes) {
      const children = filterNodes(node.children)
      if (mpEffective(node) === want || children.length > 0) {
        result.push({ ...node, children })
      }
    }
    return result
  }
  return filterNodes(sorted)
})

const tableEmptyText = computed(() => {
  if (loading.value) return ''
  if (error.value) return categories.value.length === 0 ? '加载失败，请点击重试' : ''
  if (!loaded.value) return ''
  if (categories.value.length === 0) return '暂无分类'
  if (treeData.value.length === 0) return '暂无匹配分类'
  return ''
})

const parentNameMap = computed(() => new Map(categories.value.map((item) => [item.category_id, item.name])))

function parentName(row: Category): string {
  if (!row.parent_id) return '—'
  return parentNameMap.value.get(row.parent_id) ?? `#${row.parent_id}`
}

function fetchAll(): Promise<void> {
  return loadCategories()
}

function goPath(path: string): void {
  if (route.path !== path) void router.push(path)
}

// 新建 / 编辑弹窗
const dialogVisible = ref(false)
const editingId = ref<number | null>(null)
const submitting = ref(false)
const form = reactive({
  parent_id: 0,
  name: '',
  slug: '',
  sort: 0,
  status: 'active' as AccountStatus,
  mp_visible: true,
})

/** 编辑时禁止选择自身及其后代作为父分类（避免成环） */
const parentOptions = computed(() => {
  if (editingId.value === null) return categories.value
  const descendants = new Set<number>()
  let changed = true
  while (changed) {
    changed = false
    for (const item of categories.value) {
      const pid = item.parent_id ?? 0
      if (pid === editingId.value || descendants.has(pid)) {
        if (!descendants.has(item.category_id) && item.category_id !== editingId.value) {
          descendants.add(item.category_id)
          changed = true
        }
      }
    }
  }
  descendants.add(editingId.value)
  return categories.value.filter((item) => !descendants.has(item.category_id))
})

function openCreate(): void {
  editingId.value = null
  form.parent_id = 0
  form.name = ''
  form.slug = ''
  form.sort = 0
  form.status = 'active'
  form.mp_visible = true
  dialogVisible.value = true
}

function openEdit(row: Category): void {
  editingId.value = row.category_id
  form.parent_id = row.parent_id ?? 0
  form.name = row.name
  form.slug = row.slug ?? ''
  form.sort = row.sort ?? 0
  form.status = row.status ?? 'active'
  form.mp_visible = row.mp_visible !== false
  dialogVisible.value = true
}

async function handleSubmit(): Promise<void> {
  if (submitting.value) return
  if (!form.name.trim()) {
    ElMessage.warning('请输入分类名称')
    return
  }
  submitting.value = true
  try {
    if (editingId.value === null) {
      const payload: CategoryCreateRequest = {
        parent_id: form.parent_id,
        name: form.name.trim(),
        sort: form.sort,
        status: form.status,
        mp_visible: form.mp_visible,
      }
      if (form.slug.trim()) payload.slug = form.slug.trim()
      await createCategory(payload)
      ElMessage.success('分类已创建')
    } else {
      const payload: CategoryUpdateRequest = {
        parent_id: form.parent_id,
        name: form.name.trim(),
        sort: form.sort,
        status: form.status,
        mp_visible: form.mp_visible,
      }
      if (form.slug.trim()) payload.slug = form.slug.trim()
      await updateCategory(editingId.value, payload)
      ElMessage.success('分类已更新')
    }
    dialogVisible.value = false
    await fetchAll()
  } catch {
    // 错误提示由请求层统一处理
  } finally {
    submitting.value = false
  }
}

const togglingId = ref<number | null>(null)

async function handleMpVisibleChange(row: Category, value: string | number | boolean): Promise<void> {
  if (!canEdit.value || togglingId.value !== null) return
  const next = Boolean(value)
  togglingId.value = row.category_id
  try {
    await updateCategory(row.category_id, { mp_visible: next })
    ElMessage.success(next ? '已设为小程序可见' : '已设为小程序不可见（仅影响小程序）')
    await fetchAll()
  } catch {
    // 失败时重新拉取以还原开关状态
    await fetchAll()
  } finally {
    togglingId.value = null
  }
}

async function handleDelete(row: Category): Promise<void> {
  try {
    await ElMessageBox.confirm(`确认删除分类「${row.name}」？存在子分类或已关联资源时将无法删除。`, '删除分类', {
      confirmButtonText: '确认删除',
      cancelButtonText: '取消',
      type: 'warning',
    })
  } catch {
    // 用户取消确认，直接返回
    return
  }
  try {
    await deleteCategory(row.category_id)
    ElMessage.success('分类已删除')
    await fetchAll()
  } catch {
    // 错误（如 409 冲突）提示由请求层统一处理
  }
}

onMounted(() => {
  void fetchAll()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>素材分类</h1>
        <p class="sub">按 parent_id 组织为树形展示；接口契约为平铺分页（树形返回待 P0-19 拍板）</p>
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
        <el-button :icon="Refresh" @click="fetchAll">刷新</el-button>
        <el-button v-if="canEdit" type="primary" :icon="Plus" @click="openCreate">新建分类</el-button>
      </div>
    </header>

    <div class="card">
      <div class="card-head">
        <h2>分类结构</h2>
        <span class="hint">共 {{ categories.length }} 个分类；小程序可见仅影响小程序，APP/H5/WEB 不受影响</span>
      </div>
      <div class="toolbar">
        <el-select
          v-model="mpVisibleFilter"
          class="filter-select"
          placeholder="小程序可见性"
          clearable
        >
          <el-option
            v-for="item in MP_VISIBLE_FILTER_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
      </div>
      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table
        v-loading="loading"
        :data="treeData"
        row-key="category_id"
        :tree-props="{ children: 'children' }"
        default-expand-all
        :empty-text="tableEmptyText"
      >
        <el-table-column label="名称" min-width="220">
          <template #default="{ row }">
            <span class="cat-name">{{ row.name }}</span>
            <el-tag v-if="row.status === 'disabled'" size="small" type="info" effect="plain" class="status-tag">
              停用
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="父分类" min-width="140">
          <template #default="{ row }">{{ parentName(row) }}</template>
        </el-table-column>
        <el-table-column label="小程序可见" width="170">
          <template #default="{ row }">
            <div class="mp-cell">
              <el-switch
                :model-value="row.mp_visible !== false"
                :disabled="!canEdit || togglingId === row.category_id"
                inline-prompt
                active-text="可见"
                inactive-text="隐藏"
                @change="(value: string | number | boolean) => handleMpVisibleChange(row, value)"
              />
              <el-tag
                v-if="!mpEffective(row)"
                size="small"
                type="warning"
                effect="plain"
              >
                {{ row.mp_visible === false ? '自身不可见' : '继承不可见' }}
              </el-tag>
              <el-tag v-else size="small" type="success" effect="plain">有效可见</el-tag>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="Slug" min-width="120">
          <template #default="{ row }">
            <span class="mono muted">{{ row.slug || '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="排序" width="80">
          <template #default="{ row }">
            <span class="mono">{{ row.sort ?? 0 }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="90">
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
        <el-table-column v-if="canEdit" label="操作" width="130" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="openEdit(row)">编辑</el-button>
              <el-button link type="danger" size="small" @click="handleDelete(row)">删除</el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <el-dialog
      v-model="dialogVisible"
      :title="editingId === null ? '新建分类' : '编辑分类'"
      width="460px"
      destroy-on-close
    >
      <el-form label-position="top" @submit.prevent>
        <el-form-item label="父分类">
          <el-select v-model="form.parent_id" placeholder="选择父分类">
            <el-option label="无（顶层分类）" :value="0" />
            <el-option
              v-for="item in parentOptions"
              :key="item.category_id"
              :label="item.name"
              :value="item.category_id"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="名称" required>
          <el-input v-model="form.name" maxlength="64" show-word-limit placeholder="分类名称" />
        </el-form-item>
        <el-form-item label="Slug">
          <el-input v-model="form.slug" maxlength="64" placeholder="英文标识（可选）" />
        </el-form-item>
        <div class="form-grid">
          <el-form-item label="排序">
            <el-input-number v-model="form.sort" :step="1" controls-position="right" />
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
        </div>
        <el-form-item label="小程序可见（D-026）">
          <el-switch v-model="form.mp_visible" active-text="可见" inactive-text="不可见" />
          <p class="form-hint">仅影响小程序渠道；父分类不可见时后代继承不可见，APP/H5/WEB 不受影响。</p>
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
.cat-name {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}

.status-tag {
  margin-left: var(--space-2);
}

.filter-select {
  width: 180px;
}

.mp-cell {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
}
</style>
