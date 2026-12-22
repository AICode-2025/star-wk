import { defineStore } from 'pinia'
import { ref } from 'vue'
import {
  createCompany,
  deleteCompany,
  listCompanies,
  updateCompany,
  contentFlowErrorText,
  type Company,
  type CompanyCreatePayload,
} from '@/api/content-flow'

/** BullFlow 企业信息页状态（原 React 本地状态收口为 Pinia） */
export const useContentCompanyStore = defineStore('content-company', () => {
  const company = ref<Company | null>(null)
  const loading = ref(false)
  const loaded = ref(false)
  const error = ref('')
  const saving = ref(false)
  const deleting = ref(false)

  async function load(): Promise<void> {
    loading.value = true
    error.value = ''
    try {
      const res = await listCompanies({ page: 1, page_size: 1 })
      company.value = res.items[0] ?? null
      loaded.value = true
    } catch (err) {
      error.value = contentFlowErrorText(err, '加载企业信息失败')
    } finally {
      loading.value = false
    }
  }

  async function save(payload: CompanyCreatePayload): Promise<Company> {
    saving.value = true
    try {
      if (company.value) {
        const updated = await updateCompany(company.value.id, payload)
        company.value = updated
        return updated
      }
      const created = await createCompany(payload)
      company.value = created
      return created
    } finally {
      saving.value = false
    }
  }

  async function remove(): Promise<void> {
    if (!company.value) return
    deleting.value = true
    try {
      await deleteCompany(company.value.id)
      company.value = null
    } finally {
      deleting.value = false
    }
  }

  return { company, loading, loaded, error, saving, deleting, load, save, remove }
})
