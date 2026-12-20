<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { Document, UploadFilled } from '@element-plus/icons-vue'
import type { UploadFile, UploadInstance, UploadUserFile } from 'element-plus'
import { createImportJob, uploadImportSource } from '@/api/import'
import { ApiError } from '@/api/http'
import type { ImportDedupePolicy, ImportFormat, ImportJobCreateRequest } from '@/types/import'
import { DEDUPE_POLICY_LABEL, formatFileSize } from '@/utils/import'

type UploadFormat = Extract<ImportFormat, 'csv' | 'zip'>

const router = useRouter()

const uploadRef = ref<UploadInstance>()
const fileList = ref<UploadUserFile[]>([])
const selectedFile = ref<File | null>(null)
const uploadPercent = ref(0)

const format = ref<UploadFormat>('csv')
const dedupePolicy = ref<ImportDedupePolicy>('skip')
const dryRun = ref(false)
const manifestPath = ref('manifest.csv')
const reason = ref('')

const submitting = ref(false)
const formError = ref('')
const idempotencyKey = ref('')

const acceptExt = computed(() => (format.value === 'csv' ? '.csv' : '.zip'))

const formatOptions: { value: UploadFormat; title: string; desc: string }[] = [
  { value: 'csv', title: 'CSV 表格', desc: '固定表头 CSV，经 ready upload_record 引用' },
  { value: 'zip', title: 'ZIP 压缩包', desc: '含 manifest.csv 与对应文件，经 ready upload_record 引用' },
]

function clearFile(): void {
  uploadRef.value?.clearFiles()
  fileList.value = []
  selectedFile.value = null
  uploadPercent.value = 0
  idempotencyKey.value = ''
}

function handleFileChange(uploadFile: UploadFile): void {
  formError.value = ''
  idempotencyKey.value = ''
  const raw = uploadFile.raw
  if (!raw) return
  if (!raw.name.toLowerCase().endsWith(acceptExt.value)) {
    ElMessage.error(`文件格式不匹配：${format.value.toUpperCase()} 需上传 ${acceptExt.value} 文件`)
    clearFile()
    return
  }
  selectedFile.value = raw
  fileList.value = [uploadFile]
}

function handleExceed(): void {
  ElMessage.warning('一次只能选择一个文件，请先移除已选文件')
}

function removeFile(): void {
  clearFile()
}

function goBack(): void {
  void router.push({ name: 'import' })
}

function handleFormatChange(next: UploadFormat): void {
  if (format.value === next) return
  format.value = next
}

watch(format, () => {
  formError.value = ''
  idempotencyKey.value = ''
  uploadPercent.value = 0
  const file = selectedFile.value
  if (file && !file.name.toLowerCase().endsWith(acceptExt.value)) {
    clearFile()
    ElMessage.info(`已清空不匹配的文件，请重新选择 ${acceptExt.value} 文件`)
  }
})

watch([dedupePolicy, dryRun, manifestPath, reason], () => {
  idempotencyKey.value = ''
})

function isManifestPathValid(path: string): boolean {
  return path.length > 0 && !path.startsWith('/') && !path.includes('..')
}

async function handleSubmit(): Promise<void> {
  if (submitting.value) return
  formError.value = ''
  if (!selectedFile.value) {
    formError.value = '请先选择要导入的文件'
    return
  }

  const trimmedManifest = manifestPath.value.trim()
  if (format.value === 'zip' && !isManifestPathValid(trimmedManifest)) {
    formError.value = 'manifest_path 不能为空、不能为绝对路径或包含 ..'
    return
  }

  submitting.value = true
  uploadPercent.value = 0
  try {
    const upload = await uploadImportSource(selectedFile.value, format.value, (percent) => {
      uploadPercent.value = percent
    })

    if (!idempotencyKey.value) {
      idempotencyKey.value = `imp_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`
    }

    const payload: ImportJobCreateRequest = {
      format: format.value,
      upload_id: upload.upload_id,
      dry_run: dryRun.value,
      dedupe_policy: dedupePolicy.value,
      ...(format.value === 'zip' ? { manifest_path: trimmedManifest || 'manifest.csv' } : {}),
      ...(reason.value.trim() ? { reason: reason.value.trim() } : {}),
    }

    const detail = await createImportJob(payload, idempotencyKey.value)
    ElMessage.success(`导入任务 #${detail.job.job_id} 已创建`)
    await router.replace({ name: 'import-detail', params: { job_id: detail.job.job_id } })
  } catch (error) {
    formError.value = error instanceof ApiError ? error.message : '创建导入任务失败'
    ElMessage.error(formError.value)
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <section class="page">
    <header class="page-head">
      <el-button text size="small" @click="goBack">← 返回导入列表</el-button>
      <div class="page-title">
        <h1>新建导入</h1>
        <p class="sub">
          上传 CSV / ZIP 文件创建资源导入任务
        </p>
      </div>
    </header>

    <div class="layout-grid">
      <div class="card form-card">
        <div class="section">
          <h2 class="section-title">1. 导入格式</h2>
          <div class="format-options">
            <button
              v-for="item in formatOptions"
              :key="item.value"
              class="format-option"
              :class="{ active: format === item.value }"
              type="button"
              :disabled="submitting"
              :aria-pressed="format === item.value"
              @click="handleFormatChange(item.value)"
            >
              <span class="format-title">{{ item.title }}</span>
              <span class="format-desc">{{ item.desc }}</span>
            </button>
          </div>
        </div>

        <div class="section">
          <h2 class="section-title">2. 上传文件</h2>
          <el-upload
            ref="uploadRef"
            v-model:file-list="fileList"
            class="uploader"
            drag
            action="#"
            :auto-upload="false"
            :limit="1"
            :accept="acceptExt"
            :show-file-list="false"
            :disabled="submitting"
            :on-change="handleFileChange"
            :on-exceed="handleExceed"
          >
            <el-icon class="upload-icon"><UploadFilled /></el-icon>
            <div class="upload-text">
              将 <span class="mono">{{ acceptExt }}</span> 文件拖到此处，或 <em>点击选择</em>
            </div>
            <div class="upload-hint">
              {{ format === 'csv' ? 'CSV 固定表头，逐行创建资源草稿' : 'ZIP 需包含 manifest.csv 与文件，默认清单路径 manifest.csv' }}
            </div>
          </el-upload>

          <div v-if="selectedFile" class="selected-file">
            <el-icon class="file-icon"><Document /></el-icon>
            <div class="file-meta">
              <span class="file-name">{{ selectedFile.name }}</span>
              <span class="file-size">{{ formatFileSize(selectedFile.size) }}</span>
            </div>
            <el-button text size="small" :disabled="submitting" @click="removeFile">移除</el-button>
          </div>

          <div v-if="submitting && uploadPercent > 0 && uploadPercent < 100" class="upload-progress">
            <el-progress :percentage="uploadPercent" :stroke-width="4" :show-text="false" />
            <span class="progress-text">上传中 {{ uploadPercent }}%</span>
          </div>

          <p class="field-hint">
            依次调用 <span class="mono">/uploads/signature</span>（purpose=resource_import）、直传与 <span class="mono">/uploads/callback</span>，取得 ready <span class="mono">upload_id</span>。
          </p>
        </div>

        <div class="section">
          <h2 class="section-title">3. 导入选项</h2>
          <div class="field-grid">
            <label class="field">
              <span class="field-label">去重策略（dedupe_policy）</span>
              <el-select v-model="dedupePolicy" :disabled="submitting">
                <el-option
                  v-for="(label, value) in DEDUPE_POLICY_LABEL"
                  :key="value"
                  :label="label"
                  :value="value"
                />
              </el-select>
            </label>

            <label v-if="format === 'zip'" class="field">
              <span class="field-label">清单路径（manifest_path）</span>
              <el-input
                v-model="manifestPath"
                maxlength="255"
                placeholder="manifest.csv"
                :disabled="submitting"
              />
            </label>

            <div class="field field-switch">
              <span class="field-label">试运行（dry_run）</span>
              <div class="switch-row">
                <el-switch v-model="dryRun" :disabled="submitting" />
                <span class="switch-text">仅校验不落资源，成功项不回填资源</span>
              </div>
            </div>

            <label class="field field-full">
              <span class="field-label">导入原因（reason，可选，写入审计）</span>
              <el-input
                v-model="reason"
                type="textarea"
                :rows="2"
                maxlength="255"
                show-word-limit
                placeholder="如：12 月第 49 周信息差批量入库"
                :disabled="submitting"
              />
            </label>
          </div>
        </div>

        <div v-if="formError" class="form-error">{{ formError }}</div>

        <div class="form-foot">
          <el-button :disabled="submitting" @click="goBack">取消</el-button>
          <el-button type="primary" :loading="submitting" @click="handleSubmit">
            {{ submitting ? '正在创建…' : '上传并创建导入任务' }}
          </el-button>
        </div>
      </div>

      <aside class="card info-card">
        <h2 class="section-title">接口与契约</h2>
        <ul class="info-list">
          <li>
            <span class="info-key">创建</span>
            <span class="info-value mono">POST /imports</span>
          </li>
          <li>
            <span class="info-key">请求体</span>
            <span class="info-value">ImportJobCreateRequest（format / upload_id / manifest_path / dry_run / dedupe_policy / reason）</span>
          </li>
          <li>
            <span class="info-key">上传</span>
            <span class="info-value">
              真实链路为 <span class="mono">/uploads/signature</span> → 直传（local/COS） → <span class="mono">/uploads/callback</span> 置 ready
            </span>
          </li>
          <li>
            <span class="info-key">幂等</span>
            <span class="info-value">创建请求携带 <span class="mono">Idempotency-Key</span>（24h）</span>
          </li>
          <li>
            <span class="info-key">状态</span>
            <span class="info-value">创建后默认 <span class="mono">pending</span>，由单实例 worker 消费；失败项重试上限 3 次</span>
          </li>
        </ul>
        <p class="contract-note">
          上传经签名、直传与回调校验后写入 ready upload_record 并取得 upload_id；导入任务创建后进入待处理状态，由后台任务队列消费，失败项最多重试 3 次。
        </p>
      </aside>
    </div>
  </section>
</template>

<style scoped>
.page {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.page-head {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-3);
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

.layout-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 300px;
  gap: var(--space-5);
  align-items: start;
}

.card {
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: var(--radius);
}

.form-card {
  padding: var(--space-6);
}

.section + .section {
  padding-top: var(--space-6);
  margin-top: var(--space-6);
  border-top: 1px solid var(--line-2);
}

.section-title {
  margin: 0 0 var(--space-4);
  color: var(--text);
  font-size: 12.5px;
  font-weight: var(--font-weight-strong);
}

.format-options {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-4);
}

.format-option {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  padding: var(--space-4) var(--space-5);
  text-align: left;
  background: var(--panel-2);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
  cursor: pointer;
}

.format-option:hover {
  border-color: var(--line);
}

.format-option.active {
  background: var(--panel);
  border-color: var(--ink);
  box-shadow: inset 0 0 0 1px var(--ink);
}

.format-option:disabled {
  cursor: not-allowed;
  opacity: 0.6;
}

.format-title {
  color: var(--text);
  font-size: var(--font-size-body);
  font-weight: var(--font-weight-semibold);
}

.format-desc {
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
}

.uploader :deep(.el-upload-dragger) {
  padding: var(--space-8) var(--space-6);
  background: var(--panel-2);
  border: 1px dashed var(--line);
  border-radius: var(--radius-md);
}

.uploader :deep(.el-upload-dragger:hover) {
  border-color: var(--ink);
}

.upload-icon {
  color: var(--muted);
  font-size: 26px;
}

.upload-text {
  margin-top: var(--space-3);
  color: var(--text-2);
  font-size: var(--font-size-sm);
}

.upload-text em {
  color: var(--accent);
  font-style: normal;
}

.upload-hint {
  margin-top: var(--space-2);
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.selected-file {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-3) var(--space-4);
  margin-top: var(--space-4);
  background: var(--blue-soft);
  border: 1px solid var(--line);
  border-radius: var(--radius-md);
}

.file-icon {
  color: var(--accent);
  font-size: 16px;
}

.file-meta {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.file-name {
  overflow: hidden;
  color: var(--text);
  font-size: var(--font-size-sm);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.file-size {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.upload-progress {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  margin-top: var(--space-4);
}

.upload-progress :deep(.el-progress) {
  flex: 1;
}

.progress-text {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  white-space: nowrap;
}

.field-hint {
  margin: var(--space-4) 0 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.7;
}

.field-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-5);
}

.field {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.field-full {
  grid-column: 1 / -1;
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.switch-row {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  min-height: 32px;
}

.switch-text {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.form-error {
  padding: var(--space-3) var(--space-4);
  margin-top: var(--space-5);
  color: var(--red);
  font-size: var(--font-size-sm);
  background: var(--red-soft);
  border-radius: var(--radius-md);
}

.form-foot {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-4);
  padding-top: var(--space-5);
  margin-top: var(--space-6);
  border-top: 1px solid var(--line-2);
}

.info-card {
  padding: var(--space-6);
}

.info-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  padding: 0;
  margin: 0;
  list-style: none;
}

.info-list li {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.info-key {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.info-value {
  color: var(--text-2);
  font-size: var(--font-size-xs);
  line-height: 1.65;
  word-break: break-word;
}

.contract-note {
  padding-top: var(--space-4);
  margin: var(--space-5) 0 0;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.7;
  border-top: 1px solid var(--line-2);
}

@media (max-width: 1100px) {
  .layout-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
