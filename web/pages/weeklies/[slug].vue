<template>
  <div class="page-container">
    <BreadcrumbNav :items="breadcrumbs" />
    <ArticleDetailBody :article="article" :seo="seo" content-type="weekly" />
  </div>
</template>

<script setup lang="ts">
import type { ArticleDetail } from '~/shared/types'
import type { BreadcrumbItem } from '~/shared/seo-core'
import {
  absoluteUrl,
  buildArticleJsonLd,
  buildBreadcrumbJsonLd,
  resolveSeo
} from '~/shared/seo-core'
import { findWeeklyBySlug, getWeekly } from '~/lib/api'

const route = useRoute()
const site = useSiteConfig()
const apiBase = useApiBase()

const slug = String(route.params.slug || '')

const { data } = await useAsyncData<ArticleDetail | null>(`weekly-detail-${slug}`, async () => {
  try {
    const found = await findWeeklyBySlug(apiBase, slug)
    if (!found) return null
    return await getWeekly(apiBase, found.article_id, 'web')
  } catch {
    return null
  }
})

if (!data.value) {
  throw createError({ statusCode: 404, statusMessage: '内容不存在或已下线', fatal: true })
}

const article = computed<ArticleDetail>(() => data.value as ArticleDetail)

const seo = computed(() => resolveSeo(article.value.seo, {
  title: article.value.title,
  summary: article.value.summary,
  canonicalPath: `/weeklies/${slug}`,
  siteName: site.siteName,
  updatedAt: ''
}))

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
  { name: '首页', path: '/' },
  { name: '周报', path: '/weeklies' },
  { name: article.value.title }
])

const canonicalUrl = absoluteUrl(site.siteUrl, seo.value.canonicalPath)
const ogImage = seo.value.ogImageUrl ? absoluteUrl(site.siteUrl, seo.value.ogImageUrl) : ''
const modifiedTime = seo.value.contentUpdatedAt || article.value.published_at || ''

usePageSeo({
  title: seo.value.title,
  description: seo.value.description,
  canonicalPath: seo.value.canonicalPath,
  noindex: seo.value.noindex,
  ogType: 'article',
  ogImage: ogImage,
  publishedTime: article.value.published_at || '',
  modifiedTime,
  jsonLd: [
    buildBreadcrumbJsonLd(site.siteUrl, breadcrumbs.value),
    buildArticleJsonLd({
      siteUrl: site.siteUrl,
      siteName: site.siteName,
      canonicalUrl,
      headline: seo.value.title,
      description: seo.value.description,
      image: ogImage,
      datePublished: article.value.published_at || '',
      dateModified: modifiedTime,
      authorName: seo.value.authorName
    })
  ]
})
</script>
