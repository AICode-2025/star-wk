/** SEO/GEO 纯函数：canonical/OG/JSON-LD/sitemap 共用，前后端（Nitro）同源。 */
import type { ContentType, RelatedLink, SeoMeta } from './types'
import { oneLine } from './format'

export const SLUG_PATTERN = /^[a-z0-9]+(?:-[a-z0-9]+)*$/

export function isValidSlug(value: unknown): value is string {
  return typeof value === 'string' && value.length >= 2 && value.length <= 96 && SLUG_PATTERN.test(value)
}

export function normalizeSiteUrl(value: string): string {
  const raw = String(value || '').trim()
  if (raw === '') return ''
  return raw.replace(/\/+$/, '')
}

export function normalizeCanonicalPath(value: string): string {
  let path = String(value || '').trim()
  if (path === '') return '/'
  // 去掉 query/hash；canonical 不带查询参数
  const cut = path.search(/[?#]/)
  if (cut >= 0) path = path.slice(0, cut)
  if (!path.startsWith('/')) path = '/' + path
  path = path.replace(/\/{2,}/g, '/')
  if (path.length > 1) path = path.replace(/\/+$/, '')
  return path || '/'
}

export function absoluteUrl(siteUrl: string, pathOrUrl: string): string {
  const raw = String(pathOrUrl || '').trim()
  if (/^https?:\/\//i.test(raw)) return raw
  const site = normalizeSiteUrl(siteUrl)
  if (raw === '') return site
  return site + normalizeCanonicalPath(raw)
}

export function escapeXml(value: unknown): string {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&apos;')
}

export function serializeJsonLd(node: Record<string, unknown>): string {
  // JSON 安全转义：防止 </script> 等注入
  return JSON.stringify(node).replace(/</g, '\\u003c')
}

export function contentPath(contentType: ContentType, slug: string): string {
  if (contentType === 'resource') return `/resources/${slug}`
  if (contentType === 'weekly') return `/weeklies/${slug}`
  return `/articles/${slug}`
}

export function resolveContentPath(contentType: ContentType, slug: string | null | undefined, canonicalPath?: string | null): string {
  if (isValidSlug(slug)) return contentPath(contentType, slug)
  if (canonicalPath && String(canonicalPath).trim() !== '') return normalizeCanonicalPath(String(canonicalPath))
  return ''
}

export interface SeoFallback {
  title: string
  summary?: string | null
  canonicalPath: string
  siteName: string
  updatedAt?: string | null
}

export interface ResolvedSeo {
  title: string
  description: string
  summary: string
  canonicalPath: string
  noindex: boolean
  ogImageUrl: string
  keyPoints: string[]
  relatedLinks: RelatedLink[]
  authorName: string
  sourceName: string
  sourceUrl: string
  contentUpdatedAt: string
}

export function resolveSeo(seo: SeoMeta | undefined | null, fallback: SeoFallback): ResolvedSeo {
  const siteName = fallback.siteName
  const baseTitle = oneLine(fallback.title)
  const fallbackTitle = baseTitle.includes(siteName) ? baseTitle : `${baseTitle} - ${siteName}`
  const title = oneLine(seo?.seo_title) || fallbackTitle
  const fallbackSummary = oneLine(fallback.summary)
  const description = oneLine(seo?.seo_description) || fallbackSummary || fallbackTitle
  const summary = oneLine(seo?.summary) || fallbackSummary
  const canonicalPath = normalizeCanonicalPath(seo?.canonical_path || fallback.canonicalPath)
  const keyPoints = Array.isArray(seo?.key_points)
    ? seo!.key_points!.map((p) => oneLine(p)).filter((p) => p !== '').slice(0, 5)
    : []
  const relatedLinks = Array.isArray(seo?.related_links)
    ? seo!.related_links!.filter((l): l is RelatedLink =>
      !!l &&
      (l.content_type === 'resource' || l.content_type === 'article' || l.content_type === 'weekly') &&
      isValidSlug(l.slug) &&
      oneLine(l.title) !== ''
    ).slice(0, 6)
    : []
  return {
    title,
    description,
    summary,
    canonicalPath,
    noindex: seo?.noindex === true,
    ogImageUrl: oneLine(seo?.og_image_url),
    keyPoints,
    relatedLinks,
    authorName: oneLine(seo?.author_name),
    sourceName: oneLine(seo?.source_name),
    sourceUrl: oneLine(seo?.source_url),
    contentUpdatedAt: seo?.content_updated_at ? String(seo.content_updated_at) : (fallback.updatedAt ? String(fallback.updatedAt) : '')
  }
}

function compact(obj: Record<string, unknown>): Record<string, unknown> {
  const out: Record<string, unknown> = {}
  for (const key of Object.keys(obj)) {
    const value = obj[key]
    if (value === undefined || value === null || value === '') continue
    if (Array.isArray(value) && value.length === 0) continue
    out[key] = value
  }
  return out
}

export function buildOrganizationJsonLd(siteUrl: string, siteName: string): Record<string, unknown> {
  return compact({
    '@context': 'https://schema.org',
    '@type': 'Organization',
    name: siteName,
    url: normalizeSiteUrl(siteUrl) + '/'
  })
}

export function buildWebsiteJsonLd(siteUrl: string, siteName: string): Record<string, unknown> {
  const site = normalizeSiteUrl(siteUrl)
  return compact({
    '@context': 'https://schema.org',
    '@type': 'WebSite',
    name: siteName,
    url: site + '/',
    inLanguage: 'zh-CN',
    potentialAction: {
      '@type': 'SearchAction',
      target: {
        '@type': 'EntryPoint',
        urlTemplate: `${site}/search?keyword={search_term_string}`
      },
      'query-input': 'required name=search_term_string'
    }
  })
}

export interface BreadcrumbItem {
  name: string
  path?: string
}

export function buildBreadcrumbJsonLd(siteUrl: string, items: BreadcrumbItem[]): Record<string, unknown> {
  return compact({
    '@context': 'https://schema.org',
    '@type': 'BreadcrumbList',
    itemListElement: items.map((item, index) => compact({
      '@type': 'ListItem',
      position: index + 1,
      name: item.name,
      item: item.path ? absoluteUrl(siteUrl, item.path) : undefined
    }))
  })
}

export interface ItemListEntry {
  title: string
  path: string
}

export function buildItemListJsonLd(siteUrl: string, name: string, items: ItemListEntry[]): Record<string, unknown> | null {
  const valid = items.filter((it) => it.path !== '' && oneLine(it.title) !== '')
  if (valid.length === 0) return null
  return compact({
    '@context': 'https://schema.org',
    '@type': 'ItemList',
    name,
    itemListElement: valid.map((it, index) => compact({
      '@type': 'ListItem',
      position: index + 1,
      url: absoluteUrl(siteUrl, it.path),
      name: oneLine(it.title)
    }))
  })
}

export interface ArticleJsonLdInput {
  siteUrl: string
  siteName: string
  canonicalUrl: string
  headline: string
  description?: string
  image?: string
  datePublished?: string
  dateModified?: string
  authorName?: string
}

export function buildArticleJsonLd(input: ArticleJsonLdInput): Record<string, unknown> {
  const authorName = oneLine(input.authorName)
  const author = authorName !== '' && authorName !== input.siteName
    ? { '@type': 'Person', name: authorName }
    : { '@type': 'Organization', name: input.siteName, url: normalizeSiteUrl(input.siteUrl) + '/' }
  return compact({
    '@context': 'https://schema.org',
    '@type': 'Article',
    headline: oneLine(input.headline),
    description: oneLine(input.description),
    image: input.image || undefined,
    datePublished: input.datePublished || undefined,
    dateModified: input.dateModified || input.datePublished || undefined,
    author,
    publisher: {
      '@type': 'Organization',
      name: input.siteName,
      url: normalizeSiteUrl(input.siteUrl) + '/'
    },
    mainEntityOfPage: {
      '@type': 'WebPage',
      '@id': input.canonicalUrl
    },
    url: input.canonicalUrl,
    inLanguage: 'zh-CN'
  })
}

export interface ResourceJsonLdInput {
  siteUrl: string
  siteName: string
  canonicalUrl: string
  name: string
  description?: string
  image?: string
  datePublished?: string
  dateModified?: string
  authorName?: string
  keywords?: string[]
}

export function buildResourceJsonLd(input: ResourceJsonLdInput): Record<string, unknown> {
  const authorName = oneLine(input.authorName)
  const author = authorName !== '' && authorName !== input.siteName
    ? { '@type': 'Person', name: authorName }
    : { '@type': 'Organization', name: input.siteName, url: normalizeSiteUrl(input.siteUrl) + '/' }
  return compact({
    '@context': 'https://schema.org',
    '@type': ['WebPage', 'CreativeWork'],
    name: oneLine(input.name),
    description: oneLine(input.description),
    image: input.image || undefined,
    datePublished: input.datePublished || undefined,
    dateModified: input.dateModified || input.datePublished || undefined,
    author,
    publisher: {
      '@type': 'Organization',
      name: input.siteName,
      url: normalizeSiteUrl(input.siteUrl) + '/'
    },
    mainEntityOfPage: {
      '@type': 'WebPage',
      '@id': input.canonicalUrl
    },
    url: input.canonicalUrl,
    keywords: input.keywords && input.keywords.length > 0 ? input.keywords.join(',') : undefined,
    inLanguage: 'zh-CN'
  })
}
