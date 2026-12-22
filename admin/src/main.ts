import { createApp } from 'vue'
import ElementPlus from 'element-plus'
import zhCn from 'element-plus/es/locale/lang/zh-cn'
import 'element-plus/dist/index.css'
import './styles/tokens.css'
import './styles/base.css'
import './styles/page.css'
import './views/content/content-ui.css'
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
// 中文 locale；每页条数选择器保持只显示数字（不显示「条/页」后缀）
app.use(ElementPlus, {
  locale: { ...zhCn, el: { ...zhCn.el, pagination: { ...zhCn.el.pagination, pagesize: '' } } },
})
app.mount('#app')
