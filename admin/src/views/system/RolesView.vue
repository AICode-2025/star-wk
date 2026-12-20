<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import { createRole, listRoles, updateRole } from '@/api/roles'
import { listAllCategories } from '@/api/categories'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  AccountStatus,
  Category,
  DataScope,
  PermissionCode,
  Role,
  RoleCreateRequest,
  RoleListQuery,
  RoleUpdateRequest,
} from '@/types'
import {
  ACCOUNT_STATUS_OPTIONS,
  DATA_SCOPE_OPTIONS,
  PERMISSION_OPTIONS,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

const userStore = useUserStore()
const canManage = computed(() => userStore.hasPermission('role.manage'))

const categories = ref<Category[]>([])

const filters = reactive({
  keyword: '',
  sort: 'role_id:asc',
  page: 1,
  pageSize: 20,
})

const sortOptions = [
  { value: 'role_id:asc', label: 'ID 正序' },
  { value: 'role_id:desc', label: 'ID 倒序' },
  { value: 'name:asc', label: '名称升序' },
  { value: 'updated_at:desc', label: '最近更新' },
  { value: 'created_at:desc', label: '最新创建' },
]

const categoryNameMap = computed(() => new Map(categories.value.map((item) => [item.category_id, item.name])))
const permissionLabelMap = new Map(PERMISSION_OPTIONS.map((item) => [item.value, item.label]))

function categoryNames(row: Role): string {
  if (row.data_scope !== 'category') return '—'
  const ids = row.category_ids ?? []
  if (!ids.length) return '—'
  return ids.map((id) => categoryNameMap.value.get(id) ?? `#${id}`).join('、')
}

function permissionSummary(row: Role): string {
  if (!row.permissions.length) return '—'
  return row.permissions.map((code) => permissionLabelMap.get(code) ?? code).join('、')
}

const {
  loading,
  error,
  list: roles,
  total,
  tableEmptyText,
  load: loadRoles,
  retry: retryList,
} = useListState(
  (query: RoleListQuery) => listRoles(query),
  { emptyText: '暂无角色', errorFallback: '加载角色列表失败' },
)

function buildQuery(page = filters.page): RoleListQuery {
  return {
    page,
    page_size: filters.pageSize,
    sort: filters.sort,
    keyword: filters.keyword.trim() || undefined,
  }
}

function fetchList(): Promise<void> {
  return loadRoles(buildQuery())
}

async function fetchCategories(): Promise<void> {
  try {
    categories.value = await listAllCategories()
  } catch {
    // 分类加载失败提示由请求层统一处理，清空后不展示分类范围选项
    categories.value = []
  }
}

function applyFilters(): void {
  const query = buildQuery(1)
  filters.page = 1
  void loadRoles(query)
}

function resetFilters(): void {
  filters.keyword = ''
  filters.sort = 'role_id:asc'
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

// ===== 新建 / 编辑 =====
const dialogVisible = ref(false)
const editingRow = ref<Role | null>(null)
const submitting = ref(false)
const formError = ref('')
const fieldErrors = ref<FieldErrors>({})

const form = reactive({
  name: '',
  description: '',
  permissions: [] as PermissionCode[],
  data_scope: 'self' as DataScope,
  category_ids: [] as number[],
  status: 'active' as AccountStatus,
})

function openCreate(): void {
  editingRow.value = null
  form.name = ''
  form.description = ''
  form.permissions = []
  form.data_scope = 'self'
  form.category_ids = []
  form.status = 'active'
  formError.value = ''
  fieldErrors.value = {}
  dialogVisible.value = true
  if (!categories.value.length) void fetchCategories()
}

function openEdit(row: Role): void {
  editingRow.value = row
  form.name = row.name
  form.description = row.description ?? ''
  form.permissions = [...row.permissions]
  form.data_scope = row.data_scope
  form.category_ids = row.category_ids ? [...row.category_ids] : []
  form.status = row.status
  formError.value = ''
  fieldErrors.value = {}
  dialogVisible.value = true
  if (!categories.value.length) void fetchCategories()
}

function handleScopeChange(): void {
  if (form.data_scope !== 'category') {
    form.category_ids = []
  }
}

async function handleSubmit(): Promise<void> {
  if (submitting.value) return
  formError.value = ''
  fieldErrors.value = {}

  const localErrors: FieldErrors = {}
  if (!form.name.trim()) localErrors.name = ['请输入角色名称']
  if (editingRow.value === null && !form.permissions.length) {
    localErrors.permissions = ['至少选择 1 个权限码']
  }
  if (form.data_scope === 'category' && !form.category_ids.length) {
    localErrors.category_ids = ['数据范围为指定分类时，至少选择 1 个分类']
  }
  if (Object.keys(localErrors).length) {
    fieldErrors.value = localErrors
    return
  }

  submitting.value = true
  try {
    if (editingRow.value === null) {
      const payload: RoleCreateRequest = {
        name: form.name.trim(),
        permissions: [...form.permissions],
        data_scope: form.data_scope,
        category_ids: form.data_scope === 'category' ? [...form.category_ids] : [],
        status: form.status,
      }
      if (form.description.trim()) payload.description = form.description.trim()
      await createRole(payload)
      ElMessage.success('角色已创建')
    } else {
      const payload: RoleUpdateRequest = {
        name: form.name.trim(),
        description: form.description.trim(),
        permissions: [...form.permissions],
        data_scope: form.data_scope,
        category_ids: form.data_scope === 'category' ? [...form.category_ids] : [],
        status: form.status,
      }
      await updateRole(editingRow.value.role_id, payload)
      ElMessage.success('角色已更新')
    }
    dialogVisible.value = false
    await fetchList()
  } catch (error) {
    formError.value = apiErrorText(error, '保存失败')
    fieldErrors.value = extractFieldErrors(error)
    if (error && typeof error === 'object' && 'code' in error && (error as { code?: number }).code === 40901) {
      fieldErrors.value = { ...fieldErrors.value, name: fieldErrors.value.name ?? ['角色名称已存在'] }
    }
  } finally {
    submitting.value = false
  }
}

onMounted(() => {
  void fetchCategories()
  void fetchList()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>角色权限</h1>
        <p class="sub">角色列表、权限码配置、数据范围与指定分类（role_category）；共 {{ total }} 条</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
        <el-button v-if="canManage" type="primary" :icon="Plus" @click="openCreate">新增角色</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.keyword"
          class="keyword-input"
          placeholder="搜索角色名"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select v-model="filters.sort" class="filter-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table v-loading="loading" :data="roles" row-key="role_id" :empty-text="tableEmptyText">
        <el-table-column label="ID" width="70">
          <template #default="{ row }">
            <span class="mono">{{ row.role_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="角色名" min-width="150">
          <template #default="{ row }">
            <div class="res-title">
              {{ row.name }}
              <el-tag v-if="row.is_builtin" size="small" type="info" effect="plain" class="inline-tag">内置</el-tag>
            </div>
            <div v-if="row.description" class="res-sub">{{ row.description }}</div>
          </template>
        </el-table-column>
        <el-table-column label="数据范围" width="110">
          <template #default="{ row }">{{ optionLabel(DATA_SCOPE_OPTIONS, row.data_scope) }}</template>
        </el-table-column>
        <el-table-column label="指定分类" min-width="140">
          <template #default="{ row }">{{ categoryNames(row) }}</template>
        </el-table-column>
        <el-table-column label="权限码" min-width="260">
          <template #default="{ row }">
            <span class="permission-summary" :title="permissionSummary(row)">{{ permissionSummary(row) }}</span>
            <div class="res-sub">共 {{ row.permissions.length }} 项</div>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="85">
          <template #default="{ row }">
            <el-tag :type="row.status === 'active' ? 'success' : 'info'" size="small" effect="light">
              {{ optionLabel(ACCOUNT_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="90" fixed="right">
          <template #default="{ row }">
            <el-button v-if="canManage" link type="primary" size="small" @click="openEdit(row)">编辑</el-button>
            <span v-else class="muted">—</span>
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

    <el-dialog v-model="dialogVisible" :title="editingRow ? `编辑角色 #${editingRow.role_id}` : '新增角色'" width="620px" destroy-on-close>
      <div class="dialog-body">
        <el-alert v-if="formError" :title="formError" type="error" show-icon :closable="false" />
        <el-form label-position="top" @submit.prevent>
          <div class="form-grid">
            <el-form-item label="角色名称" required :error="fieldErrorText(fieldErrors, 'name')">
              <el-input v-model="form.name" maxlength="64" placeholder="全局唯一，最多 64 字符" />
            </el-form-item>
            <el-form-item label="状态" :error="fieldErrorText(fieldErrors, 'status')">
              <el-select v-model="form.status">
                <el-option v-for="item in ACCOUNT_STATUS_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
              </el-select>
            </el-form-item>
          </div>
          <el-form-item label="角色说明" :error="fieldErrorText(fieldErrors, 'description')">
            <el-input v-model="form.description" maxlength="255" placeholder="可选，最多 255 字符" />
          </el-form-item>

          <div class="form-grid">
            <el-form-item label="数据范围" required :error="fieldErrorText(fieldErrors, 'data_scope')">
              <el-select v-model="form.data_scope" @change="handleScopeChange">
                <el-option v-for="item in DATA_SCOPE_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
              </el-select>
              <p class="form-hint">多角色时取最大范围（all &gt; category &gt; self）；self 依赖资源归属人过滤。</p>
            </el-form-item>
            <el-form-item
              v-if="form.data_scope === 'category'"
              label="指定分类（多选）"
              required
              :error="fieldErrorText(fieldErrors, 'category_ids')"
            >
              <el-select v-model="form.category_ids" multiple collapse-tags placeholder="选择可访问分类">
                <el-option
                  v-for="item in categories"
                  :key="item.category_id"
                  :label="`${item.name}（#${item.category_id}）`"
                  :value="item.category_id"
                />
              </el-select>
            </el-form-item>
          </div>

          <el-form-item label="权限码" required :error="fieldErrorText(fieldErrors, 'permissions')">
            <el-checkbox-group v-model="form.permissions" class="permission-grid">
              <el-checkbox v-for="item in PERMISSION_OPTIONS" :key="item.value" :value="item.value">
                {{ item.label }} <span class="mono permission-code">{{ item.value }}</span>
              </el-checkbox>
            </el-checkbox-group>
            <p class="form-hint">权限码清单来自契约 PermissionCode（{{ PERMISSION_OPTIONS.length }} 项）；非法权限码后端返回 422/40002。</p>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="handleSubmit">
          {{ editingRow ? '保存更改' : '创建角色' }}
        </el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.keyword-input {
  width: 200px;
}
.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}
.res-title {
  font-weight: var(--font-weight-semibold);
}
.res-sub {
  margin-top: 2px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}
.inline-tag {
  margin-left: var(--space-1);
}
.permission-summary {
  display: -webkit-box;
  overflow: hidden;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  font-size: var(--font-size-xs);
  line-height: 1.5;
}
.permission-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-1) var(--space-4);
  width: 100%;
}
.permission-code {
  margin-left: var(--space-1);
  color: var(--muted);
  font-size: var(--font-size-2xs);
}
</style>
