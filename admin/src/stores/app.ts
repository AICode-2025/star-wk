import { ref } from 'vue'
import { defineStore } from 'pinia'

const SIDEBAR_STORAGE_KEY = 'xcwk-admin-sidebar-collapsed'

function readCollapsed(): boolean {
  try {
    return window.localStorage.getItem(SIDEBAR_STORAGE_KEY) === '1'
  } catch {
    // localStorage 不可用时按默认展开处理
    return false
  }
}

function writeCollapsed(value: boolean): void {
  try {
    window.localStorage.setItem(SIDEBAR_STORAGE_KEY, value ? '1' : '0')
  } catch {
    // 隐私模式等场景写入失败时忽略，仅在当前会话内生效
  }
}

export type RoutePhase = 'idle' | 'loading' | 'done'

export const useAppStore = defineStore('app', () => {
  const siteTitle = ref(import.meta.env.VITE_APP_TITLE || '星辰微库')
  const sidebarCollapsed = ref(readCollapsed())
  /** 顶部路由进度条状态：路由守卫 loading → 完成 done → 淡出 idle */
  const routePhase = ref<RoutePhase>('idle')
  let routeTimer: number | undefined

  function toggleSidebar(): void {
    sidebarCollapsed.value = !sidebarCollapsed.value
    writeCollapsed(sidebarCollapsed.value)
  }

  function routeStart(): void {
    if (routeTimer !== undefined) {
      window.clearTimeout(routeTimer)
      routeTimer = undefined
    }
    routePhase.value = 'loading'
  }

  function routeFinish(): void {
    if (routePhase.value === 'idle') return
    routePhase.value = 'done'
    if (routeTimer !== undefined) window.clearTimeout(routeTimer)
    routeTimer = window.setTimeout(() => {
      routePhase.value = 'idle'
      routeTimer = undefined
    }, 320)
  }

  return { siteTitle, sidebarCollapsed, routePhase, toggleSidebar, routeStart, routeFinish }
})