# ADR D-033 · 内容手动发布（素材 / 资讯 / 周报）（2026-12-18）

> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **关联契约**：`contracts/admin.yaml` `1.6.0-stage3 → 1.7.0-stage3`（新增 3 path / 4 op，均 `planned`）；C 端 `openapi.yaml` 本轮不变（`1.11.0-stage3`）
> **DDL**：无新增表、无核心表结构变更、无迁移；复用既有 `job`/`job_item`（`job_type=content_publish`）
> **边界**：只改 `docs/`、`contracts/admin.yaml`、`contracts/README.md`；不改 `server/app`、`admin/`、`ZWXC-Star/`、`web/`、`tests/`、`xcwk-server/`、原型目录，不写业务代码，不跑构建，不 push。

## 1. 背景与目标

运营需要补齐后台最基础的**内容手动发布能力**：对素材（`resource`）、资讯（`article`）、周报（`weekly`，复用 `article.type=weekly`）三类内容，能够手动发布、下线、重新发布，并查看任务状态与逐条成功/失败原因。发布前合规沿用 D-027，下线不撤销用户权益，SEO 手动覆盖确认已有写入口即可，不重复造接口、不新增权限码。

**用户要求（原文口径）**
- 单条与批量发布：按内容类型 + id 列表 + 渠道列表创建发布任务，支持 `Idempotency-Key`。
- 下线与重新发布：复用现有下架语义，不撤销用户权益。
- 发布前合规：沿用 D-027，`mp-weixin` 命中 hard 拦截、`warn` 需 `compliance.override`+ 理由；`web` 不受手机端合规拦截。
- 发布结果可查：任务状态、逐条成功/失败原因。
- SEO 手动覆盖：确认是否已有写入口（资源/资讯/周报的 title/description/key_points/slug/OG），没有则补，自动生成为默认、手动值优先。
- 权限与审计：沿用现有发布权限码，不新增权限码；审计动作、对象类型按现有规范补。

## 2. 现状核对（历史基线）

| 能力 | 现状 | 证据 | 结论 |
|---|---|---|---|
| 单条素材发布 | 已实现：渠道 `h5/mp-weixin/app/web`+ 平台、`publish_task`upsert、D-027 仅 `mp-weixin` 合规拦截、D-028 `web` 自动 SEO/事件 | `contracts/admin.yaml:907`（`resourcePublish`）、`server/app/service/PublishService.php:40`、`contracts/admin.yaml:9058`（`ResourcePublishRequest`） | 复用，不重造 |
| 单条素材下线 | 已实现：`published → offline`，清通道可见性，不撤 `entitlement`，写 `web_publish_event(offline)` | `contracts/admin.yaml:959`（`resourceOffline`）、`server/app/service/ResourceService.php:585`、`contracts/admin.yaml:9097`（`ResourceOfflineRequest`） | 复用，批量下线复用同一语义 |
| 发布任务查询/重试 | 已实现：`publish_task` 列表（`resource_id/channel/platform/status` 筛选）与单端 `failed → pending` 重试（上限 3） | `contracts/admin.yaml:2158`（`publishTaskList`）、`contracts/admin.yaml:10740`（`PublishTask`）、`server/app/service/PublishService.php:364` | 仅素材渠道任务；保持不动 |
| 单条资讯/周报发布 | 已实现：`POST /articles/{article_id}/publish` 共用；`draft/offline/published → published`，已发布幂等；无渠道选择、不生成 `publish_task`（D-024）；D-027 扫描 `mp` 但 `hard/warn` 不整体回滚；D-028 自动 SEO + `web_publish_event` | `contracts/admin.yaml:6347`（`articlePublish`）、`server/app/service/ArticleService.php:347` | 复用；周报无独立 Service，按 `type=weekly` 走同一路径 |
| 单条资讯/周报下线 | 已实现：`published → offline`，写 `web_publish_event(offline)` | `contracts/admin.yaml:6391`（`articleOffline`）、`server/app/service/ArticleService.php:410` | 复用 |
| 周报独立接口 | 仅有 `GET /weeklies`（列表）；周报无独立发布/下线接口 | `contracts/admin.yaml:6426`（`weeklyList`） | 不新增周报发布接口，走文章发布/下线 |
| 渠道枚举 | `PublishChannel=h5/mp-weixin/app/web`；`PublishPlatform=h5/mp-weixin/android/ios/harmony/web` | `contracts/admin.yaml:9058`、`PublishChannel`/`PublishPlatform` | 直接复用，不新增枚举 |
| 合规扫描 | `ComplianceService::checkForPublish` 已支持 `trigger_type=publish/batch_publish`；`ComplianceScanTriggerType` 已含 `batch_publish` | `server/app/service/ComplianceService.php:594`、`contracts/admin.yaml` `ComplianceScanTriggerType` | 批量走 `trigger_type=batch_publish` |
| SEO 手动覆盖 | **已有写入口**：`ResourceCreateRequest/ResourceUpdateRequest/ArticleCreateRequest/ArticleUpdateRequest.seo_override`（`SeoOverride`：`slug`/`seo_title`/`seo_description`/`summary`/`key_points`/`author_name`/`source_name`/`source_url`/`og_image_key`/`canonical_path`/`noindex`）；资源/资讯/周报（资讯接口 `type=weekly`）均可用；自动生成默认、手动优先、清除回退自动，写审计 `seo.override`（对象 `content_seo`） | `contracts/admin.yaml:8456`（`SeoOverride`）、`server/app/service/SeoService.php:67`、`server/app/service/ResourceService.php:220,468`、`server/app/service/ArticleService.php:178,279` | **无需新增端点**；仅清理契约两处过时「未实现前忽略」`x-todo` |
| 批量跨类型发布/下线 | **缺失**：契约 D-027 描述提到「批量发布逐条执行」，但无批量端点；`publish_task` 仅资源维度且 `article` 按 D-024 不生成 `publish_task` | `contracts/admin.yaml` 路径清单无批量发布；`PublishService.php` 仅资源 | **本次补缺口**：新增 `/publish-jobs*` |
| 通用批量任务设施 | 已实现：`job`/`job_item`（`job_type` 可扩展；`target_type`/`target_key`、`before_value`/`after_value`、重试上限 3、唯一键 `(job_id,target_type,target_key)`），已被导入/巡检/合规重扫/网盘检测复用 | `server/database/migrations/20261216_0006_create_job_tables.sql:11,29`、`20261217_0012_extend_job_item_targets.sql:13,69` | 直接复用，无需 DDL |

## 3. 方案选项与取舍

| 决策点 | 选项 | 结论 |
|---|---|---|
| 批量任务存储 | A. 复用 `job`/`job_item`，新增 `job_type=content_publish`；B. 扩展核心 `publish_task` 为多态（`content_type`/`target_id`，改唯一键/外键/可空）；C. 新建 `publish_job`/`publish_job_item` 表 | **A**：不污染核心 12 表、不动 `publish_task` 唯一键与 `resource_id` 外键；沿用既有逐条结果/重试/列表范式；且 D-024 明确资讯/周报不生成 `publish_task`，不应为批量强行改写。B 需修改核心表结构与既有测试断言，风险高；C 重复管线。代价：资源批量发布同时写 `publish_task`（渠道任务）与 `job_item`（批量结果），需在 ADR 说明两者关系 |
| 接口形态 | A. 新增跨内容类型 `POST/GET /publish-jobs`、`GET /publish-jobs/{job_id}`、`POST /publish-jobs/{job_id}/retry-failed`；B. 在既有 `/resources/{id}/publish`、`/articles/{id}/publish` 加批量参数；C. 按内容类型拆 3 组批量端点 | **A**：单条接口保持既有行为不变（不破坏已实现与测试）；批量按 `content_type + ids + channels` 统一入口与统一逐条结果，符合任务要求；B 会把单条响应语义改坏；C 重复 3 套逻辑与权限判断。单条能力已存在，不重复造单条接口 |
| 执行方式 | A. 同步逐条独立事务执行，返回终态任务与逐条结果（对齐 `batch_resource_pricing`）；B. 异步 `pending/running`+ worker（对齐导入/巡检） | **A**：发布/下线为单条快速同步操作（单条端点已同步），同步执行可立即返回成功/失败原因，后台无需等待轮询；4C/4G 单机不引入额外队列；是否支持定时发布另立待决 PUB-01（如支持再评估异步） |
| 批量下线 | A. 同一端点 `action=publish|offline`；B. 单独 `/publish-jobs/offline`；C. 不做批量下线 | **A**：共用任务/结果/重试与权限校验，请求校验仅按 `action` 分支；B 重复一套端点；C 无法满足后台批量运营。重新发布不设独立 `action`，复用 `action=publish` 对 `offline/draft` 内容再次发布 |
| 资讯/周报的 `channels` | A. 请求字段统一保留 `channels`，但 `article/weekly` 可省略且不改变全端发布语义（仅校验枚举）；B. 强制资讯/周报也按渠道限制可见性；C. 资讯/周报请求禁止传 `channels` | **A**：不违背 D-024/D-027/D-028（文章无渠道勾选、全端可见、仅 `mp` 合规不可见）；保持统一请求结构；B 需改 C 端可见性模型与既有单条语义；C 会让统一批量接口对调用方不友好。是否要给资讯/周报做渠道级发布待 PUB-03 |
| 权限 | A. 按 `content_type` 条件校验既有 `resource.publish`/ `article.publish`；B. 新增 `content.publish` 权限码 | **A**（用户明确不新增权限码）：不迁移 RBAC 种子；列表仅返回有权限的内容类型；B 违反约束且需种子迁移 |
| SEO 手动覆盖 | A. 复用既有 create/update 的 `seo_override`；B. 新增专用 `/seo/override` 端点 | **A**：现状已覆盖资源/资讯/周报全部字段（`title/description/key_points/slug/OG`），且自动生成/手动优先/清除回退/审计/冲突均已实现；B 重复入口且需新增权限/审计/测试。仅清理契约过时 `x-todo` |

## 4. 口径细则

### 4.1 内容类型与现有接口映射

| `content_type` | 存储 | 单条发布 | 单条下线 | 批量任务 `job_item.target_type`/ `target_key` | `publish_task` |
|---|---|---|---|---|---|
| `resource` | `resource` | `POST /resources/{resource_id}/publish`（已实现） | `POST /resources/{resource_id}/offline`（已实现） | `resource`/ `resource:<id>` | 生成/复用（`(resource_id,channel,platform)`） |
| `article` | `article(type=article)` | `POST /articles/{article_id}/publish`（已实现） | `POST /articles/{article_id}/offline`（已实现） | `article`/ `article:<id>` | 不生成（D-024） |
| `weekly` | `article(type=weekly)` | 同上（`/articles/{article_id}/publish`） | 同上（`/articles/{article_id}/offline`） | `weekly`/ `weekly:<id>` | 不生成（D-024） |

- 周报不新增独立发布/下线端点，沿用文章端点；批量按 `content_type=weekly` 校验目标 `article.type=weekly`，类型不符或不存在该条失败 `404/40401`。
- 批量任务 `job_item.resource_id`：`resource` 写目标 `resource_id`；`article`/`weekly` 写 `0`（接口 `PublishJobItem` 不暴露 `resource_id`，只输出 `content_type`/`target_id`）。
- `job.params` 快照：`{content_type, action, ids, channels?, platforms?, reason?, compliance_override?}`；`compliance_override.reason` 仅管理端任务详情/审计可见，不进入 C 端、不在日志打印原始请求体。

### 4.2 批量创建与执行顺序

`POST /publish-jobs`（`publishJobCreate`）：
1. 认证/CSRF、按 `content_type` 条件校验发布权限（`resource.publish` 或 `article.publish`）。
2. `Idempotency-Key` 校验（可选，8–64 字符）与幂等查重：按「管理员 + 路由 + key」保存 24h；同 key 同规范化请求体返回首次创建的任务详情（不重复执行、不新建任务）；同 key 不同请求体 `409/40901`；非法长度 `422/40001`（字段 `Idempotency-Key`）。
3. 请求级校验（失败不创建 `job`）：
   - `content_type`/`action` 枚举非法 `422/40002`；
   - `ids` 必填、1..100、去重、正整数，非法 `422/40001`（草案上限 100，待 PUB-02）；
   - `content_type=resource` 且 `action=publish`：`channels` 必填 1..4 去重；`platforms` 省略按默认映射 `h5→h5`、`mp-weixin→mp-weixin`、`app→android`、`web→web`，显式传入须与 `channels` 一致（`app` 允许 `android/ios/harmony`），否则 `422/40002`（字段 `platforms`）；
   - `article`/`weekly` 或 `action=offline`：`channels` 可省略；若传入仅校验枚举/去重/上限，不改变文章/周报全端发布语义；
   - `reason`≤512；`compliance_override.reason`4..500，格式非法 `422/40001`。
4. 创建 1 条 `job(job_type=content_publish, status=running, total_count=count(ids), params=...)` 与每个 id 1 条 `job_item(target_type=content_type, target_key=<content_type>:<id>, resource_id=resource?target_id:0, status=pending)`。
5. 逐条独立事务执行（顺序按 `ids` 请求顺序；单条失败只更新该 `job_item` 并继续）：
   - 先取目标当前状态与数据范围/权限校验；再按 `action` 分支执行；
   - 资源发布复用 `PublishService::publish` 同口径（含 `publish_task`upsert、D-027、D-028）；资源下线复用 `ResourceService::offline` 同口径；
   - 资讯/周报发布/下线复用 `ArticleService::publish`/`offline` 同口径；
   - 每条写入 `job_item.before_value`/`after_value`（脱敏，不含外链原始 URL/存储 key/密钥）与 `error_code`/`error_message`/`status`。
6. 汇总 `success_count`/`failed_count` 与 `job.status`：全成功 `success`、部分失败 `partial_failed`、全失败 `failed`；同步返回 `201 PublishJobDetailResponse`（终态）。
7. 写审计：任务级 `publish.batch`（对象 `job`，after 含 `content_type`/`action`/`ids`/`channels`/`platforms`/`job_id`/`failed_count`）；逐条成功项由各服务写既有 `resource.publish`/`resource.offline`/`article.publish`/`article.offline`；合规放行另写既有 `compliance.override`。

### 4.3 发布前合规（沿用 D-027，仅 `mp-weixin`）

- **资源批量发布**：仅当 `channels` 含 `mp-weixin` 时逐条同步扫描 `mp`（`trigger_type=batch_publish`）。
  - `hard` 命中：剔除 `mp-weixin`，不可放行；
  - `warn` 命中：携带有效 `compliance_override.reason` 且操作人具备 `compliance.override`（默认仅超管）时放行并写 `compliance.override`+ `content_compliance_state.status=overridden`；否则剔除 `mp-weixin`；
  - 混合渠道（如同时勾选 `h5`/`web`）：其他渠道照常发布，该条 `status=success`，`blocked_channels`/`channel_results` 标出 `mp-weixin` 被拦（`result=blocked`，带 `error_code` `42213`/`42214`、`scan_id`、`reason`、`hits`）；
  - 仅 `mp-weixin` 或全部渠道被拦：该条 `status=failed`，`error_code` `42213`/`42214`，不写入发布状态；不中断其他条目；
  - `h5`/`app`/`web` 不受手机端合规拦截；`web` 渠道按 D-028 写 `web_publish_event` 并刷新 `content_seo`。
- **资讯/周报批量发布**：逐条同步扫描 `mp`（`trigger_type=batch_publish`），但 `hard`/`warn`**不整体回滚发布**（沿用单条语义）：文章仍发布到 APP/H5/WEB，`mp` 合规状态置 `block`/`warn`（`warn` 带有效 override 且具备权限时置 `overridden`）；该条 `status=success`，`mp_compliance` 返回摘要，`channel_results` 中 `h5`/`app`/`web=published`、`mp-weixin=blocked`（带 `error_code`/`scan_id`/`reason`）；`warn` 未放行不导致任务失败，C 端 `channel=mp` 按 D-027 不可见/404。
- **下线**不触发合规扫描。

### 4.4 下线、重新发布与权益

- **资源下线**（单条/批量 `action=offline`）：仅 `published → offline`（其他状态该条失败 `409/40902`）；置 `status=offline`、清空 `extra.channels=[]`、`resource_channel.is_visible=0`；写 `web_publish_event(offline)`；**不撤销 `entitlement`**、不物理删除；不修改既有 `publish_task`；`reason` 写入既有 `resource.offline` 审计。
- **资讯/周报下线**：仅 `published → offline`；写 `web_publish_event(offline)`；C 端立即不可见；写 `article.offline` 审计。
- **重新发布**：不新增独立端点/动作，对 `draft`/`offline` 内容再次 `action=publish`（或调用既有单条 publish）：
  - 资源：`draft`/`offline`/`published → published`，合并/重算渠道并复用/生成 `publish_task`；重复发布同一 `(channel,platform)` 不新建任务、不重置任务状态/`retry_count`；
  - 资讯/周报：`draft`/`offline` 发布写 `published_at=当前时间`；已 `published` 幂等返回且不重置 `published_at`；
  - 已发布内容重新发布允许更新 SEO 自动档案并写 `web_publish_event`（D-028 事件键幂等）。
- 下线与侵权下架区分：侵权下架仍走 `takedown-pending → takedown`（确认下架才撤销 active 权益）；本 ADR 的普通下线不撤权益。

### 4.5 任务状态与逐条结果

- `job`：复用 `Job`schema；`job_type=content_publish`；同步执行，响应与查询均为终态 `success/partial_failed/failed`；`total_count=count(ids)`、`success_count`/`failed_count` 按子项汇总。
- `PublishJobItem`：`item_id`/`job_id`/`content_type`/`target_id`/`status`（`success`/`failed`，`skipped` 预留）/`retry_count`（0..3）/`error_code`/`error_message`/`content_status`/`task_ids`（仅资源发布）/`blocked_channels`/`channel_results`/`mp_compliance`/`before`/`after`/`created_at`/`updated_at`。
- `PublishChannelResult`：`{channel, result, scan_id?, error_code?, reason?, hits?}`，`result ∈ published/blocked/offline/skipped/failed`，对齐 D-027 批量发布逐条返回口径。
- 列表/详情：`GET /publish-jobs` 支持 `content_type`/`action`/`status` 筛选、`job_id:desc` 排序白名单 `job_id/created_at/updated_at`；`GET /publish-jobs/{job_id}` 返回 `job + items`（`item_id` 升序）；非 `content_publish` 任务按 `404/40401` 处理。
- 失败重试：`POST /publish-jobs/{job_id}/retry-failed` 仅重跑 `failed` 子项（按原 `job.params`+ 可选新 `compliance_override`），`retry_count+1`，上限 3；无失败项或任一失败项已达上限 `409/40902`（不执行任何重试）；重试后按最新子项重算 `job.status` 并写 `publish.batch`（after 记 `retried_item_ids`）。

### 4.6 幂等

- 请求级：`Idempotency-Key`（可选，8–64）按「管理员 + 路由 + key」保存 24h；同 key 同规范化请求体返回首次任务详情，不同请求体 `409/40901`；非法长度 `422/40001`；与 `POST /imports` 实现口径一致（`ImportService.php:88-115`）。
- 条目级：资源 `publish_task` 唯一键 `(resource_id,channel,platform)`；资讯/周报已发布幂等不重置 `published_at`；`web_publish_event.event_key` 幂等；`job_item` 唯一键 `(job_id,target_type,target_key)` 防止同一任务重复子项。

### 4.7 SEO 手动覆盖（确认已有，不新增）

- 写入口：`ResourceCreateRequest`/`ResourceUpdateRequest`/`ArticleCreateRequest`/`ArticleUpdateRequest` 的 `seo_override`（`SeoOverride`，`contracts/admin.yaml:8456`），周报复用 `Article*Request`。
- 覆盖字段：`slug`、`seo_title`（标题）、`seo_description`（描述）、`summary`、`key_points`、`author_name`、`source_name`、`source_url`、`og_image_key`（OG 图）、`canonical_path`、`noindex`。
- 规则：自动生成为默认；手动值优先；未传字段维持自动值，传 `null` 清除该字段覆盖回退自动，传 `{}` 清空全部覆盖；覆盖/清除写审计 `seo.override`（对象 `content_seo`，记录前后值）；`slug` 冲突 `409/40901`；已发布覆盖 `slug` 时旧 slug 生成 301 并触发 WEB 增量事件。
- 实现已存在：`SeoService::parseOverrideInput`（`server/app/service/SeoService.php:67`）由 `ResourceService`（`:220,468`）与 `ArticleService`（`:178,279`）调用；本次仅清理契约两处过时 `x-todo`（`ResourceCreateRequest`/`ArticleCreateRequest` 的「未实现前忽略」）。

### 4.8 权限、数据范围与审计

- **权限码不新增**：`/publish-jobs*` 按 `content_type` 条件校验既有权限：
  - `content_type=resource`→ `resource.publish`；
  - `content_type=article|weekly`→ `article.publish`；
  - 缺失 `403/40301`；列表仅返回当前管理员具备对应发布权限的内容类型。
- 数据范围：资源任务/条目按既有资源数据范围（`self` 仅本人创建资源/任务、`category` 仅授权分类资源、`all` 全部），超出该条失败 `403/40301`（列表过滤）；资讯/周报当前无数据范围限制（与既有文章接口一致）。
- 审计：
  - 新增 `AuditAction.publish.batch`（任务创建/重试；对象类型 `job`；after 记录 `content_type`/`action`/`ids`/`channels`/`platforms`/`job_id`/`failed_count`/`retried_item_ids` 等）；
  - 逐条成功复用既有 `resource.publish`、`resource.offline`、`article.publish`、`article.offline`；合规放行复用 `compliance.override`；
  - `AuditObjectType` 不新增：沿用 `job`（任务级）、`resource`/`article`（逐条）、`content_compliance_state`（合规放行）；
  - 审计只追加、敏感字段按既有清单脱敏，不记录原始外链 URL/存储 key/密钥。

### 4.9 错误码

不新增错误码，复用既有分段：`40001`（字段/请求校验失败，含 `Idempotency-Key` 长度、ids 超限/重复、channels 缺失等）、`40002`（枚举/平台映射/引用非法）、`40301`（权限/数据范围）、`40401`（内容/任务不存在或类型不符）、`40901`（幂等键冲突）、`40902`（状态不允许/重试上限/无失败项）、`42213`/`42214`（合规拦截/灰区）、`42203`（外链白名单）、`42202`（`link_only` 不可下载/发布限制沿用既有 `422/40002`）、`42901`（限流）、`50000`（内部错误）。

## 5. 契约与 DDL 变更

### 5.1 管理端契约 `contracts/admin.yaml` `1.6.0-stage3 → 1.7.0-stage3`

- 新增 3 path / 4 op（全部 `x-status: planned`）：
  - `POST /publish-jobs`（`publishJobCreate`，`Idempotency-Key` 头，201，`PublishJobDetailResponse`）；
  - `GET /publish-jobs`（`publishJobList`，`content_type`/`action`/`status` 筛选，`PublishJobPageResponse`）；
  - `GET /publish-jobs/{job_id}`（`publishJobDetail`，`PublishJobDetailResponse`）；
  - `POST /publish-jobs/{job_id}/retry-failed`（`publishJobRetryFailed`，`PublishJobDetailResponse`）。
- 新增 schema：`PublishContentType`、`PublishJobAction`、`PublishJobCreateRequest`、`PublishChannelOutcome`、`PublishChannelResult`、`PublishJobItem`、`PublishJobDetail`、`PublishJobDetailResponse`、`PublishJobPage`、`PublishJobPageResponse`、`PublishJobRetryRequest`；新增 tag `PublishJob`。
- 枚举/说明：`JobType` 新增 `content_publish`；更新 `Job`/`JobStatus`/`JobItemStatus`/`JobId` 说明；`AuditAction` 新增 `publish.batch`；`AuditObjectType` 说明补充复用 `job`/`resource`/`article`（不新增枚举值）；清理两处 SEO 过时 `x-todo`。
- 权限：不新增权限码；4 个 op 以 `x-permission`+ `x-conditional-permission` 注明按 `content_type` 条件校验 `resource.publish`/ `article.publish`。
- 计数：**115 path / 149 op（132 implemented / 17 planned）**（新增 4 个 planned；其余 planned 13 个不变）。
- 版本：仅新增 path/schema/可选字段/枚举值与说明，无删除/改名/必填变化，按语义化次版本递增 `1.6.0-stage3 → 1.7.0-stage3`。
- C 端 `openapi.yaml`：本轮不变（`1.11.0-stage3`），不涉及 C 端字段/接口变更。

### 5.2 DDL 与迁移

- **无 DDL 变更、无新迁移**：复用 `job`/`job_item`（`20261216_0006_create_job_tables.sql:11,29` 与 `20261217_0012_extend_job_item_targets.sql:13,69`）。
  - `job.job_type` 为 `VARCHAR(32)`，可存 `content_publish`；
  - `job_item.target_type` 为 `VARCHAR(24)`，可存 `resource`/`article`/`weekly`；`target_key` 为 `VARCHAR(128)`，可存 `<content_type>:<id>`；
  - `job_item.resource_id` 非资源目标写 `0`（既有迁移默认值）；`before_value`/`after_value`JSON 存脱敏快照；唯一键 `(job_id,target_type,target_key)` 满足同任务逐条去重；
  - `job_item` 未建外键到 `resource`/`article`，不存在目标可按失败子项落库（与导入/合规重扫一致）。
- `contracts/db/core-12.sql` 与 `server/database/migrations/` 本轮不改。

## 6. 后续实现指引（本任务不写代码）

按契约 `1.7.0-stage3` 实现时建议顺序与验证：

1. **后端服务**：新增 `server/app/service/PublishJobService.php`（`createJob`/`listJobs`/`getJob`/`retryFailed`，复用 `Job`/`JobItem` 模型与既有 `PublishService`/`ResourceService`/`ArticleService`/`ComplianceService`/`SeoService`；逐条独立事务；写 `publish.batch` 审计）；必要时在 `PublishService`/`ArticleService` 提取可复用单条执行方法（不改变既有单条接口行为）。
2. **控制器与路由**：新增 `server/app/admin/controller/PublishJob.php`（`store`/`index`/`show`/`retryFailed`），在 `server/route/app.php` 注册 `/adminapi/publish-jobs*`；条件权限在控制器/服务按 `content_type` 校验 `resource.publish`/`article.publish`；CSRF 中间件覆盖写操作。
3. **模型/枚举**：如后端有 `JobType` 常量/校验，补 `content_publish`；审计动作常量为 `publish.batch`；不新增权限码/错误码/表。
4. **契约状态**：实现并验收后，将 4 个 operation 的 `x-status` 由 `planned` 校正为 `implemented`，同步 `contracts/README.md` 计数（下一版本或状态同步提交）。
5. **后台前端**（另任务）：`admin/src/types/publishJob.ts`、`admin/src/api/publishJob.ts` 对齐本契约；素材/资讯/周报列表增加批量发布/下线/重新发布与任务结果抽屉；SEO 覆盖继续复用现有编辑表单 `seo_override`，不新增独立 SEO 页面。
6. **测试/验收**（测试按 `docs/06` 对齐）：
   - 单条回归：既有 `resourcePublish`/`resourceOffline`/`articlePublish`/`articleOffline` 行为与响应不变；
   - 批量：三类内容发布/下线/重新发布、`ids` 1..100 边界、重复 id 422、单条失败不中断、`job.status` 三态、逐条 `error_code`/`error_message`/`channel_results`；
   - 合规：`mp-weixin` hard 拦截、warn 无 override 拦截、warn 有 `compliance.override` 放行并写审计、`web` 不受拦截、资讯/周报不整体回滚；`trigger_type=batch_publish` 落库；
   - 下线：不撤销 `entitlement`、`web_publish_event(offline)`、非 `published`40902；
   - 幂等：同 key 同 body 返回同 job 不重复执行、不同 body 40901、非法长度 422；资源 `publish_task` 不新建/不重置；
   - 权限/审计：缺 `resource.publish`/`article.publish`403、列表按权限过滤、`publish.batch` 与逐条既有审计、无新增权限码；
   - SEO：资源/资讯/周报 `seo_override` 覆盖与清除回退、`seo.override` 审计、slug 冲突 40901（回归既有）。

## 7. 待决事项

写入 `docs/02-进度&过程管理文档/待决事项.md`§30（`PUB-01`~`PUB-05`）：

- `PUB-01`：是否支持定时发布（当前仅立即发布；若支持需新增 `scheduled_at`、定时任务/worker 与取消/改期口径）。
- `PUB-02`：批量上限（草案 `ids`1..100、`channels` 最多 4；是否调至 200 与导入/批量改价一致）及单请求最大 `publish_task` 扇出（100×4×3）。
- `PUB-03`：资讯/周报是否需要渠道级发布任务与可见性控制（当前沿用 D-024 全端直接生效、不生成 `publish_task`，`channels` 仅校验不生效）。
- `PUB-04`：批量发布/下线/重试是否要求 `confirm=true` 二次确认（当前草案不强制，沿用单条发布/下线口径；下线/批量下线是否升级为敏感操作）。
- `PUB-05`：`content_publish` 任务与 `job_item` 保留/归档周期（审计保留 12 个月口径参考；是否随审计归档清理）。

## 8. 回退与未包含

- **回退**：`git revert` 本分支提交即可恢复 `contracts/admin.yaml` `1.6.0-stage3` 与文档；无 DDL/数据变更，无运行时风险。
- **未包含**：`server/app` 业务实现、控制器/路由、`admin/` 页面、`ZWXC-Star/`、`web/`、`tests/`、`server/database/migrations/`、`contracts/db/`、`openapi.yaml`；未跑 DB 迁移、lint CLI、构建与测试（本轮只改 docs/contracts）。
- **验证（本轮）**：PyYAML 解析 `contracts/admin.yaml` 通过；`$ref` 无悬空；计数核对 115 path / 149 op（132 implemented / 17 planned）；新增 4 个 operation 均 `x-status: planned`；核对 `job`/`job_item` 现有 DDL 字段可承载 `content_publish`（无需迁移）；未跑 DB、lint CLI、三端编译与前后端构建。
