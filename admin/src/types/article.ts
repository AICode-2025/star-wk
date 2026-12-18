/**
 * 资讯与周报类型，字段口径对齐 contracts/admin.yaml
 * 相关路径：/articles、/articles/preview、/articles/{article_id}、/articles/{article_id}/publish、
 *          /articles/{article_id}/offline、/weeklies
 * 相关权限：article.view / article.edit / article.publish
 */

import type { PageQuery } from '@/api/http'
import type { ContentComplianceSummary } from './compliance'

/** 文章类型：article 资讯文章，weekly 周报 */
export type ArticleType = 'article' | 'weekly'

/** 文章状态：draft 草稿，published 已发布，offline 已下线 */
export type ArticleStatus = 'draft' | 'published' | 'offline'

/** 文章来源：manual 后台手工创建，import_biji 得到大脑导入素材转换 */
export type ArticleSourceType = 'manual' | 'import_biji'

/** 资讯/周报列表项（契约 components.schemas.ArticleListItem；不含 content_md/content_html） */
export interface ArticleListItem {
  article_id: number
  type: ArticleType
  category_id?: number | null
  issue_no?: string | null
  period_start?: string | null
  period_end?: string | null
  title: string
  summary?: string | null
  cover_key?: string | null
  cover_url?: string | null
  tags: string[]
  status: ArticleStatus
  mp_visible?: boolean
  mp_compliance?: ContentComplianceSummary
  source_type: ArticleSourceType
  source_ref?: string | null
  published_at?: string | null
  created_at: string
  updated_at: string
}

/** 资讯/周报详情（契约 components.schemas.Article） */
export interface Article extends ArticleListItem {
  content_md: string
  content_html: string | null
}

/** GET /articles 查询参数 */
export interface ArticleListQuery extends PageQuery {
  sort?: string
  keyword?: string
  type?: ArticleType | ''
  status?: ArticleStatus | ''
  source_type?: ArticleSourceType | ''
  tag?: string
  category_id?: number
  mp_visible?: boolean
}

/** GET /weeklies 查询参数 */
export interface WeeklyListQuery extends PageQuery {
  sort?: string
  keyword?: string
  status?: ArticleStatus | ''
  period_from?: string
  period_to?: string
  mp_visible?: boolean
}

/** POST /articles 请求体（契约 ArticleCreateRequest） */
export interface ArticleCreateRequest {
  type?: ArticleType
  category_id?: number | null
  issue_no?: string | null
  period_start?: string | null
  period_end?: string | null
  title: string
  summary?: string
  cover_key?: string
  tags?: string[]
  content_md: string
}

/** PATCH /articles/{article_id} 请求体（契约 ArticleUpdateRequest；status/type/source_type/source_ref 不可更新） */
export interface ArticleUpdateRequest {
  category_id?: number | null
  issue_no?: string | null
  period_start?: string | null
  period_end?: string | null
  title?: string
  summary?: string
  cover_key?: string
  tags?: string[]
  content_md?: string
}

/** POST /articles/{article_id}/publish 请求体（可省略；灰区放行） */
export interface ArticlePublishRequest {
  compliance_override?: { reason: string }
}

/** POST /articles/preview 请求体 */
export interface ArticlePreviewRequest {
  content_md: string
}

/** POST /articles/preview 响应数据 */
export interface ArticlePreviewData {
  content_html: string
}
