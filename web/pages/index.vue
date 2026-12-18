<template>
  <div class="page-container">
    <section class="hero">
      <div class="hero__body">
        <p class="kicker kicker--light">STAR LIBRARY · {{ site.siteName }}</p>
        <h1 class="hero__title">精选素材、项目资讯与每周周报</h1>
        <p class="hero__desc">{{ site.siteDescription }}</p>
        <div class="hero__actions">
          <NuxtLink to="/resources" class="btn btn--gold">浏览素材库</NuxtLink>
          <NuxtLink to="/articles" class="btn btn--ghost">阅读资讯</NuxtLink>
        </div>
      </div>
      <div class="hero__stats">
        <div class="hero__stat">
          <span class="hero__stat-num">{{ homeData.resources.total }}</span>
          <span class="hero__stat-label">公开素材</span>
        </div>
        <div class="hero__stat">
          <span class="hero__stat-num">{{ homeData.articles.total }}</span>
          <span class="hero__stat-label">资讯文章</span>
        </div>
        <div class="hero__stat">
          <span class="hero__stat-num">{{ homeData.weeklies.total }}</span>
          <span class="hero__stat-label">周报期数</span>
        </div>
      </div>
    </section>

    <section class="home-section">
      <div class="section-head">
        <div>
          <p class="kicker">01 · RESOURCES</p>
          <h2 class="section-head__title">最新素材</h2>
        </div>
        <NuxtLink to="/resources" class="section-head__more">查看全部素材 →</NuxtLink>
      </div>
      <div v-if="homeData.resources.list.length > 0" class="card-grid card-grid--3">
        <ResourceCard
          v-for="(item, index) in homeData.resources.list"
          :key="item.resource_id"
          :item="item"
          :index="index"
        />
      </div>
      <div v-else class="panel empty-panel">
        <p class="empty-text">暂无公开素材，请稍后再来。</p>
      </div>
    </section>

    <section class="home-section">
      <div class="section-head">
        <div>
          <p class="kicker">02 · ARTICLES</p>
          <h2 class="section-head__title">最新资讯</h2>
        </div>
        <NuxtLink to="/articles" class="section-head__more">查看全部资讯 →</NuxtLink>
      </div>
      <div v-if="homeData.articles.list.length > 0" class="card-grid card-grid--2">
        <ArticleCard
          v-for="(item, index) in homeData.articles.list"
          :key="item.article_id"
          :item="item"
          :index="index"
          content-type="article"
        />
      </div>
      <div v-else class="panel empty-panel">
        <p class="empty-text">暂无公开资讯，请稍后再来。</p>
      </div>
    </section>

    <section class="home-section">
      <div class="section-head">
        <div>
          <p class="kicker">03 · WEEKLY</p>
          <h2 class="section-head__title">每周周报</h2>
        </div>
        <NuxtLink to="/weeklies" class="section-head__more">查看全部周报 →</NuxtLink>
      </div>
      <div v-if="homeData.weeklies.list.length > 0" class="card-grid card-grid--2">
        <ArticleCard
          v-for="(item, index) in homeData.weeklies.list"
          :key="item.article_id"
          :item="item"
          :index="index"
          content-type="weekly"
        />
      </div>
      <div v-else class="panel empty-panel">
        <p class="empty-text">暂无公开周报，请稍后再来。</p>
      </div>
    </section>
  </div>
</template>

<script setup lang="ts">
import type { ArticleListItem, PageData, ResourceListItem } from '~/shared/types'
import { emptyPage } from '~/shared/format'
import { buildWebsiteJsonLd } from '~/shared/seo-core'
import { listArticles, listResources, listWeeklies } from '~/lib/api'

interface HomeData {
  resources: PageData<ResourceListItem>
  articles: PageData<ArticleListItem>
  weeklies: PageData<ArticleListItem>
}

const site = useSiteConfig()
const apiBase = useApiBase()

async function safePage<T>(load: () => Promise<PageData<T>>, size: number): Promise<PageData<T>> {
  try {
    return await load()
  } catch {
    return emptyPage<T>(1, size)
  }
}

const { data } = await useAsyncData<HomeData>('home-data', async () => {
  const [resources, articles, weeklies] = await Promise.all([
    safePage(() => listResources(apiBase, { page: 1, page_size: 6, sort: 'created_at:desc', channel: 'web' }), 6),
    safePage(() => listArticles(apiBase, { page: 1, page_size: 6, sort: 'published_at:desc', channel: 'web' }), 6),
    safePage(() => listWeeklies(apiBase, { page: 1, page_size: 4, sort: 'issue_no:desc', channel: 'web' }), 4)
  ])
  return { resources, articles, weeklies }
})

const homeData = computed<HomeData>(() => data.value || {
  resources: emptyPage<ResourceListItem>(1, 6),
  articles: emptyPage<ArticleListItem>(1, 6),
  weeklies: emptyPage<ArticleListItem>(1, 4)
})

usePageSeo({
  title: `${site.siteName} - 精选素材、资讯与周报`,
  description: site.siteDescription,
  canonicalPath: '/',
  ogType: 'website',
  jsonLd: [buildWebsiteJsonLd(site.siteUrl, site.siteName)]
})
</script>
