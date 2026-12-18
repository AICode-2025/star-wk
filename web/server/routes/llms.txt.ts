import { absoluteUrl, resolveContentPath } from '../../shared/seo-core'
import { oneLine, truncate } from '../../shared/format'
import type { ArticleListItem, ContentType, ResourceListItem } from '../../shared/types'
import {
  fetchAllArticles,
  fetchAllResources,
  fetchAllWeeklies,
  getSiteConfig,
  itemIsIndexable
} from '../utils/site'

function indexLine(siteUrl: string, path: string, title: string, summary: string): string {
  const url = absoluteUrl(siteUrl, path)
  const desc = summary !== '' ? `: ${truncate(oneLine(summary), 160)}` : ''
  return `- [${oneLine(title)}](${url})${desc}`
}

export default defineEventHandler(async (event) => {
  const site = getSiteConfig()
  const [resources, articles, weeklies] = await Promise.all([
    fetchAllResources(site.apiBase),
    fetchAllArticles(site.apiBase),
    fetchAllWeeklies(site.apiBase)
  ])

  const lines: string[] = []
  lines.push(`# ${site.siteName}`)
  lines.push('')
  lines.push(`> ${site.siteDescription}`)
  lines.push('')
  lines.push('## 核心栏目')
  lines.push(`- [素材库](${absoluteUrl(site.siteUrl, '/resources')}): 公开素材与资源索引`)
  lines.push(`- [资讯](${absoluteUrl(site.siteUrl, '/articles')}): 项目拆解与信息差资讯`)
  lines.push(`- [周报](${absoluteUrl(site.siteUrl, '/weeklies')}): 每周精选周报`)
  lines.push('')

  const addItems = (
    heading: string,
    contentType: ContentType,
    items: Array<ResourceListItem | ArticleListItem>
  ): void => {
    const rows: string[] = []
    for (const item of items) {
      if (!itemIsIndexable(item)) continue
      const path = resolveContentPath(contentType, item.slug, item.seo?.canonical_path)
      if (path === '') continue
      const seo = item.seo
      const summary = oneLine(seo?.summary || item.summary || seo?.seo_description || '')
      rows.push(indexLine(site.siteUrl, path, item.title, summary))
    }
    if (rows.length === 0) return
    lines.push(`## ${heading}`)
    lines.push(...rows)
    lines.push('')
  }

  addItems('素材', 'resource', resources)
  addItems('资讯', 'article', articles)
  addItems('周报', 'weekly', weeklies)

  lines.push('## 可发现性')
  lines.push(`- Sitemap: ${absoluteUrl(site.siteUrl, '/sitemap.xml')}`)
  lines.push(`- RSS: ${absoluteUrl(site.siteUrl, '/rss.xml')}`)
  lines.push('- Robots: ' + absoluteUrl(site.siteUrl, '/robots.txt'))
  lines.push('')
  lines.push('## 使用与引用说明')
  lines.push('- 内容版权归' + site.siteName + '及原作者所有。')
  lines.push('- 引用、转载或摘要公开内容时，请保留原文链接与来源署名（' + site.siteName + '）。')
  lines.push('- 本索引仅收录公开可索引页面，不含未解锁付费内容、私有字段或无权限资源。')
  lines.push('')

  setResponseHeader(event, 'content-type', 'text/plain; charset=utf-8')
  return lines.join('\n')
})
