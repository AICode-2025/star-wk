<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { createBijiImportJob } from '@/api/biji'
import { ApiError } from '@/api/http'
import type { BijiImportJobCreateRequest, BijiImportMode, BijiImportScope } from '@/types'
import { BIJI_MODE_OPTIONS, BIJI_SCOPE_OPTIONS } from '@/constants/enums'

const router = useRouter()
const adminContractVersion = __ADMIN_CONTRACT_VERSION__

const form = reactive({
  scope: 'notes' as BijiImportScope,
  mode: 'incremental' as BijiImportMode,
  knowledge_base_id: '',
  directory_id: '',
  cursor: '',
  limit: 100,
  dry_run: false,
  reason: '',
})

const submitting = ref(false)
const formError = ref('')
let idempotencyKey = ''

// 表单关键字段变化后重置幂等键，避免修改参数后复用旧键命中同一任务
watch(
  () => [
    form.scope,
    form.mode,
    form.knowledge_base_id,
    form.directory_id,
    form.cursor,
    form.limit,
    form.dry_run,
    form.reason,
  ],
  () => {
    idempotencyKey = ''
  },
)

function goBack(): void {
  void router.push({ name: 'integrations' })
}

function validate(): string | null {
  if (!['notes', 'knowledge_base'].includes(form.scope)) return '导入范围枚举非法'
  if (!['incremental', 'full'].includes(form.mode)) return '导入模式枚举非法'
  if (form.scope === 'knowledge_base' && !form.knowledge_base_id.trim()) {
    return 'scope=knowledge_base 时必须填写 knowledge_base_id'
  }
  if (form.knowledge_base_id.length > 128) return 'knowledge_base_id 长度不能超过 128'
  if (form.directory_id.length > 128) return 'directory_id 长度不能超过 128'
  if (form.cursor.length > 256) return 'cursor 长度不能超过 256'
  if (!Number.isInteger(form.limit) || form.limit < 1 || form.limit > 200) {
    return 'limit 须为 1..200 的整数'
  }
  if (form.reason.length > 255) return 'reason 长度不能超过 255'
  return null
}

async function handleSubmit(): Promise<void> {
  if (submitting.value) return
  formError.value = validate() ?? ''
  if (formError.value) {
    ElMessage.warning(formError.value)
    return
  }
  if (!idempotencyKey) {
    idempotencyKey = `biji_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`
  }
  const payload: BijiImportJobCreateRequest = {
    scope: form.scope,
    mode: form.mode,
    limit: form.limit,
    dry_run: form.dry_run,
    ...(form.scope === 'knowledge_base' ? { knowledge_base_id: form.knowledge_base_id.trim() } : {}),
    ...(form.directory_id.trim() ? { directory_id: form.directory_id.trim() } : {}),
    ...(form.cursor.trim() ? { cursor: form.cursor.trim() } : {}),
    ...(form.reason.trim() ? { reason: form.reason.trim() } : {}),
  }
  submitting.value = true
  try {
    const detail = await createBijiImportJob(payload, idempotencyKey)
    idempotencyKey = ''
    ElMessage.success(`得到大脑导入任务 #${detail.job.job_id} 已创建`)
    await router.replace({ name: 'biji-import-detail', params: { job_id: detail.job.job_id } })
  } catch (error) {
    formError.value = error instanceof ApiError ? error.message : '创建得到大脑导入任务失败'
    ElMessage.error(formError.value)
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <section class="page">
    <header class="page-head">
      <el-button text size="small" @click="goBack">← 返回得到大脑导入列表</el-button>
      <div class="page-title">
        <h1>新建得到大脑导入</h1>
        <p class="sub">
          只读拉取笔记/知识库并 upsert 到 knowledge_item；不写回得到大脑
          <span class="contract-badge">契约 {{ adminContractVersion }}</span>
        </p>
      </div>
    </header>

    <div class="layout-grid">
      <div class="card form-card">
        <div class="section">
          <h2 class="section-title">1. 导入范围与模式</h2>
          <div class="field-grid">
            <label class="field">
              <span class="field-label">导入范围（scope）</span>
              <el-select v-model="form.scope" :disabled="submitting">
                <el-option
                  v-for="item in BIJI_SCOPE_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </label>
            <label class="field">
              <span class="field-label">导入模式（mode）</span>
              <el-select v-model="form.mode" :disabled="submitting">
                <el-option
                  v-for="item in BIJI_MODE_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </el-select>
            </label>
            <label v-if="form.scope === 'knowledge_base'" class="field field-full">
              <span class="field-label">知识库 ID（knowledge_base_id，必填，字符串）</span>
              <el-input
                v-model="form.knowledge_base_id"
                maxlength="128"
                placeholder="如 7000000000000123（字符串，避免大整数精度丢失）"
                :disabled="submitting"
              />
            </label>
            <label class="field">
              <span class="field-label">目录 ID（directory_id，可选）</span>
              <el-input
                v-model="form.directory_id"
                maxlength="128"
                placeholder="按目录过滤"
                :disabled="submitting"
              />
            </label>
            <label class="field">
              <span class="field-label">单批拉取上限（limit，1..200，默认 100）</span>
              <el-input-number v-model="form.limit" :min="1" :max="200" :step="10" controls-position="right" :disabled="submitting" />
            </label>
            <label class="field field-full">
              <span class="field-label">增量游标（cursor，可选，不传由服务端使用上次成功游标）</span>
              <el-input
                v-model="form.cursor"
                maxlength="256"
                placeholder="仅 incremental 时可显式指定"
                :disabled="submitting"
              />
            </label>
          </div>
        </div>

        <div class="section">
          <h2 class="section-title">2. 导入选项</h2>
          <div class="switch-row">
            <el-switch v-model="form.dry_run" :disabled="submitting" />
            <span class="switch-text">试运行（dry_run）：仅拉取与校验，不写 knowledge_item</span>
          </div>
          <label class="field field-full reason-field">
            <span class="field-label">导入原因（reason，可选，写入审计）</span>
            <el-input
              v-model="form.reason"
              type="textarea"
              :rows="2"
              maxlength="255"
              show-word-limit
              placeholder="如：12 月写作素材库增量同步"
              :disabled="submitting"
            />
          </label>
        </div>

        <div v-if="formError" class="form-error">{{ formError }}</div>

        <div class="form-foot">
          <el-button :disabled="submitting" @click="goBack">取消</el-button>
          <el-button type="primary" :loading="submitting" @click="handleSubmit">
            {{ submitting ? '正在创建…' : '创建得到大脑导入任务' }}
          </el-button>
        </div>
      </div>

      <aside class="card info-card">
        <h2 class="section-title">接口与只读边界</h2>
        <ul class="info-list">
          <li>
            <span class="info-key">创建 / 列表</span>
            <span class="info-value mono">POST /biji/imports · GET /biji/imports</span>
          </li>
          <li>
            <span class="info-key">详情 / 重试</span>
            <span class="info-value mono">GET /biji/imports/{job_id} · POST .../retry-failed</span>
          </li>
          <li>
            <span class="info-key">配额</span>
            <span class="info-value mono">GET /biji/quota（脱敏只读摘要）</span>
          </li>
          <li>
            <span class="info-key">权限</span>
            <span class="info-value mono">integration.manage</span>
          </li>
          <li>
            <span class="info-key">幂等</span>
            <span class="info-value">创建请求携带 <span class="mono">Idempotency-Key</span>（8–64 字符）</span>
          </li>
          <li>
            <span class="info-key">只读边界</span>
            <span class="info-value">
              仅调用得到大脑只读接口；<b>无写回文章/写笔记端点</b>，不作为发布通道；上游失败返回
              <span class="mono">50003</span>，不返回 API Key 与原始报文。
            </span>
          </li>
        </ul>
        <p class="contract-note">
          字段与枚举对齐 <span class="mono">contracts/admin.yaml {{ adminContractVersion }}</span>；字段映射、游标沉淀与配额退避策略待 P2-16。
        </p>
      </aside>
    </div>
  </section>
</template>

<style scoped>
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
}

.sub {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin: var(--space-1) 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.contract-badge {
  padding: 1px var(--space-2);
  color: var(--accent);
  font-size: var(--font-size-2xs);
  background: var(--primary-soft);
  border-radius: var(--radius-sm);
}

.layout-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 300px;
  gap: var(--space-5);
  align-items: start;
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
}

.switch-text {
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.reason-field {
  margin-top: var(--space-5);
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
