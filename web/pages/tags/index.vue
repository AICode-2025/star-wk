<template>
  <div class="page-container">
    <BreadcrumbNav :items="[{ name: '首页', path: '/' }, { name: '标签' }]" />
    <header class="page-head">
      <p class="kicker">STAR LIBRARY · TAGS</p>
      <h1 class="page-head__title">标签聚合</h1>
      <p class="page-head__sub">按标签浏览公开素材与资讯</p>
    </header>

    <div v-if="tags.length > 0" class="panel taxonomy-list">
      <NuxtLink
        v-for="item in tags"
        :key="item.tag_id"
        :to="tagPath(item.slug)"
        class="taxonomy-link"
      >
        <span class="taxonomy-link__name">#{{ item.name }}</span>
        <span class="taxonomy-link__arrow">→</span>
      </NuxtLink>
    </div>
    <div v-else class="panel empty-panel">
      <p class="empty-text">暂无公开标签，请稍后再来。</p>
    </div>
  </div>
</template>

<script setup lang="ts">
import type { Tag } from '~/shared/types'
import { buildBreadcrumbJsonLd, buildItemListJsonLd } from '~/shared/seo-core'
import { isValidTaxonomySlug, tagPath } from '~/shared/taxonomy'
import { fetchAllTags } from '~/lib/api'

const site = useSiteConfig()
const apiBase = useApiBase()

const { data } = await useAsyncData<Tag[]>('tags-hub', () => fetchAllTags(apiBase))

const tags = computed<Array<Tag & { slug: string }>>(() => {
  const list = Array.isArray(data.value) ? data.value : []
  return list.filter((item): item is Tag & { slug: string } => isValidTaxonomySlug(item.slug))
})

usePageSeo({
  title: `标签聚合 - ${site.siteName}`,
  description: `${site.siteName}标签聚合页：按标签浏览公开素材与资讯。`,
  canonicalPath: '/tags',
  ogType: 'website',
  jsonLd: [
    buildBreadcrumbJsonLd(site.siteUrl, [{ name: '首页', path: '/' }, { name: '标签', path: '/tags' }]),
    buildItemListJsonLd(site.siteUrl, '标签聚合', tags.value.map((item) => ({
      title: `#${item.name}`,
      path: tagPath(item.slug)
    })))
  ]
})
</script>
