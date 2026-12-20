<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { Plus, Refresh } from '@element-plus/icons-vue'
import {
  createEntitlement,
  listEntitlements,
  revokeEntitlement,
} from '@/api/entitlements'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  Entitlement,
  EntitlementCreateRequest,
  EntitlementListQuery,
  EntitlementSourceType,
  EntitlementStatus,
} from '@/types'
import {
  ENTITLEMENT_SOURCE_TYPE_OPTIONS,
  ENTITLEMENT_STATUS_OPTIONS,
  ENTITLEMENT_STATUS_TAG,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

const userStore = useUserStore()
const canManage = computed(() => userStore.hasPermission('entitlement.manage'))



const filters = reactive({
  userId: '',
  resourceId: '',
  sourceType: '' as EntitlementSourceType | '',
  status: '' as EntitlementStatus | '',
  page: 1,
  pageSize: 20,
})

function parsePositiveId(raw: string): number | null {
  const text = raw.trim()
  if (!/^\d+$/.test(text)) return null
  const value = Number(text)
  return Number.isSafeInteger(value) && value > 0 ? value : null
}

const {
  loading,
  error,
  list: entitlements,
  total,
  tableEmptyText,
  load: loadEntitlements,
  retry: retryList,
} = useListState(
  (query: EntitlementListQuery) => listEntitlements(query),
  { emptyText: '暂无权益记录', errorFallback: '加载权益列表失败' },
)

function buildQuery(page = filters.page): EntitlementListQuery | null {
  const rawUserId = filters.userId.trim()
  const userId = rawUserId ? parsePositiveId(rawUserId) : null
  if (rawUserId && userId === null) {
    ElMessage.warning('用户 ID 必须为正整数')
    return null
  }
  const rawResourceId = filters.resourceId.trim()
  const resourceId = rawResourceId ? parsePositiveId(rawResourceId) : null
  if (rawResourceId && resourceId === null) {
    ElMessage.warning('资源 ID 必须为正整数')
    return null
  }
  return {
    page,
    page_size: filters.pageSize,
    user_id: userId ?? undefined,
    resource_id: resourceId ?? undefined,
    source_type: filters.sourceType || undefined,
    status: filters.status || undefined,
  }
}

function fetchList(): Promise<void> {
  const query = buildQuery()
  if (!query) return Promise.resolve()
  return loadEntitlements(query)
}

function applyFilters(): void {
  const query = buildQuery(1)
  if (!query) return
  filters.page = 1
  void loadEntitlements(query)
}

function resetFilters(): void {
  filters.userId = ''
  filters.resourceId = ''
  filters.sourceType = ''
  filters.status = ''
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

function sourceText(row: Entitlement): string {
  return optionLabel(ENTITLEMENT_SOURCE_TYPE_OPTIONS, row.source_type)
}

function revokedTime(row: Entitlement): string {
  // 契约无独立 revoked_at 字段；撤销动作会更新 updated_at
  return row.status === 'revoked' ? formatDateTime(row.updated_at) : '—'
}

function expireText(row: Entitlement): string {
  return row.expire_at ? formatDateTime(row.expire_at) : '不过期'
}

// ===== 手工授予 =====
const grantVisible = ref(false)
const grantSubmitting = ref(false)
const grantError = ref('')
const grantFieldErrors = ref<FieldErrors>({})

const grantForm = reactive({
  userId: '',
  resourceId: '',
  expireAt: '',
  reason: '',
  confirm: false,
})

function openGrant(): void {
  grantForm.userId = ''
  grantForm.resourceId = ''
  grantForm.expireAt = ''
  grantForm.reason = ''
  grantForm.confirm = false
  grantError.value = ''
  grantFieldErrors.value = {}
  grantVisible.value = true
}

async function handleGrant(): Promise<void> {
  if (grantSubmitting.value) return
  grantError.value = ''
  grantFieldErrors.value = {}

  const localErrors: FieldErrors = {}
  const userId = parsePositiveId(grantForm.userId)
  const resourceId = parsePositiveId(grantForm.resourceId)
  if (userId === null) localErrors.user_id = ['请输入正整数用户 ID']
  if (resourceId === null) localErrors.resource_id = ['请输入正整数资源 ID']
  if (!grantForm.confirm) localErrors.confirm = ['请勾选二次确认项']
  if (Object.keys(localErrors).length) {
    grantFieldErrors.value = localErrors
    return
  }

  const payload: EntitlementCreateRequest = {
    user_id: userId as number,
    resource_id: resourceId as number,
    confirm: true,
  }
  if (grantForm.expireAt) payload.expire_at = grantForm.expireAt
  if (grantForm.reason.trim()) payload.reason = grantForm.reason.trim()

  grantSubmitting.value = true
  try {
    await createEntitlement(payload)
    ElMessage.success('权益已授予')
    grantVisible.value = false
    await fetchList()
  } catch (error) {
    grantError.value = apiErrorText(error, '授予失败')
    grantFieldErrors.value = extractFieldErrors(error)
  } finally {
    grantSubmitting.value = false
  }
}

// ===== 撤销 =====
const revokeVisible = ref(false)
const revokeSubmitting = ref(false)
const revokeTarget = ref<Entitlement | null>(null)
const revokeError = ref('')
const revokeFieldErrors = ref<FieldErrors>({})

const revokeForm = reactive({
  reason: '',
  confirm: false,
})

function openRevoke(row: Entitlement): void {
  revokeTarget.value = row
  revokeForm.reason = ''
  revokeForm.confirm = false
  revokeError.value = ''
  revokeFieldErrors.value = {}
  revokeVisible.value = true
}

async function handleRevoke(): Promise<void> {
  if (!revokeTarget.value || revokeSubmitting.value) return
  revokeError.value = ''
  revokeFieldErrors.value = {}

  if (!revokeForm.confirm) {
    revokeFieldErrors.value = { confirm: ['请勾选二次确认项'] }
    return
  }

  revokeSubmitting.value = true
  try {
    await revokeEntitlement(revokeTarget.value.entitlement_id, {
      reason: revokeForm.reason.trim() || undefined,
      confirm: true,
    })
    ElMessage.success('权益已撤销')
    revokeVisible.value = false
    await fetchList()
  } catch (error) {
    revokeError.value = apiErrorText(error, '撤销失败')
    revokeFieldErrors.value = extractFieldErrors(error)
  } finally {
    revokeSubmitting.value = false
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
        <h1>权益管理</h1>
        <p class="sub">显式 entitlement 列表、手工授予与撤销（不物理删除）；共 {{ total }} 条</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
        <el-button v-if="canManage" type="primary" :icon="Plus" @click="openGrant">手工授予</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.userId"
          class="filter-input"
          placeholder="用户 ID"
          inputmode="numeric"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-input
          v-model="filters.resourceId"
          class="filter-input"
          placeholder="资源 ID"
          inputmode="numeric"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select
          v-model="filters.sourceType"
          class="filter-select"
          placeholder="来源"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in ENTITLEMENT_SOURCE_TYPE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.status" class="filter-select" placeholder="状态" clearable @change="applyFilters">
          <el-option
            v-for="item in ENTITLEMENT_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table v-loading="loading" :data="entitlements" row-key="entitlement_id" :empty-text="tableEmptyText">
        <el-table-column label="权益 ID" width="90">
          <template #default="{ row }">
            <span class="mono">{{ row.entitlement_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="用户 ID" width="110">
          <template #default="{ row }">
            <span class="mono">#{{ row.user_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="资源 ID" width="110">
          <template #default="{ row }">
            <span class="mono">#{{ row.resource_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="来源" min-width="130">
          <template #default="{ row }">
            <span>{{ sourceText(row) }}</span>
            <span class="muted mono"> #{{ row.source_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="90">
          <template #default="{ row }">
            <el-tag :type="ENTITLEMENT_STATUS_TAG[row.status as EntitlementStatus]" size="small" effect="light">
              {{ optionLabel(ENTITLEMENT_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="授予时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.granted_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="撤销时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ revokedTime(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="到期时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ expireText(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="90" fixed="right">
          <template #default="{ row }">
            <el-button
              v-if="canManage && row.status === 'active'"
              link
              type="danger"
              size="small"
              @click="openRevoke(row)"
            >
              撤销
            </el-button>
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

    <el-dialog v-model="grantVisible" title="手工授予权益" width="500px" destroy-on-close>
      <div class="dialog-body">
        <el-alert v-if="grantError" :title="grantError" type="error" show-icon :closable="false" />
        <el-form label-position="top" @submit.prevent>
          <el-form-item label="用户 ID" required :error="fieldErrorText(grantFieldErrors, 'user_id')">
            <el-input v-model="grantForm.userId" inputmode="numeric" placeholder="C 端用户 ID（正整数）" />
          </el-form-item>
          <el-form-item label="资源 ID" required :error="fieldErrorText(grantFieldErrors, 'resource_id')">
            <el-input v-model="grantForm.resourceId" inputmode="numeric" placeholder="资源 ID（正整数）" />
          </el-form-item>
          <el-form-item label="到期时间" :error="fieldErrorText(grantFieldErrors, 'expire_at')">
            <el-date-picker
              v-model="grantForm.expireAt"
              class="full-width"
              type="datetime"
              placeholder="可选，留空表示不过期"
              value-format="YYYY-MM-DDTHH:mm:ssZ"
              clearable
            />
          </el-form-item>
          <el-form-item label="授予原因" :error="fieldErrorText(grantFieldErrors, 'reason')">
            <el-input
              v-model="grantForm.reason"
              type="textarea"
              :rows="3"
              maxlength="255"
              show-word-limit
              placeholder="写入审计日志，不落权益表（可选）"
            />
          </el-form-item>
          <el-form-item :error="fieldErrorText(grantFieldErrors, 'confirm')">
            <el-checkbox v-model="grantForm.confirm">
              我已知晓并确认执行手工授予（写入审计日志）
            </el-checkbox>
            <p class="form-hint">
              固定 source_type=admin、source_id=0；重复授予返回 409/40901，用户或资源不存在返回 422/40002。
            </p>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="grantVisible = false">取消</el-button>
        <el-button type="primary" :loading="grantSubmitting" @click="handleGrant">确认授予</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="revokeVisible" title="撤销权益" width="460px" destroy-on-close>
      <div v-if="revokeTarget" class="dialog-body">
        <el-alert v-if="revokeError" :title="revokeError" type="error" show-icon :closable="false" />
        <div class="target-box">
          <p class="dialog-line">
            <span class="dialog-label">权益</span>
            <span class="mono">#{{ revokeTarget.entitlement_id }}</span>
          </p>
          <p class="dialog-line">
            <span class="dialog-label">归属</span>
            <span>用户 #{{ revokeTarget.user_id }} · 资源 #{{ revokeTarget.resource_id }}</span>
          </p>
        </div>
        <p class="form-hint">撤销后状态置为 revoked 并保留记录（不物理删除）；仅 active 状态可撤销。</p>
        <el-form label-position="top" @submit.prevent>
          <el-form-item label="撤销原因" :error="fieldErrorText(revokeFieldErrors, 'reason')">
            <el-input
              v-model="revokeForm.reason"
              type="textarea"
              :rows="3"
              maxlength="255"
              show-word-limit
              placeholder="写入审计日志（可选）"
            />
          </el-form-item>
          <el-form-item :error="fieldErrorText(revokeFieldErrors, 'confirm')">
            <el-checkbox v-model="revokeForm.confirm">
              我已知晓并确认撤销该权益（写入审计日志）
            </el-checkbox>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button @click="revokeVisible = false">取消</el-button>
        <el-button type="danger" :loading="revokeSubmitting" @click="handleRevoke">确认撤销</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.filter-input {
  width: 130px;
}

.filter-select {
  width: 128px;
}

.full-width {
  width: 100%;
}

.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.target-box {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-md);
}

.dialog-line {
  display: flex;
  gap: var(--space-3);
  margin: 0;
  font-size: var(--font-size-sm);
}

.dialog-label {
  flex: 0 0 44px;
  color: var(--muted);
}
</style>
