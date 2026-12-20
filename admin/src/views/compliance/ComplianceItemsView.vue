<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { Refresh, Search } from '@element-plus/icons-vue'
import {
  createComplianceOverride,
  getComplianceScan,
  listComplianceItems,
} from '@/api/compliance'
import ComplianceHitsTable from '@/components/ComplianceHitsTable.vue'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  ComplianceChannel,
  ComplianceScanDetail,
  ComplianceScanResult,
  ComplianceStateListQuery,
  ComplianceStatus,
  ComplianceTargetType,
  ContentComplianceState,
} from '@/types'
import {
  COMPLIANCE_CHANNEL_OPTIONS,
  COMPLIANCE_SCAN_RESULT_OPTIONS,
  COMPLIANCE_SCAN_RESULT_TAG,
  COMPLIANCE_SCAN_TRIGGER_OPTIONS,
  COMPLIANCE_STATUS_OPTIONS,
  COMPLIANCE_STATUS_TAG,
  COMPLIANCE_TARGET_TYPE_OPTIONS,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const filters = reactive({
  targetType: '' as ComplianceTargetType | '',
  status: '' as ComplianceStatus | '',
  channel: '' as ComplianceChannel | '',
  keyword: '',
  page: 1,
  pageSize: 20,
})

const canOverride = computed(() => userStore.hasPermission('compliance.override'))

const {
  loading,
  error,
  list: items,
  total,
  tableEmptyText,
  load: loadItems,
  retry: retryList,
} = useListState(
  (query: ComplianceStateListQuery) => listComplianceItems(query),
  { emptyText: '暂无合规状态记录', errorFallback: '加载合规状态失败' },
)

function buildQuery(page = filters.page): ComplianceStateListQuery {
  return {
    page,
    page_size: filters.pageSize,
    target_type: filters.targetType || undefined,
    status: filters.status || undefined,
    channel: filters.channel || undefined,
    keyword: filters.keyword.trim() || undefined,
  }
}

function fetchList(): Promise<void> {
  return loadItems(buildQuery())
}

function applyFilters(): void {
  const query = buildQuery(1)
  filters.page = 1
  void loadItems(query)
}

function resetFilters(): void {
  filters.targetType = ''
  filters.status = ''
  filters.channel = ''
  filters.keyword = ''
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

// 最近扫描详情
const detailVisible = ref(false)
const detailLoading = ref(false)
const detail = ref<ComplianceScanDetail | null>(null)

async function openScanDetail(scanId: number): Promise<void> {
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

// 超管灰区放行
const overrideVisible = ref(false)
const overrideSubmitting = ref(false)
const overrideTarget = ref<ContentComplianceState | null>(null)
const overrideForm = reactive({
  reason: '',
  confirmed: false,
})

function openOverride(row: ContentComplianceState): void {
  if (!canOverride.value || row.status !== 'warn') return
  overrideTarget.value = row
  overrideForm.reason = ''
  overrideForm.confirmed = false
  overrideVisible.value = true
}

async function submitOverride(): Promise<void> {
  if (overrideSubmitting.value || !overrideTarget.value || !canOverride.value) return
  const reason = overrideForm.reason.trim()
  if (reason.length < 4 || reason.length > 500) {
    ElMessage.warning('放行理由需为 4–500 字')
    return
  }
  if (!overrideForm.confirmed) {
    ElMessage.warning('请勾选确认已核对命中明细并承担放行责任')
    return
  }
  const target = overrideTarget.value
  overrideSubmitting.value = true
  try {
    const result = await createComplianceOverride({
      target_type: target.target_type,
      target_id: target.target_id,
      channel: target.channel,
      reason,
      latest_scan_id: target.latest_scan_id ?? undefined,
      confirm: true,
    })
    ElMessage.success(
      `已放行（status=${result.status}）；仅小程序渠道恢复可见，已写入审计，可重新发布`,
    )
    overrideVisible.value = false
    await fetchList()
  } catch {
    // 错误（如 409 状态冲突）提示由请求层统一处理
    await fetchList()
  } finally {
    overrideSubmitting.value = false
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
        <h1>合规状态</h1>
        <p class="sub">
          内容/渠道合规状态（content_compliance_state，D-027）；仅 warn 灰区可由超管带理由放行，hard 不可放行；共
          {{ total }} 条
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
        <el-button @click="goPath('/publish')">发布任务</el-button>
      </div>
    </header>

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
        <el-select v-model="filters.status" class="filter-select" placeholder="合规状态" clearable @change="applyFilters">
          <el-option
            v-for="item in COMPLIANCE_STATUS_OPTIONS"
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
        <el-input
          v-model="filters.keyword"
          class="keyword-input"
          placeholder="搜索标题 / 原因"
          clearable
          :prefix-icon="Search"
          @keyup.enter="applyFilters"
          @clear="applyFilters"
        />
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <ListErrorBar :message="error" :loading="loading" @retry="retryList" />

      <el-table v-loading="loading" :data="items" :empty-text="tableEmptyText">
        <el-table-column label="目标" min-width="140">
          <template #default="{ row }">
            {{ optionLabel(COMPLIANCE_TARGET_TYPE_OPTIONS, row.target_type) }} #{{ row.target_id }}
          </template>
        </el-table-column>
        <el-table-column label="渠道" width="70">
          <template #default="{ row }">
            <span class="mono">{{ row.channel }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="140">
          <template #default="{ row }">
            <el-tag :type="COMPLIANCE_STATUS_TAG[row.status as ComplianceStatus]" size="small" effect="light">
              {{ optionLabel(COMPLIANCE_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="原因" min-width="200">
          <template #default="{ row }">
            <span v-if="row.reason">{{ row.reason }}</span>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="命中" width="70">
          <template #default="{ row }">
            <span class="mono">{{ row.hit_count ?? 0 }}</span>
          </template>
        </el-table-column>
        <el-table-column label="规则版本" width="90">
          <template #default="{ row }">
            <span class="mono">{{ row.rule_version ? `v${row.rule_version}` : '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="最近扫描" width="100">
          <template #default="{ row }">
            <el-button
              v-if="row.latest_scan_id"
              link
              type="primary"
              size="small"
              @click="openScanDetail(row.latest_scan_id)"
            >
              #{{ row.latest_scan_id }}
            </el-button>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="放行信息" min-width="180">
          <template #default="{ row }">
            <template v-if="row.status === 'overridden'">
              <p class="override-meta">操作人 #{{ row.overridden_by ?? '—' }}</p>
              <p class="override-reason">{{ row.override_reason || '—' }}</p>
              <p class="override-meta">{{ formatDateTime(row.overridden_at) }}</p>
            </template>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="更新时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.updated_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="180" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button
                v-if="row.latest_scan_id"
                link
                type="primary"
                size="small"
                @click="openScanDetail(row.latest_scan_id)"
              >
                命中详情
              </el-button>
              <el-button
                v-if="row.status === 'warn' && canOverride"
                link
                type="warning"
                size="small"
                @click="openOverride(row)"
              >
                超管放行
              </el-button>
              <el-tooltip
                v-if="row.status === 'warn' && !canOverride"
                content="需要 compliance.override 权限（默认仅超管）"
                placement="top"
              >
                <span class="disabled-tip">无放行权限</span>
              </el-tooltip>
              <span v-if="row.status === 'block'" class="disabled-tip">hard 不可放行</span>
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

    <el-dialog v-model="detailVisible" title="最近扫描命中详情" width="880px" destroy-on-close>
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
              <el-tag :type="COMPLIANCE_SCAN_RESULT_TAG[detail.result as ComplianceScanResult]" size="small" effect="light">
                {{ optionLabel(COMPLIANCE_SCAN_RESULT_OPTIONS, detail.result) }}
              </el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="规则版本">v{{ detail.rule_version }}</el-descriptions-item>
          </el-descriptions>
          <h3 class="hits-title">命中明细（{{ detail.hits.length }} 条）</h3>
          <ComplianceHitsTable :hits="detail.hits" />
        </template>
      </div>
    </el-dialog>

    <el-dialog v-model="overrideVisible" title="超管灰区放行" width="540px" destroy-on-close>
      <template v-if="overrideTarget">
        <el-alert
          type="warning"
          :closable="false"
          show-icon
          :title="`目标：${optionLabel(COMPLIANCE_TARGET_TYPE_OPTIONS, overrideTarget.target_type)} #${overrideTarget.target_id}（${overrideTarget.channel}，当前状态 ${overrideTarget.status}）`"
        >
          <p class="override-hint">
            {{ overrideTarget.reason || '命中 warn 规则' }}（最近扫描 #{{ overrideTarget.latest_scan_id ?? '—' }}）
          </p>
        </el-alert>
        <el-form label-position="top" class="override-form" @submit.prevent>
          <el-form-item label="放行理由（必填，4–500 字）" required>
            <el-input
              v-model="overrideForm.reason"
              type="textarea"
              :rows="4"
              maxlength="500"
              show-word-limit
              placeholder="说明为何该内容可放行（将写入审计与状态记录）"
            />
          </el-form-item>
          <el-checkbox v-model="overrideForm.confirmed">
            我已核对命中明细，确认仅对小程序渠道灰区放行并承担相应责任
          </el-checkbox>
          <p class="form-hint">
            放行仅将 content_compliance_state 置为 overridden 并写审计；不自动重发，需回到资源/资讯页重新发布小程序渠道。
            hard 硬拦截不可放行。
          </p>
        </el-form>
      </template>
      <template #footer>
        <el-button @click="overrideVisible = false">取消</el-button>
        <el-button type="warning" :loading="overrideSubmitting" @click="submitOverride">确认放行</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.filter-select {
  width: 140px;
}

.keyword-input {
  width: 200px;
}

.override-meta {
  margin: 0;
  color: var(--text-muted);
  font-size: var(--font-size-xs);
}

.override-reason {
  margin: 2px 0;
  color: var(--text);
  font-size: var(--font-size-xs);
  word-break: break-all;
}

.disabled-tip {
  color: var(--text-muted);
  font-size: var(--font-size-xs);
}

.detail-body {
  min-height: 100px;
}

.hits-title {
  margin: var(--space-5) 0 var(--space-3);
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.override-hint {
  margin: 0;
  font-size: var(--font-size-xs);
  line-height: 1.6;
}

.override-form {
  margin-top: var(--space-4);
}
</style>
