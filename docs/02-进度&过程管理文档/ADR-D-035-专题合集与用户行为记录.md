# ADR-D-035 专题合集与用户行为记录（收藏 / 浏览历史 / 下载记录）

- 编号：D-035
- 日期：2026-12-18
- 状态：设计稿（仅契约 / 纯 DDL / 决策记录，不写业务代码）
- 基线：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
- 契约版本：`contracts/admin.yaml` `1.8.0-stage3 → 1.9.0-stage3`、`openapi.yaml` `1.12.0-stage3 → 1.13.0-stage3`
- DDL：`contracts/db/core-12.sql` 第 21/22 节、迁移 `server/database/migrations/20261218_0028_create_topic_and_user_behavior_tables.sql`

## 1. 背景与证据

- 交接清单将 D-035 列为下一项：「专题合集 + 收藏 / 浏览历史 / 下载记录；已暂停，尚未产出」（`docs/05-开发文档/新TRAE账号交接总览-20261218.md:211`）。
- 后期路线图明确首版免费聚合、资源/资讯收藏、浏览历史、下载记录（含外链跳转）与「我的」入口（`docs/02-进度&过程管理文档/后期路线图-同类站点与小程序可借鉴功能-20261218.md:77-92`），隐私与保留期口径 RM-05（同文件 `:344`）。
- 现状：新契约无专题/收藏/浏览历史/下载记录端点（`openapi.yaml:105` 旧 `/SucaiTopic/*` 已移除；`contracts/admin.yaml`paths 无 `/topics`、`/favorites`、`/view-histories`、`/download-records`）；`order.biz_type` 仍保留 `topic` 但无实现（`contracts/admin.yaml` `OrderBizType`），本轮首版免费不做付费合集；`DownloadService` 只签发 URL 未写记录；C 端保留旧页面壳 `ZWXC-Star/pages/topic/{index,detail}.uvue`、`ZWXC-Star/pagesSub/user/fav.uvue` 与旧 API 文件 `ZWXC-Star/api/sucaiTopic.ts`/`userFav.ts`/`viewLog.ts`（旧工程 `xcwk-server` 本仓库未挂载，只读参考不改造）。
- 既有内容模型：`resource`（`contracts/db/core-12.sql:52`）、`article`（`:245`，`type=article|weekly`）、`ContentType`（`openapi.yaml` `resource/article/weekly`）、`AttributionChannel`（D-032 `pc/h5/mp/app/web`）；下载/外链签发端点 `GET /resources/{resource_id}/download-url` 与 `GET /resources/{resource_id}/link-url`（`openapi.yaml:458`、`:1059`）；D-026 渠道可见性 `channel=mp` 口径与 D-022 发布直接生效口径沿用。

## 2. 目标与边界

**目标**：为四项功能一次定死字段、枚举、错误码与库表：管理端可维护专题合集并可只读查询用户行为记录；C 端可浏览专题合集、收藏/取消收藏/清空、记录与删除浏览历史、查看与删除下载/外链跳转记录。

**边界**：
- 本轮只改 `contracts/`、根 `openapi.yaml`、纯 DDL 迁移与 `docs/`；不写 `server/` 业务代码、`admin/` 页面、`ZWXC-Star/` 页面、`web/`。
- 首版专题合集免费聚合，不接支付/订单/权益（`order.biz_type=topic` 保持保留未启用）。
- 单应用单租户：新表不带 `app_id`/`tenant_id`；不建外键；不执行 `DROP`/`TRUNCATE`/`DELETE`；无历史数据迁移；不改既有表结构。
- 用户行为记录仅登录用户写入（游客下载/外链/浏览不记录），不存 IP、UA、设备指纹、存储定位、外链真实 URL/提取码或敏感身份信息。

## 3. 选项与取舍

| 决策点 | 选项 | 结论 |
|---|---|---|
| 专题与合集存储 | A. 同表 `topic`+ `kind`（`topic|collection`）；B. 分建 `topic`/`collection` 两表；C. 复用 `resource.extra` | **A（推荐，待 TP-01）**：字段与语义一致、列表/关联/发布共用一套接口与索引；`kind` 支持展示区分；B 双表双套代码与关联表；C 语义混乱且无法关联内容 |
| 关联内容模型 | A. 独立 `topic_item` 关联表，`content_type` 对齐 `ContentType`（`resource/article/weekly`）；B. 只在 `topic` 存 JSON ID 数组；C. 仅关联资源 | **A**：可排序、可唯一去重、可索引反查；覆盖资源/资讯/周报（路线图要求关联资源/资讯，周报为 `article.type=weekly`）；C 不满足资讯聚合 |
| 专题发布/可见性 | A. 复用 D-022 `draft/published/offline` 直接发布，`mp_visible` 仅小程序隐藏（D-026 口径）；B. 新增独立审核状态；C. 复用 `publish_task` 渠道勾选 | **A**：与资讯/周报一致免审核步骤；`mp_visible` 默认 `true`、APP/H5/WEB 不受影响；B 违背 D-022；C 专题为 API 实时聚合无静态发布任务需求 |
| 收藏去重 | A. 唯一键 `(user_id,content_type,content_id)`，重复添加幂等返回既有记录 `created=false`；B. 允许重复收藏多条；C. 重复返回 `409/40901` | **A（推荐，待 FV-01）**：天然幂等、防刷、列表无重复；B 无意义重复；C 客户端双击即报错体验差 |
| 行为记录内容类型 | A. 复用 `ContentType`（`resource/article/weekly`）；B. 仅资源；C. 独立枚举 | **A**：与专题、WEB、下载记录一致，避免多套枚举映射；周报收藏/浏览归 `weekly` |
| 浏览历史模型 | A. 唯一键 `(user_id,content_type,content_id)`，upsert 刷新 `viewed_at`+ `view_count+1`；B. 每次浏览追加一条；C. 仅存最近 `viewed_at` | **A**：列表不重复、可展示浏览次数、索引支持按时间排序与清理；B 无限膨胀；C 缺次数与首次浏览时间 |
| 下载记录写入 | A. `download-url`/`link-url` 对登录用户签发成功时自动写 `download_record`（`download`/`link`）；游客不记；`/link/{id}` 302 不重复写；B. 新增 C 端上报接口；C. 对游客也记录 | **A（推荐，待 DL-02）**：服务端可信、无额外上报、不依赖客户端；B 可伪造且多接口；C 引入匿名追踪与隐私面 |
| 下载记录保留期 | A. 首版长期保留，用户可单删/清空，后续再评估自动清理；B. 固定 90 天；C. 仅保留 30 天 | **A（推荐，待 DL-01）**：与 RM-05「下载记录长期保留」一致，先不丢找回依据；清理可后置；B/C 可能丢失已购/已下载凭证 |
| 浏览历史保留期 | A. 默认 90 天，可配置，每日清理 `viewed_at` 过期记录；B. 长期保留；C. 7 天 | **A（推荐，待 VH-02，与 RM-05 一致）**：行为数据有界，表按 `viewed_at` 索引可清理；B 增长无界；C 过短 |
| 管理端用户行为查询 | A. 只读列表（收藏/浏览历史/下载记录），权限沿用 `report.view`，不提供后台代删；B. 不暴露管理端；C. 新增独立权限码并支持代删 | **A**：满足「管理端覆盖」且隐私最小化、免新权限码；B 运营无法排障/看留存；C 权限码膨胀且代删有隐私与审计风险 |
| 专题管理权限 | A. 新增 `topic.view`/`topic.edit`/`topic.publish`（默认超管与运营持有）；B. 复用 `article.*` | **A**：语义独立、便于后续单独授权；与 D-024 为资讯新增 `article.*` 的先例一致；B 语义混淆 |

## 4. 数据模型（DDL 摘要）

详见 `contracts/db/core-12.sql:580` 起第 21/22 节与迁移 `20261218_0028_create_topic_and_user_behavior_tables.sql`。

| 表 | 关键字段 | 唯一键 / 索引 | 说明 |
|---|---|---|---|
| `topic` | `topic_id`、`kind(topic/collection)`、`title`、`subtitle`、`summary`、`description`、`cover_key`、`status(draft/published/offline)`、`mp_visible`、`sort`、`item_count`、`published_at`、`created_by`、`created_at`、`updated_at` | PK `topic_id`；`idx(status,sort,topic_id)`、`idx(kind,status)`、`idx(published_at)` | 专题/合集同表；首版免费，无价格/权益字段；`mp_visible` 默认 1 |
| `topic_item` | `item_id`、`topic_id`、`content_type(resource/article/weekly)`、`content_id`、`sort`、`created_at` | PK `item_id`；`uk(topic_id,content_type,content_id)`；`idx(topic_id,sort,item_id)`、`idx(content_type,content_id)` | 关联内容；保存时全量替换；C 端过滤不可见/未发布内容 |
| `favorite` | `favorite_id`、`user_id`、`content_type`、`content_id`、`title_snapshot`、`created_at` | PK `favorite_id`；`uk(user_id,content_type,content_id)`；`idx(user_id,created_at)`、`idx(content_type,content_id)` | 收藏去重；标题快照兜底展示 |
| `view_history` | `history_id`、`user_id`、`content_type`、`content_id`、`title_snapshot`、`view_count`、`viewed_at`、`created_at`、`updated_at` | PK `history_id`；`uk(user_id,content_type,content_id)`；`idx(user_id,viewed_at)`、`idx(viewed_at)`、`idx(content_type,content_id)` | upsert 刷新 `viewed_at` 并 `view_count+1`；`idx(viewed_at)` 供 90 天保留期清理 |
| `download_record` | `record_id`、`user_id`、`resource_id`、`record_type(download/link)`、`asset_id`、`channel`、`visit_id`、`title_snapshot`、`created_at` | PK `record_id`；`idx(user_id,created_at)`、`idx(user_id,resource_id,created_at)`、`idx(resource_id,created_at)`、`idx(channel,created_at)`、`idx(visit_id)`、`idx(created_at)` | 仅登录用户写入；不存存储定位/外链 URL/IP/UA |

金额字段：本轮四项均为免费聚合/行为记录，不含任何金额字段；后续若做付费专题，接口仍按整数分 `*_cents`、库表 `decimal(10,2)`。

## 5. 契约变更

### 5.1 管理端 `contracts/admin.yaml`（`1.8.0-stage3 → 1.9.0-stage3`）

- 新增 Tag `Topic`、`UserBehavior`；新增 Parameter `TopicId`。
- 专题合集（`planned`，5 path / 7 op）：
  - `GET /topics`（`topicList`，`topic.view`）：`keyword`/`kind`/`status`/`mp_visible` 筛选，排序白名单 `topic_id/sort/updated_at/published_at`；
  - `POST /topics`（`topicCreate`，`topic.edit`，CSRF）：创建草稿，写 `topic.create`；
  - `GET /topics/{topic_id}`（`topicDetail`，`topic.view`）：详情含 `items`；
  - `PATCH /topics/{topic_id}`（`topicUpdate`，`topic.edit`，CSRF）：局部更新，`status` 不可写，写 `topic.update`；
  - `PUT /topics/{topic_id}/items`（`topicItemsReplace`，`topic.edit`，CSRF）：全量替换 0..200 条，重复 `422/40001`、引用不存在/类型不匹配 `422/40002`，写 `topic.items_update`；
  - `POST /topics/{topic_id}/publish`（`topicPublish`，`topic.publish`，CSRF）：`draft/offline → published`，已发布幂等；写 `topic.publish`；
  - `POST /topics/{topic_id}/offline`（`topicOffline`，`topic.publish`，CSRF）：仅 `published → offline`（否则 `409/40902`），写 `topic.offline`。
- 用户行为只读（`planned`，3 path / 3 op，均 `report.view`）：`GET /favorites`、`GET /view-histories`、`GET /download-records`；支持 `user_id`/`content_type`/`content_id`/`resource_id`/`record_type`/`channel`/时间范围筛选；只读不提供后台代删。
- 枚举：`PermissionCode` 新增 `topic.view`/`topic.edit`/`topic.publish`（共 32 码）；`AuditAction` 新增 `topic.create`/`topic.update`/`topic.items_update`/`topic.publish`/`topic.offline`；`AuditObjectType` 新增 `topic`。
- Schema：`ContentType`、`TopicKind`、`TopicStatus`、`TopicItem`、`TopicListItem`、`Topic`、`TopicPage`、`TopicResponse`、`TopicPageResponse`、`TopicCreateRequest`、`TopicUpdateRequest`、`TopicItemInput`、`TopicItemsReplaceRequest`、`DownloadRecordType`、`UserFavorite(-Page/-PageResponse)`、`UserViewHistory(-Page/-PageResponse)`、`UserDownloadRecord(-Page/-PageResponse)`。
- 计数：**124 path / 161 op（132 implemented / 29 planned）**。

### 5.2 C 端 `openapi.yaml`（`1.12.0-stage3 → 1.13.0-stage3`）

- 新增 Tag `Topic`、`Favorite`、`ViewHistory`、`DownloadRecord`；新增 Parameter `TopicIdParam`/`FavoriteIdParam`/`ViewHistoryIdParam`/`DownloadRecordIdParam`；错误码新增 `42216`（收藏上限，默认 2000，待 FV-02）。
- 专题合集（公开只读，`planned`，3 path / 3 op）：`GET /topics`（`kind`/`channel` 筛选）、`GET /topics/{topic_id}`、`GET /topics/{topic_id}/items`；仅 `status=published`；`channel=mp` 时 `mp_visible=false` 列表隐藏、详情 `404/40401`；关联条目过滤未发布/不可见内容；不返回 `cover_key`/存储定位/外链 URL。
- 收藏（JWT，仅本人，2 path / 4 op）：`GET /favorites`、`POST /favorites`（重复幂等 `created=false`；目标不可见 `404/40401`；超限 `422/42216`）、`DELETE /favorites/{favorite_id}`、`DELETE /favorites`；`available=false`+ `title_snapshot` 兜底。
- 浏览历史（JWT，仅本人，2 path / 4 op）：`GET /view-histories`、`POST /view-histories`（upsert，`viewed_at` 服务端时间、`view_count+1`）、`DELETE /view-histories/{history_id}`、`DELETE /view-histories`。
- 下载记录（JWT，仅本人，2 path / 3 op）：`GET /download-records`（`record_type`/`resource_id` 筛选）、`DELETE /download-records/{record_id}`、`DELETE /download-records`；由既有 `download-url`/`link-url` 对登录用户签发成功时自动写入，不返回签名 URL/`storage_key`/外链真实 URL。
- 既有 schema：`ResourceDetail`、`ArticleDetail` 新增可选只读 `is_favorited`；`GET /resources/{resource_id}/download-url`、`GET /resources/{resource_id}/link-url` 描述补充写记录口径（不改路径与必填）。
- Schema：`TopicKind`、`TopicListItem`、`TopicDetail`、`TopicPage(-Response)`、`TopicDetailResponse`、`TopicItem`、`TopicItemPage(-Response)`、`Favorite`、`FavoritePage(-Response)`、`FavoriteCreateRequest`、`FavoriteCreateData`、`FavoriteCreateResponse`、`ViewHistory`、`ViewHistoryPage(-Response)`、`ViewHistoryCreateRequest`、`ViewHistoryResponse`、`DownloadRecordType`、`DownloadRecord`、`DownloadRecordPage(-Response)`、`DeleteRecordData`、`DeleteRecordResponse`。
- 计数：**44 path / 51 op（34 implemented / 17 planned）**。

## 6. 待决事项

见 `docs/02-进度&过程管理文档/待决事项.md`§32：TP-01（专题与合集是否同表）、TP-02（发布前条目要求/草稿引用）、TP-03（条目上限/富文本/WEB 聚合页）、FV-01（收藏去重与重复添加返回）、FV-02（收藏上限）、VH-01（是否记录未登录浏览）、VH-02（浏览历史保留期）、DL-01（下载记录保留期）、DL-02（写入时机与游客记录）。均按推荐默认先落契约/DDL，不阻塞后续实现；改选时先改契约/DDL 再实现。

## 7. 未包含与回退

- 未包含：`server/` 后端服务/控制器/路由/迁移执行、`admin/` 专题管理与行为查询页面、`ZWXC-Star/` 专题/收藏/历史/下载记录页面与 API 适配、`web/` 专题聚合页与 SEO、清理任务、测试与构建。
- 回退：`git revert` 本分支提交；新增 5 表保留不影响旧代码；契约版本退回 `1.8.0-stage3`/`1.12.0-stage3`；未改业务代码与 `admin/`/`ZWXC-Star/`/`web/`。
- 验证：PyYAML 解析通过、`$ref` 无悬空、计数核对（124/161 与 44/51）、`core-12.sql` 第 21/22 节与迁移 0028 字段/索引一致、迁移无破坏性语句；未跑 DB 迁移、lint CLI、构建（本轮只改 docs/contracts + 纯 DDL）。
