<template>
  <header class="site-header">
    <div class="site-header__inner">
      <NuxtLink to="/" class="brand" aria-label="返回首页">
        <span class="brand__mark">星</span>
        <span class="brand__text">{{ site.siteName }}</span>
      </NuxtLink>
      <nav class="site-nav" aria-label="主导航">
        <NuxtLink
          v-for="item in navItems"
          :key="item.to"
          :to="item.to"
          class="site-nav__link"
          :class="{ 'site-nav__link--active': isActive(item.to) }"
        >
          {{ item.label }}
        </NuxtLink>
      </nav>
    </div>
  </header>
</template>

<script setup lang="ts">
const route = useRoute()
const site = useSiteConfig()

const navItems = [
  { to: '/', label: '首页' },
  { to: '/resources', label: '素材' },
  { to: '/articles', label: '资讯' },
  { to: '/weeklies', label: '周报' },
  { to: '/categories', label: '分类' },
  { to: '/tags', label: '标签' },
  { to: '/search', label: '搜索' }
]

function isActive(to: string): boolean {
  if (to === '/') return route.path === '/'
  return route.path === to || route.path.startsWith(to + '/')
}
</script>
