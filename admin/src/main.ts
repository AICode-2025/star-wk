import { createApp } from 'vue'
import ElementPlus from 'element-plus'
import 'element-plus/dist/index.css'
import './styles/tokens.css'
import './styles/base.css'
import './styles/page.css'
import App from './App.vue'
import router from './router'
import { pinia, useUserStore, useTabsStore } from './stores'
import { setUnauthorizedHandler } from './api/http'

const app = createApp(App)
app.use(pinia)

// 401：清会话并跳登录页（保留原地址供登录后返回）；/auth/me 的 401 由路由守卫处理跳转
setUnauthorizedHandler(({ path }) => {
  const userStore = useUserStore()
  userStore.clearSession()
  useTabsStore(pinia).reset()
  if (path === '/auth/me') return
  const current = router.currentRoute.value
  if (current.path !== '/login') {
    void router.replace({ path: '/login', query: { redirect: current.fullPath } })
  }
})

app.use(router)
app.use(ElementPlus)
app.mount('#app')
