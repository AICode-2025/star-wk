import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import {
  contentFlowErrorText,
  listCreditTransactions,
  type CreditTransaction,
} from '@/api/content-flow'

export type BillingBizTypeFilter = '' | 'chat' | 'article' | 'image' | 'video' | 'distribution' | 'grant_addon' | 'grant_subscription' | 'admin_adjust'

/** BullFlow 积分/用量明细页状态（筛选、分页与列表统一收口） */
export const useContentBillingStore = defineStore('content-billing', () => {
  const items = ref<CreditTransaction[]>([])
  const total = ref(0)
  const page = ref(1)
  const pageSize = ref(20)
  const bizType = ref<BillingBizTypeFilter>('')
  const loading = ref(false)
  const loaded = ref(false)
  const error = ref('')

  const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize.value)))

  async function load(): Promise<void> {
    loading.value = true
    error.value = ''
    try {
      const data = await listCreditTransactions({
        page: page.value,
        page_size: pageSize.value,
        biz_type: bizType.value || undefined,
      })
      items.value = data.items
      total.value = data.total
      loaded.value = true
    } catch (err) {
      error.value = contentFlowErrorText(err, '加载用量明细失败')
    } finally {
      loading.value = false
    }
  }

  function setBizType(next: BillingBizTypeFilter): Promise<void> {
    if (bizType.value === next) return Promise.resolve()
    bizType.value = next
    page.value = 1
    return load()
  }

  function setPage(next: number): Promise<void> {
    if (next < 1 || next > pages.value) return Promise.resolve()
    page.value = next
    return load()
  }

  return { items, total, page, pageSize, bizType, loading, loaded, error, pages, load, setBizType, setPage }
})
