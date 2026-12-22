import type { Component } from 'vue'
import type { RouteRecordRaw } from 'vue-router'
import type { PermissionCode } from '@/types/common'

/** BullFlow 内容创作页面复杂度（S 纯展示表格/表单，M 含交互状态/上传/编辑器，L 复杂工作流/实时对话/画布） */
export type ContentComplexity = 'S' | 'M' | 'L'

/** 内容创作页面分组 */
export type ContentGroupKey =
  | 'knowledge'
  | 'documents'
  | 'media'
  | 'generation'
  | 'chat'
  | 'tlf'
  | 'review'
  | 'others'

export type ContentBatch = 1 | 2 | 3 | 4

export interface ContentPageItem {
  /** 稳定键，用于页内高亮与同组导航 */
  key: string
  title: string
  group: ContentGroupKey
  groupLabel: string
  complexity: ContentComplexity
  batch: ContentBatch
  /** BullFlow React 原文件（相对仓库根） */
  reactPath: string
  /** admin 绝对路由路径 */
  routePath: string
  routeName: string
  permission: PermissionCode
  /** 施工图中的 API 摘要（仅展示，不含示例数据） */
  apiSummary: string
  status: '待迁移' | '已迁移'
}

/** 已完成迁移的页面键（41 页全部已迁移） */
const IMPLEMENTED_PAGE_KEYS = new Set<string>([
  'knowledge-companies',
  'knowledge-brands',
  'knowledge-products',
  'knowledge-customers',
  'knowledge-cases',
  'knowledge-search',
  'knowledge-finder',
  'documents-list',
  'documents-detail',
  'media-images',
  'media-videos',
  'media-audios',
  'generation-article',
  'generation-image',
  'generation-video',
  'generation-library',
  'generation-library-detail',
  'generation-auto-schedule',
  'generation-schedule-editor',
  'chat',
  'tlf-accounts',
  'tlf-publish',
  'tlf-tasks',
  'tlf-task-detail',
  'review-content',
  'review-channels',
  'review-dashboard',
  'workspace-dashboard',
  'workspace-settings',
  'workspace-feedback',
  'workspace-referral',
  'workspace-subscription',
  'workspace-billing-details',
  'workspace-notifications',
  'workspace-pricing',
  'workspace-login',
  'workspace-register',
  'workspace-forgot-password',
  'workspace-legal',
  'workspace-404',
  'workspace-403',
])

export interface ContentGroupDef {
  key: ContentGroupKey
  label: string
  /** 二级菜单展示的批次状态（如「批次 1」「批次 2/4」） */
  batchLabel: string
  permission: PermissionCode
  pages: ContentPageItem[]
}

function item(
  key: string,
  title: string,
  group: ContentGroupKey,
  groupLabel: string,
  complexity: ContentComplexity,
  batch: ContentBatch,
  reactPath: string,
  routePath: string,
  permission: PermissionCode,
  apiSummary: string,
): ContentPageItem {
  return {
    key,
    title,
    group,
    groupLabel,
    complexity,
    batch,
    reactPath,
    routePath: `/content-creation/${routePath}`,
    routeName: `content-${key}`,
    permission,
    apiSummary,
    status: IMPLEMENTED_PAGE_KEYS.has(key) ? '已迁移' : '待迁移',
  }
}

export const contentGroups: ContentGroupDef[] = [
  {
    key: 'knowledge',
    label: '知识库',
    batchLabel: '批次 1',
    permission: 'content.knowledge.view',
    pages: [
      item('knowledge-companies', '企业信息', 'knowledge', '知识库', 'S', 1, 'frontend/src/pages/knowledge/CompanyPage.tsx', 'knowledge/companies', 'content.knowledge.view', 'GET/POST /companies；PUT/DELETE /companies/{id}'),
      item('knowledge-brands', '品牌管理', 'knowledge', '知识库', 'M', 1, 'frontend/src/pages/knowledge/BrandPage.tsx', 'knowledge/brands', 'content.knowledge.view', 'GET/POST /brands；PUT/DELETE /brands/{id}；POST /uploads/image'),
      item('knowledge-products', '产品管理', 'knowledge', '知识库', 'M', 1, 'frontend/src/pages/knowledge/ProductPage.tsx', 'knowledge/products', 'content.knowledge.view', 'GET/POST /products；PUT/DELETE /products/{id}；GET /brands；POST /uploads/image'),
      item('knowledge-customers', '目标客户', 'knowledge', '知识库', 'M', 1, 'frontend/src/pages/knowledge/CustomerPage.tsx', 'knowledge/customers', 'content.knowledge.view', 'GET/POST /customers；PUT/DELETE /customers/{id}'),
      item('knowledge-cases', '案例库', 'knowledge', '知识库', 'M', 1, 'frontend/src/pages/knowledge/CasePage.tsx', 'knowledge/cases', 'content.knowledge.view', 'GET/POST /cases；PUT/DELETE /cases/{id}；GET /brands；GET /products'),
      item('knowledge-search', '知识检索', 'knowledge', '知识库', 'M', 1, 'frontend/src/pages/knowledge/KnowledgeSearchPage.tsx', 'knowledge/search', 'content.knowledge.view', 'POST /knowledge/search；/knowledge/search/text；/knowledge/search/vector；GET /documents/{id}/download'),
      item('knowledge-finder', '统一检索', 'knowledge', '知识库', 'M', 1, 'frontend/src/pages/knowledge/UnifiedSearchPage.tsx', 'knowledge/finder', 'content.knowledge.view', 'POST /search/unified；GET /documents/{id}/download'),
    ],
  },
  {
    key: 'documents',
    label: '文档',
    batchLabel: '批次 1',
    permission: 'content.documents.view',
    pages: [
      item('documents-list', '文档列表', 'documents', '文档', 'M', 1, 'frontend/src/pages/documents/DocumentListPage.tsx', 'documents', 'content.documents.view', 'GET /documents；POST /documents/upload；GET /documents/{id}/download；POST /documents/{id}/reprocess；DELETE /documents/{id}'),
      item('documents-detail', '文档详情', 'documents', '文档', 'M', 1, 'frontend/src/pages/documents/DocumentDetailPage.tsx', 'documents/:id', 'content.documents.view', 'GET /documents/{id}；PUT /documents/{id}；GET /documents/{id}/chunks'),
    ],
  },
  {
    key: 'media',
    label: '媒体',
    batchLabel: '批次 1',
    permission: 'content.media.view',
    pages: [
      item('media-images', '图片库', 'media', '媒体', 'M', 1, 'frontend/src/pages/media/ImagesPage.tsx', 'media/images', 'content.media.view', 'GET /images；POST /images/upload；DELETE /images/{id}；POST /images/search'),
      item('media-videos', '视频库', 'media', '媒体', 'M', 1, 'frontend/src/pages/media/VideosPage.tsx', 'media/videos', 'content.media.view', 'GET /videos；POST /videos/upload；DELETE /videos/{id}'),
      item('media-audios', '音频库', 'media', '媒体', 'M', 1, 'frontend/src/pages/media/AudiosPage.tsx', 'media/audios', 'content.media.view', 'GET /audios；POST /audios/upload；DELETE /audios/{id}'),
    ],
  },
  {
    key: 'generation',
    label: '生成',
    batchLabel: '批次 2',
    permission: 'content.generations.view',
    pages: [
      item('generation-article', '文章生成', 'generation', '生成', 'L', 2, 'frontend/src/pages/generation/ArticlePage.tsx', 'generation/article', 'content.generations.view', 'POST /generation/article；GET /generation/{id}；GET /chat/models；GET /skills；POST /uploads/image'),
      item('generation-image', '图文生成', 'generation', '生成', 'M', 2, 'frontend/src/pages/generation/ImageGenPage.tsx', 'generation/image', 'content.generations.view', 'POST /generation/image；GET /generation/{id}；POST /uploads/image；GET /images；GET /skills'),
      item('generation-video', '视频生成', 'generation', '生成', 'M', 2, 'frontend/src/pages/generation/VideoGenPage.tsx', 'generation/video', 'content.generations.view', 'POST /generation/video；GET /generation/{id}；GET /tasks/{id}；POST /tasks/{id}/cancel；POST /uploads/image'),
      item('generation-library', '内容库', 'generation', '生成', 'M', 2, 'frontend/src/pages/generation/ContentLibraryPage.tsx', 'generation/library', 'content.generations.view', 'GET /generation；DELETE /generation/{id}'),
      item('generation-library-detail', '生成内容详情', 'generation', '生成', 'M', 2, 'frontend/src/pages/generation/GeneratedContentDetailPage.tsx', 'generation/library/:id', 'content.generations.view', 'GET /generation/{id}；GET /generation/{id}/export；DELETE /generation/{id}；GET /skills/{id}'),
      item('generation-auto-schedule', '自动生成调度', 'generation', '生成', 'M', 2, 'frontend/src/pages/generation/AutoGenSchedulePage.tsx', 'generation/auto-schedule', 'content.generations.view', 'GET /generation/schedules；PATCH /generation/schedules/{id}/toggle；POST /generation/schedules/{id}/run-now；DELETE /generation/schedules/{id}'),
      item('generation-schedule-editor', '调度编辑', 'generation', '生成', 'L', 2, 'frontend/src/pages/generation/ScheduleEditorPage.tsx', 'generation/auto-schedule/:mode(new|edit)/:id?', 'content.generations.view', 'GET/POST/PUT /generation/schedules；GET /tlf/accounts；GET /tlf/accounts/{accountId}/categories'),
    ],
  },
  {
    key: 'chat',
    label: '对话',
    batchLabel: '批次 3',
    permission: 'content.chat.view',
    pages: [
      item('chat', 'AI 对话', 'chat', '对话', 'L', 3, 'frontend/src/pages/chat/ChatPage.tsx', 'chat/:sessionId?', 'content.chat.view', 'GET /chat/models；GET/POST /chat/sessions；GET /chat/sessions/{sessionId}/messages；POST /chat/completions；POST /chat/sessions/{sessionId}/upload；POST /chat/messages/{messageId}/tts；POST /chat/transcribe'),
    ],
  },
  {
    key: 'tlf',
    label: '国内分发',
    batchLabel: '批次 3',
    permission: 'content.distributions.view',
    pages: [
      item('tlf-accounts', '国内分发账号', 'tlf', '国内分发', 'L', 3, 'frontend/src/pages/tlf/AccountsPage.tsx', 'tlf/accounts', 'content.distributions.view', 'GET /tlf/accounts；POST /tlf/accounts/sync-batch；POST /tlf/accounts/{id}/sync；GET /tlf/proxy-regions；POST /tlf/accounts/authorize；GET /tlf/accounts/auth-status/{operationId}'),
      item('tlf-publish', '国内分发发布', 'tlf', '国内分发', 'L', 3, 'frontend/src/pages/tlf/PublishPage.tsx', 'tlf/publish', 'content.distributions.view', 'GET /generation；GET /generation/{id}；POST /tlf/prefill；POST /tlf/publish；GET /images；POST /images/upload；GET /videos；POST /videos/upload'),
      item('tlf-tasks', '国内分发任务监控', 'tlf', '国内分发', 'M', 3, 'frontend/src/pages/tlf/TaskMonitorPage.tsx', 'tlf/tasks', 'content.distributions.view', 'GET /tlf/tasks；POST /tlf/tasks/{id}/cancel；DELETE /tlf/tasks/{id}'),
      item('tlf-task-detail', '国内分发任务详情', 'tlf', '国内分发', 'M', 3, 'frontend/src/pages/tlf/TaskDetailPage.tsx', 'tlf/tasks/:id', 'content.distributions.view', 'GET /tlf/tasks/{id}；POST /tlf/tasks/{id}/cancel；GET /generation/{id}；GET /tlf/accounts/{id}/risk-status'),
    ],
  },
  {
    key: 'review',
    label: '数据复盘',
    batchLabel: '批次 2',
    permission: 'content.review.view',
    pages: [
      item('review-dashboard', '数据复盘仪表盘', 'review', '数据复盘', 'M', 2, 'frontend/src/pages/review/DashboardPage.tsx', 'review/dashboard', 'content.review.view', 'GET /dashboard/analytics'),
      item('review-content', '内容复盘', 'review', '数据复盘', 'S', 2, 'frontend/src/pages/review/ContentPage.tsx', 'review/content', 'content.review.view', '无对应接口（空壳提示页）'),
      item('review-channels', '渠道复盘', 'review', '数据复盘', 'S', 2, 'frontend/src/pages/review/ChannelsPage.tsx', 'review/channels', 'content.review.view', '无对应接口（空壳提示页）'),
    ],
  },
  {
    key: 'others',
    label: '其它',
    batchLabel: '批次 2/4',
    permission: 'content.workspace.view',
    pages: [
      item('workspace-dashboard', '工作台', 'others', '其它', 'S', 2, 'frontend/src/pages/dashboard/DashboardPage.tsx', 'workspace/dashboard', 'content.workspace.view', 'GET /dashboard/stats'),
      item('workspace-settings', '账号设置', 'others', '其它', 'M', 4, 'frontend/src/pages/settings/SettingsPage.tsx', 'workspace/settings', 'content.workspace.view', 'PUT /auth/me；POST /auth/change-password；PUT /auth/me/phone；POST /auth/send-sms-code'),
      item('workspace-feedback', '意见反馈', 'others', '其它', 'M', 4, 'frontend/src/pages/feedback/FeedbackPage.tsx', 'workspace/feedback', 'content.workspace.view', 'GET/POST /feedbacks；POST /uploads/image'),
      item('workspace-referral', '邀请有礼', 'others', '其它', 'M', 4, 'frontend/src/pages/referral/ReferralPage.tsx', 'workspace/referral', 'content.workspace.view', 'GET /referral/me；GET /referral/list'),
      item('workspace-subscription', '订阅与账单', 'others', '其它', 'L', 4, 'frontend/src/pages/account/SubscriptionPage.tsx', 'workspace/subscription', 'content.workspace.view', 'GET /subscription/me；/billing/plans；/billing/addons；/billing/orders；/billing/invoices；/billing/transfer-config'),
      item('workspace-billing-details', '积分/用量明细', 'others', '其它', 'S', 4, 'frontend/src/pages/account/BillingDetailsPage.tsx', 'workspace/billing-details', 'content.workspace.view', 'GET /billing/credit-transactions'),
      item('workspace-notifications', '消息通知', 'others', '其它', 'M', 4, 'frontend/src/pages/account/NotificationsPage.tsx', 'workspace/notifications', 'content.workspace.view', 'GET /notifications；GET /notifications/unread-count；PATCH /notifications/{id}/read；POST /notifications/mark-all-read；DELETE /notifications/{id}'),
      item('workspace-pricing', '价格表', 'others', '其它', 'M', 4, 'frontend/src/pages/pricing/PricingPage.tsx', 'workspace/pricing', 'content.workspace.view', 'GET /billing/plans；GET /billing/plans/{slug}/quote；POST /billing/orders；GET /billing/orders/{order_no}'),
      item('workspace-login', '登录（参考页）', 'others', '其它', 'M', 4, 'frontend/src/pages/auth/LoginPage.tsx', 'workspace/login', 'content.workspace.view', 'POST /auth/login；/auth/login-by-phone-password；/auth/login-by-sms；POST /auth/send-sms-code；GET /captcha/slider；POST /captcha/verify'),
      item('workspace-register', '注册（参考页）', 'others', '其它', 'M', 4, 'frontend/src/pages/auth/RegisterPage.tsx', 'workspace/register', 'content.workspace.view', 'POST /auth/register；POST /auth/send-sms-code；GET /captcha/slider；POST /captcha/verify'),
      item('workspace-forgot-password', '忘记密码（参考页）', 'others', '其它', 'M', 4, 'frontend/src/pages/auth/ForgotPasswordPage.tsx', 'workspace/forgot-password', 'content.workspace.view', 'POST /auth/send-sms-code；POST /auth/reset-password；GET /captcha/slider；POST /captcha/verify'),
      item('workspace-legal', '协议/隐私政策', 'others', '其它', 'S', 4, 'frontend/src/pages/legal/LegalPage.tsx', 'workspace/legal/:doc', 'content.workspace.view', '无对应接口（前端静态 /legal/*.md）'),
      item('workspace-404', '404 页面', 'others', '其它', 'S', 4, 'frontend/src/pages/errors/NotFoundPage.tsx', 'workspace/404', 'content.workspace.view', '无对应接口（静态错误页）'),
      item('workspace-403', '403 页面', 'others', '其它', 'S', 4, 'frontend/src/pages/errors/ForbiddenPage.tsx', 'workspace/403', 'content.workspace.view', '无对应接口（静态错误页）'),
    ],
  },
]

export const contentPages: ContentPageItem[] = contentGroups.flatMap((group) => group.pages)

type ContentPageLoader = () => Promise<{ default: Component }>

const ContentPagePlaceholder = () => import('@/views/content/ContentPagePlaceholder.vue')

/** 已迁移页面对应的 Vue 组件（未列出的页面继续指向统一占位组件） */
const pageComponentLoaders: Record<string, ContentPageLoader> = {
  'knowledge-companies': () => import('@/views/content/CompanyPage.vue'),
  'knowledge-brands': () => import('@/views/content/BrandPage.vue'),
  'knowledge-products': () => import('@/views/content/ProductPage.vue'),
  'knowledge-customers': () => import('@/views/content/CustomerPage.vue'),
  'knowledge-cases': () => import('@/views/content/CasePage.vue'),
  'knowledge-search': () => import('@/views/content/KnowledgeSearchPage.vue'),
  'knowledge-finder': () => import('@/views/content/UnifiedSearchPage.vue'),
  'documents-list': () => import('@/views/content/DocumentListPage.vue'),
  'documents-detail': () => import('@/views/content/DocumentDetailPage.vue'),
  'media-images': () => import('@/views/content/ImagesPage.vue'),
  'media-videos': () => import('@/views/content/VideosPage.vue'),
  'media-audios': () => import('@/views/content/AudiosPage.vue'),
  'generation-article': () => import('@/views/content/ArticlePage.vue'),
  'generation-image': () => import('@/views/content/ImageGenPage.vue'),
  'generation-video': () => import('@/views/content/VideoGenPage.vue'),
  'generation-library': () => import('@/views/content/ContentLibraryPage.vue'),
  'generation-library-detail': () => import('@/views/content/GeneratedContentDetailPage.vue'),
  'generation-auto-schedule': () => import('@/views/content/AutoGenSchedulePage.vue'),
  'generation-schedule-editor': () => import('@/views/content/ScheduleEditorPage.vue'),
  chat: () => import('@/views/content/ChatPage.vue'),
  'tlf-accounts': () => import('@/views/content/TlfAccountsPage.vue'),
  'tlf-publish': () => import('@/views/content/TlfPublishPage.vue'),
  'tlf-tasks': () => import('@/views/content/TlfTaskMonitorPage.vue'),
  'tlf-task-detail': () => import('@/views/content/TlfTaskDetailPage.vue'),
  'review-content': () => import('@/views/content/ReviewContentPage.vue'),
  'review-channels': () => import('@/views/content/ReviewChannelsPage.vue'),
  'review-dashboard': () => import('@/views/content/ReviewDashboardPage.vue'),
  'workspace-dashboard': () => import('@/views/content/ContentDashboardPage.vue'),
  'workspace-settings': () => import('@/views/content/SettingsPage.vue'),
  'workspace-feedback': () => import('@/views/content/FeedbackPage.vue'),
  'workspace-referral': () => import('@/views/content/ReferralPage.vue'),
  'workspace-subscription': () => import('@/views/content/SubscriptionPage.vue'),
  'workspace-billing-details': () => import('@/views/content/BillingDetailsPage.vue'),
  'workspace-notifications': () => import('@/views/content/NotificationsPage.vue'),
  'workspace-pricing': () => import('@/views/content/PricingPage.vue'),
  'workspace-login': () => import('@/views/content/LoginPage.vue'),
  'workspace-register': () => import('@/views/content/RegisterPage.vue'),
  'workspace-forgot-password': () => import('@/views/content/ForgotPasswordPage.vue'),
  'workspace-legal': () => import('@/views/content/LegalPage.vue'),
  'workspace-404': () => import('@/views/content/NotFoundPage.vue'),
  'workspace-403': () => import('@/views/content/ForbiddenPage.vue'),
}

/** 41 条内容创作页面路由（一页一路由；已迁移页指向真实组件，其余指向统一占位组件） */
export const contentCreationRoutes: RouteRecordRaw[] = contentPages.map((page) => ({
  path: page.routePath.slice(1),
  name: page.routeName,
  component: pageComponentLoaders[page.key] ?? ContentPagePlaceholder,
  meta: {
    title: page.title,
    permission: page.permission,
    module: '/content-creation',
    features: [page.groupLabel, `复杂度 ${page.complexity}`, `批次 ${page.batch}`, page.reactPath],
    contentKey: page.key,
    contentGroup: page.group,
    contentGroupLabel: page.groupLabel,
    complexity: page.complexity,
    batch: page.batch,
    reactPath: page.reactPath,
    pageStatus: page.status,
    apiSummary: page.apiSummary,
  },
}))
