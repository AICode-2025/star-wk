<template>
  <NuxtLayout>
    <div class="page-container">
      <section class="state-panel">
        <p class="kicker">ERROR · {{ error.statusCode || 404 }}</p>
        <h1 class="state-title">{{ error.statusCode === 404 ? '页面不存在' : '页面加载失败' }}</h1>
        <p class="state-desc">{{ error.statusCode === 404 ? '你访问的内容不存在或已下线。' : '页面暂时无法访问，请稍后重试。' }}</p>
        <button type="button" class="btn btn--primary" @click="goHome">返回首页</button>
      </section>
    </div>
  </NuxtLayout>
</template>

<script setup lang="ts">
const props = defineProps<{
  error: {
    statusCode?: number
    statusMessage?: string
    message?: string
  }
}>()

const site = useSiteConfig()
const title = props.error.statusCode === 404 ? '页面不存在' : '页面加载失败'

useHead({
  htmlAttrs: { lang: 'zh-CN' },
  title: `${title} - ${site.siteName}`,
  meta: [
    { name: 'robots', content: 'noindex,follow' }
  ]
})

function goHome(): void {
  clearError({ redirect: '/' })
}
</script>
