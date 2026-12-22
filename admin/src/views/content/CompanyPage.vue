<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Check, Delete, Document, Link, Location, Message, OfficeBuilding, Phone } from '@element-plus/icons-vue'
import { contentFlowErrorText, type Company, type CompanyCreatePayload } from '@/api/content-flow'
import { useContentCompanyStore } from '@/stores/content'

type TabKey = 'basic' | 'contact' | 'intro'

const store = useContentCompanyStore()

const activeTab = ref<TabKey>('basic')
const nameError = ref('')
const form = reactive({
  name: '',
  description: '',
  industry: '',
  website: '',
  contactEmail: '',
  contactPhone: '',
  address: '',
})

function trimOrUndefined(value: string): string | undefined {
  const trimmed = value.trim()
  return trimmed || undefined
}

function fillForm(company: Company | null): void {
  form.name = company?.name ?? ''
  form.description = company?.description ?? ''
  form.industry = company?.industry ?? ''
  form.website = company?.website ?? ''
  form.contactEmail = company?.contact_email ?? ''
  form.contactPhone = company?.contact_phone ?? ''
  form.address = company?.address ?? ''
  nameError.value = ''
}

watch(
  () => store.company,
  (company) => {
    if (store.loaded) fillForm(company)
  },
)

onMounted(() => {
  void store.load()
})

async function handleSubmit(): Promise<void> {
  if (store.saving) return
  const trimmed = form.name.trim()
  if (!trimmed) {
    nameError.value = '请填写企业名称'
    activeTab.value = 'basic'
    return
  }
  nameError.value = ''
  const existed = Boolean(store.company)
  const payload: CompanyCreatePayload = {
    name: trimmed,
    description: trimOrUndefined(form.description),
    industry: trimOrUndefined(form.industry),
    website: trimOrUndefined(form.website),
    contact_email: trimOrUndefined(form.contactEmail),
    contact_phone: trimOrUndefined(form.contactPhone),
    address: trimOrUndefined(form.address),
  }
  try {
    const saved = await store.save(payload)
    fillForm(saved)
    ElMessage.success(existed ? '企业信息已更新' : '企业信息已创建')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '保存失败，请稍后重试'))
  }
}

async function handleDelete(): Promise<void> {
  if (!store.company || store.deleting) return
  try {
    await ElMessageBox.confirm(
      `确定删除企业「${store.company.name}」吗？删除后相关信息将无法恢复。`,
      '删除企业信息',
      { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  try {
    await store.remove()
    fillForm(null)
    ElMessage.success('企业信息已删除')
  } catch (err) {
    ElMessage.error(contentFlowErrorText(err, '删除失败，请稍后重试'))
  }
}
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>企业信息</h1>
        <p class="sub">维护公司基本信息，作为 AI 内容生成的基础上下文</p>
      </div>
      <div class="page-actions">
        <el-button
          v-if="store.company"
          type="danger"
          plain
          :icon="Delete"
          :disabled="store.saving || store.deleting"
          :loading="store.deleting"
          @click="handleDelete"
        >
          删除
        </el-button>
        <el-button
          type="primary"
          :icon="Check"
          :loading="store.saving"
          :disabled="store.loading"
          @click="handleSubmit"
        >
          保存
        </el-button>
      </div>
    </header>

    <el-alert v-if="store.error" type="error" :closable="false" show-icon>
      <template #title>
        <span>{{ store.error }}</span>
        <el-button link type="primary" class="alert-retry" @click="store.load()">重试</el-button>
      </template>
    </el-alert>

    <div v-if="store.loading && !store.loaded" class="card">
      <div class="card-body">
        <el-skeleton :rows="6" animated />
      </div>
    </div>

    <div v-else class="card">
      <div class="card-body">
        <el-tabs v-model="activeTab">
          <el-tab-pane label="基础信息" name="basic">
            <div class="section-head">
              <span class="section-icon"><el-icon><OfficeBuilding /></el-icon></span>
              <div>
                <h2>基础信息</h2>
                <p>公司的核心识别信息</p>
              </div>
            </div>
            <el-form label-position="top" class="form-grid">
              <el-form-item label="企业名称" required :error="nameError">
                <el-input
                  v-model="form.name"
                  autocomplete="organization"
                  placeholder="例如：北京示例科技有限公司"
                  @input="nameError = ''"
                />
              </el-form-item>
              <el-form-item label="所属行业">
                <el-input v-model="form.industry" placeholder="例如：跨境电商 / SaaS / 内容" />
              </el-form-item>
              <el-form-item class="span-2">
                <template #label>
                  <span class="label-with-icon"><el-icon><Link /></el-icon>官网地址</span>
                </template>
                <el-input v-model="form.website" type="url" placeholder="https://" />
              </el-form-item>
            </el-form>
          </el-tab-pane>

          <el-tab-pane label="联系方式" name="contact">
            <div class="section-head">
              <span class="section-icon is-green"><el-icon><Phone /></el-icon></span>
              <div>
                <h2>联系方式</h2>
                <p>公司对外联系信息</p>
              </div>
            </div>
            <el-form label-position="top" class="form-grid">
              <el-form-item>
                <template #label>
                  <span class="label-with-icon"><el-icon><Message /></el-icon>联系邮箱</span>
                </template>
                <el-input
                  v-model="form.contactEmail"
                  type="email"
                  autocomplete="email"
                  placeholder="contact@example.com"
                />
              </el-form-item>
              <el-form-item>
                <template #label>
                  <span class="label-with-icon"><el-icon><Phone /></el-icon>联系电话</span>
                </template>
                <el-input v-model="form.contactPhone" type="tel" placeholder="+86 ..." />
              </el-form-item>
              <el-form-item class="span-2">
                <template #label>
                  <span class="label-with-icon"><el-icon><Location /></el-icon>办公地址</span>
                </template>
                <el-input v-model="form.address" placeholder="完整办公地址" />
              </el-form-item>
            </el-form>
          </el-tab-pane>

          <el-tab-pane label="公司介绍" name="intro">
            <div class="section-head">
              <span class="section-icon is-gold"><el-icon><Document /></el-icon></span>
              <div>
                <h2>公司介绍</h2>
                <p>详细描述，用于 AI 内容生成时的上下文参考</p>
              </div>
            </div>
            <el-form label-position="top">
              <el-form-item label="公司介绍">
                <el-input
                  v-model="form.description"
                  type="textarea"
                  :rows="10"
                  placeholder="公司背景、主营业务、核心优势、文化价值观、目标市场……"
                />
              </el-form-item>
            </el-form>
          </el-tab-pane>
        </el-tabs>
      </div>
    </div>
  </section>
</template>

<style scoped>
.alert-retry {
  margin-left: var(--space-4);
}

.section-head {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  margin-bottom: var(--space-6);
}

.section-head h2 {
  margin: 0;
  color: var(--text);
  font-size: var(--font-size-section);
  font-weight: var(--font-weight-semibold);
}

.section-head p {
  margin: 2px 0 0;
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.section-icon {
  display: grid;
  place-items: center;
  width: 34px;
  height: 34px;
  color: var(--primary-deep);
  font-size: 17px;
  background: var(--primary-soft);
  border-radius: var(--radius-sm);
}

.section-icon.is-green {
  color: var(--green);
  background: var(--green-soft);
}

.section-icon.is-gold {
  color: var(--gold);
  background: var(--violet-soft);
}

.form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0 var(--space-6);
}

.form-grid .span-2 {
  grid-column: 1 / -1;
}

.label-with-icon {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
}

@media (max-width: 900px) {
  .form-grid {
    grid-template-columns: 1fr;
  }
}
</style>
