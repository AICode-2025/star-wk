<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import {
  auditContentGeneration,
  createContentGeneration,
  getContentDistribution,
  getContentDocument,
  getContentGeneration,
  listContentDistributions,
  listContentDocuments,
  listContentGenerations,
} from '@/api/content'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useUserStore } from '@/stores'
import { useListState } from '@/composables/useListState'
import type {
  ContentAuditStatus,
  ContentDistributionChannel,
  ContentDistributionListQuery,
  ContentDistributionRecord,
  ContentDistributionStatus,
  ContentDocument,
  ContentGenerationAuditRequest,
  ContentGenerationListQuery,
  ContentGenerationProvider,
  ContentGenerationStatus,
  ContentGenerationTask,
} from '@/types'
import {
  CONTENT_AUDIT_STATUS_OPTIONS,
  CONTENT_AUDIT_STATUS_TAG,
  CONTENT_DISTRIBUTION_CHANNEL_OPTIONS,
  CONTENT_DISTRIBUTION_STATUS_OPTIONS,
  CONTENT_DISTRIBUTION_STATUS_TAG,
  CONTENT_DOCUMENT_STATUS_OPTIONS,
  CONTENT_GENERATION_PROVIDER_OPTIONS,
  CONTENT_GENERATION_STATUS_OPTIONS,
  CONTENT_GENERATION_STATUS_TAG,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { apiErrorText } from '@/utils/errors'

const router = useRouter()
const userStore = useUserStore()

const canViewGenerations = computed(() => userStore.hasPermission('content.generations.view'))
const canManageGenerations = computed(() => userStore.hasPermission('content.generations.manage'))
const canAudit = computed(() => userStore.hasPermission('content.generations.audit'))
const canViewDistributions = computed(() => userStore.hasPermission('content.distributions.view'))

type ActiveTab = 'generations' | 'distributions'

const tabs = computed<{ key: ActiveTab; label: string }[]>(() => {
  const result: { key: ActiveTab; label: string }[] = []
  if (canViewGenerations.value) result.push({ key: 'generations', label: '生成任务' })
  if (canViewDistributions.value) result.push({ key: 'distributions', label: '分发记录' })
  return result
})

const activeTab = ref<ActiveTab>(canViewGenerations.value ? 'generations' : 'distributions')

/* ---------- 文档选项（筛选 / 发起生成 / 标题展示） ---------- */

const documents = ref<ContentDocument[]>([])
const documentsLoading = ref(false)

async function loadDocumentOptions(): Promise<void> {
  documentsLoading.value = true
  try {
    const result = await listContentDocuments({ page: 1, page_size: 100, sort: 'created_at:desc' })
    documents.value = result.list
  } catch {
    // 文档下拉加载失败提示由请求层统一处理，保留空列表
    documents.value = []
  } finally {
    documentsLoading.value = false
  }
}

const documentMap = computed(() => new Map(documents.value.map((doc) => [doc.id, doc.title])))
const generateDocumentOptions = computed(() =>
  documents.value.filter((doc) => doc.status !== 'archived'),
)

function documentTitle(documentId: number): string {
  return documentMap.value.get(documentId) || `文档 #${documentId}`
}

function goDocument(documentId: number): void {
  void router.push({ path: '/content/documents', query: { document_id: String(documentId) } })
}

function formatDuration(ms?: number | null): string {
  if (typeof ms !== 'number' || Number.isNaN(ms)) return '—'
  if (ms < 1000) return `${ms} ms`
  return `${(ms / 1000).toFixed(2)} s`
}

/* ---------- 生成任务列表 ---------- */

const genFilters = reactive({
  documentId: '' as number | '',
  status: '' as ContentGenerationStatus | '',
  auditStatus: '' as ContentAuditStatus | '',
  provider: '' as ContentGenerationProvider | '',
  model: '',
  sort: 'created_at:desc',
  page: 1,
  pageSize: 20,
})

/** 排序白名单：id / created_at / updated_at（contracts/admin.yaml v2.1.0 /content/generations） */
const genSortOptions = [
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'created_at:asc', label: '最早创建' },
  { value: 'updated_at:desc', label: '最近更新' },
  { value: 'updated_at:asc', label: '最早更新' },
  { value: 'id:desc', label: 'ID 倒序' },
  { value: 'id:asc', label: 'ID 正序' },
]

const {
  loading: genLoading,
  error: genError,
  list: generations,
  total: genTotal,
  loaded: genLoaded,
  tableEmptyText: genEmptyText,
  load: loadGenerations,
  retry: retryGenList,
} = useListState(
  (query: ContentGenerationListQuery) => listContentGenerations(query),
  { emptyText: '暂无生成任务', errorFallback: '加载生成任务失败' },
)

function buildGenQuery(page = genFilters.page): ContentGenerationListQuery {
  return {
    page,
    page_size: genFilters.pageSize,
    sort: genFilters.sort,
    document_id: genFilters.documentId === '' ? undefined : genFilters.documentId,
    status: genFilters.status || undefined,
    audit_status: genFilters.auditStatus || undefined,
    provider: genFilters.provider || undefined,
    model: genFilters.model.trim() || undefined,
  }
}

function fetchGenerations(): Promise<void> {
  return loadGenerations(buildGenQuery())
}

function applyGenFilters(): void {
  genFilters.page = 1
  void loadGenerations(buildGenQuery(1))
}

function resetGenFilters(): void {
  genFilters.documentId = ''
  genFilters.status = ''
  genFilters.auditStatus = ''
  genFilters.provider = ''
  genFilters.model = ''
  genFilters.sort = 'created_at:desc'
  genFilters.page = 1
  void fetchGenerations()
}

function handleGenPageChange(page: number): void {
  genFilters.page = page
  void fetchGenerations()
}

function handleGenSizeChange(size: number): void {
  genFilters.pageSize = size
  genFilters.page = 1
  void fetchGenerations()
}

/* ---------- 发起生成 ---------- */

const createVisible = ref(false)
const createSubmitting = ref(false)
const createError = ref('')
const createForm = reactive({
  documentId: '' as number | '',
  provider: 'bailian' as ContentGenerationProvider,
  model: '',
  promptVersion: 'v1',
  temperature: 0.7,
  sliceIdsText: '',
})

function openCreateDialog(): void {
  createForm.documentId = ''
  createForm.provider = 'bailian'
  createForm.model = ''
  createForm.promptVersion = 'v1'
  createForm.temperature = 0.7
  createForm.sliceIdsText = ''
  createError.value = ''
  createVisible.value = true
}

function parseSliceIds(): number[] | null {
  const tokens = createForm.sliceIdsText
    .split(/[\s,，;；]+/)
    .map((item) => item.trim())
    .filter(Boolean)
  const ids: number[] = []
  for (const token of tokens) {
    if (!/^\d+$/.test(token) || Number(token) < 1) {
      ElMessage.warning('切片 ID 必须为正整数')
      return null
    }
    const value = Number(token)
    if (!ids.includes(value)) ids.push(value)
  }
  return ids
}

async function submitCreate(): Promise<void> {
  if (createSubmitting.value || !canManageGenerations.value) return
  if (createForm.documentId === '') {
    ElMessage.warning('请选择内容文档')
    return
  }
  if (!createForm.provider) {
    ElMessage.warning('请选择 AI Provider')
    return
  }
  const model = createForm.model.trim()
  if (!model) {
    ElMessage.warning('请填写模型 ID')
    return
  }
  if (!Number.isFinite(createForm.temperature) || createForm.temperature < 0 || createForm.temperature > 2) {
    ElMessage.warning('温度 temperature 需在 0–2 之间')
    return
  }
  const sliceIds = parseSliceIds()
  if (sliceIds === null) return
  createSubmitting.value = true
  createError.value = ''
  try {
    const task = await createContentGeneration({
      document_id: createForm.documentId,
      provider: createForm.provider,
      model,
      prompt_version: createForm.promptVersion.trim() || undefined,
      slice_ids: sliceIds.length ? sliceIds : undefined,
      temperature: createForm.temperature,
    })
    ElMessage.success(`已创建生成任务 #${task.id}`)
    createVisible.value = false
    genFilters.page = 1
    await fetchGenerations()
  } catch (err) {
    createError.value = apiErrorText(err, '创建生成任务失败')
  } finally {
    createSubmitting.value = false
  }
}

/* ---------- 生成任务详情 ---------- */

const genDetailVisible = ref(false)
const genDetailLoading = ref(false)
const genDetailError = ref('')
const genDetailId = ref<number | null>(null)
const genDetail = ref<ContentGenerationTask | null>(null)
const genDetailDocTitle = ref('')

async function loadGenerationDetail(): Promise<void> {
  const id = genDetailId.value
  if (id === null) return
  genDetailLoading.value = true
  genDetailError.value = ''
  try {
    const task = await getContentGeneration(id)
    genDetail.value = task
    const known = documentMap.value.get(task.document_id)
    if (known) {
      genDetailDocTitle.value = known
    } else {
      try {
        const doc = await getContentDocument(task.document_id)
        genDetailDocTitle.value = doc.title || `文档 #${doc.id}`
      } catch {
        genDetailDocTitle.value = `文档 #${task.document_id}`
      }
    }
  } catch (err) {
    genDetail.value = null
    genDetailError.value = apiErrorText(err, '加载生成任务详情失败')
  } finally {
    genDetailLoading.value = false
  }
}

function openGenerationDetail(row: ContentGenerationTask): void {
  genDetailId.value = row.id
  genDetail.value = null
  genDetailDocTitle.value = ''
  genDetailError.value = ''
  genDetailVisible.value = true
  void loadGenerationDetail()
}

const detailInputSlices = computed(() => genDetail.value?.slice_ids ?? [])
const detailReferenceSlices = computed(() => genDetail.value?.reference_slices ?? [])
const detailResultMetaText = computed(() => {
  const meta = genDetail.value?.result_meta
  if (!meta || Object.keys(meta).length === 0) return ''
  return JSON.stringify(meta, null, 2)
})

/* ---------- 人工审核（通过 / 驳回） ---------- */

const auditVisible = ref(false)
const auditSubmitting = ref(false)
const auditError = ref('')
const auditTarget = ref<ContentGenerationTask | null>(null)
const auditAction = ref<'approve' | 'reject'>('approve')
const auditReason = ref('')

function openAuditDialog(task: ContentGenerationTask, action: 'approve' | 'reject'): void {
  if (!canAudit.value) return
  auditTarget.value = task
  auditAction.value = action
  auditReason.value = ''
  auditError.value = ''
  auditVisible.value = true
}

async function submitAudit(): Promise<void> {
  const target = auditTarget.value
  if (!target || auditSubmitting.value || !canAudit.value) return
  const reason = auditReason.value.trim()
  if (reason.length > 500) {
    ElMessage.warning('驳回理由不能超过 500 字')
    return
  }
  const payload: ContentGenerationAuditRequest = { action: auditAction.value }
  if (auditAction.value === 'reject' && reason) payload.reason = reason
  auditSubmitting.value = true
  auditError.value = ''
  try {
    const updated = await auditContentGeneration(target.id, payload)
    ElMessage.success(auditAction.value === 'approve' ? '已审核通过' : '已驳回')
    auditVisible.value = false
    if (genDetailVisible.value && genDetail.value?.id === updated.id) {
      genDetail.value = updated
    }
    await fetchGenerations()
  } catch (err) {
    auditError.value = apiErrorText(err, '审核失败')
  } finally {
    auditSubmitting.value = false
  }
}

/* ---------- 分发记录列表 ---------- */

const distFilters = reactive({
  generationTaskIdText: '',
  channel: '' as ContentDistributionChannel | '',
  status: '' as ContentDistributionStatus | '',
  sort: 'created_at:desc',
  page: 1,
  pageSize: 20,
})

/** 排序白名单：id / created_at / published_at / revoked_at */
const distSortOptions = [
  { value: 'created_at:desc', label: '最新创建' },
  { value: 'created_at:asc', label: '最早创建' },
  { value: 'published_at:desc', label: '最新发布' },
  { value: 'published_at:asc', label: '最早发布' },
  { value: 'revoked_at:desc', label: '最新撤回' },
  { value: 'id:desc', label: 'ID 倒序' },
  { value: 'id:asc', label: 'ID 正序' },
]

const {
  loading: distLoading,
  error: distError,
  list: distributions,
  total: distTotal,
  loaded: distLoaded,
  tableEmptyText: distEmptyText,
  load: loadDistributions,
  retry: retryDistList,
} = useListState(
  (query: ContentDistributionListQuery) => listContentDistributions(query),
  { emptyText: '暂无分发记录', errorFallback: '加载分发记录失败' },
)

function buildDistQuery(page = distFilters.page): ContentDistributionListQuery | null {
  const raw = distFilters.generationTaskIdText.trim()
  let generationTaskId: number | undefined
  if (raw) {
    if (!/^\d+$/.test(raw) || Number(raw) < 1) {
      ElMessage.warning('生成任务 ID 必须为正整数')
      return null
    }
    generationTaskId = Number(raw)
  }
  return {
    page,
    page_size: distFilters.pageSize,
    sort: distFilters.sort,
    generation_task_id: generationTaskId,
    channel: distFilters.channel || undefined,
    status: distFilters.status || undefined,
  }
}

function fetchDistributions(): Promise<void> {
  const query = buildDistQuery()
  if (!query) return Promise.resolve()
  return loadDistributions(query)
}

function applyDistFilters(): void {
  const query = buildDistQuery(1)
  if (!query) return
  distFilters.page = 1
  void loadDistributions(query)
}

function resetDistFilters(): void {
  distFilters.generationTaskIdText = ''
  distFilters.channel = ''
  distFilters.status = ''
  distFilters.sort = 'created_at:desc'
  distFilters.page = 1
  void fetchDistributions()
}

function handleDistPageChange(page: number): void {
  distFilters.page = page
  void fetchDistributions()
}

function handleDistSizeChange(size: number): void {
  distFilters.pageSize = size
  distFilters.page = 1
  void fetchDistributions()
}

const distDetailVisible = ref(false)
const distDetailLoading = ref(false)
const distDetailError = ref('')
const distDetailId = ref<number | null>(null)
const distDetail = ref<ContentDistributionRecord | null>(null)

async function loadDistributionDetail(): Promise<void> {
  const id = distDetailId.value
  if (id === null) return
  distDetailLoading.value = true
  distDetailError.value = ''
  try {
    distDetail.value = await getContentDistribution(id)
  } catch (err) {
    distDetail.value = null
    distDetailError.value = apiErrorText(err, '加载分发记录详情失败')
  } finally {
    distDetailLoading.value = false
  }
}

function openDistributionDetail(row: ContentDistributionRecord): void {
  distDetailId.value = row.id
  distDetail.value = null
  distDetailError.value = ''
  distDetailVisible.value = true
  void loadDistributionDetail()
}

function switchTab(tab: ActiveTab): void {
  if (activeTab.value === tab) return
  activeTab.value = tab
  if (tab === 'generations' && canViewGenerations.value && !genLoaded.value) {
    void fetchGenerations()
  }
  if (tab === 'distributions' && canViewDistributions.value && !distLoaded.value) {
    void fetchDistributions()
  }
}

onMounted(() => {
  if (canViewGenerations.value || canViewDistributions.value) void loadDocumentOptions()
  if (canViewGenerations.value) void fetchGenerations()
  if (!canViewGenerations.value && canViewDistributions.value) void fetchDistributions()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>生成任务</h1>
        <p class="sub">
          发起 AI 生成、查看结果与引用出处、人工审核（通过/驳回）以及分发记录；共
          {{ activeTab === 'generations' ? genTotal : distTotal }} 条
        </p>
      </div>
      <div class="page-actions">
        <el-button
          v-if="activeTab === 'generations'"
          :icon="Refresh"
          :loading="genLoading"
          @click="fetchGenerations"
        >
          刷新
        </el-button>
        <el-button
          v-if="activeTab === 'generations' && canManageGenerations"
          type="primary"
          :icon="Plus"
          @click="openCreateDialog"
        >
          发起生成
        </el-button>
        <el-button
          v-if="activeTab === 'distributions'"
          :icon="Refresh"
          :loading="distLoading"
          @click="fetchDistributions"
        >
          刷新
        </el-button>
      </div>
    </header>

    <div v-if="tabs.length > 1" class="tab-nav">
      <button
        v-for="tab in tabs"
        :key="tab.key"
        type="button"
        class="tab-link"
        :class="{ active: activeTab === tab.key }"
        @click="switchTab(tab.key)"
      >
        {{ tab.label }}
      </button>
    </div>

    <!-- 生成任务 -->
    <div v-if="activeTab === 'generations' && canViewGenerations" class="card">
      <div class="toolbar">
        <el-select
          v-model="genFilters.documentId"
          class="doc-select"
          placeholder="全部文档"
          filterable
          clearable
          :loading="documentsLoading"
          @change="applyGenFilters"
        >
          <el-option
            v-for="doc in documents"
            :key="doc.id"
            :label="`${doc.title || '未命名文档'}（#${doc.id}）`"
            :value="doc.id"
          />
        </el-select>
        <el-select
          v-model="genFilters.status"
          class="filter-select"
          placeholder="生成状态"
          clearable
          @change="applyGenFilters"
        >
          <el-option
            v-for="item in CONTENT_GENERATION_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="genFilters.auditStatus"
          class="filter-select"
          placeholder="审核状态"
          clearable
          @change="applyGenFilters"
        >
          <el-option
            v-for="item in CONTENT_AUDIT_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="genFilters.provider"
          class="filter-select"
          placeholder="Provider"
          clearable
          @change="applyGenFilters"
        >
          <el-option
            v-for="item in CONTENT_GENERATION_PROVIDER_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-input
          v-model="genFilters.model"
          class="model-input"
          maxlength="100"
          placeholder="模型 model"
          clearable
          @keyup.enter="applyGenFilters"
          @clear="applyGenFilters"
        />
        <el-select v-model="genFilters.sort" class="sort-select" @change="applyGenFilters">
          <el-option v-for="item in genSortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" :icon="Search" link @click="applyGenFilters">查询</el-button>
        <el-button link @click="resetGenFilters">重置</el-button>
      </div>

      <ListErrorBar :message="genError" :loading="genLoading" @retry="retryGenList" />

      <el-table
        v-loading="genLoading"
        :data="generations"
        row-key="id"
        :empty-text="genEmptyText"
      >
        <el-table-column label="ID" width="76">
          <template #default="{ row }">
            <span class="mono">{{ row.id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="归属文档" min-width="200">
          <template #default="{ row }">
            <div class="cell-title">{{ documentTitle(row.document_id) }}</div>
            <div class="cell-sub mono">文档 #{{ row.document_id }}</div>
          </template>
        </el-table-column>
        <el-table-column label="Provider / 模型" min-width="170">
          <template #default="{ row }">
            <div>{{ optionLabel(CONTENT_GENERATION_PROVIDER_OPTIONS, row.provider) }}</div>
            <div class="cell-sub mono">{{ row.model }}<span v-if="row.prompt_version"> · {{ row.prompt_version }}</span></div>
          </template>
        </el-table-column>
        <el-table-column label="生成状态" width="100">
          <template #default="{ row }">
            <el-tag
              :type="CONTENT_GENERATION_STATUS_TAG[row.status as ContentGenerationStatus]"
              size="small"
              effect="light"
            >
              {{ optionLabel(CONTENT_GENERATION_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="审核状态" width="100">
          <template #default="{ row }">
            <el-tag
              :type="CONTENT_AUDIT_STATUS_TAG[row.audit_status as ContentAuditStatus]"
              size="small"
              effect="light"
            >
              {{ optionLabel(CONTENT_AUDIT_STATUS_OPTIONS, row.audit_status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="引用 / 输入切片" width="124">
          <template #default="{ row }">
            <span class="mono">{{ row.reference_slices?.length ?? 0 }} / {{ row.slice_ids?.length ?? 0 }}</span>
          </template>
        </el-table-column>
        <el-table-column label="耗时" width="96">
          <template #default="{ row }">
            <span class="mono">{{ formatDuration(row.duration_ms) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button link type="primary" size="small" @click="openGenerationDetail(row)">详情</el-button>
              <el-button
                v-if="canAudit && row.status === 'succeeded' && row.audit_status === 'pending'"
                link
                type="success"
                size="small"
                @click="openAuditDialog(row, 'approve')"
              >
                通过
              </el-button>
              <el-button
                v-if="canAudit && row.status === 'succeeded' && row.audit_status === 'pending'"
                link
                type="danger"
                size="small"
                @click="openAuditDialog(row, 'reject')"
              >
                驳回
              </el-button>
            </div>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager">
        <span>共 {{ genTotal }} 条</span>
        <el-pagination
          :current-page="genFilters.page"
          :page-size="genFilters.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="genTotal"
          layout="sizes, prev, pager, next"
          background
          @current-change="handleGenPageChange"
          @size-change="handleGenSizeChange"
        />
      </div>
    </div>

    <!-- 分发记录 -->
    <div v-if="activeTab === 'distributions' && canViewDistributions" class="card">
      <div class="toolbar">
        <el-input
          v-model="distFilters.generationTaskIdText"
          class="task-id-input"
          maxlength="20"
          placeholder="生成任务 ID"
          clearable
          @keyup.enter="applyDistFilters"
          @clear="applyDistFilters"
        />
        <el-select
          v-model="distFilters.channel"
          class="filter-select"
          placeholder="分发渠道"
          clearable
          @change="applyDistFilters"
        >
          <el-option
            v-for="item in CONTENT_DISTRIBUTION_CHANNEL_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select
          v-model="distFilters.status"
          class="filter-select"
          placeholder="分发状态"
          clearable
          @change="applyDistFilters"
        >
          <el-option
            v-for="item in CONTENT_DISTRIBUTION_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-select v-model="distFilters.sort" class="sort-select" @change="applyDistFilters">
          <el-option v-for="item in distSortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" :icon="Search" link @click="applyDistFilters">查询</el-button>
        <el-button link @click="resetDistFilters">重置</el-button>
      </div>

      <ListErrorBar :message="distError" :loading="distLoading" @retry="retryDistList" />

      <el-table
        v-loading="distLoading"
        :data="distributions"
        row-key="id"
        :empty-text="distEmptyText"
      >
        <el-table-column label="ID" width="76">
          <template #default="{ row }">
            <span class="mono">{{ row.id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="生成任务" width="100">
          <template #default="{ row }">
            <span class="mono">#{{ row.generation_task_id }}</span>
          </template>
        </el-table-column>
        <el-table-column label="渠道" min-width="150">
          <template #default="{ row }">
            <div>{{ optionLabel(CONTENT_DISTRIBUTION_CHANNEL_OPTIONS, row.channel) }}</div>
            <div v-if="row.external_platform" class="cell-sub mono">{{ row.external_platform }}</div>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="96">
          <template #default="{ row }">
            <el-tag
              :type="CONTENT_DISTRIBUTION_STATUS_TAG[row.status as ContentDistributionStatus]"
              size="small"
              effect="light"
            >
              {{ optionLabel(CONTENT_DISTRIBUTION_STATUS_OPTIONS, row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="外部 ID" width="140">
          <template #default="{ row }">
            <span class="mono">{{ row.external_id || '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="外部链接" min-width="180">
          <template #default="{ row }">
            <a
              v-if="row.external_url"
              :href="row.external_url"
              target="_blank"
              rel="noopener noreferrer"
              class="external-link"
            >
              {{ row.external_url }}
            </a>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="错误信息" min-width="180">
          <template #default="{ row }">
            <template v-if="row.error_code || row.error_message">
              <div v-if="row.error_code" class="mono error-code">{{ row.error_code }}</div>
              <div v-if="row.error_message" class="cell-sub">{{ row.error_message }}</div>
            </template>
            <span v-else class="muted">—</span>
          </template>
        </el-table-column>
        <el-table-column label="重试次数" width="90">
          <template #default="{ row }">
            <span class="mono">{{ row.retry_count }}</span>
          </template>
        </el-table-column>
        <el-table-column label="发布时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.published_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="撤回时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.revoked_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="90" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="openDistributionDetail(row)">详情</el-button>
          </template>
        </el-table-column>
      </el-table>

      <div class="pager">
        <span>共 {{ distTotal }} 条</span>
        <el-pagination
          :current-page="distFilters.page"
          :page-size="distFilters.pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="distTotal"
          layout="sizes, prev, pager, next"
          background
          @current-change="handleDistPageChange"
          @size-change="handleDistSizeChange"
        />
      </div>
    </div>

    <!-- 生成任务详情 -->
    <el-drawer v-model="genDetailVisible" title="生成任务详情" size="680px" destroy-on-close>
      <div v-loading="genDetailLoading" class="drawer-body">
        <div v-if="genDetailError" class="detail-error">
          <span>{{ genDetailError }}</span>
          <el-button size="small" @click="loadGenerationDetail">重试</el-button>
        </div>
        <template v-if="genDetail">
          <el-descriptions :column="2" border size="small">
            <el-descriptions-item label="任务 ID">
              <span class="mono">#{{ genDetail.id }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="生成状态">
              <el-tag :type="CONTENT_GENERATION_STATUS_TAG[genDetail.status]" size="small" effect="light">
                {{ optionLabel(CONTENT_GENERATION_STATUS_OPTIONS, genDetail.status) }}
              </el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="审核状态">
              <el-tag :type="CONTENT_AUDIT_STATUS_TAG[genDetail.audit_status]" size="small" effect="light">
                {{ optionLabel(CONTENT_AUDIT_STATUS_OPTIONS, genDetail.audit_status) }}
              </el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="Provider">
              {{ optionLabel(CONTENT_GENERATION_PROVIDER_OPTIONS, genDetail.provider) }}
            </el-descriptions-item>
            <el-descriptions-item label="模型">
              <span class="mono">{{ genDetail.model }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="提示词版本">
              <span class="mono">{{ genDetail.prompt_version || '—' }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="归属文档" :span="2">
              <span>{{ genDetailDocTitle || documentTitle(genDetail.document_id) }}</span>
              <span class="muted mono"> #{{ genDetail.document_id }}</span>
              <el-button link type="primary" size="small" @click="goDocument(genDetail.document_id)">
                查看文档
              </el-button>
            </el-descriptions-item>
            <el-descriptions-item label="耗时">
              <span class="mono">{{ formatDuration(genDetail.duration_ms) }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="重试次数">
              <span class="mono">{{ genDetail.retry_count }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="创建时间">
              <span class="mono">{{ formatDateTime(genDetail.created_at) }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="更新时间">
              <span class="mono">{{ formatDateTime(genDetail.updated_at) }}</span>
            </el-descriptions-item>
          </el-descriptions>

          <div v-if="genDetail.error_code || genDetail.error_message" class="error-box">
            <div class="error-title">生成失败信息</div>
            <div v-if="genDetail.error_code" class="mono">{{ genDetail.error_code }}</div>
            <div v-if="genDetail.error_message">{{ genDetail.error_message }}</div>
          </div>

          <div class="detail-section">
            <h3 class="section-label">输入切片 slice_ids</h3>
            <div v-if="detailInputSlices.length" class="tag-list">
              <el-tag v-for="id in detailInputSlices" :key="id" size="small" effect="plain" type="info">
                #{{ id }}
              </el-tag>
            </div>
            <div v-else class="empty-inline">未记录输入切片</div>
          </div>

          <div class="detail-section">
            <h3 class="section-label">引用出处 reference_slices</h3>
            <div v-if="detailReferenceSlices.length" class="tag-list">
              <el-tag v-for="id in detailReferenceSlices" :key="id" size="small" effect="light" type="success">
                #{{ id }}
              </el-tag>
            </div>
            <div v-else class="empty-inline">生成结果未标注引用切片</div>
            <p class="form-hint">
              引用切片 ID 归属文档 #{{ genDetail.document_id }}，可前往内容文档查看原文与切片偏移。
            </p>
          </div>

          <div class="detail-section">
            <h3 class="section-label">Prompt 预览</h3>
            <pre v-if="genDetail.prompt_text_preview" class="content-pre">{{ genDetail.prompt_text_preview }}</pre>
            <div v-else class="empty-inline">暂无 Prompt 预览</div>
          </div>

          <div class="detail-section">
            <h3 class="section-label">生成结果 result_text</h3>
            <pre v-if="genDetail.result_text" class="content-pre">{{ genDetail.result_text }}</pre>
            <div v-else class="empty-inline">暂无生成结果</div>
          </div>

          <div v-if="detailResultMetaText" class="detail-section">
            <h3 class="section-label">结果元数据 result_meta</h3>
            <pre class="code-pre">{{ detailResultMetaText }}</pre>
          </div>

          <div
            v-if="canAudit && genDetail.status === 'succeeded' && genDetail.audit_status === 'pending'"
            class="drawer-actions"
          >
            <el-button type="danger" plain size="small" @click="openAuditDialog(genDetail, 'reject')">
              驳回
            </el-button>
            <el-button type="success" size="small" @click="openAuditDialog(genDetail, 'approve')">
              审核通过
            </el-button>
          </div>
        </template>
      </div>
    </el-drawer>

    <!-- 分发记录详情 -->
    <el-drawer v-model="distDetailVisible" title="分发记录详情" size="600px" destroy-on-close>
      <div v-loading="distDetailLoading" class="drawer-body">
        <div v-if="distDetailError" class="detail-error">
          <span>{{ distDetailError }}</span>
          <el-button size="small" @click="loadDistributionDetail">重试</el-button>
        </div>
        <el-descriptions v-if="distDetail" :column="2" border size="small">
          <el-descriptions-item label="记录 ID">
            <span class="mono">#{{ distDetail.id }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="状态">
            <el-tag :type="CONTENT_DISTRIBUTION_STATUS_TAG[distDetail.status]" size="small" effect="light">
              {{ optionLabel(CONTENT_DISTRIBUTION_STATUS_OPTIONS, distDetail.status) }}
            </el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="生成任务">
            <span class="mono">#{{ distDetail.generation_task_id }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="渠道">
            {{ optionLabel(CONTENT_DISTRIBUTION_CHANNEL_OPTIONS, distDetail.channel) }}
          </el-descriptions-item>
          <el-descriptions-item label="外部平台">
            <span class="mono">{{ distDetail.external_platform || '—' }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="外部 ID">
            <span class="mono">{{ distDetail.external_id || '—' }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="外部链接" :span="2">
            <a
              v-if="distDetail.external_url"
              :href="distDetail.external_url"
              target="_blank"
              rel="noopener noreferrer"
              class="external-link"
            >
              {{ distDetail.external_url }}
            </a>
            <span v-else class="muted">—</span>
          </el-descriptions-item>
          <el-descriptions-item label="错误码">
            <span class="mono">{{ distDetail.error_code || '—' }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="重试次数">
            <span class="mono">{{ distDetail.retry_count }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="错误信息" :span="2">
            <span>{{ distDetail.error_message || '—' }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="发布时间">
            <span class="mono">{{ formatDateTime(distDetail.published_at) }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="撤回时间">
            <span class="mono">{{ formatDateTime(distDetail.revoked_at) }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="创建时间">
            <span class="mono">{{ formatDateTime(distDetail.created_at) }}</span>
          </el-descriptions-item>
          <el-descriptions-item label="更新时间">
            <span class="mono">{{ formatDateTime(distDetail.updated_at) }}</span>
          </el-descriptions-item>
        </el-descriptions>
      </div>
    </el-drawer>

    <!-- 发起生成 -->
    <el-dialog v-model="createVisible" title="发起 AI 生成" width="580px" destroy-on-close>
      <div class="dialog-body">
        <el-alert v-if="createError" :title="createError" type="error" show-icon :closable="false" />
        <el-form label-position="top">
          <el-form-item label="内容文档 document_id" required>
            <el-select
              v-model="createForm.documentId"
              filterable
              :loading="documentsLoading"
              :disabled="createSubmitting"
              placeholder="选择已切块且未归档的文档"
            >
              <el-option
                v-for="doc in generateDocumentOptions"
                :key="doc.id"
                :label="`${doc.title || '未命名文档'}（#${doc.id} · ${optionLabel(CONTENT_DOCUMENT_STATUS_OPTIONS, doc.status)}）`"
                :value="doc.id"
              />
            </el-select>
          </el-form-item>
          <div class="form-grid">
            <el-form-item label="AI Provider" required>
              <el-select v-model="createForm.provider" :disabled="createSubmitting">
                <el-option
                  v-for="item in CONTENT_GENERATION_PROVIDER_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </el-form-item>
            <el-form-item label="模型 model" required>
              <el-input
                v-model="createForm.model"
                maxlength="100"
                :disabled="createSubmitting"
                placeholder="填写 Provider 下的模型 ID"
              />
            </el-form-item>
            <el-form-item label="提示词版本 prompt_version">
              <el-input
                v-model="createForm.promptVersion"
                maxlength="32"
                :disabled="createSubmitting"
                placeholder="v1"
              />
            </el-form-item>
            <el-form-item label="温度 temperature">
              <el-input-number
                v-model="createForm.temperature"
                :min="0"
                :max="2"
                :step="0.1"
                :precision="1"
                :disabled="createSubmitting"
              />
            </el-form-item>
          </div>
          <el-form-item label="手动指定切片 ID（可选）">
            <el-input
              v-model="createForm.sliceIdsText"
              type="textarea"
              :rows="2"
              :disabled="createSubmitting"
              placeholder="多个切片 ID 用逗号或换行分隔；留空则由后端按切块策略自动选取"
            />
          </el-form-item>
        </el-form>
        <p class="form-hint">
          文档须已切块且未归档；AI Provider 凭据未配置时接口返回 422/42218。
        </p>
      </div>
      <template #footer>
        <el-button :disabled="createSubmitting" @click="createVisible = false">取消</el-button>
        <el-button type="primary" :loading="createSubmitting" @click="submitCreate">创建任务</el-button>
      </template>
    </el-dialog>

    <!-- 人工审核 -->
    <el-dialog
      v-model="auditVisible"
      :title="auditAction === 'approve' ? '审核通过' : '驳回生成结果'"
      width="500px"
      destroy-on-close
    >
      <div v-if="auditTarget" class="dialog-body">
        <el-alert v-if="auditError" :title="auditError" type="error" show-icon :closable="false" />
        <div class="target-box">
          <div class="target-main">
            <span class="mono muted">#{{ auditTarget.id }}</span>
            <span class="target-title">{{ documentTitle(auditTarget.document_id) }}</span>
          </div>
          <div class="target-meta">
            {{ optionLabel(CONTENT_GENERATION_PROVIDER_OPTIONS, auditTarget.provider) }} ·
            <span class="mono">{{ auditTarget.model }}</span> ·
            {{ optionLabel(CONTENT_GENERATION_STATUS_OPTIONS, auditTarget.status) }}
          </div>
        </div>
        <p v-if="auditAction === 'approve'" class="form-hint">
          审核通过后，该生成结果可进入渠道分发链路；操作写入审计日志 content_generation.audit。
        </p>
        <el-form v-else label-position="top">
          <el-form-item label="驳回理由 reason（可选，最多 500 字）">
            <el-input
              v-model="auditReason"
              type="textarea"
              :rows="3"
              maxlength="500"
              show-word-limit
              :disabled="auditSubmitting"
              placeholder="填写驳回理由"
            />
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <el-button :disabled="auditSubmitting" @click="auditVisible = false">取消</el-button>
        <el-button
          :type="auditAction === 'approve' ? 'success' : 'danger'"
          :loading="auditSubmitting"
          @click="submitAudit"
        >
          {{ auditAction === 'approve' ? '确认通过' : '确认驳回' }}
        </el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.doc-select {
  width: 220px;
}

.filter-select {
  width: 132px;
}

.model-input {
  width: 150px;
}

.task-id-input {
  width: 150px;
}

.sort-select {
  width: 150px;
}

.cell-title {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
  line-height: 1.4;
}

.cell-sub {
  margin-top: 2px;
  overflow: hidden;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.external-link {
  display: inline-block;
  max-width: 220px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
}

.error-code {
  color: var(--red);
  font-size: var(--font-size-2xs);
}

.drawer-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.detail-error {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-xs);
  background: var(--red-soft);
  border: 1px solid var(--red);
  border-radius: var(--radius-sm);
}

.error-box {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-xs);
  line-height: 1.6;
  background: var(--red-soft);
  border: 1px solid var(--red);
  border-radius: var(--radius-sm);
}

.error-title {
  font-weight: var(--font-weight-semibold);
}

.detail-section {
  display: flex;
  flex-direction: column;
  gap: var(--space-3);
}

.section-label {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
}

.tag-list {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.content-pre,
.code-pre {
  margin: 0;
  padding: var(--space-4);
  overflow: auto;
  color: var(--text);
  font-family: var(--mono);
  font-size: var(--font-size-xs);
  line-height: 1.7;
  white-space: pre-wrap;
  word-break: break-word;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.content-pre {
  max-height: 44vh;
}

.code-pre {
  max-height: 220px;
}

.empty-inline {
  padding: var(--space-5);
  color: var(--muted);
  font-size: var(--font-size-sm);
  text-align: center;
  background: var(--panel-2);
  border: 1px dashed var(--line);
  border-radius: var(--radius-sm);
}

.drawer-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-3);
}

.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.target-box {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  padding: var(--space-3) var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
}

.target-main {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  flex-wrap: wrap;
}

.target-title {
  color: var(--text);
  font-weight: var(--font-weight-semibold);
}

.target-meta {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

@media (max-width: 900px) {
  .doc-select,
  .filter-select,
  .model-input,
  .task-id-input,
  .sort-select {
    width: 100%;
  }
}
</style>
