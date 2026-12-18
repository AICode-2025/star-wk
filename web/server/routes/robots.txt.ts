import { getSiteConfig } from '../utils/site'

function parseCsv(value: string): string[] {
  const out: string[] = []
  for (const raw of String(value || '').split(',')) {
    const item = raw.trim()
    if (item !== '' && !out.includes(item)) out.push(item)
  }
  return out
}

export default defineEventHandler((event) => {
  const site = getSiteConfig()
  const disallow = parseCsv(site.robotsDisallow).map((p) => (p.startsWith('/') ? p : '/' + p))
  const allowCrawlers = parseCsv(site.robotsAllowCrawlers)
  const blocklist = parseCsv(site.aiCrawlerBlocklist)
  const blocked = new Set(blocklist.map((ua) => ua.toLowerCase()))

  const lines: string[] = []
  lines.push('User-agent: *')
  lines.push('Allow: /')
  for (const path of disallow) {
    lines.push(`Disallow: ${path}`)
  }
  lines.push('')
  lines.push('# Domestic search / LLM crawlers explicitly allowed (configured via NUXT_PUBLIC_ROBOTS_ALLOW_CRAWLERS)')
  for (const ua of allowCrawlers) {
    if (blocked.has(ua.toLowerCase())) continue
    lines.push('')
    lines.push(`User-agent: ${ua}`)
    lines.push('Allow: /')
    for (const path of disallow) {
      lines.push(`Disallow: ${path}`)
    }
  }
  lines.push('')
  lines.push(`# AI crawler policy: ${site.aiCrawlerPolicy} (WEB-04 pending; UA blocklist via NUXT_PUBLIC_AI_CRAWLER_BLOCKLIST)`)
  if (blocklist.length > 0) {
    lines.push('')
    for (const ua of blocklist) {
      lines.push(`User-agent: ${ua}`)
      lines.push('Disallow: /')
      lines.push('')
    }
  }
  lines.push(`Sitemap: ${site.siteUrl}/sitemap.xml`)
  lines.push('')

  setResponseHeader(event, 'content-type', 'text/plain; charset=utf-8')
  return lines.join('\n')
})
