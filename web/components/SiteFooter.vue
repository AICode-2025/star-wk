<template>
  <footer class="site-footer">
    <div class="site-footer__inner">
      <div class="site-footer__brand">
        <span class="brand__mark brand__mark--sm">星</span>
        <div>
          <p class="site-footer__name">{{ site.siteName }}</p>
          <p class="site-footer__desc">{{ site.siteDescription }}</p>
        </div>
      </div>
      <div class="site-footer__links">
        <NuxtLink to="/resources" class="site-footer__link">素材库</NuxtLink>
        <NuxtLink to="/articles" class="site-footer__link">资讯</NuxtLink>
        <NuxtLink to="/weeklies" class="site-footer__link">周报</NuxtLink>
        <NuxtLink to="/categories" class="site-footer__link">分类</NuxtLink>
        <NuxtLink to="/tags" class="site-footer__link">标签</NuxtLink>
        <a href="/sitemap.xml" class="site-footer__link">Sitemap</a>
        <a href="/rss.xml" class="site-footer__link">RSS</a>
        <a href="/llms.txt" class="site-footer__link">llms.txt</a>
      </div>
    </div>
    <div class="site-footer__inner site-footer__bottom">
      <span>© {{ year }} {{ site.siteName }}</span>
      <span>公开内容索引与结构化摘要仅用于提升可抓取性，不保证搜索排名或 AI 引用。</span>
    </div>
  </footer>
</template>

<script setup lang="ts">
const site = useSiteConfig()
const year = new Date().getFullYear()
</script>
