<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Refresh } from '@element-plus/icons-vue'
import { getLinkDomainWhitelist, updateLinkDomainWhitelist } from '@/api/links'
import { ApiError } from '@/api/http'
import type { LinkDomainWhitelist } from '@/types'
import { formatDateTime } from '@/utils/format'
import { normalizeDomainRule, type LinkRuleCheck } from '@/utils/link'

const loading = ref(false)
const loadError = ref('')
const saving = ref(false)
const saveError = ref('')
const conflict = ref(false)

const whitelist = ref<LinkDomainWhitelist | null>(null)
const savedDomains = ref<string[]>([])
const editingDomains = ref<string[]>([])
const newDomain = ref('')
const addError = ref('')
const addHint = ref('')
const reason = ref('')

function clearAddState(): void {
  addError.value = ''
  addHint.value = ''
}

const dirty = computed(() => {
  if (savedDomains.value.length !== editingDomains.value.length) return true
  return savedDomains.value.some((domain, index) => domain !== editingDomains.value[index])
})

const addPreview = computed<LinkRuleCheck | null>(() => {
  const text = newDomain.value.trim()
  if (!text) return null
  return normalizeDomainRule(text)
})

async function loadWhitelist(): Promise<void> {
  loading.value = true
  loadError.value = ''
  saveError.value = ''
  conflict.value = false
  try {
    const data = await getLinkDomainWhitelist()
    whitelist.value = data
    savedDomains.value = [...data.domains]
    editingDomains.value = [...data.domains]
    newDomain.value = ''
    addError.value = ''
    addHint.value = ''
  } catch (error) {
    loadError.value = error instanceof ApiError ? error.message : '加载外链域名白名单失败'
  } finally {
    loading.value = false
  }
}

function handleAdd(): void {
  addError.value = ''
  addHint.value = ''
  const text = newDomain.value.trim()
  if (!text) {
    addError.value = '请输入域名后再添加'
    return
  }
  if (editingDomains.value.length >= 200) {
    addError.value = '白名单最多 200 条规则'
    return
  }
  const checked = normalizeDomainRule(text)
  if (!checked.ok) {
    addError.value = checked.message
    return
  }
  if (editingDomains.value.includes(checked.rule)) {
    addError.value = `规则已存在：${checked.rule}`
    return
  }
  editingDomains.value.push(checked.rule)
  if (checked.normalizedFromUrl) {
    addHint.value = `已从链接识别域名并规范化为：${checked.rule}`
  }
  newDomain.value = ''
}

function handleRemove(index: number): void {
  editingDomains.value.splice(index, 1)
  addError.value = ''
  addHint.value = ''
}

function handleReset(): void {
  editingDomains.value = [...savedDomains.value]
  newDomain.value = ''
  addError.value = ''
  addHint.value = ''
  saveError.value = ''
}

async function handleSave(): Promise<void> {
  if (saving.value || !whitelist.value) return
  if (!dirty.value) {
    ElMessage.info('白名单未发生变化')
    return
  }
  saveError.value = ''
  conflict.value = false
  if (reason.value.length > 255) {
    saveError.value = '变更原因长度不能超过 255'
    return
  }
  if (editingDomains.value.length === 0) {
    try {
      await ElMessageBox.confirm(
        '当前白名单为空：保存后将触发 fail-closed，拒绝全部外链的保存与发布（422/42203）。确认清空并保存？',
        '确认清空白名单',
        { type: 'warning', confirmButtonText: '确认清空保存', cancelButtonText: '取消' },
      )
    } catch {
      return
    }
  } else {
    try {
      await ElMessageBox.confirm(
        `确认全量替换外链域名白名单？当前版本 v${whitelist.value.version}，共 ${savedDomains.value.length} → ${editingDomains.value.length} 条规则；变更将递增 version 并写入审计 link.whitelist_update。`,
        '确认更新白名单',
        { type: 'warning', confirmButtonText: '确认更新', cancelButtonText: '取消' },
      )
    } catch {
      return
    }
  }

  saving.value = true
  try {
    const updated = await updateLinkDomainWhitelist({
      domains: [...editingDomains.value],
      confirm: true,
      expected_version: whitelist.value.version,
      ...(reason.value.trim() ? { reason: reason.value.trim() } : {}),
    })
    whitelist.value = updated
    savedDomains.value = [...updated.domains]
    editingDomains.value = [...updated.domains]
    reason.value = ''
    ElMessage.success(`白名单已更新为 v${updated.version}`)
  } catch (error) {
    saveError.value = error instanceof ApiError ? error.message : '更新外链域名白名单失败'
    if (error instanceof ApiError && error.code === 40902) {
      conflict.value = true
    }
  } finally {
    saving.value = false
  }
}

onMounted(() => {
  void loadWhitelist()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>域名白名单</h1>
        <p class="sub">
          外链域名白名单（setting.key=link_domain_whitelist）；全量替换、乐观锁版本与审计
          <span class="mock-badge">阶段 2 切片 · 本地 Mock</span>
        </p>
      </div>
      <div class="page-actions">
        <el-button :icon="Refresh" :loading="loading" :disabled="saving" @click="loadWhitelist">刷新</el-button>
        <el-button type="primary" :loading="saving" :disabled="loading || !dirty" @click="handleSave">
          保存变更
        </el-button>
      </div>
    </header>

    <div v-if="loadError" class="card message-card error-card">
      <span class="message-text">{{ loadError }}</span>
      <div class="message-actions">
        <el-button size="small" type="primary" @click="loadWhitelist">重试加载</el-button>
      </div>
    </div>

    <template v-else>
      <div class="card info-card" v-loading="loading">
        <div class="card-head">
          <h2>当前白名单</h2>
          <span v-if="whitelist" class="head-hint">
            版本 <b class="mono">v{{ whitelist.version }}</b> · 更新于
            {{ formatDateTime(whitelist.updated_at) }}
          </span>
        </div>
        <div class="info-body">
          <el-alert
            v-if="editingDomains.length === 0"
            type="warning"
            :closable="false"
            show-icon
            title="白名单为空（fail-closed）：所有外链的保存、更新与发布均会被拒绝（422/42203）。"
          />
          <el-alert
            v-else
            type="info"
            :closable="false"
            show-icon
            :title="`当前 ${editingDomains.length} 条规则；未命中白名单的外链保存/发布返回 422/42203（fail-closed）。`"
          />
          <ul class="rule-list">
            <li>精确域名：如 <span class="mono">pan.baidu.com</span>，仅匹配该 host；</li>
            <li>通配子域名：如 <span class="mono">*.aliyundrive.com</span>，匹配其子域名（不含根域名本身）；</li>
            <li>外链仅支持 <span class="mono">http/https</span>；白名单禁止 IP 地址与 userinfo（@）；</li>
            <li>白名单全量替换，最多 200 条；空数组表示 fail-closed 拒绝全部外链。</li>
          </ul>
        </div>
      </div>

      <div class="card">
        <div class="card-head">
          <h2>域名规则（{{ editingDomains.length }} / 200）</h2>
          <span v-if="dirty" class="dirty-tag">有未保存变更</span>
          <el-button
            v-if="dirty"
            text
            size="small"
            class="head-right"
            :disabled="saving"
            @click="handleReset"
          >
            放弃变更
          </el-button>
        </div>

        <div class="add-bar">
          <el-input
            v-model="newDomain"
            class="add-input"
            maxlength="255"
            clearable
            placeholder="输入域名或粘贴 http(s):// 链接识别 host，如 pan.baidu.com 或 *.example.com"
            :disabled="saving"
            @keyup.enter="handleAdd"
            @clear="clearAddState"
          />
          <el-button type="primary" plain :disabled="saving" @click="handleAdd">添加域名</el-button>
          <span v-if="addPreview" class="add-preview" :class="{ bad: !addPreview.ok }">
            {{ addPreview.ok ? `将规范化为：${addPreview.rule}` : addPreview.message }}
          </span>
        </div>
        <div v-if="addError" class="inline-error">{{ addError }}</div>
        <div v-if="addHint" class="inline-hint">{{ addHint }}</div>

        <el-table :data="editingDomains" empty-text="白名单为空（fail-closed 拒绝全部外链）">
          <el-table-column type="index" label="#" width="60" />
          <el-table-column label="域名规则" min-width="260">
            <template #default="{ row }">
              <span class="mono domain-text">{{ row }}</span>
              <span v-if="row.startsWith('*.')" class="wildcard-tag">通配子域名</span>
              <span v-else class="exact-tag">精确匹配</span>
            </template>
          </el-table-column>
          <el-table-column label="状态" width="120">
            <template #default="{ row }">
              <span v-if="savedDomains.includes(row)" class="state-saved">已保存</span>
              <span v-else class="state-new">新增</span>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="90" align="right">
            <template #default="{ $index }">
              <el-button link type="danger" size="small" :disabled="saving" @click="handleRemove($index)">
                删除
              </el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div v-if="saveError" class="card error-card-inline">
        <span class="save-error">{{ saveError }}</span>
        <el-button v-if="conflict" size="small" type="primary" @click="loadWhitelist">重新加载最新版本</el-button>
      </div>

      <div class="card footer-card">
        <div class="footer-body">
          <label class="reason-field">
            <span class="field-label">变更原因（reason，可选，写入审计 link.whitelist_update）</span>
            <el-input
              v-model="reason"
              type="textarea"
              :rows="2"
              maxlength="255"
              show-word-limit
              placeholder="如：新增夸克网盘域名；移除下线域名"
              :disabled="saving"
            />
          </label>
          <div class="footer-actions">
            <span class="footer-hint">
              保存需二次确认；携带 <span class="mono">expected_version</span> 乐观锁，版本冲突返回
              <span class="mono">409/40902</span>。
            </span>
            <el-button :disabled="saving || !dirty" @click="handleReset">重置</el-button>
            <el-button type="primary" :loading="saving" :disabled="!dirty" @click="handleSave">
              保存白名单变更
            </el-button>
          </div>
        </div>
      </div>
    </template>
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

.head-hint {
  margin-left: auto;
  color: var(--muted);
  font-size: var(--font-size-2xs);
}

.head-hint b {
  color: var(--text);
}

.info-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  padding: var(--space-5) var(--space-6);
}

.rule-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-1);
  padding-left: 18px;
  margin: 0;
  color: var(--text-2);
  font-size: var(--font-size-xs);
  line-height: 1.7;
}

.dirty-tag {
  padding: 1px var(--space-2);
  margin-left: var(--space-2);
  color: var(--amber);
  font-size: var(--font-size-2xs);
  background: var(--amber-soft);
  border-radius: var(--radius-sm);
}

.head-right {
  margin-left: auto;
}

.add-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
  padding: var(--space-4) var(--space-6);
  border-bottom: 1px solid var(--line-2);
}

.add-input {
  width: 420px;
  max-width: 100%;
}

.add-preview {
  color: var(--green);
  font-size: var(--font-size-2xs);
}

.add-preview.bad {
  color: var(--red);
}

.inline-error {
  padding: var(--space-2) var(--space-6);
  color: var(--red);
  font-size: var(--font-size-xs);
}

.inline-hint {
  padding: var(--space-2) var(--space-6);
  color: var(--green);
  font-size: var(--font-size-xs);
}

.domain-text {
  color: var(--text);
  font-size: var(--font-size-sm);
}

.wildcard-tag,
.exact-tag {
  margin-left: var(--space-3);
  padding: 0 var(--space-1);
  font-size: var(--font-size-2xs);
  border-radius: var(--radius-sm);
}

.wildcard-tag {
  color: var(--violet);
  background: var(--violet-soft);
}

.exact-tag {
  color: var(--text-2);
  background: var(--panel-2);
  border: 1px solid var(--line);
}

.state-saved {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.state-new {
  color: var(--amber);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.error-card-inline {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-4);
  padding: var(--space-4) var(--space-6);
  color: var(--red);
  font-size: var(--font-size-sm);
  background: var(--red-soft);
}

.save-error {
  color: var(--red);
}

.footer-body {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  padding: var(--space-5) var(--space-6);
}

.reason-field {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.field-label {
  color: var(--text-2);
  font-size: var(--font-size-xs);
}

.footer-actions {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.footer-hint {
  flex: 1;
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
}

.message-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-4);
  padding: var(--space-8) var(--space-6);
  min-height: 120px;
}

.error-card .message-text {
  color: var(--red);
  font-size: var(--font-size-sm);
}

.message-actions {
  display: flex;
  gap: var(--space-3);
}
</style>
