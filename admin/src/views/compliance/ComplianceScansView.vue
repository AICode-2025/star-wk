<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Refresh, Search } from '@element-plus/icons-vue'
import {
  createComplianceRescan,
  createComplianceScan,
  getComplianceScan,
  listComplianceScans,
} from '@/api/compliance'
import ComplianceHitsTable from '@/components/ComplianceHitsTable.vue'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  ComplianceChannel,
  ComplianceRescanData,
  ComplianceScanDetail,
  ComplianceScanListQuery,
  ComplianceScanResult,
  ComplianceScanTriggerType,
  ComplianceTargetType,
} from '@/types'
import {
  COMPLIANCE_CHANNEL_OPTIONS,
  COMPLIANCE_SCAN_RESULT_OPTIONS,
  COMPLIANCE_SCAN_RESULT_TAG,
  COMPLIANCE_SCAN_TRIGGER_OPTIONS,
  COMPLIANCE_TARGET_TYPE_OPTIONS,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const filters = reactive({
  targetType: '' as ComplianceTargetType | '',
  targetId: '',
  result: '' as ComplianceScanResult | '',
  triggerType: '' as ComplianceScanTriggerType | '',
  channel: '' as ComplianceChannel | '',
  page: 1,
  pageSize: 20,
})

const canManage = computed(() => userStore.hasPermission('compliance.manage'))

const {
  loading,
  error,
  list: scans,
  total,
  tableEmptyText,
  load: loadScans,
  retry: retryList,
} = useListState(
  (query: ComplianceScanListQuery) => listComplianceScans(query),
  { emptyText: '暂无扫描记录', errorFallback: '加载合规扫描失败' },
)

function buildQuery(page = filters.page): ComplianceScanListQuery | null {
  const targetIdText = filters.targetId.trim()
  if (targetIdText && !/^\d+$/.test(targetIdText)) {
    ElMessage.warning('目标 ID 必须为数字')
    return null
  }
  return {
    page,
    page_size: filters.pageSize,
    target_type: filters.targetType || undefined,
    target_id: targetIdText ? Number(targetIdText) : undefined,
    result: filters.result || undefined,
    trigger_type: filters.triggerType || undefined,
    channel: filters.channel || undefined,
  }
}

function fetchList(): Promise<void> {
  const query = buildQuery()
  if (!query) return Promise.resolve()
  return loadScans(query)
}

function applyFilters(): void {
  const query = buildQuery(1)
  if (!query) return
  filters.page = 1
  void loadScans(query)
}

function resetFilters(): void {
  filters.targetType = ''
  filters.targetId = ''
  filters.result = ''
  filters.triggerType = ''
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

// 详情（含命中明细）
const detailVisible = ref(false)
const detailLoading = ref(false)
const detail = ref<ComplianceScanDetail | null>(null)

async function openDetail(scanId: number): Promise<void> {
  detailVisible.value = true
  detailLoading.value = true
  detail.value = null
  try {
    detail.value = await getComplianceScan(scanId)
  } catch {
    // 详情加载失败提示由请求层统一处理，关闭弹窗
    detailVisible.value = false
  } finally {
    detailLoading.value = false
  }
}

// 手动扫描
const scanVisible = ref(false)
const scanSubmitting = ref(false)
const scanForm = reactive({
  targetType: 'resource' as ComplianceTargetType,
  targetId: '',
  channel: 'mp' as ComplianceChannel,
})

function openManualScan(): void {
  scanForm.targetType = 'resource'
  scanForm.targetId = ''
  scanForm.channel = 'mp'
  scanVisible.value = true
}

async function submitManualScan(): Promise<void> {
  if (scanSubmitting.value || !canManage.value) return
  const targetIdText = scanForm.targetId.trim()
  if (!/^\d+$/.test(targetIdText) || Number(targetIdText) < 1) {
    ElMessage.warning('请输入有效的目标 ID（正整数）')
    return
  }
  scanSubmitting.value = true
  try {
    const result = await createComplianceScan({
      target_type: scanForm.targetType,
      target_id: Number(targetIdText),
      channel: scanForm.channel,
    })
    scanVisible.value = false
    ElMessage.success(`扫描完成：${result.result}（hard ${result.hard_hit_count} / warn ${result.warn_hit_count}）`)
    await fetchList()
    detail.value = result
    detailVisible.value = true
  } catch {
    // 错误提示由请求层统一处理
  } finally {
    scanSubmitting.value = false
  }
}

// 重扫
const rescanVisible = ref(false)
const rescanSubmitting = ref(false)
const rescanTargetTypes = ref<ComplianceTargetType[]>(['resource', 'article'])
const rescanChannel = ref<ComplianceChannel>('mp')
const rescanResult = ref<ComplianceRescanData | null>(null)

function openRescan(): void {
  rescanTargetTypes.value = ['resource', 'article']
  rescanChannel.value = 'mp'
  rescanVisible.value = true
}

async function submitRescan(): Promise<void> {
  if (rescanSubmitting.value || !canManage.value) return
  try {
    await ElMessageBox.confirm(
      '将对已发布资源/资讯按当前启用规则触发异步重扫（job_type=compliance_rescan）；重扫仅刷新合规状态，不自动下架已发布内容。确认继续？',
      '触发合规重扫',
      { confirmButtonText: '确认重扫', cancelButtonText: '取消', type: 'warning' },
    )
  } catch {
    // 用户取消确认，直接返回
    return
  }
  rescanSubmitting.value = true
  try {
    const data = await createComplianceRescan({
      target_types: rescanTargetTypes.value.length ? [...rescanTargetTypes.value] : undefined,
      channel: rescanChannel.value,
      confirm: true,
    })
    rescanResult.value = data
    rescanVisible.value = false
    ElMessage.success(`已创建重扫任务 #${data.job_id}（${data.status}）`)
  } catch {
    // 错误提示由请求层统一处理
  } finally {
    rescanSubmitting.value = false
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
        <h1>合规扫描</h1>
        <p class="sub">
          扫描记录（compliance_scan）与命中详情（compliance_hit）；支持手动扫描与规则更新后重扫；共 {{ total }} 条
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
        <el-button v-if="canManage" @click="openRescan">触发重扫</el-button>
        <el-button v-if="canManage" type="primary" @click="openManualScan">手动扫描</el-button>
      </div>
    </header>

    <el-alert
      v-if="rescanResult"
      class="rescan-alert"
      type="success"
      show-icon
      :closable="true"
      :title="`已创建重扫任务 #${rescanResult.job_id}（job_type=${rescanResult.job_type}，status=${rescanResult.status}）`"
      @close="rescanResult = null"
    />

    <div class="card">
      <div class="toolbar">
        <el-select v-model="filters.targetType" class="filter-select" placeholder="目标类型" clearable @change="applyFilters">
          <el-option
            v-for="item in COMPLIANCE_TARGET_TYPE_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-input
          v-model="filters.targetId"
          class="id-input"
          placeholder="目标 ID"
          clearable
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <el-select v-model="filters.result" class="filter-select" placeholder="扫描结果" clearable @change="applyFilters">
          <el-option
            v-for="item in COMPLIANCE_SCAN_RESULT_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="filters.triggerType" class="filter-select" placeholder="触发来源" clearable @change="applyFilters">
          <el-option
            v-for="item in COMPLIANCE_SCAN_TRIGGER_OPTIONS"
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
        <el-button type="primary" :icon="Search" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table v-loading="loading" :data="scans" row-key="scan_id" :empty-text="tableEmptyText">
        <el-table-column label="扫描 ID" width="90">
          <template #default="{ row }">
            <span class="mono">{{ row.scan_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="目标" min-width="140">
          <template #default="{ row }">
            {{ optionLabel(COMPLIANCE_TARGET_TYPE_OPTIONS, row.target_type) }} #{{ row.target_id }}
          </template>
        </el-table-column>
        <el-table-column label="渠道" width="80">
          <template #default="{ row }">
            <span class="mono">{{ row.channel }}</span>
          </template>
        </el-table-column>
        <el-table-column label="触发来源" width="130">
          <template #default="{ row }">{{ optionLabel(COMPLIANCE_SCAN_TRIGGER_OPTIONS, row.trigger_type) }}</template>
        </el-table-column>
        <el-table-column label="结果" width="100">
          <template #default="{ row }">
            <el-tag :type="COMPLIANCE_SCAN_RESULT_TAG[row.result as ComplianceScanResult]" size="small" effect="light">
              {{ optionLabel(COMPLIANCE_SCAN_RESULT_OPTIONS, row.result) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="命中（hard/warn）" width="140">
          <template #default="{ row }">
            <span class="mono">{{ row.hard_hit_count }} / {{ row.warn_hit_count }}</span>
          </template>
        </el-table-column>
        <el-table-column label="规则版本" width="90">
          <template #default="{ row }">
            <span class="mono">v{{ row.rule_version }}</span>
          </template>
        </el-table-column>
        <el-table-column label="引擎" width="80">
          <template #default="{ row }">
            <span class="mono muted">{{ row.engine }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作人" width="90">
          <template #default="{ row }">
            <span class="mono muted">{{ row.operator_id || '系统' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="扫描时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.scanned_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="90" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="openDetail(row.scan_id)">详情</el-button>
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

    <el-dialog v-model="detailVisible" title="合规扫描详情" width="880px" destroy-on-close>
      <div v-loading="detailLoading" class="detail-body">
        <template v-if="detail">
          <el-descriptions :column="3" border size="small">
            <el-descriptions-item label="scan_id">{{ detail.scan_id }}</el-descriptions-item>
            <el-descriptions-item label="目标">
              {{ optionLabel(COMPLIANCE_TARGET_TYPE_OPTIONS, detail.target_type) }} #{{ detail.target_id }}
            </el-descriptions-item>
            <el-descriptions-item label="渠道">{{ detail.channel }}</el-descriptions-item>
            <el-descriptions-item label="触发来源">
              {{ optionLabel(COMPLIANCE_SCAN_TRIGGER_OPTIONS, detail.trigger_type) }}
            </el-descriptions-item>
            <el-descriptions-item label="结果">
              <el-tag :type="COMPLIANCE_SCAN_RESULT_TAG[detail.result]" size="small" effect="light">
                {{ optionLabel(COMPLIANCE_SCAN_RESULT_OPTIONS, detail.result) }}
              </el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="命中计数">
              hard {{ detail.hard_hit_count }} / warn {{ detail.warn_hit_count }}
            </el-descriptions-item>
            <el-descriptions-item label="引擎 / 规则版本">
              {{ detail.engine }} / v{{ detail.rule_version }}
            </el-descriptions-item>
            <el-descriptions-item label="操作人">{{ detail.operator_id || '系统' }}</el-descriptions-item>
            <el-descriptions-item label="扫描时间">{{ formatDateTime(detail.scanned_at) }}</el-descriptions-item>
          </el-descriptions>
          <h3 class="hits-title">命中明细（{{ detail.hits.length }} 条）</h3>
          <ComplianceHitsTable :hits="detail.hits" />
        </template>
      </div>
    </el-dialog>

    <el-dialog v-model="scanVisible" title="手动扫描内容合规" width="460px" destroy-on-close>
      <el-form label-position="top" @submit.prevent>
        <el-form-item label="目标类型" required>
          <el-select v-model="scanForm.targetType">
            <el-option
              v-for="item in COMPLIANCE_TARGET_TYPE_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="目标 ID" required>
          <el-input v-model="scanForm.targetId" placeholder="resource_id 或 article_id（正整数）" />
        </el-form-item>
        <el-form-item label="渠道">
          <el-select v-model="scanForm.channel">
            <el-option
              v-for="item in COMPLIANCE_CHANNEL_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </el-select>
        </el-form-item>
        <p class="form-hint">
          同步执行扫描并写入 compliance_scan/compliance_hit，刷新 content_compliance_state；不修改内容发布状态与渠道可见性。
        </p>
      </el-form>
      <template #footer>
        <el-button @click="scanVisible = false">取消</el-button>
        <el-button type="primary" :loading="scanSubmitting" @click="submitManualScan">开始扫描</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="rescanVisible" title="触发合规重扫" width="480px" destroy-on-close>
      <el-form label-position="top" @submit.prevent>
        <el-form-item label="目标类型（不选则默认全部）">
          <el-checkbox-group v-model="rescanTargetTypes">
            <el-checkbox
              v-for="item in COMPLIANCE_TARGET_TYPE_OPTIONS"
              :key="item.value"
              :value="item.value"
            >
              {{ item.label }}
            </el-checkbox>
          </el-checkbox-group>
        </el-form-item>
        <el-form-item label="渠道">
          <el-select v-model="rescanChannel">
            <el-option
              v-for="item in COMPLIANCE_CHANNEL_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </el-select>
        </el-form-item>
        <p class="form-hint">
          创建 job(job_type=compliance_rescan) 异步逐条重扫已发布内容；不自动下架已发布内容，仅刷新合规状态与扫描结果。
        </p>
      </el-form>
      <template #footer>
        <el-button @click="rescanVisible = false">取消</el-button>
        <el-button type="primary" :loading="rescanSubmitting" @click="submitRescan">确认重扫</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.filter-select {
  width: 140px;
}

.id-input {
  width: 110px;
}

.rescan-alert {
  margin: 0;
}

.detail-body {
  min-height: 120px;
}

.hits-title {
  margin: var(--space-5) 0 var(--space-3);
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}
</style>
