import { contentGroups, contentPages } from './contentRoutes'

/** 二级菜单项（路径对应 router/index.ts 中已注册的真实页面） */
export interface AdminSubMenu {
  path: string
  title: string
  /** 访问所需权限码（任一满足即可；依据 contracts/admin.yaml PermissionCode） */
  permission?: string | string[]
  features?: string[]
}

export interface AdminModule {
  /** 一级菜单落点路径，同时作为路由 meta.module 与折叠态跳转目标 */
  path: string
  name: string
  /** 一级菜单名称统一四字 */
  title: string
  /** 侧边栏图标键，映射见 layouts/MainLayout.vue */
  icon: string
  /** 一级菜单展示用权限（任一满足；实际显隐按 children 计算） */
  permission?: string | string[]
  /** 菜单搜索关键词 */
  features: string[]
  /** 规划中占位：仅展示不可点击，不注册路由、不伪造页面 */
  disabled?: boolean
  /** 二级菜单；无 children 时点击直接进入 path */
  children?: AdminSubMenu[]
}

/**
 * 10 个一级菜单：
 * 工作台 / 素材中心 / 资讯中心 / 内容创作 / 会员中心 / 交易结算 / 发布渠道 / 合规巡检 / 数据报表 / 系统设置
 * 仅映射现有真实页面；内容创作为 BullFlow 迁移占位（各分组标注批次与待迁移状态）。
 */
export const adminModules: AdminModule[] = [
  {
    path: '/dashboard',
    name: 'dashboard',
    title: '工作台',
    icon: 'Odometer',
    features: ['今日数据', '待发布', '导入失败', '链接失效', '支付差异'],
  },
  {
    path: '/resources',
    name: 'resources',
    title: '素材中心',
    icon: 'Files',
    permission: ['resource.view', 'resource.edit', 'resource.import', 'integration.manage'],
    features: ['资源列表', '创建/编辑', '批量操作', '分类标签', '上下架', '导入与转换', '导入任务', 'CSV/ZIP 导入', '得到大脑只读导入', '失败重试'],
    children: [
      { path: '/resources', title: '资源列表', permission: 'resource.view' },
      {
        path: '/import-convert',
        title: '导入与转换',
        permission: ['resource.import', 'resource.edit', 'integration.manage'],
        features: ['文件导入', 'CSV/ZIP 导入', '得到大脑只读导入', '导入任务', '失败重试', '取消任务', '上传签名', '配额只读'],
      },
      {
        path: '/categories',
        title: '素材分类',
        permission: 'resource.view',
        features: ['分类管理', '分类树', '小程序可见'],
      },
      {
        path: '/tags',
        title: '素材标签',
        permission: 'resource.view',
        features: ['标签管理', '标签词典', '小程序可见'],
      },
    ],
  },
  {
    path: '/articles',
    name: 'articles',
    title: '资讯中心',
    icon: 'Document',
    permission: [
      'article.view',
      'article.edit',
      'article.publish',
      'topic.view',
      'content.documents.view',
      'content.slices.view',
      'content.generations.view',
      'content.distributions.view',
    ],
    features: [
      '资讯列表',
      '资讯创作',
      'Markdown 编辑',
      '预览',
      '发布/下线',
      '周报管理',
      '资讯分类',
      '资讯标签',
      '专题合集',
      '内容文档',
      '切片检索',
      '生成任务',
      '分发记录',
    ],
    children: [
      {
        path: '/articles',
        title: '资讯列表',
        permission: 'article.view',
        features: ['资讯创作', 'Markdown 编辑', '预览', '发布/下线'],
      },
      {
        path: '/weeklies',
        title: '周报管理',
        permission: 'article.view',
        features: ['周报列表', '期号/周期', 'Markdown 编辑', '发布/下线'],
      },
      {
        path: '/article-categories',
        title: '资讯分类',
        permission: 'article.view',
        features: ['资讯分类', '栏目', '小程序可见'],
      },
      {
        path: '/article-tags',
        title: '资讯标签',
        permission: 'article.view',
        features: ['资讯标签', '标签词典', '小程序可见'],
      },
      {
        path: '/topics',
        title: '专题合集',
        permission: 'topic.view',
        features: ['专题合集', '条目编排', '发布/下线', '小程序可见'],
      },
      {
        path: '/content/documents',
        title: '内容文档',
        permission: 'content.documents.view',
        features: ['内容文档', '得到大脑导入', 'PDF/Word 上传', '触发切片', '批量切片', '切片状态'],
      },
      {
        path: '/content/slices',
        title: '切片检索',
        permission: 'content.slices.view',
        features: ['切片检索', '关键词', '文档过滤', '切片详情', '转资讯草稿'],
      },
      {
        path: '/content/generations',
        title: '生成任务',
        permission: ['content.generations.view', 'content.distributions.view'],
        features: ['发起生成', '生成结果', '引用出处', '审核通过/驳回', '分发记录'],
      },
    ],
  },
  {
    path: '/content-creation',
    name: 'content-creation',
    title: '内容创作',
    icon: 'Grid',
    permission: contentGroups.map((group) => group.permission),
    features: [
      ...contentGroups.map((group) => group.label),
      ...contentPages.map((page) => page.title),
      'BullFlow',
      '知识库',
      '文档',
      '媒体',
      '对话',
      '生成',
      '国内分发',
      '数据复盘',
    ],
    children: contentGroups.map((group) => {
      const done = group.pages.filter((page) => page.status === '已迁移').length
      const statusLabel =
        done === 0
          ? '待迁移'
          : done === group.pages.length
            ? '已迁移'
            : `已迁移 ${done}/${group.pages.length}`
      return {
        path: group.pages[0]?.routePath ?? '/content-creation',
        title: `${group.label}（${group.batchLabel} · ${statusLabel}）`,
        permission: group.permission,
        features: [group.key, ...group.pages.map((page) => page.title)],
      }
    }),
  },
  {
    path: '/members',
    name: 'members',
    title: '会员中心',
    icon: 'User',
    permission: ['entitlement.manage', 'membership_plan.manage', 'setting.manage'],
    features: ['权益管理', 'VIP 套餐', '会员设置', '单篇授予', '补发'],
    children: [
      { path: '/members/entitlements', title: '权益管理', permission: 'entitlement.manage' },
      { path: '/members/plans', title: 'VIP 套餐', permission: 'membership_plan.manage' },
      { path: '/members/settings', title: '会员设置', permission: 'setting.manage' },
    ],
  },
  {
    path: '/trade',
    name: 'trade',
    title: '交易结算',
    icon: 'ShoppingCart',
    permission: ['order.view', 'order.manage', 'reconcile.manage', 'withdraw.approve', 'setting.payment'],
    features: ['订单管理', '支付记录', '退款', '对账差异', '提现审核', '资金结算', '打款', '分润', '支付配置'],
    children: [
      { path: '/trade/orders', title: '订单管理', permission: ['order.view', 'order.manage'] },
      { path: '/trade/reconcile', title: '对账差异', permission: 'reconcile.manage' },
      {
        path: '/finance',
        title: '资金结算',
        permission: 'withdraw.approve',
        features: ['分润', '分润明细', '冲正记录'],
      },
      {
        path: '/finance/withdrawals',
        title: '提现审核',
        permission: 'withdraw.approve',
        features: ['提现申请', '审核通过', '驳回', '打款', '打款流水'],
      },
      {
        path: '/system/payment-configs',
        title: '支付配置',
        permission: 'setting.payment',
        features: ['微信支付', '支付宝', '连通性测试', 'Vault'],
      },
    ],
  },
  {
    path: '/publish',
    name: 'publish',
    title: '发布渠道',
    icon: 'Promotion',
    permission: ['resource.publish', 'article.publish', 'channel.visibility', 'compliance.view', 'compliance.manage', 'compliance.override'],
    features: ['发布任务', '手动勾选端', '可见性', '失败重试', '内容手动发布', '渠道可见性', '小程序不可见', '资源/资讯/周报', '小程序合规', '合规状态', '拦截原因'],
    children: [
      {
        path: '/publish',
        title: '发布任务',
        permission: ['resource.publish', 'article.publish'],
        features: ['发布任务', '内容手动发布', '手动勾选端', '可见性', '失败重试'],
      },
      {
        path: '/channel-visibility',
        title: '渠道可见性',
        permission: 'channel.visibility',
        features: ['渠道可见性', '小程序不可见', 'mp_visible', '资源', '资讯', '周报'],
      },
      {
        path: '/compliance/items',
        title: '小程序合规',
        permission: 'compliance.view',
        features: ['合规状态', '灰区放行', '拦截原因'],
      },
    ],
  },
  {
    path: '/copyright',
    name: 'copyright',
    title: '合规巡检',
    icon: 'Collection',
    permission: [
      'resource.takedown',
      'license.manage',
      'link.manage',
      'compliance.view',
      'compliance.manage',
      'compliance.override',
    ],
    features: [
      '版权投诉',
      '投诉工单',
      '下架/申诉',
      '外链巡检',
      '失败项重试',
      '域名白名单',
      '合规规则',
      '合规扫描',
      '合规状态',
      '重扫',
      '灰区放行',
    ],
    children: [
      {
        path: '/copyright',
        title: '版权投诉',
        permission: ['resource.takedown', 'license.manage'],
        features: ['投诉工单', '下架/申诉'],
      },
      {
        path: '/links',
        title: '外链巡检',
        permission: 'link.manage',
        features: ['巡检任务', '失败项重试', '外链识别'],
      },
      {
        path: '/links/whitelist',
        title: '域名白名单',
        permission: 'link.manage',
        features: ['域名白名单', 'fail-closed', '全量替换', '乐观锁'],
      },
      {
        path: '/netdisk-checks',
        title: '网盘检测',
        permission: 'link.manage',
        features: ['百度网盘', '夸克网盘'],
      },
      {
        path: '/compliance/rules',
        title: '合规规则',
        permission: 'compliance.view',
        features: ['合规规则', '本地规则库', '小程序合规'],
      },
      {
        path: '/compliance/scans',
        title: '合规扫描',
        permission: 'compliance.view',
        features: ['合规扫描', '命中详情', '手动扫描', '重扫'],
      },
      {
        path: '/compliance/items',
        title: '合规状态',
        permission: 'compliance.view',
        features: ['合规状态', '灰区放行', '拦截原因'],
      },
    ],
  },
  {
    path: '/reports',
    name: 'reports',
    title: '数据报表',
    icon: 'DataAnalysis',
    permission: 'report.view',
    features: ['概览指标', '订单/收入趋势', '会员与权益', 'CSV 导出', '流量归因', '来源分组', '未归因订单'],
    children: [
      {
        path: '/reports',
        title: '报表概览',
        permission: 'report.view',
        features: ['概览指标', '订单/收入趋势', '会员与权益', 'CSV 导出'],
      },
      {
        path: '/reports/attribution',
        title: '流量归因',
        permission: 'report.view',
        features: ['归因汇总', '渠道', '来源分组', '订单下钻', '未归因订单'],
      },
    ],
  },
  {
    path: '/system',
    name: 'system',
    title: '系统设置',
    icon: 'Setting',
    permission: ['admin.manage', 'role.manage', 'audit.view'],
    features: ['管理员', '角色权限', '审计日志'],
    children: [
      { path: '/system/admins', title: '管理员', permission: 'admin.manage' },
      { path: '/system/roles', title: '角色权限', permission: 'role.manage' },
      { path: '/system/audit-logs', title: '审计日志', permission: 'audit.view' },
    ],
  },
]
