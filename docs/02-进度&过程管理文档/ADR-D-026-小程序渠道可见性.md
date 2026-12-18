# ADR D-026 · 按栏目/分类和标签配置小程序渠道可见性（2026-12-18）

> **分支口径（D-029）**：历史上曾按阶段使用集成分支口径，已于 D-029 废弃；现行 `main` 为唯一长驻主干与发布分支，开发从 `main` 开短期分支，发布以 tag（`vX.Y.Z`）标记。以下历史记录保留决策事实，不改写。

> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **关联契约**：`contracts/admin.yaml` `1.0.0-stage3 → 1.1.0-stage3`；`openapi.yaml` `1.7.0-stage3 → 1.8.0-stage3`
> **DDL**：`contracts/db/core-12.sql` 第 13/14 节；迁移 `server/database/migrations/20261218_0021_add_channel_visibility.sql`
> **范围**：只出文档、契约与纯 DDL；不改 `server/app`、`admin/`、`ZWXC-Star/`，不 push。

## 1. 背景与约束

管理后台是 APP / H5 / WEB / 小程序 唯一内容源；部分内容不适合小程序，但**不做逐条内容配置**，只在分类/标签层配置。现状证据（历史基线）：

- 资源分类/标签表无渠道可见性字段：`server/database/migrations/20261216_0005_create_resource_tables.sql:11-37`（`resource_category`/`resource_tag`），多对多关联在 `:40-59`（`resource_category_rel`/`resource_tag_rel`）；分类为 `parent_id` 树形（`:13`）。
- 资讯独立 `article` 表只有 `tags JSON` 字符串数组，无分类字段：`contracts/db/core-12.sql:232-256`（`tags` 在 `:241`）、`server/database/migrations/20261218_0020_create_article_table.sql:14`；D-024 已登记「`article.tags`JSON 不便于标签聚合，后续如需标签管理另评审关联表」：`docs/02-进度&过程管理文档/ADR-D-024-资讯模型与周报.md:41`、`:142`。
- 管理端分类/标签接口只透出基础字段并留下扩展 TODO：`contracts/admin.yaml:1255-1438`（分类 CRUD，`x-todo` 见 `:1307`、`:1378`）、`:1439-1518`（标签 CRUD，`x-todo` 见 `:1491`、`:1531`）；资源列表 `:598-676`；资讯列表 `:5234-5288`；`ArticleListItem` 仅 tags 字符串数组 `:11625-11698`。
- C 端资源过滤目前只按 `resource.status=published`、端头/通道、`mp-weixin` 过滤 `link_only`：`openapi.yaml:172-222`（列表）、`:238-258`（详情）；资讯/周报接口无渠道过滤：`openapi.yaml:1513-1663`；分类/标签 C 端只读：`:356-421`、`:2076-2201`。
- 决策基线：D-024 资讯独立模型（`决策台账.md` D-024），D-025 C 端四 tab（D-025）；本 ADR 编号续 D-025 为 **D-026**。

**口径（用户给定）**：
1. 配置单元：资源分类、资源标签、资讯分类/栏目、资讯标签；
2. 内容继承所属分类/标签；一条内容命中多个分类或标签时，**任一**设为「小程序不可见」即整体隐藏（deny-overrides）；
3. 默认所有渠道可见，迁移不改变现有内容在小程序的可见性；
4. APP / H5 / WEB 不受影响，只给小程序加过滤。

## 2. 方案选项与取舍

### 2.1 渠道可见性存储模型

| 方案 | 做法 | 利 | 弊/代价 | 结论 |
|---|---|---|---|---|
| **A. 各配置单元加 `mp_visible TINYINT NOT NULL DEFAULT 1`** | 资源分类、资源标签、资讯分类、资讯标签各加一列；API 布尔字段 `mp_visible` | 最小改动；默认 1 天然满足「迁移不改变现有可见性」；SQL 过滤直接（`=0` 即隐藏）；语义明确仅小程序 | 未来新增其他渠道需再增列/迁移；只支持小程序粒度 | **选定** |
| B. `visible_channels` JSON/数组（默认 `["app","h5","web","mp"]`） | 配置单元存渠道数组，继承时判断数组是否含目标渠道 | 渠道可扩展，无需改表 | JSON 过滤/索引差；默认语义需回填/兼容 NULL；开放 APP/H5/WEB 配置违反「其他渠道不受影响」的当前口径；契约字段与校验更重 | 否（后续确需多渠道差异化再 ADR） |
| C. 通用映射表 `channel_visibility(entity_type, entity_id, channel, visible)` | 多态关联表统一承载 | 不改业务表；任意实体/渠道可扩 | 4 类单元都需多态键无外键约束；每次列表查询多一层 join/子查询；无配置行时需按默认「可见」处理；写入与审计更复杂 | 否（过度设计，违反最小改动） |

`mp_visible` 在 DDL 用 `TINYINT NOT NULL DEFAULT 1`（与 `resource_channel.is_visible` 风格一致，见 `20261216_0005_create_resource_tables.sql:67`），契约 JSON 用 `boolean`，默认 `true`。

### 2.2 资讯分类/栏目模型（`article` 目前只有 `tags`）

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| **A. 新增 `article_category` 扁平表 + `article.category_id` 单分类** | 一个资讯/周报归属 0..1 个栏目；未归类 `NULL` | 符合资讯「栏目/分类」惯例；契约改动小（`ArticleCreateRequest`/`ArticleUpdateRequest` 加可选 `category_id`）；继承判定简单 | 不支持一篇文章多栏目；栏目无父子层级 | **选定**（首版够用；待决 CH-01 确认是否需要多分类/层级） |
| B. `article_category`+ `article_category_rel` 多对多 | 与资源分类结构对齐 | 天然满足「命中多个分类任一隐藏」 | 需新关联表、后台多选与全量替换逻辑、更多索引与校验；资讯场景低频 | 否（若 CH-01 确认多栏目，再增量加 rel 表并保留 `category_id` 兼容） |
| C. 复用 `resource_category` | 资讯与资源共用分类树 | 少一张表 | 污染资源分类树与 C 端 `/categories/tree`；D-024 已明确资讯独立、不与资源共用关联表（`ADR-D-024:41`）；数据范围/权限耦合 | 否 |
| D. 只用标签不建分类 | 资讯分类完全由标签表达 | 零新表 | 无法区分「栏目」与「标签」两个配置单元；用户明确要求资讯分类/栏目 | 否 |

### 2.3 资讯标签模型（`article.tags` 现状为 JSON 字符串数组）

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| **A. 新增 `article_tag` 词典表（按名称匹配 JSON）** | `article_tag(name UNIQUE, slug, status, mp_visible)`；不改 `article.tags` 存储与 API 字符串数组；过滤用 `JSON_CONTAINS` 按名称命中 `mp_visible=0` | 零关联表、零回填即可默认可见；不改既有文章读写字段；符合「标签配置」而非逐条配置 | JSON 匹配无法直接走普通 B-Tree（文章量级小，可接受）；标签改名不回写 `article.tags`（CH-04）；未登记标签默认可见（不隐藏） | **选定** |
| B. `article_tag`+ `article_tag_rel(article_id, tag_id)` 规范关联 | 保存文章时 upsert 标签并替换关联 | 关联完整、SQL join 直接、改名可按 id 传播 | 需改文章保存逻辑与既有数据回填（迁移含 DML，与本轮「纯 DDL」约束不符）；API 是否返回 `tag_ids` 需再定 | 否（后续若需标签聚合/改名传播再评审） |
| C. 与资源标签共享 `resource_tag` | 资讯引用 `resource_tag` 或建通用关联 | 一套标签管理 | 资源 `/tags` 与 C 端 `/tags` 语义被资讯标签污染；资源标签有 `resource_tag_rel` 外键语义，资讯自由标签会混入资源标签库；与 D-024「资讯与素材不共用分类/标签关联表」冲突（`ADR-D-024:41`） | 否 |

### 2.4 继承与过滤口径

- **资源**：有效小程序可见 `mp_visible_effective = NOT EXISTS(所属分类或标签` mp_visible=0`)`；分类树按祖先链级联（任一祖先 `mp_visible=0` 即后代有效不可见；与资源分类树语义一致，见下伪 SQL）；无分类且无标签 → 可见。
- **资讯/周报**：有效小程序可见 = `category_id` 为空或对应 `article_category.mp_visible=1`，且 `article.tags` 中不存在命中 `article_tag.mp_visible=0` 的标签；未归类且无标签/未登记标签 → 可见。
- **渠道矩阵**：`mp` 应用上述过滤；`app`/`h5`/`web` 不应用（与现状一致）；**省略 `channel` 时完全保持现状**（不启用分类/标签过滤）。
- **资源分类祖先级联计算（MySQL 8）**：

```sql
WITH RECURSIVE cat_tree AS (
  SELECT category_id, parent_id, mp_visible FROM resource_category WHERE parent_id = 0
  UNION ALL
  SELECT c.category_id, c.parent_id, (c.mp_visible = 1 AND p.mp_visible = 1)
  FROM resource_category c JOIN cat_tree p ON c.parent_id = p.category_id
)
SELECT 1 FROM cat_tree WHERE category_id = ? AND mp_visible = 0;
```

- **资源列表过滤（`channel=mp`/ 管理端 `mp_visible=false` 反向）**：
  `NOT EXISTS (resource_category_rel JOIN 有效分类 WHERE mp_visible=0) AND NOT EXISTS (resource_tag_rel JOIN resource_tag WHERE mp_visible=0)`。
- **资讯列表过滤（`channel=mp`）**：
  `(category_id IS NULL OR NOT EXISTS(SELECT 1 FROM article_category c WHERE c.category_id=article.category_id AND c.mp_visible=0)) AND NOT EXISTS(SELECT 1 FROM article_tag t WHERE t.mp_visible=0 AND JSON_CONTAINS(COALESCE(article.tags, JSON_ARRAY()), JSON_QUOTE(t.name)))`。
- **详情**：命中隐藏返回 `404/40401`（与既有不可见口径一致，不泄露存在性）。
- 管理端响应字段 `mp_visible` 为继承后的有效值（只读、不落库）；分类响应另给 `mp_visible_effective`（资源分类树用）。
- 审计：沿用既有动作 `category.create/update/delete`、`tag.create/update/delete`，对象类型新增 `article_category`/`article_tag`（`contracts/admin.yaml:6422`、`:6448-6449`）；不新增错误码/权限码（复用 `article.view`/`article.edit`）。

## 3. 落地产出

### 3.1 DDL

- `contracts/db/core-12.sql`：
  - `article` 增 `category_id BIGINT NULL`（`:238`）与索引 `idx_article_category_status(category_id,type,status)`（`:260`），逻辑引用 `article_category.category_id`（不建物理外键，保持 `article` 独立）；
  - 第 14 节新增 `article_category`（`:264-278`，`name`/`slug` 唯一、`status`、`mp_visible`）与 `article_tag`（`:280-292`，`name` 唯一 ≤32、`mp_visible`）。
- 迁移 `server/database/migrations/20261218_0021_add_channel_visibility.sql`（纯 DDL，幂等）：
  - `resource_category`、`resource_tag` 增 `mp_visible TINYINT NOT NULL DEFAULT 1` 及索引；
  - `CREATE TABLE IF NOT EXISTS article_category / article_tag`；
  - `article` 增 `category_id` 与索引；
  - 所有列/索引先查 `information_schema` 再动态执行（与 `20261218_0019_add_resource_biji_source_key.sql` 同风格）；文末 `INSERT IGNORE` 登记 `schema_migrations`；不 `DROP`/`TRUNCATE`/`DELETE`，无 DML 回填（默认可见即不变更现有可见性）。
- 表清单：本增量新增 2 张表（`article_category`、`article_tag`），改 4 张表（`resource_category`、`resource_tag`、`article` 加列；`article` 已在 D-024 新增）。`server/database/migrations/README.md` 本轮按「纯 DDL」约束未改，需后续 docs 任务补 0021 条目。

### 3.2 契约

- `contracts/admin.yaml` `1.0.0-stage3 → 1.1.0-stage3`（无破坏性）：
  - `Category`/`CategoryCreateRequest`/`CategoryUpdateRequest` 增 `mp_visible`，`Category` 另增只读 `mp_visible_effective`（`:7549-7556`）；
  - `Tag`/`TagCreateRequest`/`TagUpdateRequest` 增 `mp_visible`（`:7685-7741` 区域）；
  - 分类/标签管理端点描述与 `x-todo` 更新（`:1313`、`:1320`、`:1384`、`:1391`、`:1497`、`:1537`、`:1544`）；
  - 新增资讯分类/标签管理端点 4 path / 7 op（`:5629-5907` 区域，`x-status: planned`）：`GET/POST /article-categories`、`PATCH/DELETE /article-categories/{category_id}`、`GET/POST /article-tags`、`PATCH /article-tags/{tag_id}`；新增 schema `ArticleCategory*`/`ArticleTag*`；
  - `Resource.mp_visible` 只读（`:7118-7123`）；`ArticleListItem.category_id`+ `mp_visible`；`ArticleCreateRequest`/`ArticleUpdateRequest.category_id`；
  - 列表筛选：`GET /resources` 增 `mp_visible`（`:683`）；`GET /articles` 增 `category_id`/`mp_visible`（`:5310` 区域）；`GET /weeklies` 增 `mp_visible`（`:5605` 区域）；
  - `AuditObjectType` 增 `article_category`/`article_tag`（`:6448-6449`）。
  - 计数：93 path / 118 op → **97 path / 125 op（114 implemented / 11 planned）**。
- `openapi.yaml` `1.7.0-stage3 → 1.8.0-stage3`（无破坏性）：
  - 新增 `components/parameters/ChannelParam`（`:1737`，`channel`query，枚举 `app/h5/web/mp`，非法 `422/40002`）；
  - 挂到 `GET /resources`（`:227`）、`GET /resources/{resource_id}`（`:264`）、`GET /articles`（`:1540`）、`GET /articles/{article_id}`（`:1588`）、`GET /weeklies`（`:1621`）、`GET /weeklies/{article_id}`（`:1664`）；省略时行为不变；
  - 计数不变：32 path / 34 op（34 implemented / 0 planned）。

## 4. 代价、风险与未包含项

- **代价**：新增 2 张表与 4 处列增量；管理端需新增资讯分类/标签页面与文章表单分类字段（后续任务）；`article_tag` 按名称 JSON 匹配无索引加速（文章量小可接受）；资讯分类首版单分类扁平；分类改名需运营同步 `article.tags`（CH-04）。
- **兼容/回退**：全部为可选字段/新列/新表，默认 `mp_visible=1`、`category_id=NULL`；旧客户端与旧实现忽略新字段即可运行；未传 `channel` 的 C 端请求行为不变。回退：`git revert` 本分支提交；DDL 新增列/表保留不影响旧代码（无删表删列）。
- **未包含（显式不扩大范围）**：`GET /search`、`GET /categories/tree`、`GET /tags` 的 `channel` 过滤；C 端 `ZWXC-Star` 平台层自动追加 `channel=mp`；后端/后台实现与种子；`article_tag` 既有标签回填与改名传播；资源分类 `mp_visible` 祖先级联是否可关闭。均登记待决 CH-01~CH-05。
- **测试影响**：`tests/article_acceptance/static_article_contract_check.py:154-158` 仍断言旧版本号 `1.0.0-stage3`/`1.7.0-stage3`，本轮不允许改 `tests/`，需测试任务同步版本断言（否则该静态检查失败）。

## 5. 待决事项（写入 `待决事项.md` 第 23 节）

| 编号 | 事项 | 推荐默认 |
|---|---|---|
| CH-01 | 资讯分类是否需父子层级/一篇文章多分类 | 首版单级扁平 + 单 `category_id` |
| CH-02 | `/search`、`/categories/tree`、`/tags` 是否同步支持 `channel=mp`/ 隐藏不可见分类标签 | 后续单独评审，本轮不动 |
| CH-03 | C 端小程序何时开始传 `channel=mp` | 小程序平台层统一追加后再切，未传前行为不变 |
| CH-04 | `article_tag` 既有 `article.tags` 登记/改名传播方式 | 默认可见不阻塞；后续由文章保存惰性登记或运营手工建标签 |
| CH-05 | 资源分类祖先 `mp_visible=false` 是否级联隐藏后代内容 | 默认级联（按本契约实现口径写入） |

## 6. 验证

- 已执行：PyYAML 解析 `contracts/admin.yaml`、`openapi.yaml` 通过；`$ref` 无悬空；计数一致（admin 97 path / 125 op，114 implemented / 11 planned；openapi 32 path / 34 op，34 implemented）；抽查 `channel` 参数挂载 6 个端点；核对 `core-12.sql` 与迁移 0021 的列/索引一致。
- 未执行：MySQL/MariaDB 实跑迁移（沙箱无库）；redocly/swagger-cli lint（npx 需网络）；PHP/后端与前端编译（本轮未改 `server/app`、`admin/`、`ZWXC-Star/`）。
