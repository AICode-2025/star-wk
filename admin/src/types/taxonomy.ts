import type { PageQuery } from '@/api/http'
import type { AccountStatus } from './common'

export interface Category {
  category_id: number
  parent_id?: number | null
  name: string
  slug?: string | null
  sort?: number
  status?: AccountStatus
  mp_visible?: boolean
  mp_visible_effective?: boolean
  created_at?: string
  updated_at?: string
}

export interface CategoryListQuery extends PageQuery {
  parent_id?: number
}

export interface CategoryCreateRequest {
  parent_id?: number
  name: string
  slug?: string
  sort?: number
  status?: AccountStatus
  mp_visible?: boolean
}

export interface CategoryUpdateRequest {
  parent_id?: number
  name?: string
  slug?: string
  sort?: number
  status?: AccountStatus
  mp_visible?: boolean
}

export interface Tag {
  tag_id: number
  name: string
  slug?: string | null
  status?: AccountStatus
  mp_visible?: boolean
  created_at?: string
  updated_at?: string
}

export interface TagListQuery extends PageQuery {
  keyword?: string
}

export interface TagCreateRequest {
  name: string
  slug?: string
  status?: AccountStatus
  mp_visible?: boolean
}

export interface TagUpdateRequest {
  name?: string
  slug?: string
  status?: AccountStatus
  mp_visible?: boolean
}

/** 资讯分类/栏目（article_category，单级扁平） */
export interface ArticleCategory {
  category_id: number
  name: string
  slug?: string | null
  sort?: number
  status?: AccountStatus
  mp_visible?: boolean
  created_at?: string
  updated_at?: string
}

export interface ArticleCategoryListQuery extends PageQuery {
  keyword?: string
  status?: AccountStatus | ''
}

export interface ArticleCategoryCreateRequest {
  name: string
  slug?: string
  sort?: number
  status?: AccountStatus
  mp_visible?: boolean
}

export interface ArticleCategoryUpdateRequest {
  name?: string
  slug?: string
  sort?: number
  status?: AccountStatus
  mp_visible?: boolean
}

/** 资讯标签词典（article_tag，按名称匹配 article.tags） */
export interface ArticleTag {
  tag_id: number
  name: string
  slug?: string | null
  status?: AccountStatus
  mp_visible?: boolean
  created_at?: string
  updated_at?: string
}

export interface ArticleTagListQuery extends PageQuery {
  keyword?: string
  status?: AccountStatus | ''
}

export interface ArticleTagCreateRequest {
  name: string
  slug?: string
  status?: AccountStatus
  mp_visible?: boolean
}

export interface ArticleTagUpdateRequest {
  name?: string
  slug?: string
  status?: AccountStatus
  mp_visible?: boolean
}
