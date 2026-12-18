<template>
  <div class="page-container">
    <BreadcrumbNav :items="[{ name: '首页', path: '/' }, { name: '资讯' }]" />
    <header class="page-head">
      <p class="kicker">STAR LIBRARY · NEWS</p>
      <h1 class="page-head__title">资讯</h1>
      <p class="page-head__sub">共 {{ pageData.total }} 篇公开资讯 · 按发布时间倒序</p>
    </header>

    <div v-if="pageData.list.length > 0" class="card-grid card-grid--2">
      <ArticleCard
        v-for="(item, index) in pageData.list"
        :key="item.article_id"
        :item="item"
        :index="(pageData.page - 1) * pageData.page_size + index"
        content-type="article"
      />
    </div>
    <div v-else class="panel empty-panel">
      <p class="empty-text">暂无公开资讯，请稍后再来。</p>
    </div>

    <PagerNav
      :page="pageData.page"
      :page-size="pageData.page_size"
      :total="pageData.total"
      base-path="/articles"
    />
  </div>
</template>

<script setup lang="ts">
import type { ArticleListItem, PageData } from '~/shared/types'
import { emptyPage } from '~/shared/format'
import { buildBreadcrumbJsonLd, buildItemListJsonLd, resolveContentPath } from '~/shared/seo-core'
import { listArticles } from '~/lib/api'

const PAGE_SIZE = 20

const route = useRoute()
const site = useSiteConfig()
const apiBase = useApiBase()

const page = computed<number>(() => {
  const raw = Number(route.query.page)
  return Number.isFinite(raw) && raw >= 1 ? Math.floor(raw) : 1
})

const { data } = await useAsyncData<PageData<ArticleListItem>>('articles-list', async () => {
  try {
    return await listArticles(apiBase, {
      page: page.value,
      page_size: PAGE_SIZE,
      sort: 'published_at:desc',
      channel: 'web'
    })
  } catch {
    return emptyPage<ArticleListItem>(page.value, PAGE_SIZE)
  }
}, { watch: [page] })

const pageData = computed<PageData<ArticleListItem>>(() => data.value || emptyPage<ArticleListItem>(page.value, PAGE_SIZE))

usePageSeo({
  title: `资讯 - ${site.siteName}`,
  description: `${site.siteName}资讯：项目拆解、信息差与实用经验，每日更新。`,
  canonicalPath: '/articles',
  ogType: 'website',
  jsonLd: [
    buildBreadcrumbJsonLd(site.siteUrl, [{ name: '首页', path: '/' }, { name: '资讯' }]),
    buildItemListJsonLd(site.siteUrl, '资讯', pageData.value.list.map((item) => ({
      title: item.title,
      path: resolveContentPath('article', item.slug, item.seo?.canonical_path)
    })))
  ]
})
</script>
