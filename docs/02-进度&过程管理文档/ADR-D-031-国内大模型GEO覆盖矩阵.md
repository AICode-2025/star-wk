# ADR D-031 · 国内大模型 GEO 覆盖矩阵（2026-12-18）

> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **关联**：D-028（`ADR-D-028-WEB-SEO-GEO发布出口.md`）；待决 `WEB-01`/`WEB-04`；`contracts/admin.yaml` `1.5.0-stage3`、`openapi.yaml` `1.10.0-stage3`（本轮不改版本、不改字段）；DDL 无变更。
> **边界**：只改 `docs/` 与 `contracts/README.md` 说明；不改 `server/`、`admin/`、`ZWXC-Star/`、`web/`、`tests/`、`xcwk-server/`、原型目录；不写代码、不跑构建、不 push。

## 1. 为什么新建 D-031，而不是续写 D-028

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| A. 续写 D-028 | 在 `ADR-D-028` 末尾追加矩阵、配置与验证章节 | 单一 GEO 文档 | D-028 已定稿并记录历史基线/契约版本；本轮新增 15 家国内模型、UA 白名单/提交目标/验证口径与 4 条外部账号/预算待决项，属于 GEO 范围扩展；改写已定稿 ADR 会混淆“当时决策”与“后续扩展”，也不符合台账“同一决策全文只维护一份、其他文档只引用 D-ID” | 否 |
| **B. 新建 ADR-D-031 并在决策台账登记** | 独立 ADR 记录矩阵与验证；D-028 仅加交叉引用；台账新增 D-031 行与详情；待决事项新增 §27 | 保留 D-028 历史事实不篡改；D-031 可独立引用、独立回退；编号续 D-030；GEO 范围扩展与 D-028 原契约/DDL 边界清晰 | 多 1 份 ADR 文档与台账条目 | **选定** |

**选定理由**：D-028 的边界明确写有“不创建 `web/` 代码”（`ADR-D-028:8`），而 `web/` 已有实现；本轮是“把国内主流大模型纳入 D-028 GEO 设计范围”的增量决策，不是修正 D-028 原方案。新建 D-031 可保持 D-028 的历史基线、契约版本与验收记录不被改写，同时让运维/测试/开发以 D-031 独立验收。

## 2. 背景与现状证据（历史基线）

- D-028 已约定 GEO 边界与 AI 爬虫策略“可配置、默认放行公开索引页、训练型待 WEB-04”（`ADR-D-028:115-125`），但未给出国内大模型清单、逐家来源判断、UA 口径与验收方法。
- **`web/` 已实现能力（本轮只对齐，不改代码）**：
  - 配置：`web/.env.example:1-31`、`web/nuxt.config.ts:45-58`、`web/server/utils/site.ts:5-38`；静态预渲染路由 `/`、`/resources`、`/articles`、`/weeklies`、`/search`、`/sitemap.xml`、`/robots.txt`、`/llms.txt`、`/rss.xml`、`/redirects.json`、`/_redirects`（`web/nuxt.config.ts:60-78`）。
  - `robots.txt`：输出 `User-agent: *`+ `Allow: /`、`Disallow` 路径、AI 策略注释、可选 UA blocklist 分组与 `Sitemap: <siteUrl>/sitemap.xml`（`web/server/routes/robots.txt.ts:3-34`）。
  - `sitemap.xml`：首页/列表页 + 可索引详情页；仅 `noindex != true` 且有 `slug` 的内容；`lastmod` 取 `content_updated_at`/`updated_at`/`published_at`（`web/server/routes/sitemap.xml.ts:18-61`、`web/server/utils/site.ts:84-98`）。
  - `llms.txt`：站点简介、核心栏目、公开可索引内容索引（标题 + 链接 + 摘要/要点）、Sitemap/RSS/Robots 链接、使用与引用说明（`web/server/routes/llms.txt.ts:18-73`）。
  - `rss.xml`：资讯 + 周报最近 50 条（`web/server/routes/rss.xml.ts:19-73`）。
  - 结构化数据：`Organization`/`WebSite`+`SearchAction`/`BreadcrumbList`/`ItemList`/`Article`/资源 `WebPage`+`CreativeWork`（`web/shared/seo-core.ts:46-49`、`:133-279`）；全站 `Organization` 在 `web/app.vue:8` 挂载；页面 head 由 `web/composables/usePageSeo.ts:25-74` 统一输出；详情页使用见 `web/pages/resources/[slug].vue:310-332`、`web/pages/articles/[slug].vue:59-82`、`web/pages/weeklies/[slug].vue:59-82`，列表页 `ItemList` 见 `web/pages/resources/index.vue:64-78` 等。
  - 契约公开字段：`SeoMeta`（`openapi.yaml:2013-2078`）提供 `seo_title`/`seo_description`/`summary`/`key_points`/`related_links`/`author_name`/`source_name`/`source_url`/`canonical_path`/`og_image_url`/`noindex`/`content_updated_at`；管理端 `SeoProfile`（`contracts/admin.yaml:7789-7906`）。
- **现状缺口（仅记录，不要求本轮改代码）**：
  1. `web/` 当前没有独立的“爬虫 UA 白名单”配置键；等价能力是 `User-agent: * Allow: /`+ `NUXT_PUBLIC_AI_CRAWLER_BLOCKLIST` 默认空（全放行），只有反向 blocklist 分组；
  2. `web/` 不执行 sitemap 主动提交，`robots.txt` 只声明 `Sitemap` 地址；站长平台验证/提交需外部账号（见 GEO-01）；
  3. 未对任何单一国内厂商做页面/代码特化，当前全部靠标准 HTML + SSG + 结构化数据 + `llms.txt`/`sitemap.xml` 覆盖，符合 D-028“不做 cloaking、不承诺排名/引用”的边界。

## 3. 国内大模型 GEO 覆盖矩阵（15 条）

> 口径：检索/抓取来源以官方文档、官方 robots/UA 说明优先；第三方记录与未实测项明确标注“待实测/待核实”。生效方式三选一：**自有爬虫** / **依赖外部索引** / **无公开入口**。优先级：P0 首版必测必达、P1 首批验证、P2 标准兜底、P3 仅兜底不单独投入。

| 序号 | 平台/产品 | 检索/抓取来源（证据与置信度） | 生效方式 | 对应优化动作 | 优先级 |
|---|---|---|---|---|---|
| 1 | 豆包（字节跳动） | 字节 `Bytespider` 爬虫（公开 UA 记录为 `Bytespider`，站长入口 `zhanzhang.toutiao.com`）；头条/抖音内容生态索引；豆包联网检索 | 自有爬虫 | robots 放行 `Bytespider`（不得加入 blocklist）；`sitemap.xml`/`llms.txt` 可抓；结构化数据 + 摘要/要点；头条搜索站长平台提交（待账号 GEO-01） | P0 |
| 2 | 文心一言 / 百度 AI 搜索 | 百度搜索索引 `Baiduspider`（官方 UA 文档 `baidu.com/search/spider.html`）；文心/百度 AI 搜索在百度索引上叠加 RAG | 自有爬虫 | robots 放行 `Baiduspider`；百度搜索资源平台验证并提交 `sitemap.xml`（待账号 GEO-01）；canonical/结构化；`site:` 收录核验 | P0 |
| 3 | 腾讯元宝 | 元宝搜索 `so.qq.com`（2026 新建千亿级索引，官方服务条款称“全网公开资源 + 腾讯优质内容生态”；索引规模为媒体口径）；搜狗搜索 `Sogou web spider`；微信搜一搜/公众号生态 | 自有爬虫 | 放行 `Sogou web spider` 与实测元宝 UA；搜狗站长平台提交（待账号 GEO-01）；微信生态不作为 WEB 主索引；结构化/摘要 | P0 |
| 4 | 通义千问 / 夸克 | 阿里夸克搜索（阿里云联网搜索文档明确使用“夸克搜索引擎”）；通义千问联网搜索；`Qwen-Analyzer` 仅见第三方 UA 记录，官方文档待核实 | 自有爬虫（阿里系索引；UA 待实测） | 放行 `Quark`/`Qwen` 系 UA（不加入 blocklist）；`sitemap.xml`/结构化；夸克收录入口若有则待账号提交（GEO-01）；`site:`/固定问题验证 | P1 |
| 5 | 360 纳米 | 360 搜索索引 `360Spider`（官方帮助 `so.com/help/help_3_2.html`：网页 `360Spider`、图片 `360Spider-Image`、视频 `360Spider-Video`）；360 智搜/AI 搜索 | 自有爬虫 | 放行 `360Spider`；360 站长平台提交 `sitemap.xml`（待账号 GEO-01）；结构化；`site:` 核验 | P1 |
| 6 | 秘塔 | 秘塔 AI 搜索（`metaso.cn`）自建检索/索引（第三方分析称自建索引；未见公开爬虫 UA/站长文档，待日志实测） | 自有爬虫（UA 待确认） | 保持标准 HTML + JSON-LD + `llms.txt`；不误拦未知 UA；重点摘要/要点/引用链接可读；固定问题验证 | P1 |
| 7 | DeepSeek | 官方 API 文档（2026-12-18）称 Search API 由 DeepSeek 自研搜索引擎提供；无公开站长提交/爬虫 UA 文档；早期第三方文章称依赖 Bing，以官方口径为准并待日志实测 | 自有爬虫（UA 待实测） | 标准 HTML + 结构化 + `llms.txt`；日志出现 DeepSeek UA 即放行；同时保留 Bing/百度收录作外部兜底；固定问题验证 | P0 |
| 8 | Kimi（月之暗面） | 官方 `kimi.ai/policies/kimi-crawlers`：`Kimi-SearchBot` 建搜索索引、`Kimi-User` 用户触发实时抓取、`KimiBot` 训练；robots 对三者分别控制 | 自有爬虫 | robots 放行 `Kimi-SearchBot`/`Kimi-User`；`KimiBot` 训练型是否屏蔽待 GEO-02；结构化/摘要；固定问题验证 | P1 |
| 9 | 智谱清言 | 官方文档 `docs.bigmodel.cn/cn/guide/tools/web-search`：自研引擎 + 第三方搜狗/夸克；`ChatGLM-Spider` 仅见第三方记录（训练爬虫，待核实） | 依赖外部索引（混合：自研 + 搜狗/夸克） | 确保搜狗/夸克/百度/Bing 收录；放行搜索 UA；`ChatGLM-Spider` 按法务决定（GEO-02）；结构化 | P1 |
| 10 | 讯飞星火 | 联网搜索/搜索问答；未查到公开自有爬虫/索引/站长入口，推测依赖第三方检索或合作（待日志实测） | 依赖外部索引 | 百度/Bing/搜狗收录；标准 HTML + 结构化 + `llms.txt`；固定问题验证 | P2 |
| 11 | MiniMax | `web_search` 服务端工具；未查到公开爬虫/索引/提交入口，推测第三方检索（待实测） | 依赖外部索引 | 同第 10 条；标准 HTML + 结构化；固定问题验证 | P2 |
| 12 | 阶跃星辰（阶跃AI/跃问） | 算法备案/隐私政策称结合网络搜索、知识库检索；未见公开爬虫/提交入口 | 依赖外部索引 | 同第 10 条；标准 HTML + 结构化；固定问题验证 | P2 |
| 13 | 百川（百小应） | 应用介绍称多引擎搜索；未见公开自有爬虫/索引/提交入口 | 依赖外部索引 | 百度/Bing/搜狗收录；标准 HTML + 结构化；固定问题验证 | P2 |
| 14 | 零一万物（万知） | 第三方记录 `YiBot`（训练爬虫，非官方文档）；第三方资讯称 2026-09 停止面向个人业务/API（待核实）；无公开 AI 搜索入口 | 无公开入口 | 不单独适配；标准 HTML + 结构化兜底；`YiBot` 训练型按法务决定（GEO-02）；不做引用验收 | P3 |
| 15 | 天工（昆仑万维） | 天工 AI 搜索/超级智能体；未查到公开爬虫 UA/站长提交入口，索引来源待实测 | 依赖外部索引（待实测） | 百度/Bing/搜狗收录；标准 HTML + 结构化；固定问题验证 | P2 |

**条目数：15 家**（豆包、文心一言/百度 AI 搜索、腾讯元宝、通义千问/夸克、360 纳米、秘塔、DeepSeek、Kimi、智谱清言、讯飞星火、MiniMax、阶跃星辰、百川、零一万物、天工）。

## 4. 分层结论

### 4.1 自有索引（8 家）

**豆包、文心一言/百度 AI 搜索、腾讯元宝、通义千问/夸克、360 纳米、秘塔、DeepSeek、Kimi。**

- 重点配 **robots**：`User-agent: * Allow: /` 保持放行；按矩阵 UA 名单确认不被 blocklist 误拦；`Sitemap: <WEB_BASE_URL>/sitemap.xml` 必须指向正式域名（依赖 WEB-01）。
- 重点配 **sitemap**：仅公开可索引页面（首页、三个列表、详情），`noindex`/未发布/下线不进入；`lastmod` 用内容有效更新时间；超过 5 万条再拆 sitemap index（沿用 D-028，不提前优化）。
- 重点配 **结构化数据**：保持 `Organization`/`WebSite`+`SearchAction`/`BreadcrumbList`/`ItemList`/`Article`/资源 `WebPage`+`CreativeWork`；字段与可见正文一致；摘要/要点写入 `SeoMeta`，供详情页与 `llms.txt` 复用。
- 重点配 **可引用性**：稳定 canonical、`llms.txt` 的标题+链接+摘要、详情页清晰的摘要/要点/相关内容内链；不做 UA 伪装、不做隐藏文本。
- 说明：秘塔、DeepSeek、通义/夸克、元宝的爬虫 UA 尚缺官方完整文档，先按 `*` 放行 + 日志实测补录；若实测证实其依赖外部索引，则自动落入 4.2 的外部索引动作，不改变页面实现。

### 4.2 依赖外部索引（6 家）

**智谱清言（自研 + 搜狗/夸克混合）、讯飞星火、MiniMax、阶跃星辰、百川、天工。**

- 重点做 **百度、Bing 收录**（辅以搜狗/360/夸克）：确保 `Baiduspider`/Bingbot 等可抓取；站长平台提交与收录查询按 GEO-01 待授权后执行。
- 重点做 **页面结构**：唯一 `<title>`、`<meta name="description">`、canonical、`Article`/`CreativeWork`JSON-LD、摘要/要点、相关内链、稳定 URL；不针对单一厂商做页面特化。
- 这类平台多通过第三方检索或合作召回；把资源投入到“可被抓取 + 可被检索 + 可被引用”的通用结构，比猜测私有接口更稳。

### 4.3 暂无公开入口（1 家）

**零一万物（万知）。**

- 只做 **标准 HTML + 结构化数据兜底**（与全站一致），不单独适配、不投入单独验证；不做引用验收。
- `YiBot` 仅作为训练爬虫线索（第三方记录、待核实），是否屏蔽按 GEO-02 法务口径；即使屏蔽也不影响其搜索引用（无公开搜索入口）。

## 5. `web/` 需要暴露的配置项与默认值（与已实现能力对齐，不要求改代码）

### 5.1 已实现配置项

| 配置项 | 默认值 | 当前实现/行为 | 与 GEO 矩阵的关系 |
|---|---|---|---|
| `NUXT_PUBLIC_SITE_URL` | `https://web.example.invalid` | 拼装 canonical/OG/JSON-LD/sitemap/robots/llms/RSS 绝对 URL（`web/.env.example:8-10`、`web/server/utils/site.ts:28`） | **上线前必须替换为正式域名**（WEB-01）；也是 `robots.txt` 中 `Sitemap:` 与提交目标的根 |
| `NUXT_PUBLIC_SITE_NAME` | `星辰微库` | 品牌名；`Organization`/`publisher`/`og:site_name`（`web/server/utils/site.ts:29`） | 品牌词/引用署名一致 |
| `NUXT_PUBLIC_SITE_DESCRIPTION` | `星辰微库，精选素材、资讯与周报。` | `llms.txt` 简介、默认 description（`web/server/utils/site.ts:30`） | 站点级摘要可引用 |
| `NUXT_PUBLIC_AI_CRAWLER_POLICY` | `allow` | 仅写入 `robots.txt` 注释，不直接拦截（`web/server/routes/robots.txt.ts:21`） | 语义配置；实际放行由 `User-agent: *` 与 blocklist 决定 |
| `NUXT_PUBLIC_AI_CRAWLER_BLOCKLIST` | 空 | 逗号分隔 UA；非空时输出 `User-agent: <UA>`+ `Disallow: /`（`web/server/routes/robots.txt.ts:9-29`） | **默认空 = 全部放行**；不得把矩阵中的搜索 UA 误加进去 |
| `NUXT_PUBLIC_ROBOTS_DISALLOW` | `/search,/api/,/account/` | 输出 `Disallow` 路径（`web/server/routes/robots.txt.ts:5-19`） | 保持 `/search` 不索引；公开内容路径不加入 |
| `NUXT_PUBLIC_OG_DEFAULT_IMAGE` | 空 | 默认 OG 图；空时不输出 `og:image`（`web/.env.example:18-19`、`web/composables/usePageSeo.ts:31-32`） | 建议上线前配置品牌默认图（WEB-06），提升分享/引用卡片完整性 |
| `NUXT_PUBLIC_OG_TEMPLATE` | 空 | 模板占位，页面只消费 API `seo.og_image_url`（`web/.env.example:16-17`） | 与 GEO 结构化数据 `image` 字段一致 |
| `NUXT_PUBLIC_H5_ALTERNATE_TEMPLATE` | 空 | 为空不输出 `alternate`（`web/.env.example:30-31`） | 依赖 WEB-03；不影响国内模型抓取 |

### 5.2 爬虫 UA 白名单口径（默认值）

当前实现无独立 `NUXT_PUBLIC_AI_CRAWLER_ALLOWLIST` 配置键；等价默认是 `User-agent: * Allow: /`+ `NUXT_PUBLIC_AI_CRAWLER_BLOCKLIST` 为空 = **全量放行**。下表是矩阵要求的“必须放行”名单，供 robots 核对、日志聚合与后续配置设计使用：

| UA token | 所属/用途 | 默认动作 | 备注 |
|---|---|---|---|
| `Bytespider` | 字节（豆包/头条，搜索 + 训练同 UA） | 放行 | 屏蔽会同时失去豆包/头条收录；训练型取舍见 GEO-02 |
| `Baiduspider` | 百度搜索 | 放行 | 百度 AI 搜索/文心索引基础 |
| `Sogou web spider` | 搜狗搜索/腾讯元宝 | 放行 | 官方帮助仅声明该 token（大小写敏感匹配） |
| `360Spider` | 360 搜索 | 放行 | `360Spider-Image`/`360Spider-Video` 非必需，可按需放行 |
| `Kimi-SearchBot` | Kimi 搜索索引 | 放行 | 官方 crawler 页面明确“屏蔽将导致站点不出现在 Kimi 搜索结果” |
| `Kimi-User` | Kimi 用户触发抓取 | 放行 | 官方说明 robots 可能不直接适用，但不应主动屏蔽 |
| `KimiBot` | Kimi 训练 | 默认放行 | 训练型；是否入 blocklist 待 GEO-02 |
| `ChatGLM-Spider` | 智谱（第三方记录的训练爬虫） | 默认放行/待核实 | 非官方文档 token；不将其视为智谱搜索引用入口 |
| `YiBot` | 零一万物（第三方记录的训练爬虫） | 默认放行/待核实 | 无公开搜索入口；是否屏蔽待 GEO-02 |
| `Quark`/`Qwen` 系 | 夸克/通义（UA 未完整公开） | 由 `*` 放行 | 日志实测到具体 UA 后补录；不得加入 blocklist |
| `DeepSeek` 系 | DeepSeek（UA 未公开） | 由 `*` 放行 | 日志实测到具体 UA 后补录；不得加入 blocklist |
| 通用训练型 UA（非本矩阵重点） | 如 GPTBot/ClaudeBot/CCBot/Google-Extended 等 | 默认不单独处理 | 沿用 WEB-04；若法务要求屏蔽，走 `NUXT_PUBLIC_AI_CRAWLER_BLOCKLIST` |

**配置缺口说明**：若后续需要“显式 UA 白名单分组 + 默认拒绝其余 UA”，需新增 `NUXT_PUBLIC_AI_CRAWLER_ALLOWLIST`（建议默认空 = 沿用 `*` 放行）并改 `robots.txt` 生成逻辑；**本轮不要求改代码**，默认值按现有实现记录，列入 GEO-02 待确认。

### 5.3 sitemap 提交目标与默认值

| 目标 | 入口/方式 | 当前 `web/` 已具备 | 默认/待决 |
|---|---|---|---|
| 百度搜索资源平台 | 站点验证后提交 `https://<WEB_DOMAIN>/sitemap.xml` | 已生成 sitemap；robots 含 `Sitemap:` 声明 | 不自动提交；账号/验证/提交待 GEO-01 |
| 头条搜索站长平台 | `zhanzhang.toutiao.com` 提交 sitemap（豆包/Bytespider） | 同上 | 待 GEO-01 |
| 搜狗站长平台 | `zhanzhang.sogou.com` 提交 sitemap（搜狗/元宝） | 同上 | 待 GEO-01 |
| 360 站长平台 | `zhanzhang.so.com` 提交 sitemap | 同上 | 待 GEO-01 |
| Bing Webmaster Tools | 提交 sitemap；外部索引兜底（DeepSeek 等可能部分依赖） | 同上 | 待 GEO-01 |
| Google Search Console | 可选（海外/通用搜索） | 同上 | 待 GEO-01 |
| 夸克/秘塔/Kimi/DeepSeek/智谱/讯飞等 | 未见公开 sitemap 提交入口 | 依赖自然抓取 + robots + llms.txt | 不设自动提交；以日志/固定问题验证 |

- 默认提交目标配置：`Sitemap: ${NUXT_PUBLIC_SITE_URL}/sitemap.xml`（`web/server/routes/robots.txt.ts:30`），**不自动向任何站长平台提交**；外部提交需要账号与人工操作，见 GEO-01。
- `sitemap.xml` 当前为单文件 `<urlset>`（`web/server/routes/sitemap.xml.ts:49-57`）；首版不提前拆 sitemap index，超过 5 万条再拆（沿用 D-028）。

### 5.4 结构化数据字段（已实现，无需改代码）

| 类型/位置 | 已实现字段 | 数据来源 | 说明 |
|---|---|---|---|
| `Organization`（全站） | `@context`, `@type`, `name`, `url` | `site.siteName`/`site.siteUrl`（`web/shared/seo-core.ts:133-140`、`web/app.vue:8`、`web/composables/usePageSeo.ts:77-94`） | 未输出 `logo`/`sameAs`；当前无品牌图/官方账号配置，不编造 |
| `WebSite`+ `SearchAction`（首页） | `name`, `url`, `inLanguage=zh-CN`, `potentialAction.target.urlTemplate=<site>/search?keyword={search_term_string}`, `query-input` | 站点配置（`web/shared/seo-core.ts:142-159`、`web/pages/index.vue:134-140`） | `/search` 页面 `noindex`，但 SearchAction 指向的 URL 可用 |
| `BreadcrumbList`（列表/详情） | `itemListElement[].position/name/item` | 页面路由/标题（`web/shared/seo-core.ts:166-177`） | 与可见面包屑一致 |
| `ItemList`（列表页） | `name`, `itemListElement[].position/url/name` | 列表 API（`web/shared/seo-core.ts:184-198`、`web/pages/resources/index.vue:64-78` 等） | 仅公开列表项 |
| `Article`（资讯/周报详情） | `headline`, `description`, `image`, `datePublished`, `dateModified`, `author`（Person/Organization）, `publisher`, `mainEntityOfPage.@id`, `url`, `inLanguage=zh-CN` | `SeoMeta`+ 详情 API（`web/shared/seo-core.ts:212-238`、`web/pages/articles/[slug].vue:59-82`、`web/pages/weeklies/[slug].vue:59-82`） | 日期 RFC3339；无值时省略空属性 |
| 资源详情 `WebPage`+ `CreativeWork` | `name`, `description`, `image`, `datePublished`, `dateModified`, `author`, `publisher`, `mainEntityOfPage.@id`, `url`, `keywords`, `inLanguage=zh-CN` | `SeoMeta`+ 资源 API（`web/shared/seo-core.ts:253-279`、`web/pages/resources/[slug].vue:310-332`） | `keywords` 取资源标签；付费资源不输出未解锁正文/下载地址 |
| 页面 meta | `<title>`, `description`, `canonical`, `robots`（`index,follow`/`noindex,follow`）, `og:*`, `twitter:*`, `article:published_time`/`modified_time` | `usePageSeo`（`web/composables/usePageSeo.ts:35-57`） | `canonical` 绝对 URL；`noindex` 仅影响索引，不影响访问 |
| 契约字段 | `seo_title`, `seo_description`, `summary`, `key_points`, `related_links`, `author_name`, `source_name`, `source_url`, `canonical_path`, `og_image_url`, `noindex`, `content_updated_at` | `SeoMeta`（`openapi.yaml:2013-2078`）；管理端 `SeoProfile`（`contracts/admin.yaml:7789-7906`） | 本轮不新增字段；自动生成规则沿用 D-028 §3.2 |

**字段/输出约束**：缺失字段不输出空属性（`web/shared/seo-core.ts:122-131`）；JSON-LD `<` 转义为 `\u003c`（`:46-49`）；不输出隐藏 markdown/不伪装 UA；`noindex=1` 从 sitemap/llms 排除但仍可访问；未解锁内容不进入结构化数据。

## 6. 验证方法（每家可执行，写清验收口径）

### 6.1 通用前置检查（上线前必须全过）

```bash
# 1) robots 与 Sitemap 声明
curl -sS https://<WEB_DOMAIN>/robots.txt
# 2) sitemap 可访问且包含待测 URL
curl -sS https://<WEB_DOMAIN>/sitemap.xml | grep -E '<loc>|<lastmod>'
# 3) llms.txt 可访问且包含摘要/引用说明
curl -sS https://<WEB_DOMAIN>/llms.txt | head -40
# 4) 详情页 head 与 JSON-LD
curl -sS https://<WEB_DOMAIN>/resources/<slug> | grep -E '<title>|rel="canonical"|application/ld\+json'
```

**L1 技术验收（全部满足）**：
- `robots.txt` 返回 200，含 `User-agent: *`、`Allow: /`、`Sitemap: https://<WEB_DOMAIN>/sitemap.xml`；矩阵“必须放行”UA 未出现在 `Disallow: /` 分组；
- `sitemap.xml` 返回 200 且 XML 合法，含首页/列表/测试详情 URL；`noindex`、`/search`、未发布/下线内容不出现；
- 详情页返回 200，含唯一 `<title>`、`meta description`、`rel=canonical`（绝对 URL）、`robots`、至少一个可解析的 `application/ld+json`；
- `/search` 输出 `noindex`；`llms.txt`200 且只列公开可索引内容；
- JSON-LD 用 schema.org 校验器/JSON.parse 校验通过，字段值与页面可见内容一致；付费/未解锁内容不出现在结构化数据中。

### 6.2 逐家检查表

| 平台 | 收录/索引检查（可执行） | 固定问题引用测试 | 日志 UA 命中检查 | 验收口径 |
|---|---|---|---|---|
| 豆包 | 头条搜索 `https://so.toutiao.com/search?keyword=site%3A<WEB_DOMAIN>`；看是否出现本站 URL | 豆包问“星辰微库是什么/某篇资讯标题讲了什么” | 访问日志过滤 `Bytespider`，看 `robots.txt`/`sitemap.xml`/详情页是否 200 | L2：7–14 天内日志出现 `Bytespider`200；L3：头条 `site:`≥1 或站长平台有收录；L4：固定问题至少 1 条引用本站公开 URL 且摘要一致（观察项） |
| 文心一言/百度 AI 搜索 | 百度搜索 `site:<WEB_DOMAIN>`；百度搜索资源平台抓取诊断/索引量（需账号，GEO-01） | 文心/百度 AI 搜索问固定问题 | 过滤 `Baiduspider`，确认 200 且抓取 sitemap | L2：日志 `Baiduspider`200；L3：百度 `site:`≥1；L4：固定问题引用观察 |
| 腾讯元宝 | 元宝搜索 `so.qq.com` 与搜狗搜索 `site:<WEB_DOMAIN>` | 元宝问固定问题 | 过滤 `Sogou web spider` 及实测元宝 UA | L2：日志命中 200；L3：元宝/搜狗 `site:`≥1；L4：固定问题引用观察 |
| 通义千问/夸克 | 夸克搜索 `site:<WEB_DOMAIN>` | 通义/夸克问固定问题 | 过滤 `Quark`/`Qwen` 系 UA（以实测为准） | L2：日志命中或 `*` 正常 200；L3：夸克 `site:`≥1；L4：固定问题引用观察 |
| 360 纳米 | 360 搜索 `https://www.so.com/s?q=site%3A<WEB_DOMAIN>`；360 站长平台（需账号） | 360 纳米问固定问题 | 过滤 `360Spider` | L2：日志 `360Spider`200；L3：360 `site:`≥1；L4：固定问题引用观察 |
| 秘塔 | 秘塔搜索固定问题 + 域名限定（若支持 `site:` 语法） | 秘塔问固定问题，检查引用链接 | 检查非浏览器 UA 样本（UA 未公开，保留原始 UA） | L2：日志出现候选 UA 且 200（无则记录）；L3/L4：固定问题引用观察；不因 0 引用判技术失败 |
| DeepSeek | 固定问题（开启联网搜索）；同时看 Bing `site:<WEB_DOMAIN>` 兜底 | DeepSeek 问固定问题，检查引用 URL | 过滤 `DeepSeek` 相关 UA（待实测） | L2：日志候选 UA 200；L3：Bing/百度 `site:`≥1；L4：固定问题引用观察 |
| Kimi | Kimi 搜索 `site:<WEB_DOMAIN>` 或固定问题 | Kimi 问固定问题，检查引用链接 | 过滤 `Kimi-SearchBot`、`Kimi-User`、`KimiBot` | L2：`Kimi-SearchBot`/`Kimi-User`200；L3/L4：搜索可见 + 固定问题引用观察 |
| 智谱清言 | 搜狗/夸克/百度 `site:<WEB_DOMAIN>` | 智谱清言问固定问题 | 过滤 `ChatGLM-Spider`（训练，非引用） | L2：外部索引爬虫 200；L3：搜狗/夸克/百度 `site:`≥1；L4：固定问题引用观察 |
| 讯飞星火 | 百度/Bing `site:<WEB_DOMAIN>` | 星火问固定问题 | 记录未知 UA 样本 | L3：百度/Bing `site:`≥1；L4：固定问题引用观察 |
| MiniMax | 百度/Bing `site:<WEB_DOMAIN>` | MiniMax 问固定问题 | 记录未知 UA 样本 | L3：百度/Bing `site:`≥1；L4：固定问题引用观察 |
| 阶跃星辰 | 百度/Bing `site:<WEB_DOMAIN>` | 阶跃AI 问固定问题 | 记录未知 UA 样本 | L3：百度/Bing `site:`≥1；L4：固定问题引用观察 |
| 百川 | 百度/Bing `site:<WEB_DOMAIN>` | 百小应问固定问题 | 记录未知 UA 样本 | L3：百度/Bing `site:`≥1；L4：固定问题引用观察 |
| 零一万物 | 百度/Bing `site:<WEB_DOMAIN>`（仅外部兜底） | 不做（无公开入口） | 可选过滤 `YiBot`（训练） | 仅 L1 标准 HTML/JSON-LD 通过；不设 L3/L4 |
| 天工 | 百度/Bing `site:<WEB_DOMAIN>` | 天工问固定问题 | 记录未知 UA 样本 | L3：百度/Bing `site:`≥1；L4：固定问题引用观察 |

### 6.3 固定问题集与记录口径（统一 10 题）

1. 星辰微库是什么？主要提供什么内容？
2. 星辰微库有哪些素材分类/最新素材？
3. 取 3 篇已发布资讯标题，分别问“这篇资讯讲了什么？”
4. 取 2 期周报标题，问“本期周报要点是什么？”
5. 取 2 个公开资源标题，问“这个资源是什么、如何获取？”
6. 直接问“星辰微库官网/站点是什么？”（品牌词 + 域名）

记录字段：平台、日期、问题编号、是否出现本站品牌/URL、引用 URL 是否为 canonical、引用摘要是否与页面一致、是否引用未解锁/付费正文（必须为“否”）。

**验收口径**：
- L2 抓取：A 层（自有索引）上线后 7–14 天内日志出现目标 UA 且返回 200（CDN/WAF 日志同等有效）；B 层至少外部索引爬虫（`Baiduspider`/Bingbot 等）200；C 层不要求。
- L3 索引：A/B 层上线后 14–30 天内对应 `site:` 查询 ≥1 条或站长平台索引量 >0；sitemap 中测试 URL 可被检索。
- L4 引用（观察项）：上线后 30 天按固定问题集记录；P0 至少 1 条回答出现本站公开 URL 且引用内容与页面一致；P1/P2 记录基线，不设硬性引用数量；**0 引用不判定技术失败**，按内容质量/收录/结构复盘；不承诺排名或引用收益（沿用 D-028 §3.4）。
- 合规红线：任何平台不得引用未解锁/付费正文或下载地址；发现即视为内容暴露问题，按 D-028/安全流程处理。

### 6.4 日志检查命令示例

```bash
# 按 UA 统计命中（路径按实际访问日志/CDN 日志替换）
grep -Ei 'Bytespider|Baiduspider|Sogou web spider|360Spider|Kimi-(SearchBot|User|Bot)|ChatGLM-Spider|YiBot|Quark|Qwen|DeepSeek' access.log \
  | awk '{print $9, $12}' | sort | uniq -c | sort -nr | head -40
# 检查 robots/sitemap 被抓
grep -Ei 'robots\.txt|sitemap\.xml|llms\.txt' access.log | head -20
```

**日志验收**：目标 UA 请求状态码为 200（非 403/429/5xx）；`robots.txt`/`sitemap.xml` 被成功抓取；未识别 UA 保留原始 UA 样本，用于回填矩阵“UA 待实测”项。

## 7. 待决事项（不替用户拍板，写入 `待决事项.md`§27）

| 编号 | 事项 | 说明 | 默认/建议 | 阻塞级别 |
|---|---|---|---|---|
| GEO-01 | 站长平台账号与主动提交收录 | 百度搜索资源平台、头条搜索站长平台、搜狗站长平台、360 站长平台、Bing Webmaster Tools、Google Search Console 的站点验证、sitemap 提交、URL 推送/抓取诊断；可能需要账号、人工操作与配额 | 默认不自动提交、不申请账号；待用户授权/预算后执行 | 后续（上线前/上线后 14 天内） |
| GEO-02 | UA 白名单与训练型爬虫策略 | 是否新增显式 `NUXT_PUBLIC_AI_CRAWLER_ALLOWLIST`；是否屏蔽 `KimiBot`/`ChatGLM-Spider`/`YiBot` 及通用训练 UA；`Bytespider` 搜索+训练同 UA 的取舍；需法务/用户确认 | 默认保持 `User-agent: * Allow: /`+ blocklist 空（全放行）；不擅自屏蔽 | 后续（上线前，涉及法务） |
| GEO-03 | 付费排名/广告/商业 GEO 服务 | 买排名、信息流、AI 搜索广告、第三方监测/代运营等涉及预算的动作 | 不纳入本轮；不采购；待用户决策 | 后续（运营预算事项） |
| GEO-04 | 引用监测账号、频率与工具 | 固定问题集在豆包/文心/元宝/通义/夸克/DeepSeek/Kimi 等产品的账号测试、人工抽样频率、是否采购第三方监测工具 | 默认人工月度抽样、不采购工具；待确认账号与人力 | 后续（上线后持续） |

> 说明：WEB 正式域名与证书仍归 `WEB-01`，本轮不重复立项；`robots`/`sitemap` 的域名替换依赖 WEB-01。

## 8. 影响面、边界与回退

- 新增/修改文件：
  - 新增 `docs/02-进度&过程管理文档/ADR-D-031-国内大模型GEO覆盖矩阵.md`（本文件）
  - `docs/02-进度&过程管理文档/决策台账.md`（D-031 行与详情）
  - `docs/02-进度&过程管理文档/待决事项.md`（§27 GEO-01~GEO-04）
  - `docs/02-进度&过程管理文档/ADR-D-028-WEB-SEO-GEO发布出口.md`（仅加 D-031 交叉引用）
  - `contracts/README.md`（仅补 D-031 说明，不改契约版本/字段）
- 未改：`server/`、`admin/`、`ZWXC-Star/`、`web/`、`tests/`、`xcwk-server/`、原型目录；未改 `openapi.yaml`/`contracts/admin.yaml`/DDL；未写代码、未跑构建、未 push。
- 回退：`git revert` 本分支提交；仅文档与说明变更，无运行时/数据/契约风险。

## 9. 证据来源（2026-12-18 核对；第三方/未实测项已标注）

- Kimi Crawlers 官方说明：https://www.kimi.ai/policies/kimi-crawlers
- DeepSeek Search & Fetch 官方文档：https://api-docs.deepseek.com/zh-cn/guides/search/
- 智谱联网搜索官方文档：https://docs.bigmodel.cn/cn/guide/tools/web-search
- 360 搜索 Robots 协议支持（官方帮助）：https://www.so.com/help/help_3_2.html
- 腾讯云元宝搜索服务条款：https://cloud.tencent.com/document/product/301/122448
- 阿里云 API 网关联网搜索（夸克搜索引擎）：https://help.aliyun.com/zh/api-gateway/ai-gateway/user-guide/networked-search
- 百度 Baiduspider UA 官方说明：https://www.baidu.com/search/spider.html
- 第三方 UA/索引线索（仅作线索，需日志实测）：Bytespider（`bytespider.bytedance.com` 相关公开 UA 记录）、`Qwen-Analyzer`、`ChatGLM-Spider`、`YiBot`、零一万物业务调整资讯。

> 本 ADR 不把第三方检索来源判断写成契约字段或代码分支；所有“待实测/待核实”项以本站日志与产品实测回填，矩阵分层动作不变。
