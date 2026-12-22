<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { ArrowLeft, Calendar, Refresh } from '@element-plus/icons-vue'
import {
  contentFlowErrorText,
  createSchedule,
  getSchedule,
  listChatModels,
  updateSchedule,
  type ModelInfo,
  type ScheduleContentType,
  type ScheduleRequest,
} from '@/api/content-flow'
import {
  defaultGenConfig,
  hydrateGenConfig,
  serializeGenConfig,
  type GenContentType,
  type GenerationConfig,
} from './genConfig'
import {
  defaultDistributionDraft,
  hydrateDistribution,
  inferPublishKind,
  serializeDistributionWithKinds,
  validateDistribution,
  type DistributionDraft,
} from './distribution'
import ContentGenerationConfig from './components/ContentGenerationConfig.vue'
import ContentDistributionConfig from './components/ContentDistributionConfig.vue'

const route = useRoute()
const router = useRouter()

const CONTENT_TYPES: { value: ScheduleContentType; label: string }[] = [
  { value: 'article', label: '文章' },
  { value: 'image', label: '图片' },
  { value: 'video', label: '视频' },
]
const DOW = ['周一', '周二', '周三', '周四', '周五', '周六', '周日']

const mode = computed(() => String(route.params.mode || 'new'))
const scheduleId = computed(() => (route.params.id ? String(route.params.id) : ''))
const isEdit = computed(() => mode.value === 'edit' && Boolean(scheduleId.value))

const loading = ref(false)
const loaded = ref(false)
const loadError = ref('')
const saving = ref(false)
const models = ref<ModelInfo[]>([])

const name = ref('')
const type = ref<ScheduleContentType>('article')
const hour = ref(9)
const minute = ref(0)
const days = ref<number[]>([])
const genConfig = ref<GenerationConfig>(defaultGenConfig('article'))
const autoDistribute = ref(false)
const distribution = ref<DistributionDraft>(defaultDistributionDraft())

const allowedKinds = computed(() => [inferPublishKind(type.value)])
const canSubmit = computed(() => name.value.trim().length > 0 && genConfig.value.prompt.trim().length > 0)

const hourOptions = Array.from({ length: 24 }, (_, i) => i)

function parseCronDow(raw: string | null): number[] {
  if (!raw) return []
  return raw
    .split(',')
    .map(Number)
    .filter((n) => !Number.isNaN(n))
}

function buildCronDow(list: number[]): string | null {
  if (list.length === 0 || list.length === 7) return null
  return [...list].sort((a, b) => a - b).join(',')
}

function toggleDay(day: number): void {
  days.value = days.value.includes(day) ? days.value.filter((d) => d !== day) : [...days.value, day]
}

function changeType(next: ScheduleContentType): void {
  if (next === type.value) return
  type.value = next
  genConfig.value = defaultGenConfig(next as GenContentType)
  distribution.value = { ...distribution.value, platforms: [], accounts: {}, category: {} }
}

async function loadModels(): Promise<void> {
  try {
    models.value = await listChatModels()
    if (!genConfig.value.modelKey && models.value[0]) {
      genConfig.value = {
        ...genConfig.value,
        modelKey: `${models.value[0].provider}|${models.value[0].model}`,
      }
    }
  } catch {
    models.value = []
  }
}

async function loadSchedule(): Promise<void> {
  if (!isEdit.value) {
    loaded.value = true
    return
  }
  loading.value = true
  loadError.value = ''
  try {
    const schedule = await getSchedule(scheduleId.value)
    name.value = schedule.name
    type.value = schedule.type
    hour.value = schedule.cron_hour
    minute.value = schedule.cron_minute
    days.value = parseCronDow(schedule.cron_days_of_week)
    genConfig.value = hydrateGenConfig(schedule.type, schedule.gen_config)
    autoDistribute.value = schedule.auto_distribute_enabled ?? false
    distribution.value = hydrateDistribution(
      schedule.distribute_config,
      schedule.distribute_platform_code,
      schedule.distribute_account_ids,
    )
    loaded.value = true
    if (schedule.type === 'article') {
      await loadModels()
      if (!genConfig.value.modelKey && models.value[0]) {
        genConfig.value = {
          ...genConfig.value,
          modelKey: `${models.value[0].provider}|${models.value[0].model}`,
        }
      }
    }
  } catch (err) {
    loadError.value = contentFlowErrorText(err, '规则加载失败')
  } finally {
    loading.value = false
  }
}

function clampMinute(value: number): number {
  if (Number.isNaN(value)) return 0
  return Math.max(0, Math.min(59, Math.round(value)))
}

async function handleSave(): Promise<void> {
  if (saving.value) return
  if (!name.value.trim()) {
    ElMessage.error('请填写规则名称')
    return
  }
  if (!genConfig.value.prompt.trim()) {
    ElMessage.error('请填写提示词')
    return
  }
  if (autoDistribute.value) {
    const error = validateDistribution(distribution.value, allowedKinds.value)
    if (error) {
      ElMessage.error(error)
      return
    }
  }
  saving.value = true
  try {
    const genConfigPayload = await serializeGenConfig(type.value as GenContentType, genConfig.value)
    const payload: ScheduleRequest = {
      name: name.value.trim(),
      type: type.value,
      cron_hour: hour.value,
      cron_minute: clampMinute(minute.value),
      cron_days_of_week: buildCronDow(days.value),
      timezone: 'Asia/Shanghai',
      gen_config: genConfigPayload,
      auto_distribute_enabled: autoDistribute.value,
      distribute_config: autoDistribute.value
        ? serializeDistributionWithKinds(distribution.value, allowedKinds.value)
        : null,
    }
    if (isEdit.value) {
      await updateSchedule(scheduleId.value, payload)
      ElMessage.success('规则已更新')
    } else {
      await createSchedule(payload)
      ElMessage.success('规则已创建')
    }
    void router.push('/content-creation/generation/auto-schedule')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '保存失败，请重试'))
  } finally {
    saving.value = false
  }
}

function goBack(): void {
  void router.push('/content-creation/generation/auto-schedule')
}

watch(
  () => route.params.id,
  () => {
    if (isEdit.value) void loadSchedule()
  },
)

onMounted(() => {
  if (isEdit.value) {
    void loadSchedule()
  } else {
    loaded.value = true
    void loadModels()
  }
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <button type="button" class="back-btn" @click="goBack">
          <el-icon><ArrowLeft /></el-icon>
          返回自动任务
        </button>
        <h1>{{ isEdit ? '编辑自动生成规则' : '新建自动生成规则' }}</h1>
        <p class="sub">定时自动生成内容，并可按「配置发布」同款规则自动分发到多平台多账号</p>
      </div>
      <div class="page-actions">
        <el-button :disabled="saving" @click="goBack">取消</el-button>
        <el-button type="primary" :loading="saving" :disabled="!canSubmit || loading" @click="handleSave">
          {{ isEdit ? '保存修改' : '创建规则' }}
        </el-button>
      </div>
    </header>

    <div v-if="loading" class="card state-card">
      <el-skeleton :rows="8" animated />
    </div>

    <div v-else-if="loadError" class="card">
      <div class="content-state is-error">
        <span>{{ loadError }}</span>
        <div class="error-actions">
          <el-button :icon="Refresh" @click="loadSchedule">重试</el-button>
          <el-button @click="goBack">返回列表</el-button>
        </div>
      </div>
    </div>

    <template v-else>
      <div class="card section-card">
        <header class="section-head">
          <div>
            <h2 class="content-section-title">生成设置</h2>
            <p class="content-muted">定时触发时按以下配置自动生成一条内容（与文章 / 图文 / 视频生成页一致）</p>
          </div>
        </header>

        <div class="section-body">
          <div class="field">
            <label class="field-label">规则名称 <span class="required">*</span></label>
            <el-input v-model="name" maxlength="100" show-word-limit placeholder="如：每日小红书种草文" />
          </div>

          <div class="field">
            <label class="field-label">内容类型</label>
            <div class="type-row">
              <button
                v-for="item in CONTENT_TYPES"
                :key="item.value"
                type="button"
                class="type-btn"
                :class="{ 'is-active': type === item.value }"
                @click="changeType(item.value)"
              >
                {{ item.label }}
              </button>
            </div>
          </div>

          <div class="field">
            <label class="field-label">执行频率</label>
            <div class="dow-row">
              <button
                v-for="(label, index) in DOW"
                :key="label"
                type="button"
                class="dow-btn"
                :class="{ 'is-active': days.includes(index) }"
                @click="toggleDay(index)"
              >
                {{ label }}
              </button>
              <button type="button" class="dow-btn" :class="{ 'is-active': days.length === 0 }" @click="days = []">
                每天
              </button>
            </div>
            <div class="time-row">
              <span class="time-label">执行时间</span>
              <el-select v-model="hour" class="time-select">
                <el-option v-for="h in hourOptions" :key="h" :label="String(h).padStart(2, '0')" :value="h" />
              </el-select>
              <span class="time-sep">:</span>
              <el-input-number
                :model-value="minute"
                :min="0"
                :max="59"
                :controls="false"
                class="minute-input"
                @update:model-value="(value: number | undefined) => (minute = clampMinute(Number(value)))"
              />
              <span class="content-muted">时区：Asia/Shanghai</span>
            </div>
          </div>

          <ContentGenerationConfig v-model="genConfig" :type="type" :models="models" />
        </div>
      </div>

      <div class="card section-card">
        <header class="section-head">
          <div class="section-title-row">
            <el-icon><Calendar /></el-icon>
            <div>
              <h2 class="content-section-title">自动分发</h2>
              <p class="content-muted">
                生成完成后自动按所选平台规范分发到指定账号（标题 / 正文 / 媒体由生成内容填充，标签由内容自动带入）
              </p>
            </div>
          </div>
          <el-switch v-model="autoDistribute" :disabled="saving" />
        </header>

        <div v-if="autoDistribute" class="dist-wrap">
          <ContentDistributionConfig v-model="distribution" :allowed-kinds="allowedKinds" :disabled="saving" />
        </div>
        <p v-else class="content-muted dist-hint">
          开启后可配置多平台、多账号、可见性、原创 / AI 声明与内容分类，与「内容发布」配置发布一致。
        </p>
      </div>

      <div class="footer-actions">
        <el-button :disabled="saving" @click="goBack">取消</el-button>
        <el-button type="primary" :loading="saving" :disabled="!canSubmit" @click="handleSave">
          {{ isEdit ? '保存修改' : '创建规则' }}
        </el-button>
      </div>
    </template>
  </section>
</template>

<style scoped>
.back-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-bottom: var(--space-1);
  padding: 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
  background: transparent;
  border: 0;
  cursor: pointer;
}

.back-btn:hover {
  color: var(--primary-deep);
}

.state-card {
  padding: var(--space-6);
}

.error-actions {
  display: flex;
  gap: var(--space-2);
}

.section-card {
  gap: var(--space-5);
  padding: var(--space-5) var(--space-6);
}

.section-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-4);
}

.section-title-row {
  display: flex;
  align-items: flex-start;
  gap: var(--space-3);
}

.section-title-row .el-icon {
  margin-top: 3px;
  color: var(--primary);
}

.section-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.field {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.required {
  color: var(--red);
}

.type-row {
  display: flex;
  gap: var(--space-2);
}

.type-btn {
  flex: 1;
  padding: var(--space-2) var(--space-3);
  color: var(--text-2);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.type-btn.is-active {
  color: var(--primary-deep);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.dow-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

.dow-btn {
  padding: 4px 12px;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius-pill);
  cursor: pointer;
}

.dow-btn.is-active {
  color: var(--primary-deep);
  background: var(--primary-soft);
  border-color: var(--primary);
}

.time-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  margin-top: var(--space-2);
}

.time-label {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.time-select {
  width: 90px;
}

.time-sep {
  color: var(--text);
  font-weight: var(--font-weight-strong);
}

.minute-input {
  width: 90px;
}

.dist-wrap {
  margin-top: var(--space-2);
}

.dist-hint {
  margin: 0;
  padding: var(--space-4);
  background: var(--panel-2);
  border-radius: var(--radius-sm);
}

.footer-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-2);
}
</style>
