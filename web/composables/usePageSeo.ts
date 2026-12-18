import { absoluteUrl, normalizeCanonicalPath, serializeJsonLd } from '~/shared/seo-core'

export interface PageSeoOptions {
  title: string
  description?: string
  canonicalPath: string
  noindex?: boolean
  ogType?: 'website' | 'article'
  ogImage?: string | null
  publishedTime?: string | null
  modifiedTime?: string | null
  jsonLd?: Array<Record<string, unknown> | null | undefined>
}

function buildAlternateUrl(template: string, canonicalPath: string, canonicalUrl: string): string {
  const raw = template.trim()
  if (raw === '') return ''
  if (raw.includes('{path}') || raw.includes('{url}')) {
    return raw.replace(/\{path\}/g, canonicalPath).replace(/\{url\}/g, canonicalUrl)
  }
  return raw.replace(/\/+$/, '') + canonicalPath
}

/** 每页唯一 title/description/canonical/OG/Twitter/robots + JSON-LD。 */
export function usePageSeo(options: PageSeoOptions): void {
  const site = useSiteConfig()
  const canonicalPath = normalizeCanonicalPath(options.canonicalPath)
  const canonicalUrl = absoluteUrl(site.siteUrl, canonicalPath)
  const title = options.title.trim() || site.siteName
  const description = (options.description || site.siteDescription || '').trim()
  const ogImageRaw = options.ogImage || site.ogDefaultImage || ''
  const ogImage = ogImageRaw ? absoluteUrl(site.siteUrl, ogImageRaw) : ''
  const alternateUrl = buildAlternateUrl(site.h5AlternateTemplate, canonicalPath, canonicalUrl)

  const links: Array<Record<string, string>> = [
    { rel: 'canonical', href: canonicalUrl }
  ]
  if (alternateUrl !== '') {
    links.push({ rel: 'alternate', href: alternateUrl })
  }

  const meta: Array<Record<string, string>> = [
    { name: 'description', content: description },
    { name: 'robots', content: options.noindex ? 'noindex,follow' : 'index,follow' },
    { property: 'og:site_name', content: site.siteName },
    { property: 'og:type', content: options.ogType || 'website' },
    { property: 'og:title', content: title },
    { property: 'og:description', content: description },
    { property: 'og:url', content: canonicalUrl }
  ]
  if (ogImage !== '') meta.push({ property: 'og:image', content: ogImage })
  if (options.publishedTime) meta.push({ property: 'article:published_time', content: String(options.publishedTime) })
  if (options.modifiedTime) meta.push({ property: 'article:modified_time', content: String(options.modifiedTime) })
  meta.push({ name: 'twitter:card', content: ogImage !== '' ? 'summary_large_image' : 'summary' })
  meta.push({ name: 'twitter:title', content: title })
  meta.push({ name: 'twitter:description', content: description })
  if (ogImage !== '') meta.push({ name: 'twitter:image', content: ogImage })

  const scripts = (options.jsonLd || [])
    .filter((node): node is Record<string, unknown> => !!node)
    .map((node, index) => ({
      key: `jsonld-page-${index}`,
      type: 'application/ld+json',
      innerHTML: serializeJsonLd(node)
    }))

  useHead({
    htmlAttrs: { lang: 'zh-CN' },
    title,
    link: links,
    meta,
    script: scripts
  })
}

/** 全站 Organization JSON-LD（在 app.vue 挂载一次）。 */
export function useOrganizationJsonLd(): void {
  const site = useSiteConfig()
  useHead({
    script: [
      {
        key: 'jsonld-organization',
        type: 'application/ld+json',
        innerHTML: serializeJsonLd({
          '@context': 'https://schema.org',
          '@type': 'Organization',
          name: site.siteName,
          url: site.siteUrl + '/'
        })
      }
    ]
  })
}
