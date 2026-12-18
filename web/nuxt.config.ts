import { existsSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'

interface RedirectRule {
  from: string
  to: string
  status: number
}

/** 读取构建期 301 映射配置（默认 web/redirects.json，结构 [{ from, to, status? }]）。
 *  数据源是 web_publish_event.previous_slug（后端 worker 尚未实现），
 *  因此默认空数组、不自造映射；由增量 worker 或运维在构建前写入该文件。
 */
function loadRedirects(): RedirectRule[] {
  const file = process.env.WEB_REDIRECTS_FILE || resolve(process.cwd(), 'redirects.json')
  if (!existsSync(file)) return []
  try {
    const raw: unknown = JSON.parse(readFileSync(file, 'utf-8'))
    const list: unknown[] = Array.isArray(raw)
      ? raw
      : (raw && typeof raw === 'object' && Array.isArray((raw as { redirects?: unknown[] }).redirects))
        ? (raw as { redirects: unknown[] }).redirects
        : []
    const out: RedirectRule[] = []
    for (const item of list) {
      if (!item || typeof item !== 'object') continue
      const rule = item as Record<string, unknown>
      const from = typeof rule.from === 'string' ? rule.from.trim() : ''
      const to = typeof rule.to === 'string' ? rule.to.trim() : ''
      if (from === '' || !from.startsWith('/') || to === '') continue
      out.push({ from, to, status: typeof rule.status === 'number' ? rule.status : 301 })
    }
    return out
  } catch {
    return []
  }
}

export default defineNuxtConfig({
  compatibilityDate: '2024-11-01',
  devtools: { enabled: false },
  ssr: true,
  modules: ['./modules/prerender-routes'],
  css: ['~/assets/css/main.css'],
  runtimeConfig: {
    redirects: loadRedirects(),
    public: {
      apiBase: process.env.NUXT_PUBLIC_API_BASE || 'http://127.0.0.1:8899/api',
      siteUrl: process.env.NUXT_PUBLIC_SITE_URL || 'https://web.example.invalid',
      siteName: process.env.NUXT_PUBLIC_SITE_NAME || '星辰微库',
      siteDescription: process.env.NUXT_PUBLIC_SITE_DESCRIPTION || '星辰微库，精选素材、资讯与周报。',
      ogTemplate: process.env.NUXT_PUBLIC_OG_TEMPLATE || '',
      ogDefaultImage: process.env.NUXT_PUBLIC_OG_DEFAULT_IMAGE || '',
      aiCrawlerPolicy: process.env.NUXT_PUBLIC_AI_CRAWLER_POLICY || 'allow',
      aiCrawlerBlocklist: process.env.NUXT_PUBLIC_AI_CRAWLER_BLOCKLIST || '',
      robotsAllowCrawlers: process.env.NUXT_PUBLIC_ROBOTS_ALLOW_CRAWLERS || 'Bytespider,Baiduspider,Sogou web spider,360Spider,YisouSpider,Quark',
      robotsDisallow: process.env.NUXT_PUBLIC_ROBOTS_DISALLOW || '/search,/api/,/account/',
      h5AlternateTemplate: process.env.NUXT_PUBLIC_H5_ALTERNATE_TEMPLATE || ''
    }
  },
  nitro: {
    preset: 'static',
    prerender: {
      crawlLinks: true,
      failOnError: false,
      routes: [
        '/',
        '/resources',
        '/articles',
        '/weeklies',
        '/categories',
        '/tags',
        '/search',
        '/sitemap.xml',
        '/robots.txt',
        '/llms.txt',
        '/rss.xml',
        '/redirects.json',
        '/_redirects'
      ]
    }
  },
  app: {
    head: {
      htmlAttrs: { lang: 'zh-CN' },
      meta: [
        { charset: 'utf-8' },
        { name: 'viewport', content: 'width=device-width, initial-scale=1' }
      ]
    }
  },
  typescript: {
    strict: true,
    typeCheck: false
  }
})
