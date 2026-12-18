<template>
  <div class="page-container">
    <BreadcrumbNav :items="[{ name: '首页', path: '/' }, { name: '分类' }]" />
    <header class="page-head">
      <p class="kicker">STAR LIBRARY · CATEGORIES</p>
      <h1 class="page-head__title">分类聚合</h1>
      <p class="page-head__sub">按资源分类浏览公开素材</p>
    </header>

    <div v-if="categories.length > 0" class="panel taxonomy-list">
      <NuxtLink
        v-for="item in categories"
        :key="item.category_id"
        :to="categoryPath(item.slug)"
        class="taxonomy-link"
      >
        <span class="taxonomy-link__name">{{ item.name }}</span>
        <span class="taxonomy-link__arrow">→</span>
      </NuxtLink>
    </div>
    <div v-else class="panel empty-panel">
      <p class="empty-text">暂无公开分类，请稍后再来。</p>
    </div>
  </div>
</template>

<script setup lang="ts">
import type { CategoryTreeNode } from '~/shared/types'
import { buildBreadcrumbJsonLd, buildItemListJsonLd } from '~/shared/seo-core'
import { categoryPath, flattenCategoryTree, isValidTaxonomySlug } from '~/shared/taxonomy'
import { getCategoryTree } from '~/lib/api'

const site = useSiteConfig()
const apiBase = useApiBase()

const { data } = await useAsyncData<CategoryTreeNode[]>('categories-hub', async () => {
  try {
    const tree = await getCategoryTree(apiBase)
    return flattenCategoryTree(tree).filter((item) => isValidTaxonomySlug(item.slug))
  } catch {
    return []
  }
})

const categories = computed<Array<CategoryTreeNode & { slug: string }>>(() => {
  const list = Array.isArray(data.value) ? data.value : []
  return list.filter((item): item is CategoryTreeNode & { slug: string } => isValidTaxonomySlug(item.slug))
})

usePageSeo({
  title: `分类聚合 - ${site.siteName}`,
  description: `${site.siteName}分类聚合页：按分类浏览公开素材。`,
  canonicalPath: '/categories',
  ogType: 'website',
  jsonLd: [
    buildBreadcrumbJsonLd(site.siteUrl, [{ name: '首页', path: '/' }, { name: '分类', path: '/categories' }]),
    buildItemListJsonLd(site.siteUrl, '分类聚合', categories.value.map((item) => ({
      title: item.name,
      path: categoryPath(item.slug)
    })))
  ]
})
</script>
