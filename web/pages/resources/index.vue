<template>
  <div class="page-container">
    <BreadcrumbNav :items="[{ name: '首页', path: '/' }, { name: '素材库' }]" />
    <header class="page-head">
      <p class="kicker">STAR LIBRARY · RESOURCES</p>
      <h1 class="page-head__title">素材库</h1>
      <p class="page-head__sub">共 {{ pageData.total }} 份公开资源 · 宽屏浏览，按最新发布排序</p>
    </header>

    <div v-if="pageData.list.length > 0" class="card-grid card-grid--3">
      <ResourceCard
        v-for="(item, index) in pageData.list"
        :key="item.resource_id"
        :item="item"
        :index="(pageData.page - 1) * pageData.page_size + index"
      />
    </div>
    <div v-else class="panel empty-panel">
      <p class="empty-text">暂无公开素材，请稍后再来。</p>
    </div>

    <PagerNav
      :page="pageData.page"
      :page-size="pageData.page_size"
      :total="pageData.total"
      base-path="/resources"
    />
  </div>
</template>

<script setup lang="ts">
import type { PageData, ResourceListItem } from '~/shared/types'
import { emptyPage } from '~/shared/format'
import { buildBreadcrumbJsonLd, buildItemListJsonLd, resolveContentPath } from '~/shared/seo-core'
import { listResources } from '~/lib/api'

const PAGE_SIZE = 20

const route = useRoute()
const site = useSiteConfig()
const apiBase = useApiBase()

const page = computed<number>(() => {
  const raw = Number(route.query.page)
  return Number.isFinite(raw) && raw >= 1 ? Math.floor(raw) : 1
})

const { data } = await useAsyncData<PageData<ResourceListItem>>('resources-list', async () => {
  try {
    return await listResources(apiBase, {
      page: page.value,
      page_size: PAGE_SIZE,
      sort: 'created_at:desc',
      channel: 'web'
    })
  } catch {
    return emptyPage<ResourceListItem>(page.value, PAGE_SIZE)
  }
}, { watch: [page] })

const pageData = computed<PageData<ResourceListItem>>(() => data.value || emptyPage<ResourceListItem>(page.value, PAGE_SIZE))

const breadcrumb = { name: '素材库' }
const jsonLd = [
  buildBreadcrumbJsonLd(site.siteUrl, [{ name: '首页', path: '/' }, breadcrumb]),
  buildItemListJsonLd(site.siteUrl, '素材库', pageData.value.list.map((item) => ({
    title: item.title,
    path: resolveContentPath('resource', item.slug, item.seo?.canonical_path)
  })))
]

usePageSeo({
  title: `素材库 - ${site.siteName}`,
  description: `${site.siteName}素材库：精选模板、文档、课程与工具资源，支持分类浏览与在线获取。`,
  canonicalPath: '/resources',
  ogType: 'website',
  jsonLd
})
</script>
