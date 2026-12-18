import type { ArticleListItem, ResourceListItem } from '~/shared/types'
import type { TaxonomyKind } from '~/shared/taxonomy'
import {
  TAXONOMY_PAGE_SIZE,
  flattenCategoryTree,
  isValidTaxonomySlug,
  taxonomyPagePath,
  taxonomyPath,
  taxonomyTotalPages
} from '~/shared/taxonomy'
import {
  buildBreadcrumbJsonLd,
  buildItemListJsonLd,
  resolveContentPath
} from '~/shared/seo-core'
import { emptyPage } from '~/shared/format'
import {
  fetchAllTags,
  getCategoryTree,
  listArticles,
  listResources
} from '~/lib/api'

export interface TaxonomyArchiveData {
  kind: TaxonomyKind
  slug: string
  page: number
  pageSize: number
  taxonomy: { id: number; name: string; slug: string }
  resources: ResourceListItem[]
  resourceTotal: number
  articles: ArticleListItem[]
  articleTotal: number
  totalPages: number
  basePath: string
  path: string
  kindLabel: string
}

export async function useTaxonomyArchive(kind: TaxonomyKind, slug: string, rawPage: number): Promise<TaxonomyArchiveData> {
  const apiBase = useApiBase()
  const page = Number.isFinite(rawPage) && rawPage >= 1 ? Math.floor(rawPage) : 1
  const kindLabel = kind === 'category' ? '分类' : '标签'

  const { data } = await useAsyncData<TaxonomyArchiveData | null>(`taxonomy-${kind}-${slug}-${page}`, async () => {
    let taxonomy: { id: number; name: string; slug: string } | null = null
    if (kind === 'category') {
      let tree: Awaited<ReturnType<typeof getCategoryTree>> = []
      try {
        tree = await getCategoryTree(apiBase)
      } catch {
        tree = []
      }
      const found = flattenCategoryTree(tree).find((item) => item.slug === slug && isValidTaxonomySlug(item.slug))
      if (found) taxonomy = { id: found.category_id, name: found.name, slug: String(found.slug) }
    } else {
      const tags = await fetchAllTags(apiBase)
      const found = tags.find((item) => item.slug === slug && isValidTaxonomySlug(item.slug))
      if (found) taxonomy = { id: found.tag_id, name: found.name, slug: String(found.slug) }
    }
    if (!taxonomy) return null

    let resources = emptyPage<ResourceListItem>(page, TAXONOMY_PAGE_SIZE)
    let articles = emptyPage<ArticleListItem>(page, TAXONOMY_PAGE_SIZE)

    try {
      resources = await listResources(apiBase, kind === 'category'
        ? {
            page,
            page_size: TAXONOMY_PAGE_SIZE,
            category_id: taxonomy.id,
            sort: 'created_at:desc',
            channel: 'web'
          }
        : {
            page,
            page_size: TAXONOMY_PAGE_SIZE,
            tag_id: taxonomy.id,
            sort: 'created_at:desc',
            channel: 'web'
          })
    } catch {
      resources = emptyPage<ResourceListItem>(page, TAXONOMY_PAGE_SIZE)
    }

    if (kind === 'tag' && taxonomy.name.length > 0 && taxonomy.name.length <= 32) {
      try {
        articles = await listArticles(apiBase, {
          page,
          page_size: TAXONOMY_PAGE_SIZE,
          tag: taxonomy.name,
          sort: 'published_at:desc',
          channel: 'web'
        })
      } catch {
        articles = emptyPage<ArticleListItem>(page, TAXONOMY_PAGE_SIZE)
      }
    }

    const resourceTotal = Math.max(0, Number(resources.total) || 0)
    const articleTotal = Math.max(0, Number(articles.total) || 0)
    return {
      kind,
      slug,
      page,
      pageSize: TAXONOMY_PAGE_SIZE,
      taxonomy,
      resources: Array.isArray(resources.list) ? resources.list : [],
      resourceTotal,
      articles: Array.isArray(articles.list) ? articles.list : [],
      articleTotal,
      totalPages: taxonomyTotalPages(resourceTotal, articleTotal, TAXONOMY_PAGE_SIZE),
      basePath: taxonomyPath(kind, slug),
      path: taxonomyPagePath(kind, slug, page),
      kindLabel
    }
  })

  const archive = data.value
  if (!archive) {
    throw createError({ statusCode: 404, statusMessage: '分类或标签不存在', fatal: true })
  }
  return archive
}

/** 在页面 setup 顶层调用（需在 await 之后由页面 setup 保持 Nuxt 上下文）。 */
export function useTaxonomyPageSeo(archive: TaxonomyArchiveData): void {
  const site = useSiteConfig()
  const pageSuffix = archive.page > 1 ? ` - 第 ${archive.page} 页` : ''
  const breadcrumbs = [
    { name: '首页', path: '/' },
    { name: archive.kindLabel, path: archive.kind === 'category' ? '/categories' : '/tags' },
    { name: archive.taxonomy.name }
  ]
  const itemEntries = [
    ...archive.resources.map((item) => ({
      title: item.title,
      path: resolveContentPath('resource', item.slug, item.seo?.canonical_path)
    })),
    ...archive.articles.map((item) => ({
      title: item.title,
      path: resolveContentPath('article', item.slug, item.seo?.canonical_path)
    }))
  ]

  usePageSeo({
    title: `${archive.taxonomy.name} - ${archive.kindLabel}聚合${pageSuffix} - ${site.siteName}`,
    description: `${site.siteName}「${archive.taxonomy.name}」${archive.kindLabel}聚合页，收录相关公开素材与资讯。`,
    canonicalPath: archive.path,
    ogType: 'website',
    jsonLd: [
      buildBreadcrumbJsonLd(site.siteUrl, breadcrumbs),
      buildItemListJsonLd(site.siteUrl, `${archive.taxonomy.name} · ${archive.kindLabel}聚合`, itemEntries)
    ]
  })
}
