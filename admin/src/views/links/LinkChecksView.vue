<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import ImportStatusTag from '@/components/ImportStatusTag.vue'
import { createLinkCheckJob, getLinkDomainWhitelist, listLinkCheckJobs } from '@/api/links'
import { ApiError } from '@/api/http'
import type { JobStatus, LinkCheckJob, LinkCheckScope } from '@/types'
import { JOB_STATUS_OPTIONS, LINK_CHECK_SCOPE_OPTIONS, optionLabel } from '@/constants/enums'
import { formatDateTime } from '@/utils/format'
import { recognizeLink, type LinkRecognitionResult } from '@/utils/link'

const router = useRouter()

const loading = ref(false)
const loadingError = ref('')
const jobs = ref<LinkCheckJob[]>([])
const total = ref(0)

const filters = reactive({
  status: '' as JobStatus | '',
  sort: 'job_id:desc',
  createdFrom: '',
  createdTo: '',
  page: 1,
  pageSize: 10,
})

const sortOptions = [
  { value: 'job_id:desc', label: '最新任务' },
  { value: 'job_id:asc', label: '最早任务' },
  { value: 'created_at:desc', label: '最近创建' },
  { value: 'created_at:asc', label: '最早创建' },
]

async function loadJobs(): Promise<void> {
  loading.value = true
  loadingError.value = ''
  try {
    const data = await listLinkCheckJobs({
      page: filters.page,
      page_size: filters.pageSize,
      sort: filters.sort,
      status: filters.status || undefined,
      created_from: filters.createdFrom || undefined,
      created_to: filters.createdTo || undefined,
    })
    jobs.value = data.list
    total.value = data.total
    filters.page = data.page
    filters.pageSize = data.page_size
  } catch (error) {
    loadingError.value = error instanceof ApiError ? error.message : '加载外链巡检任务失败'
  } finally {
    loading.value = false
  }
}

function applyFilters(): void {
  filters.page = 1
  void loadJobs()
}

function resetFilters(): void {
  filters.status = ''
  filters.sort = 'job_id:desc'
  filters.createdFrom = ''
  filters.createdTo = ''
  filters.page = 1
  void loadJobs()
}

function handlePageChange(page: number): void {
  filters.page = page
  void loadJobs()
}

function handleSizeChange(size: number): void {
  filters.pageSize = size
  filters.page = 1
  void loadJobs()
}

function goDetail(job: LinkCheckJob): void {
  void router.push({ name: 'link-check-detail', params: { job_id: job.job_id } })
}

function goWhitelist(): void {
  void router.push({ name: 'link-whitelist' })
}

/* ===== 新建巡检 ===== */
const createVisible = ref(false)
const createSubmitting = ref(false)
const createError = ref('')
const createForm = reactive({
  scope: 'due' as LinkCheckScope,
  resourceIdsText: '',
  limit: 200,
  reason: '',
})

function openCreate(): void {
  createError.value = ''
  createForm.scope = 'due'
  createForm.resourceIdsText = ''
  createForm.limit = 200
  createForm.reason = ''
  createVisible.value = true
}

function parseResourceIds(text: string): { ids: number[]; error: string | null } {
  const tokens = text
    .split(/[\s,，;；]+/)
    .map((part) => part.trim())
    .filter(Boolean)
  if (tokens.length === 0) return { ids: [], error: 'scope=resources 时必须填写 resource_ids' }
  const ids: number[] = []
  for (const token of tokens) {
    if (!/^\d+$/.test(token) || Number(token) < 1) {
      return { ids: [], error: `resource_ids 含非法 ID：${token}（需为正整数）` }
    }
    ids.push(Number(token))
  }
  if (ids.length > 200) return { ids: [], error: 'resource_ids 最多 200 个' }
  if (new Set(ids).size !== ids.length) return { ids: [], error: 'resource_ids 不能重复' }
  return { ids, error: null }
}

async function submitCreate(): Promise<void> {
  if (createSubmitting.value) return
  createError.value = ''
  if (createForm.scope === 'due') {
    if (!Number.isInteger(createForm.limit) || createForm.limit < 1 || createForm.limit > 500) {
      createError.value = 'limit 须为 1..500 的整数（单次上限 500）'
      return
    }
  }
  let resourceIds: number[] | undefined
  if (createForm.scope === 'resources') {
    const parsed = parseResourceIds(createForm.resourceIdsText)
    if (parsed.error) {
      createError.value = parsed.error
      return
    }
    resourceIds = parsed.ids
  }
  if (createForm.reason.length > 255) {
    createError.value = 'reason 长度不能超过 255'
    return
  }
  createSubmitting.value = true
  try {
    const detail = await createLinkCheckJob({
      scope: createForm.scope,
      ...(resourceIds ? { resource_ids: resourceIds } : {}),
      ...(createForm.scope === 'due' ? { limit: createForm.limit } : {}),
      ...(createForm.reason.trim() ? { reason: createForm.reason.trim() } : {}),
    })
    ElMessage.success(`外链巡检任务 #${detail.job.job_id} 已创建`)
    createVisible.value = false
    await router.push({ name: 'link-check-detail', params: { job_id: detail.job.job_id } })
  } catch (error) {
    createError.value = error instanceof ApiError ? error.message : '创建外链巡检任务失败'
  } finally {
    createSubmitting.value = false
  }
}

/* ===== 外链识别入口 ===== */
const recognizeVisible = ref(false)
const recognizeUrl = ref('')
const recognizeLoading = ref(false)
const recognizeError = ref('')
const whitelistDomains = ref<string[]>([])
const recognizeResult = ref<LinkRecognitionResult | null>(null)

const whitelistCountText = computed(() =>
  whitelistDomains.value.length > 0
    ? `当前白名单 ${whitelistDomains.value.length} 条（fail-closed：未命中即拒绝）`
    : '当前白名单为空（fail-closed：拒绝全部外链）',
)

async function loadWhitelistForRecognize(): Promise<void> {
  recognizeLoading.value = true
  recognizeError.value = ''
  try {
    const data = await getLinkDomainWhitelist()
    whitelistDomains.value = data.domains
  } catch (error) {
    recognizeError.value = error instanceof ApiError ? error.message : '读取白名单失败'
  } finally {
    recognizeLoading.value = false
  }
}

async function openRecognize(): Promise<void> {
  recognizeUrl.value = ''
  recognizeResult.value = null
  recognizeError.value = ''
  recognizeVisible.value = true
  await loadWhitelistForRecognize()
}

function runRecognize(): void {
  recognizeResult.value = recognizeLink(recognizeUrl.value, whitelistDomains.value)
}

function useExampleLink(): void {
  recognizeUrl.value = 'https://pan.baidu.com/s/1demo-link'
  runRecognize()
}

function goWhitelistFromRecognize(): void {
  recognizeVisible.value = false
  goWhitelist()
}

onMounted(() => {
  void loadJobs()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>外链巡检</h1>
        <p class="sub">
          巡检任务（job_type=link_check）、失败项重试与外链识别
          <span class="mock-badge">阶段 2 切片 · 本地 Mock</span>
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Search" @click="openRecognize">外链识别</el-button>
        <el-button :icon="Refresh" :loading="loading" @click="loadJobs">刷新</el-button>
        <el-button type="primary" :icon="Plus" @click="openCreate">新建巡检</el-button>
      </div>
    </header>

    <div class="card">
      <div class="toolbar">
        <el-select v-model="filters.status" class="filter-select" placeholder="状态" clearable @change="applyFilters">
          <el-option
            v-for="item in JOB_STATUS_OPTIONS"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </el-select>
        <el-date-picker
          v-model="filters.createdFrom"
          class="date-filter"
          type="datetime"
          placeholder="创建时间起"
          format="YYYY-MM-DD HH:mm"
          value-format="YYYY-MM-DDTHH:mm:ss"
          clearable
        />
        <span class="date-divider">—</span>
        <el-date-picker
          v-model="filters.createdTo"
          class="date-filter"
          type="datetime"
          placeholder="创建时间止"
          format="YYYY-MM-DD HH:mm"
          value-format="YYYY-MM-DDTHH:mm:ss"
          clearable
        />
        <el-select v-model="filters.sort" class="filter-select sort-select" @change="applyFilters">
          <el-option v-for="item in sortOptions" :key="item.value" :label="item.label" :value="item.value" />
        </el-select>
        <span class="spacer" />
        <el-button type="primary" link @click="applyFilters">查询</el-button>
        <el-button link @click="resetFilters">重置</el-button>
      </div>

      <div v-if="loadingError" class="error-banner">
        <span>{{ loadingError }}</span>
        <el-button size="small" @click="loadJobs">重试</el-button>
      </div>

      <el-table v-loading="loading" :data="jobs" row-key="job_id">
        <el-table-column label="任务" width="100">
          <template #default="{ row }">
            <button class="link-btn mono" type="button" @click="goDetail(row)">#{{ row.job_id }}</button>
          </template>
        </el-table-column>
        <el-table-column label="巡检范围" width="180">
          <template #default="{ row }">
            {{ optionLabel(LINK_CHECK_SCOPE_OPTIONS, row.scope) }}
          </template>
        </el-table-column>
        <el-table-column label="状态" width="118">
          <template #default="{ row }">
            <ImportStatusTag :status="row.status" scope="job" />
          </template>
        </el-table-column>
        <el-table-column label="结果" min-width="210">
          <template #default="{ row }">
            <div class="counts">
              <span class="count-ok">{{ row.success_count }} 成功</span>
              <span v-if="row.failed_count > 0" class="count-fail">{{ row.failed_count }} 失败</span>
              <span class="count-total">/ 共 {{ row.total_count }} 条</span>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="判为失效" width="100">
          <template #default="{ row }">
            <span v-if="(row.invalid_count ?? 0) > 0" class="mono invalid-count">{{ row.invalid_count }}</span>
            <span v-else class="muted">0</span>
          </template>
        </el-table-column>
        <el-table-column label="创建人" width="90">
          <template #default="{ row }">
            <span class="mono">#{{ row.created_by }}</span>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="88" align="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="goDetail(row)">详情</el-button>
          </template>
        </el-table-column>
        <template #empty>
          <div class="empty">
            <span>暂无外链巡检任务</span>
            <el-button type="primary" link size="small" @click="openCreate">新建巡检</el-button>
          </div>
        </template>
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

    <!-- 新建巡检 -->
    <el-dialog v-model="createVisible" title="新建外链巡检任务" width="500px" destroy-on-close>
      <div class="dialog-body">
        <div class="field">
          <span class="field-label">巡检范围（scope）</span>
          <el-radio-group v-model="createForm.scope" :disabled="createSubmitting">
            <el-radio
              v-for="item in LINK_CHECK_SCOPE_OPTIONS"
              :key="item.value"
              :value="item.value"
            >
              {{ item.label }}
            </el-radio>
          </el-radio-group>
        </div>
        <div v-if="createForm.scope === 'due'" class="field">
          <span class="field-label">单批上限（limit，1..500，默认 200）</span>
          <el-input-number
            v-model="createForm.limit"
            :min="1"
            :max="500"
            :step="10"
            controls-position="right"
            :disabled="createSubmitting"
          />
          <span class="form-hint">按 resource.extra.last_checked_at 升序（NULL 优先）轮转取到期外链。</span>
        </div>
        <div v-else class="field">
          <span class="field-label">外链资源 ID（resource_ids，1..200 个，逗号分隔）</span>
          <el-input
            v-model="createForm.resourceIdsText"
            type="textarea"
            :rows="2"
            placeholder="如：2301,2302,2303（仅 link_only 外链资源）"
            :disabled="createSubmitting"
          />
          <span class="form-hint">Mock 可用外链资源 ID：2301、2302、2303、2304、2305；单次检查失败重试 2 次，连续 2 次失败判 invalid。</span>
        </div>
        <div class="field">
          <span class="field-label">原因（reason，可选，写入审计）</span>
          <el-input
            v-model="createForm.reason"
            type="textarea"
            :rows="2"
            maxlength="255"
            show-word-limit
            placeholder="如：每日低峰巡检 / 运营手动核验"
            :disabled="createSubmitting"
          />
        </div>
        <div v-if="createError" class="form-error">{{ createError }}</div>
      </div>
      <template #footer>
        <el-button :disabled="createSubmitting" @click="createVisible = false">取消</el-button>
        <el-button type="primary" :loading="createSubmitting" @click="submitCreate">触发巡检</el-button>
      </template>
    </el-dialog>

    <!-- 外链识别入口 -->
    <el-dialog v-model="recognizeVisible" title="外链识别与白名单校验" width="560px" destroy-on-close>
      <div class="dialog-body">
        <el-alert type="info" :closable="false" show-icon :title="whitelistCountText" />
        <div class="field">
          <span class="field-label">粘贴外链地址（http/https）</span>
          <el-input
            v-model="recognizeUrl"
            placeholder="https://pan.baidu.com/s/xxxx"
            clearable
            @keyup.enter="runRecognize"
          />
          <div class="recognize-actions">
            <el-button type="primary" :loading="recognizeLoading" :disabled="recognizeLoading" @click="runRecognize">
              识别并校验白名单
            </el-button>
            <el-button text @click="useExampleLink">填入示例</el-button>
            <el-button text @click="goWhitelistFromRecognize">去维护白名单</el-button>
          </div>
        </div>
        <div v-if="recognizeError" class="form-error">
          {{ recognizeError }}
          <el-button link type="primary" size="small" @click="loadWhitelistForRecognize">重试读取白名单</el-button>
        </div>
        <div v-if="recognizeResult" class="recognize-result">
          <div class="result-row">
            <span class="result-label">识别结果</span>
            <el-tag :type="recognizeResult.valid ? 'success' : 'danger'" size="small" effect="light">
              {{ recognizeResult.valid ? '命中白名单' : '不通过' }}
            </el-tag>
          </div>
          <div class="result-row">
            <span class="result-label">协议 protocol</span>
            <span class="mono">{{ recognizeResult.protocol || '—' }}</span>
          </div>
          <div class="result-row">
            <span class="result-label">域名 host</span>
            <span class="mono">{{ recognizeResult.host || '—' }}</span>
          </div>
          <div class="result-row">
            <span class="result-label">命中规则</span>
            <span class="mono">{{ recognizeResult.matched_rule || '—' }}</span>
          </div>
          <p class="result-reason" :class="{ bad: !recognizeResult.valid }">{{ recognizeResult.reason }}</p>
          <p class="form-hint">
            说明：外链识别在本地解析 URL 并按白名单规则（精确或 <span class="mono">*.</span> 通配）校验，不请求真实外链；
            <span class="mono">link_only</span> 资源不会进入微信小程序，列表与接口不返回真实外链地址。
          </p>
        </div>
      </div>
      <template #footer>
        <el-button @click="recognizeVisible = false">关闭</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-6);
}

.page-title h1 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-page);
  font-weight: var(--font-weight-strong);
  letter-spacing: -0.2px;
}

.sub {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin: var(--space-1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.mock-badge {
  padding: 1px var(--space-2);
  color: var(--amber);
  font-size: var(--font-size-2xs);
  background: var(--amber-soft);
  border-radius: var(--radius-sm);
}

.page-actions {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin-left: auto;
}

.filter-select {
  width: 140px;
}

.sort-select {
  width: 140px;
}

.date-filter {
  width: 190px;
}

.date-divider {
  color: var(--muted);
}

.error-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-4);
  margin: var(--space-4) var(--space-6) 0;
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-sm);
  background: var(--red-soft);
  border-radius: var(--radius-md);
}

.link-btn {
  padding: 0;
  color: var(--accent);
  font-size: var(--font-size-sm);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.link-btn:hover {
  text-decoration: underline;
}

.counts {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-2);
  font-size: var(--font-size-xs);
}

.count-ok {
  color: var(--green);
}

.count-fail {
  color: var(--red);
  font-weight: var(--font-weight-semibold);
}

.count-total {
  color: var(--text-2);
}

.invalid-count {
  color: var(--red);
  font-weight: var(--font-weight-semibold);
}

.muted {
  color: var(--muted);
}

.empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-8) 0;
  color: var(--muted);
  font-size: var(--font-size-sm);
}

.dialog-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.field {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.form-hint {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
}

.form-error {
  padding: var(--space-3) var(--space-4);
  color: var(--red);
  font-size: var(--font-size-sm);
  background: var(--red-soft);
  border-radius: var(--radius-md);
}

.recognize-actions {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.recognize-result {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4);
  background: var(--panel-2);
  border: 1px solid var(--line-2);
  border-radius: var(--radius-md);
}

.result-row {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  font-size: var(--font-size-xs);
  color: var(--text-2);
}

.result-label {
  width: 100px;
  color: var(--muted);
}

.result-reason {
  margin: var(--space-1) 0 0;
  color: var(--green);
  font-size: var(--font-size-xs);
  line-height: 1.6;
}

.result-reason.bad {
  color: var(--red);
}
</style>
