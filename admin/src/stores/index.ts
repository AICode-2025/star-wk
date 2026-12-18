import { createPinia } from 'pinia'

export const pinia = createPinia()

export { useUserStore } from './user'
export { useAppStore } from './app'
export { useTabsStore } from './tabs'
