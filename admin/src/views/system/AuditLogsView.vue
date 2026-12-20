<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { Refresh, Search } from '@element-plus/icons-vue'
import { listAuditLogs } from '@/api/auditLogs'
import type { AuditAction, AuditLog, AuditObjectType } from '@/types'
import { AUDIT_ACTION_OPTIONS, AUDIT_OBJECT_TYPE_OPTIONS } from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText } from '@/utils/errors'

const loading = ref(false)
const logs = ref<AuditLog[]>([])
const total = ref(0)
const filterError = ref('')

const filters = reactive({
  actorId: '',
  action: '' as AuditAction | '',
  objectType: '' as AuditObjectType | '',
  objectId: '',
  requestId: '',
  sort: 'created_at:desc',
  page: 1,
  pageSize: 20,
})

const dateRange = ref<[Date, Date] | null>(null)

const sortOptions = [
  { value: 'created_at:desc', label: '时间倒序' },
  { value: 'created_at:asc', label: '时间正序' },
  { value: 'log_id:desc', label: '日志 ID 倒序' },
  { value: 'log_id:asc', label: '日志 ID 正序' },
]

async function fetchList(): Promise<void> {
  filterError.value = ''
  const actorText = filters.actorId.trim()
  if (actorText && !/^\d+$/.test(actorText)) {
    filterError.value = '操作人 ID 必须为数字'
    return
  }
  loading.value = true
  try {
    const data = await listAuditLogs({
      page: filters.page,
      page_size: filters.pageSize,
      sort: filters.sort,
      actor_id: actorText ? Number(actorText) : undefined,
      action: filters.action || undefined,
      object_type: filters.objectType || undefined,
      object_id: filters.objectId.trim() || undefined,
      request_id: filters.requestId.trim() || undefined,
      created_from: dateRange.value ? dateRange.value[0].toISOString() : undefined,
      created_to: dateRange.value ? dateRange.value[1].toISOString() : undefined,
    })
    logs.value = data.list
    total.value = data.total
  } catch (error) {
    logs.value = []
    total.value = 0
    filterError.value = apiErrorText(error, '审计日志加载失败')
  } finally {
    loading.value = false
  }
}

function applyFilters(): void {
  const actorText = filters.actorId.trim()
  if (actorText && !/^\d+$/.test(actorText)) {
    filterError.value = '操作人 ID 必须为数字'
    return
  }
  filters.page = 1
  void fetchList()
}

function resetFilters(): void {
  filters.actorId = ''
  filters.action = ''
  filters.objectType = ''
  filters.objectId = ''
  filters.requestId = ''
  filters.sort = 'created_at:desc'
  dateRange.value = null
  filters.page = 1
  filterError.value = ''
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

// ===== 详情抽屉 =====
const detailVisible = ref(false)
const detail = ref<AuditLog | null>(null)

function openDetail(row: AuditLog): void {
  detail.value = row
  detailVisible.value = true
}

function prettyJson(value: unknown): string {
  if (value === null || value === undefined) return 'null'
  try {
    return JSON.stringify(value, null, 2)
  } catch {
    // 日志快照含循环引用等不可序列化值时退回字符串展示
    return String(value)
  }
}

function actorText(row: AuditLog): string {
  if (row.actor_name) return row.actor_name
  return row.actor_id ? `#${row.actor_id}` : '系统/匿名'
}

function actionLabel(action: string): string {
  return AUDIT_ACTION_OPTIONS.find((item) => item.value === action)?.label ?? action
}

function objectTypeLabel(type: string): string {
  return AUDIT_OBJECT_TYPE_OPTIONS.find((item) => item.value === type)?.label ?? type
}

onMounted(fetchList)
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>审计日志</h1>
        <p class="sub">只读查询 audit_log（操作人、动作、对象、前后值、IP/UA、request_id）；共 {{ total }} 条</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" @click="fetchList">刷新</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.actorId"
          class="short-input"
          placeholder="操作人 ID"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select v-model="filters.action" class="filter-select" placeholder="动作" clearable @change="applyFilters">
          <el-option v-for="item in AUDIT_ACTION_OPTIONS" :key="item.value" :label="`${item.label}（${item.value}）`" :value="item.value" />
        </el-select>
        <el-select
          v-model="filters.objectType"
          class="filter-select"
          placeholder="对象类型"
          clearable
          @change="applyFilters"
        >
          <el-option
            v-for="item in AUDIT_OBJECT_TYPE_OPTIONS"
            :key="item.value"
            :label="`${item.label}（${item.value}）`"
            :value="item.value"
          />
        </el-select>
        <el-input
          v-model="filters.objectId"
          class="short-input"
          placeholder="对象 ID"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-input
          v-model="filters.requestId"
          class="mid-input"
          placeholder="request_id"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-date-picker
          v-model="dateRange"
          type="datetimerange"
          range-separator="至"
          start-placeholder="开始时间"
          end-placeholder="结束时间"
          class="date-range"
          @change="applyFilters"
        />
        <el-select v-model="filters.sort" class="filter-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <el-alert
        v-if="filterError"
        class="inline-alert"
        :title="filterError"
        type="error"
        show-icon
        :closable="false"
      />

      <el-table v-loading="loading" :data="logs" row-key="log_id" empty-text="暂无审计日志">
        <el-table-column label="ID" width="80">
          <template #default="{ row }">
            <span class="mono">{{ row.log_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作人" width="130">
          <template #default="{ row }">
            <div>{{ actorText(row) }}</div>
            <div v-if="row.actor_id" class="res-sub mono">id: {{ row.actor_id }}</div>
          </template>
        </el-table-column>
        <el-table-column label="动作" min-width="170">
          <template #default="{ row }">
            <div>{{ actionLabel(row.action) }}</div>
            <div class="res-sub mono">{{ row.action }}</div>
          </template>
        </el-table-column>
        <el-table-column label="对象" min-width="170">
          <template #default="{ row }">
            <div>{{ objectTypeLabel(row.object_type) }}</div>
            <div class="res-sub mono">{{ row.object_type }} #{{ row.object_id || '—' }}</div>
          </template>
        </el-table-column>
        <el-table-column label="request_id" min-width="180">
          <template #default="{ row }">
            <span class="mono request-id" :title="row.request_id">{{ row.request_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="IP" width="120">
          <template #default="{ row }">
            <span class="mono muted">{{ row.ip || '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="80" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="openDetail(row)">详情</el-button>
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

    <el-drawer v-model="detailVisible" title="审计日志详情" size="520px" destroy-on-close>
      <div v-if="detail" class="detail-body">
        <el-descriptions :column="1" border size="small">
          <el-descriptions-item label="log_id">
            <span class="mono">{{ detail.log_id }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="时间">{{ formatDateTime(detail.created_at) }}</el-descriptions-item>
          <el-descriptions-item label="操作人">
            {{ actorText(detail) }} <span class="mono muted">(actor_id: {{ detail.actor_id }})</span>
          </el-descriptions-item>
          <el-descriptions-item label="动作">{{ detail.action }}</el-descriptions-item>
          <el-descriptions-item label="对象">
            {{ detail.object_type }} <span class="mono">#{{ detail.object_id || '—' }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="request_id">
            <span class="mono">{{ detail.request_id }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="IP">{{ detail.ip || '—' }}</el-descriptions-item>
          <el-descriptions-item label="User-Agent">{{ detail.user_agent || '—' }}</el-descriptions-item>
        </el-descriptions>

        <div class="json-section">
          <h4>before（变更前，已脱敏）</h4>
          <pre class="json-block">{{ prettyJson(detail.before) }}</pre>
        </div>
        <div class="json-section">
          <h4>after（变更后，已脱敏）</h4>
          <pre class="json-block">{{ prettyJson(detail.after) }}</pre>
        </div>
      </div>
    </el-drawer>
  </section>
</template>

<style scoped>
.short-input {
  width: 110px;
}
.mid-input {
  width: 170px;
}
.date-range {
  width: 340px;
}
.inline-alert {
  margin: var(--space-3) var(--space-6) 0;
}
.res-sub {
  margin-top: 2px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}
.request-id {
  display: inline-block;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
}
.detail-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}
.json-section h4 {
  margin: 0 0 var(--space-2);
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}
.json-block {
  margin: 0;
  padding: var(--space-4);
  max-height: 260px;
  overflow: auto;
  color: var(--text-2);
  font-family: var(--mono);
  font-size: var(--font-size-xs);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-md);
  white-space: pre-wrap;
  word-break: break-all;
}
</style>
