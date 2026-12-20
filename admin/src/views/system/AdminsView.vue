<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import { createAdmin, listAdmins, updateAdmin } from '@/api/admins'
import { listAllRoles } from '@/api/roles'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  AccountStatus,
  AdminCreateRequest,
  AdminListQuery,
  AdminUpdateRequest,
  AdminUser,
  Role,
} from '@/types'
import { ACCOUNT_STATUS_OPTIONS, optionLabel } from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

const userStore = useUserStore()
const canManage = computed(() => userStore.hasPermission('admin.manage'))

const roles = ref<Role[]>([])
const rolesLoadFailed = ref(false)

const filters = reactive({
  keyword: '',
  status: '' as AccountStatus | '',
  sort: 'updated_at:desc',
  page: 1,
  pageSize: 20,
})

const sortOptions = [
  { value: 'updated_at:desc', label: '最近更新' },
  { value: 'admin_id:asc', label: 'ID 正序' },
  { value: 'admin_id:desc', label: 'ID 倒序' },
  { value: 'username:asc', label: '账号升序' },
  { value: 'username:desc', label: '账号降序' },
  { value: 'created_at:desc', label: '最新创建' },
]

const roleNameMap = computed(() => new Map(roles.value.map((item) => [item.role_id, item.name])))

function roleNames(row: AdminUser): string {
  if (!row.role_ids.length) return '—'
  const names = row.role_ids.map((id) => roleNameMap.value.get(id) ?? `#${id}`)
  return names.join('、')
}

const currentAdminId = computed(() => userStore.admin?.admin_id ?? null)

const {
  loading,
  error,
  list: admins,
  total,
  tableEmptyText,
  load: loadAdmins,
  retry: retryList,
} = useListState(
  (query: AdminListQuery) => listAdmins(query),
  { emptyText: '暂无管理员', errorFallback: '加载管理员列表失败' },
)

function buildQuery(page = filters.page): AdminListQuery {
  return {
    page,
    page_size: filters.pageSize,
    sort: filters.sort,
    keyword: filters.keyword.trim() || undefined,
    status: filters.status || undefined,
  }
}

function fetchList(): Promise<void> {
  return loadAdmins(buildQuery())
}

async function fetchRoles(): Promise<void> {
  try {
    roles.value = await listAllRoles()
    rolesLoadFailed.value = false
  } catch {
    // 角色列表加载失败提示由请求层统一处理，标记失败并置空
    roles.value = []
    rolesLoadFailed.value = true
  }
}

function applyFilters(): void {
  const query = buildQuery(1)
  filters.page = 1
  void loadAdmins(query)
}

function resetFilters(): void {
  filters.keyword = ''
  filters.status = ''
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

// ===== 新建 / 编辑 =====
const dialogVisible = ref(false)
const editingRow = ref<AdminUser | null>(null)
const submitting = ref(false)
const formError = ref('')
const fieldErrors = ref<FieldErrors>({})

const form = reactive({
  username: '',
  password: '',
  display_name: '',
  role_ids: [] as number[],
  status: 'active' as AccountStatus,
})

function openCreate(): void {
  editingRow.value = null
  form.username = ''
  form.password = ''
  form.display_name = ''
  form.role_ids = []
  form.status = 'active'
  formError.value = ''
  fieldErrors.value = {}
  dialogVisible.value = true
  if (!roles.value.length) void fetchRoles()
}

function openEdit(row: AdminUser): void {
  editingRow.value = row
  form.username = row.username
  form.password = ''
  form.display_name = row.display_name ?? ''
  form.role_ids = [...row.role_ids]
  form.status = row.status
  formError.value = ''
  fieldErrors.value = {}
  dialogVisible.value = true
  if (!roles.value.length) void fetchRoles()
}

function sameIds(a: number[], b: number[]): boolean {
  if (a.length !== b.length) return false
  const sortedA = [...a].sort((x, y) => x - y)
  const sortedB = [...b].sort((x, y) => x - y)
  return sortedA.every((value, index) => value === sortedB[index])
}

async function handleSubmit(): Promise<void> {
  if (submitting.value) return
  formError.value = ''
  fieldErrors.value = {}

  if (editingRow.value === null) {
    const localErrors: FieldErrors = {}
    if (!form.username.trim()) localErrors.username = ['请输入登录账号']
    if (!form.password) localErrors.password = ['请输入初始密码']
    if (!form.role_ids.length) localErrors.role_ids = ['至少绑定 1 个角色']
    if (Object.keys(localErrors).length) {
      fieldErrors.value = localErrors
      return
    }
  } else {
    if (editingRow.value.admin_id === currentAdminId.value && form.status === 'disabled') {
      fieldErrors.value = { status: ['不能禁用当前登录账号（409/40902）'] }
      return
    }
  }

  submitting.value = true
  try {
    if (editingRow.value === null) {
      const payload: AdminCreateRequest = {
        username: form.username.trim(),
        password: form.password,
        role_ids: [...form.role_ids],
        status: form.status,
      }
      if (form.display_name.trim()) payload.display_name = form.display_name.trim()
      await createAdmin(payload)
      ElMessage.success('管理员已创建')
    } else {
      const row = editingRow.value
      const payload: AdminUpdateRequest = {}
      const nextDisplayName = form.display_name.trim()
      if (nextDisplayName !== (row.display_name ?? '')) payload.display_name = nextDisplayName
      if (!sameIds(form.role_ids, row.role_ids)) payload.role_ids = [...form.role_ids]
      if (form.status !== row.status) payload.status = form.status
      if (form.password) payload.password = form.password
      if (!Object.keys(payload).length) {
        formError.value = '没有需要更新的字段（后端空更新返回 422/40001）'
        return
      }
      await updateAdmin(row.admin_id, payload)
      ElMessage.success('管理员已更新')
      if (row.admin_id === currentAdminId.value && payload.display_name !== undefined) {
        await userStore.restore()
      }
    }
    dialogVisible.value = false
    await fetchList()
  } catch (error) {
    formError.value = apiErrorText(error, '保存失败')
    fieldErrors.value = extractFieldErrors(error)
    if (error && typeof error === 'object' && 'code' in error && (error as { code?: number }).code === 40901) {
      fieldErrors.value = { ...fieldErrors.value, username: fieldErrors.value.username ?? ['账号已存在'] }
    }
  } finally {
    submitting.value = false
  }
}

const togglingId = ref<number | null>(null)

async function toggleStatus(row: AdminUser): Promise<void> {
  if (togglingId.value !== null) return
  const nextStatus: AccountStatus = row.status === 'active' ? 'disabled' : 'active'
  if (nextStatus === 'disabled' && row.admin_id === currentAdminId.value) {
    ElMessage.warning('不能禁用当前登录账号')
    return
  }
  try {
    await ElMessageBox.confirm(
      nextStatus === 'disabled' ? `确认禁用管理员「${row.username}」？禁用后无法登录后台。` : `确认启用管理员「${row.username}」？`,
      nextStatus === 'disabled' ? '禁用管理员' : '启用管理员',
      { confirmButtonText: '确认', cancelButtonText: '取消', type: 'warning' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  togglingId.value = row.admin_id
  try {
    await updateAdmin(row.admin_id, { status: nextStatus })
    ElMessage.success(nextStatus === 'disabled' ? '已禁用' : '已启用')
    await fetchList()
  } catch (error) {
    ElMessage.error(apiErrorText(error, '状态更新失败'))
  } finally {
    togglingId.value = null
  }
}

onMounted(() => {
  void fetchRoles()
  void fetchList()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>管理员</h1>
        <p class="sub">管理员列表、新增、编辑、重置密码与禁用/启用；共 {{ total }} 条</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
        <el-button v-if="canManage" type="primary" :icon="Plus" @click="openCreate">新增管理员</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.keyword"
          class="keyword-input"
          placeholder="搜索账号 / 显示名"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select v-model="filters.status" class="filter-select" placeholder="状态" clearable @change="applyFilters">
          <el-option v-for="item in ACCOUNT_STATUS_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <el-select v-model="filters.sort" class="filter-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <div v-if="rolesLoadFailed" class="toolbar">
        <span class="muted">角色列表加载失败（缺少 role.manage 权限或无角色数据），角色列暂显示角色 ID。</span>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table v-loading="loading" :data="admins" row-key="admin_id" :empty-text="tableEmptyText">
        <el-table-column label="ID" width="80">
          <template #default="{ row }">
            <span class="mono">{{ row.admin_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="账号" min-width="140">
          <template #default="{ row }">
            <div class="res-title">{{ row.username }}</div>
            <div v-if="row.admin_id === currentAdminId" class="res-sub">当前登录账号</div>
          </template>
        </el-table-column>
        <el-table-column label="显示名" min-width="130">
          <template #default="{ row }">{{ row.display_name || '—' }}</template>
        </el-table-column>
        <el-table-column label="角色" min-width="180">
          <template #default="{ row }">{{ roleNames(row) }}</template>
        </el-table-column>
        <el-table-column label="状态" width="90">
          <template #default="{ row }">
            <el-tag :type="row.status === 'active' ? 'success' : 'info'" size="small" effect="light">
              {{ optionLabel(ACCOUNT_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="最近登录" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.last_login_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="150" fixed="right">
          <template #default="{ row }">
            <div v-if="canManage" class="table-actions">
              <el-button link type="primary" size="small" @click="openEdit(row)">编辑</el-button>
              <el-button
                link
                :type="row.status === 'active' ? 'danger' : 'success'"
                size="small"
                :loading="togglingId === row.admin_id"
                :disabled="row.admin_id === currentAdminId && row.status === 'active'"
                @click="toggleStatus(row)"
              >
                {{ row.status === 'active' ? '禁用' : '启用' }}
              </el-button>
            </div>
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

    <el-dialog v-model="dialogVisible" :title="editingRow ? `编辑管理员 #${editingRow.admin_id}` : '新增管理员'" width="500px" destroy-on-close>
      <div class="dialog-body">
        <el-alert v-if="formError" :title="formError" type="error" show-icon :closable="false" />
        <el-form label-position="top" @submit.prevent>
          <el-form-item label="登录账号" required :error="fieldErrorText(fieldErrors, 'username')">
            <el-input
              v-model="form.username"
              :disabled="editingRow !== null"
              maxlength="64"
              placeholder="全局唯一，最多 64 字符"
            />
          </el-form-item>
          <el-form-item
            :label="editingRow ? '重置密码（留空不修改）' : '初始密码'"
            :required="editingRow === null"
            :error="fieldErrorText(fieldErrors, 'password')"
          >
            <el-input
              v-model="form.password"
              type="password"
              show-password
              placeholder="服务端 password_hash 存储，不回显"
            />
          </el-form-item>
          <el-form-item label="显示名" :error="fieldErrorText(fieldErrors, 'display_name')">
            <el-input v-model="form.display_name" maxlength="64" placeholder="可选，写入 admin_profile.display_name" />
          </el-form-item>
          <el-form-item label="绑定角色" :required="editingRow === null" :error="fieldErrorText(fieldErrors, 'role_ids')">
            <el-select v-model="form.role_ids" multiple placeholder="选择角色" collapse-tags>
              <el-option
                v-for="item in roles"
                :key="item.role_id"
                :label="`${item.name}（#${item.role_id}）`"
                :value="item.role_id"
              />
            </el-select>
            <p v-if="rolesLoadFailed" class="form-hint">角色选项加载失败，可稍后重试或手动输入角色 ID（当前仅显示已有角色）。</p>
          </el-form-item>
          <el-form-item label="状态" :error="fieldErrorText(fieldErrors, 'status')">
            <el-select v-model="form.status">
              <el-option v-for="item in ACCOUNT_STATUS_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
            </el-select>
            <p class="form-hint">禁止禁用当前登录账号（后端返回 409/40902）。</p>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="handleSubmit">
          {{ editingRow ? '保存更改' : '创建管理员' }}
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
</style>
