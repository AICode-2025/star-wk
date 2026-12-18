<template>
  <div class="page-container">
    <BreadcrumbNav :items="breadcrumbs" />

    <div class="detail-layout">
      <div class="detail-main">
        <header class="panel detail-head">
          <div class="detail-badges">
            <span class="v3-tag" :class="tierClass">{{ tierLabel }}</span>
            <span class="v3-tag v3-tag--gray">{{ storageLabel }}</span>
            <span class="v3-tag v3-tag--gray">{{ typeLabel }}</span>
            <span v-if="subLabel !== ''" class="v3-tag v3-tag--gray">{{ subLabel }}</span>
          </div>
          <h1 class="detail-title">{{ detail.title }}</h1>
          <p v-if="detail.subtitle" class="detail-subtitle">{{ detail.subtitle }}</p>
          <div class="detail-meta-row">
            <span v-if="dateText !== ''">更新 {{ dateText }}</span>
            <span v-if="detail.creator_display_name">创建者 {{ detail.creator_display_name }}</span>
            <span v-if="seo.authorName !== ''">作者 {{ seo.authorName }}</span>
          </div>
          <div v-if="tags.length > 0" class="tag-row">
            <template v-for="tag in tags" :key="tag.tag_id">
              <NuxtLink v-if="tagSlug(tag) !== ''" :to="tagPath(tagSlug(tag))" class="tag">#{{ tag.name }}</NuxtLink>
              <span v-else class="tag">#{{ tag.name }}</span>
            </template>
          </div>
        </header>

        <ExcerptBlock
          :summary="seo.summary"
          :key-points="seo.keyPoints"
          :updated-at="excerptUpdatedAt"
          :source-name="seo.sourceName"
          :source-url="seo.sourceUrl"
        />

        <section id="info" class="panel">
          <h2 class="section-title">公开信息</h2>
          <dl class="meta-table">
            <div class="meta-row">
              <dt>资源类型</dt>
              <dd>{{ typeLabel }}</dd>
            </div>
            <div class="meta-row">
              <dt>交付形态</dt>
              <dd>{{ storageLabel }}</dd>
            </div>
            <div class="meta-row">
              <dt>访问方式</dt>
              <dd>{{ accessLabel }}</dd>
            </div>
            <div v-if="formatText !== ''" class="meta-row">
              <dt>格式</dt>
              <dd>{{ formatText }}</dd>
            </div>
            <div v-if="sizeText !== ''" class="meta-row">
              <dt>文件大小</dt>
              <dd>{{ sizeText }}</dd>
            </div>
            <div v-if="categories.length > 0" class="meta-row">
              <dt>分类</dt>
              <dd>
                <template v-for="(category, index) in categories" :key="category.category_id">
                  <NuxtLink v-if="categorySlug(category) !== ''" :to="categoryPath(categorySlug(category))" class="text-link">{{ category.name }}</NuxtLink>
                  <span v-else>{{ category.name }}</span>
                  <span v-if="index < categories.length - 1"> / </span>
                </template>
              </dd>
            </div>
            <div v-if="detail.creator_display_name" class="meta-row">
              <dt>创建者</dt>
              <dd>{{ detail.creator_display_name }}</dd>
            </div>
          </dl>
        </section>

        <section v-if="metadataRows.length > 0" id="metadata" class="panel">
          <h2 class="section-title">元数据</h2>
          <dl class="meta-table">
            <div v-for="row in metadataRows" :key="row.key" class="meta-row">
              <dt>{{ row.label }}</dt>
              <dd>{{ row.value }}</dd>
            </div>
          </dl>
        </section>

        <section id="external-note" class="panel">
          <h2 class="section-title">访问说明</h2>
          <template v-if="detail.storage_kind === 'link_only'">
            <p class="detail-text">
              本资源为外链资源，页面仅展示公开元信息，不展示正文、不输出原始外链地址与提取码；跳转由服务端短时签名入口完成。
            </p>
            <p class="detail-text">{{ linkStatusText }}</p>
          </template>
          <template v-else>
            <p class="detail-text">
              本资源为站内托管文件，页面仅展示公开元信息；免费资源可获取短时签名下载地址，付费资源需先解锁后获取。
            </p>
          </template>
          <p v-if="detail.requires_entitlement" class="detail-text detail-text--warn">
            该资源为付费内容，当前未解锁，页面不输出正文或下载签名地址。
          </p>
        </section>

        <section v-if="seo.relatedLinks.length > 0" id="related" class="panel">
          <h2 class="section-title">相关内容</h2>
          <ul class="related-list">
            <li v-for="link in seo.relatedLinks" :key="link.content_type + link.slug" class="related-item">
              <NuxtLink :to="contentPath(link.content_type, link.slug)" class="related-link">
                {{ link.title }}
              </NuxtLink>
              <span class="related-type">{{ contentTypeLabel(link.content_type) }}</span>
            </li>
          </ul>
        </section>
      </div>

      <aside class="detail-side">
        <section class="panel side-card">
          <p class="kicker">ACCESS</p>
          <p class="side-price">{{ accessHeadline }}</p>
          <p v-if="detail.requires_entitlement" class="side-note">
            WEB 首版仅展示公开信息与解锁引导，不提供登录与支付。
          </p>
          <p v-else-if="linkUnavailable" class="side-note">外链当前不可用。</p>
          <button
            type="button"
            class="btn btn--primary btn--block"
            :disabled="actionBusy || linkUnavailable"
            @click="onPrimaryAction"
          >
            {{ actionLabel }}
          </button>
          <p v-if="actionMessage !== ''" class="side-message">{{ actionMessage }}</p>
          <p v-if="!detail.requires_entitlement && detail.storage_kind === 'link_only'" class="side-help">
            跳转经服务端签名入口，不暴露原始外链与提取码。
          </p>
          <p v-if="detail.requires_entitlement" class="side-help">
            请前往微信小程序或 H5 端登录后购买/解锁（WEB 支付口径待 WEB-03 确认）。
          </p>
        </section>

        <section class="panel side-card">
          <h2 class="side-title">作者与来源</h2>
          <dl class="meta-table meta-table--compact">
            <div class="meta-row">
              <dt>作者</dt>
              <dd>{{ seo.authorName || detail.creator_display_name || site.siteName }}</dd>
            </div>
            <div v-if="seo.sourceName !== ''" class="meta-row">
              <dt>来源</dt>
              <dd>{{ seo.sourceName }}</dd>
            </div>
            <div v-if="sourceUrlSafe !== ''" class="meta-row">
              <dt>来源链接</dt>
              <dd>
                <a
                  :href="sourceUrlSafe"
                  class="text-link"
                  :target="sourceUrlSafe.startsWith('http') ? '_blank' : undefined"
                  :rel="sourceUrlSafe.startsWith('http') ? 'noopener noreferrer' : undefined"
                >查看来源</a>
              </dd>
            </div>
            <div v-if="dateText !== ''" class="meta-row">
              <dt>最后更新</dt>
              <dd>{{ dateText }}</dd>
            </div>
          </dl>
        </section>

        <section class="panel side-card">
          <h2 class="side-title">目录</h2>
          <ul class="toc">
            <li v-for="toc in tocItems" :key="toc.href" class="toc__item">
              <a :href="toc.href" class="toc__link">{{ toc.label }}</a>
            </li>
          </ul>
        </section>
      </aside>
    </div>
  </div>
</template>

<script setup lang="ts">
import type { ResourceDetail } from '~/shared/types'
import type { BreadcrumbItem } from '~/shared/seo-core'
import {
  absoluteUrl,
  buildBreadcrumbJsonLd,
  buildResourceJsonLd,
  contentPath,
  resolveSeo
} from '~/shared/seo-core'
import { categoryPath, isValidTaxonomySlug, tagPath } from '~/shared/taxonomy'
import {
  accessModeLabel,
  formatDateOnly,
  formatSizeBytes,
  oneLine,
  resourceTypeLabel,
  scalarMetadataRows,
  storageKindLabel,
  subtypeLabel,
  tierKey,
  tierText
} from '~/shared/format'
import {
  findResourceBySlug,
  getResource,
  getResourceDownloadUrl,
  getResourceLinkUrl,
  resolveApiUrl
} from '~/lib/api'

const route = useRoute()
const site = useSiteConfig()
const apiBase = useApiBase()

const slug = String(route.params.slug || '')

const { data } = await useAsyncData<ResourceDetail | null>(`resource-detail-${slug}`, async () => {
  try {
    const found = await findResourceBySlug(apiBase, slug)
    if (!found) return null
    return await getResource(apiBase, found.resource_id, 'web')
  } catch {
    return null
  }
})

if (!data.value) {
  throw createError({ statusCode: 404, statusMessage: '资源不存在或已下线', fatal: true })
}

const detail = computed<ResourceDetail>(() => data.value as ResourceDetail)

const seo = computed(() => resolveSeo(detail.value.seo, {
  title: detail.value.title,
  summary: detail.value.summary,
  canonicalPath: `/resources/${slug}`,
  siteName: site.siteName,
  updatedAt: detail.value.updated_at || detail.value.created_at || ''
}))

const typeLabel = computed<string>(() => resourceTypeLabel(detail.value.type))
const subLabel = computed<string>(() => subtypeLabel(detail.value.subtype))
const storageLabel = computed<string>(() => storageKindLabel(detail.value.storage_kind))
const accessLabel = computed<string>(() => accessModeLabel(detail.value.access_mode))
const tierLabel = computed<string>(() => tierText(detail.value))
const tierClass = computed<string>(() => `v3-tag--${tierKey(detail.value)}`)
const formatText = computed<string>(() => (detail.value.format ? String(detail.value.format).toUpperCase() : ''))
const sizeText = computed<string>(() => formatSizeBytes(detail.value.size_bytes))
const dateText = computed<string>(() => formatDateOnly(seo.value.contentUpdatedAt || detail.value.updated_at || detail.value.created_at))
const excerptUpdatedAt = computed<string>(() => {
  const seoUpdated = detail.value.seo?.content_updated_at
  if (seoUpdated) return String(seoUpdated)
  return detail.value.updated_at ? String(detail.value.updated_at) : ''
})
const categories = computed(() => detail.value.categories || [])
const tags = computed(() => detail.value.tags || [])
const metadataRows = computed(() => scalarMetadataRows(detail.value.metadata))

function categorySlug(category: { slug?: string | null }): string {
  return isValidTaxonomySlug(category.slug) ? category.slug : ''
}

function tagSlug(tag: { slug?: string | null }): string {
  return isValidTaxonomySlug(tag.slug) ? tag.slug : ''
}

const accessHeadline = computed<string>(() => {
  const item = detail.value
  if (!item.is_paid && item.access_mode === 'free') return '免费资源'
  if (item.access_mode === 'membership') return '会员专享'
  if (item.access_mode === 'both') {
    const price = tierText(item)
    return price.includes('¥') ? `会员解锁或${price}` : '会员或单篇解锁'
  }
  if (item.access_mode === 'single_purchase') return tierText(item)
  return tierText(item)
})

const sourceUrlSafe = computed<string>(() => {
  const raw = seo.value.sourceUrl
  if (/^https?:\/\//i.test(raw)) return raw
  if (raw.startsWith('/')) return raw
  return ''
})

const linkUnavailable = computed<boolean>(() => detail.value.storage_kind === 'link_only' && detail.value.link?.available === false)
const linkStatusText = computed<string>(() => {
  if (detail.value.storage_kind !== 'link_only') return ''
  if (linkUnavailable.value) return '外链状态：当前不可用，暂无法发起跳转。'
  const parts: string[] = ['外链状态：可经服务端签名入口跳转。']
  if (detail.value.link?.requires_code) parts.push('该外链需要提取码，跳转后按目标站提示操作。')
  const expires = formatDateOnly(detail.value.link?.expires_at)
  if (expires !== '') parts.push(`外链有效期至 ${expires}。`)
  return parts.join('')
})

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
  { name: '首页', path: '/' },
  { name: '素材库', path: '/resources' },
  { name: detail.value.title }
])

const tocItems = computed<Array<{ label: string; href: string }>>(() => {
  const out: Array<{ label: string; href: string }> = []
  if (seo.value.summary !== '') out.push({ label: '摘要', href: '#summary' })
  if (seo.value.keyPoints.length > 0) out.push({ label: '要点', href: '#points' })
  if (excerptUpdatedAt.value !== '' || seo.value.sourceName !== '' || seo.value.sourceUrl !== '') {
    out.push({ label: '摘录信息', href: '#excerpt' })
  }
  out.push({ label: '公开信息', href: '#info' })
  if (metadataRows.value.length > 0) out.push({ label: '元数据', href: '#metadata' })
  out.push({ label: '访问说明', href: '#external-note' })
  if (seo.value.relatedLinks.length > 0) out.push({ label: '相关内容', href: '#related' })
  return out
})

function contentTypeLabel(type: string): string {
  if (type === 'resource') return '素材'
  if (type === 'weekly') return '周报'
  return '资讯'
}

const canonicalUrl = absoluteUrl(site.siteUrl, seo.value.canonicalPath)
const ogImage = seo.value.ogImageUrl ? absoluteUrl(site.siteUrl, seo.value.ogImageUrl) : ''

usePageSeo({
  title: seo.value.title,
  description: seo.value.description,
  canonicalPath: seo.value.canonicalPath,
  noindex: seo.value.noindex,
  ogType: 'website',
  ogImage: ogImage,
  jsonLd: [
    buildBreadcrumbJsonLd(site.siteUrl, breadcrumbs.value),
    buildResourceJsonLd({
      siteUrl: site.siteUrl,
      siteName: site.siteName,
      canonicalUrl,
      name: detail.value.title,
      description: seo.value.description,
      image: ogImage,
      datePublished: detail.value.created_at || '',
      dateModified: seo.value.contentUpdatedAt || detail.value.updated_at || detail.value.created_at || '',
      authorName: seo.value.authorName,
      keywords: tags.value.map((t) => t.name)
    })
  ]
})

const actionBusy = ref(false)
const actionMessage = ref('')

const actionLabel = computed<string>(() => {
  if (actionBusy.value) return detail.value.storage_kind === 'link_only' ? '正在获取跳转…' : '正在获取下载地址…'
  if (detail.value.requires_entitlement) return '查看解锁说明'
  if (detail.value.storage_kind === 'link_only') return '前往外链资源'
  return '获取下载地址'
})

async function onPrimaryAction(): Promise<void> {
  if (actionBusy.value) return
  const item = detail.value
  actionMessage.value = ''
  if (item.requires_entitlement) {
    actionMessage.value = '该资源为付费内容，请前往微信小程序或 H5 端登录后购买/解锁。'
    return
  }
  if (item.storage_kind === 'link_only' && linkUnavailable.value) {
    actionMessage.value = '外链当前不可用，暂无法跳转。'
    return
  }
  actionBusy.value = true
  try {
    if (item.storage_kind === 'link_only') {
      const result = await getResourceLinkUrl(apiBase, item.resource_id)
      const target = resolveApiUrl(apiBase, result.url)
      if (typeof window !== 'undefined') window.location.href = target
    } else {
      const result = await getResourceDownloadUrl(apiBase, item.resource_id)
      const target = resolveApiUrl(apiBase, result.url)
      if (typeof window !== 'undefined') window.open(target, '_blank', 'noopener,noreferrer')
    }
  } catch (err) {
    actionMessage.value = err instanceof Error ? oneLine(err.message) : '获取访问地址失败，请稍后重试'
  } finally {
    actionBusy.value = false
  }
}
</script>
