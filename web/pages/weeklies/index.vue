<template>
  <div class="page-container">
    <BreadcrumbNav :items="[{ name: '首页', path: '/' }, { name: '周报' }]" />
    <header class="page-head">
      <p class="kicker">STAR LIBRARY · WEEKLY</p>
      <h1 class="page-head__title">周报</h1>
      <p class="page-head__sub">共 {{ pageData.total }} 期公开周报 · 按期号倒序</p>
    </header>

    <div v-if="pageData.list.length > 0" class="card-grid card-grid--2">
      <ArticleCard
        v-for="(item, index) in pageData.list"
        :key="item.article_id"
        :item="item"
        :index="(pageData.page - 1) * pageData.page_size + index"
        content-type="weekly"
      />
    </div>
    <div v-else class="panel empty-panel">
      <p class="empty-text">暂无公开周报，请稍后再来。</p>
    </div>

    <PagerNav
      :page="pageData.page"
      :page-size="pageData.page_size"
      :total="pageData.total"
      base-path="/weeklies"
    />
  </div>
</template>

<script setup lang="ts">
import type { ArticleListItem, PageData } from '~/shared/types'
import { emptyPage } from '~/shared/format'
import { buildBreadcrumbJsonLd, buildItemListJsonLd, resolveContentPath } from '~/shared/seo-core'
import { listWeeklies } from '~/lib/api'

const PAGE_SIZE = 20

const route = useRoute()
const site = useSiteConfig()
const apiBase = useApiBase()

const page = computed<number>(() => {
  const raw = Number(route.query.page)
  return Number.isFinite(raw) && raw >= 1 ? Math.floor(raw) : 1
})

const { data } = await useAsyncData<PageData<ArticleListItem>>('weeklies-list', async () => {
  try {
    return await listWeeklies(apiBase, {
      page: page.value,
      page_size: PAGE_SIZE,
      sort: 'issue_no:desc',
      channel: 'web'
    })
  } catch {
    return emptyPage<ArticleListItem>(page.value, PAGE_SIZE)
  }
}, { watch: [page] })

const pageData = computed<PageData<ArticleListItem>>(() => data.value || emptyPage<ArticleListItem>(page.value, PAGE_SIZE))

usePageSeo({
  title: `周报 - ${site.siteName}`,
  description: `${site.siteName}周报：按期号聚合每周精选内容，回顾本周值得关注的素材与资讯。`,
  canonicalPath: '/weeklies',
  ogType: 'website',
  jsonLd: [
    buildBreadcrumbJsonLd(site.siteUrl, [{ name: '首页', path: '/' }, { name: '周报' }]),
    buildItemListJsonLd(site.siteUrl, '周报', pageData.value.list.map((item) => ({
      title: item.title,
      path: resolveContentPath('weekly', item.slug, item.seo?.canonical_path)
    })))
  ]
})
</script>
