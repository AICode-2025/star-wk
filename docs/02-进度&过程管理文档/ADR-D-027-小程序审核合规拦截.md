# ADR D-027 · 微信小程序审核合规拦截（2026-12-18）

> **分支口径（D-029）**：历史上曾按阶段使用集成分支口径，已于 D-029 废弃；现行 `main` 为唯一长驻主干与发布分支，开发从 `main` 开短期分支，发布以 tag（`vX.Y.Z`）标记。以下历史记录保留决策事实，不改写。

> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **关联契约**：`contracts/admin.yaml` `1.1.0-stage3 → 1.2.0-stage3`；`openapi.yaml` `1.8.0-stage3 → 1.9.0-stage3`
> **DDL**：`contracts/db/core-12.sql` 第 15 节；迁移 `server/database/migrations/20261218_0022_create_compliance_tables.sql`
> **编号**：续 D-026 为 **D-027**（独立 ADR，不并入 D-026：D-026 只解决「分类/标签 -> 小程序可见性」，本决策涉及规则库、扫描/命中、发布拦截、超管放行与重扫，数据模型和契约面不同，独立编号便于回退与验收）。

## 1. 背景与需求

素材/文章在发布前需自动识别是否符合微信小程序审核标准，不符合时拦截。管理后台是 APP/H5/WEB/小程序唯一内容源（现状见 D-026，`决策台账.md` D-026）。

**推荐口径（同时登记为待决项 CH-06~CH-08，不阻塞结构设计）**：
1. 默认只拦小程序渠道（`mp`），APP/H5/WEB 不受影响；
2. 首版本地可配置规则库（关键词、正则、品类、外链、二维码、诱导分享、医疗/金融承诺等），预留腾讯云/微信内容安全接口适配位，不接外部依赖；
3. 明确违规 `hard` 硬拦截；灰区 `warn` 警告 + 超管带理由放行，写审计。

**证据（历史基线 + D-026 成果）**：
- 资源发布端点 `contracts/admin.yaml:858-905`（原 `resourcePublish`，`channels` 支持 `h5/mp-weixin/app`，`link_only` 勾选 `mp-weixin` 已拒绝 `422/40002`）；文章发布端点 `contracts/admin.yaml:5484-5525`（`articlePublish` 无渠道）；批量发布仅在原型出现（`docs/03-需求&业务文档/原型与UI/后台-V2/app.js:311`、`:816`），契约当前无批量发布端点。
- 资源/文章内容模型：`contracts/db/core-12.sql:39-79`（`resource`，含 `summary`/`extra`/`storage_kind` 等）、`:235-261`（`article`，含 `title`/`summary`/`tags`/`content_md`/`content_html`）；D-026 已为分类/标签引入 `mp_visible` 与内容 `mp_visible` 继承（`contracts/admin.yaml:7169-7172`、`:12297-12300`），但无发布前合规判定。
- 已有通用任务表可复用：`server/database/migrations/20261216_0006_create_job_tables.sql:11-53`（`job`/`job_item`）、`contracts/admin.yaml` `JobType`（`batch_resource_pricing`/`resource_import`/`biji_import`/`link_check`/`pay_reconcile_daily`/`stat_daily_rollup`）。
- 审计/权限/错误码体系：`contracts/admin.yaml` 错误码表 `:170-196`（42212 为现有最大 422 业务码）、`PermissionCode`（26 码）、`AuditAction`/`AuditObjectType`。
- D-026 已约定 C 端 `channel=mp` 过滤口径与 404 语义（`openapi.yaml:172-260`、`:1513-1670`、`ADR-D-026-小程序渠道可见性.md`§2.4）。

## 2. 方案选项与取舍

### 2.1 检查时机

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| **A. 发布前同步检查（发布动作内）** | 在状态/外链校验后、写发布状态前同步跑本地规则，命中即按口径拦截或放行 | 强一致，无「发布后漏扫」窗口；可覆盖 `draft` 直接发布、批量发布；失败可阻断 | 发布接口增加少量耗时（本地规则内存/正则匹配，内容量级小） | **选定** |
| B. 仅异步扫描 + 发布后拦截 | 发布后扫描再下架 | 发布接口无耗时 | 存在上线窗口，违反「发布前自动识别并拦截」；需回滚/通知机制 | 否 |
| C. 保存时检查、发布不检查 | 创建/更新时扫，发布只读状态 | 保存时即可提示 | 规则更新后旧内容状态过期；直接发布未经保存的内容仍可能漏拦；仍需发布前复扫 | 否（保存可提示，但发布前同步检查不可省） |

### 2.2 规则库与外部适配

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| **A. 本地 DB 规则库 `compliance_rule`+ 引擎适配字段** | 后台 CRUD 维护关键词/正则/品类/外链/二维码/诱导分享/医疗金融等规则；`engine` 默认 `local`，表结构预留 `tencent_cloud`/`wechat_sec` | 无外部依赖、可离线验收；运营可调规则；未来接外部只需新增适配器 | 需持续维护规则与误报；本地正则覆盖有限 | **选定**（规则清单/种子待 CH-07） |
| B. 硬编码规则 | 代码常量 | 零表 | 运营不可配、每次改规则需发版；无命中留痕 | 否 |
| C. 首版直接接腾讯云/微信内容安全 API | 发布时远程调用 | 识别能力强 | 引入外部依赖、密钥/计费/超时/可用性问题；与「不接外部依赖」口径冲突 | 否（预留 `engine` 适配位；后续 ADR 再启用） |

### 2.3 违规分级与处置

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| **A. `hard` 硬拦截 + `warn` 超管带理由放行** | `hard` 任何情况不可放行；`warn` 需 `compliance.override`（默认仅超管）+ 理由 + 二次确认，写审计与状态 `overridden` | 明确红线；灰区可人工兜底；全程可追溯 | 超管操作成本；`warn` 默认仍拦截小程序渠道 | **选定** |
| B. 全部硬拦截 | 命中即拒 | 实现最简单 | 灰区误报导致无法发布；无人工复核 | 否 |
| C. 全部仅警告不拦截 | 仅提示 | 不阻塞发布 | 违规内容可能进入小程序导致提审被拒 | 否 |

### 2.4 状态存储

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| **A. 独立 `content_compliance_state(target_type,target_id,channel)`+ `compliance_scan`/`compliance_hit`** | 状态/原因/放行人按内容+渠道聚合；每次扫描与命中留痕 | 不污染核心 `resource`/`article` 表；资源与文章共用；支持多渠道与历史追溯 | 多 4 张表；查询需 join/批量聚合 | **选定** |
| B. 直接在 `resource`/`article` 加合规列 | 每表加 `mp_compliance_status`/`reason` | 列表查询简单 | 渠道维度扩展差；污染内容表；无扫描/命中留痕 | 否 |
| C. 只存扫描记录不存聚合状态 | 每次查最新 scan | 少一张表 | 发布/列表每次子查询最新记录，重扫/放行语义难表达 | 否 |

## 3. 决策与口径

### 3.1 渠道范围（待决 CH-06）
默认仅 `channel=mp` 参与规则匹配与拦截；`app`/`h5`/`web` 完全不受合规规则影响。规则 `channel`1.2.0 仅允许 `mp`。

### 3.2 同步检查与发布拦截
- **资源 `POST /resources/{id}/publish`**（`contracts/admin.yaml:858-905`）：
  1. 既有状态/平台/外链校验后，若 `channels` 含 `mp-weixin`，同步扫描 `mp` 渠道（`trigger_type=publish`）；
  2. `pass` 或 `warn` 且有效放行（`compliance_override.reason`+ `compliance.override` 权限 + `warn`）：正常发布 `mp-weixin`；放行写 `content_compliance_state.status=overridden`+ 审计 `compliance.override`；
  3. `hard` 或 `warn` 未放行：**仅剔除 `mp-weixin` 渠道**，`h5`/`app` 仍按原流程发布；响应 `PublishResult.blocked_channels[]` 返回 `{channel:"mp-weixin", error_code:42213|42214, scan_id, result, reason, hits[]}`；
  4. 若本次请求的全部渠道均被拦（例如仅勾选 `mp-weixin`）→ 返回 `422/42213`（hard）或 `422/42214`（warn 未放行），`data.compliance` 为 `ComplianceBlockData`（`contracts/admin.yaml:9020`），不写发布状态。
- **文章/周报 `POST /articles/{id}/publish`**（`contracts/admin.yaml:5494`）：文章无渠道勾选；发布前同步扫描 `mp`，`hard`/未放行 `warn` 时文章仍发布（APP/H5/WEB 可见），但 `content_compliance_state.status=block|warn`，C 端 `channel=mp` 过滤/404；响应 `Article.mp_compliance` 暴露状态；可带 `ArticlePublishRequest.compliance_override` 由超管放行。
- **发布前状态/幂等**：合规扫描发生在写发布状态之前；被拦不改变 `resource.status`/`extra.channels`/`publish_task` 幂等结果；同一请求重复提交会重新扫描（规则或内容可能变化）。
- **灰区放行权限**：`compliance.override` 默认仅超管；`reason` 必填 4–500 字；`hard` 不可放行（无 override 路径）；独立复核入口 `POST /compliance/overrides` 仅允许当前状态为 `warn`，否则 `409/40902`；放行写 `audit_log`（动作 `compliance.override`，对象 `content_compliance_state`，记录前后状态与理由）。

### 3.3 批量发布逐条返回
契约暂无批量发布端点（原型 `app.js:311` 仅有前端按钮）。口径固定为：
- 批量发布/批量操作按目标**逐条**执行同步检查与发布，逐条返回 `{target_type, target_id, channel, result, scan_id, error_code, reason, blocked_channels[]}`（资源被拦渠道为 `mp-weixin`，文章置 `mp` 不可见；`error_code` 为 `42213`/`42214` 或空表示成功）；
- 单条被拦/失败不回滚、不中断其他条目；成功条目正常发布；整体响应保留每条结果与汇总计数；
- 批量接口若后续新增，必须复用同一同步检查与 `trigger_type=batch_publish`，不得绕过发布前扫描；
- 批量重扫走 `POST /compliance/rescans`（`job_type=compliance_rescan`），逐条 `job_item` 结果与失败重试复用 `POST /batch-jobs/{job_id}/retry-failed`。

### 3.4 规则更新后的重扫口径
- 规则新增/更新/启用/停用：`compliance_rule.version+1`（更新时）；新发布/手动扫描始终使用当前启用规则，不读取旧状态作为通过依据；
- 存量内容：`content_compliance_state.rule_version` 记录最近扫描时的规则版本快照，小于当前规则集版本的视为过期（后台展示/筛选可据此判断），但**不自动删除或改写旧结果**；
- 重扫通过 `POST /compliance/rescans`（`compliance.manage`+ `confirm=true`）创建异步 `job(job_type=compliance_rescan)`，对已发布资源/文章按当前规则逐条扫描并刷新 `compliance_scan`/`compliance_hit`/`content_compliance_state`；
- 重扫只刷新合规状态，**不自动下架/隐藏已发布内容**；`hard` 命中是否自动隐藏或下架登记 CH-08；规则被软删除后历史命中快照保留可追溯。

### 3.5 C 端不可见语义
C 端不暴露任何内部合规字段（无 `compliance_*`/`mp_compliance`/规则/命中/放行理由）；`channel=mp` 时管理端 `content_compliance_state.status` 为 `block`/`warn` 的资源/文章/周报：列表过滤不返回、详情 `404/40401`（`openapi.yaml:172-260`、`:1513-1670`）；`overridden`/`pass` 正常可见；APP/H5/WEB 与省略 `channel` 保持现状。

## 4. 落地产出

### 4.1 DDL（4 张新表，纯 DDL 幂等）
- `contracts/db/core-12.sql` 第 15 节（`:296-379`）与迁移 `server/database/migrations/20261218_0022_create_compliance_tables.sql`（`CREATE TABLE IF NOT EXISTS`+ `INSERT IGNORE schema_migrations`，无 DML/种子）：
  - `compliance_rule`：`code` 唯一、`rule_type`/`severity`/`applies_to`/`match_field`/`pattern`/`params`/`channel`/`engine`/`status`/`version`/`description`/`created_by`/`updated_by`；`engine` 预留 `tencent_cloud`/`wechat_sec`；
  - `compliance_scan`：目标/渠道/触发来源/引擎/规则版本快照/结果/命中计数/操作人/`request_id`/`scanned_at`；
  - `compliance_hit`：扫描明细，快照 `rule_code`/`rule_type`/`severity`、`field_name`、截断脱敏 `matched_snippet`，外键 `scan_id → compliance_scan`；
  - `content_compliance_state`：主键 `(target_type,target_id,channel)`，`status`/`reason`/`latest_scan_id`/`rule_version`/`hit_count`/`overridden_by`/`override_reason`/`overridden_at`。
- `server/database/migrations/README.md` 按「纯 DDL」约束本轮未改，需后续 docs 任务补 0021/0022 条目。

### 4.2 管理端契约 `contracts/admin.yaml` `1.1.0-stage3 → 1.2.0-stage3`（无破坏性）
- 新增 7 path / 11 op（全部 `x-status: planned`，`:5924-6360` 区域）：`GET/POST /compliance/rules`、`GET/PATCH/DELETE /compliance/rules/{rule_id}`、`POST/GET /compliance/scans`、`GET /compliance/scans/{scan_id}`、`POST /compliance/overrides`、`POST /compliance/rescans`、`GET /compliance/items`；
- 字段：`Resource.mp_compliance`、`ArticleListItem.mp_compliance`（`ContentComplianceSummary`）；`PublishResult.blocked_channels`；`ResourcePublishRequest.compliance_override`；`ArticlePublishRequest.compliance_override`；错误码 `42213`/`42214`（`:195-196`）+ `ComplianceBlockData`；权限码 `compliance.view`/`compliance.manage`/`compliance.override`（共 29 码）；审计动作 6 个、对象类型 3 个（`:6849`、`:6921`）；`JobType` 新增 `compliance_rescan`；新增 `Compliance*`/`ContentCompliance*`schema。
- 计数：**104 path / 136 op（114 implemented / 22 planned）**（D-026 后为 97/125，114/11；新增 7/11 planned）。
- `tests/article_acceptance/static_article_contract_check.py:154-158` 仍断言旧版本，本轮不改 `tests/`，需测试任务同步 1.2.0/1.9.0。

### 4.3 C 端契约 `openapi.yaml` `1.8.0-stage3 → 1.9.0-stage3`
- 无新增 path/schema/字段；仅更新描述：`channel=mp` 下合规 `block`/`warn` 列表不可见、详情 `404/40401`，不暴露内部合规字段；`channel` 省略与 `app/h5/web` 行为不变；计数不变 32 path / 34 op。
- 兼容说明：C 端无字段变化，旧客户端/旧实现不受影响；小程序切换传 `channel=mp` 的时机沿用 D-026 CH-03。

## 5. 代价、风险与待决

- **代价**：新增 4 张表与 11 个管理端 planned 端点；发布链路增加同步扫描耗时；本地关键词/正则存在误报漏报，需运营维护规则（规则清单/种子待 CH-07）；`compliance_hit` 与 `compliance_scan` 会随发布/重扫增长，需按保留周期归档（待运营口径）。
- **风险**：规则配置过严影响发布体验（灰区放行兜底）；重扫任务量大需限流/复用单实例 worker（429/42902 复用导入积压阈值逻辑）；外部引擎适配位仅字段预留，接入需另 ADR。
- **回退**：`git revert` 本分支提交；DDL 新表保留不影响旧代码；发布端点 `x-todo` 已注明实现同批落地，未实现前忽略合规段即可；未改业务代码。
- **待决（写入 `待决事项.md`§24，CH-06~CH-08）**：
  - CH-06 口径 1：默认只拦小程序渠道、APP/H5/WEB 不受影响（是否扩展到其他渠道）；
  - CH-07 口径 2：本地可配置规则库/默认规则清单与种子、外部内容安全适配位（不接外部依赖）；
  - CH-08 口径 3：`hard` 硬拦截/`warn` 超管带理由放行+审计；规则更新后存量 `hard` 命中是否自动隐藏/下架。

## 6. 验证
- 已执行：PyYAML 解析 `contracts/admin.yaml`、`openapi.yaml` 通过；`$ref` 无悬空；计数（admin 104 path / 136 op，114 implemented / 22 planned；openapi 32 path / 34 op）；核对 `core-12.sql` 第 15 节与迁移 0022 四表定义一致；核对 C 端 schema 未新增合规字段。
- 未执行：MySQL/MariaDB 实跑迁移、redocly/swagger-cli、后端/前端编译（本轮未改业务代码）。
