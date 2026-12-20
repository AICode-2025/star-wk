<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import {
  createComplianceRule,
  deleteComplianceRule,
  getComplianceRule,
  listComplianceRules,
  updateComplianceRule,
} from '@/api/compliance'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  AccountStatus,
  ComplianceAppliesTo,
  ComplianceChannel,
  ComplianceEngine,
  ComplianceMatchField,
  ComplianceRule,
  ComplianceRuleCreateRequest,
  ComplianceRuleListQuery,
  ComplianceRuleType,
  ComplianceRuleUpdateRequest,
  ComplianceSeverity,
} from '@/types'
import {
  ACCOUNT_STATUS_OPTIONS,
  COMPLIANCE_APPLIES_TO_OPTIONS,
  COMPLIANCE_CHANNEL_OPTIONS,
  COMPLIANCE_MATCH_FIELD_OPTIONS,
  COMPLIANCE_RULE_TYPE_OPTIONS,
  COMPLIANCE_SEVERITY_OPTIONS,
  COMPLIANCE_SEVERITY_TAG,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const adminContractVersion = __ADMIN_CONTRACT_VERSION__

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const filters = reactive({
  keyword: '',
  ruleType: '' as ComplianceRuleType | '',
  severity: '' as ComplianceSeverity | '',
  status: '' as AccountStatus | '',
  channel: '' as ComplianceChannel | '',
  page: 1,
  pageSize: 20,
})

const canManage = computed(() => userStore.hasPermission('compliance.manage'))

const {
  loading,
  error,
  list: rules,
  total,
  tableEmptyText,
  load: loadRules,
  retry: retryList,
} = useListState(
  (query: ComplianceRuleListQuery) => listComplianceRules(query),
  { emptyText: '暂无合规规则', errorFallback: '加载合规规则失败' },
)

function buildQuery(page = filters.page): ComplianceRuleListQuery {
  return {
    page,
    page_size: filters.pageSize,
    keyword: filters.keyword.trim() || undefined,
    rule_type: filters.ruleType || undefined,
    severity: filters.severity || undefined,
    status: filters.status || undefined,
    channel: filters.channel || undefined,
  }
}

function fetchList(): Promise<void> {
  return loadRules(buildQuery())
}

function applyFilters(): void {
  const query = buildQuery(1)
  filters.page = 1
  void loadRules(query)
}

function resetFilters(): void {
  filters.keyword = ''
  filters.ruleType = ''
  filters.severity = ''
  filters.status = ''
  filters.channel = ''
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

function goPath(path: string): void {
  if (route.path !== path) void router.push(path)
}

// 新建 / 编辑
const dialogVisible = ref(false)
const editingId = ref<number | null>(null)
const editingRule = ref<ComplianceRule | null>(null)
const submitting = ref(false)
const form = reactive({
  code: '',
  name: '',
  ruleType: 'keyword' as ComplianceRuleType,
  severity: 'warn' as ComplianceSeverity,
  appliesTo: 'all' as ComplianceAppliesTo,
  matchField: 'all' as ComplianceMatchField,
  pattern: '',
  paramsText: '',
  channel: 'mp' as ComplianceChannel,
  engine: 'local' as ComplianceEngine,
  status: 'active' as AccountStatus,
  description: '',
})

function resetForm(): void {
  form.code = ''
  form.name = ''
  form.ruleType = 'keyword'
  form.severity = 'warn'
  form.appliesTo = 'all'
  form.matchField = 'all'
  form.pattern = ''
  form.paramsText = ''
  form.channel = 'mp'
  form.engine = 'local'
  form.status = 'active'
  form.description = ''
}

function openCreate(): void {
  editingId.value = null
  editingRule.value = null
  resetForm()
  dialogVisible.value = true
}

function openEdit(row: ComplianceRule): void {
  editingId.value = row.rule_id
  editingRule.value = row
  form.code = row.code
  form.name = row.name
  form.ruleType = row.rule_type
  form.severity = row.severity
  form.appliesTo = row.applies_to
  form.matchField = row.match_field
  form.pattern = row.pattern ?? ''
  form.paramsText = row.params ? JSON.stringify(row.params, null, 2) : ''
  form.channel = row.channel
  form.engine = row.engine
  form.status = row.status
  form.description = row.description ?? ''
  dialogVisible.value = true
}

function parseParams(): Record<string, unknown> | null | undefined {
  const raw = form.paramsText.trim()
  if (!raw) return null
  try {
    const parsed: unknown = JSON.parse(raw)
    if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
      ElMessage.warning('params 必须是 JSON 对象')
      return undefined
    }
    return parsed as Record<string, unknown>
  } catch {
    ElMessage.warning('params 不是合法的 JSON')
    return undefined
  }
}

async function handleSubmit(): Promise<void> {
  if (submitting.value || !canManage.value) return
  if (!form.code.trim()) {
    ElMessage.warning('请输入规则编码 code')
    return
  }
  if (editingId.value === null && !/^[a-z][a-z0-9_]*$/.test(form.code.trim())) {
    ElMessage.warning('规则编码须为小写字母开头，仅含小写字母/数字/下划线')
    return
  }
  if (form.code.trim().length > 64) {
    ElMessage.warning('规则编码不能超过 64 字符')
    return
  }
  if (!form.name.trim()) {
    ElMessage.warning('请输入规则名称')
    return
  }
  if (form.name.trim().length > 128) {
    ElMessage.warning('规则名称不能超过 128 字符')
    return
  }
  if (form.description.length > 500) {
    ElMessage.warning('规则说明不能超过 500 字符')
    return
  }
  const params = parseParams()
  if (params === undefined) return
  submitting.value = true
  try {
    if (editingId.value === null) {
      const payload: ComplianceRuleCreateRequest = {
        code: form.code.trim(),
        name: form.name.trim(),
        rule_type: form.ruleType,
        severity: form.severity,
        applies_to: form.appliesTo,
        match_field: form.matchField,
        channel: form.channel,
        engine: form.engine,
        status: form.status,
      }
      if (form.pattern.trim()) payload.pattern = form.pattern.trim()
      if (params) payload.params = params
      if (form.description.trim()) payload.description = form.description.trim()
      await createComplianceRule(payload)
      ElMessage.success('合规规则已创建')
    } else {
      const payload: ComplianceRuleUpdateRequest = {
        name: form.name.trim(),
        rule_type: form.ruleType,
        severity: form.severity,
        applies_to: form.appliesTo,
        match_field: form.matchField,
        pattern: form.pattern.trim() || null,
        params,
        channel: form.channel,
        status: form.status,
        description: form.description.trim(),
      }
      await updateComplianceRule(editingId.value, payload)
      ElMessage.success('合规规则已更新（version+1）；存量内容可触发重扫刷新')
    }
    dialogVisible.value = false
    await fetchList()
  } catch {
    // 错误提示由请求层统一处理
  } finally {
    submitting.value = false
  }
}

async function handleDelete(row: ComplianceRule): Promise<void> {
  if (!canManage.value) return
  try {
    await ElMessageBox.confirm(
      `确认停用/删除规则「${row.code} ${row.name}」？为软删除（status=disabled），不物理删除，历史命中快照保留可追溯。`,
      '停用合规规则',
      { confirmButtonText: '确认停用', cancelButtonText: '取消', type: 'warning' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  try {
    await deleteComplianceRule(row.rule_id)
    ElMessage.success('规则已停用')
    await fetchList()
  } catch {
    // 错误提示由请求层统一处理
  }
}

// 详情
const detailVisible = ref(false)
const detailLoading = ref(false)
const detailRule = ref<ComplianceRule | null>(null)

async function openDetail(row: ComplianceRule): Promise<void> {
  detailVisible.value = true
  detailLoading.value = true
  detailRule.value = null
  try {
    detailRule.value = await getComplianceRule(row.rule_id)
  } catch {
    // 详情加载失败提示由请求层统一处理，关闭弹窗
    detailVisible.value = false
  } finally {
    detailLoading.value = false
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
        <h1>合规规则</h1>
        <p class="sub">
          本地合规规则库（compliance_rule，D-027）；仅拦截小程序渠道 mp，APP/H5/WEB 不受影响；共 {{ total }} 条
        </p>
      </div>
      <div class="tab-nav">
        <button
          class="tab-link"
          :class="{ active: route.path === '/compliance/rules' }"
          type="button"
          @click="goPath('/compliance/rules')"
        >
          合规规则
        </button>
        <button
          class="tab-link"
          :class="{ active: route.path === '/compliance/scans' }"
          type="button"
          @click="goPath('/compliance/scans')"
        >
          合规扫描
        </button>
        <button
          class="tab-link"
          :class="{ active: route.path === '/compliance/items' }"
          type="button"
          @click="goPath('/compliance/items')"
        >
          合规状态
        </button>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="fetchList">刷新</el-button>
        <el-button v-if="canManage" type="primary" :icon="Plus" @click="openCreate">新建规则</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-input
          v-model="filters.keyword"
          class="keyword-input"
          placeholder="搜索规则编码 / 名称"
          maxlength="64"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select v-model="filters.ruleType" class="filter-select" placeholder="规则类型" clearable @change="applyFilters">
          <el-option
            v-for="item in COMPLIANCE_RULE_TYPE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.severity" class="filter-select" placeholder="严重级别" clearable @change="applyFilters">
          <el-option
            v-for="item in COMPLIANCE_SEVERITY_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.status" class="filter-select" placeholder="启用状态" clearable @change="applyFilters">
          <el-option
            v-for="item in ACCOUNT_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.channel" class="filter-select" placeholder="渠道" clearable @change="applyFilters">
          <el-option
            v-for="item in COMPLIANCE_CHANNEL_OPTIONS"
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

      <el-table v-loading="loading" :data="rules" row-key="rule_id" :empty-text="tableEmptyText">
        <el-table-column label="ID" width="70">
          <template #default="{ row }">
            <span class="mono">{{ row.rule_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="编码 code" min-width="150">
          <template #default="{ row }">
            <span class="mono">{{ row.code }}</span>
          </template>
        </el-table-column>
        <el-table-column label="名称" min-width="170">
          <template #default="{ row }">
            <span class="rule-name">{{ row.name }}</span>
          </template>
        </el-table-column>
        <el-table-column label="类型" width="120">
          <template #default="{ row }">{{ optionLabel(COMPLIANCE_RULE_TYPE_OPTIONS, row.rule_type) }}</template>
        </el-table-column>
        <el-table-column label="级别" width="110">
          <template #default="{ row }">
            <el-tag :type="COMPLIANCE_SEVERITY_TAG[row.severity as ComplianceSeverity]" size="small" effect="light">
              {{ optionLabel(COMPLIANCE_SEVERITY_OPTIONS, row.severity) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="适用内容" width="110">
          <template #default="{ row }">{{ optionLabel(COMPLIANCE_APPLIES_TO_OPTIONS, row.applies_to) }}</template>
        </el-table-column>
        <el-table-column label="匹配字段" width="120">
          <template #default="{ row }">{{ optionLabel(COMPLIANCE_MATCH_FIELD_OPTIONS, row.match_field) }}</template>
        </el-table-column>
        <el-table-column label="渠道/引擎" width="110">
          <template #default="{ row }">
            <span class="mono muted">{{ row.channel }} / {{ row.engine }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="90">
          <template #default="{ row }">
            <el-tag :type="row.status === 'disabled' ? 'info' : 'success'" size="small" effect="light">
              {{ row.status === 'disabled' ? '停用' : '启用' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="版本" width="70">
          <template #default="{ row }">
            <span class="mono">v{{ row.version }}</span>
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
              <el-button link type="primary" size="small" @click="openDetail(row)">详情</el-button>
              <el-button v-if="canManage" link type="primary" size="small" @click="openEdit(row)">编辑</el-button>
              <el-button
                v-if="canManage && row.status !== 'disabled'"
                link
                type="danger"
                size="small"
                @click="handleDelete(row)"
              >
                停用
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

    <el-dialog
      v-model="dialogVisible"
      :title="editingId === null ? '新建合规规则' : `编辑合规规则 #${editingId}`"
      width="620px"
      destroy-on-close
    >
      <el-form label-position="top" @submit.prevent>
        <div class="form-grid">
          <el-form-item label="规则编码 code" required>
            <el-input
              v-model="form.code"
              maxlength="64"
              :disabled="editingId !== null"
              placeholder="小写字母/数字/下划线，如 medical_promise"
            />
            <p v-if="editingId !== null" class="form-hint">code 创建后不可变更。</p>
          </el-form-item>
          <el-form-item label="名称" required>
            <el-input v-model="form.name" maxlength="128" show-word-limit placeholder="规则名称" />
          </el-form-item>
        </div>
        <div class="form-grid">
          <el-form-item label="规则类型" required>
            <el-select v-model="form.ruleType">
              <el-option
                v-for="item in COMPLIANCE_RULE_TYPE_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </el-form-item>
          <el-form-item label="严重级别" required>
            <el-select v-model="form.severity">
              <el-option
                v-for="item in COMPLIANCE_SEVERITY_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </el-form-item>
        </div>
        <div class="form-grid">
          <el-form-item label="适用内容">
            <el-select v-model="form.appliesTo">
              <el-option
                v-for="item in COMPLIANCE_APPLIES_TO_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </el-form-item>
          <el-form-item label="匹配字段">
            <el-select v-model="form.matchField">
              <el-option
                v-for="item in COMPLIANCE_MATCH_FIELD_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </el-form-item>
        </div>
        <el-form-item label="匹配模式 pattern">
          <el-input
            v-model="form.pattern"
            type="textarea"
            :rows="2"
            placeholder="关键词、正则或 JSON 片段（按 rule_type 解释，可选）"
          />
        </el-form-item>
        <el-form-item label="扩展参数 params（JSON 对象）">
          <el-input
            v-model="form.paramsText"
            type="textarea"
            :rows="3"
            placeholder='如 {"flags":"i"} 或 {"keywords":["根治","稳赚"]}；留空表示不设置'
          />
        </el-form-item>
        <div class="form-grid">
          <el-form-item label="渠道 channel">
            <el-select v-model="form.channel">
              <el-option
                v-for="item in COMPLIANCE_CHANNEL_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </el-form-item>
          <el-form-item label="引擎 engine">
            <el-select v-model="form.engine" :disabled="editingId !== null">
              <el-option label="local（本地规则库）" value="local" />
            </el-select>
            <p class="form-hint">{{ adminContractVersion }} 仅支持 local，外部引擎适配位预留。</p>
          </el-form-item>
        </div>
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
        <el-form-item label="说明 description">
          <el-input
            v-model="form.description"
            type="textarea"
            :rows="2"
            maxlength="500"
            show-word-limit
            placeholder="规则说明（可选）"
          />
        </el-form-item>
        <p v-if="editingRule" class="form-hint">当前版本 v{{ editingRule.version }}；任何有效更新将 version+1。</p>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="handleSubmit">保存</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="detailVisible" title="合规规则详情" width="640px" destroy-on-close>
      <div v-loading="detailLoading">
        <template v-if="detailRule">
          <el-descriptions :column="2" border size="small">
            <el-descriptions-item label="rule_id">{{ detailRule.rule_id }}</el-descriptions-item>
            <el-descriptions-item label="code">
              <span class="mono">{{ detailRule.code }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="名称">{{ detailRule.name }}</el-descriptions-item>
            <el-descriptions-item label="级别">
              <el-tag :type="COMPLIANCE_SEVERITY_TAG[detailRule.severity]" size="small" effect="light">
                {{ optionLabel(COMPLIANCE_SEVERITY_OPTIONS, detailRule.severity) }}
              </el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="类型">
              {{ optionLabel(COMPLIANCE_RULE_TYPE_OPTIONS, detailRule.rule_type) }}
            </el-descriptions-item>
            <el-descriptions-item label="适用内容">
              {{ optionLabel(COMPLIANCE_APPLIES_TO_OPTIONS, detailRule.applies_to) }}
            </el-descriptions-item>
            <el-descriptions-item label="匹配字段">
              {{ optionLabel(COMPLIANCE_MATCH_FIELD_OPTIONS, detailRule.match_field) }}
            </el-descriptions-item>
            <el-descriptions-item label="渠道 / 引擎">
              <span class="mono">{{ detailRule.channel }} / {{ detailRule.engine }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="状态">
              {{ detailRule.status === 'disabled' ? '停用' : '启用' }}
            </el-descriptions-item>
            <el-descriptions-item label="版本">v{{ detailRule.version }}</el-descriptions-item>
            <el-descriptions-item label="创建人">
              {{ detailRule.created_by ?? '系统' }}
            </el-descriptions-item>
            <el-descriptions-item label="更新人">
              {{ detailRule.updated_by ?? '—' }}
            </el-descriptions-item>
            <el-descriptions-item label="创建时间">
              {{ formatDateTime(detailRule.created_at) }}
            </el-descriptions-item>
            <el-descriptions-item label="更新时间">
              {{ formatDateTime(detailRule.updated_at) }}
            </el-descriptions-item>
            <el-descriptions-item label="pattern" :span="2">
              <span class="mono">{{ detailRule.pattern || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="params" :span="2">
              <pre class="json-block">{{ detailRule.params ? JSON.stringify(detailRule.params, null, 2) : '—' }}</pre>
            </el-descriptions-item>
            <el-descriptions-item label="说明" :span="2">{{ detailRule.description || '—' }}</el-descriptions-item>
          </el-descriptions>
        </template>
      </div>
    </el-dialog>
  </section>
</template>

<style scoped>
.keyword-input {
  width: 220px;
}

.filter-select {
  width: 140px;
}

.rule-name {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}

.json-block {
  margin: 0;
  font-family: var(--mono);
  font-size: var(--font-size-xs);
  white-space: pre-wrap;
  word-break: break-all;
}
</style>
