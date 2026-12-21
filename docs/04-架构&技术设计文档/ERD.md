# ERD

> 唯一真源：`server/database/migrations/`（36 个 SQL 迁移文件，去重后 **71 张表**，含系统表 `schema_migrations`）。本文件按域分组给出 Mermaid ERD，覆盖全部表；字段级完整字典见 [数据字典.md](数据字典.md)，状态机与幂等见 [数据模型与状态机.md](数据模型与状态机.md)。
> 契约版本：`openapi.yaml` 2.0.0、`contracts/admin.yaml` 2.0.0。图中关系为迁移已建外键或服务层逻辑关联（标注「逻辑」），跨域锚点表（如 `user`、`resource`、`order`）仅作关系端点，完整属性块见其所属域。

## 按域表数统计

| 域 | 表数 | 表清单 |
|---|---|---|
| 系统与迁移 | 1 | `schema_migrations` |
| 用户与登录 | 2 | `user`、`user_auth` |
| 后台权限与会话 | 9 | `admin_user`、`role`、`permission`、`role_permission`、`user_role`、`role_category`、`admin_profile`、`admin_session`、`admin_login_attempt` |
| 资源与存储 | 9 | `resource`、`resource_asset`、`resource_category`、`resource_tag`、`resource_category_rel`、`resource_tag_rel`、`resource_channel`、`resource_owner`、`upload_record` |
| 会员、订单与权益 | 3 | `vip_plan`、`order`、`entitlement` |
| 支付、退款与对账 | 4 | `payment_record`、`payment_config`、`refund_record`、`pay_reconcile_diff` |
| 提现、分润与资金对账 | 5 | `withdraw_apply`、`withdraw_transfer`、`rebate_record`、`reconcile_task`、`reconcile_diff_retry` |
| 积分与签到 | 3 | `user_score_account`、`score_record`、`user_signin` |
| 推广返佣 | 3 | `promoter_application`、`promoter_ref`、`user_referral` |
| 举报 | 2 | `report_type`、`abuse_report` |
| 作者入驻与发布 | 3 | `author_application`、`author_resource`、`author_submission` |
| 资讯与专题 | 5 | `article`、`article_category`、`article_tag`、`topic`、`topic_item` |
| 用户行为、归因与广告 | 7 | `favorite`、`view_history`、`download_record`、`ad_event`、`attribution_visit`、`attribution_touchpoint`、`attribution_order` |
| 合规、版权与治理 | 8 | `takedown_request`、`compliance_rule`、`compliance_scan`、`compliance_hit`、`content_compliance_state`、`content_seo`、`web_publish_event`、`netdisk_check_result` |
| 任务与自动化 | 4 | `job`、`job_item`、`publish_task`、`knowledge_item` |
| 配置、统计与审计 | 3 | `setting`、`stat_daily`、`audit_log` |
| **合计** | **71** | 含系统表 `schema_migrations` |

## 全库 ERD（按域）

### 1. 系统与迁移（1 张）

```mermaid
erDiagram
    schema_migrations {
        BIGINT id PK
        VARCHAR version UK "迁移版本号"
        VARCHAR name "迁移说明"
        CHAR checksum "脚本摘要"
        DATETIME applied_at
        VARCHAR applied_by
    }
```

表说明：`schema_migrations`=迁移执行记录。

### 2. 用户与登录（2 张）

```mermaid
erDiagram
    user ||--o{ user_auth : "user_id"
    user {
        BIGINT user_id PK "用户主键"
        TINYINT status "状态：1 正常，0 禁用"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR nickname "昵称"
        VARCHAR avatar "头像 URL"
    }
    user_auth {
        BIGINT auth_id PK "认证记录主键"
        BIGINT user_id FK "所属用户"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR platform "登录平台，如 mp-weixin / h5"
        VARCHAR openid "平台内用户标识；H5 为公众号 openid"
        VARCHAR unionid "微信开放平台 unionid，跨端账号打通优先匹配"
    }
```

表说明：`user`=C 端用户；`user_auth`=C 端多端登录身份。

### 3. 后台权限与会话（9 张）

```mermaid
erDiagram
    admin_user ||--o| admin_profile : "admin_id"
    admin_user ||--o{ admin_session : "admin_id"
    admin_user ||--o{ user_role : "admin_id"
    role ||--o{ user_role : "role_id"
    role ||--o{ role_permission : "role_id"
    permission ||--o{ role_permission : "permission_id"
    role ||--o{ role_category : "role_id"
    resource_category ||--o{ role_category : "category_id（逻辑）"
    admin_user {
        BIGINT admin_id PK "管理员主键"
        VARCHAR username UK "后台登录账号"
        TINYINT status "状态：1 启用，0 禁用"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR password_hash "password_hash 哈希，禁止固定盐 md5"
    }
    role {
        BIGINT role_id PK "角色主键"
        VARCHAR name UK "角色名称"
        TINYINT status "状态：1 启用，0 禁用"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR description "角色说明"
        VARCHAR data_scope "数据范围：self/category/all"
        TINYINT is_builtin "是否内置角色：1 是，0 否"
    }
    permission {
        BIGINT permission_id PK "权限主键"
        VARCHAR perm_code UK "权限码：domain.action"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR name "权限名称"
        VARCHAR module "所属模块"
        VARCHAR description "权限说明"
    }
    role_permission {
        BIGINT role_id PK "角色 ID"
        BIGINT permission_id PK "权限 ID"
        DATETIME created_at "创建时间"
    }
    user_role {
        BIGINT admin_id PK "管理员 ID"
        BIGINT role_id PK "角色 ID"
        DATETIME created_at "创建时间"
    }
    role_category {
        BIGINT role_id PK "角色 ID"
        BIGINT category_id PK "指定分类 ID"
        DATETIME created_at "创建时间"
    }
    admin_profile {
        BIGINT admin_id PK "管理员 ID"
        DATETIME updated_at "更新时间"
        VARCHAR display_name "显示名"
        DATETIME last_login_at "最近登录时间"
    }
    admin_session {
        CHAR session_id PK "Session 令牌 SHA-256 摘要"
        BIGINT admin_id FK "管理员 ID"
        DATETIME created_at "创建时间"
        VARCHAR csrf_token "CSRF 令牌"
        VARCHAR ip "登录 IP"
        VARCHAR user_agent "登录 User-Agent"
        DATETIME expires_at "过期时间"
        DATETIME last_seen_at "最近访问时间"
    }
    admin_login_attempt {
        BIGINT attempt_id PK "记录主键"
        DATETIME created_at "尝试时间"
        VARCHAR username "归一化后的登录账号"
        VARCHAR ip "来源 IP"
        TINYINT success "是否成功：1 成功，0 失败"
    }
```

表说明：`admin_user`=后台管理员；`role`=后台角色；`permission`=后台权限码；`role_permission`=角色权限关联；`user_role`=管理员角色关联；`role_category`=角色数据范围指定分类；`admin_profile`=管理员扩展资料；`admin_session`=管理端 Session；`admin_login_attempt`=管理端登录尝试记录。

### 4. 资源与存储（9 张）

```mermaid
erDiagram
    resource ||--o{ resource_asset : "resource_id"
    resource ||--o{ resource_category_rel : "resource_id"
    resource_category ||--o{ resource_category_rel : "category_id"
    resource ||--o{ resource_tag_rel : "resource_id"
    resource_tag ||--o{ resource_tag_rel : "tag_id"
    resource ||--o{ resource_channel : "resource_id"
    resource ||--o| resource_owner : "resource_id"
    resource_category ||--o{ resource_category : "parent_id（逻辑）"
    resource {
        BIGINT resource_id PK "资源主键"
        VARCHAR biji_source_key UK "得到大脑转换幂等键（仅 source_type=impo"
        VARCHAR type "资源类型：book/course/video/audio"
        VARCHAR license_type "授权类型：original/authorized/cc/"
        VARCHAR license_status "授权状态：valid/expired/pending/u"
        VARCHAR source_type "来源类型：知识库/导入/第三方/外链，值域以契约为准"
        VARCHAR status "状态：draft/published/offline/t"
        DATETIME created_at "创建时间"
    }
    resource_asset {
        BIGINT asset_id PK "附属文件主键"
        BIGINT resource_id FK "所属资源"
        VARCHAR status "状态：uploading/ready/failed"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR role "文件角色：main/preview/attachment"
        VARCHAR kind "派生类型：thumb/sample/transcode/"
        VARCHAR storage_key "对象存储 key"
    }
    resource_category {
        BIGINT category_id PK "分类主键"
        VARCHAR slug UK "英文标识（空为 NULL，唯一）"
        TINYINT status "状态：1 active，0 disabled"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT parent_id "父分类 ID，0 为顶层"
        VARCHAR name "分类名称"
        INT sort "排序值（升序）"
    }
    resource_tag {
        BIGINT tag_id PK "标签主键"
        VARCHAR name UK "标签名称"
        VARCHAR slug UK "英文标识（空为 NULL，唯一）"
        TINYINT status "状态：1 active，0 disabled"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        TINYINT mp_visible "小程序是否可见：1 可见，0 不可见（D-026，默认可"
    }
    resource_category_rel {
        BIGINT resource_id PK "资源 ID"
        BIGINT category_id PK "分类 ID"
        DATETIME created_at "创建时间"
    }
    resource_tag_rel {
        BIGINT resource_id PK "资源 ID"
        BIGINT tag_id PK "标签 ID"
        DATETIME created_at "创建时间"
    }
    resource_channel {
        BIGINT channel_id PK "通道记录主键"
        BIGINT resource_id FK "资源 ID"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR channel "发布通道：h5/mp-weixin/app"
        VARCHAR platform "目标平台：h5/mp-weixin/android/io"
        TINYINT is_visible "是否可见：1 是，0 否（下架置 0）"
        INT sort "排序"
    }
    resource_owner {
        BIGINT resource_id PK "资源 ID"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT created_by "创建人 admin_user.admin_id"
    }
    upload_record {
        BIGINT upload_id PK "上传记录主键"
        VARCHAR storage_key UK "服务端签名预分配的对象 key（唯一）"
        VARCHAR mime_type "校验后的 MIME 类型"
        VARCHAR status "状态：uploading/ready/failed（回调"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR storage_provider "存储供应商：cos/local/oss/qiniu（当前"
        BIGINT size_bytes "实际文件大小（字节）"
    }
```

表说明：`resource`=资源主表；`resource_asset`=资源附属文件；`resource_category`=资源分类；`resource_tag`=资源标签；`resource_category_rel`=资源分类关联；`resource_tag_rel`=资源标签关联；`resource_channel`=资源通道（按 D-016，CF-01 暂缓拍板）；`resource_owner`=资源创建人归属；`upload_record`=上传记录（回调就绪凭据）。

### 5. 会员、订单与权益（3 张）

```mermaid
erDiagram
    user ||--o{ order : "user_id"
    vip_plan ||--o{ order : "biz_type=vip 时 biz_id（逻辑）"
    resource ||--o{ order : "biz_type=resource 时 biz_id（逻辑）"
    order ||--o{ entitlement : "source_type=order/membership 时 source_id（逻辑）"
    resource ||--o{ entitlement : "resource_id"
    user ||--o{ entitlement : "user_id"
    vip_plan {
        BIGINT plan_id PK "会员计划主键"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR name "会员计划名称"
        VARCHAR level "会员等级标识，对应 vip_level（后续扩展）"
        DECIMAL price "会员计划价格"
        INT duration_value "周期数值（配合 duration_unit；终身计划为 "
        VARCHAR duration_unit "周期单位：day/week/month/year；终身计"
    }
    order {
        BIGINT order_id PK "订单主键"
        BIGINT user_id FK "下单用户"
        VARCHAR order_no UK "业务订单号，仅作展示与查询，不解析前缀"
        VARCHAR biz_type "业务类型：resource/vip/score/topi"
        VARCHAR status "状态：created/paid/fulfilled/cl"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT biz_id "业务对象 ID，如 resource_id、vip_pl"
    }
    entitlement {
        BIGINT entitlement_id PK "权益主键"
        BIGINT user_id FK "用户"
        BIGINT resource_id FK "资源"
        VARCHAR source_type "来源类型：membership/order/admin"
        VARCHAR status "状态：active/expired/revoked"
        DATETIME updated_at "更新时间"
        BIGINT source_id "来源记录 ID，如 order_id 或后台补发记录 I"
        DATETIME granted_at "授予时间"
    }
```

表说明：`vip_plan`=会员计划；`order`=订单；`entitlement`=权益。

### 6. 支付、退款与对账（4 张）

```mermaid
erDiagram
    order ||--o{ payment_record : "order_id"
    order ||--o{ refund_record : "order_id"
    payment_config ||--o{ payment_record : "provider+scene（逻辑）"
    order ||--o{ pay_reconcile_diff : "order_id（逻辑，可空）"
    payment_record ||--o{ pay_reconcile_diff : "transaction_id（逻辑）"
    payment_record {
        BIGINT payment_id PK "支付记录主键"
        BIGINT order_id FK "关联订单"
        VARCHAR transaction_id UK "支付渠道交易号，回调幂等依据"
        VARCHAR status "支付尝试结果：pending/success/faile"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR provider "支付渠道：wechat/alipay"
        DECIMAL amount "支付金额"
    }
    payment_config {
        BIGINT config_id PK "配置主键"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR provider "支付渠道：wechat/alipay"
        VARCHAR scene "支付场景：mp_weixin_jsapi/h5_weix"
        VARCHAR mch_id "商户号（接口掩码输出）"
        VARCHAR app_id "与商户号绑定的微信小程序 AppID"
        VARCHAR secret_ref "Vault 密钥/证书引用路径（非明文）"
    }
    refund_record {
        BIGINT refund_id PK "退款记录主键"
        BIGINT order_id FK "关联订单"
        VARCHAR status "状态：pending/success/failed"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR provider "支付渠道：wechat"
        DECIMAL amount "退款金额（元；接口换算 amount_cents；仅全额"
        VARCHAR reason "退款原因"
    }
    pay_reconcile_diff {
        BIGINT diff_id PK "差异主键"
        BIGINT order_id FK "本地订单 ID（missing_local 可为空）"
        VARCHAR diff_type "差异类型：missing_local/missing_p"
        VARCHAR status "处理状态：pending/resolved/ignore"
        VARCHAR local_status "本地订单/支付状态"
        VARCHAR provider_status "渠道交易状态"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }
```

表说明：`payment_record`=支付记录；`payment_config`=支付配置（密钥证书写 Vault，只存引用/掩码）；`refund_record`=人工退款记录；`pay_reconcile_diff`=每日对账差异。

### 7. 提现、分润与资金对账（5 张）

```mermaid
erDiagram
    user ||--o{ withdraw_apply : "user_id"
    withdraw_apply ||--o{ withdraw_transfer : "withdraw_id"
    order ||--o{ rebate_record : "order_id"
    user ||--o{ rebate_record : "beneficiary_user_id"
    rebate_record ||--o| rebate_record : "reversal_of"
    pay_reconcile_diff ||--o{ reconcile_diff_retry : "diff_id"
    withdraw_apply {
        BIGINT withdraw_id PK "提现申请主键"
        BIGINT user_id FK "申请用户 user.user_id"
        VARCHAR withdraw_no UK "提现单号（仅展示与查询，不解析前缀）"
        VARCHAR account_type "收款账户类型：wechat/alipay/bank"
        VARCHAR status "状态：pending_review/approved/r"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        DECIMAL amount "申请提现金额（元；接口 amount_cents 整数分"
    }
    withdraw_transfer {
        BIGINT transfer_id PK "打款流水主键"
        BIGINT withdraw_id FK "关联提现申请"
        VARCHAR transfer_no UK "打款单号（商户批次/转账单号）"
        VARCHAR status "状态：processing/success/failed"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR channel "打款渠道：mock（显式开关）/wechat/alipa"
        DECIMAL amount "打款金额（元，等于实际打款金额）"
    }
    rebate_record {
        BIGINT rebate_id PK "分润明细主键"
        BIGINT order_id FK "关联订单 order.order_id"
        VARCHAR biz_type "订单业务类型（冗余）"
        VARCHAR beneficiary_type "受益方：creator（创作者）/platform（平台"
        VARCHAR direction "方向：settle（结算）/reversal（冲正）"
        VARCHAR status "状态：active/reversed（冲正后原结算置 r"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }
    reconcile_task {
        BIGINT task_id PK "对账任务主键"
        VARCHAR status "状态：running/success/failed"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR provider "支付渠道：wechat/alipay"
        DATE biz_date "对账业务日期（Asia/Shanghai）"
        INT attempt "第几次运行"
        TINYINT mock "是否使用 mock 账单：1 是 0 否"
    }
    reconcile_diff_retry {
        BIGINT retry_id PK "重试记录主键"
        BIGINT diff_id FK "关联差异 pay_reconcile_diff.diff"
        VARCHAR status "状态：running/success/failed"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR provider "支付渠道"
        DATE biz_date "对账业务日期"
        INT attempt "第几次重试"
    }
```

表说明：`withdraw_apply`=提现申请（申请/审核/打款状态机）；`withdraw_transfer`=提现打款流水；`rebate_record`=分润台账（创作者/平台分成与冲正）；`reconcile_task`=日对账任务日志；`reconcile_diff_retry`=对账差异重试记录。

### 8. 积分与签到（3 张）

```mermaid
erDiagram
    user ||--o| user_score_account : "user_id"
    user ||--o{ score_record : "user_id"
    user ||--o{ user_signin : "user_id"
    resource ||--o{ score_record : "resource_id（逻辑，可空）"
    user_score_account {
        BIGINT user_id PK "用户 user.user_id（主键，一个用户一条余额记"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT balance "可用积分余额（整数；无记录按 0 处理，不涉及金额分）"
    }
    score_record {
        BIGINT score_record_id PK "积分流水主键"
        VARCHAR type "积分流水类型：sign_in/resource_purc"
        DATETIME created_at "创建时间"
        BIGINT user_id "用户 user.user_id"
        BIGINT score "积分变动值（正数增加、负数扣减；整数）"
        BIGINT balance_after "变动后可用积分余额（整数）"
        VARCHAR remark "变动说明（可空串；不返回内部订单/用户敏感信息）"
        BIGINT resource_id "关联资源 ID（资源购买/解锁/发布奖励时有值，其余为 "
    }
    user_signin {
        BIGINT signin_id PK "签到记录主键"
        DATETIME created_at "签到记录创建时间（ScoreSignData.creat"
        BIGINT user_id "用户 user.user_id"
        DATE sign_date "签到自然日（YYYY-MM-DD，按 Asia/Shan"
        BIGINT score "本次签到获得积分（整数；来自业务参数 sign_in_s"
    }
```

表说明：`user_score_account`=用户积分余额账户（D-046）；`score_record`=积分流水（D-046；score 正负表示增减）；`user_signin`=每日签到记录（D-046；唯一键 user_id+sign_date）。

### 9. 推广返佣（3 张）

```mermaid
erDiagram
    user ||--o{ promoter_application : "user_id"
    user ||--o| promoter_ref : "user_id"
    user ||--o| user_referral : "被邀请用户 user_id"
    user ||--o{ user_referral : "邀请人 inviter_user_id"
    promoter_application {
        BIGINT application_id PK "推广员申请主键"
        VARCHAR status "状态：pending/approved/rejected"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT user_id "申请人 user.user_id（NOT NULL，生成"
        VARCHAR realname "真实姓名"
        VARCHAR mobilephone "手机号（列表脱敏、详情完整）"
        VARCHAR wechat "微信号（列表脱敏、详情完整）"
    }
    promoter_ref {
        VARCHAR ref PK "不透明分享 ref（服务端随机生成固定 32 字符 ba"
        BIGINT user_id UK "推广员 user.user_id（已通过 promote"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }
    user_referral {
        BIGINT user_id PK "被邀请用户 user.user_id（主键；同一用户仅一"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT inviter_user_id "直推邀请人 user.user_id（NOT NULL；"
        DATETIME bound_at "绑定时间（ReferralUser.created_at"
    }
```

表说明：`promoter_application`=推广员申请（D-046；同一用户至多一条 approved）；`promoter_ref`=推广员分享 ref 映射（D-046；首次按需生成后幂等返回）；`user_referral`=直推用户绑定关系（D-046；一级直推，绑定后不可改绑）。

### 10. 举报（2 张）

```mermaid
erDiagram
    report_type ||--o{ abuse_report : "report_type_id"
    resource ||--o{ abuse_report : "resource_id"
    user ||--o{ abuse_report : "reporter_user_id"
    report_type {
        BIGINT report_type_id PK "举报类型主键"
        TINYINT status "状态：1 启用 / 0 停用（仅启用项对外返回）"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR name "举报类型名称（对应旧 sucai_report_type"
        INT sort "排序值（升序）"
    }
    abuse_report {
        BIGINT report_id PK "举报工单主键"
        VARCHAR status "状态：pending/processing/resolv"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT resource_id "被举报资源 resource.resource_id（N"
        VARCHAR resource_title "被举报资源标题快照（资源下架后仍可展示）"
        BIGINT report_type_id "举报类型 report_type.report_type"
        BIGINT reporter_user_id "举报人 user.user_id（NOT NULL，生成"
    }
```

表说明：`report_type`=举报类型（D-046；公开只读）；`abuse_report`=资源举报工单（D-046；active_flag 防重复举报）。

### 11. 作者入驻与发布（3 张）

```mermaid
erDiagram
    user ||--o{ author_application : "user_id"
    user ||--o{ author_resource : "author_user_id"
    resource ||--o| author_resource : "resource_id"
    resource ||--o| author_submission : "resource_id"
    user ||--o{ author_submission : "author_user_id"
    author_application {
        BIGINT application_id PK "作者入驻申请主键"
        VARCHAR status "状态：pending/approved/rejected"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT user_id "申请人 user.user_id（NOT NULL，生成"
        VARCHAR realname "真实姓名"
        VARCHAR mobilephone "手机号（列表脱敏、详情完整）"
        VARCHAR wechat "微信号（列表脱敏、详情完整）"
    }
    author_resource {
        BIGINT resource_id PK "资源 resource.resource_id（主键；逻"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT author_user_id "作者 user.user_id（NOT NULL；不写 "
        DATETIME published_at "发布时间（审核通过并发布时写入，未发布为 NULL；Au"
    }
    author_submission {
        BIGINT submission_id PK "提交记录主键"
        BIGINT resource_id UK "资源 resource.resource_id（唯一，一"
        VARCHAR status "审核状态：pending/approved/reject"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT author_user_id "作者 user.user_id"
        VARCHAR review_note "审核备注/驳回原因（可空串；仅 rejected 时回显"
        VARCHAR reject_reason "驳回原因（仅 status=rejected 时有值，其"
    }
```

表说明：`author_application`=作者入驻申请（D-046；同一用户至多一条 approved）；`author_resource`=作者资源归属与发布时间（D-046）；`author_submission`=作者内容发布审核提交记录（D-046；DATETIME(3) 支撑 reject。

### 12. 资讯与专题（5 张）

```mermaid
erDiagram
    article_category ||--o{ article : "category_id（逻辑，可空）"
    article_category ||--o{ article_category : "parent_id（逻辑）"
    topic ||--o{ topic_item : "topic_id"
    article ||--o{ topic_item : "content_type=article/weekly 时 target_id（逻辑）"
    resource ||--o{ topic_item : "content_type=resource 时 target_id（逻辑）"
    article {
        BIGINT article_id PK "文章/周报主键"
        VARCHAR biji_source_key UK "得到大脑转换幂等键（仅 source_type=impo"
        VARCHAR type "类型：article 资讯文章，weekly 周报"
        VARCHAR status "状态：draft 草稿，published 已发布，of"
        VARCHAR source_type "来源：manual 后台手工创建，import_biji"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT category_id "所属资讯分类/栏目 ID（逻辑引用 article_ca"
    }
    article_category {
        BIGINT category_id PK "资讯分类/栏目主键"
        VARCHAR name UK "分类/栏目名称（全局唯一）"
        VARCHAR slug UK "英文标识（空为 NULL，唯一）"
        TINYINT status "状态：1 active，0 disabled"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        INT sort "排序值（升序）"
        TINYINT mp_visible "小程序是否可见：1 可见，0 不可见（D-026，默认可"
    }
    article_tag {
        BIGINT tag_id PK "资讯标签主键"
        VARCHAR name UK "标签名称（全局唯一；与 article.tags JSO"
        VARCHAR slug UK "英文标识（空为 NULL，唯一）"
        TINYINT status "状态：1 active，0 disabled"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        TINYINT mp_visible "小程序是否可见：1 可见，0 不可见（D-026，默认可"
    }
    topic {
        BIGINT topic_id PK "专题/合集主键"
        VARCHAR status "状态：draft 草稿 / published 已发布 "
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR kind "类型：topic 专题 / collection 合集（"
        VARCHAR title "标题"
        VARCHAR subtitle "副标题（可选）"
        VARCHAR summary "简介/摘要（列表卡片展示，纯文本）"
    }
    topic_item {
        BIGINT item_id PK "关联条目主键"
        VARCHAR content_type "内容类型：resource 资源 / article 资"
        DATETIME created_at "创建时间"
        BIGINT topic_id "所属专题 topic.topic_id（逻辑关联，不建外"
        BIGINT content_id "内容 ID：resource.resource_id 或"
        INT sort "专题内排序（升序，越小越靠前；同值按 item_id 升"
    }
```

表说明：`article`=资讯文章与周报；`article_category`=资讯分类/栏目（D-026）；`article_tag`=资讯标签（D-026）；`topic`=专题合集（D-035；首版免费聚合，同表 kind 区分专题/合集）；`topic_item`=专题合集关联内容（D-035；唯一键 topic_id+content_type。

### 13. 用户行为、归因与广告（7 张）

```mermaid
erDiagram
    user ||--o{ favorite : "user_id"
    user ||--o{ view_history : "user_id"
    user ||--o{ download_record : "user_id"
    resource ||--o{ favorite : "target_id（逻辑）"
    resource ||--o{ view_history : "target_id（逻辑）"
    resource ||--o{ download_record : "resource_id（逻辑）"
    attribution_visit ||--o{ attribution_touchpoint : "visit_id"
    attribution_visit ||--o| attribution_order : "visit_id"
    order ||--o| attribution_order : "order_id"
    favorite {
        BIGINT favorite_id PK "收藏主键"
        VARCHAR content_type "内容类型：resource / article / we"
        DATETIME created_at "收藏时间（列表默认倒序）"
        BIGINT user_id "用户 user.user_id"
        BIGINT content_id "内容 ID（resource.resource_id 或"
        VARCHAR title_snapshot "收藏时标题快照（内容下架/不可见时兜底展示；不存正文/下"
    }
    view_history {
        BIGINT history_id PK "浏览历史主键"
        VARCHAR content_type "内容类型：resource / article / we"
        DATETIME created_at "首次浏览时间"
        DATETIME updated_at "更新时间"
        BIGINT user_id "用户 user.user_id"
        BIGINT content_id "内容 ID（resource.resource_id 或"
        VARCHAR title_snapshot "最近浏览时标题快照（内容下架/不可见时兜底展示）"
        INT view_count "累计浏览次数（同一用户同一内容重复浏览时 +1 并刷新 "
    }
    download_record {
        BIGINT record_id PK "下载记录主键"
        VARCHAR record_type "记录类型：download 文件签名下载（downloa"
        DATETIME created_at "记录时间（列表默认倒序）"
        BIGINT user_id "用户 user.user_id（仅登录用户记录；游客下载"
        BIGINT resource_id "资源 resource.resource_id"
        BIGINT asset_id "下载资产 resource_asset.asset_id"
        VARCHAR channel "渠道：pc/h5/mp/app/web（同 D-032 "
        VARCHAR visit_id "D-032 匿名访问标识（逻辑关联 attributio"
    }
    ad_event {
        BIGINT event_id PK "广告事件主键"
        VARCHAR dedup_key UK "幂等/去重键（如 reward_complete:<sl"
        VARCHAR ad_type "广告形态：reward_video/banner/int"
        VARCHAR event_type "事件类型：exposure 曝光，reward_comp"
        DATETIME created_at "创建时间"
        VARCHAR slot "广告位位置编码：reward_download/rewa"
        VARCHAR visit_id "D-032 匿名访问标识（逻辑关联 attributio"
        VARCHAR channel "归因渠道：pc/h5/mp/app/web（同 D-03"
    }
    attribution_visit {
        BIGINT visit_pk PK "访问记录主键"
        VARCHAR visit_id UK "匿名访问标识（16-32 位 [A-Za-z0-9_-]"
        VARCHAR source_type "来源类型：utm 显式 UTM 来源，referrer "
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR channel "渠道：pc PC 浏览器，h5 移动 H5，mp 微信小"
        VARCHAR source "归一化来源：utm 时为白名单内 utm_source；"
        VARCHAR utm_source "UTM utm_source（白名单键 + 归一化截断，"
    }
    attribution_touchpoint {
        BIGINT touch_id PK "触点主键"
        VARCHAR touch_type "触点类型：first 首访（注册归因），last 末访（"
        VARCHAR source_type "来源类型：utm/referrer/scene/dire"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT user_id "用户 user.user_id"
        VARCHAR visit_id "触点对应 visit_id（逻辑引用 attributi"
        VARCHAR channel "渠道：pc/h5/mp/app/web"
    }
    attribution_order {
        BIGINT order_id PK "订单 order.order_id（1:1 归因快照主键"
        VARCHAR attribution_status "归因状态：attributed 已归因，unattrib"
        VARCHAR source_type "来源类型快照：utm/referrer/scene/di"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT user_id "下单用户 user.user_id"
        VARCHAR visit_id "下单携带或末访命中的 visit_id"
        BIGINT touch_id "命中的末访触点 attribution_touchpoi"
    }
```

表说明：`favorite`=用户收藏（D-035；唯一键 user_id+content_type+cont；`view_history`=用户浏览历史（D-035；唯一键 user_id+content_type+co；`download_record`=用户下载与外链跳转记录（D-035；不存 IP/UA/设备指纹/存储定位/外链 ；`ad_event`=广告曝光与频控事件（D-034）；`attribution_visit`=流量归因匿名访问（D-032）；`attribution_touchpoint`=流量归因首末触点（D-032；每用户仅 first/last 各一条）；`attribution_order`=流量归因订单快照（D-032；下单归末访，金额/状态以 order 为准）。

### 14. 合规、版权与治理（8 张）

```mermaid
erDiagram
    resource ||--o{ takedown_request : "resource_id"
    compliance_rule ||--o{ compliance_hit : "rule_id"
    compliance_scan ||--o{ compliance_hit : "scan_id"
    compliance_scan ||--o| content_compliance_state : "latest_scan_id（逻辑）"
    resource ||--o{ content_compliance_state : "target_id（逻辑）"
    article ||--o{ content_compliance_state : "target_id（逻辑）"
    resource ||--o| content_seo : "target_id（逻辑）"
    article ||--o| content_seo : "target_id（逻辑）"
    resource ||--o{ netdisk_check_result : "resource_id（逻辑）"
    takedown_request {
        BIGINT request_id PK "投诉工单主键"
        BIGINT resource_id FK "被投诉资源 resource.resource_id"
        VARCHAR complaint_no UK "投诉工单号（不透明字符串，仅展示与查询）"
        CHAR dedupe_key UK "未结单去重键 sha256(resource_id|co"
        VARCHAR claim_type "投诉类型：copyright/trademark/por"
        VARCHAR status "状态：pending/temp_takedown/con"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }
    compliance_rule {
        BIGINT rule_id PK "合规规则主键"
        VARCHAR code UK "规则稳定编码（唯一，如 forbidden_qrcode"
        VARCHAR rule_type "规则类型：keyword 关键词，regex 正则，ca"
        TINYINT status "状态：1 enabled，0 disabled"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR name "规则名称"
        VARCHAR severity "严重级别：hard 硬拦截（不可放行），warn 灰区警"
    }
    compliance_scan {
        BIGINT scan_id PK "合规扫描主键"
        VARCHAR target_type "目标类型：resource 资源，article 资讯/"
        VARCHAR trigger_type "触发来源：publish 发布前同步检查，batch_p"
        DATETIME created_at "创建时间"
        BIGINT target_id "目标 ID（resource.resource_id 或"
        VARCHAR channel "扫描渠道：默认 mp（小程序）"
        VARCHAR engine "扫描引擎：local 本地规则库；预留 tencent_"
        INT rule_version "扫描时生效规则集版本快照（参与扫描规则的最大 versi"
    }
    compliance_hit {
        BIGINT hit_id PK "合规命中明细主键"
        BIGINT scan_id FK "所属扫描 compliance_scan.scan_id"
        VARCHAR target_type "目标类型：resource/article"
        VARCHAR rule_type "规则类型快照"
        DATETIME created_at "创建时间"
        BIGINT target_id "目标 ID"
        BIGINT rule_id "命中规则 ID（逻辑引用 compliance_rule"
        VARCHAR rule_code "规则编码快照（规则后续改名/删除仍可追溯）"
    }
    content_compliance_state {
        VARCHAR target_type PK "目标类型：resource/article"
        BIGINT target_id PK "目标 ID"
        VARCHAR channel PK "渠道：默认 mp（小程序）"
        VARCHAR status "合规状态：not_scanned 未扫描，pass 通过"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR reason "状态原因摘要（命中规则编码/级别摘要，不存全文）"
        BIGINT latest_scan_id "最近一次扫描 compliance_scan.scan_"
    }
    content_seo {
        BIGINT seo_id PK "SEO 档案主键"
        VARCHAR slug UK "URL slug（全局唯一，小写 [a-z0-9-]，2"
        VARCHAR content_type "WEB 内容类型：resource 资源，article"
        VARCHAR target_type "目标表：resource 资源，article 资讯/周"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT target_id "目标 ID（resource.resource_id 或"
        VARCHAR seo_title "有效 SEO 标题（自动生成或人工覆盖；生成目标 <=6"
    }
    web_publish_event {
        BIGINT event_id PK "事件主键"
        VARCHAR event_key UK "幂等键（内容类型:目标ID:事件类型:内容版本/请求指纹"
        VARCHAR content_type "内容类型：resource/article/weekly"
        VARCHAR target_type "目标表：resource/article"
        VARCHAR event_type "事件类型：publish 发布，offline 下线，u"
        VARCHAR status "状态：pending/running/success/f"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
    }
    netdisk_check_result {
        BIGINT result_id PK "网盘检测结果主键"
        VARCHAR status "最近检测状态：valid 有效，invalid 失效，p"
        INT http_status "最近一次探测 HTTP 状态码（无响应为 NULL）"
        VARCHAR handle_status "人工处理状态：pending 待处理，ignored 已"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        BIGINT resource_id "目标资源 resource.resource_id（逻辑"
        CHAR link_hash "规范化外链 URL（小写 scheme/host、去尾点"
    }
```

表说明：`takedown_request`=版权投诉工单（临时下架/确认下架/驳回/申诉恢复）；`compliance_rule`=合规规则库（D-027）；`compliance_scan`=合规扫描记录（D-027）；`compliance_hit`=合规命中明细（D-027）；`content_compliance_state`=内容/渠道合规状态与原因（D-027）；`content_seo`=WEB SEO/GEO 档案（D-028）；`web_publish_event`=WEB 发布事件 outbox（D-028）；`netdisk_check_result`=网盘公开分享链接检测结果（D-030）。

### 15. 任务与自动化（4 张）

```mermaid
erDiagram
    job ||--o{ job_item : "job_id"
    resource ||--o{ publish_task : "resource_id"
    resource ||--o{ job_item : "resource_id（逻辑）"
    job ||--o{ knowledge_item : "biji_import 产出（逻辑）"
    job {
        BIGINT job_id PK "批量任务主键"
        VARCHAR job_type "任务类型：batch_resource_pricing（"
        VARCHAR status "汇总状态：success/partial_failed/"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        INT total_count "子项总数"
        INT success_count "成功数"
        INT failed_count "失败数"
    }
    job_item {
        BIGINT item_id PK "子项主键"
        BIGINT job_id FK "所属批量任务"
        VARCHAR target_type "目标类型：resource/biji_note（新增须同"
        VARCHAR status "状态：success/failed"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR target_key "目标键：resource:<id> / row:<n> "
        INT row_no "CSV/批量项序号或 ZIP 清单行号（从 1 开始；非"
    }
    publish_task {
        BIGINT task_id PK "发布任务主键"
        BIGINT resource_id FK "待发布资源"
        VARCHAR status "任务状态：pending/running/success"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR channel "发布通道"
        VARCHAR platform "目标平台，如 h5/mp-weixin/android/"
        INT retry_count "已重试次数"
    }
    knowledge_item {
        BIGINT knowledge_id PK "素材主键"
        VARCHAR note_id UK "得到大脑笔记 ID（字符串，避免大整数精度丢失）"
        VARCHAR status "状态：active/archived（不物理删除；不回写"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        VARCHAR knowledge_base_id "知识库 ID（字符串）"
        VARCHAR directory_id "目录 ID（字符串）"
        VARCHAR title "笔记标题"
    }
```

表说明：`job`=通用批量任务；`job_item`=批量任务子项；`publish_task`=发布任务；`knowledge_item`=得到大脑只读导入笔记素材。

### 16. 配置、统计与审计（3 张）

```mermaid
erDiagram
    setting {
        VARCHAR key PK "配置键，如 membership_discount_pe"
        VARCHAR type "值类型：string/int/bool/json 等"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        TEXT value "配置值（按 type 解释）"
        INT version "配置版本，每次变更递增并写审计"
    }
    stat_daily {
        BIGINT stat_id PK "汇总主键"
        DATETIME created_at "创建时间"
        DATETIME updated_at "更新时间"
        DATE stat_date "统计日期（Asia/Shanghai 自然日）"
        VARCHAR metric "指标键：resources_created/resour"
        VARCHAR dimension "维度名（默认空串表示全局；如 provider/type"
        VARCHAR dimension_key "维度值（默认空串；如 wechat/alipay/res"
        BIGINT value "指标值（计数或整数分金额）"
    }
    audit_log {
        BIGINT audit_id PK "审计日志主键"
        VARCHAR object_type "对象类型，如表名/领域名"
        DATETIME created_at "操作时间"
        BIGINT actor_id "操作人（admin_user.admin_id）；系统任"
        VARCHAR action "动作标识，如 resource.update"
        VARCHAR object_id "对象 ID（字符串以兼容配置键等）"
        JSON before_value "变更前值（已脱敏）"
        JSON after_value "变更后值（已脱敏）"
    }
```

表说明：`setting`=系统配置；`stat_daily`=报表日汇总；`audit_log`=审计日志。

## 关系与约束要点

1. **资金与权益幂等**：`order.order_no` 唯一、`order(user_id,idempotency_key)` 唯一；`payment_record.transaction_id` 唯一；`entitlement(user_id,resource_id,source_type,source_id)` 唯一；`pay_reconcile_diff(provider,biz_date,diff_type,order_no,provider_transaction_id)` 唯一；`withdraw_apply(withdraw_no)` 与 `(user_id,idempotency_key)` 唯一；`withdraw_transfer(withdraw_id,attempt)` 唯一；`rebate_record(order_id,beneficiary_type,direction)` 唯一。
2. **多态字段不建外键**：`order.biz_id`（按 `biz_type`）、`entitlement.source_id`（按 `source_type`）、`audit_log.object_id`、`topic_item.target_id`（按 `content_type`）、`favorite/view_history.target_id`、`content_seo/content_compliance_state.target_id`（按 `target_type`）由服务层事务与 `audit_log` 保证一致。
3. **生成列唯一键**：`resource.biji_source_key` 唯一保证同一得到大脑来源只建一条转换草稿；`promoter_application`/`author_application` 的 `approved_flag` 唯一保证同一用户至多一条 `approved`；`abuse_report.active_flag` 唯一保证同一举报人对同一资源同一类型仅一条未结单工单（终态为 `NULL` 可再次举报）。
4. **删除策略**：已建外键统一 `ON DELETE RESTRICT ON UPDATE RESTRICT`，禁止级联删除资金、权益与审计记录；`schema_migrations` 为系统表，不计入业务表。
5. **索引与查询**：列表与报表高频查询索引见 [数据字典.md](数据字典.md) 各表「索引」行；`resource` 含 `FULLTEXT ft_resource_search(title,subtitle,summary) WITH PARSER ngram`，`order`/`payment_record` 含报表查询索引 `idx_order_created_at`、`idx_payment_status_paid_at`。
