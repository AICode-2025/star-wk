import 'vue-router'

export {}

declare module 'vue-router' {
  interface RouteMeta {
    title?: string
    /** 无需登录即可访问（登录页、403/404） */
    public?: boolean
    /** 模块占位页展示的功能清单 */
    features?: string[]
    /** 访问所需权限码（任一满足即可） */
    permission?: string | string[]
    /** 侧边栏高亮对应的一级模块路径（子页面使用） */
    module?: string
    /** 内容创作（BullFlow 迁移）占位页元数据 */
    contentKey?: string
    contentGroup?: string
    contentGroupLabel?: string
    complexity?: 'S' | 'M' | 'L'
    batch?: number
    reactPath?: string
    pageStatus?: string
    apiSummary?: string
  }
}
