/** 国内/海外分发配置的轻量约束与序列化（与 BullFlow useDistributionConfig 对齐，覆盖可见平台） */
import type { DistributeConfig, TlfCategoryNode } from '@/api/content-flow'
import { isOverseaPlatform } from './contentUtils'

export type PublishKind = 'video' | 'article' | 'dynamic'

export interface DistCategorySel {
  l1: TlfCategoryNode | null
  l2: TlfCategoryNode | null
}

export interface DistributionDraft {
  platforms: string[]
  accounts: Record<string, string[]>
  isPublic: boolean
  original: boolean
  ai: boolean
  category: Record<string, DistCategorySel>
  redditSubreddit: string
}

const SUPPORTS: Record<string, PublishKind[]> = {
  DouYin: ['video', 'article', 'dynamic'],
  KuaiShou: ['video', 'dynamic'],
  XiaoHongShu: ['video', 'dynamic'],
  BiLiBiLi: ['video', 'article'],
  BaiJiaHao: ['video', 'article', 'dynamic'],
  TouTiaoHao: ['video', 'article', 'dynamic'],
  XinLangWeiBo: ['video', 'article', 'dynamic'],
  ShiPinHao: ['video', 'dynamic'],
  ZhiHu: ['article', 'dynamic'],
  WeiXinGongZhongHao: ['article'],
  DuoDuoShiPin: ['video'],
  LinkedIn: ['dynamic'],
  Facebook: ['dynamic', 'video'],
  Reddit: ['article'],
  Instagram: ['dynamic', 'video'],
  YouTube: ['video'],
  Twitter: ['dynamic', 'video'],
}

const CATEGORY_REQUIRED = new Set([
  'BiLiBiLi:video',
  'BaiJiaHao:article',
  'ACFun:article',
])
const CATEGORY_OPTIONAL = new Set([
  'XinLangWeiBo:video',
  'BiLiBiLi:article',
  'MeiPai:video',
  'DaYuHao:video',
  'DaYuHaoVideo:video',
  'WiFiWanNengYaoShi:article',
])

const AI_EXTRAS: Record<string, Partial<Record<PublishKind, Record<string, number>>>> = {
  DouYin: { video: { statement: 3 }, dynamic: { statement: 3 } },
  KuaiShou: { video: { statement: 1 }, dynamic: { statement: 1 } },
  XiaoHongShu: { video: { statement: 2 }, dynamic: { statement: 2 } },
  BiLiBiLi: { video: { statement: 1 } },
  BaiJiaHao: { video: { statement: 1 }, article: { statement: 1 } },
  TouTiaoHao: { video: { statement: 3 }, article: { statement: 3 } },
  XinLangWeiBo: { dynamic: { statement: 1 } },
  ZhiHu: { article: { statement: 5 } },
}

const ORIGINAL_EXTRAS: Record<string, Partial<Record<PublishKind, Record<string, number>>>> = {
  ShiPinHao: { video: {}, dynamic: {} },
  XiaoHongShu: { video: { statement: 3 }, dynamic: { statement: 3 } },
  BiLiBiLi: { video: { create_type: 1 }, article: { create_type: 1 } },
  XinLangWeiBo: { video: {}, article: {}, dynamic: {} },
  ZhiHu: { article: {}, dynamic: {} },
}

const PRIVATE_UNSUPPORTED = new Set(['DuoDuoShiPin', 'MeiPai', 'ACFun', 'YiCheHao', 'MeiYou'])

export function platformSupports(code: string, kind: PublishKind): boolean {
  const list = SUPPORTS[code]
  if (!list) return true
  return list.includes(kind)
}

export function getKindForPlatform(code: string, allowedKinds: PublishKind[]): PublishKind | undefined {
  return allowedKinds.find((kind) => platformSupports(code, kind))
}

export function categoryRequirement(code: string, kind: PublishKind): 'required' | 'optional' | 'none' {
  const key = `${code}:${kind}`
  if (CATEGORY_REQUIRED.has(key)) return 'required'
  if (CATEGORY_OPTIONAL.has(key)) return 'optional'
  return 'none'
}

export function inferPublishKind(contentType: string | undefined, layout?: string | null): PublishKind {
  if (layout === 'mixed') return 'article'
  if (layout === 'dynamic') return 'dynamic'
  if (contentType === 'video') return 'video'
  if (contentType === 'article') return 'article'
  return 'dynamic'
}

export function allowedKindsForContentType(
  contentType: string | undefined,
  layout?: string | null,
): PublishKind[] {
  if (layout === 'mixed') return ['article']
  if (layout === 'dynamic') return ['dynamic']
  if (contentType === 'video') return ['video']
  if (contentType === 'article') return ['article', 'dynamic']
  return ['dynamic']
}

const HTML_ARTICLE_PLATFORMS = new Set([
  'WeiXinGongZhongHao',
  'ZhiHu',
  'BaiJiaHao',
  'TouTiaoHao',
  'XinLangWeiBo',
  'BiLiBiLi',
])

export function articleSupportsHtml(code: string): boolean {
  return HTML_ARTICLE_PLATFORMS.has(code)
}

const TOPICS_FIELD_KINDS = new Set([
  'DouYin:article',
  'ZhiHu:article',
  'ZhiHu:dynamic',
  'YiCheHao:article',
])

export function tagsFieldName(code: string, kind: PublishKind): 'tags' | 'topics' {
  return TOPICS_FIELD_KINDS.has(`${code}:${kind}`) ? 'topics' : 'tags'
}

export function kindLabel(kind: PublishKind): string {
  if (kind === 'video') return '视频'
  if (kind === 'article') return '文章'
  return '图文'
}

export function defaultDistributionDraft(): DistributionDraft {
  return {
    platforms: [],
    accounts: {},
    isPublic: true,
    original: false,
    ai: false,
    category: {},
    redditSubreddit: '',
  }
}

export function hydrateDistribution(
  cfg: DistributeConfig | null | undefined,
  fallbackPlatformCode?: string | null,
  fallbackAccountIds?: string[] | null,
): DistributionDraft {
  const draft = defaultDistributionDraft()
  if (cfg?.platforms?.length) {
    draft.platforms = [...cfg.platforms]
    for (const code of cfg.platforms) {
      draft.accounts[code] = [...(cfg.accounts?.[code] ?? [])]
    }
    if (cfg.ui) {
      draft.isPublic = cfg.ui.isPublic !== false
      draft.original = !!cfg.ui.original
      draft.ai = !!cfg.ui.ai
      draft.category = { ...(cfg.ui.category as Record<string, DistCategorySel>) }
    }
    const reddit = cfg.extras?.Reddit as { extra?: { subreddit?: string } } | undefined
    draft.redditSubreddit = reddit?.extra?.subreddit ?? ''
    return draft
  }
  if (fallbackPlatformCode && fallbackAccountIds?.length) {
    draft.platforms = [fallbackPlatformCode]
    draft.accounts = { [fallbackPlatformCode]: [...fallbackAccountIds] }
  }
  return draft
}

function extrasFor(code: string, kind: PublishKind, draft: DistributionDraft): Record<string, unknown> {
  const out: Record<string, unknown> = {}
  if (draft.isPublic) {
    out.visible_type = 0
  } else if (!PRIVATE_UNSUPPORTED.has(code)) {
    out.visible_type = 1
  } else {
    out.visible_type = 0
  }
  if (draft.ai) {
    const ext = AI_EXTRAS[code]?.[kind]
    if (ext) Object.assign(out, ext)
  }
  if (draft.original) {
    const ext = ORIGINAL_EXTRAS[code]?.[kind]
    if (ext) {
      for (const [key, value] of Object.entries(ext)) {
        if (out[key] === undefined) out[key] = value
      }
    }
  }
  const sel = draft.category[code]
  if (sel?.l1) {
    const { child: _child, ...l1 } = sel.l1
    out.category = l1
    if (sel.l2) {
      const { child: _child2, ...l2 } = sel.l2
      out.sub_category = l2
    }
  }
  if (code === 'Reddit' && draft.redditSubreddit.trim()) {
    out.extra = { subreddit: draft.redditSubreddit.trim() }
  }
  return out
}

/** 按每个平台实际 kind 序列化 extras（ScheduleEditor / Publish 共用） */
export function serializeDistributionWithKinds(
  draft: DistributionDraft,
  allowedKinds: PublishKind[],
): DistributeConfig {
  const accounts: Record<string, string[]> = {}
  const extras: Record<string, Record<string, unknown>> = {}
  const uiCategory: Record<string, DistCategorySel> = {}
  for (const code of draft.platforms) {
    const kind = getKindForPlatform(code, allowedKinds) ?? allowedKinds[0] ?? 'dynamic'
    accounts[code] = [...(draft.accounts[code] ?? [])]
    extras[code] = extrasFor(code, kind, draft)
    if (draft.category[code]?.l1) uiCategory[code] = draft.category[code]
  }
  const ui = {
    isPublic: draft.isPublic,
    original: draft.original,
    ai: draft.ai,
    category: uiCategory as unknown as Record<string, { l1: unknown; l2: unknown }>,
  }
  return {
    platforms: [...draft.platforms],
    accounts,
    extras,
    ui,
  }
}

export function validateDistribution(
  draft: DistributionDraft,
  allowedKinds: PublishKind[],
): string | null {
  if (draft.platforms.length === 0) return '请至少选择一个分发平台'
  for (const code of draft.platforms) {
    if ((draft.accounts[code]?.length ?? 0) === 0) return '每个分发平台至少选择一个账号'
  }
  for (const code of draft.platforms) {
    const kind = getKindForPlatform(code, allowedKinds) ?? allowedKinds[0] ?? 'dynamic'
    if (categoryRequirement(code, kind) === 'required' && !draft.category[code]?.l1) {
      return `「${code}」需选择内容分类`
    }
  }
  if (draft.platforms.includes('Reddit') && !draft.redditSubreddit.trim()) {
    return '请填写 Reddit 版块名'
  }
  return null
}

export function isOverseaCode(code: string): boolean {
  return isOverseaPlatform(code)
}
