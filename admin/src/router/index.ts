import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import MainLayout from '@/layouts/MainLayout.vue'
import { useUserStore } from '@/stores/user'
import { pinia, useAppStore, useTabsStore } from '@/stores'
import { contentCreationRoutes } from '@/router/contentRoutes'

const routes: RouteRecordRaw[] = [
  {
    path: '/login',
    name: 'login',
    component: () => import('@/views/LoginView.vue'),
    meta: { title: '登录', public: true },
  },
  {
    path: '/',
    component: MainLayout,
    redirect: '/dashboard',
    children: [
      {
        path: 'dashboard',
        name: 'dashboard',
        component: () => import('@/views/modules/DashboardView.vue'),
        meta: {
          title: '工作台',
          features: ['今日数据', '待发布', '导入失败', '链接失效', '支付差异'],
          module: '/dashboard',
        },
      },
      {
        path: 'resources',
        name: 'resources',
        component: () => import('@/views/resources/ResourceListView.vue'),
        meta: {
          title: '资源',
          features: ['列表', '创建/编辑', '批量操作', '分类标签', '版本', '预览', '上下架'],
          permission: 'resource.view',
          module: '/resources',
        },
      },
      {
        path: 'resources/new',
        name: 'resource-create',
        component: () => import('@/views/resources/ResourceFormView.vue'),
        meta: { title: '新建资源', permission: 'resource.edit', module: '/resources' },
      },
      {
        path: 'categories',
        name: 'resource-categories',
        component: () => import('@/views/resources/CategoriesView.vue'),
        meta: { title: '素材分类', permission: 'resource.view', module: '/resources' },
      },
      {
        path: 'tags',
        name: 'resource-tags',
        component: () => import('@/views/resources/TagsView.vue'),
        meta: { title: '素材标签', permission: 'resource.view', module: '/resources' },
      },
      {
        path: 'resources/:id(\\d+)',
        name: 'resource-detail',
        component: () => import('@/views/resources/ResourceFormView.vue'),
        meta: { title: '资源详情', permission: 'resource.view', module: '/resources' },
      },
      {
        path: 'import-convert',
        name: 'import-convert',
        component: () => import('@/views/imports/ImportConvertView.vue'),
        meta: {
          title: '导入与转换',
          features: ['导入任务', '文件导入', 'CSV/ZIP 导入', '得到大脑只读导入', '失败重试', '取消任务', '上传签名', '配额只读'],
          permission: ['resource.import', 'resource.edit', 'integration.manage'],
          module: '/resources',
        },
      },
      {
        path: 'import',
        name: 'import',
        redirect: (to) => ({ path: '/import-convert', query: { ...to.query, source: 'file' } }),
      },
      // Mock 上传页仅开发环境注册，生产构建不暴露该路由（直接访问落入 404）
      ...(import.meta.env.DEV
        ? [
            {
              path: 'import/upload',
              name: 'import-upload',
              component: () => import('@/views/upload/UploadView.vue'),
              meta: { title: '上传', permission: 'resource.edit', module: '/resources' },
            },
          ]
        : []),
      {
        path: 'import/create',
        name: 'import-create',
        component: () => import('@/views/modules/import/ImportCreateView.vue'),
        meta: { title: '新建导入', permission: 'resource.import', module: '/resources' },
      },
      {
        path: 'import/:job_id(\\d+)',
        name: 'import-detail',
        component: () => import('@/views/modules/import/ImportDetailView.vue'),
        meta: { title: '导入详情', permission: 'resource.import', module: '/resources' },
      },
      {
        path: 'integrations',
        name: 'integrations',
        redirect: (to) => ({ path: '/import-convert', query: { ...to.query, source: 'biji' } }),
      },
      {
        path: 'integrations/new',
        name: 'biji-import-create',
        component: () => import('@/views/integrations/BijiImportCreateView.vue'),
        meta: { title: '新建得到大脑导入', permission: 'integration.manage', module: '/resources' },
      },
      {
        path: 'integrations/:job_id(\\d+)',
        name: 'biji-import-detail',
        component: () => import('@/views/integrations/BijiImportDetailView.vue'),
        meta: { title: '得到大脑导入任务', permission: 'integration.manage', module: '/resources' },
      },
      {
        path: 'articles',
        name: 'articles',
        component: () => import('@/views/articles/ArticleListView.vue'),
        meta: {
          title: '资讯列表',
          features: ['资讯创作', 'Markdown 编辑', '预览', '发布/下线'],
          permission: 'article.view',
          module: '/articles',
        },
      },
      {
        path: 'articles/new',
        name: 'article-create',
        component: () => import('@/views/articles/ArticleFormView.vue'),
        meta: { title: '新建资讯', permission: 'article.edit', module: '/articles' },
      },
      {
        path: 'articles/:id(\\d+)',
        name: 'article-detail',
        component: () => import('@/views/articles/ArticleFormView.vue'),
        meta: { title: '资讯编辑', permission: 'article.view', module: '/articles' },
      },
      {
        path: 'weeklies',
        name: 'weeklies',
        component: () => import('@/views/articles/WeeklyListView.vue'),
        meta: {
          title: '周报管理',
          features: ['周报列表', '期号/周期', 'Markdown 编辑', '发布/下线'],
          permission: 'article.view',
          module: '/articles',
        },
      },
      {
        path: 'weeklies/new',
        name: 'weekly-create',
        component: () => import('@/views/articles/ArticleFormView.vue'),
        meta: { title: '新建周报', permission: 'article.edit', module: '/articles' },
      },
      {
        path: 'weeklies/:id(\\d+)',
        name: 'weekly-detail',
        component: () => import('@/views/articles/ArticleFormView.vue'),
        meta: { title: '周报编辑', permission: 'article.view', module: '/articles' },
      },
      {
        path: 'article-categories',
        name: 'article-categories',
        component: () => import('@/views/articles/ArticleCategoriesView.vue'),
        meta: {
          title: '资讯分类',
          features: ['资讯分类', '栏目', '小程序可见'],
          permission: 'article.view',
          module: '/articles',
        },
      },
      {
        path: 'article-tags',
        name: 'article-tags',
        component: () => import('@/views/articles/ArticleTagsView.vue'),
        meta: {
          title: '资讯标签',
          features: ['资讯标签', '标签词典', '小程序可见'],
          permission: 'article.view',
          module: '/articles',
        },
      },
      {
        path: 'topics',
        name: 'topics',
        component: () => import('@/views/topics/TopicListView.vue'),
        meta: {
          title: '专题合集',
          features: ['专题合集', '条目编排', '发布/下线', '小程序可见'],
          permission: 'topic.view',
          module: '/articles',
        },
      },
      {
        path: 'topics/new',
        name: 'topic-create',
        component: () => import('@/views/topics/TopicFormView.vue'),
        meta: { title: '新建专题合集', permission: 'topic.edit', module: '/articles' },
      },
      {
        path: 'topics/:id(\\d+)',
        name: 'topic-detail',
        component: () => import('@/views/topics/TopicFormView.vue'),
        meta: { title: '专题合集编辑', permission: 'topic.view', module: '/articles' },
      },
      {
        path: 'content/documents',
        name: 'content-documents',
        component: () => import('@/views/content/ContentDocumentsView.vue'),
        meta: {
          title: '内容文档',
          features: ['内容文档', '得到大脑导入', 'PDF/Word 上传', '触发切片', '批量切片', '切片状态'],
          permission: 'content.documents.view',
          module: '/articles',
        },
      },
      {
        path: 'content/slices',
        name: 'content-slices',
        component: () => import('@/views/content/ContentSlicesView.vue'),
        meta: {
          title: '切片检索',
          features: ['切片检索', '关键词', '文档过滤', '切片详情', '转资讯草稿'],
          permission: 'content.slices.view',
          module: '/articles',
        },
      },
      {
        path: 'content/generations',
        name: 'content-generations',
        component: () => import('@/views/content/ContentGenerationsView.vue'),
        meta: {
          title: '生成任务',
          features: ['发起生成', '生成结果', '引用出处', '审核通过/驳回', '分发记录'],
          permission: ['content.generations.view', 'content.distributions.view'],
          module: '/articles',
        },
      },
      {
        path: 'content-creation',
        redirect: '/content-creation/knowledge/companies',
      },
      ...contentCreationRoutes,
      {
        path: 'members',
        component: () => import('@/views/modules/MembersView.vue'),
        meta: {
          title: '会员',
          permission: ['entitlement.manage', 'membership_plan.manage', 'setting.manage'],
          module: '/members',
        },
        children: [
          {
            path: 'entitlements',
            name: 'members-entitlements',
            component: () => import('@/views/entitlements/EntitlementsView.vue'),
            meta: {
              title: '权益管理',
              permission: 'entitlement.manage',
              module: '/members',
            },
          },
          {
            path: 'plans',
            name: 'members-plans',
            component: () => import('@/views/membership/MembershipPlansView.vue'),
            meta: {
              title: 'VIP 套餐管理',
              permission: 'membership_plan.manage',
              module: '/members',
            },
          },
          {
            path: 'settings',
            name: 'members-settings',
            component: () => import('@/views/membership/MembershipSettingsView.vue'),
            meta: {
              title: '会员设置',
              permission: 'setting.manage',
              module: '/members',
            },
          },
        ],
      },
      {
        path: 'trade',
        component: () => import('@/views/modules/TradeView.vue'),
        meta: {
          title: '交易',
          permission: ['order.view', 'order.manage', 'reconcile.manage'],
          module: '/trade',
        },
        children: [
          {
            path: 'orders',
            name: 'trade-orders',
            component: () => import('@/views/orders/OrdersView.vue'),
            meta: {
              title: '订单管理',
              permission: ['order.view', 'order.manage'],
              module: '/trade',
            },
          },
          {
            path: 'reconcile',
            name: 'trade-reconcile',
            component: () => import('@/views/reconcile/ReconcileDiffsView.vue'),
            meta: {
              title: '对账差异',
              permission: 'reconcile.manage',
              module: '/trade',
            },
          },
        ],
      },
      {
        path: 'finance',
        name: 'finance',
        component: () => import('@/views/modules/FinanceView.vue'),
        meta: {
          title: '资金结算',
          features: ['分润', '分润明细', '冲正记录'],
          permission: 'withdraw.approve',
          module: '/trade',
        },
      },
      {
        path: 'finance/withdrawals',
        name: 'finance-withdrawals',
        component: () => import('@/views/finance/WithdrawalsView.vue'),
        meta: {
          title: '提现审核',
          features: ['提现申请', '审核通过', '驳回', '打款', '打款流水'],
          permission: 'withdraw.approve',
          module: '/trade',
        },
      },
      {
        path: 'system/payment-configs',
        name: 'system-payment-configs',
        component: () => import('@/views/payment/PaymentConfigsView.vue'),
        meta: {
          title: '支付配置',
          features: ['微信支付', '支付宝', '连通性测试', 'Vault'],
          permission: 'setting.payment',
          module: '/trade',
        },
      },
      {
        path: 'publish',
        name: 'publish',
        component: () => import('@/views/publish/PublishTasksView.vue'),
        meta: {
          title: '发布',
          features: ['手动勾选端', '可见性', '发布任务', '内容手动发布'],
          permission: ['resource.publish', 'article.publish'],
          module: '/publish',
        },
      },
      {
        path: 'channel-visibility',
        name: 'channel-visibility',
        component: () => import('@/views/publish/ChannelVisibilityView.vue'),
        meta: {
          title: '渠道可见性',
          features: ['资源', '资讯', '周报', '小程序不可见', 'mp_visible'],
          permission: 'channel.visibility',
          module: '/publish',
        },
      },
      {
        path: 'copyright',
        name: 'copyright',
        component: () => import('@/views/modules/CopyrightView.vue'),
        meta: {
          title: '版权',
          features: ['投诉工单', '下架/申诉'],
          permission: ['resource.takedown', 'license.manage'],
          module: '/copyright',
        },
      },
      {
        path: 'links',
        name: 'links',
        component: () => import('@/views/links/LinkChecksView.vue'),
        meta: {
          title: '外链巡检',
          features: ['巡检任务', '失败项重试', '外链识别', '域名白名单'],
          permission: 'link.manage',
          module: '/copyright',
        },
      },
      {
        path: 'links/whitelist',
        name: 'link-whitelist',
        component: () => import('@/views/links/LinkWhitelistView.vue'),
        meta: {
          title: '域名白名单',
          features: ['域名白名单', 'fail-closed', '全量替换', '乐观锁'],
          permission: 'link.manage',
          module: '/copyright',
        },
      },
      {
        path: 'links/:job_id(\\d+)',
        name: 'link-check-detail',
        component: () => import('@/views/links/LinkCheckDetailView.vue'),
        meta: { title: '外链巡检详情', permission: 'link.manage', module: '/copyright' },
      },
      {
        path: 'netdisk-checks',
        name: 'netdisk-checks',
        component: () => import('@/views/links/NetdiskChecksView.vue'),
        meta: {
          title: '网盘检测',
          features: ['百度网盘', '夸克网盘'],
          permission: 'link.manage',
          module: '/copyright',
        },
      },
      {
        path: 'compliance/rules',
        name: 'compliance-rules',
        component: () => import('@/views/compliance/ComplianceRulesView.vue'),
        meta: {
          title: '合规规则',
          features: ['合规规则', '小程序合规', '本地规则库'],
          permission: 'compliance.view',
          module: '/copyright',
        },
      },
      {
        path: 'compliance/scans',
        name: 'compliance-scans',
        component: () => import('@/views/compliance/ComplianceScansView.vue'),
        meta: {
          title: '合规扫描',
          features: ['合规扫描', '命中详情', '手动扫描', '重扫'],
          permission: 'compliance.view',
          module: '/copyright',
        },
      },
      {
        path: 'compliance/items',
        name: 'compliance-items',
        component: () => import('@/views/compliance/ComplianceItemsView.vue'),
        meta: {
          title: '合规状态',
          features: ['合规状态', '灰区放行', '小程序合规'],
          permission: 'compliance.view',
          module: '/copyright',
        },
      },
      {
        path: 'reports',
        name: 'reports',
        component: () => import('@/views/reports/ReportsView.vue'),
        meta: {
          title: '报表',
          features: ['概览指标', '订单/收入趋势', '会员与权益', 'CSV 导出'],
          permission: 'report.view',
          module: '/reports',
        },
      },
      {
        path: 'reports/attribution',
        name: 'reports-attribution',
        component: () => import('@/views/reports/AttributionView.vue'),
        meta: {
          title: '流量归因',
          features: ['归因汇总', '渠道', '来源分组', '订单下钻', '未归因订单'],
          permission: 'report.view',
          module: '/reports',
        },
      },
      {
        path: 'system',
        component: () => import('@/views/modules/SystemView.vue'),
        meta: {
          title: '系统',
          permission: ['admin.manage', 'role.manage', 'audit.view'],
          module: '/system',
        },
        children: [
          {
            path: 'admins',
            name: 'system-admins',
            component: () => import('@/views/system/AdminsView.vue'),
            meta: { title: '管理员管理', permission: 'admin.manage', module: '/system' },
          },
          {
            path: 'roles',
            name: 'system-roles',
            component: () => import('@/views/system/RolesView.vue'),
            meta: { title: '角色权限', permission: 'role.manage', module: '/system' },
          },
          {
            path: 'audit-logs',
            name: 'system-audit-logs',
            component: () => import('@/views/system/AuditLogsView.vue'),
            meta: { title: '审计日志', permission: 'audit.view', module: '/system' },
          },
        ],
      },
    ],
  },
  {
    path: '/403',
    name: 'forbidden',
    component: () => import('@/views/ForbiddenView.vue'),
    meta: { title: '403 无权限', public: true },
  },
  {
    path: '/404',
    name: 'not-found',
    component: () => import('@/views/NotFoundView.vue'),
    meta: { title: '404 页面不存在', public: true },
  },
  {
    path: '/:pathMatch(.*)*',
    redirect: '/404',
  },
]

const router = createRouter({
  history: createWebHistory('/admin/'),
  routes,
})

router.beforeEach(async (to) => {
  const appStore = useAppStore(pinia)
  appStore.routeStart()
  document.title = to.meta.title ? `${to.meta.title} · 星辰微库` : '星辰微库 · 管理后台'

  const userStore = useUserStore()
  if (to.meta.public) {
    if (to.path === '/login' && userStore.isLoggedIn) {
      return { path: '/dashboard' }
    }
    return true
  }

  if (!userStore.isLoggedIn) {
    const restored = await userStore.restore()
    if (!restored) {
      return { path: '/login', query: { redirect: to.fullPath } }
    }
  }

  if (to.path === '/system') {
    const preferred = [
      { path: '/system/admins', permission: 'admin.manage' },
      { path: '/system/roles', permission: 'role.manage' },
      { path: '/system/audit-logs', permission: 'audit.view' },
    ].find((item) => userStore.hasPermission(item.permission))
    return preferred ? { path: preferred.path } : { path: '/403' }
  }

  if (to.path === '/members') {
    const preferred = [
      { path: '/members/entitlements', permission: 'entitlement.manage' },
      { path: '/members/plans', permission: 'membership_plan.manage' },
      { path: '/members/settings', permission: 'setting.manage' },
    ].find((item) => userStore.hasPermission(item.permission))
    return preferred ? { path: preferred.path } : { path: '/403' }
  }

  if (to.path === '/trade') {
    const preferred = [
      { path: '/trade/orders', permission: ['order.view', 'order.manage'] },
      { path: '/trade/reconcile', permission: 'reconcile.manage' },
      { path: '/finance', permission: 'withdraw.approve' },
      { path: '/finance/withdrawals', permission: 'withdraw.approve' },
      { path: '/system/payment-configs', permission: 'setting.payment' },
    ].find((item) => userStore.hasPermission(item.permission))
    return preferred ? { path: preferred.path } : { path: '/403' }
  }

  const required = to.meta.permission
  if (required && !userStore.hasPermission(required)) {
    return { path: '/403' }
  }

  return true
})

router.afterEach((to) => {
  useAppStore(pinia).routeFinish()
  if (to.meta.public || typeof to.meta.title !== 'string' || !to.meta.title) return
  // 导航完成后懒加载组件已解析到 record.components.default，可直接取 SFC 编译注入的 __name 用于 keep-alive include
  const record = to.matched[to.matched.length - 1]
  const component = record?.components?.default as { __name?: string } | undefined
  const param = to.params.id ?? to.params.job_id
  const title = param !== undefined ? `${to.meta.title} #${String(param)}` : to.meta.title
  useTabsStore(pinia).addTab({
    path: to.path,
    fullPath: to.fullPath,
    title,
    cacheName: component?.__name,
  })
})

router.onError(() => {
  useAppStore(pinia).routeFinish()
})

export default router
