<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { ArrowLeft } from '@element-plus/icons-vue'
import { createImportJob } from '@/api/imports'
import { IMPORT_DEDUPE_POLICY_OPTIONS, JOB_STATUS_OPTIONS, optionLabel } from '@/constants/enums'
import { ApiError } from '@/api/http'
import type { ImportFormat, ImportJobCreateRequest } from '@/types'

const router = useRouter()

const activeTab = ref<ImportFormat>('batch')
const submitting = ref(false)
const errorFields = ref<Record<string, string[]> | null>(null)
const errorCode = ref<number | null>(null)
const errorMessage = ref('')

// ===== Batch 表单 =====
const batchText = ref(
  JSON.stringify(
    [
      { title: '批量导入示例 A', type: 'document', storage_kind: 'hosted', access_mode: 'free', source_type: '批量导入' },
      { title: '批量导入示例 B', type: 'software', storage_kind: 'hosted', access_mode: 'free', is_paid: false },
      { type: 'document', storage_kind: 'hosted', access_mode: 'free' },
    ],
    null,
    2,
  ),
)

// ===== CSV/ZIP 表单（共用字段）=====
const uploadId = ref<number | undefined>(undefined)
const manifestPath = ref('manifest.csv')
const dryRun = ref(false)
const dedupePolicy = ref<'skip' | 'update' | 'create'>('skip')
const reason = ref('')

function goBack(): void {
  void router.push('/import/list')
}

const canSubmit = computed(() => {
  if (activeTab.value === 'batch') {
    try {
      const parsed = JSON.parse(batchText.value)
      return Array.isArray(parsed) && parsed.length >= 1 && parsed.length <= 200
    } catch {
      // JSON 解析失败视为不可提交，由表单校验给出提示
      return false
    }
  }
  if (activeTab.value === 'csv' || activeTab.value === 'zip') {
    return uploadId.value !== undefined && uploadId.value >= 1
  }
  return false
})

function buildPayload(): ImportJobCreateRequest {
  if (activeTab.value === 'batch') {
    let items: Partial<import('@/types').Resource>[] = []
    try {
      items = JSON.parse(batchText.value)
    } catch {
      // 表单校验已拦截非法 JSON，此处兜底为空数组，提交后仍由后端校验
      items = []
    }
    return {
      format: 'batch',
      items,
      dry_run: dryRun.value,
      dedupe_policy: dedupePolicy.value,
      reason: reason.value.trim() || undefined,
    }
  }
  const payload: ImportJobCreateRequest = {
    format: activeTab.value,
    upload_id: uploadId.value,
    dry_run: dryRun.value,
    dedupe_policy: dedupePolicy.value,
    reason: reason.value.trim() || undefined,
  }
  if (activeTab.value === 'zip') {
    payload.manifest_path = manifestPath.value.trim() || 'manifest.csv'
  }
  return payload
}

async function submit(): Promise<void> {
  submitting.value = true
  errorFields.value = null
  errorCode.value = null
  errorMessage.value = ''
  try {
    const result = await createImportJob(buildPayload())
    ElMessage.success(`导入任务已创建，共 ${result.job.total_count} 条，状态 ${optionLabel(JOB_STATUS_OPTIONS, result.job.status) ?? result.job.status}`)
    void router.push(`/import/${result.job.job_id}`)
  } catch (error) {
    if (error instanceof ApiError) {
      errorCode.value = error.code
      errorMessage.value = error.message
      if (error.code === 42210 && error.data && typeof error.data === 'object' && 'fields' in (error.data as Record<string, unknown>)) {
        const f = (error.data as Record<string, unknown>).fields
        if (f && typeof f === 'object' && !Array.isArray(f)) {
          errorFields.value = f as Record<string, string[]>
        }
      } else if (error.data && typeof error.data === 'object' && 'fields' in (error.data as Record<string, unknown>)) {
        const f = (error.data as Record<string, unknown>).fields
        if (f && typeof f === 'object' && !Array.isArray(f)) {
          errorFields.value = f as Record<string, string[]>
        }
      }
    }
  } finally {
    submitting.value = false
  }
}

const fieldEntries = computed(() => {
  if (!errorFields.value) return []
  return Object.entries(errorFields.value) as [string, string[]][]
})

function resetError(): void {
  errorFields.value = null
  errorCode.value = null
  errorMessage.value = ''
}
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>新建导入</h1>
        <p class="sub">创建资源导入任务（CSV / ZIP / 批量草稿），默认 dry_run=false、dedupe_policy=skip</p>
      </div>
      <div class="page-actions">
        <el-button :icon="ArrowLeft" @click="goBack">返回列表</el-button>
      </div>
    </header>

    <div class="card">
      <el-tabs v-model="activeTab" class="import-tabs" @tab-change="resetError">
        <el-tab-pane label="批量草稿（batch）" name="batch">
          <template #label>
            <span class="tab-label">批量草稿</span>
            <span class="tab-hint">请求内直接带 items[] 数组，1..200 条</span>
          </template>
          <el-form label-width="120px" label-position="right">
            <el-form-item label="草稿数组">
              <el-input
                v-model="batchText"
                type="textarea"
                :rows="12"
                placeholder='[{"title":"示例资源","type":"document","storage_kind":"hosted","access_mode":"free"}]'
                spellcheck="false"
                @input="resetError"
              />
              <div class="form-tip">JSON 数组；每条对象字段对齐 ResourceCreateRequest（最少 title + type + storage_kind + access_mode）。</div>
            </el-form-item>
          </el-form>
        </el-tab-pane>

        <el-tab-pane label="CSV 文件（csv）" name="csv">
          <el-form label-width="130px" label-position="right">
            <el-form-item label="upload_id">
              <el-input-number
                v-model="uploadId"
                :min="1"
                :step="1"
                controls-position="right"
                @change="resetError"
              />
              <div class="form-tip">先经上传签名取得 purpose=resource_import 的 upload_id，状态 ready 后再创建导入。</div>
            </el-form-item>
          </el-form>
        </el-tab-pane>

        <el-tab-pane label="ZIP 压缩包（zip）" name="zip">
          <el-form label-width="130px" label-position="right">
            <el-form-item label="upload_id">
              <el-input-number
                v-model="uploadId"
                :min="1"
                :step="1"
                controls-position="right"
                @change="resetError"
              />
            </el-form-item>
            <el-form-item label="manifest_path">
              <el-input
                v-model="manifestPath"
                maxlength="255"
                placeholder="manifest.csv"
                @input="resetError"
              />
              <div class="form-tip">清单文件在压缩包内的相对路径，默认 manifest.csv；禁止路径穿越与绝对路径。</div>
            </el-form-item>
          </el-form>
        </el-tab-pane>
      </el-tabs>

      <div class="shared-options">
        <el-form label-width="110px" label-position="right" inline>
          <el-form-item label="dry_run">
            <el-switch v-model="dryRun" active-text="仅校验" inactive-text="正式导入" @change="resetError" />
          </el-form-item>
          <el-form-item label="去重策略">
            <el-select v-model="dedupePolicy" @change="resetError">
              <el-option
                v-for="item in IMPORT_DEDUPE_POLICY_OPTIONS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </el-select>
          </el-form-item>
          <el-form-item label="导入原因">
            <el-input
              v-model="reason"
              placeholder="可选，最多 255 字（写入审计）"
              maxlength="255"
              show-word-limit
              @input="resetError"
            />
          </el-form-item>
        </el-form>
      </div>

      <el-alert
        v-if="errorCode"
        type="error"
        show-icon
        :closable="false"
        :title="`导入参数校验失败（code=${errorCode}）`"
        :description="errorMessage"
        class="error-alert"
      />

      <el-descriptions v-if="fieldEntries.length" :column="2" border class="field-errors">
        <el-descriptions-item
          v-for="[field, messages] in fieldEntries"
          :key="field"
          :label="field"
          :span="1"
        >
          <!-- 后端字段错误为字符串数组，无稳定主键且可能重复；错误列表只读展示不重排，保留 index -->
          <div v-for="(msg, i) in messages" :key="i" class="field-error">
            {{ msg }}
          </div>
        </el-descriptions-item>
      </el-descriptions>

      <div class="form-footer">
        <el-button @click="goBack">取消</el-button>
        <el-button
          type="primary"
          :loading="submitting"
          :disabled="!canSubmit"
          @click="submit"
        >
          提交创建
        </el-button>
      </div>
    </div>
  </section>
</template>

<style scoped>
.import-tabs {
  margin-bottom: var(--space-4);
}

.tab-label {
  font-weight: var(--font-weight-semibold);
}

.tab-hint {
  margin-left: var(--space-2);
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.form-tip {
  margin-top: var(--space-1);
  color: var(--muted);
  font-size: var(--font-size-xs);
  line-height: 1.5;
}

.shared-options {
  padding: var(--space-4) var(--space-4) 0;
  border-top: 1px solid var(--line-2);
}

.error-alert {
  margin: var(--space-4);
}

.field-errors {
  margin: 0 var(--space-4);
}

.field-error {
  color: var(--el-color-danger);
  font-size: var(--font-size-xs);
  line-height: 1.6;
}

.form-footer {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-3);
  padding: var(--space-4);
  border-top: 1px solid var(--line-2);
}
</style>
