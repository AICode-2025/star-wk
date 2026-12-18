import { fetchAllTags, getCategoryTree, listArticles, listResources, listWeeklies } from '../../lib/api'
import { resolveContentPath } from '../../shared/seo-core'
import { flattenCategoryTree } from '../../shared/taxonomy'
import type { ArticleListItem, CategoryTreeNode, ContentType, PageData, ResourceListItem, Tag } from '../../shared/types'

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

function toStringValue(value: unknown, fallback: string): string {
  if (typeof value === 'string' && value.trim() !== '') return value.trim()
  return fallback
}

export function getSiteConfig(): SiteConfig {
  const runtime = useRuntimeConfig()
  const pub = ((runtime.public || {}) as Record<string, unknown>)
  return {
    apiBase: toStringValue(pub.apiBase, 'http://127.0.0.1:8899/api'),
    siteUrl: toStringValue(pub.siteUrl, 'https://web.example.invalid').replace(/\/+$/, ''),
    siteName: toStringValue(pub.siteName, '星辰微库'),
    siteDescription: toStringValue(pub.siteDescription, '星辰微库，精选素材、资讯与周报。'),
    ogTemplate: toStringValue(pub.ogTemplate, ''),
    ogDefaultImage: toStringValue(pub.ogDefaultImage, ''),
    aiCrawlerPolicy: toStringValue(pub.aiCrawlerPolicy, 'allow'),
    aiCrawlerBlocklist: toStringValue(pub.aiCrawlerBlocklist, ''),
    robotsAllowCrawlers: toStringValue(pub.robotsAllowCrawlers, 'Bytespider,Baiduspider,Sogou web spider,360Spider,YisouSpider,Quark'),
    robotsDisallow: toStringValue(pub.robotsDisallow, '/search,/api/,/account/'),
    h5AlternateTemplate: toStringValue(pub.h5AlternateTemplate, '')
  }
}

async function fetchAllPages<T>(fetchPage: (page: number) => Promise<PageData<T>>): Promise<T[]> {
  const out: T[] = []
  const pageSize = 100
  try {
    for (let page = 1; page <= 50; page += 1) {
      const data = await fetchPage(page)
      const list = data && Array.isArray(data.list) ? data.list : []
      out.push(...list)
      const total = Number(data?.total || 0)
      if (list.length === 0 || out.length >= total || list.length < pageSize) break
    }
  } catch {
    return out
  }
  return out
}

export function fetchAllResources(apiBase: string): Promise<ResourceListItem[]> {
  return fetchAllPages<ResourceListItem>((page) => listResources(apiBase, {
    page,
    page_size: 100,
    sort: 'created_at:desc',
    channel: 'web'
  }))
}

export function fetchAllArticles(apiBase: string): Promise<ArticleListItem[]> {
  return fetchAllPages<ArticleListItem>((page) => listArticles(apiBase, {
    page,
    page_size: 100,
    sort: 'published_at:desc',
    channel: 'web'
  }))
}

export function fetchAllWeeklies(apiBase: string): Promise<ArticleListItem[]> {
  return fetchAllPages<ArticleListItem>((page) => listWeeklies(apiBase, {
    page,
    page_size: 100,
    sort: 'issue_no:desc',
    channel: 'web'
  }))
}

export async function fetchAllCategories(apiBase: string): Promise<CategoryTreeNode[]> {
  try {
    return flattenCategoryTree(await getCategoryTree(apiBase))
  } catch {
    return []
  }
}

export function fetchAllTaxonomyTags(apiBase: string): Promise<Tag[]> {
  return fetchAllTags(apiBase)
}

export function itemCanonicalPath(contentType: ContentType, item: { slug?: string | null; seo?: { canonical_path?: string | null } }): string {
  return resolveContentPath(contentType, item.slug, item.seo?.canonical_path)
}

export function itemIsIndexable(item: { slug?: string | null; seo?: { noindex?: boolean } }): boolean {
  return item.seo?.noindex !== true && typeof item.slug === 'string' && item.slug.length > 0
}

export function itemLastmod(item: { seo?: { content_updated_at?: string | null }; updated_at?: string; published_at?: string | null }): string {
  const raw = item.seo?.content_updated_at || item.updated_at || item.published_at || ''
  if (!raw) return ''
  const date = new Date(raw)
  if (!Number.isNaN(date.getTime())) return date.toISOString()
  return String(raw)
}
