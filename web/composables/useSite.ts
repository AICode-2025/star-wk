import { normalizeSiteUrl } from '~/shared/seo-core'

export interface SiteConfig {
  apiBase: string
  siteUrl: string
  siteName: string
  siteDescription: string
  ogTemplate: string
  ogDefaultImage: string
  aiCrawlerPolicy: string
  aiCrawlerBlocklist: string
  robotsAllowCrawlers: string
  robotsDisallow: string
  h5AlternateTemplate: string
}

function asString(value: unknown, fallback: string): string {
  return typeof value === 'string' && value.trim() !== '' ? value.trim() : fallback
}

export function useSiteConfig(): SiteConfig {
  const config = useRuntimeConfig()
  const pub = ((config.public || {}) as Record<string, unknown>)
  return {
    apiBase: asString(pub.apiBase, 'http://127.0.0.1:8899/api'),
    siteUrl: normalizeSiteUrl(asString(pub.siteUrl, 'https://web.example.invalid')),
    siteName: asString(pub.siteName, '星辰微库'),
    siteDescription: asString(pub.siteDescription, '星辰微库，精选素材、资讯与周报。'),
    ogTemplate: asString(pub.ogTemplate, ''),
    ogDefaultImage: asString(pub.ogDefaultImage, ''),
    aiCrawlerPolicy: asString(pub.aiCrawlerPolicy, 'allow'),
    aiCrawlerBlocklist: asString(pub.aiCrawlerBlocklist, ''),
    robotsAllowCrawlers: asString(pub.robotsAllowCrawlers, 'Bytespider,Baiduspider,Sogou web spider,360Spider,YisouSpider,Quark'),
    robotsDisallow: asString(pub.robotsDisallow, '/search,/api/,/account/'),
    h5AlternateTemplate: asString(pub.h5AlternateTemplate, '')
  }
}

export function useApiBase(): string {
  return useSiteConfig().apiBase
}
