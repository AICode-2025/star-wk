import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { fetchMe, login as loginApi, logout as logoutApi } from '@/api/auth'
import type { CurrentAdmin, LoginRequest, PermissionCode } from '@/types'

export const useUserStore = defineStore('user', () => {
  const admin = ref<CurrentAdmin | null>(null)
  const restoring = ref(false)
  let restorePromise: Promise<boolean> | null = null

  const isLoggedIn = computed(() => admin.value !== null)
  const permissions = computed<PermissionCode[]>(() => admin.value?.permissions ?? [])
  const displayName = computed(
    () => admin.value?.display_name?.trim() || admin.value?.username || '',
  )
  const activeRoles = computed(
    () => admin.value?.roles.filter((role) => role.status === 'active') ?? [],
  )
  const roleNames = computed(() => activeRoles.value.map((role) => role.name))

  async function login(payload: LoginRequest): Promise<void> {
    const data = await loginApi(payload)
    admin.value = data.admin
  }

  /** 恢复 Session：GET /adminapi/auth/me（无 Session 时返回 false） */
  function restore(): Promise<boolean> {
    if (admin.value) return Promise.resolve(true)
    if (restorePromise) return restorePromise
    restoring.value = true
    restorePromise = (async () => {
      try {
        admin.value = await fetchMe()
        return true
      } catch {
        // 未登录或 Session 失效时静默回到未登录态，由登录页引导
        admin.value = null
        return false
      } finally {
        restoring.value = false
        restorePromise = null
      }
    })()
    return restorePromise
  }

  async function logout(): Promise<void> {
    try {
      await logoutApi()
    } catch {
      // Session 可能已失效，本地状态仍需清理
    } finally {
      admin.value = null
    }
  }

  function clearSession(): void {
    admin.value = null
  }

  function hasPermission(required: string | string[]): boolean {
    if (!admin.value) return false
    const codes = Array.isArray(required) ? required : [required]
    return codes.some((code) => permissions.value.includes(code as PermissionCode))
  }

  return {
    admin,
    restoring,
    isLoggedIn,
    permissions,
    displayName,
    activeRoles,
    roleNames,
    login,
    restore,
    logout,
    clearSession,
    hasPermission,
  }
})
