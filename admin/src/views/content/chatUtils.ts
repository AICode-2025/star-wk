/** 对话页共用的轻量配置与参考素材类型（对齐 BullFlow pages/chat） */
import type { ReferenceConfig } from '@/api/content-flow'

export type ChatMode = 'agent' | 'fast'
export type FastType = 'article' | 'image' | 'video'

export interface Ability {
  id: string
  label: string
  prompt: string
  mode: ChatMode | 'both'
}

export const agentAbilities: Ability[] = [
  { id: 'publish-tk', label: '发布 TikTok', prompt: '请为 TikTok 平台生成一条短视频内容（含脚本、画面描述与字幕），主题是：', mode: 'agent' },
  { id: 'publish-yt', label: '发布 YouTube', prompt: '请为 YouTube 平台生成一条视频内容（含标题、开场、正文与 CTA），主题是：', mode: 'agent' },
  { id: 'publish-fb', label: '发布 Facebook', prompt: '请为 Facebook 平台生成一条带图文案（控制 1-3 段，含 hashtag），主题是：', mode: 'agent' },
  { id: 'analyze-hot', label: '拆解爆款', prompt: '请分析以下爆款内容的成功要素（开场、节奏、卖点、转化路径），并给出可复用的模板：', mode: 'agent' },
  { id: 'article-kb', label: '写文章入库', prompt: '请基于知识库与企业档案撰写一篇文章，主题与要求：', mode: 'agent' },
  { id: 'inspire', label: '给我灵感', prompt: '基于我的品牌与产品，给我 5 个本周可发布的内容选题（含标题、形式、目标人群）：', mode: 'agent' },
]

export const fastAbilities: Ability[] = [
  { id: 'hot-video', label: '爆款短视频', prompt: '生成一条 30 秒爆款短视频脚本，产品卖点是：', mode: 'fast' },
  { id: 'social-post', label: '社媒图文', prompt: '生成一段适合社媒的图文文案（短、强钩子、含 hashtag），主题：', mode: 'fast' },
  { id: 'seo-article', label: 'SEO 文章', prompt: '生成一篇 SEO 友好的文章（含标题、副标题、关键词布局），主题与目标关键词：', mode: 'fast' },
  { id: 'poster', label: '产品海报', prompt: '生成一张产品海报的视觉描述与文案（主标、副标、CTA），产品与卖点：', mode: 'fast' },
  { id: 'golden-3s', label: '黄金 3 秒', prompt: '为以下产品/选题生成 5 个黄金 3 秒开场（每个 1-2 句，强钩子）：', mode: 'fast' },
  { id: 'selling-angle', label: '卖点角度', prompt: '为以下产品分析 5 个差异化卖点角度（不要重复同质化卖点）：', mode: 'fast' },
]

export const FAST_MODE_PROMPT_PREFIX = '[快速模式] 请精炼、直接给出结果，不要过多寒暄与对话。\n\n'

export const FAST_TYPE_PLACEHOLDER: Record<FastType, string> = {
  article: '描述你想要的文章主题、要点或风格…',
  image: '描述你想要的画面、风格、构图…',
  video: '描述你想要的视频画面、镜头、节奏…',
}

export interface FastParamsState {
  article: { templateLabel: string }
  image: { provider: string; size: string }
  video: { provider: string; resolution: string; duration: number; enableAudio: boolean }
}

export const DEFAULT_FAST_PARAMS: FastParamsState = {
  article: { templateLabel: '' },
  image: { provider: 'azure', size: '1024x1024' },
  video: { provider: 'doubao', resolution: '720p', duration: 5, enableAudio: true },
}

export interface QuickTool {
  id: string
  title: string
  desc: string
  to?: string
  prompt?: string
}

export const quickTools: QuickTool[] = [
  { id: 'video', title: '视频制作', desc: '带货视频 / 口播 / 短视频脚本', to: '/content-creation/generation/video' },
  { id: 'image', title: '图文生成', desc: '多图 / 海报 / 图文动态', to: '/content-creation/generation/image' },
  { id: 'article', title: '文章创作', desc: 'SEO 文 / 公众号 / 长文带稿', to: '/content-creation/generation/article' },
  { id: 'poster', title: '营销文案', desc: '黄金 3 秒 / 卖点 / 短文案', prompt: '请为我生成一组营销文案（黄金 3 秒、卖点、CTA），目标产品与场景：' },
  { id: 'analytics', title: '内容分析', desc: '拆解爆款 / 优化建议', prompt: '请帮我分析以下内容的爆款要素，并给出可复用的优化建议：' },
]

export const inspirationPrompts: { id: string; title: string; desc: string; prompt: string }[] = [
  {
    id: 'i1',
    title: '短视频脚本：38 秒讲透产品三大卖点',
    desc: '开箱体验 · 强钩子',
    prompt: '请按时间轴生成一条 38 秒产品短视频脚本，包含黄金 3 秒 hook、三个卖点分段与结尾 CTA。目标产品：',
  },
  {
    id: 'i2',
    title: '小红书种草笔记：问题 → 转折 → 产品 → 结果',
    desc: '图文种草 · 生活化口吻',
    prompt: '请按「问题 → 转折 → 产品 → 结果」四段结构写一篇小红书笔记，含标题、封面文案、正文与 hashtag。目标产品：',
  },
  {
    id: 'i3',
    title: 'AIDA 爆款长图文',
    desc: 'Attention → Interest → Desire → Action',
    prompt: '请用 AIDA 公式为以下产品生成一篇爆款长图文，逐段标注作用与字数，并给出 3 个标题候选。产品与人群：',
  },
  {
    id: 'i4',
    title: '7 天内容排期',
    desc: '从人设到转化的完整节奏',
    prompt: '请为以下品牌生成 7 天内容排期，每天含主题、形式、平台、黄金 3 秒 hook、大纲与 CTA。品牌与产品：',
  },
]

export type SelectedReference =
  | { kind: 'document'; id: string; title: string; fileType?: string }
  | { kind: 'image'; id: string; url: string; title?: string }
  | { kind: 'brand'; id: string; name: string }
  | { kind: 'product'; id: string; name: string; brandName?: string }
  | { kind: 'company'; id: string; name: string }
  | { kind: 'customer'; id: string; name: string }
  | { kind: 'case'; id: string; title: string }

export type ReferenceChip = {
  kind: SelectedReference['kind']
  id: string
  title?: string
  name?: string
  url?: string
  fullUrl?: string
  fileType?: string
  brandName?: string
}

export const MAX_REFS = 8

export function refKey(ref: SelectedReference): string {
  return `${ref.kind}:${ref.id}`
}

export function refLabel(ref: SelectedReference): string {
  if (ref.kind === 'document' || ref.kind === 'case') return ref.title
  if (ref.kind === 'image') return ref.title || '图片'
  return ref.name
}

export function refKindLabel(kind: SelectedReference['kind']): string {
  const map: Record<SelectedReference['kind'], string> = {
    document: '文档',
    image: '图片',
    brand: '品牌',
    product: '产品',
    company: '企业',
    customer: '客户',
    case: '案例',
  }
  return map[kind]
}

export function buildMessageText(text: string, ability: Ability | null, mode: ChatMode): string {
  let body = text
  if (mode === 'fast') body = `${FAST_MODE_PROMPT_PREFIX}${text}`
  if (ability) body = `[能力]：${ability.label}\n\n${body}`
  return body
}

export function toReferencePayload(refs: SelectedReference[]): SelectedReference[] {
  return refs
}

export function refsToIds(refs: SelectedReference[]): Omit<ReferenceConfig, 'mode'> {
  const idsOf = (kind: SelectedReference['kind']) =>
    refs.filter((r) => r.kind === kind).map((r) => r.id)
  return {
    company_ids: idsOf('company'),
    brand_ids: idsOf('brand'),
    product_ids: idsOf('product'),
    customer_ids: idsOf('customer'),
    case_ids: idsOf('case'),
    document_ids: idsOf('document'),
  }
}

export function toReferenceConfig(refs: SelectedReference[]): ReferenceConfig {
  const ids = refsToIds(refs)
  const hasAny = Object.values(ids).some((arr) => arr.length > 0)
  return hasAny ? { mode: 'custom', ...ids } : { mode: 'none' }
}

export function toDisplayRefs(refs: SelectedReference[]): ReferenceChip[] {
  return refs.map((ref) => {
    switch (ref.kind) {
      case 'document':
        return { kind: ref.kind, id: ref.id, title: ref.title, fileType: ref.fileType }
      case 'image':
        return { kind: ref.kind, id: ref.id, title: ref.title, url: ref.url, fullUrl: ref.url }
      case 'brand':
        return { kind: ref.kind, id: ref.id, name: ref.name }
      case 'product':
        return { kind: ref.kind, id: ref.id, name: ref.name, brandName: ref.brandName }
      case 'company':
      case 'customer':
        return { kind: ref.kind, id: ref.id, name: ref.name }
      case 'case':
        return { kind: ref.kind, id: ref.id, title: ref.title }
    }
  })
}
