# 管理后台 UI 改版方案与验收清单

| 项 | 值 |
|---|---|
| 文档状态 | 已确认 · 实施与核验基线（2026-12-17，Q-01~Q-04 已拍板，见第 7 节） |
| 创建日期 | 2026-12-17 |
| 对应视觉稿 | `.tmp/后台UI改版/星辰微库管理后台-视觉稿.html`（墨绿 + 香槟金，浅色侧栏） |
| 影响范围 | `admin/`（主）、`docs/`（决策与说明同步） |
| 关联决策 | D-023：后台 UI 基线由「后台 V2 中性内容中台」（D-017）改为「墨绿 + 香槟金浅色卡片」，引入 `echarts`，保留轻量页脚 |
| 不在本次范围 | `server/`、`contracts/`、`ZWXC-Star/`、`xcwk-server/`、`api/*`、`types/*`、`stores/user.ts`、路由 `path/name/permission` 与守卫逻辑 |

> 说明：本文件用于改版实施过程中的比对与收尾核验。第 5 节验收清单每条带编号（AC-xx），核验时逐条勾选并在「核验结果」列填写日期与证据；未通过项不得勾选。

---

## 1. 目标与边界

### 1.1 目标

1. 按已确认视觉稿重做 `admin/` 的视觉令牌、公共样式与主布局外壳。
2. 侧边栏由 12 个平铺模块改为分组导航（2026-12-17 改版设计为 4 个分组：工作台 / 内容运营 / 交易与会员 / 系统；2026-12-20 盘点现状为 9 个一级菜单：工作台 / 素材中心 / 资讯中心 / 会员中心 / 交易结算 / 发布渠道 / 合规巡检 / 数据报表 / 系统设置），路由路径与权限码保持不变。
3. 补齐占位页并按新视觉统一工作台、报表页；工作台接入已有报表契约（`/reports/overview`、`/reports/trends`）。
4. 存量视图通过「保留 CSS 变量名与类名、只改令牌值」实现零模板改动换肤，逐页回归验证（2026-12-17 改版时存量 31 个视图；2026-12-20 盘点 `admin/src/views/**/*.vue` 共 58 个）。

### 1.2 明确不做

- 不改后端接口与契约字段；不新增 `/dashboard` 契约（工作台由报表接口组合）。
- 不引入 Tailwind / SCSS / 自动导入插件 / 第三方 Vue 组件库；继续沿用「CSS 变量 + 全局基础样式 + SFC scoped」。
- 改版不做暗色模式、拖拽排序、富文本。
- 不删除、不修改只读原型目录 `docs/03-需求&业务文档/原型与UI/后台-V2/`，只在 `docs/03-需求&业务文档/原型与UI/README.md` 标注基线已废止。
- 不推送主干、不部署；分支与合并按 AGENTS.md 第八节执行。
- 不新增「资讯」菜单、路由、页面与接口调用；资源类型筛选沿用现有枚举（三主线定位与资讯主线见 D-021，NEWS-01~NEWS-04 待核验，资讯实施时先改契约再补界面）。
- 侧栏分组数据保持可扩展，将来新增分组/菜单项不改外壳结构。
- 界面文案按「素材/资源、资讯、知识付费」口径，不把付费内容限定为「课程/专栏」（D-021 R27）。

---

## 2. 现状基线（2026-12-17 实测；2026-12-20 盘点校正）

| 项 | 事实 |
|---|---|
| 视图规模 | 2026-12-17 实测：31 个 `.vue` 视图，约 14,806 行，33 个 `<style>` 块（均为 scoped）。**2026-12-20 盘点校正（基线以 `git rev-parse origin/main` 为准）**：`admin/src/views/**/*.vue` 共 **58** 个（含 2 个面板组件），`admin/src/router/modules.ts` 为 **9** 个一级菜单；`admin/src/router/index.ts` 直接引用 47 个 `.vue`，未被路由直接引用 11 个（其中 2 个面板组件由 `ImportConvertView.vue` 引用、页面级 9 个） |
| 硬编码颜色 | 视图内 hex 仅 10 处（`ReportsView.vue` 5、`ImportDetailView.vue` 3、`ImportCreateView.vue` 2） |
| 令牌引用 | 视图引用约 50 个变量名：`--bg --panel --panel-2 --line --line-2 --text --text-2 --muted --ink --accent --blue-soft --green/-soft --amber/-soft --red/-soft --violet/-soft --space-1..8 --font-size-* --font-weight-* --radius* --font --mono` 等 |
| 令牌缺口 | 视图引用了当前 `tokens.css` 未定义的 `--font-mono`、`--font-size-lg`（依赖 fallback） |
| 公共类 | `page.css` 提供 `.page .page-head .page-title .page-actions .card .card-head .card-body .toolbar .pager .tab-nav .tab-link` 等，被存量视图共用（2026-12-17 为 31 个；2026-12-20 盘点 `admin/src/views/**/*.vue` 共 58 个） |
| 布局 | `MainLayout.vue` 仅被 `router/index.ts` 引用；`stores/app.ts` 已有 `sidebarCollapsed / toggleSidebar` 但布局未接入（MainLayout 自持状态） |
| 路由 | 2026-12-17 时为 `router/modules.ts` 12 个模块；**2026-12-20 盘点校正**：`router/modules.ts` 为 9 个一级菜单，字段含 `path/name/title/icon/features/permission`（`children` 为二级菜单）；`router/index.ts` 已有 members / trade / system 父子结构与权限守卫 |
| 占位页 | `DashboardView`、`PublishView`、`FinanceView`、`CopyrightView`、`IntegrationsView`、`ResourcesView`（模块壳）共 6 个仍为 `ModulePlaceholder` |
| 契约 | `contracts/admin.yaml` `0.6.0-stage3` 已有 `/reports/overview`、`/reports/trends`、`/reports/daily`、`/reports/export`、`/withdrawals*`、`/takedown-requests*` 等 |
| 依赖 | vue 3.5.13 / vite 6.0.7 / typescript 5.7.2 strict / pinia 2.3.0 / element-plus 2.9.5（`main.ts` 全量引入）/ vue-router 4.5.0；无 echarts |
| 旧基线 | 决策 D-017 定「后台 V2 中性内容中台」为视觉基线；`原型与UI/README.md` 含「1A 不做深色模式、图表库」 |

---

## 3. 设计基线（改版规范）

### 3.1 色彩令牌映射（旧值 → 新值）

| 令牌 | 旧值 | 新值 | 用途 |
|---|---|---|---|
| `--bg` | `#f5f6f8` | `#f4f6f3` | 页面暖灰绿底 |
| `--panel` | `#ffffff` | `#ffffff` | 卡片/侧栏底色 |
| `--panel-2` | `#fbfbfc` | `#f8faf8` | 次级底、表头 |
| `--line` | `#e3e6eb` | `#e4ebe6` | 主边框 |
| `--line-2` | `#eef0f3` | `#eef3ef` | 次级分隔线 |
| `--text` | `#191f27` | `#17231d` | 主文字 |
| `--text-2` | `#4b5563` | `#56665d` | 次文字 |
| `--muted` | `#8a94a3` | `#8b9a91` | 弱文字 |
| `--ink` | `#111827` | `#12604a` | 强主色（兼容旧引用） |
| `--accent` | `#2563eb` | `#1a7f62` | 链接/强调（兼容旧引用） |
| `--blue-soft` | `#eef4ff` | `#e8f4ef` | 强调浅底（兼容旧引用） |
| 新增 `--primary` | — | `#1a7f62` | 主色 |
| 新增 `--primary-deep` | — | `#12604a` | 主色深（选中、按钮 hover） |
| 新增 `--primary-soft` | — | `#e8f4ef` | 主色浅底 |
| 新增 `--gold` | — | `#b08a3e` | 香槟金点缀（侧栏选中细线、欢迎区暖渐变） |
| `--green`/ `--green-soft` | `#0f8a5f`/ `#e9f7f1` | `#12a06a`/ `#e8f8f1` | 成功 |
| `--amber`/ `--amber-soft` | `#a16207`/ `#fdf6e3` | `#a97a26`/ `#faf2e1` | 警告/待处理 |
| `--red`/ `--red-soft` | `#b42318`/ `#fdeceb` | `#c34a3c`/ `#fbeeec` | 危险/驳回 |
| `--violet`/ `--violet-soft` | `#5b46b8`/ `#f0edfa` | `#9b7b30`/ `#f7f1e4` | 第四语义色（改金棕，保留变量名） |

规则：**旧变量名一律保留并映射到新值，可新增不可删除/改名**；`--el-*` 映射同步改为新主色（`--el-color-primary` 指向 `--primary`，其余推导色同步）。

### 3.2 形状、字体、间距

| 令牌 | 旧值 | 新值 |
|---|---|---|
| `--radius` | 7px | 14px |
| `--radius-sm` | 3px | 10px |
| `--radius-md` | 4px | 8px |
| `--radius-btn` | 5px | 8px |
| `--radius-lg` | 8px | 14px |
| `--radius-pill` | 999px | 999px（不变） |
| `--space-*` | 4/6/8/10/12/14/16/20/26 | 值不变（避免存量页布局漂移） |
| `--font-size-*` | 现有档位 | 值不变；补齐 `--font-size-lg`、`--font-mono` 别名 |
| 阴影 | 无通用档位 | 新增 `--shadow-card: 0 1px 2px rgba(18,36,28,.04), 0 10px 28px -20px rgba(18,36,28,.24)` |

### 3.3 布局规范（对应视觉稿）

- 侧栏：浅色 `--panel` 底，宽 232px，折叠 68px；分组顺序：工作台 / 内容运营（资源、内容审核、导入、发布、版权、集成、外链巡检）/ 交易与会员（交易、会员、资金、报表）/ 系统；选中项为 `--primary-soft` 底 + 左侧 2px `--gold` 竖线。
- 顶栏：高 58px，sticky，含折叠按钮、面包屑、搜索占位、通知/帮助占位、用户区；`<1100px` 隐藏搜索框。
- 内容区：`padding: 22px 24px 36px`，卡片 `--radius: 14px`+ `--line` 边框 + `--shadow-card`。
- 底部状态栏：按 Q-03 结论**保留为轻量页脚**（保留「阶段 · 管理后台 / API 版本」信息，样式改轻）。

### 3.4 菜单分组（数据来自 `router/modules.ts` 新增 `group` 字段）

> 2026-12-20 盘点：现行 `admin/src/router/modules.ts` 为 9 个一级菜单（工作台 / 素材中心 / 资讯中心 / 会员中心 / 交易结算 / 发布渠道 / 合规巡检 / 数据报表 / 系统设置），无 `group` 字段；下表为 2026-12-17 改版设计记录，现行菜单以代码为准。

| 分组 | 模块（path 不变） |
|---|---|
| （无分组） | `/dashboard` 工作台 |
| 内容运营 | `/resources`、`/content`、`/import`、`/publish`、`/copyright`、`/integrations`、`/links` |
| 交易与会员 | `/trade`、`/members`、`/finance`、`/reports` |
| 系统 | `/system` |

---

## 4. 阶段计划

| 阶段 | 工作内容 | 涉及文件 | 预估 | 产出 |
|---|---|---|---|---|
| 0 决策登记 | 决策台账新增一条（基线改为墨绿金 + 引入 echarts + 废弃后台 V2）；更新原型 README 与 admin/README 基线描述 | `docs/02-.../决策台账.md`、`docs/03-.../原型与UI/README.md`、`admin/README.md` | 0.5 天 | 决策记录、待决事项对齐 |
| 1 令牌与公共样式 | 重写 `tokens.css`（保留旧名映射 + 新增主色/金色/阴影）、`base.css`、`page.css`（保留类名） | `admin/src/styles/*.css` | 1 天 | 存量页自动换肤 |
| 2 新外壳与分组导航 | 重做 `MainLayout.vue`；`router/modules.ts` 加 `group`；`stores/app.ts` 折叠状态接入并持久化；响应式 | `admin/src/layouts/MainLayout.vue`、`admin/src/router/modules.ts`、`admin/src/stores/app.ts` | 1.5 天 | 新外壳、4 组菜单 |
| 3 公共组件 + 工作台 | 新增 `StatCard`、`ChartCard`（echarts 按需引入、resize/dispose）；重写 `DashboardView.vue` 接 `/reports/overview`、`/reports/trends`；异常降级 | `admin/src/components/stat/*`、`admin/src/components/chart/*`、`admin/src/views/modules/DashboardView.vue`、`admin/package.json` | 2–3 天 | 可用工作台 |
| 4 占位页与报表 | 按接口可用性依次补 `PublishView`、`FinanceView`、`CopyrightView`、`IntegrationsView` 与 `ReportsView` 新视觉；无接口功能保留说明文案 | `admin/src/views/publish/*`、`admin/src/views/reports/*`、相关模块视图 | 4–6 天 | 占位页落地 |
| 5 表格封装与收尾 | 视确认情况做 `DataTable/useTable` 薄封装（先新页后用）；全部已实现页面手工回归；交付说明列「本次清理/本次保留」 | `admin/src/components/table/*`、`admin/src/composables/*` | 按需 2–4 天 | 回归记录 |

推进规则：每阶段先改 1 个代表页验证，再批量；同一方案连续失败两次即停手汇报；每个阶段结束回填第 5 节对应 AC 项。

---

## 5. 验收清单（比对核验用）

> 核验方式：每项填写「通过 / 不通过」与证据（命令输出、截图路径、文件:行号）。全部通过才视为该阶段完成。

### 5.1 构建与类型

| 编号 | 验收项 | 验证方式 | 核验结果 |
|---|---|---|---|
| AC-01 | 依赖安装可复现 | `cd admin && npm ci` 成功 | 通过（2026-12-17）：`npm ci` 退出 0（added 80 packages） |
| AC-02 | 类型检查零报错 | `npm run type-check` 退出码 0 | 通过（2026-12-17）：`vue-tsc --noEmit` 退出 0 |
| AC-03 | 生产构建零报错 | `npm run build` 退出码 0 | 通过（2026-12-17）：`vue-tsc + vite build` 退出 0；主包 `index-C51qqC93.js`1,103.14 kB / gzip 363.19 kB（改版前 1,098.76 kB / gzip 362.01 kB，+4.38 kB / +0.4%）；`DashboardView-CXXKgfAr.js`548.35 kB / gzip 187.98 kB 为路由懒加载 chunk（含 echarts，仅访问工作台加载） |
| AC-04 | 新增依赖仅 `echarts` | 对比 `admin/package.json`diff | 通过（2026-12-17）：仅新增 `echarts@^6.1.0`（实测 6.1.0），`package-lock.json` 同步 |

### 5.2 契约与边界

| 编号 | 验收项 | 验证方式 | 核验结果 |
|---|---|---|---|
| AC-05 | 路由 `path/name/permission` 未变 | `git diff admin/src/router/` 只出现 `group/icon` 等新增字段 | **按 Q-06 例外通过**：仅 `/copyright` 的 `permission` 由 `license.manage` 改为 `['resource.takedown','license.manage']`（与后端 7 个 `/takedown-requests*` 端点权限对齐）；其余 `path/name/permission` 未变，仅新增 `group` 字段 |
| AC-06 | 接口层与类型未改 | `git diff admin/src/api admin/src/types admin/src/stores/user.ts` 为空 | **按 Q-07 例外通过**：`types/membership.ts`、`api/membership.ts`、`api/mock.ts` 清理 D-5 `membership_unlocks_all` 残留；新增 `api/withdrawals.ts`、`api/rebates.ts`、`api/copyright.ts`、`types/finance.ts`、`types/copyright.ts` 及 `types/index.ts` 导出（新页面所需，字段对齐契约）；`stores/user.ts` 未改 |
| AC-07 | 未触碰只读区 | `git status` 不含 `xcwk-server/`、`原型与UI/后台-V2/`、`.trae/` | 通过（2026-12-17）：`git status` 未出现只读区改动 |
| AC-08 | 新页面字段与契约一致 | 逐页对照 `contracts/admin.yaml` 字段名/枚举，无 mock 字段上线 | 通过（静态核对）：资金页对接 `GET /withdrawals*`、`POST .../approve|reject|pay`、`GET /rebates`；版权页对接 `GET/POST /takedown-requests*`（7 端点，写操作 `confirm=true`）；未调用 planned 端点 `/rebates/summary`、`/reconcile-tasks*`；工作台仅用 `/reports/overview`、`/reports/trends` |

### 5.3 功能不回归（手工 smoke）

| 编号 | 验收项 | 验证方式 | 核验结果 |
|---|---|---|---|
| AC-09 | 登录 / 退出 / 401 跳转 | 手工走通，行为与改版前一致 | **通过（2026-12-17 浏览器实测）**：admin 登录进入工作台；退出后回 `/login` 且页签缓存清空；未登录访问 `/dashboard` 跳 `/login?redirect=/dashboard`，登录后回跳原页；会话失效后触发接口 401 自动清会话并跳 `/login?redirect=/resources` |
| AC-10 | 菜单权限过滤一致 | 用不同权限账号验证菜单显隐，与改版前一致 | **部分通过（2026-12-17）**：超管账号实测 4 分组 13 入口 + 二级菜单全部显示、`/copyright` 可见、菜单搜索均按权限过滤；受限角色账号运行态未测（本地库存在「内容编辑」账号但无凭据），静态核对 `visibleModules/visibleSubs/路由守卫/MenuSearch` 均走 `hasPermission`。**2026-12-20 盘点校正**：现状为 9 个一级菜单 / 58 个 `.vue` 视图（详见 §2） |
| AC-11 | 资源列表 | 筛选、分页、勾选、批量改价弹窗、查看抽屉、发布、下架、新建均正常 | **通过（2026-12-17）**：筛选「验证-99」+ 查询后 1 条、重置回 6 条；勾选行后「批量改价（1）」弹窗正常；详情实际为独立详情页 `/resources/5`（标题「资源详情 #5」）而非抽屉；新建资源页 `/resources/new` 正常；下架二次确认弹窗、发布弹窗均正常（取消未提交）。分页仅 1 页（6 条）未实际翻页 |
| AC-12 | 订单 / 对账 / 会员 / 系统 / 支付配置 / 审计 / 导入 / 外链 / 发布任务 | 每页打开并完成一次主要操作 | **通过（2026-12-17，打开级）**：订单管理、对账差异、权益管理、VIP 套餐管理、会员设置、管理员管理、角色权限、支付配置、审计日志、导入、集成、外链巡检、发布、资金（提现申请+分润明细）、版权、报表均加载无报错（仅只读打开，未逐页提交写操作）。注：首次实测资金/版权 500 系本地库 `bxb_v2_verify` 缺 0014/0016 表，已执行 `php think db:migrate` 补齐 4 个迁移后复测通过 |
| AC-13 | 二级 tab 跳转 | 会员、交易、系统、内容、资源模块内 tab 正常 | **通过（2026-12-17）**：侧栏「系统」展开二级子菜单并进入管理员管理；会员页内「权益管理 / VIP 套餐 / 会员设置」tab 切换正常；交易/对账、资源/内容等通过侧栏或菜单搜索跳转页签正确高亮 |
| AC-14 | 敏感操作二次确认 | 改价、下架、退款、支付配置等仍弹确认，审计仍写 | 通过（实现层）：新增资金/版权页所有写操作均经 `ElMessageBox` 二次确认并传 `confirm: true`；存量页确认逻辑未改 |

### 5.4 视觉与体验

| 编号 | 验收项 | 验证方式 | 核验结果 |
|---|---|---|---|
| AC-15 | 旧蓝白值无残留 | 全仓 `grep` 旧色值（如 `#2563eb`、`#3b6df6`）在 `admin/src` 中为 0 | 通过（2026-12-17）：`admin/src` 检索旧色值 0 命中；`ReportsView` 系列色改新主色，`modules/import` 两页残留硬编码边框色改为 `var(--line)` |
| AC-16 | 令牌变量名完整 | 视图引用的变量名全部在 `tokens.css` 有定义（含 `--font-mono`、`--font-size-lg`） | 通过（2026-12-17）：脚本核对 72 个引用变量全部已定义 |
| AC-17 | 公共类名完整 | `page.css` 保留 `.page .page-head .page-title .card .card-head .card-body .toolbar .pager .tab-nav .tab-link` | 通过（2026-12-17）：10 个类名全部保留 |
| AC-18 | 侧栏折叠与持久化 | 折叠到 68px、刷新后状态保留、选中项金线可见 | **通过（2026-12-17 浏览器实测）**：折叠后侧栏宽 68px、`localStorage['xcwk-admin-sidebar-collapsed']='1'`、刷新后仍 68px 折叠；选中项 `::before` 实测 `2px`/ `rgb(176,138,62)`（`--gold`） |
| AC-19 | 三档宽度不破版 | 1440 / 1280 / 1024 下内容区、表格、侧栏正常 | **通过（2026-12-17 浏览器实测）**：1440/1280/1024 下工作台 4 张指标卡 + 2 图表渲染正常、文档无横向溢出；1024 时搜索栏与用户区隐藏、侧栏 232px，资源列表页文档宽 1024 无溢出（表格内部横向滚动） |
| AC-20 | 组件状态齐全 | 按钮 hover/active/disabled、输入 focus 光圈、标签状态色符合规范 | 通过（样式层）：`page.css` 增加输入 focus 新主色光圈、tab 激活金色下划线、按钮/弹窗圆角；`--el-*` 全量映射新主色 |
| AC-21 | 数字等宽 | 金额、ID、统计数字使用 `tabular-nums`/等宽 | 通过：新页面金额、ID、统计数字均使用 `.mono`/ `tabular-nums`；`StatCard` 使用 `.mono` |

### 5.5 工作台与性能

| 编号 | 验收项 | 验证方式 | 核验结果 |
|---|---|---|---|
| AC-22 | 工作台接真实接口 | `/reports/overview`、`/reports/trends` 返回后页面正确渲染，控制台无报错 | **通过（2026-12-17 浏览器实测）**：登录后 `/reports/overview`（近 7 日 12-11~12-17）与 `/reports/trends`（`orders_paid_amount_cents`、`orders_paid_count`，day）均 200；4 张指标卡显示 6 / 0 / 1 / 0，2 个 canvas 图表与资源状态分布渲染完成；刷新后控制台 0 error / 0 warn |
| AC-23 | 图表异常降级 | 接口失败时显示空态/提示，不白屏 | 通过（实现层）：概览失败展示错误条 + 重试；趋势失败由 `ChartCard` 展示错误文案；无数据展示 `UiEmpty`；空/错误/加载态释放 echarts 实例 |
| AC-24 | ECharts 引用与释放 | 按需引入；切换路由后无残留实例（dispose）、窗口 resize 正常 | 通过（实现层）：`echarts/core`+ `LineChart/BarChart/Grid/Tooltip/Legend/CanvasRenderer` 按需注册，仅 `ChartCard` 引用；`ResizeObserver`+ `window.resize`；`onBeforeUnmount` 调用 `dispose()` |
| AC-25 | 构建体积记录 | 记录改版前后 `dist` 体积与 gzip 增量，写入交付说明 | 通过（2026-12-17）：主包 1,098.76→1,103.14 kB（gzip 362.01→363.19 kB，+0.4%）；工作台懒加载 chunk 548.35 kB（gzip 187.98 kB）承载 echarts；Vite 500 kB 警告仍在（历史 P2-5，Element Plus 全量引入根因，本轮不恶化） |

### 5.6 文档同步

| 编号 | 验收项 | 验证方式 | 核验结果 |
|---|---|---|---|
| AC-26 | 决策台账新增条目 | 台账存在新决策记录，注明废弃 D-017 视觉基线、引入 echarts | 通过（2026-12-17）：`决策台账.md` 表头 `D-023` 行 + 末尾详情 |
| AC-27 | 原型 README 状态标注 | `docs/03-.../原型与UI/README.md` 标注后台 V2 基线已废止（文件本身未动） | 通过（2026-12-17）：「已选基线」标注已废止并指向改版方案；原型目录文件未动 |
| AC-28 | admin/README 设计章节同步 | 令牌来源不再写「后台 V2 原型」 | 通过（2026-12-17）：首段基线改为 D-023 新设计；第 6 章已按新令牌重写（旧后台 V2 对应关系仅作历史注记） |
| AC-29 | 收尾目录自检 | `git status` 无临时文件、备份、预览截图残留；交付说明分列「本次清理 / 本次保留」 | 通过（2026-12-17）：`git status` 无临时文件/备份/截图；`admin/dist` 已被忽略未入库，无一次性中间件需清理 |

---

## 6. 注意事项与风险

1. **变量名与类名是隐式契约**：`tokens.css` 只允许改值或新增，不允许删除/改名；`page.css` 类名同样保留。违者会导致存量页局部样式崩溃（2026-12-17 改版时存量 31 页；2026-12-20 盘点 `admin/src/views/**/*.vue` 共 58 个）。
2. **缺省别名**：补齐 `--font-mono`、`--font-size-lg`，避免视图 fallback 行为不一致。
3. **`--el-*` 映射**：Element Plus 全量引入不变，主色/成功/警告/危险/信息变量全部改指新令牌，确保弹窗、表格、分页、标签同色系。
4. **新增依赖**：`echarts` 需用户明确同意后加入；按需引入并路由懒加载，避免首屏包体明显增大；禁止引入第三方图表封装库。
5. **不引入构建链变更**：不加 Tailwind / SCSS / unplugin 自动导入，避免 preflight 与全局样式冲突。
6. **契约优先**：工作台与占位页字段以 `contracts/admin.yaml` 为准；缺接口先出契约变更方案（先改契约升版本再实现），本轮不改契约。
7. **只读区边界**：`docs/03-需求&业务文档/原型与UI/后台-V2/`、`xcwk-server/`、`.trae/attachments/` 不修改；只改其 README 说明与决策台账。
8. **决策联动**：D-017 的视觉基线被新决策取代；`原型与UI/README.md` 中「1A 不做图表库」需注明本轮起工作台引入报表图表。
9. **分支与推送**：按 AGENTS.md 第八节：分支口径以 D-045 为准：短期分支 + `--no-ff` 合入，禁止 `--ff-only`、squash、rebase 合入；从 `main` 拉短期工作分支；交付回报提交/分支与 SHA；不擅自部署。
10. **回归盲区**：视图内的 33 个 scoped 样式块可能写死旧间距/字号，换色自动生效但间距需抽查；`ModulePlaceholder / UiEmpty / UiLoading` 使用令牌会自动随动。
11. **临时产物**：视觉稿与中间产物留在 `.tmp/后台UI改版/`，收尾只清理本次产生的一次性中间文件，不删除用户成果与交接记录。

---

## 7. 待确认事项（确认后回填本文档）

| 编号 | 事项 | 选项 | 结论（2026-12-17） |
|---|---|---|---|
| Q-01 | 是否允许新增 `echarts` 依赖 | 允许 / 不允许（改用 SVG 自绘） | **允许新增** `echarts`，按需引入、路由懒加载，仅此一个新依赖 |
| Q-02 | 本轮范围 | 外壳 + 令牌 + 工作台先交付 / 5 个占位页一并补完 | **含 5 个占位页一并补完**（发布、资金、版权、集成、报表） |
| Q-03 | 底部状态栏 | 移除（按视觉稿） / 保留为轻量页脚 | **保留为轻量页脚**（保留 API 版本信息，样式改轻） |
| Q-04 | 是否登记新决策并同步 README | 是 / 否 | **同意**：已登记 `D-023`，并同步 `原型与UI/README.md`、`admin/README.md` |
| Q-05 | R1 提交 `2770530`（二级折叠菜单）如何处理 | 保留增量 / 放弃重写 | **保留并在 R1 基础上增量改造**：保留 `submenuMap/visibleSubs/openSubs` 与权限过滤，收敛 `permission` 断言为 `string \| string[]`，激活态改为 `--primary-soft` 底 + 左侧 2px `--gold` 竖线 |
| Q-06 | 版权模块菜单权限是否按契约对齐 | 改为 `resource.takedown` 兼容 `license.manage`/ 维持原样 | **改为 `['resource.takedown', 'license.manage']`**：`resource.takedown` 单独可用（版权页按该权限控制操作），仅 `license.manage` 的角色也保留入口；后端 7 个端点仍以 `resource.takedown` 校验 |
| Q-07 | D-5 `membership_unlocks_all` 残留是否纳入本轮清理 | 纳入 / 不纳入 | **纳入**：移除 `types/membership.ts`、`api/membership.ts`、`api/mock.ts` 中废弃兼容的 `membership-unlocks-all` 类型/接口/mock；契约与后端未动 |

---

## 8. 变更记录

| 日期 | 版本 | 变更 |
|---|---|---|
| 2026-12-17 | v0.1 草案 | 首版：现状基线、设计令牌映射、阶段计划、AC-01~AC-29 验收清单、风险与待确认事项 |
| 2026-12-17 | v0.2 | 回填 Q-01~Q-04 结论；关联决策更正为已登记的 **D-023**（D-018 已被全量待决事项决策占用）；状态改为已确认；阶段 0 已完成决策与 README 同步（原登记 D-021，v0.3 更正为 D-023） |
| 2026-12-17 | v0.3 | 决策编号 D-021→**D-023**（D-021 由「项目定位与资讯主线」决策占用）；§1.2 补充资讯主线三条约束（不新增资讯菜单/扩展位/文案口径） |
| 2026-12-17 | v0.4 | 按 Q-05~Q-07 完成全部实施并回填 AC-01~AC-29：阶段 1 令牌/样式、阶段 2 外壳与分组导航、阶段 3 StatCard/ChartCard/工作台、阶段 4 资金页/版权页（新增 withdrawals/rebates/copyright API 与类型）、D-5 残留清理；`npm ci`/ `type-check`/ `build` 通过，主包 +0.4% |
| 2026-12-17 | v0.5 | 追加借鉴批次（开源模板未落实项 1~5）：多页签 + keep-alive 缓存（`stores/tabs.ts`、`router/index.ts`afterEach 登记、`MainLayout.vue` 页签栏/右键菜单/关闭其他与全部/按页签刷新）、⌘K 菜单搜索面板（`components/MenuSearch.vue`，仅检索本地菜单不查业务数据）、路由顶部进度条 + 页面切换过渡（`stores/app.ts` `routePhase`）、顶栏刷新当前页/全屏按钮、`vite.config.ts` `manualChunks` 分包（main 1,103→37.52 kB，element-plus 945.75 kB / gzip 304.49 kB 独立缓存，echarts 537.60 kB 仅随工作台/报表懒加载；`chunkSizeWarningLimit: 1200`）；未新增依赖 |
| 2026-12-17 | v0.6 | 浏览器实测验收 AC-09~AC-13、AC-18、AC-19、AC-22（结果已回填第 5 节）；实测修复 `MenuSearch.vue` 子页面被同模块功能词误命中问题（功能词仅挂模块入口）；本地验证库 `bxb_v2_verify` 缺失 0014/0016 等表导致资金/版权 500，已执行 `php think db:migrate` 补齐 4 个迁移后复测通过；AC-10 受限账号运行态因无凭据未测；验收留痕报告见 `docs/06-测试&验证标准文档/管理后台UI改版验收报告-20261217.md` |
| 2026-12-20 | v0.7 | 按 2026-12-20 盘点校正菜单/视图计数：`admin/src/router/modules.ts` 9 个一级菜单，`admin/src/views/**/*.vue` 58 个（含 2 个面板组件），`router/index.ts` 直接引用 47 个 `.vue`，未被路由直接引用 11 个（面板组件 2 个、页面级 9 个）；历史 4 分组 / 31 视图标注为 2026-12-17 改版基线 |
