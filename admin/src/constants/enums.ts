import type {
  AccessMode,
  AccountStatus,
  ArticleSourceType,
  ArticleStatus,
  ArticleType,
  AttributionChannel,
  AttributionSourceType,
  AttributionStatus,
  BijiImportMode,
  BijiImportScope,
  ComplianceChannel,
  ComplianceRuleType,
  ComplianceScanResult,
  ComplianceScanTriggerType,
  ComplianceSeverity,
  ComplianceStatus,
  ComplianceTargetType,
  ContentAuditStatus,
  ContentDistributionChannel,
  ContentDistributionStatus,
  ContentDocumentStatus,
  ContentGenerationProvider,
  ContentGenerationStatus,
  ContentImportBijiScope,
  ContentMediaType,
  ContentSliceMergeStrategy,
  ContentSourceType,
  ContentType,
  LicenseStatus,
  LicenseType,
  LinkCheckScope,
  LinkStatus,
  NetdiskCheckHandleStatus,
  NetdiskCheckPlatform,
  NetdiskCheckScope,
  NetdiskCheckSkipReason,
  NetdiskCheckStatus,
  OrderBizType,
  OrderStatus,
  PaymentMode,
  PaymentPlatform,
  PaymentProvider,
  PaymentRecordStatus,
  PaymentScene,
  PublishChannel,
  PublishChannelOutcome,
  PublishContentType,
  PublishJobAction,
  PublishPlatform,
  PublishTaskStatus,
  VipDurationUnit,
  ReconcileDiffStatus,
  ReconcileDiffType,
  RefundRecordStatus,
  Resource,
  ResourceStatus,
  ResourceType,
  StorageKind,
  TopicKind,
  TopicStatus,
} from '@/types'

export interface SelectOption<T extends string = string> {
  value: T
  label: string
}

export const RESOURCE_TYPE_OPTIONS: SelectOption<ResourceType>[] = [
  { value: 'book', label: '电子书' },
  { value: 'course', label: '课程' },
  { value: 'video', label: '视频' },
  { value: 'audio', label: '音频' },
  { value: 'document', label: '文档' },
  { value: 'image', label: '图片' },
  { value: 'software', label: '软件' },
  { value: 'archive', label: '压缩包' },
  { value: 'dataset', label: '数据集' },
  { value: 'template', label: '模板' },
  { value: 'link', label: '链接' },
  { value: 'pan', label: '网盘' },
]

export const RESOURCE_STATUS_OPTIONS: SelectOption<ResourceStatus>[] = [
  { value: 'draft', label: '草稿' },
  { value: 'published', label: '已发布' },
  { value: 'offline', label: '已下架' },
  { value: 'takedown_pending', label: '侵权待下架' },
  { value: 'takedown', label: '已侵权下架' },
  { value: 'blocked', label: '已阻断' },
]

export const STORAGE_KIND_OPTIONS: SelectOption<StorageKind>[] = [
  { value: 'hosted', label: '托管文件' },
  { value: 'link_only', label: '仅外链' },
]

export const ACCESS_MODE_OPTIONS: SelectOption<AccessMode>[] = [
  { value: 'free', label: '免费' },
  { value: 'membership', label: '会员' },
  { value: 'single_purchase', label: '单篇购买' },
  { value: 'both', label: '会员+单篇' },
]

export const LICENSE_TYPE_OPTIONS: SelectOption<LicenseType>[] = [
  { value: 'original', label: '原创' },
  { value: 'authorized', label: '已授权' },
  { value: 'cc', label: 'CC 协议' },
  { value: 'public_domain', label: '公有领域' },
  { value: 'external_unverified', label: '外部未核验' },
]

export const LICENSE_STATUS_OPTIONS: SelectOption<LicenseStatus>[] = [
  { value: 'valid', label: '有效' },
  { value: 'expired', label: '已过期' },
  { value: 'pending', label: '待核验' },
  { value: 'unknown', label: '未知' },
]

export const ACCOUNT_STATUS_OPTIONS: SelectOption<AccountStatus>[] = [
  { value: 'active', label: '启用' },
  { value: 'disabled', label: '停用' },
]

export const PUBLISH_CHANNEL_OPTIONS: SelectOption<PublishChannel>[] = [
  { value: 'h5', label: 'H5' },
  { value: 'mp-weixin', label: '微信小程序' },
  { value: 'app', label: 'App' },
  { value: 'web', label: 'WEB' },
]

export const PUBLISH_PLATFORM_OPTIONS: SelectOption<PublishPlatform>[] = [
  { value: 'h5', label: 'H5' },
  { value: 'mp-weixin', label: '微信小程序' },
  { value: 'android', label: 'Android' },
  { value: 'ios', label: 'iOS' },
  { value: 'harmony', label: '鸿蒙' },
  { value: 'web', label: 'WEB' },
]

/* ===== 内容手动发布（/publish-jobs） ===== */

export const PUBLISH_CONTENT_TYPE_OPTIONS: SelectOption<PublishContentType>[] = [
  { value: 'resource', label: '素材' },
  { value: 'article', label: '资讯' },
  { value: 'weekly', label: '周报' },
]

export const PUBLISH_JOB_ACTION_OPTIONS: SelectOption<PublishJobAction>[] = [
  { value: 'publish', label: '发布' },
  { value: 'offline', label: '下线' },
]

export const PUBLISH_CHANNEL_OUTCOME_OPTIONS: SelectOption<PublishChannelOutcome>[] = [
  { value: 'published', label: '已发布' },
  { value: 'blocked', label: '被拦截' },
  { value: 'offline', label: '已下线' },
  { value: 'skipped', label: '跳过' },
  { value: 'failed', label: '失败' },
]

export const PUBLISH_CHANNEL_OUTCOME_TAG: Record<
  PublishChannelOutcome,
  'success' | 'warning' | 'info' | 'danger' | 'primary'
> = {
  published: 'success',
  blocked: 'warning',
  offline: 'info',
  skipped: 'info',
  failed: 'danger',
}

export const PUBLISH_CONTENT_STATUS_OPTIONS: SelectOption<string>[] = [
  { value: 'draft', label: '草稿' },
  { value: 'published', label: '已发布' },
  { value: 'offline', label: '已下线' },
]

export const PUBLISH_TASK_STATUS_OPTIONS: SelectOption<PublishTaskStatus>[] = [
  { value: 'pending', label: '待执行' },
  { value: 'running', label: '执行中' },
  { value: 'success', label: '成功' },
  { value: 'failed', label: '失败' },
]

export const PUSH_TASK_STATUS_TAG: Record<PublishTaskStatus, 'info' | 'primary' | 'success' | 'danger'> = {
  pending: 'info',
  running: 'primary',
  success: 'success',
  failed: 'danger',
}

export function optionLabel<T extends string>(options: SelectOption<T>[], value: T | null | undefined): string {
  if (!value) return '—'
  return options.find((item) => item.value === value)?.label ?? value
}

export const RESOURCE_STATUS_TAG: Record<
  ResourceStatus,
  'info' | 'warning' | 'success' | 'danger' | 'primary'
> = {
  draft: 'info',
  published: 'success',
  offline: 'info',
  takedown_pending: 'warning',
  takedown: 'danger',
  blocked: 'danger',
}

export function formatPrice(resource: Pick<Resource, 'is_paid' | 'price_cents' | 'access_mode'>): string {
  if (resource.access_mode === 'free') return '免费'
  if (typeof resource.price_cents === 'number' && resource.price_cents > 0) {
    return `¥${centsToYuanText(resource.price_cents)}`
  }
  if (resource.access_mode === 'membership' || resource.is_paid === false) return '会员'
  return '—'
}

/** 整数分 → 元展示文本（两位小数，避免浮点误差） */
export function centsToYuanText(cents: number): string {
  const safe = Number.isFinite(cents) ? Math.max(0, Math.trunc(cents)) : 0
  const yuan = Math.floor(safe / 100)
  const fraction = String(safe % 100).padStart(2, '0')
  return `${yuan}.${fraction}`
}

/** 元输入字符串 → 整数分；格式非法或超过两位小数返回 null */
export function yuanInputToCents(input: string | number): number | null {
  const text = String(input).trim()
  if (text === '') return null
  if (!/^\d+(\.\d{1,2})?$/.test(text)) return null
  const [yuanPart, fractionPart = ''] = text.split('.')
  const cents = Number(yuanPart) * 100 + Number(fractionPart.padEnd(2, '0'))
  if (!Number.isSafeInteger(cents)) return null
  return cents
}

/* ===== 资讯与周报 ===== */

export const ARTICLE_TYPE_OPTIONS: SelectOption<ArticleType>[] = [
  { value: 'article', label: '资讯文章' },
  { value: 'weekly', label: '周报' },
]

export const ARTICLE_STATUS_OPTIONS: SelectOption<ArticleStatus>[] = [
  { value: 'draft', label: '草稿' },
  { value: 'published', label: '已发布' },
  { value: 'offline', label: '已下线' },
]

export const ARTICLE_SOURCE_TYPE_OPTIONS: SelectOption<ArticleSourceType>[] = [
  { value: 'manual', label: '手工创建' },
  { value: 'import_biji', label: '得到大脑导入' },
]

export const ARTICLE_STATUS_TAG: Record<ArticleStatus, 'info' | 'success' | 'warning' | 'danger' | 'primary'> = {
  draft: 'info',
  published: 'success',
  offline: 'warning',
}

/* ===== 批量改价任务 ===== */

export const JOB_TYPE_OPTIONS: SelectOption<import('@/types').JobType>[] = [
  { value: 'batch_resource_pricing', label: '批量改价' },
  { value: 'resource_import', label: '资源导入' },
  { value: 'compliance_rescan', label: '合规重扫' },
  { value: 'content_publish', label: '内容发布' },
]

export const JOB_STATUS_OPTIONS: SelectOption<import('@/types').JobStatus>[] = [
  { value: 'pending', label: '待执行' },
  { value: 'running', label: '执行中' },
  { value: 'success', label: '全部成功' },
  { value: 'partial_failed', label: '部分失败' },
  { value: 'failed', label: '全部失败' },
  { value: 'cancelled', label: '已取消' },
]

export const JOB_STATUS_TAG: Record<
  import('@/types').JobStatus,
  'info' | 'warning' | 'success' | 'danger' | 'primary'
> = {
  pending: 'info',
  running: 'primary',
  success: 'success',
  partial_failed: 'warning',
  failed: 'danger',
  cancelled: 'info',
}

export const JOB_ITEM_STATUS_OPTIONS: SelectOption<import('@/types').JobItemStatus>[] = [
  { value: 'pending', label: '待执行' },
  { value: 'running', label: '执行中' },
  { value: 'success', label: '成功' },
  { value: 'failed', label: '失败' },
  { value: 'skipped', label: '跳过' },
]

export const JOB_ITEM_STATUS_TAG: Record<
  import('@/types').JobItemStatus,
  'info' | 'primary' | 'success' | 'warning' | 'danger'
> = {
  pending: 'info',
  running: 'primary',
  success: 'success',
  failed: 'danger',
  skipped: 'warning',
}

/* ===== 资源导入 ===== */

export const IMPORT_FORMAT_OPTIONS: SelectOption<import('@/types').ImportFormat>[] = [
  { value: 'csv', label: 'CSV 文件' },
  { value: 'zip', label: 'ZIP 压缩包' },
  { value: 'batch', label: '批量草稿' },
]

export const IMPORT_DEDUPE_POLICY_OPTIONS: SelectOption<import('@/types').ImportDedupePolicy>[] = [
  { value: 'skip', label: '跳过命中' },
  { value: 'update', label: '更新草稿' },
  { value: 'create', label: '始终新建' },
]

/** 从 resource.extra.channels 提取发布通道（非契约顶层字段，安全解析） */
export function getResourceChannels(resource: Pick<Resource, 'extra'>): string[] {
  const channels = resource.extra?.channels
  if (!Array.isArray(channels)) return []
  return channels.filter((item): item is string => typeof item === 'string')
}

/* ===== 得到大脑只读导入 ===== */

export const BIJI_SCOPE_OPTIONS: SelectOption<BijiImportScope>[] = [
  { value: 'notes', label: '笔记（notes）' },
  { value: 'knowledge_base', label: '指定知识库（knowledge_base）' },
]

export const BIJI_MODE_OPTIONS: SelectOption<BijiImportMode>[] = [
  { value: 'incremental', label: '增量（incremental）' },
  { value: 'full', label: '全量（full）' },
]

/* ===== 外链巡检 / 白名单 ===== */

export const LINK_CHECK_SCOPE_OPTIONS: SelectOption<LinkCheckScope>[] = [
  { value: 'due', label: '到期轮转（due）' },
  { value: 'resources', label: '指定资源（resources）' },
]

export const LINK_STATUS_OPTIONS: SelectOption<LinkStatus>[] = [
  { value: 'valid', label: '有效' },
  { value: 'invalid', label: '失效' },
  { value: 'expired', label: '已过期' },
  { value: 'removed', label: '已移除' },
]

export const LINK_STATUS_TAG: Record<LinkStatus, 'info' | 'success' | 'danger' | 'warning'> = {
  valid: 'success',
  invalid: 'danger',
  expired: 'warning',
  removed: 'info',
}

/* ===== 网盘检测 ===== */

export const NETDISK_CHECK_PLATFORM_OPTIONS: SelectOption<NetdiskCheckPlatform>[] = [
  { value: 'baidu', label: '百度网盘' },
  { value: 'quark', label: '夸克网盘' },
]

export const NETDISK_CHECK_PLATFORM_UNKNOWN_LABEL = '其他/未知'

/** 网盘平台展示名：仅百度网盘、夸克网盘有名称，其余历史/未识别值统一显示「其他/未知」 */
export function netdiskCheckPlatformLabel(value: string | null | undefined): string {
  if (!value) return NETDISK_CHECK_PLATFORM_UNKNOWN_LABEL
  return (
    NETDISK_CHECK_PLATFORM_OPTIONS.find((item) => item.value === value)?.label ??
    NETDISK_CHECK_PLATFORM_UNKNOWN_LABEL
  )
}

export const NETDISK_CHECK_STATUS_OPTIONS: SelectOption<NetdiskCheckStatus>[] = [
  { value: 'valid', label: '有效' },
  { value: 'invalid', label: '失效' },
  { value: 'password_required', label: '需提取码' },
  { value: 'unknown', label: '无法判定' },
  { value: 'rate_limited', label: '平台限流' },
]

export const NETDISK_CHECK_STATUS_TAG: Record<
  NetdiskCheckStatus,
  'success' | 'danger' | 'warning' | 'info' | 'primary'
> = {
  valid: 'success',
  invalid: 'danger',
  password_required: 'warning',
  unknown: 'info',
  rate_limited: 'primary',
}

export const NETDISK_CHECK_HANDLE_STATUS_OPTIONS: SelectOption<NetdiskCheckHandleStatus>[] = [
  { value: 'pending', label: '待处理' },
  { value: 'ignored', label: '已忽略' },
  { value: 'offlined', label: '已下线' },
]

export const NETDISK_CHECK_HANDLE_STATUS_TAG: Record<
  NetdiskCheckHandleStatus,
  'warning' | 'info' | 'danger'
> = {
  pending: 'warning',
  ignored: 'info',
  offlined: 'danger',
}

export const NETDISK_CHECK_SCOPE_OPTIONS: SelectOption<NetdiskCheckScope>[] = [
  { value: 'due', label: '到期轮转（due）' },
  { value: 'resources', label: '指定资源（resources）' },
]

export const NETDISK_CHECK_SKIP_REASON_OPTIONS: SelectOption<NetdiskCheckSkipReason>[] = [
  { value: 'unsupported_domain', label: '不支持的域名' },
  { value: 'missing_link', label: '缺少外链' },
  { value: 'invalid_url', label: '外链格式非法' },
]

/* ===== 权益 ===== */

export const ENTITLEMENT_SOURCE_TYPE_OPTIONS: SelectOption<import('@/types').EntitlementSourceType>[] = [
  { value: 'membership', label: '会员' },
  { value: 'order', label: '订单' },
  { value: 'admin', label: '后台补发' },
]

export const ENTITLEMENT_STATUS_OPTIONS: SelectOption<import('@/types').EntitlementStatus>[] = [
  { value: 'active', label: '有效' },
  { value: 'expired', label: '已过期' },
  { value: 'revoked', label: '已撤销' },
]

export const ENTITLEMENT_STATUS_TAG: Record<
  import('@/types').EntitlementStatus,
  'info' | 'success' | 'danger'
> = {
  active: 'success',
  expired: 'info',
  revoked: 'danger',
}

/* ===== RBAC / 系统 ===== */

export const DATA_SCOPE_OPTIONS: SelectOption<import('@/types').DataScope>[] = [
  { value: 'self', label: '本人' },
  { value: 'category', label: '指定分类' },
  { value: 'all', label: '全部' },
]

export const PERMISSION_OPTIONS: { value: import('@/types').PermissionCode; label: string }[] = [
  { value: 'resource.view', label: '资源查看' },
  { value: 'resource.edit', label: '资源编辑' },
  { value: 'resource.import', label: '资源导入' },
  { value: 'resource.publish', label: '资源发布' },
  { value: 'resource.price', label: '资源改价' },
  { value: 'resource.takedown', label: '资源下架' },
  { value: 'license.manage', label: '版权管理' },
  { value: 'channel.visibility', label: '通道可见性' },
  { value: 'order.view', label: '订单查看' },
  { value: 'refund.approve', label: '退款审批' },
  { value: 'withdraw.approve', label: '提现审批' },
  { value: 'integration.manage', label: '集成管理' },
  { value: 'setting.payment', label: '支付配置' },
  { value: 'admin.manage', label: '管理员管理' },
  { value: 'role.manage', label: '角色管理' },
  { value: 'audit.view', label: '审计日志查看' },
  { value: 'entitlement.manage', label: '权益管理' },
  { value: 'membership_plan.manage', label: '会员计划管理' },
  { value: 'order.manage', label: '订单管理' },
  { value: 'reconcile.manage', label: '对账差异管理' },
  { value: 'setting.manage', label: '系统配置管理' },
  { value: 'link.manage', label: '外链巡检/白名单' },
  { value: 'report.view', label: '报表查看' },
  { value: 'article.view', label: '资讯查看' },
  { value: 'article.edit', label: '资讯编辑' },
  { value: 'article.publish', label: '资讯发布' },
  { value: 'compliance.view', label: '合规查看' },
  { value: 'compliance.manage', label: '合规管理' },
  { value: 'compliance.override', label: '合规灰区放行' },
  { value: 'topic.view', label: '专题查看' },
  { value: 'topic.edit', label: '专题编辑' },
  { value: 'topic.publish', label: '专题发布' },
  // 推广 / 作者审核（D-046：默认归属由业务参数配置，未配置时仅超管持有）
  { value: 'promotion.manage', label: '推广员申请审核' },
  { value: 'author.manage', label: '作者入驻/发布审核' },
  // 内容中台（contracts/admin.yaml v2.1.0 /content/* x-permission）
  { value: 'content.documents.view', label: '内容文档查看' },
  { value: 'content.documents.manage', label: '内容文档管理' },
  { value: 'content.documents.import', label: '内容文档导入' },
  { value: 'content.slices.view', label: '切片检索查看' },
  { value: 'content.slices.manage', label: '切片切块/转草稿' },
  { value: 'content.generations.view', label: '生成任务查看' },
  { value: 'content.generations.manage', label: '生成任务管理' },
  { value: 'content.generations.audit', label: '生成内容审核' },
  { value: 'content.distributions.view', label: '分发记录查看' },
  { value: 'content.distributions.manage', label: '分发管理' },
  // BullFlow 内容创作迁移（/content-creation/*）
  { value: 'content.knowledge.view', label: '内容知识库查看' },
  { value: 'content.knowledge.manage', label: '内容知识库管理' },
  { value: 'content.media.view', label: '内容媒体库查看' },
  { value: 'content.media.manage', label: '内容媒体库管理' },
  { value: 'content.chat.view', label: '内容创作对话查看' },
  { value: 'content.chat.use', label: '内容创作对话使用' },
  { value: 'content.review.view', label: '内容数据复盘查看' },
  { value: 'content.workspace.view', label: '内容工作室查看' },
  { value: 'content.workspace.manage', label: '内容工作室管理' },
]

/* ===== 小程序可见性（分类/标签/内容继承） ===== */

/** 列表 mp_visible 筛选值（'' 全部 / 'true' 可见 / 'false' 不可见） */
export type MpVisibleFilter = '' | 'true' | 'false'

export const MP_VISIBLE_FILTER_OPTIONS: SelectOption<Exclude<MpVisibleFilter, ''>>[] = [
  { value: 'true', label: '小程序可见' },
  { value: 'false', label: '小程序不可见' },
]

export function mpVisibleFilterToBool(value: MpVisibleFilter): boolean | undefined {
  if (value === 'true') return true
  if (value === 'false') return false
  return undefined
}

/* ===== 小程序审核合规 ===== */

export const COMPLIANCE_CHANNEL_OPTIONS: SelectOption<ComplianceChannel>[] = [
  { value: 'mp', label: '微信小程序（mp）' },
]

export const COMPLIANCE_SEVERITY_OPTIONS: SelectOption<ComplianceSeverity>[] = [
  { value: 'hard', label: '硬拦截（hard）' },
  { value: 'warn', label: '灰区警告（warn）' },
]

export const COMPLIANCE_SEVERITY_TAG: Record<ComplianceSeverity, 'danger' | 'warning'> = {
  hard: 'danger',
  warn: 'warning',
}

export const COMPLIANCE_RULE_TYPE_OPTIONS: SelectOption<ComplianceRuleType>[] = [
  { value: 'keyword', label: '关键词' },
  { value: 'regex', label: '正则' },
  { value: 'category', label: '品类' },
  { value: 'external_link', label: '外链' },
  { value: 'qrcode', label: '二维码' },
  { value: 'induced_share', label: '诱导分享' },
  { value: 'medical_finance', label: '医疗/金融承诺' },
  { value: 'other', label: '其他' },
]

export const COMPLIANCE_APPLIES_TO_OPTIONS: SelectOption<'all' | 'resource' | 'article'>[] = [
  { value: 'all', label: '全部内容' },
  { value: 'resource', label: '仅资源' },
  { value: 'article', label: '仅资讯/周报' },
]

export const COMPLIANCE_MATCH_FIELD_OPTIONS: SelectOption<
  'all' | 'title' | 'summary' | 'content' | 'extra' | 'url' | 'tags'
>[] = [
  { value: 'all', label: '全部字段' },
  { value: 'title', label: '标题 title' },
  { value: 'summary', label: '摘要 summary' },
  { value: 'content', label: '正文 content' },
  { value: 'extra', label: '扩展 extra' },
  { value: 'url', label: '链接 url' },
  { value: 'tags', label: '标签 tags' },
]

export const COMPLIANCE_TARGET_TYPE_OPTIONS: SelectOption<ComplianceTargetType>[] = [
  { value: 'resource', label: '资源' },
  { value: 'article', label: '资讯/周报' },
]

export const COMPLIANCE_SCAN_RESULT_OPTIONS: SelectOption<ComplianceScanResult>[] = [
  { value: 'pass', label: '通过' },
  { value: 'warn', label: '灰区警告' },
  { value: 'block', label: '硬拦截' },
]

export const COMPLIANCE_SCAN_RESULT_TAG: Record<
  ComplianceScanResult,
  'success' | 'warning' | 'danger'
> = {
  pass: 'success',
  warn: 'warning',
  block: 'danger',
}

export const COMPLIANCE_SCAN_TRIGGER_OPTIONS: SelectOption<ComplianceScanTriggerType>[] = [
  { value: 'publish', label: '发布前同步检查' },
  { value: 'batch_publish', label: '批量发布' },
  { value: 'manual', label: '手动扫描' },
  { value: 'rescan_rule', label: '规则更新重扫' },
]

export const COMPLIANCE_STATUS_OPTIONS: SelectOption<ComplianceStatus>[] = [
  { value: 'not_scanned', label: '未扫描' },
  { value: 'pass', label: '通过' },
  { value: 'warn', label: '灰区警告（mp 不可见）' },
  { value: 'block', label: '硬拦截（mp 不可见）' },
  { value: 'overridden', label: '超管已放行' },
]

export const COMPLIANCE_STATUS_TAG: Record<
  ComplianceStatus,
  'info' | 'success' | 'warning' | 'danger' | 'primary'
> = {
  not_scanned: 'info',
  pass: 'success',
  warn: 'warning',
  block: 'danger',
  overridden: 'primary',
}

/* ===== 报表 ===== */

export const REPORT_GRANULARITY_OPTIONS: SelectOption<import('@/types').ReportGranularity>[] = [
  { value: 'day', label: '按日' },
  { value: 'week', label: '按周' },
  { value: 'month', label: '按月' },
]

export const REPORT_METRIC_OPTIONS: SelectOption<import('@/types').ReportMetric>[] = [
  { value: 'resources_created', label: '资源创建数' },
  { value: 'resources_published', label: '资源发布数' },
  { value: 'orders_paid_count', label: '支付订单笔数' },
  { value: 'orders_paid_amount_cents', label: '支付金额（分）' },
  { value: 'memberships_activated', label: '会员激活数' },
  { value: 'imports_succeeded', label: '导入成功数' },
  { value: 'imports_failed', label: '导入失败数' },
  { value: 'links_invalid', label: '失效外链数' },
  { value: 'users_new', label: '新增用户数' },
]

/** 金额类指标（展示为元） */
export const REPORT_MONEY_METRICS: import('@/types').ReportMetric[] = [
  'orders_paid_amount_cents',
]

export const REPORT_TYPE_OPTIONS: SelectOption<import('@/types').ReportType>[] = [
  { value: 'resources', label: '资源' },
  { value: 'orders', label: '订单' },
  { value: 'membership', label: '会员/权益' },
  { value: 'links', label: '外链巡检' },
  { value: 'imports', label: '导入任务' },
  { value: 'biji', label: '得到大脑素材' },
]

/* ===== 流量来源归因 ===== */

export const ATTRIBUTION_CHANNEL_OPTIONS: SelectOption<AttributionChannel>[] = [
  { value: 'pc', label: 'PC 浏览器' },
  { value: 'h5', label: '移动 H5' },
  { value: 'mp', label: '微信小程序' },
  { value: 'app', label: '原生 App' },
  { value: 'web', label: 'WEB 出口' },
]

export const ATTRIBUTION_SOURCE_TYPE_OPTIONS: SelectOption<AttributionSourceType>[] = [
  { value: 'utm', label: 'UTM 显式' },
  { value: 'referrer', label: 'Referrer 分类' },
  { value: 'scene', label: '小程序 Scene' },
  { value: 'direct', label: '直接访问' },
]

export const ATTRIBUTION_STATUS_OPTIONS: SelectOption<AttributionStatus>[] = [
  { value: 'attributed', label: '已归因' },
  { value: 'unattributed', label: '未归因' },
]

export const ATTRIBUTION_STATUS_TAG: Record<
  AttributionStatus,
  'info' | 'success' | 'warning' | 'danger' | 'primary'
> = {
  attributed: 'success',
  unattributed: 'info',
}

export const AUDIT_ACTION_OPTIONS: { value: import('@/types').AuditAction; label: string }[] = [
  { value: 'auth.login', label: '登录成功' },
  { value: 'auth.logout', label: '退出登录' },
  { value: 'auth.login_failed', label: '登录失败' },
  { value: 'auth.login_locked', label: '登录锁定' },
  { value: 'admin.create', label: '创建管理员' },
  { value: 'admin.update', label: '更新管理员' },
  { value: 'role.create', label: '创建角色' },
  { value: 'role.update', label: '更新角色' },
  { value: 'resource.create', label: '创建资源' },
  { value: 'resource.update', label: '更新资源' },
  { value: 'resource.delete', label: '删除资源' },
  { value: 'resource.publish', label: '发布资源' },
  { value: 'resource.publish_retry', label: '重试发布' },
  { value: 'resource.offline', label: '下架资源' },
  { value: 'resource.takedown', label: '侵权下架' },
  { value: 'resource.takedown_pending', label: '侵权待下架' },
  { value: 'resource.batch_price', label: '批量改价' },
  { value: 'category.create', label: '创建分类' },
  { value: 'category.update', label: '更新分类' },
  { value: 'category.delete', label: '删除分类' },
  { value: 'tag.create', label: '创建标签' },
  { value: 'tag.update', label: '更新标签' },
  { value: 'tag.delete', label: '删除标签' },
  { value: 'entitlement.grant', label: '授予权益' },
  { value: 'entitlement.revoke', label: '撤销权益' },
  { value: 'upload.callback', label: '上传回调' },
  { value: 'setting.update', label: '更新配置' },
  { value: 'membership_plan.create', label: '创建会员计划' },
  { value: 'membership_plan.update', label: '更新会员计划' },
  { value: 'membership_plan.delete', label: '删除会员计划' },
  { value: 'order.close', label: '关闭订单' },
  { value: 'order.refund_apply', label: '登记退款' },
  { value: 'order.refund_complete', label: '确认退款结果' },
  { value: 'payment_config.create', label: '创建支付配置' },
  { value: 'payment_config.update', label: '更新支付配置' },
  { value: 'payment_config.test', label: '测试支付配置' },
  { value: 'reconcile.resolve', label: '处理对账差异' },
  { value: 'article.create', label: '创建资讯' },
  { value: 'article.update', label: '更新资讯' },
  { value: 'article.publish', label: '发布资讯' },
  { value: 'article.offline', label: '下线资讯' },
  { value: 'compliance.rule_create', label: '创建合规规则' },
  { value: 'compliance.rule_update', label: '更新合规规则' },
  { value: 'compliance.rule_delete', label: '停用合规规则' },
  { value: 'compliance.scan', label: '手动合规扫描' },
  { value: 'compliance.override', label: '合规灰区放行' },
  { value: 'compliance.rescan', label: '触发合规重扫' },
  { value: 'publish.batch', label: '批量发布/下线' },
]

export const AUDIT_OBJECT_TYPE_OPTIONS: { value: import('@/types').AuditObjectType; label: string }[] = [
  { value: 'admin_user', label: '管理员' },
  { value: 'role', label: '角色' },
  { value: 'resource', label: '资源' },
  { value: 'resource_asset', label: '资源资产' },
  { value: 'resource_category', label: '资源分类' },
  { value: 'resource_tag', label: '资源标签' },
  { value: 'entitlement', label: '权益' },
  { value: 'publish_task', label: '发布任务' },
  { value: 'job', label: '批量任务' },
  { value: 'setting', label: '站点配置' },
  { value: 'payment_config', label: '支付配置' },
  { value: 'upload', label: '上传' },
  { value: 'membership_plan', label: '会员计划' },
  { value: 'order', label: '订单' },
  { value: 'refund_record', label: '退款记录' },
  { value: 'pay_reconcile_diff', label: '对账差异' },
  { value: 'system', label: '系统' },
  { value: 'article', label: '资讯/周报' },
  { value: 'article_category', label: '资讯分类' },
  { value: 'article_tag', label: '资讯标签' },
  { value: 'compliance_rule', label: '合规规则' },
  { value: 'compliance_scan', label: '合规扫描' },
  { value: 'content_compliance_state', label: '内容合规状态' },
]

export const UPLOAD_PROVIDER_OPTIONS: SelectOption<import('@/types').UploadProvider>[] = [
  { value: 'local', label: 'local（本地 mock 直传）' },
  { value: 'cos', label: 'cos（COS 私有桶签名直传）' },
]

/* ===== 会员计划 / 订单 / 支付配置 / 对账 ===== */

export const PLAN_SALE_OPTIONS: SelectOption<'true' | 'false'>[] = [
  { value: 'true', label: '已上架' },
  { value: 'false', label: '未上架' },
]

export const VIP_DURATION_UNIT_OPTIONS: SelectOption<VipDurationUnit>[] = [
  { value: 'day', label: '天' },
  { value: 'week', label: '周' },
  { value: 'month', label: '个月' },
  { value: 'year', label: '年' },
]

export const ORDER_BIZ_TYPE_OPTIONS: SelectOption<OrderBizType>[] = [
  { value: 'resource', label: '资源单篇' },
  { value: 'vip', label: '会员计划' },
  { value: 'score', label: '积分' },
  { value: 'topic', label: '专题' },
]

export const ORDER_STATUS_OPTIONS: SelectOption<OrderStatus>[] = [
  { value: 'created', label: '待支付' },
  { value: 'paid', label: '已支付' },
  { value: 'fulfilled', label: '已履约' },
  { value: 'closed', label: '已关闭' },
  { value: 'refunding', label: '退款中' },
  { value: 'refunded', label: '已退款' },
]

export const ORDER_STATUS_TAG: Record<
  OrderStatus,
  'info' | 'warning' | 'success' | 'danger' | 'primary'
> = {
  created: 'warning',
  paid: 'primary',
  fulfilled: 'success',
  closed: 'info',
  refunding: 'warning',
  refunded: 'danger',
}

export const PAYMENT_PROVIDER_OPTIONS: SelectOption<PaymentProvider>[] = [
  { value: 'wechat', label: '微信支付' },
  { value: 'alipay', label: '支付宝' },
]

export const PAYMENT_SCENE_OPTIONS: SelectOption<PaymentScene>[] = [
  { value: 'mp_weixin_jsapi', label: '微信小程序 JSAPI' },
  { value: 'h5_weixin_jsapi', label: 'H5 微信 JSAPI（阶段 2）' },
  { value: 'h5_weixin_mweb', label: 'H5 微信 MWEB（阶段 2）' },
  { value: 'h5_alipay_wap', label: 'H5 支付宝 WAP（阶段 2）' },
  { value: 'app_wechat', label: 'App 微信支付（阶段 3）' },
  { value: 'app_alipay', label: 'App 支付宝（阶段 3）' },
]

export const PAYMENT_MODE_OPTIONS: SelectOption<PaymentMode>[] = [
  { value: 'sandbox', label: '沙箱' },
  { value: 'production', label: '生产' },
]

export const PAYMENT_PLATFORM_OPTIONS: SelectOption<PaymentPlatform>[] = [
  { value: 'mp-weixin', label: '微信小程序' },
  { value: 'h5', label: 'H5' },
  { value: 'android', label: 'Android' },
  { value: 'ios', label: 'iOS' },
  { value: 'harmony', label: '鸿蒙' },
]

export const PAYMENT_RECORD_STATUS_OPTIONS: SelectOption<PaymentRecordStatus>[] = [
  { value: 'pending', label: '待支付' },
  { value: 'success', label: '成功' },
  { value: 'failed', label: '失败' },
  { value: 'closed', label: '关闭' },
]

export const REFUND_RECORD_STATUS_OPTIONS: SelectOption<RefundRecordStatus>[] = [
  { value: 'pending', label: '待人工处理' },
  { value: 'success', label: '退款成功' },
  { value: 'failed', label: '退款失败' },
]

export const REFUND_RECORD_STATUS_TAG: Record<
  RefundRecordStatus,
  'info' | 'success' | 'danger'
> = {
  pending: 'info',
  success: 'success',
  failed: 'danger',
}

export const RECONCILE_DIFF_TYPE_OPTIONS: SelectOption<ReconcileDiffType>[] = [
  { value: 'missing_local', label: '渠道有、本地无' },
  { value: 'missing_provider', label: '本地有、渠道无' },
  { value: 'amount_mismatch', label: '金额不一致' },
  { value: 'status_mismatch', label: '状态不一致' },
]

export const RECONCILE_DIFF_STATUS_OPTIONS: SelectOption<ReconcileDiffStatus>[] = [
  { value: 'pending', label: '待处理' },
  { value: 'resolved', label: '已处理' },
  { value: 'ignored', label: '已忽略' },
]

export const RECONCILE_DIFF_STATUS_TAG: Record<
  ReconcileDiffStatus,
  'info' | 'warning' | 'success'
> = {
  pending: 'warning',
  resolved: 'success',
  ignored: 'info',
}

/* ===== 专题合集 ===== */

export const TOPIC_KIND_OPTIONS: SelectOption<TopicKind>[] = [
  { value: 'topic', label: '专题' },
  { value: 'collection', label: '合集' },
]

export const TOPIC_STATUS_OPTIONS: SelectOption<TopicStatus>[] = [
  { value: 'draft', label: '草稿' },
  { value: 'published', label: '已发布' },
  { value: 'offline', label: '已下线' },
]

export const TOPIC_STATUS_TAG: Record<
  TopicStatus,
  'info' | 'success' | 'warning' | 'danger' | 'primary'
> = {
  draft: 'info',
  published: 'success',
  offline: 'warning',
}

export const TOPIC_CONTENT_TYPE_OPTIONS: SelectOption<ContentType>[] = [
  { value: 'resource', label: '素材' },
  { value: 'article', label: '资讯' },
  { value: 'weekly', label: '周报' },
]

export const TOPIC_CONTENT_STATUS_OPTIONS: SelectOption<string>[] = [
  { value: 'draft', label: '草稿' },
  { value: 'published', label: '已发布' },
  { value: 'offline', label: '已下线' },
]

/* ===== 内容中台（/content/*） ===== */

export const CONTENT_SOURCE_TYPE_OPTIONS: SelectOption<ContentSourceType>[] = [
  { value: 'biji', label: '得到大脑' },
  { value: 'feishu', label: '飞书云文档' },
  { value: 'local_upload', label: '本地上传' },
  { value: 'manual', label: '后台手工' },
]

export const CONTENT_DOCUMENT_STATUS_OPTIONS: SelectOption<ContentDocumentStatus>[] = [
  { value: 'draft', label: '草稿' },
  { value: 'slicing', label: '切块中' },
  { value: 'sliced', label: '已切块' },
  { value: 'generating', label: '生成中' },
  { value: 'generated', label: '已生成' },
  { value: 'archived', label: '已归档' },
]

export const CONTENT_DOCUMENT_STATUS_TAG: Record<
  ContentDocumentStatus,
  'info' | 'primary' | 'success' | 'warning' | 'danger'
> = {
  draft: 'info',
  slicing: 'primary',
  sliced: 'success',
  generating: 'warning',
  generated: 'success',
  archived: 'info',
}

export const CONTENT_MEDIA_TYPE_OPTIONS: SelectOption<ContentMediaType>[] = [
  { value: 'text', label: '纯文本' },
  { value: 'image', label: '图文' },
  { value: 'pdf', label: 'PDF' },
  { value: 'word', label: 'Word' },
]

export const CONTENT_IMPORT_BIJI_SCOPE_OPTIONS: SelectOption<ContentImportBijiScope>[] = [
  { value: 'knowledge_base', label: '整个知识库' },
  { value: 'directory', label: '指定目录' },
  { value: 'note_ids', label: '指定笔记 ID' },
]

export const CONTENT_SLICE_MERGE_STRATEGY_OPTIONS: SelectOption<ContentSliceMergeStrategy>[] = [
  { value: 'as_is', label: '直接拼接' },
  { value: 'strip_duplicate_whitespace', label: '去重空白' },
  { value: 'paragraph_only', label: '仅段落' },
]

export const CONTENT_GENERATION_PROVIDER_OPTIONS: SelectOption<ContentGenerationProvider>[] = [
  { value: 'bailian', label: '阿里百炼' },
  { value: 'deepseek', label: '深度求索' },
  { value: 'doubao', label: '豆包' },
]

export const CONTENT_GENERATION_STATUS_OPTIONS: SelectOption<ContentGenerationStatus>[] = [
  { value: 'pending', label: '待运行' },
  { value: 'running', label: '运行中' },
  { value: 'succeeded', label: '成功' },
  { value: 'failed', label: '失败' },
]

export const CONTENT_GENERATION_STATUS_TAG: Record<
  ContentGenerationStatus,
  'info' | 'primary' | 'success' | 'warning' | 'danger'
> = {
  pending: 'info',
  running: 'primary',
  succeeded: 'success',
  failed: 'danger',
}

export const CONTENT_AUDIT_STATUS_OPTIONS: SelectOption<ContentAuditStatus>[] = [
  { value: 'pending', label: '待审核' },
  { value: 'approved', label: '已通过' },
  { value: 'rejected', label: '已拒绝' },
  { value: 'withdrawn', label: '已撤回' },
]

export const CONTENT_AUDIT_STATUS_TAG: Record<
  ContentAuditStatus,
  'info' | 'primary' | 'success' | 'warning' | 'danger'
> = {
  pending: 'warning',
  approved: 'success',
  rejected: 'danger',
  withdrawn: 'info',
}

export const CONTENT_DISTRIBUTION_CHANNEL_OPTIONS: SelectOption<ContentDistributionChannel>[] = [
  { value: 'h5', label: 'H5' },
  { value: 'wechat_miniapp', label: '微信小程序' },
  { value: 'app', label: 'App' },
  { value: 'weibo', label: '微博' },
  { value: 'third_party_gateway', label: '第三方分发网关' },
]

export const CONTENT_DISTRIBUTION_STATUS_OPTIONS: SelectOption<ContentDistributionStatus>[] = [
  { value: 'pending', label: '待分发' },
  { value: 'published', label: '已发布' },
  { value: 'failed', label: '失败' },
  { value: 'revoked', label: '已撤回' },
]

export const CONTENT_DISTRIBUTION_STATUS_TAG: Record<
  ContentDistributionStatus,
  'info' | 'primary' | 'success' | 'warning' | 'danger'
> = {
  pending: 'info',
  published: 'success',
  failed: 'danger',
  revoked: 'warning',
}
