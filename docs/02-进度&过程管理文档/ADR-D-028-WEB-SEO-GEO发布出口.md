# ADR D-028 · WEB SEO/GEO 发布出口（2026-12-18）

> **分支口径（D-029）**：历史上曾按阶段使用集成分支口径，已于 D-029 废弃；现行 `main` 为唯一长驻主干与发布分支，开发从 `main` 开短期分支，发布以 tag（`vX.Y.Z`）标记。以下历史记录保留决策事实，不改写。

> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **关联契约**：`contracts/admin.yaml` `1.2.0-stage3 → 1.3.0-stage3`；`openapi.yaml` `1.9.0-stage3 → 1.10.0-stage3`
> **DDL**：`contracts/db/core-12.sql` 第 16/17 节；迁移 `server/database/migrations/20261218_0023_create_content_seo.sql`、`20261218_0024_create_web_publish_event.sql`
> **边界**：只改 `docs/`、`contracts/`、`contracts/db/core-12.sql`、`server/database/migrations/` 纯 DDL；不改 `server/app`、`admin/`、`ZWXC-Star/`，不创建 `web/` 代码，不 push。

## 1. 背景与目标

**方向（用户已定）**
- 新开 `web/`（Nuxt 3，SSG/SSR），PC 浏览器版布局：顶部导航、宽屏列表、详情两栏、隐藏底部 tabbar。
- 内容仍只由管理后台一份源，`web/` 只做渲染层，不做独立内容库或编辑入口。
- **全自动是硬约束**：运营侧不新增必填 SEO 字段；保存/发布时服务端自动生成 SEO 标题、描述、`slug`、OG 图、canonical、JSON-LD、摘要、要点、相关内容内链；没有封面时按标题套模板生成 OG 图；自动输出 `sitemap.xml`、`robots.txt`、`llms.txt`；发布/下线/改标题自动触发 `web/` 增量更新，失败自动重试并告警；高级覆盖可选、默认折叠。

**现状证据（历史基线）**
- 内容源：`resource`（`contracts/db/core-12.sql:44-82`）与 `article`（`contracts/db/core-12.sql:237-263`，`type=article|weekly`，D-024）均无 `slug`/SEO 字段；`article.summary`/`cover_key`/`content_md`/`published_at` 已有，`resource.summary`/`preview_key`/`metadata` 已有。
- 渠道可见性：D-026 已约定 `channel=web` 不受分类/标签 `mp_visible` 过滤（`openapi.yaml:1746-1759`）；D-027 合规仅作用 `mp`，APP/H5/WEB 不受影响（`ADR-D-027`§3.1）。
- 发布链路：资源发布 `contracts/admin.yaml:874-922`（`channels` 当前 `h5/mp-weixin/app`，见 `PublishChannel` `:8171-8177`）；文章发布/下线 `contracts/admin.yaml:5498-5560`（无渠道，直接生效）；尚无 WEB 出口、SEO 生成与增量更新事件。
- 既有约束：4C/4G 单机、不引入 Docker/K8s/微服务、不在应用机做浏览器自动化（`AGENTS.md` 三）；COS 私有桶 + CDN（应用机只存 key）；契约优先、统一响应、`contracts/admin.yaml` 与 `openapi.yaml` 分版本递增。

## 2. 方案选项与取舍

### 2.1 SEO 数据存储

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| **A. 独立 `content_seo` 表（按 `target_type+target_id` 聚合）** | 资源/资讯/周报共用；`content_type` 区分 `resource/article/weekly` | 不污染核心 `resource`/`article`；与 D-027 `content_compliance_state` 同构；自动字段/覆盖集中、可回退、可重建 | 多 1 表 + 联表查询 | **选定** |
| B. `resource`/`article` 各加 SEO 列 | 每表加 `slug`/`seo_title` 等 | 查询少一次 join | 两表重复十余列、核心表反复 ALTER、周报与资讯共用字段易漂移 | 否 |
| C. 只用 `extra/metadata` JSON | 写入现有 JSON | 零新表 | 无法保证 `slug` 唯一/索引，无法约束字段，检索与 sitemap 生成困难 | 否 |

### 2.2 渲染与部署形态

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| **A. Nuxt 3 SSG 预渲染 + 发布事件增量静态生成 + 静态 CDN** | `web/` 构建输出静态 HTML/资源；worker 按事件只重渲染受影响路由并同步到公开静态桶/CDN，刷新聚合文件 | 最佳 TTFB/可抓取性；生产无 Node 常驻进程，契合 4C/4G 与无 Docker；爬虫流量不压 PHP 源站；单页失败可保留旧产物 | 需维护增量构建 worker、CDN 缓存刷新与聚合文件重建；内容生效有秒级–分钟级延迟 | **选定（推荐）** |
| B. Nuxt 3 SSR（Node/Nitro 常驻） | 每次请求服务端渲染，直接调 API | 内容实时；无增量构建队列 | 需 Node 常驻进程/内存/守护/限流；爬虫与高峰打源站；单机故障面扩大 | 备选（实时性硬需求或预发/本地预览） |
| C. 混合 ISR / SWR（`routeRules`） | 路由级缓存 + 后台再生 | 兼顾新鲜度与静态 | 依赖 Node/平台能力；缓存失效与 CDN 刷新双重复杂度；当前团队无运维基线 | 后续演进（非首版） |

**部署推荐**：生产静态产物放公开静态桶 + CDN（独立于私有内容桶，只放已发布页面/OG 图/`sitemap.xml`/`rss.xml`/`llms.txt`/`robots.txt`）；`web/` 构建/增量 worker 使用 Node 22（P0-05 已定）在受控进程或 CI 运行，**不在应用机跑无头浏览器**（OG 图用模板渲染方案，见 §3.3）。API 仍由 `server/` 提供，`web/` 仅调用 `openapi.yaml` 公开只读接口（`channel=web`），不直连数据库，不写内容。

### 2.3 发布事件触发机制

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| **A. 事务内写 `web_publish_event` outbox + worker 轮询** | 发布/下线/改标题与内容变更同事务写事件；`event_key` 唯一；worker 按 `status/next_retry_at` 领取，失败指数退避，达上限告警 | 与数据库事务强一致，不丢事件；可重试、可追溯、可人工重放；复用单实例 cron/worker 口径 | 多 1 表 + worker；有秒级延迟 | **选定** |
| B. 同步 HTTP 调用 `web/` 构建服务 | 发布请求内直接触发 | 实时 | 外部失败会拖慢/阻断后台发布；无持久重试；与「发布成功但 web 失败」耦合 | 否（仅可作为成功后的加速通知） |
| C. 复用 `job`/`job_item` 通用任务表 | 创建 `job_type=web_publish` 任务 | 复用已有任务 UI | 事件是细粒度增量 outbox（每次保存/发布一条），与批量 job 语义不同；轮询/幂等键需额外约定 | 否（批量重建后续可复用 `job`） |

### 2.4 其他决策点

| 决策点 | 选项 | 结论 |
|---|---|---|
| OG 图生成 | A 模板渲染（GD/Imagick 或 Satori+resvg 生成 1200×630 PNG）；B 无头浏览器截图；C 外接服务 | **A**：符合「不在应用机做浏览器自动化」；无封面/生成失败回退品牌默认 OG；字体授权与生成位置见 WEB-06 |
| `slug` 唯一性 | A 全局唯一；B 按类型独立唯一 | **A**：`content_seo.uk_content_seo_slug` 全局唯一，避免跨类型歧义与重定向冲突；路由已按 `/resources` `/articles` `/weeklies` 区分命名空间 |
| H5/WEB canonical | A H5 canonical→WEB，WEB self-canonical + `alternate` 回指 H5；B 双向 canonical 互指 | **A**：canonical 必须单向，双向互指会被搜索引擎忽略/判冲突；H5 与 WEB 的 URL 映射双向维护（见 §3.4、待决 WEB-03） |
| AI 爬虫 | A robots.txt 分组可配置（默认放行搜索/引用型，训练型待法务）；B 全拒绝；C 全放行不区分 | **A 可配置**：默认允许抓取公开索引页与 `llms.txt`，具体 UA 名单与训练型策略待 WEB-04；不做用户代理伪装/内容隐藏 |
| 自动覆盖粒度 | A 只有显式 `seo_override` 字段才人工覆盖，其余始终自动重算；B 只要有值就不覆盖 | **A**：保证「内容改标题后 SEO 自动跟随」；覆盖字段在 `overridden_fields` 可见，传 `null` 可逐项回退 |

## 3. 决策与口径

### 3.1 内容模型与 DDL（`content_seo`/ `web_publish_event`）

**`content_seo`（`contracts/db/core-12.sql` 第 16 节，迁移 `0023`）**：`content_type`（`resource/article/weekly`）、`target_type`（`resource/article`）+`target_id`（唯一 `uk_content_seo_target`）、`slug`（全局唯一 `uk_content_seo_slug`，`VARCHAR(128)`）、`seo_title`、`seo_description`、`summary`、`key_points JSON`、`related_links JSON`、`author_name`、`source_name`、`source_url`、`og_image_key`、`og_image_source`（`cover/template/override`）、`canonical_path`、`noindex`、`content_updated_at`、`seo_generated_at`、`seo_version`、`override JSON`、`override_updated_by`、`override_updated_at`、时间戳。
- 无 `app_id`/`tenant_id`；无外键到多态目标（与 `content_compliance_state` 一致），由服务端保证目标存在与清理。
- `override` 只存人工覆盖字段键值子集，与生效列分离：服务端先算自动值，再叠加 `override` 得生效值写回 `seo_*` 列；清除覆盖即回退自动值。高级覆盖不改变源表 `title`/`summary`/`content_md`。

**`web_publish_event`（`contracts/db/core-12.sql` 第 17 节，迁移 `0024`）**：`event_key` 唯一、`content_type`/`target_type`/`target_id`、`event_type`（`publish/offline/update/slug_change/delete`）、`slug`、`previous_slug`、`payload JSON`、`status`（`pending/running/success/failed`）、`retry_count`、`max_retries`（默认 5）、`next_retry_at`、`error_message`、`alerted_at`、时间戳；索引 `(status,next_retry_at)` 供 worker 拉取。
- `event_key` 生成：`{content_type}:{target_id}:{event_type}:{content_version_or_request_fingerprint}`（`request_id`/内容哈希规范化后哈希），同一次保存/发布重放不重复生成事件。
- 事件写入点（与业务写同事务）：资源发布（含 `web`）/下架/已发布内容更新（含标题）；文章/周报发布/下线/已发布更新（含标题）；`seo_override` 变更（已发布内容）；`slug` 覆盖（`slug_change` 携带 `previous_slug`）；已发布内容删除（`delete`）。草稿保存不触发 WEB 构建，但生成/更新 `content_seo`。
- 状态流转：`pending → running → success`；失败 `running → pending` 并 `retry_count+1`、`next_retry_at=now+退避`（1m/5m/30m/2h/6h）；达到 `max_retries` 置 `failed`、`alerted_at` 记录并告警（告警通道按 P1B-09，至少落结构化日志 + 管理端可查；重放由运维/后续端点触发）。`running` 超时由 worker 按 `updated_at` 回收（租约）。

### 3.2 全自动生成规则、回退与唯一性

保存（草稿/更新）与发布时由服务端执行同一生成器（`seo_version` 递增），**不新增必填字段**；所有输入缺失时逐级回退，不阻断保存/发布：

| 字段 | 自动规则（优先级从高到低） | 回退/截断 |
|---|---|---|
| `slug` | 人工 `seo_override.slug`→ 标题转写（ASCII 词保留/拼音转写可选；过滤标点、转小写、连字符合并） → 类型前缀+ID（`r-<resource_id>`/`a-<article_id>`/`w-<issue_no 小写规范化>`，仍冲突加 `-<target_id>`） | 长度 2–96；正则 `^[a-z0-9]+(?:-[a-z0-9]+)*$`；全局唯一冲突自动追加 `-2`…`-9`，仍冲突用 `-<target_id>`；人工指定冲突 `409/40901`；**首次发布后不随标题自动变化**，仅显式覆盖才变（旧值写 `previous_slug`→ WEB 301） |
| `seo_title` | 人工覆盖 → `{title}`（已含「星辰微库」不重复追加） → `{title} - 星辰微库` | 去空白/控制字符；目标 ≤60 字符，超长按词/字截断加 `…`；空标题不生成 SEO（发布前校验已保证标题非空） |
| `seo_description` | 人工覆盖 → 源 `summary`→ 正文/元数据纯文本抽取（去 Markdown/HTML 标记） → 模板 `{title}：{tags/分类} - 星辰微库` | 去空白；目标 80–160 字符，超长截断加 `…`；最少保证含品牌/类型说明 |
| `summary` | 人工覆盖 → 源 `summary`→ 正文抽取（目标 120–200 字符） | 不回写源表；空则用标题+类型说明兜底 |
| `key_points` | 人工覆盖 → Markdown 标题/列表项取 3–5 条（单条 ≤100 字符） → 资源摘要/metadata 提炼 2–3 条 → 模板要点 | 去重、去空；最多 5 条；不足不编造，可少于 3 条 |
| `related_links` | 同分类/标签/关键词的已发布公开内容，按相关度取 3–6 条 | 排除自身、未发布、`noindex`、WEB 不可见；不足则减少条数；不人工覆盖 |
| `author_name`/ `source_name`/ `source_url` | 人工覆盖 → 资源 `metadata.author`/创建者展示名 → `星辰微库`；`source_name` 默认 `星辰微库`；`source_url` 默认 WEB 站点根 | 不输出管理员账号/`admin_id`、内部 `source_ref`；`source_url` 仅允许 `http/https` 或站内 `/` 路径 |
| `og_image_key` | 人工覆盖 → 资讯/周报 `cover_key`、资源 `preview_key`/首图资产 → 标题模板生成 1200×630 PNG → 品牌默认 OG | 封面派生需转存为**公开** WEB 静态桶对象（不暴露私有桶签名 URL/长期 key）；模板图只含标题/品牌/类型/装饰，不依赖浏览器；生成失败回退品牌默认图并留日志 |
| `canonical_path` | 人工覆盖 → `/resources/<slug>`、`/articles/<slug>`、`/weeklies/<slug>`；首页 `/`，列表 `/resources`、`/articles`、`/weeklies` | 统一无尾斜杠、小写；查询参数不进入 canonical；`content_updated_at` 取内容有效更新时间（不含 SEO 元数据自身变更） |
| `noindex` | 人工覆盖 → 默认 `false`；规则页（搜索 `/search`、404、账户/下载等）固定 `true` | `noindex=1` 只从 sitemap/llms/RSS 排除并输出 `<meta name="robots" content="noindex">`，页面仍可访问；不作为 API 过滤条件 |
| JSON-LD | 渲染层由 API 公开字段生成（不落库）：全站 `Organization`；首页 `WebSite`+`SearchAction`；列表 `ItemList`+`BreadcrumbList`；详情 `BreadcrumbList`+`Article`（资讯/周报，含 `headline`/`description`/`image`/`datePublished`/`dateModified`/`author`/`publisher`/`mainEntityOfPage`/`inLanguage=zh-CN`）；资源详情用 `CreativeWork`/`WebPage` 扩展 | 字段缺失时不输出空属性；日期 RFC3339；URL 用绝对 canonical；与页面可见内容一致（禁止隐藏 markdown/伪装） |

**唯一性与变更规则**：`slug` 全局唯一且不复用（下线/删除后保留占位，回归同 slug 复用原记录）；覆盖 `slug` 时同步校验并更新 `canonical_path`，写入 `slug_change` 事件携带 `previous_slug`，WEB 构建生成 301（旧→新）并移除旧页面；则旧 URL 不会 404。`override` 变更写审计 `seo.override`（对象 `content_seo`，记录前后值，操作人为当前管理员）。`noindex` 与索引页生成规则在 WEB 聚合文件生成时统一过滤。

### 3.3 路由、渲染与增量更新

**`web/` 路由（Nuxt 3，PC 布局：顶部导航、宽屏列表、详情两栏、无底部 tabbar；移动浏览器可访问但导航与布局按 PC 优先）**
- `/`：首页（顶导 + 宽屏推荐/最新资源/资讯/周报入口）
- `/resources`、`/resources/:slug`：资源宽屏列表、两栏详情（左正文/元数据/要点/相关内链，右下载/价格/作者/来源/目录）
- `/articles`、`/articles/:slug`：资讯列表、两栏详情
- `/weeklies`、`/weeklies/:slug`：周报聚合（按期号倒序）、两栏详情（期号/周期/正文/要点）
- `/search`：站内搜索（`noindex`，不进入 sitemap）；404 页面（HTTP 404，不进入 sitemap）
- 机器可读：`/sitemap.xml`、`/robots.txt`、`/rss.xml`、`/llms.txt`；OG 图静态资源 `/og/<hash>.png`

**数据获取**：`web/` 只调 `openapi.yaml` 公开只读接口，带 `channel=web`；列表用 `GET /resources`/`/articles`/`/weeklies`，详情优先 `slug` 精确查询（`SlugQueryParam`），未命中按 404 处理；不传 JWT，不调用管理端，不读取私有桶 key/内部合规字段。详情页正文：资讯/周报用 `ArticleDetail.content_html`（服务端净化白名单），资源展示公开元数据/摘要/要点/外链说明（不泄露外链原始 URL/提取码，外链跳转仍走 `/api/resources/{id}/link-url` 短时签名入口，`web/` 只展示跳转按钮）。付费资源详情展示公开元数据与购买/解锁引导，**不输出未解锁正文或下载签名 URL**；购买入口按端规则隐藏/引导（WEB 视同非微信端，由平台口径决定是否展示，见 WEB-03）。

**SSG/ISR/SSR 取舍**：首版 **SSG + 增量静态生成 + 静态 CDN**（§2.2 A）。增量流程：
1. 后台发布/下线/改标题在业务事务内写 `content_seo` 更新与 `web_publish_event`；
2. 单实例 cron/worker（`web:publish`）按 `status=pending AND next_retry_at<=now` 拉取，置 `running`；
3. 按事件调用 `web/` 增量渲染命令（仅受影响路由：详情页、对应列表页第 1 页、首页卡片区），页面通过公开 API 取 `channel=web` 数据；`slug_change` 额外生成 301 规则，`offline/delete` 删除静态页并清理 CDN；
4. 重生成 `sitemap.xml`、`rss.xml`、`llms.txt`（单文件全量重建，成本低；`robots.txt` 按配置静态更新），上传公开静态桶并刷新 CDN URL（页面先写临时文件再原子替换，失败保留旧版本）；
5. 成功置 `success`；失败 `retry_count+1`、指数退避、达到上限置 `failed` 并告警（`alerted_at`）。人工重放/全量重建走运维命令（后续实现），不影响发布主链路。
- **SSG 聚合文件**：`sitemap.xml` 仅含可索引（`status=published`、WEB 可见、`noindex=0`）的 `/`、`/resources`、`/articles`、`/weeklies` 及全部详情页，`lastmod=content_updated_at`；超过 5 万条再拆 sitemap index（首版单文件，不提前优化）。
- **ISR/SSR 演进**：若后续要求秒级实时或无构建 worker，可切 Nuxt SSR（Nitro）并复用同一数据接口与事件表（事件退化为缓存刷新信号）；切换前需评估 4C/4G 内存与爬虫压力，另记 ADR。

### 3.4 SEO / GEO 规则

- **meta**：每页唯一 `<title>`（`SeoMeta.seo_title`）、`<meta name="description">`（`seo_description`）、`<link rel="canonical" href="<WEB_BASE_URL><canonical_path>">`、`<meta name="robots" content="index,follow|noindex,follow">`；OG/Twitter Card：`og:type`（article/website）、`og:title`/`og:description`/`og:url`/`og:image`（1200×630 绝对 URL）、`og:site_name=星辰微库`、`article:published_time`/`article:modified_time`（资讯/周报）；`lang=zh-CN`。开放图谱值全部来自 `SeoMeta`/内容公开字段，不拼内部字段。
- **canonical 与 H5/WEB 互指**：WEB 详情 `self-canonical` 为 WEB 绝对 URL（`WEB_BASE_URL` 域名由部署配置注入，不写死）；H5 对应内容页 `canonical` 指向同一 WEB URL（内容主索引归 WEB）；WEB 页面通过 `link rel="alternate"`（`media` 或设备标注，非 hreflang 语言替代）回指 H5 对应 URL，形成双向可发现的 URL 映射但不产生双向 canonical 冲突。**禁止** A→B 与 B→A 同时声明 canonical；H5 无对应 WEB 内容（如账户/支付/小程序专有页）保持 self-canonical 或 `noindex`。H5 域名/路径映射与 WEB 域名待 WEB-01/WEB-03。
- **JSON-LD**：见 §3.2 表格（`Organization`/`Article`/`ItemList`/`BreadcrumbList`，资源详情以 `CreativeWork`/`WebPage` 扩展）；由 `web/` 渲染层用同一份公开数据生成，不存储、不接受后台富文本注入，输出前做 JSON 安全转义（`<`→ `\u003c`）。
- **sitemap.xml / robots.txt / RSS / llms.txt**：
  - `sitemap.xml`：仅公开可索引内容 + 列表页 + 首页；`loc` 用绝对 canonical；不含 `/search`、管理端、账户、`noindex`、未发布/下线/不可见资源；`lastmod` 取 `content_updated_at`；
  - `robots.txt`：`User-agent: *` 放行公开页，`Disallow: /search`、`/api/`、`/account/`（及任何私有路径）；声明 `Sitemap: <WEB_BASE_URL>/sitemap.xml`；按 AI 爬虫策略分组（默认放行抓取公开索引页；训练型 UA 名单与屏蔽策略待 WEB-04，做成配置而非硬编码）；
  - `rss.xml`：资讯 + 周报合并或分 feed（首版一个 `/rss.xml`，按 `published_at` 倒序最近 50 条，`title`/`link`/`guid`/`pubDate`/`description` 用摘要，不含全文/付费内容）；
  - `llms.txt`：按 llmstxt.org 约定输出站点简介（品牌/定位）、核心栏目与最新/全部公开内容索引（标题 + 链接 + 一句摘要/要点，仅公开可索引页面）、`Sitemap`/`RSS` 链接、使用与引用说明（注明内容版权与来源、要求保留链接）；不输出未解锁正文、私有字段或无权限资源。
- **AI 爬虫与 GEO 边界**：允许公开页面被搜索引擎与 AI 搜索/引用型爬虫抓取（具体 UA 与训练型策略可配置，见 WEB-04）；对 AI 与普通爬虫返回相同内容，不做 UA 伪装/cloaking；对高频抓取在 CDN/WAF 限流。**GEO 只能提高内容可抓取性、结构化与可引用性（清晰摘要/要点/JSON-LD/llms.txt/稳定 URL），不保证搜索排名、收录时间或 AI 引用/推荐结果**；不承诺任何排名或引用收益。
- **国内大模型覆盖矩阵（2026-12-18，D-031）**：15 家国内主流大模型的检索/抓取来源、分层优化动作、`web/` 配置与默认值、逐家验证方法及待决 GEO-01~GEO-04 见 `ADR-D-031-国内大模型GEO覆盖矩阵.md`；D-031 是对本 ADR GEO 范围的扩展，不改写本 ADR 的历史基线与契约/DDL 口径。

## 4. 契约变更

### 4.1 `contracts/admin.yaml` `1.2.0-stage3 → 1.3.0-stage3`（无破坏性、计数不变 104 path / 136 op，114 implemented / 22 planned）
- 新增只读 `SeoProfile`（`contracts/admin.yaml:7462`）与可选写入 `SeoOverride`（`:7597`）；`Resource.seo`（`:7660` 起）、`ArticleListItem.seo`（`:13582` 起，`Article` 继承）；`SeoProfile` 包含 `slug`/`seo_title`/`seo_description`/`summary`/`key_points`/`related_links`/`author_name`/`source_name`/`source_url`/`og_image_key`/`og_image_url`/`og_image_source`/`canonical_path`/`noindex`/`content_updated_at`/`seo_generated_at`/`seo_version`/`overridden_fields`/`override_updated_at`，说明全自动生成规则与回退，不暴露 `override` 原始 JSON/合规内部字段/`source_ref`。
- `ResourceCreateRequest`/`ResourceUpdateRequest`/`ArticleCreateRequest`/`ArticleUpdateRequest` 新增可选 `seo_override`（默认折叠；不传/`null`/`{}` 全自动；字段传 `null` 清除该项覆盖）；**无新增必填字段**；覆盖写审计 `seo.override`（`AuditAction` 新增、`AuditObjectType` 新增 `content_seo`）。
- `PublishChannel`/`PublishPlatform` 新增 `web`（`:8171`/`:8179`）；资源发布/下架、文章发布/下线描述补充 D-028：同事务更新 `content_seo` 并写 `web_publish_event`，失败重试与告警；响应结构不变，不新增端点/权限码/错误码。
- 契约中的自动生成说明同时覆盖 `resourceCreate`/`resourceUpdate`/`articleCreate`/`articleUpdate`/`resourcePublish`/`resourceOffline`/`articlePublish`/`articleOffline`。

### 4.2 `openapi.yaml` `1.9.0-stage3 → 1.10.0-stage3`（无破坏性、无新增 path/op；计数 32 path / 34 op，34 implemented）
- 新增 `ContentType`（`openapi.yaml:2006`）、`SeoMeta`（`:2013`）、`SlugQueryParam`（`:1772`）。
- `ResourceListItem`（`:2079`）/`ResourceDetail` 新增可选只读 `content_type`/`slug`/`cover_url`/`seo`；`ArticleListItem`（`:3562`）/`ArticleDetail` 新增可选只读 `content_type`/`slug`/`seo`。
- `GET /resources`（`:187`）、`GET /articles`（`:1534`）、`GET /weeklies`（`:1621`）新增可选 `slug` 查询参数：精确匹配、仍返回分页结构（未命中空列表）、非法 `422/40001`。
- 公开字段只含生效公开值：**不返回** `override`、`seo_version`、`og_image_key`、`source_ref`、`compliance_*`/`mp_compliance`、内部事件/重试/存储 key；`noindex` 仅影响 WEB 索引，不作为 API 可见性过滤；`channel=web` 不受 `mp_visible`/合规拦截影响。
- 实现尚未开始：后端字段与 `slug` 查询、`web/` 页面均待后续任务；C 端旧客户端无破坏性影响。

## 5. 影响面、边界与落地清单

- 新增/修改文件：
  - `docs/02-进度&过程管理文档/ADR-D-028-WEB-SEO-GEO发布出口.md`（本文件）
  - `docs/02-进度&过程管理文档/决策台账.md`（D-028 条目与详情）
  - `docs/02-进度&过程管理文档/待决事项.md`（§25 WEB-01~WEB-06）
  - `contracts/README.md`（版本/计数/D-028 说明）
  - `contracts/admin.yaml`、`openapi.yaml`
  - `contracts/db/core-12.sql`（第 16/17 节）；`server/database/migrations/20261218_0023_create_content_seo.sql`、`20261218_0024_create_web_publish_event.sql`
- 未改：`server/app`、`admin/`、`ZWXC-Star/`、`tests/`、`xcwk-server/`、原型目录；未创建 `web/` 代码；未 push。
- DDL 约束：幂等 `CREATE TABLE IF NOT EXISTS`+ `INSERT IGNORE schema_migrations`；无 `DROP/TRUNCATE/DELETE`、无 `app_id/tenant_id`、无 DML 种子；`core-12.sql` 第 16/17 节与两份迁移字段逐项一致。
- 目录纪律：`server/database/migrations/README.md` 非纯 DDL，本轮按任务边界未改，需后续文档任务补记 0021~0024；`.tmp/` 无遗留中间件。
- 回退：`git revert` 本分支提交（未改业务代码）；DDL 新表保留不影响旧代码，删除需走 ADR + 人工审批；契约版本退回 `1.2.0-stage3`/`1.9.0-stage3`；无数据迁移风险。
- 测试注意：`tests/article_acceptance/static_article_contract_check.py` 若断言旧契约版本，需测试任务同步 `1.3.0-stage3`/`1.10.0-stage3`（本轮不改 `tests/`）。

## 6. 代价、风险与待决

- 代价：新增 2 表与 1 个 worker/构建链路；每页面需生成 OG 图（模板渲染需字体与生成资源）；聚合文件每次事件重建；`web/` 产物与构建不在本轮实现。
- 风险：OG 模板生成失败/字体缺失会降低分享体验（回退品牌默认图 + 告警）；增量构建若漏事件会造成页面滞后（outbox 幂等 + 失败重试 + 定期全量重建兜底，待运维命令落地）；AI 爬虫策略涉及版权/法务；H5/WEB canonical 映射需域名与路由确定；付费内容在 WEB 仅展示公开元数据，不输出解锁正文/下载地址。
- 待决（写入 `待决事项.md`§25）：
  - WEB-01 WEB 正式域名、HTTPS/证书、与 H5/API 域名的关系（canonical `WEB_BASE_URL` 配置）；
  - WEB-02 `web/` 增量构建 worker 运行位置（本机受控 Node 进程 vs CI/独立构建机）与静态桶/CDN 部署细节；
  - WEB-03 H5/WEB canonical 精确口径与 URL 映射、WEB 购买入口策略（确认 H5→WEB 单向 canonical + WEB alternate 回指）；
  - WEB-04 AI 爬虫 UA 名单与训练型爬虫策略、robots.txt 分组、限流；
  - WEB-05 `slug` 自动转写是否启用拼音库、覆盖 `slug` 权限/审计范围与 301 重定向保留期限；
  - WEB-06 OG 模板渲染技术/字体授权/生成位置与公开图片桶安全边界。

## 7. 验证（本轮）

- 已执行：PyYAML 解析 `contracts/admin.yaml`、`openapi.yaml` 通过；`$ref` 无悬空（admin 340 refs / openapi 110 refs）；计数核对（admin 104 path / 136 op，114 implemented / 22 planned；openapi 32 path / 34 op，34 implemented）；`core-12.sql` 第 16/17 节与迁移 0023/0024 字段一致；`slug`/`content_type`/`seo` 字段及 3 个列表端点 `slug` 参数核对通过；未改越界目录。
- 未执行：MySQL/MariaDB 实跑迁移（环境未要求）、redocly/swagger-cli、后端/前端编译与测试（本轮只改 docs/contracts + 纯 DDL）。
