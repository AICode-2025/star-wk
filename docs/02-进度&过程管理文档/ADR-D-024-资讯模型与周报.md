# ADR D-024 · 资讯独立 `article` 模型、周报与会员结构

> **分支口径（D-029）**：历史上曾按阶段使用集成分支口径，已于 D-029 废弃；现行 `main` 为唯一长驻主干与发布分支，开发从 `main` 开短期分支，发布以 tag（`vX.Y.Z`）标记。以下历史记录保留决策事实，不改写。

> **日期**：2026-12-18
> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **契约版本**：`contracts/admin.yaml` `1.0.0-stage3`（破坏性变更，主版本递增）；`openapi.yaml` `1.7.0-stage3`（新增只读端点，次版本递增）
> **状态**：已批准（用户 2026-12-18 拍板）

---

## 1. 背景与现状证据

- 项目定位为「素材 + 资讯 + 知识付费」三主线（`docs/02-进度&过程管理文档/决策台账.md` D-021）；资讯落库模型、C 端入口、付费与合规原登记为 `NEWS-01`~`NEWS-04`（`docs/02-进度&过程管理文档/待决事项.md`§22）。
- 「得到大脑素材转资源草稿」已实现：
  - 契约 `contracts/admin.yaml`（基线 `0.8.0-stage3`）`POST /biji/items/{knowledge_id}/convert`、`POST /biji/items/convert-batch` 返回 `resource_id`，草稿写入 `resource`（`type=link`、`extra.subtype=info_gap`、`source_type=import_biji`、`source_ref=<knowledge_id>`，正文写 `extra.content`/`extra.content_html`）。
  - 后端 `server/app/service/BijiConvertService.php:14,25-40,110-184` 写 `resource`，幂等依赖 `resource.biji_source_key` 唯一索引；路由 `server/route/app.php:220-221`。
  - 迁移 `server/database/migrations/20261218_0019_add_resource_biji_source_key.sql:2,8-22` 为 `resource` 增加生成列与唯一索引；DDL 真源 `contracts/db/core-12.sql:61,76` 同步该列。
- 现有 `resource` 模型面向可下载素材（`storage_kind=hosted|link_only`、`resource_asset`、签名下载），无资讯/文章类型；`ResourceType` 枚举无文章（`openapi.yaml` 资源枚举、`contracts/admin.yaml` `Resource.type`），资讯正文只能塞入 `extra.content`，检索、轻编辑、周报期号、状态机与列表口径都不匹配。
- C 端四 tab 已改为 首页 / 素材 / 资讯 / 我的（`ZWXC-Star/pages.json:66-71`、`ZWXC-Star/components/app-tabbar/app-tabbar.uvue:50-77`）；历史集成基线中资讯 tab 曾指向 `pages/topic/index`，用户 2026-12-18 定案 B：资讯 tab 使用 `pages/article/index`、不改页面，专题页 `pages/topic/index` 保留但不再作为 tab（D-025）；`openapi.yaml` 的专题/资讯端点演进见 D-035 与契约文件，旧 1.1.0 `/SucaiTopic/*` 已移除。

用户 2026-12-18 拍板：

1. 资讯独立建 `article` 模型；得到大脑转换目标改为 `article` 草稿；`resource` 只做可下载素材。
2. 周报 = 每周一篇 `article`+ 一个聚合页；入口在资讯 tab 顶部固定位、不占 tab；聚合页先按期号列出；是否自动收集当周文章给最省方案。
3. 轻编辑用 Markdown 正文 + 预览；后台字段：标题、摘要、封面、标签、Markdown 正文、预览、发布。
4. 会员先定结构不定价：免费用户每日限量下载、年卡主推、月卡补充、体验会员占位。

---

## 2. 资讯模型选型

| 方案 | 做法 | 利 | 弊/代价 | 结论 |
|---|---|---|---|---|
| A. 复用 `resource` 加资讯类型 | 新增 `type=article`，正文继续放 `extra.content`，周报用 `extra.issue_no` | 复用资源 CRUD、发布、列表、搜索；少一张表 | 污染可下载素材模型（`storage_kind`/下载/资产/权益语义）；`ResourceType` 需扩展且后台/前端筛选要排除资讯；周报期号/周期/Markdown 字段埋在 JSON 不可索引；资讯与素材列表/检索/报表口径纠缠；与用户「resource 只做可下载素材」冲突 | 否 |
| B. 独立 `article` 表（**选定**） | 新增 `article`，字段按资讯/周报建模；`resource` 只做可下载素材；资讯端点独立 | 字段与状态机贴合内容模型；列表/详情/周报查询可索引；与素材解耦；后续付费/权益映射可独立演进；后台轻编辑简单 | 新增 1 张表 + 1 个迁移；需新增后台与 C 端资讯/周报端点；标签暂用 JSON 数组（不建关联表）；资讯与素材不共用分类/搜索；旧 resource 转换端点需改造 | **选定** |
| C. `resource` 不改类型仅用 `extra` 标记 | 仍写 `resource`，仅靠 `extra.kind=article` 区分 | 零 DDL | 枚举/检索/列表歧义最大，无法用索引保证周报期号唯一 | 否 |

**选定 B 的理由**：用户已明确「资讯独立建 `article` 模型、`resource` 只做可下载素材」；独立表能用唯一键 `(type, issue_no)` 约束周报期号、用 `(type, status, published_at)` 支撑列表，并让 `content_md`/`content_html` 成为显式列而不是 JSON 键。

**代价与边界**：

- 资讯与素材不共用分类/标签关联表；首版 `article.tags` 为 JSON 字符串数组（轻编辑够用），若后续需要标签管理/聚合筛选，另评审 `article_tag_rel`。
- 首版资讯不做付费墙（用户「会员先定结构不定价」；`openapi.yaml` 列表/详情仅返回已发布文章）；后续若资讯付费，需单独 ADR 定义 `article` 与 `order.biz_type`/`entitlement` 的映射，不直接复用 `resource_id`。
- 无历史数据迁移（项目未上线，AGENTS 一）；基线中已存在的开发期 resource 草稿不迁移，保持原样或人工清理。

---

## 3. `article` 表与迁移设计

DDL 真源：`contracts/db/core-12.sql:231-256`（第 13 节）；迁移：`server/database/migrations/20261218_0020_create_article_table.sql:5-31`（幂等 `CREATE TABLE IF NOT EXISTS`+ `INSERT IGNORE schema_migrations`，无 `DROP`/`TRUNCATE`/`DELETE`，无 `app_id`/`tenant_id`）。

| 字段 | 类型 | 说明 |
|---|---|---|
| `article_id` | BIGINT PK AI | 文章/周报主键 |
| `type` | VARCHAR(16) | `article` 资讯 / `weekly` 周报（默认 `article`） |
| `issue_no` | VARCHAR(32) NULL | 周报期号（`type=weekly` 必填，如 `2026-W51`；`type=article` 为 NULL）；唯一键 `(type, issue_no)` |
| `period_start`/ `period_end` | DATE NULL | 周报覆盖周期（周报成对校验） |
| `title`/ `summary` | VARCHAR(255) / VARCHAR(500) | 标题 / 摘要 |
| `cover_key` | VARCHAR(512) | 封面对象存储 key（COS 私有桶；接口输出 `cover_url` 短时签名 URL） |
| `tags` | JSON NULL | 标签字符串数组（首版轻量存储） |
| `content_md` | MEDIUMTEXT | Markdown 正文（后台编辑真源） |
| `content_html` | MEDIUMTEXT NULL | 服务端由 `content_md` 渲染的 HTML（C 端详情输出） |
| `status` | VARCHAR(16) | `draft`/ `published`/ `offline`（D-022 不设独立审核，发布直接生效） |
| `source_type` | VARCHAR(32) | `manual` 手工创建 / `import_biji` 得到大脑转换 |
| `source_ref` | VARCHAR(512) | 来源引用（`import_biji` 时为 `knowledge_item.knowledge_id` 字符串） |
| `biji_source_key` | VARCHAR(560) 生成列 | 仅 `source_type=import_biji` 非空，值 `import_biji:<source_ref>`；唯一键 `uk_article_biji_source_key` 保证重复转换幂等 |
| `published_at` | DATETIME NULL | 发布时间（`draft`/`offline` 发布时写入；已发布幂等返回不重置） |
| `created_at`/ `updated_at` | DATETIME | 创建/更新时间 |

索引：`PRIMARY KEY(article_id)`、`UNIQUE KEY uk_article_type_issue_no(type, issue_no)`、`UNIQUE KEY uk_article_biji_source_key(biji_source_key)`、`KEY idx_type_status_published(type, status, published_at)`、`KEY idx_updated_at(updated_at)`。

> 迁移文件位于 `server/database/migrations/` 是交付「DDL 与迁移一致」所必需的 schema 文件（非业务代码）；本轮未改任何 PHP/TS 业务实现。

---

## 4. 已合 `resource` 转换端点与 `resource.biji_source_key` 的处置

| 方案 | 做法 | 利 | 弊/代价 | 结论 |
|---|---|---|---|---|
| A. 保留旧 resource 转换端点 + 新增 article 转换端点 | 两条链路并存，或一次转换双写 `resource` 与 `article` | 旧后台前端/脚本短期不破 | **双写/双真源**，违反用户「不要默认双写」与资讯链路验收 A5；转换结果分散两表，清理与对账成本高 | 否 |
| B. 原地改造同一端点改落 `article`（**推荐**） | 保留 `POST /biji/items/{knowledge_id}/convert` 与 `POST /biji/items/convert-batch` 的 path/operationId，转换目标改 `article` 草稿；响应 `resource_id` 改 `article_id`（批量项 `resource_id` 改 `article_id`）；不写 `resource` | 单一真源、无第二套端点；后台只需改字段名与跳转；审计统一为 `article.create` | **破坏性契约变更**：`contracts/admin.yaml` 升主版本 `0.8.0-stage3 → 1.0.0-stage3`；后台前端与后端需同批改造（本轮只改契约，`x-status` 回退 `planned`）；已有开发期 resource 草稿不迁移 | **推荐** |
| C. 迁移既有 resource 草稿到 article 后废弃旧端点 | 先写一次性数据迁移把 `source_type=import_biji` 的 resource 草稿转成 article，再切端点 | 旧草稿可保留 | 项目未上线、无历史数据迁移口径（AGENTS 一）；需双读/回滚窗口与额外迁移脚本；开发期数据无保留价值 | 否 |

**推荐 B 的执行口径**：

1. 契约（本次已落）：`contracts/admin.yaml:3667-3790` 两条转换端点改为落 `article` 草稿、响应 `article_id`、`x-status: implemented`；Schema `BijiConvertResult`/`BijiConvertBatchItem` 字段 `resource_id → article_id`（`contracts/admin.yaml:10027-10105`）。
2. 后端（后续任务，本次未改）：`BijiConvertService` 改写入 `article`（`type=article`、`status=draft`、`source_type=import_biji`、`source_ref=<knowledge_id>`，标题/摘要/正文来自 `knowledge_item`，`content_md`/`content_html` 同步生成并净化），幂等改由 `article.biji_source_key` 兜底；**重复转换不覆盖既有内容/状态，返回既有文章当前状态（`draft|published|offline`）**，不重复写审计；审计写 `article.create`（对象 `article`）；路由 path 不变。
3. 后台前端（后续任务）：转换成功跳转/提示由 `resource_id` 改为 `article_id`；资讯列表/详情页接入新端点。
4. `resource.biji_source_key`：**停止写入并标记废弃**。旧列是生成列 + 唯一索引（`contracts/db/core-12.sql:61,76`、迁移 `20261218_0019`），新逻辑不再产生 `source_type=import_biji` 的 `resource` 行，保留期间无写入副作用；移除列/索引属于删列，按 AGENTS §5.6 走 ADR + 人工审批的独立迁移（不得在自动流程 `DROP`），建议在资讯实现合入后下一清理批次处理，并同步从 `contracts/db/core-12.sql` 删除该列定义。不保留旧 resource 转换语义。

---

## 5. 周报与「是否自动收集当周文章」

**周报定义**：每周一篇 `article`（`type=weekly`、`issue_no` 唯一、`period_start/period_end` 覆盖周期）+ 一个聚合页（`GET /weeklies` 按 `issue_no` 倒序列出）。入口固定在 C 端资讯 tab 顶部（不占 tab，D-025）。

| 方案 | 做法 | 利 | 弊/代价 | 结论 |
|---|---|---|---|---|
| A. 自动收集当周文章 | 新增关联表（或 `article.related_article_ids JSON`）+ 定时任务按 `period_start/end` 收集当周已发布 `type=article`，生成/更新周报草稿 | 周报自动汇总，运营省事 | 需新表/字段、cron/worker、发布/下线/编辑后的重算与去重、与人工编辑的覆盖冲突、失败重试与审计；4C4G 单机运维成本增加；首版周报量小，收益低 | 否（后续按需另 ADR） |
| B. 不自动收集，运营轻编辑周报（**选定，最省**） | 周报就是一篇 `type=weekly` 的 article，运营在后台用 Markdown 编写/粘贴当周文章链接与摘要；聚合页只查 `type=weekly AND status=published ORDER BY issue_no DESC` | 零新表、零定时任务、零额外后端服务；与轻编辑同一条链路；契约/实现最简单；周报内容可控 | 每周需运营手工编辑一次；周报与当周文章无机器关联，文章后续下线不会自动更新周报 | **选定** |
| C. 纯手工无聚合页 | 不做聚合查询，周报散落在资讯列表 | 实现最少 | 用户明确要聚合页按期号列出 | 否 |

**后续演进**：若运营需要自动汇总，可在 `article` 增加 `related_article_ids JSON`（或独立关联表）+ `job_type=weekly_collect` 任务生成草稿，另走 ADR 与契约升版；本轮不预建。

---

## 6. 轻编辑（Markdown + 预览）与后台字段

- 后台字段映射：标题 `title`、摘要 `summary`、封面 `cover_key`（输出 `cover_url`）、标签 `tags[]`、Markdown 正文 `content_md`、预览（`POST /articles/preview` 返回 `content_html`，与发布渲染同一实现）、发布/下线（`POST /articles/{article_id}/publish|offline`）。
- `content_md` 为真源，`content_html` 由服务端渲染、按 XSS 白名单净化后落库，C 端只读 `content_html`（`openapi.yaml:3403-3503`），不返回 Markdown 源文；创建/更新 `content_md` 时同步重渲染。净化白名单：允许标签 `p, br, h1-h6, strong, em, del, code, pre, blockquote, ul, ol, li, a, img, hr, table, thead, tbody, tr, th, td, sup, sub`，允许属性仅 `a[href,title,rel,target]`（`href` 仅 `http:`/`https:`/`mailto:` 或站内相对路径，`_blank` 强制 `rel="noopener noreferrer"`）、`img[src,alt,title]`（`http:`/`https:` 或站内/已签名地址）、`code[class]`（仅 `language-*`）、`th/td[colspan,rowspan,align]`、`ol[start]`；`<script>`/`<style>`（连同内容）、`<iframe>/<object>/<embed>/<form>/<meta>/<link>/<base>/<svg>/<math>`、全部 `on*` 事件属性、`style` 属性与注释移除；`javascript:`/`vbscript:`/`data:` 链接一律移除或转义为纯文本；预览与落库共用同一净化实现，失败 fail-closed（契约见 `contracts/admin.yaml` `Article.content_html`/`ArticlePreviewData.content_html`、`openapi.yaml` `ArticleDetail.content_html`）。
- 状态机沿用 D-022：`draft → published`、`published → offline`、`offline → published`；已 `published` 再次发布幂等；`offline`/`draft` 发布写 `published_at`；不设审核步骤，不生成 `publish_task`（资讯走 API 实时下发），写审计 `article.create/update/publish/offline`。

---

## 7. 会员结构（先定结构不定价）

- **结构已定（用户拍板）**：免费用户每日限量下载；年卡主推；月卡补充；体验会员占位。
- **不新增定价/额度字段**：沿用 `vip_plan` 既有周期字段（`duration_value`/`duration_unit`/`is_lifetime`，见 `server/database/migrations/20261217_0015_decisions_20261217.sql`、`contracts/db/core-12.sql` `vip_plan`）表达年卡/月卡/体验会员；具体价格（MEMBER-02）、每月免费额度数量（MEMBER-04）、免费用户每日下载次数与体验会员周期/权益边界由运营补齐，未配置前不得写死或编造。
- **契约影响**：本版本不改 `MembershipPlan` 与既有会员接口；免费用户每日下载限量属于后续权益/限流实现，需先补数值与消耗口径（见 `待决事项.md`§22 `NEWS-05`），本轮仅登记结构。

---

## 8. 契约变更摘要与计数

| 契约 | 版本 | 变更 | 计数 |
|---|---|---|---|
| `contracts/admin.yaml` | `0.8.0-stage3 → 1.0.0-stage3` | 新增 Article/Weekly 端点与 Schema、权限码 3 个（共 26 码）、审计动作 4 个/对象 1 个；Biji 转换改落 article（`resource_id → article_id`）；2026-12-18 收口：10 个 article/convert 端点 `x-status: implemented`、`content_html`XSS 白名单、重复转换返回当前状态 `draft|published|offline` | 93 paths / 118 ops（114 implemented / 4 planned） |
| `openapi.yaml` | `1.6.0-stage3 → 1.7.0-stage3` | 新增 `GET /articles`、`GET /articles/{article_id}`、`GET /weeklies`、`GET /weeklies/{article_id}` 与 Article Schema；2026-12-18 收口：4 个端点 `x-status: implemented`、`ArticleDetail.content_html` 写入 XSS 白名单 | 32 paths / 34 ops（34 implemented / 0 planned） |

- C 端不复用旧专题接口：当前 `openapi.yaml` 无专题 path，旧 `/SucaiTopic/*` 已在 1.2.0-stage1a 移除；资讯/周报为新增只读端点（`openapi.yaml:1513-1664`、`openapi.yaml:3403-3503`）。
- 权限码：`article.view`/`article.edit`/`article.publish`（新增 3 个，共 26 码，与 `PermissionCode.enum` 一致，运营默认持有）；错误码不新增，沿用 `40001/40002/40301/40401/40901/40902/50000`。
- `contracts/README.md` 计数与版本已同步。

---

## 9. 后果、风险与回退

**正面**：资讯字段/状态/周报期号可索引；素材与资讯解耦；转换单真源无双写；轻编辑链路最小（Markdown + 预览 + 直接发布）；会员结构可先用现有 `vip_plan` 表达，不被定价阻塞。

**代价与风险**：

1. 管理端契约破坏性升主版本（`1.0.0-stage3`），后端转换与后台前端需按新字段 `article_id` 同批改造；改造完成前转换端点 `x-status: planned`，旧实现仍按 resource 运行，存在契约-实现短期不一致。
2. `article.tags` JSON 数组不便于标签聚合；后续如需标签管理需另评审关联表。
3. 周报不自动收集，依赖运营每周编辑；文章下线不会自动更新周报内容。
4. `resource.biji_source_key` 在清理迁移前仍保留在 `resource` 表（已停止新写入）；清理需人工审批迁移。
5. 免费用户每日下载限量、会员价格/体验会员周期尚未有数值，需运营补参数后方可上线收费/限流逻辑。

**回退方式**：`git revert` 本分支提交即可恢复 `0.8.0-stage3`/`1.6.0-stage3` 契约与旧 DDL/文档；`article` 为新表迁移，回退代码不删除表（空表无数据风险）；旧 resource 转换实现本轮未改，回退无运行时代码影响。

**验证**：PyYAML 解析两份契约通过；`$ref` 无悬空；operationId 无重复；管理端 93 paths/118 ops（114 implemented/4 planned）、C 端 32 paths/34 ops（34 implemented/0 planned）；`contracts/db/core-12.sql` `article` 与迁移 `20261218_0020` 字段逐项一致；未运行 PHP/MySQL 运行态、契约 lint CLI 与前端编译（本轮只改 docs/contracts + 迁移 SQL）。

**后续实现清单（本轮不做）**：后端 `article` 模型/服务/控制器/路由与权限种子；`BijiConvertService` 改落 article；后台资讯/周报页面；C 端资讯 tab 页面、周报顶部固定入口与聚合页；`resource.biji_source_key` 清理迁移（人工审批）；会员每日下载限量/价格参数补齐。
