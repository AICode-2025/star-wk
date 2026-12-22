/** BullFlow 内容创作页通用常量与展示辅助（不引入第三方依赖） */

export interface TlfPlatformDef {
  code: string
  name: string
  needsPassword?: boolean
  popular?: boolean
}

export const TLF_PLATFORMS: TlfPlatformDef[] = [
  { code: 'DouYin', name: '抖音', needsPassword: true, popular: true },
  { code: 'KuaiShou', name: '快手', popular: true },
  { code: 'XiaoHongShu', name: '小红书', popular: true },
  { code: 'BiLiBiLi', name: '哔哩哔哩', popular: true },
  { code: 'BaiJiaHao', name: '百家号', popular: true },
  { code: 'TouTiaoHao', name: '头条号', popular: true },
  { code: 'XinLangWeiBo', name: '新浪微博', popular: true },
  { code: 'ShiPinHao', name: '微信视频号', popular: true },
  { code: 'ZhiHu', name: '知乎', popular: true },
  { code: 'WeiXinGongZhongHao', name: '微信公众号', popular: true },
  { code: 'DuoDuoShiPin', name: '多多视频', popular: true },
  { code: 'XueQiuHao', name: '雪球号' },
  { code: 'KuaiChuanHao', name: '快传号' },
  { code: 'ACFun', name: 'AcFun' },
  { code: 'YiCheHao', name: '易车号' },
  { code: 'MeiPai', name: '美拍' },
  { code: 'AiQiYi', name: '爱奇艺' },
  { code: 'SouHuShiPin', name: '搜狐视频' },
  { code: 'TengXunWeiShi', name: '腾讯微视' },
  { code: 'LinkedIn', name: 'LinkedIn', popular: true },
  { code: 'Facebook', name: 'Facebook', popular: true },
  { code: 'Instagram', name: 'Instagram', popular: true },
  { code: 'Reddit', name: 'Reddit', popular: true },
  { code: 'YouTube', name: 'YouTube', popular: true },
  { code: 'Twitter', name: 'Twitter / X', popular: true },
  { code: 'TikTok', name: 'TikTok' },
]

export const OVERSEA_PLATFORM_CODES = new Set([
  'Twitter',
  'LinkedIn',
  'Facebook',
  'Instagram',
  'TikTok',
  'Reddit',
  'YouTube',
])

export function isOverseaPlatform(code: string): boolean {
  return OVERSEA_PLATFORM_CODES.has(code)
}

export function getPlatformName(code: string): string {
  return TLF_PLATFORMS.find((item) => item.code === code)?.name ?? code
}

export function getVisiblePlatforms(): TlfPlatformDef[] {
  return TLF_PLATFORMS.filter((item) => item.popular)
}

export function platformNeedsPassword(code: string): boolean {
  return Boolean(TLF_PLATFORMS.find((item) => item.code === code)?.needsPassword)
}

/** 平台色调 → 主题令牌类（只使用 --c-* 变量，不写 hex） */
export function platformToneClass(code: string): string {
  const known = TLF_PLATFORMS.find((item) => item.code === code)
  if (!known) return 'tone-primary'
  if (isOverseaPlatform(code)) return 'tone-sky'
  const map: Record<string, string> = {
    DouYin: 'tone-rose',
    KuaiShou: 'tone-amber',
    XiaoHongShu: 'tone-rose',
    BiLiBiLi: 'tone-sky',
    BaiJiaHao: 'tone-sky',
    TouTiaoHao: 'tone-rose',
    XinLangWeiBo: 'tone-rose',
    ShiPinHao: 'tone-emerald',
    ZhiHu: 'tone-sky',
    WeiXinGongZhongHao: 'tone-emerald',
    DuoDuoShiPin: 'tone-rose',
  }
  return map[code] ?? 'tone-primary'
}

const LLM_PROVIDER_LABEL: Record<string, string> = {
  azure: 'GPT-5.4',
  volcengine: 'Doubao',
  aliyun: 'Qwen',
}

const IMAGE_PROVIDER_LABEL: Record<string, string> = {
  azure: 'GPT-Image-2',
  doubao: 'Seedream 5.0',
  tencent: 'Nano Banana 2',
}

const VIDEO_PROVIDER_LABEL: Record<string, string> = {
  doubao: 'Seedance 2.0',
  tencent: 'Kling 3.0',
}

export function llmProviderLabel(provider: string | null | undefined): string {
  if (!provider) return ''
  return LLM_PROVIDER_LABEL[provider] ?? provider
}

export function modelLabelByType(
  type: string | null | undefined,
  provider: string | null | undefined,
): string {
  if (!provider) return '—'
  if (type === 'image') return IMAGE_PROVIDER_LABEL[provider] ?? provider
  if (type === 'video') return VIDEO_PROVIDER_LABEL[provider] ?? provider
  if (type === 'article') return LLM_PROVIDER_LABEL[provider] ?? provider
  return provider
}

export const IMAGE_PROVIDER_OPTIONS = [
  { value: 'azure', label: 'GPT-Image-2' },
  { value: 'doubao', label: 'Seedream 5.0' },
  { value: 'tencent', label: 'Nano Banana 2' },
]

export const IMAGE_SIZES: Record<string, string[]> = {
  azure: ['1024x1024', '1024x1536', '1536x1024'],
  doubao: ['1024x1024', '1024x1536', '1536x1024', '2048x2048'],
  tencent: ['1024x1024', '1024x1536', '1536x1024'],
}

export const IMAGE_DEFAULT_SIZE: Record<string, string> = {
  azure: '1024x1024',
  doubao: '1024x1024',
  tencent: '1024x1024',
}

export const VIDEO_PROVIDER_OPTIONS = [
  { value: 'doubao', label: 'Seedance 2.0' },
  { value: 'tencent', label: 'Kling 3.0' },
]

export const VIDEO_RESOLUTIONS = ['720p', '1080p']
export const VIDEO_DURATIONS = [5, 10, 15]

export const TLF_TASK_STATUS_LABEL: Record<string, string> = {
  pending: '待发布',
  publishing: '发布中',
  success: '成功',
  partial: '部分成功',
  failed: '失败',
  cancelled: '已取消',
}

export function tlfTaskStatusLabel(status: string): string {
  return TLF_TASK_STATUS_LABEL[status] ?? status
}

export function tlfTaskStatusTone(status: string): string {
  if (status === 'success') return 'tone-emerald'
  if (status === 'failed') return 'tone-rose'
  if (status === 'partial' || status === 'publishing' || status === 'pending') return 'tone-amber'
  return 'tone-muted'
}

export const GENERATION_TYPE_LABEL: Record<string, string> = {
  article: '文章',
  image: '图片',
  video: '视频',
}

export const GENERATION_STATUS_LABEL: Record<string, string> = {
  pending: '待生成',
  generating: '生成中',
  completed: '已完成',
  failed: '生成失败',
}

export function generationStatusTone(status: string): string {
  if (status === 'completed') return 'tone-emerald'
  if (status === 'failed') return 'tone-rose'
  return 'tone-amber'
}

export const FEEDBACK_CATEGORY_LABEL: Record<string, string> = {
  suggestion: '功能建议',
  bug: '问题反馈',
  other: '其他',
}

export const NOTIFICATION_TYPE_LABEL: Record<string, string> = {
  'content.generated': '内容生成',
  'content.generation_failed': '内容生成失败',
  'distribution.scheduled': '分发已排期',
  'distribution.published': '分发已发布',
  'distribution.failed': '分发失败',
  'subscription.expiring_soon': '订阅即将到期',
  'subscription.expired': '订阅已到期',
  'account.expiring_soon': '账号即将到期',
  'admin.broadcast': '系统通知',
  'order.transfer_approved': '转账已核销',
  'order.transfer_rejected': '转账被驳回',
  'invoice.issued': '发票已开具',
  'invoice.rejected': '发票被驳回',
}

export function formatContentDuration(seconds: number | null | undefined): string {
  if (seconds === null || seconds === undefined) return '—'
  const total = Math.max(0, Math.round(seconds))
  const m = Math.floor(total / 60)
  const s = total % 60
  return m > 0 ? `${m}分${s}秒` : `${s}秒`
}

export function formatContentBytes(bytes: number | null | undefined): string {
  if (bytes === null || bytes === undefined || bytes <= 0) return '—'
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  if (bytes < 1024 * 1024 * 1024) return `${(bytes / 1024 / 1024).toFixed(1)} MB`
  return `${(bytes / 1024 / 1024 / 1024).toFixed(2)} GB`
}

export function formatCents(cents: number | null | undefined): string {
  if (cents === null || cents === undefined) return '—'
  return `¥${(cents / 100).toFixed(2)}`
}

export function extOf(fileName: string): string {
  return fileName.split('.').pop()?.toLowerCase() ?? ''
}

export function fileTypeLabel(ext: string): string {
  const map: Record<string, string> = {
    pdf: 'PDF',
    docx: 'Word',
    doc: 'Word',
    xlsx: 'Excel',
    xls: 'Excel',
    csv: 'CSV',
    pptx: 'PPT',
    ppt: 'PPT',
    md: 'MD',
    markdown: 'MD',
    html: 'HTML',
    htm: 'HTML',
    txt: 'TXT',
    rtf: 'RTF',
    epub: 'ePub',
    odt: 'ODT',
  }
  return map[ext.toLowerCase()] ?? (ext ? ext.toUpperCase() : '文件')
}

/** 抖音发布风控类失败关键词（命中即可引导走「解除发布风控」流程） */
const DOUYIN_RISK_MARKERS = ['创作者中心', '存在风险', '风控', '需要验证', '跳出验证', '安全验证', '单独发布', '单独发一']

export function isDouyinPublishRiskError(
  platformCode: string,
  errorMessage: string | null | undefined,
): boolean {
  if (platformCode !== 'DouYin') return false
  const msg = errorMessage ?? ''
  return DOUYIN_RISK_MARKERS.some((m) => msg.includes(m))
}

const LOGIN_FAIL_MARKERS = ['登录失效', '登录态', '未登录', '账号未登录', '重新登录', '登录已过期']
const PLATFORM_SIDE_MARKERS = [
  '上传失败', '获取视频上传参数失败', '获取上传', '获取视频大小失败',
  '视频下载失败', '转码', '取素材', '账号异常', '无权限', '权限不足', '风险', '受限',
]

export function getPublishFailureHint(
  platformCode: string,
  errorMessage: string | null | undefined,
): string | null {
  const msg = (errorMessage ?? '').trim()
  if (!msg) return null
  if (isDouyinPublishRiskError(platformCode, msg)) return null
  if (LOGIN_FAIL_MARKERS.some((m) => msg.includes(m))) {
    return '该账号登录态可能已失效：请到「账号管理」对该账号重新扫码授权后再重试。'
  }
  if (PLATFORM_SIDE_MARKERS.some((m) => msg.includes(m))) {
    return '多为平台或账号侧原因（账号无发布权限/被风控，或素材、平台临时异常）。可尝试：① 稍后重试；'
      + '② 登录该平台 App 手动发一条内容，确认该账号能否正常发布；③ 仍失败时在「账号管理」删除该账号、重新扫码登录后再试。'
  }
  return null
}

/** 读取根节点 CSS 变量（用于需要真实色值的原生控件，避免在代码里写 hex） */
export function resolveCssColor(variable: string, fallbackVar = '--primary'): string {
  if (typeof window === 'undefined') return ''
  const styles = getComputedStyle(document.documentElement)
  const raw = (styles.getPropertyValue(variable) || styles.getPropertyValue(fallbackVar) || '').trim()
  if (!raw) return ''
  if (raw.startsWith('#')) return raw
  const rgb = raw.match(/^rgba?\((\d+),\s*(\d+),\s*(\d+)/)
  if (rgb) {
    const toHex = (n: string) => Number(n).toString(16).padStart(2, '0')
    return `#${toHex(rgb[1])}${toHex(rgb[2])}${toHex(rgb[3])}`
  }
  return raw
}
