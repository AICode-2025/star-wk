import { absoluteUrl, escapeXml, resolveContentPath } from '../../shared/seo-core'
import { oneLine } from '../../shared/format'
import type { ContentType } from '../../shared/types'
import {
  fetchAllArticles,
  fetchAllWeeklies,
  getSiteConfig,
  itemIsIndexable
} from '../utils/site'

interface FeedItem {
  title: string
  link: string
  pubDate: string
  description: string
  timestamp: number
}

export default defineEventHandler(async (event) => {
  const site = getSiteConfig()
  const [articles, weeklies] = await Promise.all([
    fetchAllArticles(site.apiBase),
    fetchAllWeeklies(site.apiBase)
  ])

  const feed: FeedItem[] = []
  const pushItems = (contentType: ContentType, items: typeof articles): void => {
    for (const item of items) {
      if (!itemIsIndexable(item)) continue
      const path = resolveContentPath(contentType, item.slug, item.seo?.canonical_path)
      if (path === '') continue
      const published = item.published_at || ''
      const date = published ? new Date(published) : null
      const validDate = date !== null && !Number.isNaN(date.getTime())
      const seo = item.seo
      const description = oneLine(seo?.summary || item.summary || seo?.seo_description || '')
      feed.push({
        title: oneLine(item.title),
        link: absoluteUrl(site.siteUrl, path),
        pubDate: validDate ? date!.toUTCString() : '',
        description,
        timestamp: validDate ? date!.getTime() : 0
      })
    }
  }
  pushItems('article', articles)
  pushItems('weekly', weeklies)
  feed.sort((a, b) => b.timestamp - a.timestamp)
  const latest = feed.slice(0, 50)

  const lines: string[] = []
  lines.push('<?xml version="1.0" encoding="UTF-8"?>')
  lines.push('<rss version="2.0">')
  lines.push('  <channel>')
  lines.push(`    <title>${escapeXml(site.siteName)}</title>`)
  lines.push(`    <link>${escapeXml(site.siteUrl + '/')}</link>`)
  lines.push(`    <description>${escapeXml(site.siteDescription)}</description>`)
  lines.push('    <language>zh-CN</language>')
  for (const item of latest) {
    lines.push('    <item>')
    lines.push(`      <title>${escapeXml(item.title)}</title>`)
    lines.push(`      <link>${escapeXml(item.link)}</link>`)
    lines.push(`      <guid isPermaLink="true">${escapeXml(item.link)}</guid>`)
    if (item.pubDate) lines.push(`      <pubDate>${escapeXml(item.pubDate)}</pubDate>`)
    if (item.description) lines.push(`      <description>${escapeXml(item.description)}</description>`)
    lines.push('    </item>')
  }
  lines.push('  </channel>')
  lines.push('</rss>')
  lines.push('')

  setResponseHeader(event, 'content-type', 'application/rss+xml; charset=utf-8')
  return lines.join('\n')
})
