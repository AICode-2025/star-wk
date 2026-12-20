import { computed, ref, type Ref } from 'vue'
import { apiErrorText } from '@/utils/errors'

export interface ListResponse<T> {
  list: T[]
  total: number
  page?: number
  page_size?: number
}

export interface UseListStateOptions<T, A extends unknown[] = []> {
  /** 请求成功且结果为空时显示的空态文案 */
  emptyText?: string
  /** 请求失败时的兜底错误文案 */
  errorFallback?: string
  /** 仅最新请求成功时执行：用于分页回写、清空勾选等副作用 */
  onSuccess?: (data: ListResponse<T>, args: A) => void
}

/**
 * 列表请求状态统一封装：
 * - 失败保留上一次数据，不清空 list / total；
 * - 记录最近一次查询参数，retry 重新执行同一查询；
 * - 仅请求成功且结果为空时 isEmpty 为 true，首屏失败走错误态而非空态。
 */
export function useListState<T, A extends unknown[] = []>(
  fetcher: (...args: A) => Promise<ListResponse<T>>,
  options: UseListStateOptions<T, A> = {},
) {
  const loading = ref(false)
  const error = ref('')
  const list = ref([]) as Ref<T[]>
  const total = ref(0)
  const loaded = ref(false)
  let lastArgs: A | null = null
  let requestSeq = 0

  async function load(...args: A): Promise<void> {
    const seq = ++requestSeq
    lastArgs = args
    loading.value = true
    let data: ListResponse<T> | null = null
    try {
      data = await fetcher(...args)
    } catch (err) {
      if (seq !== requestSeq) return
      error.value = apiErrorText(err, options.errorFallback ?? '列表加载失败')
      return
    } finally {
      if (seq === requestSeq) loading.value = false
    }
    if (seq !== requestSeq || !data) return
    list.value = data.list
    total.value = data.total
    loaded.value = true
    error.value = ''
    options.onSuccess?.(data, args)
  }

  /** 重试最近一次查询（沿用最近一次查询参数） */
  function retry(): Promise<void> {
    return load(...((lastArgs ?? []) as A))
  }

  /** 仅请求成功且结果为空时为 true；失败或加载中不显示空态 */
  const isEmpty = computed(() => loaded.value && !loading.value && !error.value && list.value.length === 0)

  /** 表格空态文案：成功空结果显示业务空态，首屏失败显示错误态，加载中/有旧数据时留空 */
  const tableEmptyText = computed(() => {
    if (isEmpty.value) return options.emptyText ?? '暂无数据'
    if (error.value && list.value.length === 0) return '加载失败，请点击重试'
    return ''
  })

  return {
    loading,
    error,
    list,
    total,
    loaded,
    isEmpty,
    tableEmptyText,
    load,
    retry,
  }
}
