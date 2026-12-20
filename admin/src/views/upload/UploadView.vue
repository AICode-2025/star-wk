<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, type UploadFile } from 'element-plus'
import { Delete, DocumentCopy, Link, UploadFilled } from '@element-plus/icons-vue'
import {
  requestUploadSignature,
  uploadCallback,
  uploadLocalBinary,
  uploadToCos,
} from '@/api/uploads'
import { useUserStore } from '@/stores'
import type { UploadProvider } from '@/types'
import { UPLOAD_PROVIDER_OPTIONS } from '@/constants/enums'
import { formatBytes, formatDateTime } from '@/utils/format'
import { apiErrorText, extractFieldErrors, fieldErrorText, type FieldErrors } from '@/utils/errors'

interface UploadResultItem {
  id: string
  filename: string
  content_type: string
  size_bytes: number
  provider: UploadProvider
  storage_key: string
  checksum_sha256: string
  status: 'signing' | 'uploading' | 'callback' | 'success' | 'failed'
  mocked: boolean
  dedup_hit?: boolean
  asset_id?: number | null
  error?: string
  created_at: string
}

const STORAGE_KEY = 'xcwk_admin_upload_results'
const isDev = import.meta.env.DEV
const router = useRouter()
const userStore = useUserStore()
const adminContractVersion = __ADMIN_CONTRACT_VERSION__

const canUpload = computed(() => userStore.hasPermission('resource.edit'))

const selectedFile = ref<File | null>(null)
const provider = ref<UploadProvider>('local')
const cosMock = ref(false)
const uploading = ref(false)
const submitError = ref('')
const fieldErrors = ref<FieldErrors>({})
const results = ref<UploadResultItem[]>([])

const providerHint = computed(() => {
  if (provider.value === 'local') {
    return '本地开发 mock：POST /uploads/signature（provider=local）→ PUT /uploads/local?storage_key=... → POST /uploads/callback；非 local 环境后端会返回 422/40002。'
  }
  if (isDev && cosMock.value) {
    return 'COS Mock 开关已开启：不请求真实 COS 密钥，本地模拟签名 → 直传 → 回调流程（结果标记 Mock）。'
  }
  return 'COS 私有桶签名直传：POST /uploads/signature（provider=cos）→ 预签名 PUT/POST 直传 → POST /uploads/callback。'
})

function handleFileChange(uploadFile: UploadFile): void {
  if (uploadFile.raw) {
    selectedFile.value = uploadFile.raw
    submitError.value = ''
    fieldErrors.value = {}
  }
}

function sanitizeName(name: string): string {
  return name.replace(/[^\w.-]/g, '_') || 'file'
}

function fileExtension(name: string): string {
  const index = name.lastIndexOf('.')
  return index > 0 ? name.slice(index + 1).toLowerCase() : ''
}

async function computeSha256(file: File): Promise<string> {
  const buffer = await file.arrayBuffer()
  if (!globalThis.crypto?.subtle) {
    throw new Error('当前浏览器不支持 SHA-256 计算')
  }
  const digest = await crypto.subtle.digest('SHA-256', buffer)
  return Array.from(new Uint8Array(digest))
    .map((byte) => byte.toString(16).padStart(2, '0'))
    .join('')
}

function delay(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms))
}

function persist(): void {
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(results.value.slice(0, 50)))
  } catch {
    // 存储不可用时仅保留内存列表
  }
}

function loadPersisted(): void {
  try {
    const raw = localStorage.getItem(STORAGE_KEY)
    if (!raw) return
    const parsed: unknown = JSON.parse(raw)
    if (Array.isArray(parsed)) results.value = parsed as UploadResultItem[]
  } catch {
    // 本地缓存缺失或损坏时忽略，使用空结果列表
    results.value = []
  }
}

function pushResult(item: UploadResultItem): void {
  results.value.unshift(item)
  persist()
}

async function startUpload(): Promise<void> {
  if (uploading.value) return
  if (!canUpload.value) {
    ElMessage.warning('上传需要 resource.edit 权限')
    return
  }
  const file = selectedFile.value
  if (!file) {
    ElMessage.warning('请先选择文件')
    return
  }
  uploading.value = true
  submitError.value = ''
  fieldErrors.value = {}
  const contentType = file.type || 'application/octet-stream'
  const item: UploadResultItem = {
    id: `${Date.now()}_${Math.random().toString(36).slice(2, 8)}`,
    filename: file.name,
    content_type: contentType,
    size_bytes: file.size,
    provider: provider.value,
    storage_key: '',
    checksum_sha256: '',
    status: 'signing',
    mocked: false,
    created_at: new Date().toISOString(),
  }
  try {
    item.checksum_sha256 = await computeSha256(file)

    if (item.provider === 'cos' && isDev && cosMock.value) {
      item.mocked = true
      await delay(180)
      item.storage_key = `mock/cos/${Date.now()}-${sanitizeName(file.name)}`
      item.status = 'uploading'
      await delay(260)
      item.status = 'callback'
      await delay(120)
      item.dedup_hit = false
      item.asset_id = null
      item.status = 'success'
      pushResult(item)
      ElMessage.success('COS Mock 上传完成（未使用真实密钥）')
      return
    }

    const signature = await requestUploadSignature({
      filename: file.name,
      content_type: contentType,
      size_bytes: file.size,
      checksum_sha256: item.checksum_sha256,
      provider: item.provider,
    })
    item.provider = signature.provider ?? item.provider
    item.storage_key = signature.storage_key
    item.status = 'uploading'
    if (item.provider === 'local') {
      await uploadLocalBinary(signature.upload_url, file)
    } else {
      await uploadToCos(signature, file)
    }
    item.status = 'callback'
    const callback = await uploadCallback({
      storage_key: signature.storage_key,
      size_bytes: file.size,
      checksum_sha256: item.checksum_sha256,
      mime_type: contentType,
    })
    item.storage_key = callback.storage_key
    item.size_bytes = callback.size_bytes
    item.checksum_sha256 = callback.checksum_sha256
    item.dedup_hit = Boolean(callback.dedup_hit)
    item.asset_id = callback.asset_id ?? null
    item.status = callback.status === 'ready' ? 'success' : 'failed'
    if (callback.status !== 'ready') {
      item.error = `回调状态：${callback.status}`
    }
    pushResult(item)
    if (item.status === 'success') {
      ElMessage.success(callback.dedup_hit ? '上传完成（命中 SHA-256 去重）' : '上传完成')
    } else {
      ElMessage.warning(item.error || '上传回调未进入 ready 状态')
    }
  } catch (error) {
    item.status = 'failed'
    item.error = apiErrorText(error, '上传失败')
    submitError.value = item.error
    fieldErrors.value = extractFieldErrors(error)
    pushResult(item)
  } finally {
    uploading.value = false
  }
}

async function copyText(text: string, label: string): Promise<void> {
  if (!text) {
    ElMessage.warning('暂无可复制内容')
    return
  }
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(text)
    } else {
      const area = document.createElement('textarea')
      area.value = text
      area.style.position = 'fixed'
      area.style.opacity = '0'
      document.body.appendChild(area)
      area.select()
      document.execCommand('copy')
      document.body.removeChild(area)
    }
    ElMessage.success(`${label}已复制`)
  } catch {
    ElMessage.error('复制失败，请手动选择复制')
  }
}

function associateResource(item: UploadResultItem): void {
  if (!item.storage_key) {
    ElMessage.warning('该记录还没有 storage_key')
    return
  }
  if (item.mocked || item.storage_key.startsWith('mock/')) {
    ElMessage.warning('Mock 上传结果禁止关联正式资源')
    return
  }
  const ext = fileExtension(item.filename)
  void router.push({
    path: '/resources/new',
    query: {
      storage_key: item.storage_key,
      size_bytes: String(item.size_bytes),
      storage_provider: item.provider,
      ...(ext ? { format: ext } : {}),
    },
  })
}

function removeItem(id: string): void {
  results.value = results.value.filter((item) => item.id !== id)
  persist()
}

function clearResults(): void {
  results.value = []
  persist()
}

const statusLabel: Record<UploadResultItem['status'], string> = {
  signing: '签名中',
  uploading: '上传中',
  callback: '回调中',
  success: '成功',
  failed: '失败',
}

const statusTag: Record<UploadResultItem['status'], 'info' | 'warning' | 'success' | 'danger'> = {
  signing: 'info',
  uploading: 'warning',
  callback: 'warning',
  success: 'success',
  failed: 'danger',
}

onMounted(loadPersisted)
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>上传管理</h1>
        <p class="sub">上传签名、直传（local mock / COS）与回调；结果列表支持复制 storage_key 与关联资源</p>
      </div>
    </header>

    <div class="card">
      <div class="card-head">
        <h2>发起上传</h2>
        <span class="hint">契约 {{ adminContractVersion }}：POST /uploads/signature → 直传 → POST /uploads/callback（planned）</span>
      </div>
      <div class="card-body upload-body">
        <el-alert v-if="!canUpload" type="warning" show-icon :closable="false" title="当前账号缺少 resource.edit 权限，无法发起上传" />
        <el-alert v-if="submitError" :title="submitError" type="error" show-icon :closable="false" />
        <el-alert
          v-if="Object.keys(fieldErrors).length"
          type="warning"
          show-icon
          :closable="false"
          title="字段校验失败（422 data.fields）"
        >
          <ul class="field-error-list">
            <li v-for="(messages, field) in fieldErrors" :key="field">
              <span class="mono">{{ field }}</span>：{{ messages.join('；') }}
            </li>
          </ul>
        </el-alert>

        <el-form label-position="top" @submit.prevent>
          <div class="form-grid">
            <el-form-item label="上传通道 / provider" required :error="fieldErrorText(fieldErrors, 'provider')">
              <el-select v-model="provider" placeholder="选择 provider">
                <el-option
                  v-for="item in UPLOAD_PROVIDER_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
              <p class="form-hint">{{ providerHint }}</p>
            </el-form-item>
            <el-form-item v-if="isDev && provider === 'cos'" label="COS Mock 开关">
              <el-switch v-model="cosMock" active-text="无真实密钥时走 Mock" />
              <p class="form-hint">开启后不请求真实 COS 签名，本地模拟完整流程；关闭后走真实 /uploads/signature（provider=cos）。</p>
            </el-form-item>
          </div>

          <el-form-item label="选择文件" :error="fieldErrorText(fieldErrors, 'filename') || fieldErrorText(fieldErrors, 'content_type') || fieldErrorText(fieldErrors, 'size_bytes')">
            <el-upload
              drag
              :auto-upload="false"
              :show-file-list="false"
              :on-change="handleFileChange"
            >
              <el-icon class="el-icon--upload"><UploadFilled /></el-icon>
              <div class="el-upload__text">拖拽文件到此处，或 <em>点击选择文件</em></div>
            </el-upload>
            <div v-if="selectedFile" class="selected-file">
              <span class="mono">{{ selectedFile.name }}</span>
              <span class="muted">{{ formatBytes(selectedFile.size) }} · {{ selectedFile.type || '未知 MIME' }}</span>
            </div>
          </el-form-item>

          <div class="upload-actions">
            <el-button type="primary" :loading="uploading" :disabled="!canUpload || !selectedFile" @click="startUpload">
              {{ uploading ? '上传中…' : '开始上传' }}
            </el-button>
            <span class="form-hint">local：PUT /uploads/local?storage_key=...；cos：预签名直传后调用 callback。</span>
          </div>
        </el-form>
      </div>
    </div>

    <div class="card">
      <div class="card-head">
        <h2>上传结果</h2>
        <span class="hint">共 {{ results.length }} 条（本地缓存最近 50 条）</span>
        <div class="right">
          <el-button v-if="results.length" link type="danger" size="small" @click="clearResults">清空列表</el-button>
        </div>
      </div>
      <el-table :data="results" row-key="id" empty-text="暂无上传记录">
        <el-table-column label="文件" min-width="200">
          <template #default="{ row }">
            <div class="res-title">{{ row.filename }}</div>
            <div class="res-sub mono">{{ row.content_type }} · {{ formatBytes(row.size_bytes) }}</div>
          </template>
        </el-table-column>
        <el-table-column label="通道" width="90">
          <template #default="{ row }">
            <el-tag size="small" effect="plain">{{ row.provider }}</el-tag>
            <el-tag v-if="row.mocked" size="small" type="warning" effect="plain" class="mock-tag">Mock</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="storage_key" min-width="220">
          <template #default="{ row }">
            <span class="mono key-text">{{ row.storage_key || '—' }}</span>
            <div v-if="row.checksum_sha256" class="res-sub mono" :title="row.checksum_sha256">
              sha256: {{ row.checksum_sha256.slice(0, 12) }}…
            </div>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="statusTag[row.status as UploadResultItem['status']]" size="small" effect="light">
              {{ statusLabel[row.status as UploadResultItem['status']] }}
            </el-tag>
            <el-tag v-if="row.dedup_hit" size="small" type="success" effect="plain" class="mock-tag">秒传</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="时间" width="150">
          <template #default="{ row }">
            <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="230" fixed="right">
          <template #default="{ row }">
            <div class="table-actions">
              <el-button
                link
                type="primary"
                size="small"
                :icon="DocumentCopy"
                :disabled="!row.storage_key"
                @click="copyText(row.storage_key, 'storage_key ')"
              >
                复制 key
              </el-button>
              <el-button
                link
                type="primary"
                size="small"
                :icon="Link"
                :disabled="!row.storage_key || row.status !== 'success'"
                @click="associateResource(row)"
              >
                关联资源
              </el-button>
              <el-button link type="danger" size="small" :icon="Delete" @click="removeItem(row.id)">移除</el-button>
            </div>
            <div v-if="row.error" class="row-error">{{ row.error }}</div>
          </template>
        </el-table-column>
      </el-table>
    </div>
  </section>
</template>

<style scoped>
.upload-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}
.selected-file {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-3);
  margin-top: var(--space-2);
  font-size: var(--font-size-xs);
}
.upload-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-4);
}
.field-error-list {
  margin: 0;
  padding-left: 18px;
  line-height: 1.7;
}
.res-title {
  font-weight: var(--font-weight-semibold);
}
.res-sub {
  margin-top: 2px;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}
.key-text {
  word-break: break-all;
}
.mock-tag {
  margin-left: var(--space-1);
}
.row-error {
  margin-top: 2px;
  color: var(--red);
  font-size: var(--font-size-2xs);
}
</style>
