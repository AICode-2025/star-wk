# 交接：C 端 UI 落地（配色层 + 签到/详情结构）

> 边界：仅改 `ZWXC-Star/` 内 C 端 UI；后端 / admin / 契约 / 数据库 / 迁移种子一律未动。
> 批准基准原型：`.tmp/c-end-ui-review-20261219/version-multi-theme.html`（mock 数据不进生产）。

## 已落地

### 配色偏好层
- `platform/palette.ts`（新）：`green/red/blue`，默认 green，存储键 `zwxc_palette`；`initPalette/getPalette/setPalette/usePalette`。
- `common/styles/theme-tokens.css`（311–417）：红/蓝各分 light/dark 覆盖 `--c-primary(-deep/-soft/-line)`、member、hero，并同步 `--v3-*`、`--color-*`；green 沿用默认。
- `App.uvue`：`initThemeMode()` 后 `initPalette()`（18–20 行）。
- 「我的」`pages/mine/index.uvue`：菜单「切换配色」+ 三选项弹层（当前项打勾）+ `paletteClass` 挂载 + `.pal-*` 样式。
- 根节点挂 `themeClass + paletteClass`：首页、素材、资讯列表、详情；详情页顺带补齐既有缺失的 `useThemeMode`。

### 签到页 `pages/sign/index.uvue`
- 接入 `useThemeMode/usePalette`，根类绑定 `themeClass + paletteClass`；高亮/按钮/顶部背景兜底色由硬编码 `#1a7f62` 改为令牌变量（`var(--color-brand)`），配色切换可跟随。
- 顶部状态卡：签到状态圆（已签到/签到、明天再来/今日可签到）+ 累计积分 / 今日累计双统计（真实口径）。
- 任务 / 记录 切换 Tab（`switchShow`）；保留真实任务（签到、开通会员、邀请、解锁素材、创作奖励）与积分记录列表、loadmore、空态。
- 规则折叠（积分规则 / 隐私说明，纯前端 `openRules` 本地状态）；底部隐私说明脚注。当前模板未保留静态广告占位块。
- 删除已无引用的 `recordBtnBg/recordBtnStyle/cRecordBtnText` 死代码。

### 详情页 `pages/article/detail.uvue`
- 保留既有返回栏 / kicker / 标题 / 日期 / 期号 / 标签 / 封面 / 摘要 / rich-text 正文与真实接口。
- 正文收尾：「完」标记 + 合规免责文案。
- 合规免责文案；当前模板未保留静态广告占位块与外链工具位。
- 「下一篇」：同类型真实列表（资讯 `listArticles` / 周报 `listWeeklies`）取排除当前篇的首条，失败静默；点击按类型带 `id`（周报 `&type=weekly`）跳转。

### 素材页与共享卡片（本轮新增）
- 共享卡片 `components/v3-resource-card/v3-resource-card.uvue`：重构为左 64px 类型缩略位（渐变占位，复用 `--c-seal-*`）+ 右信息层级（标题 / 权益标签 / 摘要 / meta：类型·子类·format·日期·外链标记）。**首页 `pages/index` 与素材页同步生效同一套卡片**；`index` prop 保留兼容但不再渲染序号。
- 素材页 `pages/sucai/index.uvue`：一级分类 4 列宫格（含全部）；类型/排序收进收起态筛选条（`typeExpanded`），类型 pill 点击展开 chips；二级分类 chips 保留；结果计数行 + 「最新更新」分区标题。真实接口 `listResources/getCategoryTree` 与两级分类逻辑不变；当前模板未保留静态广告占位块。
- 样式规避：未用 CSS `gap`（项目旧代码未采用），间距走 `margin`；缩略配色复用既有印章令牌，未新增令牌。

## 自检结果

- `npm run typecheck`（tsc --noEmit）：仅 1 处**既有**报错 `common/env.ts(76,22)`（`ENV: 'prod'` 与 `'dev'` 比较 TS2367），与本次改动无关，未顺手改。
- 未跑：web / mp-weixin / app 三端编译（沙箱无 HBuilderX）；需本机 HBuilderX 或 CI 复核。
- `git status` 改动全部在 `ZWXC-Star/`；`manifest.json` 仅换行符元数据差异，无内容改动。

## 占位元素（UI 已落地，后端字段待其他 AGENT 补）

> 下列元素前端结构已就位，取值先用本地默认占位；后端补字段后只需替换对应 ref/取值点，不改 UI 骨架。

### 签到页 `pages/sign/index.uvue`（以当前源码为准）
- 签到天数 `signDaysText` 恒为空态「—」；周历 `weekLabels` 七天圆点，`dayDot()` 仅对今天返回「今」，已签到标记待后端逐日记录接入。
- 当前代码**无**连续天数 / 累计天数数值变量，也**无**连续奖励进度条、阈值与奖励常量（早期稿进度占位已移除，勿按旧描述找代码）。
- 文案兜底：签到天数为空态时显示「—」；连续 / 累计天数、逐日状态、奖励规则待签到 / 积分契约与后端实现后回填。

### 详情页 `pages/article/detail.uvue`
- 「本篇看点」`tocList`：从正文 `content_html` 的 h2/h3 解析大纲（非臆造条目），正文无标题时整块隐藏；最多 5 条。
- 外链工具位：当前详情代码未保留外链入口（早期稿占位 Toast 已移除）。资源 `link-only` 的安全打开 / 复制待接 `/resources/{id}/link-url`；文章外链字段契约未定义，如要做需另立契约。

## 未做 / 待决（下一阶段）

1. **分类映射**：原型顶部分类（模板/文档/媒体/压缩包/代码）与契约 `ResourceType` 枚举非一一对应，落地前回 `openapi.yaml` / `types/resource.ts` 对齐，禁止猜映射。
2. 原型 mock 任务（看视频 +300、读文章 +200）未进生产；广告 / 外链接入待产品 + 后端配置（`/ads/config`、`/ads/events`、`link-url`），当前页面未保留静态占位块。
3. 收尾需补：三端编译、真机/正式包视觉核对；首页/素材/资讯列表按原型的编号条目与留白微调尚未逐屏对照。
4. 签到页旧样式 `.user-score/.score-num/.score-label/.score-record*` 已无模板引用，作为兜底保留；如需可下批清理。

## 相关文件:行号

- `platform/palette.ts:1-61`
- `common/styles/theme-tokens.css:311-417`
- `App.uvue:8,18-20`
- `pages/mine/index.uvue:115,247-282,364,384,402,479,579-587`
- `pages/sign/index.uvue`：root 类绑定、hero 状态卡、ci-tabs、规则折叠、脚注；样式 `.ci-*` / `.rule-*` / `.ci-foot`
- `pages/article/detail.uvue`：`nextArticle/nextSummary/loadNext/goNext`、`.dt-end/.dt-ad-slot/.dt-next` 样式
- `components/v3-resource-card/v3-resource-card.uvue`：新卡片模板 + `.v3-thumb/.v3-body/.v3-meta` 样式
- `pages/sucai/index.uvue`：宫格 `.su-grid`、筛选条 `.su-pill`、chips `.su-chip`、结果行 `.su-result`、分区 `.su-section`
