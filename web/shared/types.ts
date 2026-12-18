/**
 * 星辰微库 WEB（Nuxt 3 SSG）公开只读类型。
 * 字段名严格对照根目录 openapi.yaml，
 * 不引入管理端字段，不自行增删接口字段。
 */

export interface ApiEnvelope<T> {
  code: number
  message: string
  data: T
  request_id: string
}

export interface ApiErrorBody {
  code?: number
  message?: string
  data?: { fields?: Record<string, string[]> } | null
  request_id?: string
}

export interface PageData<T> {
  list: T[]
  total: number
  page: number
  page_size: number
}

export type ContentType = 'resource' | 'article' | 'weekly'

export type ResourceType =
  | 'book'
  | 'course'
  | 'video'
  | 'audio'
  | 'document'
  | 'image'
  | 'software'
  | 'archive'
  | 'dataset'
  | 'template'
  | 'link'
  | 'pan'

export type ResourceSubtype = 'info_gap' | 'project_teardown' | 'source_code'

export type StorageKind = 'hosted' | 'link_only'

export type AccessMode = 'free' | 'membership' | 'single_purchase' | 'both'

export type ArticleType = 'article' | 'weekly'

export interface RelatedLink {
  content_type: ContentType
  slug: string
  title: string
}

export interface SeoMeta {
  seo_title: string
  seo_description: string
  summary?: string | null
  key_points?: string[]
  related_links?: RelatedLink[]
  author_name?: string | null
  source_name?: string | null
  source_url?: string | null
  canonical_path: string
  og_image_url?: string | null
  noindex: boolean
  content_updated_at?: string | null
}

export interface CategoryBrief {
  category_id: number
  name: string
  slug?: string | null
}

export interface Category extends CategoryBrief {
  parent_id?: number
  sort?: number
  status?: 'active' | 'disabled'
  created_at?: string
  updated_at?: string
}

export interface CategoryTreeNode extends Category {
  children: CategoryTreeNode[]
}

export interface TagBrief {
  tag_id: number
  name: string
  slug?: string | null
}

export interface Tag extends TagBrief {
  status?: 'active' | 'disabled'
  created_at?: string
  updated_at?: string
}

export interface ResourceLinkSummary {
  available: boolean
  status: 'valid' | 'invalid' | 'expired' | 'removed' | null
  expires_at?: string | null
  requires_code?: boolean
}

export interface PurchaseGuidance {
  purchase_entry_visible: boolean
  purchase_channel: 'wechat_jsapi' | 'wechat_h5' | 'alipay_wap' | null
  purchase_channels?: Array<'wechat_jsapi' | 'wechat_h5' | 'alipay_wap'>
  purchase_hidden_reason:
    | 'ios_mp_weixin'
    | 'platform_not_supported_in_stage1b'
    | 'platform_not_supported_in_stage2'
    | null
}

export interface ResourceListItem {
  resource_id: number
  content_type?: ContentType
  slug?: string | null
  cover_url?: string | null
  type: ResourceType
  subtype?: ResourceSubtype | null
  title: string
  subtitle?: string | null
  summary?: string | null
  format?: string | null
  storage_kind: StorageKind
  is_paid: boolean
  price_cents?: number | null
  access_mode: AccessMode
  requires_entitlement: boolean
  has_entitlement?: boolean
  link?: ResourceLinkSummary
  category_ids?: number[]
  tag_ids?: number[]
  seo?: SeoMeta
  created_at?: string
  updated_at?: string
}

export interface ResourceDetail extends ResourceListItem {
  categories: CategoryBrief[]
  tags: TagBrief[]
  creator_display_name: string | null
  purchase?: PurchaseGuidance
  size_bytes?: number
  metadata?: Record<string, unknown> | null
}

export interface ArticleListItem {
  article_id: number
  content_type?: ContentType
  slug?: string | null
  type: ArticleType
  issue_no?: string | null
  period_start?: string | null
  period_end?: string | null
  title: string
  summary?: string | null
  cover_url?: string | null
  tags: string[]
  seo?: SeoMeta
  published_at?: string | null
}

export interface ArticleDetail extends ArticleListItem {
  content_html: string | null
}

export interface SignedDownloadUrl {
  url: string
  expires_at: string
  expires_in: number
}

export interface SignedLinkRedirect {
  url: string
  resource_id: number
  expires_at: string
  expires_in: number
}

export interface RedirectRule {
  from: string
  to: string
  status: number
}
