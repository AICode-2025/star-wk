# 核心 12 张表 ERD 与全量模型关系（含 1A RBAC/会话 8 表、1A 资源域 6 表与 0.2.2 草案 3 表，共 29 表）

> **分支口径（D-029）**：历史上曾按阶段使用集成分支口径，已于 D-029 废弃；现行 `main` 为唯一长驻主干与发布分支，开发从 `main` 开短期分支，发布以 tag（`vX.Y.Z`）标记。以下历史记录保留决策事实，不改写。

> **1B 更新（2026-12-16）**：阶段 1B 新增 3 表（`payment_config`、`pay_reconcile_diff`、`refund_record`），累计 32 表；核心 12 表结构不变。1B 表清单/ERD/数据字典/状态机见 [阶段1B数据模型与状态机.md](阶段1B数据模型与状态机.md)，DDL 草案见 [contracts/db/stage1b-tables.sql](../../contracts/db/stage1b-tables.sql)。

> 依据：[星辰微库新项目规划](../01-项目规划文档/星辰微库新项目规划.md) §6、§9；[总体架构与数据模型](总体架构与数据模型.md) §4；[需求清单与业务规则](../03-需求&业务文档/需求清单与业务规则.md) §5；[开发规范与接口约定](../05-开发文档/开发规范与接口约定.md) §2.4、§2.5、§9；[决策台账](../02-进度&过程管理文档/决策台账.md) D-015、D-016；[管理端契约](../contracts/admin.yaml) `0.2.2-stage1a`。
> DDL：核心 12 表 `contracts/db/core-12.sql`（已冻结，结构不变）；1A RBAC/会话 8 表 `server/database/migrations/20261216_0004_create_rbac_auth_tables.sql`；1A 资源域 6 表 `server/database/migrations/20261216_0005_create_resource_tables.sql`；**0.2.2-stage1a 草案新增 `upload_record`、`job`、`job_item`3 表（DDL 待 P1A-43/P1A-46 迁移评审，未入 `server/database/migrations/`）**；字段级字典：[数据字典-核心12表.md](数据字典-核心12表.md)。
> 口径：MySQL 8 / InnoDB / utf8mb4；金额 `decimal(10,2)`；时间 `datetime`；不含 `app_id`/`tenant_id`；不含种子数据；累计 **29 张表**（核心 12 + 1A RBAC/会话 8 + 1A 资源域 6 + 0.2.2 草案 3，其中已落地 DDL 26 张），已冻结核心 12 表结构不变。

## 1. 核心 12 张表清单与取舍依据

文档未给出「核心 12 张」的固定边界（`总体架构与数据模型.md:90`、`总体架构与数据模型.md:294` A1 均写明「具体表数以阶段 0 的 DDL 评审为准」）。本次按已批准的主链「资源 → 用户 → 订单/支付 → 权益/会员 → 审计」选取最小可评审闭环，表名与字段全部来自文档已有概念，不新增业务概念。

| # | 表 | 所属域 | 入选依据（文档位置） |
|---|---|---|---|
| 1 | `resource` | 资源 | `总体架构与数据模型.md:109-135` 单资源主表字段、`项目规划.md:288-316`、R23/D-016 |
| 2 | `resource_asset` | 资源 | `总体架构与数据模型.md:137-147`、`项目规划.md:318-328`、R23 |
| 3 | `user` | 用户 | `总体架构与数据模型.md:96` 用户域代表表；订单/权益归属主体 |
| 4 | `user_auth` | 用户 | `总体架构与数据模型.md:96`、`217` 唯一键 `(platform,openid)`；D-015 分端 openid + unionid 打通 |
| 5 | `vip_plan` | 会员 | `总体架构与数据模型.md:158`、R16「后台可配会员计划」 |
| 6 | `order` | 交易 | `总体架构与数据模型.md:153`、`214` 唯一键 `order_no` 与索引 `(user_id,status)`、`(biz_type,biz_id)`；R24 |
| 7 | `payment_record` | 交易 | `总体架构与数据模型.md:154`、`215` 唯一键 `transaction_id`；R24/规划 §9.4 |
| 8 | `entitlement` | 权益 | `总体架构与数据模型.md:157`、`213` 唯一键 `(user_id,resource_id,source_type,source_id)`；R24 |
| 9 | `setting` | 配置 | `总体架构与数据模型.md:160` `key/value/type/version`；`membership_unlocks_all` 开关与版本（规划 §9.3） |
| 10 | `admin_user` | 身份权限 | `总体架构与数据模型.md:183` 账号、密码哈希、状态；后台鉴权主体 |
| 11 | `audit_log` | 治理 | `总体架构与数据模型.md:185`、`220` 前后值/操作人/对象/IP/UA/`request_id` 与三条索引；规划 §7.3 |
| 12 | `publish_task` | 自动化 | `总体架构与数据模型.md:235` 通道可见性用 `extra.channels` 与 `publish_task` 表达；`开发规范与接口约定.md:75` 幂等键 `(resource_id,channel,platform)` |

### 1.1 取舍与未纳入项

- **`resource_channel`（CF-01 暂按 D-016 补建，未最终拍板）**：D-016 列入 `resource_channel`，而 `03`/`04` 早期写法为「不建通道路由表、通道可见性用 `resource.extra.channels`+ `publish_task`」；`p1a_resource` 迁移 `20261216_0005` 按 D-016 暂补建该表。约定边界：`resource.extra.channels` 为通道可见性快照，`resource_channel` 为按 `(resource_id,channel,platform)` 的结构化可见性投影（`is_visible`/`sort`），`publish_task` 为发布任务与幂等真源；三者由发布/下架事务同步维护（详见 `contracts/admin.yaml`0.2.1 信息段）。最终保留/移除见 P1A-25（原 CF-01）。
- **`resource_category` 等资源域 6 表（1A 增量落地）**：文档未定义分类与 `resource` 的关联字段（原 `resource` 字段表无 `category_id`）；`p1a_resource` 迁移 `20261216_0005` 以 `resource_category` 分类主表 + `resource_category_rel(resource_id, category_id)` 多对多关系落地，并补 `resource_tag`/`resource_tag_rel`、`resource_channel`、`resource_owner`，不改已冻结核心 12 表，详见第 3.3 节；`resource_category` 关联方式（多对多）与表命名最终确认仍见 P0-08。
- **RBAC 四表（`role`/`permission`/`role_permission`/`user_role`）未纳入**：核心 12 只放后台身份入口 `admin_user`；单应用 RBAC 作为一组在后续阶段补齐（`总体架构与数据模型.md:184`、Q11）。
- **退款/对账/支付配置未纳入**：`refund_record`、`pay_reconcile_diff`、`payment_config` 属 1B/阶段 2 资金链完善，后续补齐；本次先锁 `order`/`payment_record` 唯一键。
- **其余资源治理、专题、CMS、导入自动化、集成治理表**均按文档 4.1 分组在后续阶段补齐，见第 4 节。
- 全量口径：规划曾写「核心业务表约 42 张」（`项目规划.md:283`，**该 42 张口径已过期**；D-018 CF-03 按核心 12 张关闭、D-018 P0-01 A 确认核心 12 张冻结），`总体架构与数据模型.md:90` 写明以阶段 0 DDL 评审为准；文档 4.1 分组共列出 **62** 个表名（含 CMS/自动化/治理配套），阶段 0 落地 12 张，其余 50 张按阶段补齐。
- **1A 增量（本文件 2026-12-16 更新）**：
  - `p1a_auth` 新增 8 张 RBAC/会话/登录防护表——`role`、`permission`、`role_permission`、`user_role`、`role_category`、`admin_profile`、`admin_session`、`admin_login_attempt`；其中前 4 张属文档 4.1「身份权限」域原列表明细，后 4 张为 1A 落地补充表。
  - `p1a_resource` 新增 6 张资源域表——`resource_category`、`resource_tag`、`resource_tag_rel`（原文档 4.1 清单内）与 `resource_category_rel`、`resource_channel`、`resource_owner`（1A 落地补充表）。
  - **累计 29 张表（12 → 20 → 26 → 29，其中 0.2.2 草案 3 表 DDL 待迁移）**；已冻结核心 12 表（`resource`、`resource_asset`、`user`、`user_auth`、`vip_plan`、`order`、`payment_record`、`entitlement`、`setting`、`admin_user`、`audit_log`、`publish_task`）结构与字段一律不变；
  - 0.2.2 草案新增表（见 `数据字典-核心12表.md` 第 27–29 节）：`upload_record`（上传回调 ready 凭据，资源资产必须引用，A-27/P1-6）、`job`/`job_item`（批量改价任务与子项，A-17）；另 `setting.key=link_domain_whitelist` 承载外链白名单（A-12）、侵权下架复用 `resource.status`+`audit_log`（A-16）不新增表；`display_name`/`last_login_at` 通过 `admin_profile` 扩展，不改 `admin_user`；资源分类/标签/通道/归属通过新增表承载，不改 `resource`/`resource_asset`。

## 2. ERD（核心 12 表）

```mermaid
erDiagram
    user {
        BIGINT user_id PK "用户主键"
        VARCHAR nickname "昵称"
        VARCHAR avatar "头像 URL"
        TINYINT status "1 正常 0 禁用"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    user_auth {
        BIGINT auth_id PK "认证记录主键"
        BIGINT user_id FK "所属用户"
        VARCHAR platform "登录平台，如 mp-weixin / h5"
        VARCHAR openid "平台内用户标识"
        VARCHAR unionid "微信开放平台 unionid"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    resource {
        BIGINT resource_id PK "资源主键"
        VARCHAR type "资源类型"
        JSON extra "扩展字段：subtype、外链、可见性、付费策略等"
        VARCHAR format "格式"
        VARCHAR title "标题"
        VARCHAR subtitle "副标题"
        TEXT summary "摘要"
        BIGINT size_bytes "主文件大小；仅外链为 0"
        VARCHAR storage_kind "hosted / link_only"
        VARCHAR storage_key "对象存储 key"
        VARCHAR storage_provider "存储供应商标识"
        VARCHAR bucket "存储桶"
        VARCHAR region "存储区域"
        CHAR checksum_sha256 "SHA-256 校验值"
        VARCHAR preview_key "预览图/样章 key"
        JSON metadata "元数据"
        VARCHAR license_type "授权类型"
        VARCHAR license_status "授权状态"
        DATETIME license_expire_at "授权到期时间"
        VARCHAR source_type "来源类型"
        VARCHAR source_ref "来源引用"
        INT version "版本号"
        BIGINT version_of "前一版本资源 ID"
        TINYINT is_paid "是否付费"
        DECIMAL price "资源价格"
        VARCHAR access_mode "访问模式"
        VARCHAR status "资源状态"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    resource_asset {
        BIGINT asset_id PK "附属文件主键"
        BIGINT resource_id FK "所属资源"
        VARCHAR role "main / preview / attachment / package"
        VARCHAR kind "thumb / sample / transcode / ocr / source_zip"
        VARCHAR storage_key "对象存储 key"
        VARCHAR storage_provider "存储供应商标识"
        VARCHAR bucket "存储桶"
        VARCHAR region "存储区域"
        VARCHAR format "文件格式"
        BIGINT size_bytes "文件大小"
        CHAR checksum_sha256 "SHA-256 校验值"
        VARCHAR status "uploading / ready / failed"
        INT sort "排序"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    vip_plan {
        BIGINT plan_id PK "会员计划主键"
        VARCHAR name "会员计划名称"
        VARCHAR level "会员等级标识"
        DECIMAL price "会员计划价格"
        INT duration_days "有效周期（天）"
        TEXT benefits "权益说明"
        TINYINT is_on_sale "是否上架"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    order {
        BIGINT order_id PK "订单主键"
        VARCHAR order_no UK "业务订单号"
        BIGINT user_id FK "下单用户"
        VARCHAR biz_type "resource / vip / score / topic"
        BIGINT biz_id "业务对象 ID"
        DECIMAL amount "订单金额"
        VARCHAR status "created / paid / fulfilled / closed / refunded"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    payment_record {
        BIGINT payment_id PK "支付记录主键"
        BIGINT order_id FK "关联订单"
        VARCHAR provider "wechat / alipay"
        VARCHAR transaction_id UK "支付渠道交易号"
        DECIMAL amount "支付金额"
        VARCHAR status "支付记录状态"
        DATETIME paid_at "支付成功时间"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    entitlement {
        BIGINT entitlement_id PK "权益主键"
        BIGINT user_id FK "用户"
        BIGINT resource_id FK "资源"
        VARCHAR source_type "membership / order / admin"
        BIGINT source_id "来源记录 ID"
        DATETIME granted_at "授予时间"
        DATETIME expire_at "过期时间；NULL 不过期"
        VARCHAR status "active / expired / revoked"
        INT version "权益版本号"
        DATETIME updated_at "更新时间"
    }

    setting {
        VARCHAR key PK "配置键，如 membership_unlocks_all"
        TEXT value "配置值"
        VARCHAR type "值类型"
        INT version "配置版本"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    admin_user {
        BIGINT admin_id PK "管理员主键"
        VARCHAR username UK "后台登录账号"
        VARCHAR password_hash "password_hash 哈希"
        TINYINT status "1 启用 0 禁用"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    audit_log {
        BIGINT audit_id PK "审计日志主键"
        BIGINT actor_id "操作人 admin_id；系统任务为 0"
        VARCHAR action "动作标识"
        VARCHAR object_type "对象类型"
        VARCHAR object_id "对象 ID"
        JSON before_value "变更前值（已脱敏）"
        JSON after_value "变更后值（已脱敏）"
        VARCHAR ip "操作 IP"
        VARCHAR user_agent "User-Agent"
        VARCHAR request_id "请求链路 ID"
        DATETIME created_at "操作时间"
    }

    publish_task {
        BIGINT task_id PK "发布任务主键"
        BIGINT resource_id FK "待发布资源"
        VARCHAR channel "发布通道"
        VARCHAR platform "目标平台"
        VARCHAR status "pending / running / success / failed"
        INT retry_count "已重试次数"
        VARCHAR error_message "最近一次失败原因"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    user ||--o{ user_auth : "拥有分端身份"
    user ||--o{ order : "下单"
    user ||--o{ entitlement : "持有权益"
    resource ||--o{ resource_asset : "包含文件"
    resource ||--o{ publish_task : "生成发布任务"
    resource ||--o{ entitlement : "被授予权益"
    order ||--o{ payment_record : "产生支付记录"
    order ||..o{ entitlement : "source_type=order 逻辑关联"
    vip_plan ||..o{ order : "biz_type=vip 时 biz_id 逻辑关联"
    admin_user ||..o{ audit_log : "actor_id 逻辑关联（无外键）"
```

> 实线为数据库外键；虚线为多态/逻辑关联，不建外键：`order.biz_id` 按 `biz_type` 多态指向 `resource`/`vip_plan` 等；`entitlement.source_id` 按 `source_type` 多态指向 `order`/会员来源/后台补发；`audit_log.actor_id` 允许系统任务为 `0`。

### 2.1 1A 新增 8 表 ERD（RBAC / 会话 / 登录防护）

```mermaid
erDiagram
    admin_user {
        BIGINT admin_id PK "管理员主键（核心 12 表，不改）"
        VARCHAR username UK "后台登录账号"
        VARCHAR password_hash "password_hash 哈希"
        TINYINT status "1 启用 0 禁用（接口输出 active/disabled）"
    }

    admin_profile {
        BIGINT admin_id PK,FK "管理员 ID（1:1）"
        VARCHAR display_name "显示名"
        DATETIME last_login_at "最近登录时间"
        DATETIME updated_at "更新时间"
    }

    role {
        BIGINT role_id PK "角色主键"
        VARCHAR name UK "角色名称；内置：超管/运营（**D-022 合并原"内容编辑 + 审核员"**）"
        VARCHAR description "角色说明"
        VARCHAR data_scope "self / category / all"
        TINYINT is_builtin "是否内置：1 是 0 否"
        TINYINT status "1 启用 0 禁用"
    }

    permission {
        BIGINT permission_id PK "权限主键"
        VARCHAR perm_code UK "权限码 domain.action"
        VARCHAR name "权限名称"
        VARCHAR module "所属模块"
        VARCHAR description "权限说明"
    }

    role_permission {
        BIGINT role_id PK,FK "角色 ID"
        BIGINT permission_id PK,FK "权限 ID"
        DATETIME created_at "创建时间"
    }

    user_role {
        BIGINT admin_id PK,FK "管理员 ID"
        BIGINT role_id PK,FK "角色 ID"
        DATETIME created_at "创建时间"
    }

    role_category {
        BIGINT role_id PK,FK "角色 ID"
        BIGINT category_id PK "指定分类 ID（无外键）"
        DATETIME created_at "创建时间"
    }

    admin_session {
        CHAR session_id PK "Session 令牌 SHA-256 摘要"
        BIGINT admin_id FK "管理员 ID"
        VARCHAR csrf_token "CSRF 令牌"
        VARCHAR ip "登录 IP"
        VARCHAR user_agent "登录 UA"
        DATETIME expires_at "过期时间"
        DATETIME last_seen_at "最近访问时间"
    }

    admin_login_attempt {
        BIGINT attempt_id PK "记录主键"
        VARCHAR username "归一化登录账号"
        VARCHAR ip "来源 IP"
        TINYINT success "1 成功 0 失败"
        DATETIME created_at "尝试时间"
    }

    admin_user ||--o| admin_profile : "扩展资料（FK）"
    admin_user ||--o{ user_role : "绑定角色（FK）"
    role ||--o{ user_role : "被管理员绑定（FK）"
    role ||--o{ role_permission : "配置权限（FK）"
    permission ||--o{ role_permission : "被角色引用（FK）"
    role ||--o{ role_category : "指定分类范围（FK）"
    admin_user ||--o{ admin_session : "登录会话（FK）"
    admin_user ||..o{ audit_log : "actor_id 逻辑关联（无 FK，核心 12 表）"
    admin_login_attempt }..|| admin_user : "username 逻辑关联（无 FK）"
    role_category }..o{ resource_category : "category_id 逻辑关联（resource_category 已建模，0005 未补 FK）"
```

> 1A 8 表均为新增表，**不修改已冻结核心 12 表**；`user_role.admin_id`、`admin_profile.admin_id`、`admin_session.admin_id` 外键指向 `admin_user.admin_id`（`ON DELETE RESTRICT`）；`role_category.category_id` 在 0004 建表时因 `resource_category` 尚未建模不设外键，`p1a_resource` 迁移 `0005` 落地 `resource_category` 后**仍未补外键**（待评估补 FK，见第 6 节）；`admin_login_attempt` 不设外键（按归一化 `username` 记录失败计数，兼容不存在账号）；`audit_log.actor_id` 保持逻辑关联无外键（系统任务/匿名登录为 `0`）。

### 2.2 1A 资源域 6 表 ERD（分类 / 标签 / 通道 / 归属）

```mermaid
erDiagram
    resource {
        BIGINT resource_id PK "资源主键（核心 12 表，不改）"
        JSON extra "扩展 JSON；含 channels 可见性快照"
        VARCHAR storage_kind "hosted / link_only"
        VARCHAR status "draft / pending_review / published / offline 等"
    }

    resource_category {
        BIGINT category_id PK "分类主键"
        BIGINT parent_id "父分类 ID，0 顶层"
        VARCHAR name "分类名称"
        VARCHAR slug UK "英文标识（NULL 唯一）"
        INT sort "排序值"
        TINYINT status "1 active / 0 disabled"
    }

    resource_tag {
        BIGINT tag_id PK "标签主键"
        VARCHAR name UK "标签名称"
        VARCHAR slug UK "英文标识（NULL 唯一）"
        TINYINT status "1 active / 0 disabled"
    }

    resource_category_rel {
        BIGINT resource_id PK,FK "资源 ID"
        BIGINT category_id PK,FK "分类 ID"
        DATETIME created_at "创建时间"
    }

    resource_tag_rel {
        BIGINT resource_id PK,FK "资源 ID"
        BIGINT tag_id PK,FK "标签 ID"
        DATETIME created_at "创建时间"
    }

    resource_channel {
        BIGINT channel_id PK "通道记录主键"
        BIGINT resource_id FK "资源 ID"
        VARCHAR channel "h5 / mp-weixin / app"
        VARCHAR platform "h5 / mp-weixin / android / ios / harmony"
        TINYINT is_visible "1 可见 / 0 下架"
        INT sort "排序"
    }

    resource_owner {
        BIGINT resource_id PK,FK "资源 ID（1:1）"
        BIGINT created_by "创建人 admin_user.admin_id"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }

    resource ||--o{ resource_category_rel : "关联分类（FK RESTRICT）"
    resource_category ||--o{ resource_category_rel : "被资源关联（FK RESTRICT）"
    resource ||--o{ resource_tag_rel : "关联标签（FK RESTRICT）"
    resource_tag ||--o{ resource_tag_rel : "被资源关联（FK RESTRICT）"
    resource ||--o{ resource_channel : "通道可见性投影（FK RESTRICT）"
    resource ||--o| resource_owner : "创建人归属（FK RESTRICT）"
    resource_channel }..o{ publish_task : "(resource_id,channel,platform) 业务对应（无 FK）"
    role_category }..o{ resource_category : "category_id 逻辑关联（无 FK）"
```

> 1A 资源域 6 表均为 `p1a_resource` 增量迁移 `20261216_0005_create_resource_tables.sql` 新增，**不修改已冻结核心 12 表**：`resource_category`/`resource_tag`/`resource_tag_rel` 对应文档 4.1 原清单，`resource_category_rel`/`resource_channel`/`resource_owner` 为 1A 落地补充表。`resource_category_rel`/`resource_tag_rel` 为多对多关联（对应契约 `Resource.category_ids`/`tag_ids`）；`resource_channel` 按 D-016 暂补建（CF-01 未最终拍板），与 `resource.extra.channels`（快照）、`publish_task`（任务真源）边界见契约 0.2.1；`resource_owner` 为内部归属表，为数据范围 `self` 提供 `created_by`（契约 `Resource.created_by` 待回填，P1A-27）。

## 3. 表清单（用途 / 关键字段 / 唯一键 / 索引）

| 表 | 用途 | 主键 | 关键字段 | 唯一键 | 其他索引 | 外键 |
|---|---|---|---|---|---|---|
| `user` | C 端用户主档 | `user_id` | `nickname`、`avatar`、`status` | — | `idx_status(status)` | — |
| `user_auth` | 多端登录身份；分端 openid，unionid 打通 | `auth_id` | `user_id`、`platform`、`openid`、`unionid` | `uk_platform_openid(platform,openid)` | `idx_user_id(user_id)`、`idx_unionid(unionid)` | `user_id → user.user_id` |
| `resource` | 单资源主表，承载全部资源类型 | `resource_id` | `type`、`extra`、`storage_kind`、`title`、`license_*`、`source_*`、`version`、`is_paid`、`price`、`access_mode`、`status` | — | `idx_type_status(type,status)`、`idx_storage_kind(storage_kind)`、`idx_updated_at(updated_at)`、`idx_license_expire(license_status,license_expire_at)`、`idx_checksum_sha256(checksum_sha256)` | — |
| `resource_asset` | 资源附属文件（原件/预览/附件/压缩包） | `asset_id` | `resource_id`、`role`、`kind`、`storage_*`、`format`、`size_bytes`、`checksum_sha256`、`status` | — | `idx_resource_role(resource_id,role)`、`idx_storage_key(storage_key)` | `resource_id → resource.resource_id` |
| `vip_plan` | 会员计划（后台可配、上下架） | `plan_id` | `name`、`level`、`price`、`duration_days`、`benefits`、`is_on_sale` | — | `idx_on_sale(is_on_sale)` | — |
| `order` | 订单主表；`biz_type` 显式分派 | `order_id` | `order_no`、`user_id`、`biz_type`、`biz_id`、`amount`、`status` | `uk_order_no(order_no)` | `idx_user_status(user_id,status)`、`idx_biz_type_biz(biz_type,biz_id)` | `user_id → user.user_id` |
| `payment_record` | 支付流水；回调幂等 | `payment_id` | `order_id`、`provider`、`transaction_id`、`amount`、`status`、`paid_at` | `uk_transaction_id(transaction_id)` | `idx_order_id(order_id)` | `order_id → order.order_id` |
| `entitlement` | 权益显式授予；访问判定单一事实源 | `entitlement_id` | `user_id`、`resource_id`、`source_type`、`source_id`、`granted_at`、`expire_at`、`status`、`version` | `uk_entitlement(user_id,resource_id,source_type,source_id)` | `idx_user_status_expire(user_id,status,expire_at)`、`idx_resource_id(resource_id)` | `user_id → user.user_id`、`resource_id → resource.resource_id` |
| `setting` | 类型化系统配置（含 `membership_unlocks_all`） | `key` | `key`、`value`、`type`、`version` | 主键 `key` 唯一 | — | — |
| `admin_user` | 后台管理员账号 | `admin_id` | `username`、`password_hash`、`status` | `uk_username(username)` | — | — |
| `audit_log` | 只追加审计日志 | `audit_id` | `actor_id`、`action`、`object_type`、`object_id`、`before_value`、`after_value`、`ip`、`user_agent`、`request_id`、`created_at` | — | `idx_created_at(created_at)`、`idx_actor_created(actor_id,created_at)`、`idx_object(object_type,object_id)` | — |
| `publish_task` | 手动勾选端后的发布任务；单端可重试 | `task_id` | `resource_id`、`channel`、`platform`、`status`、`retry_count`、`error_message` | `uk_resource_channel_platform(resource_id,channel,platform)` | `idx_status_updated(status,updated_at)` | `resource_id → resource.resource_id` |

### 3.1 任务要求必含的唯一键核对

| 要求 | 落点 |
|---|---|
| `order_no` 唯一 | `order.uk_order_no(order_no)`（`contracts/db/core-12.sql` 第 6 表） |
| `transaction_id` 唯一 | `payment_record.uk_transaction_id(transaction_id)`（第 7 表） |
| `entitlement (user_id,resource_id,source_type,source_id)` 唯一 | `entitlement.uk_entitlement(...)`（第 8 表） |
| 无 `app_id` | 12 张表均无 `app_id`/ `tenant_id` 列 |

### 3.2 1A 新增 8 表清单（RBAC / 会话 / 登录防护）

> DDL 真源：`server/database/migrations/20261216_0004_create_rbac_auth_tables.sql`；均 `CREATE TABLE IF NOT EXISTS`、无 `app_id`/`tenant_id`、不含种子数据。种子（`AdminSeedData`，`p1a_auth` 当前实现）初始化 16 个权限码与 3 个内置角色（超管/内容编辑/审核员——**D-022 合并为超管/运营两角色，权限码移除 `resource.review`/`resource.submit_review`**）；契约 `0.2.0-stage1a` 草案默认 18 个权限码（补充 `resource.view`、`entitlement.manage`，待 P1A-14 拍板后补种子）。

| 表 | 用途 | 主键 | 关键字段 | 唯一键 | 其他索引 | 外键 |
|---|---|---|---|---|---|---|
| `role` | 后台角色与数据范围 | `role_id` | `name`、`description`、`data_scope(self/category/all)`、`is_builtin`、`status(1/0)` | `uk_role_name(name)` | — | — |
| `permission` | 权限码字典 | `permission_id` | `perm_code`、`name`、`module`、`description` | `uk_perm_code(perm_code)` | `idx_module(module)` | — |
| `role_permission` | 角色-权限关联 | 联合主键 `(role_id, permission_id)` | `created_at` | 主键即唯一 | `idx_rp_permission(permission_id)` | `role_id → role.role_id`、`permission_id → permission.permission_id` |
| `user_role` | 管理员-角色关联 | 联合主键 `(admin_id, role_id)` | `created_at` | 主键即唯一 | `idx_ur_role(role_id)` | `admin_id → admin_user.admin_id`、`role_id → role.role_id` |
| `role_category` | 角色数据范围-指定分类 | 联合主键 `(role_id, category_id)` | `created_at` | 主键即唯一 | `idx_rc_category(category_id)` | `role_id → role.role_id`；`category_id` 无外键（`resource_category` 已在 `0005` 建表，但 `0004` 未补 FK，待评估） |
| `admin_profile` | 管理员扩展资料（显示名/最近登录） | `admin_id` | `display_name`、`last_login_at`、`updated_at` | 主键即唯一（1:1） | — | `admin_id → admin_user.admin_id` |
| `admin_session` | 管理端会话（只存令牌摘要） | `session_id`（SHA-256） | `admin_id`、`csrf_token`、`ip`、`user_agent`、`expires_at`、`last_seen_at` | 主键即唯一 | `idx_session_admin(admin_id)`、`idx_session_expires(expires_at)` | `admin_id → admin_user.admin_id` |
| `admin_login_attempt` | 登录失败/成功计数（失败锁定） | `attempt_id` | `username`（归一化）、`ip`、`success`、`created_at` | — | `idx_attempt_username_created(username, created_at)`、`idx_attempt_ip_created(ip, created_at)` | —（按 username 逻辑关联 `admin_user`） |

### 3.3 1A 新增 6 表清单（资源域：分类 / 标签 / 通道 / 归属）

> DDL 真源：`server/database/migrations/20261216_0005_create_resource_tables.sql`；均 `CREATE TABLE IF NOT EXISTS`、无 `app_id`/`tenant_id`、DDL 不含种子数据（分类/标签最小种子由 `ResourceSeedData` 与 `php think db:seed` 写入，只补缺不覆盖）。

| 表 | 用途 | 主键 | 关键字段 | 唯一键 | 其他索引 | 外键 |
|---|---|---|---|---|---|---|
| `resource_category` | 资源分类主表（树形 `parent_id`） | `category_id` | `parent_id`、`name`、`slug`、`sort`、`status(1/0)` | `uk_resource_category_slug(slug)`、`uk_resource_category_parent_name(parent_id,name)` | `idx_resource_category_parent_sort(parent_id,sort)` | 无（`parent_id` 为应用层自关联，DDL 未建自引用 FK；成环由服务层校验） |
| `resource_tag` | 资源标签主表 | `tag_id` | `name`、`slug`、`status(1/0)` | `uk_resource_tag_name(name)`、`uk_resource_tag_slug(slug)` | 唯一键即索引 | 无 |
| `resource_category_rel` | 资源-分类多对多关联（契约 `Resource.category_ids`） | 联合主键 `(resource_id, category_id)` | `created_at` | 联合主键即唯一 | `idx_rcr_category(category_id)` | `resource_id → resource.resource_id`、`category_id → resource_category.category_id`（均 RESTRICT） |
| `resource_tag_rel` | 资源-标签多对多关联（契约 `Resource.tag_ids`） | 联合主键 `(resource_id, tag_id)` | `created_at` | 联合主键即唯一 | `idx_rtr_tag(tag_id)` | `resource_id → resource.resource_id`、`tag_id → resource_tag.tag_id`（均 RESTRICT） |
| `resource_channel` | 通道可见性投影（按 `(resource_id,channel,platform)`；CF-01 暂按 D-016 补建） | `channel_id` | `resource_id`、`channel(h5/mp-weixin/app)`、`platform(h5/mp-weixin/android/ios/harmony)`、`is_visible(1/0)`、`sort` | `uk_resource_channel_platform(resource_id,channel,platform)` | `idx_resource_channel_channel_platform(channel,platform)` | `resource_id → resource.resource_id`（RESTRICT）；与 `publish_task` 为 `(resource_id,channel,platform)` 业务对应，无 FK |
| `resource_owner` | 资源创建人归属（内部表；数据范围 `self` 过滤依据） | `resource_id`（1:1） | `created_by`（`admin_user.admin_id`）、`created_at`、`updated_at` | 主键即唯一 | `idx_resource_owner_created_by(created_by)` | `resource_id → resource.resource_id`（RESTRICT） |

## 4. 与全量模型的关系（后续阶段补哪些；早期「约 42 张」口径已过期，仅历史参考）

文档 `总体架构与数据模型.md:90-105` 的 12 个域共列出 62 个表名；**1A 累计已落地 26 张**（核心 12 + 1A RBAC/会话 8 + 1A 资源域 6；其中来自原 62 表清单 19 张、1A 补充表 7 张＝auth 4 + resource 3），其余 43 张如下（分组与表名均照文档 4.1，不新增概念；补齐阶段为建议，以阶段 0/1A DDL 评审为准）。

| 域 | 已落地（核心 12 + 1A 14） | 后续补齐（43 张） | 与核心 12 / 1A 的关系 / 补齐时机 |
|---|---|---|---|
| 资源 | `resource`、`resource_asset`+ `resource_category`、`resource_tag`、`resource_tag_rel`、`resource_category_rel`（1A 补充）、`resource_channel`（1A 补充，CF-01 暂建）、`resource_owner`（1A 补充） | `resource_meta_index`、`resource_relation`、`resource_version`、`resource_review`、`resource_license`、`resource_source`、`takedown_request`（7） | 分类/标签多对多已由 `resource_category_rel`/`resource_tag_rel` 落地；`resource_channel` 与 `extra.channels`/`publish_task` 边界待 P1A-25（原 CF-01）最终拍板；`resource_owner` 支撑 `self` 数据范围；`resource_review`/`resource_source`/`resource_license` 对应审核持久化与版权；`resource_meta_index`/关系/版本/专题 2 检索与版本；`takedown_request` 投诉下架（1A 侵权路径 / 阶段 3 完整流程） |
| 身份权限 | `admin_user`（核心 12）+ `role`、`permission`、`role_permission`、`user_role`、`role_category`、`admin_profile`、`admin_session`、`admin_login_attempt`（1A 8） | —（0） | 单应用 RBAC + 会话/登录防护已补齐（1A A-01~A-08）；`perm_code` 全局唯一；`admin_profile` 扩展 `admin_user` 的 `display_name`/`last_login_at`，不改核心表 |
| 用户 | `user`、`user_auth` | `user_profile`、`user_relation`（2） | 1A/1B 基础资料可先用 `user` 字段；扩展资料与关系后续补 |
| 权益 | `vip_plan`、`entitlement` | `vip_level`、`vip_order`、`vip_card`、`user_balance_log`、`score_record`（5） | 会员等级/卡密/余额/积分台账后续补；`vip_plan.level` 预留关联 `vip_level` |
| 交易 | `order`、`payment_record` | `refund_record`、`rebate_record`、`payment_config`、`pay_reconcile_diff`（4） | 退款回写 `order`/`entitlement`（1B B-16）；支付配置与每日对账（1B/阶段 2）；分润阶段 3 |
| 资金 | — | `withdraw_apply`、`withdraw_transfer`（2） | 阶段 3；与 `admin_user` 审批、`audit_log` 审计关联 |
| 申请 | — | `author_apply`、`spread_apply`（2） | 阶段 2/3；关联 `user` |
| 配置 | `setting` | `file`、`file_cat`（2） | `file.hash` 唯一；对象存储去重（1A 上传）；`setting` 已承载 `membership_unlocks_all` |
| 专题 | — | `topic`、`topic_resource`（2） | 阶段 2；多对多关联 `resource` |
| CMS | — | `cms_category`、`cms_page`、`cms_fragment`、`cms_position`（4） | 与 C 端资源发布通道分离（规划 §5.6）；CMS 静态化路径，后续阶段 |
| 自动化 | `publish_task` | `knowledge_item`、`ai_job`、`ai_job_step`、`content_draft`、`netdisk_share`、`job`、`job_item`、`import_batch`、`import_item`（9） | `job`/`job_item` 承接 1A 批量改价与重试；`content_draft` 审核后写 `resource`；`knowledge_item` 得到大脑导入（阶段 2/3）；`publish_task` 已落地，关联 `resource` |
| 治理 | `audit_log` | `stat_daily`、`integration_account`、`integration_log`、`schema_migrations`（4） | `schema_migrations` 阶段 0 迁移底座；`stat_daily` 报表；集成账号/日志阶段 2/3；均与 `audit_log` 互补 |

> 计数说明：**26 = 12（核心）+ 8（1A RBAC/会话）+ 6（1A 资源域）**；**43 = 7 + 0 + 2 + 5 + 4 + 2 + 2 + 2 + 2 + 4 + 9 + 4**；文档口径表名总数 **69 = 26 + 43**（原 62 表清单 + 1A 补充 7 张：auth 4 + resource 3）。1A 新增 14 表中 `role`/`permission`/`role_permission`/`user_role` 与 `resource_category`/`resource_tag`/`resource_tag_rel` 共 7 张原在文档 4.1 清单内，`role_category`/`admin_profile`/`admin_session`/`admin_login_attempt` 与 `resource_category_rel`/`resource_channel`/`resource_owner` 共 7 张为 1A 落地补充；`schema_migrations` 属系统表不计入核心 12，仍列在治理分组。规划「约 42 张」为业务核心估算（`项目规划.md:283`），文档 4.1 同时列出 CMS、自动化、治理配套表，故表名总数大于 42；最终清单以阶段 0/1A DDL 评审为准（A1）。

## 5. 关系与约束说明

1. **资金幂等**：`order.order_no` 唯一；`payment_record.transaction_id` 唯一；`entitlement(user_id,resource_id,source_type,source_id)` 唯一，重复回调/重复授予由数据库唯一键兜底（`开发规范与接口约定.md:70-75`）。
2. **状态机**（`总体架构与数据模型.md:222-230`）：
   - 资源：`draft → pending_review → published → offline`；侵权 `published → takedown_pending → takedown`（确认下架同事务将本资源 `active` 权益置 `revoked` 保留记录）；对应 `resource.status`。
   - 订单：`created → paid → fulfilled`；`closed/refunded` 终态；对应 `order.status`。
   - 权益：`active → expired/revoked`；退款/下架写 `revoked`，不物理删除；对应 `entitlement.status`。
3. **多态字段不建外键**：`order.biz_id`（按 `biz_type`）、`entitlement.source_id`（按 `source_type`）、`audit_log.object_id` 均不建外键，改由服务层事务与 `audit_log` 保证一致。
4. **删除策略**：核心业务外键统一 `ON DELETE RESTRICT`，禁止级联删除资金与审计记录。
5. **`setting` 默认值**：`membership_unlocks_all` 默认关（规划 §9.3），但本次 DDL 不含种子数据，由应用/种子脚本后续写入；开关变更递增 `setting.version` 并写 `audit_log`。
6. **保留字**：` ` `order` ` `、` ` `user` ` `、` ` `setting`.`key` ` `、` ` `setting`.`value` `` 在 SQL 中已用反引号引用，后端拼 SQL 时须保持引用或使用查询构造器。
7. **RBAC 唯一与关联**：`role.uk_role_name(name)`、`permission.uk_perm_code(perm_code)` 唯一；`role_permission`/`user_role`/`role_category` 以联合主键防重；多角色有效权限取启用角色并集，`data_scope` 取最大范围（`all > category > self`）；角色/管理员禁用不回收已产生审计与权益。
8. **会话安全**：`admin_session.session_id` 仅存 Session 令牌的 SHA-256 摘要（不存明文）；`expires_at` 绝对有效期 7200s（草案默认，环境变量可覆盖）；`csrf_token` 同时下发至 `csrf_token`Cookie 并在写请求校验 `X-CSRF-Token`；登出删除 Session 记录并写审计。
9. **登录失败锁定**：`admin_login_attempt` 记录归一化 `username`、IP、成功标记与时间；900s 窗口内连续失败 5 次锁定（窗口内成功登录重置计数），锁定期间返回 429/`42901`，账号不存在与密码错误统一 401/`40101`（不泄露账号是否存在）；登录成功/失败/锁定写 `audit_log`。
10. **审计脱敏与快照**：`audit_log` 只追加，写入前按键名/手机号规则脱敏（清单见 `contracts/admin.yaml` `AuditLog` 说明）；契约 `log_id ← audit_id`、`before ← before_value`、`after ← after_value`；`actor_name` 无快照列，查询时关联 `admin_user.username`（`actor_id=0` 时为 `null`）。
11. **分类/标签多对多（1A 资源域）**：`resource_category_rel(resource_id, category_id)` 与 `resource_tag_rel(resource_id, tag_id)` 为联合主键防重；写入时按提交数组全量替换（delete + insert）；分类删除需无子分类且无 `resource_category_rel` 引用，标签删除需无 `resource_tag_rel` 引用（均 `409/40902`，不级联）；`resource_category.parent_id` 成环由服务层校验（`422/40002`）。
12. **通道可见性三处关系（CF-01 暂定，映射契约 0.2.1）**：`resource.extra.channels` 为可见性快照（发布取并集、下架清空）；`resource_channel` 为按 `(resource_id, channel, platform)` 的结构化可见性投影（发布 upsert `is_visible=1`、下架置 0）；`publish_task` 为发布任务与幂等键 `(resource_id, channel, platform)` 真源（初始 `pending`，1A 不执行；重试上限 3）。三者在发布/下架事务内同步维护；最终是否保留 `resource_channel` 表见 P1A-25（原 CF-01）。
13. **`resource_owner` 与 `self` 数据范围**：`resource_owner(resource_id PK, created_by)` 记录创建人管理员 ID；`self` 范围按 `created_by` 过滤；`resource_owner.created_by=0` 或无记录视为无法归属；契约 `Resource.created_by` 为 0.2.1 草案新增只读字段，`p1a_resource` 当前未返回待回填（P1A-27）。

## 6. 待确认（需用户/评审拍板，不自行发明）

| # | 事项 | 当前处理 | 影响 |
|---|---|---|---|
| 1 | `resource_category` 与 `resource` 的关联字段（`category_id` 或独立关联表）文档未定义 | 1A 已按多对多落地 `resource_category_rel`（0005，见 3.3）；P0-08 最终确认 | 1A 资源分类、类目可见性、数据范围「指定分类」 |
| 2 | 会员权益 `entitlement.resource_id` 是否始终指向具体资源，是否需要全域通配（如 `0`/`NULL`） | 按文档唯一键与字段语义取 `NOT NULL` 并建外键到 `resource` | 会员开通批量授予/全域权益实现 |
| 3 | `vip_plan` 的「周期」表达（固定天数/月/年/终身）与字段名 | 暂用 `duration_days INT NOT NULL` | 会员到期时间计算、Q1 定价 |
| 4 | `payment_record.status`、`publish_task.status` 枚举值文档未定义 | 仅给默认值与注释，待契约冻结 | 后端状态机与验收用例 |
| 5 | 接口金额字段命名（`amount_cents`/`price_cents` 等，P0-17） | D-016 已定：库表 `decimal(10,2)`、接口整数分 | 前端类型与后端换算 |
| 6 | 表前缀是否启用（`开发规范与接口约定.md:162` 表前缀待确认） | 按文档表名不加前缀 | 迁移脚本与 ORM 配置 |
| 7 | `audit_log.actor_id` 是否加外键（系统任务 `0`）、`object_id` 用字符串兼容配置键 | 不加外键；`object_id VARCHAR(64)` | 审计追溯与查询 |
| 8 | `publish_task.channel` 与 `platform` 的取值域（文档只给幂等键组成） | 契约 `0.2.1-stage1a` 草案固化：`channel` `h5/mp-weixin/app`、`platform` `h5/mp-weixin/android/ios/harmony`；`status` 四态；待冻结 | 多端发布与幂等键 |
| 9 | `role_category.category_id` 与 `resource_category` 的关联（`resource_category` 已在 0005 建表） | `role_category` 已建表但 `category_id` 仍无外键（0005 未改 0004），待评估补 FK | 指定分类数据范围（A-06）、分类删除保护 |
| 10 | 权限码清单 16 vs 18（`resource.view`、`entitlement.manage`）与内置角色默认权限 | 契约 `0.2.0-stage1a` 草案默认 18 个，`p1a_auth` 种子当前 16 个（见 P1A-14） | RBAC 种子、`x-permission` 校验、资源列表与权益接口可用性 |
| 11 | `role_category` 在契约中的暴露形态（`Role.category_ids`/ `CurrentAdmin.category_ids`） | 契约草案已新增字段，`p1a_auth` 待回填（见 P1A-17） | 角色管理 UI、指定分类数据范围配置 |
| 12 | CF-01 `resource_channel` 是否长期保留（与 `extra.channels`/`publish_task` 职责重叠） | 1A 按 D-016 暂补建为可见性投影，契约 0.2.1 明确三处边界；最终保留/移除见 P1A-25 | 通道可见性查询、发布/下架事务、DDL 与文档一致性 |
| 13 | `Resource.created_by` 是否对外暴露与 `resource_owner` 归属表 | 契约 0.2.1 新增只读 `created_by`，`p1a_resource` 待回填；见 P1A-27 | 资源详情/列表、`self` 数据范围展示 |
| 14 | 审核结论持久化与发布前置状态（是否强制审核通过） | 1A 无 `resource_review` 表，发布允许 `draft/pending_review/published/offline`；见 P1A-26 | 审核接口实现、A-14 验收、资源状态机 |

## 7. 验证状态

- 环境未安装 MySQL 8 客户端/服务端（`command -v mysql/mysqld/mariadb` 无输出），**未在真实 MySQL 验证**。
- 已完成静态检查：12 张表、`CREATE TABLE IF NOT EXISTS`、InnoDB/utf8mb4、`decimal(10,2)`、`datetime`、必含唯一键、无 `app_id`/`tenant_id`、无 `INSERT` 种子数据（详见交付报告与 `.tmp/` 校验脚本输出）。
- 1A 8 表 DDL 来自 `20261216_0004_create_rbac_auth_tables.sql`；1A 资源域 6 表 DDL 来自 `20261216_0005_create_resource_tables.sql`；本轮仅做文档/契约收口，**未复跑迁移与建表验证**（环境无 PHP/MySQL，与对应交付说明一致）；核心 12 表 DDL 与字段未改动。
