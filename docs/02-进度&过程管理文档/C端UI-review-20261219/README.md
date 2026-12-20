# C 端 UI 落地交接 · 2026-12-19（交 TRAE 本地端）

> 本目录是本轮 C 端（`ZWXC-Star/`）UI 改版的完整交接：用户原始需求、已拍板决策、实际改动、占位元素与待办、评审原型 HTML 索引、验证状态。
> 接手前先读：本文件 → `HANDOFF-c-end-ui-palette.md` → `后端对接-字段缺口.md`（权威核实版）→ 对应生产源码。
> 背景理解参考 `项目全景理解报告-20261219.md`（基线较早，结论以当前代码与 `docs/02-进度&过程管理文档/决策台账.md` 为准）。
>
> **时效警示（重要）**：本目录为 **2026-12-19 交接时刻的快照**，基线提交记为 `1a63368`。归档推送到 `main` 时，远端已被其它 AGENT 推进（后端端点补齐、收藏/浏览历史/下载记录接入等，见 `git log main`）。接手前务必：① 先 `git pull origin main` 取最新；② `后端对接-字段缺口.md` 内的「已实现 / 未实现 / 缺口」结论是当时核实快照，**须对照当前 `server/`、`ZWXC-Star/` 现状逐条复核**，勿据旧快照判定「缺失」或「已接」；③ 与本目录描述冲突时，以当前磁盘源码与现行契约为准。

---

## 一、交接概要

- **仓库**：`AICode-2025/star-wk`，分支 `main`。
- **基线提交**：`1a633685b65cf18392b0def503f39ce37123d130`（本地 HEAD == `origin/main`，0 ahead / 0 behind，已推送）。
- **改动范围（硬边界）**：仅 `ZWXC-Star/` 内 C 端 UI 与前端工程；后端 `server/`、管理端 `admin/`、数据库迁移种子、生产数据一律未改。
- **唯一越界文档级改动**：`openapi.yaml` 版本号 `1.0.0 → 1.0.1`、`contracts/README.md` 措辞对齐（提交 `a51d8ff`），未改接口字段。
- **编译验证缺口**：沙箱无 HBuilderX，web / mp-weixin / app 三端编译**尚未跑**，需本机 HBuilderX 或 CI 复核视觉（见第七节）。

### 接手取码核对（TRAE 本地端）

TRAE 本地端直接读写本机 `F:\项目开发\STAR-WK`。若所在目录不是该仓库，先取最新代码并核对基线：

```bash
git fetch origin
git pull origin main
git rev-parse HEAD   # 应等于 1a633685b65cf18392b0def503f39ce37123d130
git status --short
```

若 HEAD 落后于 `1a63368`，说明拿到的是旧快照，需先 `pull`；不要在旧快照上判断「改动缺失」。

---

## 二、用户原始需求（按演进顺序）

1. **借鉴三组参考图**：用户提供「小茶馆」三版配色截图——朱砂红+米白（A）、深蓝+白（B）、翠绿+浅薄荷（C），要求提炼可借鉴的配色与版式，产出可交互 HTML 原型供审阅。
2. **补齐缺失屏**：把详情页、签到页两个当时缺失的屏补成可交互原型；外链与广告位按项目规则做合规处理，**不照搬**小游戏 / 广告横幅，仅预留位。
3. **保留底部 4 tab**：首页、素材、资讯、我的，四 tab 结构不动。
4. **三配色可切换**：三版配色混搭进同一套界面，用户可在模板配色间切换；**默认 C 翠绿**。
5. **拍板落地**：审阅后用户确认「这一版就可以，以这一版落地」，并明确职责边界——**只改 C 端 UI 界面，修改其余任何代码都禁止**。
6. **结构重排**：随后对签到页、详情页按批准原型重排结构。
7. **缺字段元素先占位落地**：原先因缺后端字段而刻意未落地的元素，用户要求「这些也落地，我再安排其它 AGENT 补后端字段」——前端先占位骨架，后端字段后补。
8. **素材页偏简单**：用户反馈素材页内容太简单，要求「先出 HTML 让我看下效果再决定」是否落地。
9. **素材页拍板落地**：审阅原型后确认按该版落地；并要求**首页和素材页相同的内容（共享素材卡片）同步**，不要只在一侧改。

---

## 三、已拍板决策清单（口径 / 默认值 / 边界）

| # | 决策项 | 已定口径 |
|---|---|---|
| D1 | 品牌配色 | 三档 `green`（翠绿，默认）/ `red`（朱砂红）/ `blue`（深蓝）；与明暗主题（`auto/light/dark`）正交；选择落本地存储键 `zwxc_palette`。 |
| D2 | 配色偏好层 | 新增 `platform/palette.ts`：`initPalette/getPalette/setPalette/usePalette`；`App.uvue` 在 `initThemeMode()` 后 `initPalette()`。 |
| D3 | 底部导航 | 保留既有 4 tab（首页 / 素材 / 资讯 / 我的），不改信息架构。 |
| D4 | 共享卡片同步 | 素材卡片 `v3-resource-card` 为首页与素材页共用；**两侧同一套样式**，不做单侧隔离变体。 |
| D5 | 外链合规 | 列表/详情不展示原始外链 URL；外链经服务端签名复制 / 跳转；`link_only` 资源不进小程序。 |
| D6 | 广告位合规 | 接入时不渲染真实小游戏 / 横幅，不请求未配置的广告；广告位是否接入、落点待产品 + 后端配置（`/ads/config`、`/ads/events`）。当前各页面未保留静态广告占位块。 |
| D7 | 原型 mock 不进生产 | 原型里的 mock 任务（看视频 +300、读文章 +200 等）不进生产；真实签到任务以接口返回为准。 |
| D8 | 枚举映射不猜 | 分类标签与契约 `ResourceType` 枚举的映射回 `openapi.yaml` / `types/resource.ts` 对齐，禁止前端自行猜映射。 |
| D9 | 提交与发布 | 分支口径以 D-045 为准：短期分支 + `--no-ff` 合入，禁止 `--ff-only`、squash、rebase 合入；不开并行集成分支；禁止 `--force` / 改写历史；**不擅自部署生产**。 |
| D10 | 金额与契约 | 接口金额用整数分；契约优先，先改契约再实现；本轮未新增 / 修改契约字段。 |

---

## 四、实际改动清单（按提交分组）

> 行号依据当前工作区；`git show <commit> -- <path>` 可复核。文件均在 `ZWXC-Star/`。

### 4.1 配色偏好层（提交 `accf403`，后续 `3036114`/`a51d8ff` 修订）

| 文件 | 改动 |
|---|---|
| `platform/palette.ts`（新建） | `green/red/blue` 类型与存储键；`initPalette`（幂等 `inited` 标志，存储不可用时仅本次会话生效）、`getPalette/setPalette/usePalette`；`usePalette` 返回 `palette`、`paletteClass`（`palette-green/red/blue`）、`setPalette`。 |
| `common/styles/theme-tokens.css` | 311–417 行：红/蓝各分 `theme-light/theme-dark` 覆盖 `--c-primary(-deep/-soft/-line)`、member、hero，并同步别名 `--v3-*`、`--color-*`；green 沿用默认令牌。`3036114` 修复令牌级联：v2/v3 令牌跟随 `theme-tokens` 语义；`a51d8ff` 修复浅色 muted 对比度。 |
| `App.uvue` | import `usePalette`；`onLaunch` 在 `initThemeMode()` 之后调 `initPalette()`。 |
| `components/pc-shell.uvue` | 外壳根节点挂 `paletteClass`（PC 顶栏/页脚与移动端共用）。 |
| `pagesSub/user/setting.uvue` | 设置页根节点挂 `paletteClass`。 |
| `pages/mine/index.uvue` | 菜单「切换配色」入口 + 三选项弹层（当前项打勾）+ `paletteClass` 挂载 + `.pal-*` 样式。 |

### 4.2 素材页与共享卡片（提交 `6507a0b`，本轮复核细化）

**共享卡片 `components/v3-resource-card/v3-resource-card.uvue`**（首页 + 素材页同步）
- 布局：左 64px 类型缩略位（渐变占位，复用 `--c-seal-*` 令牌）+ 右信息层级。
- 右区：标题（`item.title`）、权益标签（`tierText/tierKey`）、摘要（`summary || subtitle`）、meta（类型 · 子类 · format · 日期 · 外链标记）。
- 旧独立「文件块」的格式 / 外链 / 日期信息并入 meta，未丢信息；`index` prop 保留兼容，新布局不再渲染序号。
- 样式规避：未用 CSS `gap`（项目旧代码未采用），间距走 `margin`；未新增令牌。

**素材页 `pages/sucai/index.uvue`**
- 一级分类改 4 列宫格（含「全部」，数据来自 `getCategoryTree` 真实节点名）。
- 类型 / 排序收进收起态筛选条：`typeExpanded` 控制类型 chips 展开；二级分类 chips 保留。
- 结果计数行（共 N 份素材）、「最新更新」分区标题。
- 真实接口 `listResources` / `getCategoryTree`、两级分类筛选、空态 / 错误态 / 加载更多全部保留不变。
- 注：当前模板**未含**静态广告占位块（早期稿的虚线预留位已不在代码中）；广告接入见 5.3。

### 4.3 资讯详情页（提交 `62a9d5b`）

`pages/article/detail.uvue`
- 补齐既有缺失的 `useThemeMode`，根节点挂 `themeClass + paletteClass`。
- 保留返回栏 / kicker / 标题 / 日期 / 期号 / 标签 / 封面 / 摘要 / rich-text 正文与真实接口。
- 正文收尾「完」标记 + 合规免责文案。
- 「下一篇」：同类型真实列表（资讯 `listArticles` / 周报 `listWeeklies`）排除当前篇取首条，失败静默；点击按类型带 `id`（周报 `&type=weekly`）跳转。
- 「本篇看点」`tocList`：从正文 `content_html` 的 h2/h3 解析大纲（最多 5 条，非臆造条目）；正文无标题整块隐藏。
- 注：当前模板**未含**静态广告占位块，也**未含**外链工具位（早期稿的外链占位 Toast 已不在代码中）；文章外链字段契约未定义，如要做需另立契约（见 5.1 #2 / 5.4 #4）。

### 4.4 签到页 + 我的页（提交 `45fe676`）

**签到页 `pages/sign/index.uvue`**
- 接入 `useThemeMode/usePalette`，根类绑定 `themeClass + paletteClass`；高亮 / 按钮 / 顶部背景由硬编码 `#1a7f62` 改为令牌变量，配色可跟随。
- 顶部状态卡：签到状态圆（已签到 / 今日可签到 / 明天再来）+ 累计积分 / 签到天数（天数暂无后端字段，按空态「—」展示）+ 今日累计获取。
- 周历七天圆点：仅标注「今天」，未接入逐日签到记录前不标记已签；当前代码无连续奖励进度条 / 阈值 / 奖励常量。
- 任务 / 记录 切换 Tab（`switchShow`）；保留真实任务（签到、开通会员、邀请、解锁素材、创作奖励）与积分记录列表、loadmore、空态。
- 规则折叠（积分规则 / 隐私说明，本地 `openRules` 状态）；底部隐私脚注。
- 注：当前模板**未含**静态广告占位块；广告接入见 5.3。
- 删除无引用死代码 `recordBtnBg/recordBtnStyle/cRecordBtnText`。

**我的页 `pages/mine/index.uvue`**：见 4.1 配色弹层。

### 4.5 首页数据源修复（提交 `3700375`）

`pages/index/index.uvue`
- 首页资讯数据源改为 `GET /articles`，移除已下线的 `SucaiTopic/findList`。
- 根节点挂 `paletteClass`；信息流素材卡随共享组件同步新样式。

### 4.6 测试 / 配置（提交 `3036114`，C 端工程内）

- `jest.config.js`、`test/uni-test-runner.js`：随令牌级联修复同步测试配置。

---

## 五、占位元素与待办（以 `后端对接-字段缺口.md` 核实版为准）

> 注意：先前一轮凭契约推断的「待后端补」清单，已在回查 `server/` 后被修正。**结论以缺口清单为准**：多数后端能力已实现，缺口在前端未接或契约未拍板。

### 5.1 前端 P1（不改后端，可直接做）

1. **资源卡片消费 `cover_url`**
   - 现状：`types/resource.ts` 的 `ResourceListItem` 未声明 `cover_url`；卡片用类型渐变 + 首字占位。
   - 后端已返回：`PublicResourceService::formatListItem` 已输出封面（`server/app/service/PublicResourceService.php:600`），契约字段在 `openapi.yaml:2584-2588`。
   - 前端待办：`types/resource.ts` 补 `cover_url?: string | null`；卡片有图用图、无图保留渐变占位。
2. **资源详情 `link_only` 接 `link-url`**
   - 现状：资源详情对 `link_only` 仅文案，无安全打开 / 复制入口；`api/resource.ts` 无 `link-url` 方法。
   - 后端已实现：`GET /resources/{resource_id}/link-url` 路由 / 控制器 / 服务齐全（`server/route/app.php:15`、`Resource.php:57-65`、`LinkRedirectService.php:42-55,92`）。
   - 前端待办：`api/resource.ts` 增 `getResourceLinkUrl`；详情按 `link.available` 展示安全打开 / 复制。
   - 另：资源 `link-url` 与文章外链是两件事。当前文章详情代码**未含**外链工具位（早期稿占位 Toast 已移除）；文章外链字段契约未定义，如要做需另立契约（P3）。

### 5.2 契约待定（需先补契约 / 拍板，后端再实现）

3. **签到 / 积分整组接口**（P2）
   - 新契约 `openapi.yaml` 无签到 / 积分路径与 schema；页面仍走旧 `ScoreRecord/*`（`api/scoreRecord.ts` → `/api/ScoreRecord/*`）。
   - 当前占位现状（以源码为准）：签到天数 `signDaysText` 恒为空态「—」；周历 `weekLabels` 七天圆点，`dayDot()` 仅对今天返回「今」，未接入逐日签到记录；**当前代码无连续天数 / 累计天数数值变量，也无连续奖励进度条、阈值与奖励常量**（早期稿曾有进度占位，后续批次已移除，勿按旧描述找代码）。
   - 待办：先补契约（签到状态、连续 / 累计天数、逐日记录、奖励规则），后端实现后替换旧调用并回填状态卡与周历。
4. **资源详情正文 / 预览 / 免责声明**（P2，P1A-33/P1A-40）
   - `ResourceDetail` 当前无正文 / 预览 / 免责字段；后端详情只返回到 `metadata`。资源详情页以 `summary`、`metadata`、访问说明与授权页脚替代。
   - 注意：文章「看点」解析用的是 `ArticleDetail.content_html`，该字段契约已定义、后端已返回，**不属于**资源详情缺口。
5. **`metadata` 暴露口径**（P2，P1A-33）
   - 契约已有可选 `metadata` object，但暴露哪些键、键名是否标准化、列表是否返回均未冻结；后端详情已返回，前端只做标量通用渲染。
6. **`price_cents` 免费口径**（P3，契约文案收敛）
   - 契约写「0 或 null」待 P1A-33；后端实际恒为 0，前端已双兼容。建议契约明确「免费固定为 0」，前端无需改。

### 5.3 前端 P2：广告位接入

7. 契约枚举与后端接口已实现（`GET /ads/config`、`POST /ads/events`；`AdSlotPosition` 6 个位置）；前端无 `api/ads.ts`，**当前各页面也未保留静态广告占位块**（早期稿虚线预留位已不在代码中）。
   - 待办：新建 `api/ads.ts`，按 `/ads/config` 决定是否渲染广告位、按频控 / 会员免广告判断、事件上报 fail-open；`ad_unit_id` 等配置值待运营提供（AD-01/02/03）。接入时再确定各端广告位落点。

### 5.4 描述不成立 / 无需后端（避免误派任务）

- **列表分类名 / 标签名**：列表仅 `category_ids/tag_ids`、详情给名称对象是契约既定分层；当前列表 UI 不展示名称。若产品要列表回显，需先改契约（P3）。
- **浏览 / 收藏 / 下载 / 点赞公开计数**：新契约未定义；`view_count` 仅属浏览历史。新增公开计数属新需求，先走契约变更。
- **类型筛选枚举**：素材页 `typeOptions` 取值均为合法枚举子集；唯一差异是 `image` 文案「图文」与全量映射「图片」不统一（P3 前端文案对齐；是否放开 12 类由产品定）。

---

## 六、评审原型 HTML 索引（`html/` 目录，mock 数据不进生产）

> 均为单文件自包含原型，浏览器直接打开；配色可在 `version-multi-theme.html` 内循环切换。**落地基准是 `version-multi-theme.html`**，其余为过程稿 / 对比稿。

| 文件 | 用途与状态 |
|---|---|
| `version-multi-theme.html` | **已批准落地基准**。单文件三主题（绿/红/蓝）可切换，默认翠绿；含 4 tab、详情、签到结构。生产代码按此对齐。 |
| `index.html` | 早期评审入口 / 多版对比页（过程稿）。 |
| `version-a-editorial.html` | A 朱砂红 + 米白，单列信息流过程稿。 |
| `version-b-waterfall.html` | B 深蓝 + 白，双列瀑布流过程稿。 |
| `version-c-grid.html` | C 翠绿 + 浅薄荷，网格过程稿。 |
| `version-c-detail-checkin.html` | C 版详情页 + 签到页补齐稿（结构被基准版吸收）。 |
| `sucai-optimized-review.html` | 素材页优化评审稿：分类宫格、收起态筛选条、左缩略右信息瘦身卡、结果计数、分区标题；已按此落地到素材页与共享卡片（原型中的广告虚线位未在生产保留）。 |

### 原型与生产的差异（不要照搬）

- 原型任务 / 奖励数值（看视频 +300、读文章 +200 等）是 mock，不进生产。
- 原型分类标签为占位，与契约 `ResourceType` 映射未对齐（见 D8 / 5.4）。
- 原型缩略为渐变占位；真图待前端消费 `cover_url`。
- 原型广告位为示意虚线；生产当前**未保留**静态占位块，未接 API（接入落点见 5.3）。

---

## 七、验证状态与未跑项

### 已跑

- `tsc --noEmit`（`ZWXC-Star`）：仅余 1 处**既有无关报错** `common/env.ts(76,22)`（`ENV: 'prod'` 与 `'dev'` 比较 TS2367），与本轮改动无关，未顺手改。
- 原型 HTML 冒烟检查（`shot.py`）：0 控制台报错、0 裂图、0 横向溢出；宫格 / 卡片渲染计数正常（评审阶段）。
- `git status`：生产改动全部在 `ZWXC-Star/`；`manifest.json` 仅换行符元数据差异，无内容改动。

### 未跑（接手后需补）

- **三端编译**：web / mp-weixin / app 均未在沙箱跑（无 HBuilderX）。需本机 HBuilderX 或 CI 复核：
  - `publish web`、`publish mp-weixin`、`publish app --type appResource`；任一失败视为未完成。
  - 性能结论须用 release 正式包，注明设备、端、构建方式。
- 真机 / 正式包视觉核对：首页、素材、资讯列表、详情、签到、我的页的留白与密度逐屏对照。
- 既有旧样式兜底保留：签到页 `.user-score/.score-num/.score-label/.score-record*` 已无模板引用，作为兜底保留；如需可下批清理。

---

## 八、相关生产文件索引

- `ZWXC-Star/platform/palette.ts`：配色偏好层。
- `ZWXC-Star/common/styles/theme-tokens.css`：明暗 + 配色令牌覆盖（311–417）。
- `ZWXC-Star/App.uvue`：`initPalette()` 初始化。
- `ZWXC-Star/components/pc-shell.uvue`、`ZWXC-Star/pagesSub/user/setting.uvue`：外壳 / 设置页挂 `paletteClass`。
- `ZWXC-Star/components/v3-resource-card/v3-resource-card.uvue`：共享瘦身素材卡。
- `ZWXC-Star/pages/index/index.uvue`：首页（资讯数据源 + 共享卡片 + 配色挂载）。
- `ZWXC-Star/pages/sucai/index.uvue`：素材页（宫格 / 筛选收起 / 计数 / 分区）。
- `ZWXC-Star/pages/article/index.uvue`：资讯列表（配色挂载）。
- `ZWXC-Star/pages/article/detail.uvue`：详情（看点 / 免责 / 下一篇）。
- `ZWXC-Star/pages/sign/index.uvue`：签到（状态卡 / 统计 / 周历占位 / 规则折叠 / 脚注）。
- `ZWXC-Star/pages/mine/index.uvue`：我的（配色切换弹层）。
- `ZWXC-Star/types/resource.ts`：资源公开读类型（待补 `cover_url`）。
- `ZWXC-Star/common/resourceMeta.ts`：类型标签 / 权益 / 格式 / 缩略配色纯函数映射。

---

## 九、风险与注意事项

1. **不要把原型 mock 内容搬进生产**：任务数值、占位分类标签、示意广告。
2. **不要猜枚举 / 分类映射**：先回契约对齐（D8）。
3. **缺字段元素先占位、后端后补**：不得在前端臆造接口字段或伪数据。
4. **边界外勿动**：接手后若需改后端 / 契约 / 迁移种子，按项目流程先出方案、经确认；本轮 C 端改动不得越界。
5. **令牌与主题**：页面颜色一律走 `--c-*` 令牌，不在页面写死色值；明暗 + 配色复合选择器要求根节点同时有 `theme-light/dark` 与 `palette-*` 类。
6. **uni-app x 约束**：只用组合式 API；文字写在 `<text>`；显式 `flex-direction`；只用 class 选择器；`pages/` 内不写 `#ifdef` 端判断；唯一请求入口 `common/request.ts`。

---

## 十、交接附件清单（本目录）

- `README.md`：本文件。
- `HANDOFF-c-end-ui-palette.md`：前序批次交接记录（配色层 / 签到 / 详情 / 卡片 / 素材页改动与占位）。
- `后端对接-字段缺口.md`：回查 `server/` 后的权威字段缺口与后端对接任务单（含文件:行号证据）。
- `项目全景理解报告-20261219.md`：项目背景理解（基线较早，仅作参考）。
- `html/`：7 个评审原型 HTML（见第六节索引）。
