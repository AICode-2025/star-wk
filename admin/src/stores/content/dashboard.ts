import { defineStore } from 'pinia'
import { ref } from 'vue'
import {
  contentFlowErrorText,
  getDashboardSummary,
  type DashboardSummary,
} from '@/api/content-flow'

/** BullFlow 工作台页状态（Pinia 替换原 React 页面级数据流） */
export const useContentDashboardStore = defineStore('content-dashboard', () => {
  const summary = ref<DashboardSummary | null>(null)
  const loading = ref(false)
  const loaded = ref(false)
  const error = ref('')

  async function load(recentLimit = 5): Promise<void> {
    loading.value = true
    error.value = ''
    try {
      const data = await getDashboardSummary(recentLimit)
      summary.value = data
      loaded.value = true
    } catch (err) {
      error.value = contentFlowErrorText(err, '加载工作台数据失败')
    } finally {
      loading.value = false
    }
  }

  return { summary, loading, loaded, error, load }
})
