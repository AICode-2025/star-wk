import type { ArticleListItem, CategoryTreeNode, ResourceListItem, Tag } from '../shared/types'
import {
  TAXONOMY_PAGE_SIZE,
  buildTaxonomyEntries,
  flattenCategoryTree,
  taxonomyPagePath
} from '../shared/taxonomy'

interface ApiPage {
  list?: unknown[]
  total?: number
}

interface ApiEnvelope<T> {
  code?: number
  data?: T
}

interface NitroConfigLike {
  prerender?: {
    routes?: string[]
  }
}

interface NuxtLike {
  options: {
    runtimeConfig?: {
      public?: Record<string, unknown>
    }
  }
  hook: (name: string, fn: (nitroConfig: NitroConfigLike) => Promise<void>) => void
}

const SLUG_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/

function isSlug(value: unknown): value is string {
  return typeof value === 'string' && value.length >= 2 && value.length <= 96 && SLUG_RE.test(value)
}

function buildUrl(apiBase: string, path: string, query?: Record<string, string | number>): string {
  const base = String(apiBase || '').trim().replace(/\/+$/, '')
  const cleanPath = path.replace(/^\/+/, '')
  const params = new URLSearchParams()
  if (query) {
    for (const key of Object.keys(query)) params.set(key, String(query[key]))
  }
  const qs = params.toString()
  return `${base}/${cleanPath}${qs !== '' ? `?${qs}` : ''}`
}

async function fetchData<T>(url: string, timeoutMs = 4000): Promise<T | null> {
  const controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), timeoutMs)
  try {
    const res = await fetch(url, { headers: { Accept: 'application/json' }, signal: controller.signal })
    if (!res.ok) return null
    const body = await res.json() as ApiEnvelope<T>
    if (!body || body.code !== 0 || body.data === undefined || body.data === null) return null
    return body.data
  } catch {
    return null
  } finally {
    clearTimeout(timer)
  }
}

async function fetchList(apiBase: string, path: string): Promise<unknown[]> {
  const out: unknown[] = []
  const pageSize = 100
  const sort = path === 'weeklies' ? 'issue_no:desc' : (path === 'articles' ? 'published_at:desc' : 'created_at:desc')
  for (let page = 1; page <= 20; page += 1) {
    const url = buildUrl(apiBase, path, { channel: 'web', page, page_size: pageSize, sort })
    const data = await fetchData<ApiPage>(url)
    if (!data || !Array.isArray(data.list)) break
    out.push(...data.list)
    const total = Number(data.total || 0)
    if (data.list.length === 0 || out.length >= total || data.list.length < pageSize) break
  }
  return out
}

async function fetchCategories(apiBase: string): Promise<CategoryTreeNode[]> {
  const data = await fetchData<CategoryTreeNode[]>(buildUrl(apiBase, 'categories/tree'))
  return Array.isArray(data) ? data : []
}

async function fetchTags(apiBase: string): Promise<Tag[]> {
  const out: Tag[] = []
  const pageSize = 100
  for (let page = 1; page <= 20; page += 1) {
    const url = buildUrl(apiBase, 'tags', { page, page_size: pageSize, sort: 'tag_id:asc' })
    const data = await fetchData<ApiPage>(url)
    if (!data || !Array.isArray(data.list)) break
    out.push(...(data.list as Tag[]))
    const total = Number(data.total || 0)
    if (data.list.length === 0 || out.length >= total || data.list.length < pageSize) break
  }
  return out
}

/** 构建期从公开 API 枚举详情 slug 与分类/标签聚合路由（API 不可用时跳过，不阻塞 SSG）。 */
export default function prerenderRoutesModule(_options: unknown, nuxt: NuxtLike): void {
  nuxt.hook('nitro:config', async (nitroConfig) => {
    const runtimePublic = nuxt.options.runtimeConfig?.public || {}
    const apiBase = String(runtimePublic.apiBase || process.env.NUXT_PUBLIC_API_BASE || 'http://127.0.0.1:8899/api')
    const [resources, articles, weeklies, categories, tags] = await Promise.all([
      fetchList(apiBase, 'resources'),
      fetchList(apiBase, 'articles'),
      fetchList(apiBase, 'weeklies'),
      fetchCategories(apiBase),
      fetchTags(apiBase)
    ])
    const routes: string[] = []
    const seen = new Set<string>()
    const addRoute = (route: string): void => {
      if (route === '' || seen.has(route)) return
      seen.add(route)
      routes.push(route)
    }
    const addDetails = (prefix: string, items: unknown[]): void => {
      for (const item of items) {
        const slug = (item as { slug?: unknown } | null)?.slug
        if (!isSlug(slug)) continue
        addRoute(`${prefix}/${slug}`)
      }
    }
    addDetails('/resources', resources)
    addDetails('/articles', articles)
    addDetails('/weeklies', weeklies)

    addRoute('/categories')
    addRoute('/tags')
    const taxonomyEntries = buildTaxonomyEntries(
      flattenCategoryTree(categories),
      tags,
      resources as ResourceListItem[],
      articles as ArticleListItem[],
      TAXONOMY_PAGE_SIZE
    )
    for (const entry of taxonomyEntries) {
      addRoute(taxonomyPagePath(entry.kind, entry.slug, 1))
      for (let page = 2; page <= entry.totalPages; page += 1) {
        addRoute(taxonomyPagePath(entry.kind, entry.slug, page))
      }
    }

    const detailOrTaxonomyRoutes = routes.filter((route) => route !== '/categories' && route !== '/tags')
    if (detailOrTaxonomyRoutes.length === 0) {
      console.warn('[web] 构建期未获取到公开 API 详情/聚合路由（API 不可用或暂无已发布内容），仅预渲染静态页')
    }
    nitroConfig.prerender = nitroConfig.prerender || {}
    nitroConfig.prerender.routes = [...(nitroConfig.prerender.routes || []), ...routes]
  })
}
