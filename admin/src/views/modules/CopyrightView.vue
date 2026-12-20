<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import {
  confirmTakedownRequest,
  createTakedownRequest,
  getTakedownRequest,
  listTakedownRequests,
  rejectTakedownRequest,
  restoreTakedownRequest,
  tempTakedownRequest,
} from '@/api/copyright'
import UiEmpty from '@/components/UiEmpty.vue'
import { useUserStore } from '@/stores'
import type {
  TakedownClaimType,
  TakedownRequest,
  TakedownRequestCreateRequest,
  TakedownRequestStatus,
} from '@/types'
import { apiErrorText, extractFieldErrors, fieldErrorText } from '@/utils/errors'
import { formatDateTime } from '@/utils/format'

const userStore = useUserStore()
const canManage = computed(() => userStore.hasPermission('resource.takedown'))

const CLAIM_TYPE_OPTIONS: { value: TakedownClaimType; label: string }[] = [
  { value: 'copyright', label: '著作权' },
  { value: 'trademark', label: '商标权' },
  { value: 'portrait', label: '肖像权' },
  { value: 'other', label: '其他' },
]

const STATUS_OPTIONS: { value: TakedownRequestStatus; label: string; tag: 'info' | 'warning' | 'success' | 'danger' | 'primary' }[] = [
  { value: 'pending', label: '待处理', tag: 'warning' },
  { value: 'temp_takedown', label: '临时下架', tag: 'primary' },
  { value: 'confirmed', label: '确认下架', tag: 'danger' },
  { value: 'rejected', label: '已驳回', tag: 'info' },
  { value: 'restored', label: '申诉恢复', tag: 'success' },
]

function statusMeta(status: TakedownRequestStatus) {
  return STATUS_OPTIONS.find((item) => item.value === status) ?? { value: status, label: status, tag: 'info' as const }
}

function claimLabel(type: TakedownClaimType): string {
  return CLAIM_TYPE_OPTIONS.find((item) => item.value === type)?.label ?? type
}

const loading = ref(false)
const listError = ref('')
const list = ref<TakedownRequest[]>([])
const total = ref(0)
const filters = reactive({
  status: '' as TakedownRequestStatus | '',
  claimType: '' as TakedownClaimType | '',
  resourceId: '',
  sort: 'created_at:desc',
  page: 1,
  pageSize: 20,
})

const sortOptions = [
  { value: 'created_at:desc', label: '最新投诉' },
  { value: 'created_at:asc', label: '最早投诉' },
  { value: 'sla_deadline_at:asc', label: 'SLA 最早到期' },
  { value: 'request_id:desc', label: '工单 ID 倒序' },
]

async function fetchList(): Promise<void> {
  loading.value = true
  listError.value = ''
  try {
    const resourceIdText = filters.resourceId.trim()
    if (resourceIdText && !/^\d+$/.test(resourceIdText)) {
      ElMessage.warning('资源 ID 必须为正整数')
      loading.value = false
      return
    }
    const data = await listTakedownRequests({
      page: filters.page,
      page_size: filters.pageSize,
      sort: filters.sort,
      status: filters.status || undefined,
      claim_type: filters.claimType || undefined,
      resource_id: resourceIdText ? Number(resourceIdText) : undefined,
    })
    list.value = data.list
    total.value = data.total
  } catch (error) {
    list.value = []
    total.value = 0
    listError.value = apiErrorText(error, '加载版权投诉工单失败')
  } finally {
    loading.value = false
  }
}

function applyFilters(): void {
  if (filters.resourceId.trim() && !/^\d+$/.test(filters.resourceId.trim())) {
    ElMessage.warning('资源 ID 必须为正整数')
    return
  }
  filters.page = 1
  void fetchList()
}

function resetFilters(): void {
  filters.status = ''
  filters.claimType = ''
  filters.resourceId = ''
  filters.sort = 'created_at:desc'
  filters.page = 1
  void fetchList()
}

function slaText(row: TakedownRequest): string {
  return formatDateTime(row.sla_deadline_at)
}

function isOverdue(row: TakedownRequest): boolean {
  if (row.status !== 'pending') return false
  const deadline = Date.parse(row.sla_deadline_at)
  return Number.isFinite(deadline) && deadline < Date.now()
}

/* ===================== 详情与动作 ===================== */

const detailVisible = ref(false)
const detailLoading = ref(false)
const detailError = ref('')
const detail = ref<TakedownRequest | null>(null)
const acting = ref(false)

async function openDetail(requestId: number): Promise<void> {
  detailVisible.value = true
  detailLoading.value = true
  detailError.value = ''
  detail.value = null
  try {
    detail.value = await getTakedownRequest(requestId)
  } catch (error) {
    detailError.value = apiErrorText(error, '加载投诉工单详情失败')
  } finally {
    detailLoading.value = false
  }
}

async function promptOptionalNote(title: string, message: string, confirmText: string): Promise<string | null> {
  try {
    const result = await ElMessageBox.prompt(message, title, {
      confirmButtonText: confirmText,
      cancelButtonText: '取消',
      inputType: 'textarea',
      inputPlaceholder: '处理说明（可选，最多 255 字）',
      inputValidator: (value: string) => (value.trim().length > 255 ? '处理说明不能超过 255 字' : true),
    })
    return result.value.trim()
  } catch {
    // 用户取消或关闭输入框，返回 null 由调用方终止操作
    return null
  }
}

async function promptRequiredReason(title: string, message: string, confirmText: string): Promise<string | null> {
  try {
    const result = await ElMessageBox.prompt(message, title, {
      confirmButtonText: confirmText,
      cancelButtonText: '取消',
      inputType: 'textarea',
      inputPlaceholder: '必填，最多 255 字',
      inputValidator: (value: string) => {
        const text = value.trim()
        if (!text) return '原因必填'
        if (text.length > 255) return '原因不能超过 255 字'
        return true
      },
    })
    return result.value.trim()
  } catch {
    // 用户取消或关闭输入框，返回 null 由调用方终止操作
    return null
  }
}

async function afterAction(updated: TakedownRequest, successText: string): Promise<void> {
  ElMessage.success(successText)
  if (detailVisible.value) detail.value = updated
  await fetchList()
}

async function handleTempTakedown(row: TakedownRequest): Promise<void> {
  const note = await promptOptionalNote(
    '临时下架确认',
    `确认对工单 ${row.complaint_no} 执行临时下架？资源 ${row.resource_id} 将置为 takedown_pending 并清空通道可见性（不撤销已购权益）。`,
    '确认临时下架',
  )
  if (note === null) return
  acting.value = true
  try {
    const updated = await tempTakedownRequest(row.request_id, { confirm: true, note: note || undefined })
    await afterAction(updated, '已临时下架')
  } catch (error) {
    ElMessage.error(apiErrorText(error, '临时下架失败'))
  } finally {
    acting.value = false
  }
}

async function handleConfirmTakedown(row: TakedownRequest): Promise<void> {
  const note = await promptOptionalNote(
    '确认侵权下架',
    `确认对工单 ${row.complaint_no} 执行确认下架？资源 ${row.resource_id} 将置为 takedown，并撤销该资源全部有效权益（已购用户退款/补偿需人工处理）。`,
    '确认下架',
  )
  if (note === null) return
  acting.value = true
  try {
    const updated = await confirmTakedownRequest(row.request_id, { confirm: true, note: note || undefined })
    await afterAction(updated, '已确认下架')
  } catch (error) {
    ElMessage.error(apiErrorText(error, '确认下架失败'))
  } finally {
    acting.value = false
  }
}

async function handleReject(row: TakedownRequest): Promise<void> {
  const reason = await promptRequiredReason('驳回版权投诉', '请输入驳回原因（必填）', '确认驳回')
  if (reason === null) return
  acting.value = true
  try {
    const updated = await rejectTakedownRequest(row.request_id, { confirm: true, reason })
    await afterAction(updated, '已驳回')
  } catch (error) {
    ElMessage.error(apiErrorText(error, '驳回失败'))
  } finally {
    acting.value = false
  }
}

async function handleRestore(row: TakedownRequest): Promise<void> {
  const reason = await promptRequiredReason(
    '申诉恢复',
    '请输入恢复原因（必填）；资源将从 takedown_pending 恢复为 published 并恢复原通道可见性。',
    '确认恢复',
  )
  if (reason === null) return
  acting.value = true
  try {
    const updated = await restoreTakedownRequest(row.request_id, { confirm: true, reason })
    await afterAction(updated, '已申诉恢复')
  } catch (error) {
    ElMessage.error(apiErrorText(error, '申诉恢复失败'))
  } finally {
    acting.value = false
  }
}

/* ===================== 新建投诉工单 ===================== */

const createVisible = ref(false)
const creating = ref(false)
const createErrors = ref<Record<string, string>>({})
const createForm = reactive({
  resourceId: '',
  complainantName: '',
  complainantContact: '',
  claimType: 'copyright' as TakedownClaimType,
  reason: '',
  evidenceText: '',
})

function openCreate(): void {
  createForm.resourceId = ''
  createForm.complainantName = ''
  createForm.complainantContact = ''
  createForm.claimType = 'copyright'
  createForm.reason = ''
  createForm.evidenceText = ''
  createErrors.value = {}
  createVisible.value = true
}

function validateCreate(): TakedownRequestCreateRequest | null {
  const errors: Record<string, string> = {}
  if (!/^\d+$/.test(createForm.resourceId.trim()) || Number(createForm.resourceId) < 1) {
    errors.resourceId = '资源 ID 必须为正整数'
  }
  if (!createForm.complainantName.trim() || createForm.complainantName.trim().length > 100) {
    errors.complainantName = '投诉人姓名/名称必填，最多 100 字'
  }
  const contact = createForm.complainantContact.trim()
  if (contact.length < 3 || contact.length > 128) {
    errors.complainantContact = '联系方式 3–128 字（仅服务端存储与脱敏展示）'
  }
  if (!createForm.reason.trim() || createForm.reason.trim().length > 2000) {
    errors.reason = '投诉理由必填，最多 2000 字'
  }
  const urls = createForm.evidenceText
    .split('\n')
    .map((line) => line.trim())
    .filter(Boolean)
  if (urls.length > 10) {
    errors.evidenceText = '证据链接最多 10 条'
  } else if (urls.some((url) => url.length > 512)) {
    errors.evidenceText = '单条证据链接不能超过 512 字符'
  }
  createErrors.value = errors
  if (Object.keys(errors).length > 0) return null
  return {
    resource_id: Number(createForm.resourceId),
    complainant_name: createForm.complainantName.trim(),
    complainant_contact: contact,
    claim_type: createForm.claimType,
    reason: createForm.reason.trim(),
    evidence_urls: urls.length > 0 ? urls : undefined,
  }
}

async function submitCreate(): Promise<void> {
  const payload = validateCreate()
  if (!payload) return
  creating.value = true
  try {
    await createTakedownRequest(payload)
    ElMessage.success('投诉工单已创建（48h SLA 开始计时）')
    createVisible.value = false
    filters.page = 1
    await fetchList()
  } catch (error) {
    const fieldErrors = extractFieldErrors(error)
    const mapped: Record<string, string> = {}
    const fields: [string, string][] = [
      ['resource_id', 'resourceId'],
      ['complainant_name', 'complainantName'],
      ['complainant_contact', 'complainantContact'],
      ['reason', 'reason'],
      ['evidence_urls', 'evidenceText'],
    ]
    for (const [apiField, formField] of fields) {
      const text = fieldErrorText(fieldErrors, apiField)
      if (text) mapped[formField] = text
    }
    createErrors.value = mapped
    ElMessage.error(apiErrorText(error, '创建投诉工单失败'))
  } finally {
    creating.value = false
  }
}

onMounted(() => {
  if (canManage.value) void fetchList()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>版权</h1>
        <p class="sub">版权投诉工单（48h SLA 展示，人工临时下架 / 确认下架 / 驳回 / 恢复）；授权登记与到期提醒暂未接入契约</p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" @click="fetchList">刷新</el-button>
        <el-button v-if="canManage" type="primary" :icon="Plus" @click="openCreate">新建投诉工单</el-button>
      </div>
    </header>

    <div v-if="!canManage" class="card">
      <UiEmpty description="当前账号无版权投诉处理权限（resource.takedown）" />
    </div>

    <template v-else>
      <el-alert
        type="info"
        :closable="false"
        show-icon
        title="48 小时 SLA 截止时间随工单展示；自动提醒与自动下架尚未实现（P3-06a），超期工单需人工处理。所有写操作均需二次确认并写入审计。"
      />

      <div class="card">
        <div class="toolbar">
          <span class="filter-label">状态</span>
          <el-select v-model="filters.status" placeholder="全部" clearable style="width: 130px" @change="applyFilters">
            <el-option v-for="item in STATUS_OPTIONS" :key="item.value" :value="item.value" :label="item.label" />
          </el-select>
          <span class="filter-label">投诉类型</span>
          <el-select v-model="filters.claimType" placeholder="全部" clearable style="width: 120px" @change="applyFilters">
            <el-option v-for="item in CLAIM_TYPE_OPTIONS" :key="item.value" :value="item.value" :label="item.label" />
          </el-select>
          <span class="filter-label">资源 ID</span>
          <el-input v-model="filters.resourceId" placeholder="精确匹配" clearable style="width: 120px" @keyup.enter="applyFilters" />
          <span class="filter-label">排序</span>
          <el-select v-model="filters.sort" style="width: 150px" @change="applyFilters">
            <el-option v-for="item in sortOptions" :key="item.value" :value="item.value" :label="item.label" />
          </el-select>
          <el-button type="primary" :icon="Search" @click="applyFilters">查询</el-button>
          <el-button @click="resetFilters">重置</el-button>
        </div>

        <el-table v-loading="loading" :data="list" row-key="request_id" empty-text="暂无版权投诉工单">
          <el-table-column prop="complaint_no" label="工单号" min-width="160">
            <template #default="{ row }"><span class="mono">{{ row.complaint_no }}</span></template>
          </el-table-column>
          <el-table-column label="被投诉资源" min-width="180">
            <template #default="{ row }">
              <span class="mono">#{{ row.resource_id }}</span>
              <span v-if="row.resource_title" class="muted"> · {{ row.resource_title }}</span>
            </template>
          </el-table-column>
          <el-table-column prop="complainant_name" label="投诉人" min-width="110" />
          <el-table-column prop="complainant_contact_masked" label="联系方式（脱敏）" min-width="130" />
          <el-table-column label="类型" width="90">
            <template #default="{ row }">{{ claimLabel(row.claim_type) }}</template>
          </el-table-column>
          <el-table-column label="状态" width="100">
            <template #default="{ row }">
              <el-tag :type="statusMeta(row.status).tag" size="small" effect="light">{{ statusMeta(row.status).label }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="48h SLA 截止" width="180">
            <template #default="{ row }">
              <span :class="{ 'overdue-text': isOverdue(row) }">{{ slaText(row) }}</span>
              <el-tag v-if="isOverdue(row)" type="danger" size="small" effect="plain" class="overdue-tag">已超期</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="创建时间" width="150">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </el-table-column>
          <el-table-column label="操作" width="230" fixed="right">
            <template #default="{ row }">
              <div class="table-actions">
                <el-button link type="primary" size="small" @click="openDetail(row.request_id)">详情</el-button>
                <el-button v-if="row.status === 'pending'" link type="warning" size="small" :disabled="acting" @click="handleTempTakedown(row)">临时下架</el-button>
                <el-button v-if="row.status === 'pending'" link type="danger" size="small" :disabled="acting" @click="handleReject(row)">驳回</el-button>
                <el-button v-if="row.status === 'temp_takedown'" link type="danger" size="small" :disabled="acting" @click="handleConfirmTakedown(row)">确认下架</el-button>
                <el-button v-if="row.status === 'temp_takedown'" link type="success" size="small" :disabled="acting" @click="handleRestore(row)">申诉恢复</el-button>
              </div>
            </template>
          </el-table-column>
        </el-table>

        <div v-if="listError" class="error-line">
          <span>{{ listError }}</span>
          <el-button size="small" @click="fetchList">重试</el-button>
        </div>
        <div class="pager">
          <span>共 {{ total }} 条</span>
          <el-pagination
            v-model:current-page="filters.page"
            v-model:page-size="filters.pageSize"
            :total="total"
            :page-sizes="[10, 20, 50]"
            layout="sizes, prev, pager, next"
            @current-change="fetchList"
            @size-change="applyFilters"
          />
        </div>
      </div>
    </template>

    <!-- 详情抽屉 -->
    <el-drawer v-model="detailVisible" title="版权投诉工单详情" size="520px">
      <div v-if="detailLoading" class="drawer-state">加载中…</div>
      <div v-else-if="detailError" class="drawer-state error-line">
        <span>{{ detailError }}</span>
      </div>
      <div v-else-if="detail" class="detail">
        <div class="detail-head">
          <div>
            <b class="mono">{{ detail.complaint_no }}</b>
            <el-tag :type="statusMeta(detail.status).tag" size="small" effect="light" class="detail-tag">
              {{ statusMeta(detail.status).label }}
            </el-tag>
          </div>
          <div class="detail-actions">
            <el-button v-if="detail.status === 'pending'" size="small" type="warning" :loading="acting" @click="handleTempTakedown(detail)">临时下架</el-button>
            <el-button v-if="detail.status === 'pending'" size="small" type="danger" :loading="acting" @click="handleReject(detail)">驳回</el-button>
            <el-button v-if="detail.status === 'temp_takedown'" size="small" type="danger" :loading="acting" @click="handleConfirmTakedown(detail)">确认下架</el-button>
            <el-button v-if="detail.status === 'temp_takedown'" size="small" type="success" :loading="acting" @click="handleRestore(detail)">申诉恢复</el-button>
          </div>
        </div>

        <el-descriptions :column="2" border size="small">
          <el-descriptions-item label="工单 ID"><span class="mono">{{ detail.request_id }}</span></el-descriptions-item>
          <el-descriptions-item label="被投诉资源">
            <span class="mono">#{{ detail.resource_id }}</span>
            {{ detail.resource_title ? ` · ${detail.resource_title}` : '' }}
          </el-descriptions-item>
          <el-descriptions-item label="投诉人">{{ detail.complainant_name }}</el-descriptions-item>
          <el-descriptions-item label="联系方式">{{ detail.complainant_contact_masked }}</el-descriptions-item>
          <el-descriptions-item label="投诉类型">{{ claimLabel(detail.claim_type) }}</el-descriptions-item>
          <el-descriptions-item label="SLA 截止">{{ slaText(detail) }}</el-descriptions-item>
          <el-descriptions-item label="投诉理由" :span="2">{{ detail.reason }}</el-descriptions-item>
          <el-descriptions-item label="证据链接" :span="2">
            <template v-if="detail.evidence_urls && detail.evidence_urls.length > 0">
              <!-- 接口仅返回 URL 字符串数组，无稳定主键且可能重复；详情只读展示不重排，保留 index -->
              <div v-for="(url, index) in detail.evidence_urls" :key="index" class="evidence-url">{{ url }}</div>
            </template>
            <template v-else>—</template>
          </el-descriptions-item>
          <el-descriptions-item label="处理说明" :span="2">{{ detail.resolution_note || '—' }}</el-descriptions-item>
          <el-descriptions-item label="创建时间">{{ formatDateTime(detail.created_at) }}</el-descriptions-item>
          <el-descriptions-item label="更新时间">{{ formatDateTime(detail.updated_at) }}</el-descriptions-item>
          <el-descriptions-item label="临时下架时间">{{ formatDateTime(detail.temp_takedown_at) }}</el-descriptions-item>
          <el-descriptions-item label="确认下架时间">{{ formatDateTime(detail.confirmed_at) }}</el-descriptions-item>
          <el-descriptions-item label="驳回时间">{{ formatDateTime(detail.rejected_at) }}</el-descriptions-item>
          <el-descriptions-item label="恢复时间">{{ formatDateTime(detail.restored_at) }}</el-descriptions-item>
        </el-descriptions>
      </div>
    </el-drawer>

    <!-- 新建工单对话框 -->
    <el-dialog v-model="createVisible" title="新建版权投诉工单" width="560px" :close-on-click-modal="false">
      <el-form label-position="top">
        <div class="form-grid">
          <el-form-item label="资源 ID（必填）" :error="createErrors.resourceId">
            <el-input v-model="createForm.resourceId" placeholder="正整数" />
          </el-form-item>
          <el-form-item label="投诉类型（必填）">
            <el-select v-model="createForm.claimType" style="width: 100%">
              <el-option v-for="item in CLAIM_TYPE_OPTIONS" :key="item.value" :value="item.value" :label="item.label" />
            </el-select>
          </el-form-item>
          <el-form-item label="投诉人姓名/名称（必填）" :error="createErrors.complainantName">
            <el-input v-model="createForm.complainantName" maxlength="100" />
          </el-form-item>
          <el-form-item label="联系方式（必填，仅脱敏展示）" :error="createErrors.complainantContact">
            <el-input v-model="createForm.complainantContact" maxlength="128" />
          </el-form-item>
        </div>
        <el-form-item label="投诉理由（必填）" :error="createErrors.reason">
          <el-input v-model="createForm.reason" type="textarea" :rows="3" maxlength="2000" show-word-limit />
        </el-form-item>
        <el-form-item label="证据链接（可选，每行一条，最多 10 条）" :error="createErrors.evidenceText">
          <el-input v-model="createForm.evidenceText" type="textarea" :rows="2" placeholder="https://..." />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="createVisible = false">取消</el-button>
        <el-button type="primary" :loading="creating" @click="submitCreate">创建工单</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.error-line {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  padding: 12px;
  color: var(--red);
  font-size: var(--font-size-sm);
}

.drawer-state {
  padding: 24px;
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
}

.detail {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.detail-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
}

.detail-head b {
  font-size: var(--font-size-section);
  color: var(--text);
}

.detail-tag {
  margin-left: 8px;
}

.detail-actions {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
}

.evidence-url {
  line-height: 1.6;
  word-break: break-all;
}

.overdue-text {
  color: var(--red);
  font-weight: var(--font-weight-semibold);
}

.overdue-tag {
  margin-left: 6px;
}
</style>