/**
 * 专题合集类型，字段口径对齐 contracts/admin.yaml
 * 相关路径：/topics、/topics/{topic_id}、/topics/{topic_id}/items、
 *          /topics/{topic_id}/publish、/topics/{topic_id}/offline
 * 相关权限：topic.view / topic.edit / topic.publish
 */

import type { PageQuery } from '@/api/http'

/** 管理端内容类型（契约 ContentType）：resource 资源、article 资讯、weekly 周报 */
export type ContentType = 'resource' | 'article' | 'weekly'

/** 专题合集类型（契约 TopicKind）：topic 专题、collection 合集 */
export type TopicKind = 'topic' | 'collection'

/** 专题合集状态（契约 TopicStatus）：draft 草稿、published 已发布、offline 已下线 */
export type TopicStatus = 'draft' | 'published' | 'offline'

/** 专题关联内容条目（契约 TopicItem） */
export interface TopicItem {
  item_id: number
  content_type: ContentType
  content_id: number
  sort: number
  content_title?: string | null
  content_status?: 'draft' | 'published' | 'offline' | null
  content_exists: boolean
  created_at: string
}

/** 专题/合集列表项（契约 TopicListItem） */
export interface TopicListItem {
  topic_id: number
  kind: TopicKind
  title: string
  subtitle?: string | null
  summary?: string | null
  cover_key?: string | null
  cover_url?: string | null
  status: TopicStatus
  mp_visible: boolean
  sort: number
  item_count: number
  published_at?: string | null
  created_at: string
  updated_at: string
}

/** 专题/合集详情（契约 Topic） */
export interface Topic extends TopicListItem {
  description: string | null
  created_by: number
  items: TopicItem[]
}

/** GET /topics 查询参数（排序白名单：topic_id / sort / updated_at / published_at） */
export interface TopicListQuery extends PageQuery {
  sort?: string
  keyword?: string
  kind?: TopicKind | ''
  status?: TopicStatus | ''
  mp_visible?: boolean
}

/** POST /topics 请求体（契约 TopicCreateRequest） */
export interface TopicCreateRequest {
  kind?: TopicKind
  title: string
  subtitle?: string | null
  summary?: string | null
  description?: string | null
  cover_key?: string | null
  mp_visible?: boolean
  sort?: number
}

/** PATCH /topics/{topic_id} 请求体（契约 TopicUpdateRequest；status/published_at/item_count/created_by 不可更新） */
export interface TopicUpdateRequest {
  kind?: TopicKind
  title?: string
  subtitle?: string | null
  summary?: string | null
  description?: string | null
  cover_key?: string | null
  mp_visible?: boolean
  sort?: number
}

/** PUT /topics/{topic_id}/items 单条输入（契约 TopicItemInput） */
export interface TopicItemInput {
  content_type: ContentType
  content_id: number
  sort?: number
}

/** PUT /topics/{topic_id}/items 请求体（契约 TopicItemsReplaceRequest；items 0..200） */
export interface TopicItemsReplaceRequest {
  items: TopicItemInput[]
}
