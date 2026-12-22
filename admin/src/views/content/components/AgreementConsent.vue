<script setup lang="ts">
import { ref } from 'vue'
import { Refresh } from '@element-plus/icons-vue'
import { contentFlowErrorText, fetchLegalMarkdown, type LegalDocKey } from '@/api/content-flow'
import ContentMarkdown from './ContentMarkdown.vue'

withDefaults(
  defineProps<{
    modelValue: boolean
    action?: 'login' | 'register'
  }>(),
  { action: 'login' },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
}>()

const dialogOpen = ref(false)
const docKey = ref<LegalDocKey>('agreement')
const docTitle = ref('用户协议')
const docContent = ref('')
const docLoading = ref(false)
const docError = ref('')

async function openDoc(key: LegalDocKey, title: string): Promise<void> {
  docKey.value = key
  docTitle.value = title
  dialogOpen.value = true
  docLoading.value = true
  docError.value = ''
  docContent.value = ''
  try {
    docContent.value = await fetchLegalMarkdown(key)
  } catch (err) {
    docError.value = contentFlowErrorText(err, '协议文档加载失败')
  } finally {
    docLoading.value = false
  }
}

async function retryDoc(): Promise<void> {
  await openDoc(docKey.value, docTitle.value)
}

function handleClose(): void {
  dialogOpen.value = false
}
</script>

<template>
  <div class="agreement">
    <label class="agreement-label">
      <input
        type="checkbox"
        class="agreement-checkbox"
        :checked="modelValue"
        @change="emit('update:modelValue', ($event.target as HTMLInputElement).checked)"
      />
      <span>
        {{ action === 'register' ? '注册即表示您已阅读并同意' : '登录即表示您已阅读并同意' }}
        <button type="button" class="agreement-link" @click.prevent="openDoc('agreement', '用户协议')">
          《用户协议》
        </button>
        和
        <button type="button" class="agreement-link" @click.prevent="openDoc('privacy', '隐私政策')">
          《隐私政策》
        </button>
      </span>
    </label>

    <el-dialog v-model="dialogOpen" :title="docTitle" width="720px" top="8vh">
      <div class="doc-body">
        <div v-if="docLoading" class="content-state">
          <el-icon class="is-loading content-state-icon"><Refresh /></el-icon>
          <span>加载中…</span>
        </div>
        <div v-else-if="docError" class="content-state is-error">
          <span>{{ docError }}</span>
          <el-button :icon="Refresh" size="small" @click="retryDoc">重试</el-button>
        </div>
        <ContentMarkdown v-else :content="docContent" />
      </div>
      <template #footer>
        <el-button type="primary" @click="handleClose">我已阅读</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped>
.agreement-label {
  display: flex;
  align-items: flex-start;
  gap: var(--space-2);
  color: var(--muted);
  font-size: var(--font-size-2xs);
  line-height: 1.6;
  cursor: pointer;
}

.agreement-checkbox {
  margin-top: 2px;
  accent-color: var(--primary);
}

.agreement-link {
  padding: 0;
  color: var(--primary);
  font-size: inherit;
  background: transparent;
  border: 0;
  cursor: pointer;
}

.agreement-link:hover {
  text-decoration: underline;
}

.doc-body {
  max-height: 65vh;
  min-height: 200px;
  overflow-y: auto;
}
</style>
