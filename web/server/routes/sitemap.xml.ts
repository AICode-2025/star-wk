import { absoluteUrl, escapeXml } from '../../shared/seo-core'
import type { ContentType } from '../../shared/types'
import { TAXONOMY_PAGE_SIZE, buildTaxonomyEntries, taxonomyPagePath } from '../../shared/taxonomy'
import {
  fetchAllArticles,
  fetchAllCategories,
  fetchAllResources,
  fetchAllTaxonomyTags,
  fetchAllWeeklies,
  getSiteConfig,
  itemCanonicalPath,
  itemIsIndexable,
  itemLastmod
} from '../utils/site'

interface SitemapEntry {
  loc: string
  lastmod?: string
}

export default defineEventHandler(async (event) => {
  const site = getSiteConfig()
  const [resources, articles, weeklies, categories, tags] = await Promise.all([
    fetchAllResources(site.apiBase),
    fetchAllArticles(site.apiBase),
    fetchAllWeeklies(site.apiBase),
    fetchAllCategories(site.apiBase),
    fetchAllTaxonomyTags(site.apiBase)
  ])

  const entries: SitemapEntry[] = []
  for (const path of ['/', '/resources', '/articles', '/weeklies', '/categories', '/tags']) {
    entries.push({ loc: absoluteUrl(site.siteUrl, path) })
  }

  const taxonomyEntries = buildTaxonomyEntries(categories, tags, resources, articles, TAXONOMY_PAGE_SIZE)
  for (const entry of taxonomyEntries) {
    for (let page = 1; page <= entry.totalPages; page += 1) {
      entries.push({ loc: absoluteUrl(site.siteUrl, taxonomyPagePath(entry.kind, entry.slug, page)) })
    }
  }

  const addDetails = (
    contentType: ContentType,
    items: Array<{ slug?: string | null; seo?: { canonical_path?: string | null; noindex?: boolean; content_updated_at?: string | null }; updated_at?: string; published_at?: string | null }>
  ): void => {
    for (const item of items) {
      if (!itemIsIndexable(item)) continue
      const path = itemCanonicalPath(contentType, item)
      if (path === '') continue
      const lastmod = itemLastmod(item)
      entries.push({ loc: absoluteUrl(site.siteUrl, path), lastmod: lastmod || undefined })
    }
  }

  addDetails('resource', resources)
  addDetails('article', articles)
  addDetails('weekly', weeklies)

  const lines: string[] = []
  lines.push('<?xml version="1.0" encoding="UTF-8"?>')
  lines.push('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">')
  for (const entry of entries) {
    lines.push('  <url>')
    lines.push(`    <loc>${escapeXml(entry.loc)}</loc>`)
    if (entry.lastmod) lines.push(`    <lastmod>${escapeXml(entry.lastmod)}</lastmod>`)
    lines.push('  </url>')
  }
  lines.push('</urlset>')
  lines.push('')

  setResponseHeader(event, 'content-type', 'application/xml; charset=utf-8')
  return lines.join('\n')
})
