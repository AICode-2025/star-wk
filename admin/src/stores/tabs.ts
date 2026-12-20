import { computed, ref } from 'vue'
import { defineStore } from 'pinia'

const STORAGE_KEY = 'xcwk-admin-tabs'
/** 固定页签：始终保留且排在最前，不可关闭 */
const AFFIX_PATH = '/dashboard'
/** 不进入 keep-alive 的视图（工作台数据每次进入需要刷新，避免展示旧指标） */
const NO_CACHE_COMPONENTS = new Set(['DashboardView'])

export interface TabView {
  /** 路由 path，页签唯一键 */
  path: string
  /** 最近一次访问的完整地址（含 query） */
  fullPath: string
  title: string
  /** 组件文件名（SFC 编译产物 __name），与 keep-alive include 匹配 */
  cacheName?: string
  affix?: boolean
}

function readTabs(): TabView[] {
  try {
    const raw = window.sessionStorage.getItem(STORAGE_KEY)
    if (!raw) return []
    const parsed = JSON.parse(raw) as unknown
    if (!Array.isArray(parsed)) return []
    return parsed.filter(
      (item): item is TabView =>
        !!item &&
        typeof (item as TabView).path === 'string' &&
        typeof (item as TabView).title === 'string' &&
        typeof (item as TabView).fullPath === 'string',
    )
  } catch {
    // sessionStorage 不可用或数据损坏时按空页签列表处理
    return []
  }
}

function writeTabs(tabs: TabView[]): void {
  try {
    window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(tabs))
  } catch {
    // 隐私模式等场景写入失败时忽略，仅在当前会话内生效
  }
}

export const useTabsStore = defineStore('tabs', () => {
  const tabs = ref<TabView[]>(readTabs())
  /** 刷新当前页时临时剔除的缓存名，用于让 keep-alive 丢弃旧实例 */
  const cacheExcluded = ref<string[]>([])

  const cachedNames = computed<string[]>(() => {
    const names = new Set<string>()
    for (const tab of tabs.value) {
      if (tab.cacheName && !cacheExcluded.value.includes(tab.cacheName)) names.add(tab.cacheName)
    }
    return Array.from(names)
  })

  function persist(): void {
    writeTabs(tabs.value)
  }

  function addTab(tab: TabView): void {
    const cacheName =
      tab.cacheName && !NO_CACHE_COMPONENTS.has(tab.cacheName) ? tab.cacheName : undefined
    const existing = tabs.value.find((item) => item.path === tab.path)
    if (existing) {
      existing.fullPath = tab.fullPath
      existing.title = tab.title
      if (cacheName) existing.cacheName = cacheName
    } else {
      tabs.value.push({
        path: tab.path,
        fullPath: tab.fullPath,
        title: tab.title,
        cacheName,
        affix: tab.path === AFFIX_PATH,
      })
    }
    persist()
  }

  /** 关闭单个页签；固定页签与不存在路径返回 false */
  function closeTab(path: string): boolean {
    const index = tabs.value.findIndex((item) => item.path === path)
    if (index < 0 || tabs.value[index].affix) return false
    tabs.value.splice(index, 1)
    persist()
    return true
  }

  function closeOthers(path: string): void {
    tabs.value = tabs.value.filter((item) => item.affix || item.path === path)
    persist()
  }

  function closeAll(): void {
    tabs.value = tabs.value.filter((item) => item.affix)
    persist()
  }

  function setCacheExcluded(name: string, excluded: boolean): void {
    if (excluded) {
      if (!cacheExcluded.value.includes(name)) cacheExcluded.value.push(name)
    } else {
      cacheExcluded.value = cacheExcluded.value.filter((item) => item !== name)
    }
  }

  function reset(): void {
    tabs.value = []
    cacheExcluded.value = []
    persist()
  }

  return {
    tabs,
    cachedNames,
    addTab,
    closeTab,
    closeOthers,
    closeAll,
    setCacheExcluded,
    reset,
  }
})