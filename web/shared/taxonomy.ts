/** 分类/标签静态聚合页纯函数：路由路径、slug 校验与分页计算（构建期与 Nitro 共用）。 */
import type { ArticleListItem, CategoryTreeNode, ResourceListItem, Tag } from './types'

export const TAXONOMY_PAGE_SIZE = 20

const TAXONOMY_SLUG_RE = /^[A-Za-z0-9][A-Za-z0-9_-]{0,95}$/

export type TaxonomyKind = 'category' | 'tag'

export interface TaxonomyEntry {
  kind: TaxonomyKind
  id: number
  name: string
  slug: string
  resourceCount: number
  articleCount: number
  totalPages: number
}

export function isValidTaxonomySlug(value: unknown): value is string {
  return typeof value === 'string' && TAXONOMY_SLUG_RE.test(value)
}

export function flattenCategoryTree(nodes: CategoryTreeNode[] | null | undefined): CategoryTreeNode[] {
  const out: CategoryTreeNode[] = []
  const seen = new Set<number>()
  const walk = (list: CategoryTreeNode[] | null | undefined): void => {
    if (!Array.isArray(list)) return
    for (const node of list) {
      if (!node || typeof node !== 'object') continue
      if (typeof node.category_id === 'number' && !seen.has(node.category_id)) {
        seen.add(node.category_id)
        out.push(node)
      }
      walk(node.children)
    }
  }
  walk(nodes)
  return out
}

export function categoryPath(slug: string): string {
  return `/categories/${encodeURIComponent(slug)}`
}

export function tagPath(slug: string): string {
  return `/tags/${encodeURIComponent(slug)}`
}

export function taxonomyPath(kind: TaxonomyKind, slug: string): string {
  return kind === 'category' ? categoryPath(slug) : tagPath(slug)
}

export function taxonomyPagePath(kind: TaxonomyKind, slug: string, page: number): string {
  const base = taxonomyPath(kind, slug)
  const safePage = Number.isFinite(page) && page > 1 ? Math.floor(page) : 1
  return safePage > 1 ? `${base}/page/${safePage}` : base
}

export function taxonomyTotalPages(resourceCount: number, articleCount: number, pageSize = TAXONOMY_PAGE_SIZE): number {
  const size = Math.max(1, Number(pageSize) || TAXONOMY_PAGE_SIZE)
  const resourcePages = Math.ceil(Math.max(0, Number(resourceCount) || 0) / size)
  const articlePages = Math.ceil(Math.max(0, Number(articleCount) || 0) / size)
  return Math.max(1, resourcePages, articlePages)
}

function addCount(map: Map<number, number>, id: number, seen: Set<number>): void {
  if (seen.has(id)) return
  seen.add(id)
  map.set(id, (map.get(id) || 0) + 1)
}

/** 依据全量公开资源/资讯计算每个分类、标签的聚合分页数（分类仅含资源，标签含资源与资讯）。 */
export function buildTaxonomyEntries(
  categories: Array<CategoryTreeNode | { category_id: number; name: string; slug?: string | null }>,
  tags: Array<Tag | { tag_id: number; name: string; slug?: string | null }>,
  resources: ResourceListItem[],
  articles: ArticleListItem[],
  pageSize = TAXONOMY_PAGE_SIZE
): TaxonomyEntry[] {
  const resourceByCategory = new Map<number, number>()
  const resourceByTag = new Map<number, number>()
  for (const item of resources) {
    if (!item) continue
    const categoryIds = Array.isArray(item.category_ids) ? item.category_ids : []
    const categorySeen = new Set<number>()
    for (const id of categoryIds) {
      if (typeof id === 'number' && id > 0) addCount(resourceByCategory, id, categorySeen)
    }
    const tagIds = Array.isArray(item.tag_ids) ? item.tag_ids : []
    const tagSeen = new Set<number>()
    for (const id of tagIds) {
      if (typeof id === 'number' && id > 0) addCount(resourceByTag, id, tagSeen)
    }
  }

  const articleByTagName = new Map<string, number>()
  for (const item of articles) {
    if (!item) continue
    const names = Array.isArray(item.tags) ? item.tags : []
    const seen = new Set<string>()
    for (const raw of names) {
      const name = String(raw || '')
      if (name === '' || seen.has(name)) continue
      seen.add(name)
      articleByTagName.set(name, (articleByTagName.get(name) || 0) + 1)
    }
  }

  const entries: TaxonomyEntry[] = []
  for (const category of categories) {
    if (!category || typeof category.category_id !== 'number') continue
    if (!isValidTaxonomySlug(category.slug)) continue
    const resourceCount = resourceByCategory.get(category.category_id) || 0
    entries.push({
      kind: 'category',
      id: category.category_id,
      name: String(category.name || ''),
      slug: category.slug,
      resourceCount,
      articleCount: 0,
      totalPages: taxonomyTotalPages(resourceCount, 0, pageSize)
    })
  }
  for (const tag of tags) {
    if (!tag || typeof tag.tag_id !== 'number') continue
    if (!isValidTaxonomySlug(tag.slug)) continue
    const resourceCount = resourceByTag.get(tag.tag_id) || 0
    const articleCount = articleByTagName.get(String(tag.name || '')) || 0
    entries.push({
      kind: 'tag',
      id: tag.tag_id,
      name: String(tag.name || ''),
      slug: tag.slug,
      resourceCount,
      articleCount,
      totalPages: taxonomyTotalPages(resourceCount, articleCount, pageSize)
    })
  }
  return entries
}
