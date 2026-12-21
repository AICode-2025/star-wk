-- 星辰微库新项目 · 数据库只读结构设计说明（文件名沿用 core-12.sql；初始核心 12 张表 + 后续增量，当前共 31 张表）
-- 本文件为只读的结构设计说明，不参与建库、不承诺与 `server/database/migrations/` 逐字一致；结构与注释以 `server/database/migrations/` 为唯一真源，注释可能与迁移不同步。
-- 要建库请执行 `server/database/migrations/` 下的迁移（`cd server && php think db:migrate`），不要执行本文件。
-- 依据：docs/01-项目规划文档/星辰微库新项目规划.md §6、§9
--       docs/04-架构&技术设计文档/总体架构与数据模型.md §4
--       docs/05-开发文档/开发规范与接口约定.md §2.4、§2.5、§9
-- 约束：MySQL 8 / InnoDB / utf8mb4；金额 decimal(10,2)；时间 datetime；不含多应用/租户列；不含种子数据。
-- 说明：表间关系见 docs/04-架构&技术设计文档/ERD.md；字段级说明见 docs/04-架构&技术设计文档/数据字典.md。
-- 增量结构概览（不保证与迁移文件逐条对应，实际以 `server/database/migrations/` 为准）：
--   - 独立资讯建模：`article`（资讯文章与周报）；
--   - 渠道可见性：`article_category`/`article_tag` 与 `article.category_id`，`resource_category`/`resource_tag` 的 `mp_visible` 列；
--   - 小程序合规拦截：`compliance_rule`/`compliance_scan`/`compliance_hit`/`content_compliance_state`；
--   - WEB SEO/GEO 发布出口：`content_seo`/`web_publish_event`；
--   - 网盘检测结果：`netdisk_check_result`；
--   - 流量来源归因：`attribution_visit`/`attribution_touchpoint`/`attribution_order`；
--   - 广告曝光与频控事件：`ad_event`（广告位配置复用 `setting.key=ad_slots`）；
--   - 专题合集与用户行为记录：`topic`/`topic_item`/`favorite`/`view_history`/`download_record`；
--   - 支付配置、每日对账差异、人工退款、得到大脑素材、报表日汇总等增量表见对应设计文件与迁移。

-- 1. C 端用户
CREATE TABLE IF NOT EXISTS `user` (
  `user_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '用户主键',
  `nickname` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '昵称',
  `avatar` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '头像 URL',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 正常，0 禁用',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`user_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='C 端用户';

-- 2. C 端多端登录身份（小程序 / H5 等分端 openid，unionid 账号打通）
CREATE TABLE IF NOT EXISTS `user_auth` (
  `auth_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '认证记录主键',
  `user_id` BIGINT NOT NULL COMMENT '所属用户',
  `platform` VARCHAR(32) NOT NULL COMMENT '登录平台，如 mp-weixin / h5',
  `openid` VARCHAR(128) NOT NULL COMMENT '平台内用户标识；H5 为公众号 openid',
  `unionid` VARCHAR(64) NULL DEFAULT NULL COMMENT '微信开放平台 unionid，跨端账号打通优先匹配',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`auth_id`),
  UNIQUE KEY `uk_platform_openid` (`platform`, `openid`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_unionid` (`unionid`),
  CONSTRAINT `fk_user_auth_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`user_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='C 端多端登录身份';

-- 3. 资源主表（单 resource 承载全部类型，差异字段进 extra JSON）
CREATE TABLE IF NOT EXISTS `resource` (
  `resource_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '资源主键',
  `type` VARCHAR(32) NOT NULL COMMENT '资源类型：book/course/video/audio/document/image/software/archive/dataset/template/link/pan',
  `extra` JSON NULL COMMENT '扩展字段：subtype、外链、可见性、付费策略等',
  `format` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '格式：pdf/epub/mp4/mp3/docx/zip/apk/url 等',
  `title` VARCHAR(255) NOT NULL COMMENT '标题',
  `subtitle` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '副标题',
  `summary` TEXT NULL COMMENT '摘要',
  `size_bytes` BIGINT NOT NULL DEFAULT 0 COMMENT '主文件大小（字节）；仅外链为 0',
  `storage_kind` VARCHAR(16) NOT NULL COMMENT '存储形态：hosted/link_only',
  `storage_key` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '对象存储 key（仅 hosted）',
  `storage_provider` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '存储供应商标识：oss/cos/qiniu/local',
  `bucket` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '存储桶',
  `region` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '存储区域',
  `checksum_sha256` CHAR(64) NOT NULL DEFAULT '' COMMENT 'SHA-256 校验值，用于去重与秒传',
  `preview_key` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '预览图/样章对象 key',
  `metadata` JSON NULL COMMENT '元数据：作者/出版社/ISBN/时长/分辨率/页数/语言',
  `license_type` VARCHAR(32) NOT NULL COMMENT '授权类型：original/authorized/cc/public_domain/external_unverified',
  `license_status` VARCHAR(16) NOT NULL DEFAULT 'unknown' COMMENT '授权状态：valid/expired/pending/unknown',
  `license_expire_at` DATETIME NULL DEFAULT NULL COMMENT '授权到期时间',
  `source_type` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '来源类型：知识库/导入/第三方/外链，值域以契约为准',
  `source_ref` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '来源引用',
  `biji_source_key` VARCHAR(560) GENERATED ALWAYS AS (CASE WHEN `source_type` = 'import_biji' AND `source_ref` <> '' THEN CONCAT('import_biji:', `source_ref`) ELSE NULL END) STORED COMMENT '得到大脑转换幂等键（仅 source_type=import_biji 生效，其余为 NULL）',
  `version` INT NOT NULL DEFAULT 1 COMMENT '版本号',
  `version_of` BIGINT NULL DEFAULT NULL COMMENT '前一版本资源 ID',
  `is_paid` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否付费：0 否 1 是',
  `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '资源价格',
  `access_mode` VARCHAR(24) NOT NULL COMMENT '访问模式：free/membership/single_purchase/both',
  `status` VARCHAR(24) NOT NULL DEFAULT 'draft' COMMENT '状态：draft/published/offline/takedown_pending/takedown/blocked；发布直接生效不设独立审核步骤',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`resource_id`),
  KEY `idx_type_status` (`type`, `status`),
  KEY `idx_storage_kind` (`storage_kind`),
  KEY `idx_updated_at` (`updated_at`),
  KEY `idx_license_expire` (`license_status`, `license_expire_at`),
  KEY `idx_checksum_sha256` (`checksum_sha256`),
  UNIQUE KEY `uk_resource_biji_source_key` (`biji_source_key`),
  FULLTEXT KEY `ft_resource_search` (`title`, `subtitle`, `summary`) WITH PARSER ngram
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资源主表';

-- 4. 资源附属文件（原件/预览/附件/压缩包等）
CREATE TABLE IF NOT EXISTS `resource_asset` (
  `asset_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '附属文件主键',
  `resource_id` BIGINT NOT NULL COMMENT '所属资源',
  `role` VARCHAR(16) NOT NULL COMMENT '文件角色：main/preview/attachment/package',
  `kind` VARCHAR(24) NOT NULL DEFAULT '' COMMENT '派生类型：thumb/sample/transcode/ocr/source_zip',
  `storage_key` VARCHAR(512) NOT NULL COMMENT '对象存储 key',
  `storage_provider` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '存储供应商标识：oss/cos/qiniu/local',
  `bucket` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '存储桶',
  `region` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '存储区域',
  `format` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '文件格式',
  `size_bytes` BIGINT NOT NULL DEFAULT 0 COMMENT '文件大小（字节）',
  `checksum_sha256` CHAR(64) NOT NULL DEFAULT '' COMMENT 'SHA-256 校验值',
  `status` VARCHAR(16) NOT NULL DEFAULT 'uploading' COMMENT '状态：uploading/ready/failed',
  `sort` INT NOT NULL DEFAULT 0 COMMENT '排序',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`asset_id`),
  KEY `idx_resource_role` (`resource_id`, `role`),
  KEY `idx_storage_key` (`storage_key`),
  CONSTRAINT `fk_resource_asset_resource` FOREIGN KEY (`resource_id`) REFERENCES `resource` (`resource_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资源附属文件';

-- 5. 会员计划
CREATE TABLE IF NOT EXISTS `vip_plan` (
  `plan_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '会员计划主键',
  `name` VARCHAR(128) NOT NULL COMMENT '会员计划名称',
  `level` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '会员等级标识，对应 vip_level（后续阶段）',
  `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '会员计划价格',
  `duration_value` INT NULL DEFAULT NULL COMMENT '周期数值（配合 duration_unit；终身计划为 NULL）',
  `duration_unit` VARCHAR(16) NULL DEFAULT NULL COMMENT '周期单位：day/week/month/year；终身计划为 NULL',
  `is_lifetime` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否终身会员：0 否 1 是',
  `duration_days` INT NULL DEFAULT NULL COMMENT '有效周期（天，兼容列；终身计划为 NULL）',
  `benefits` TEXT NULL COMMENT '权益说明',
  `is_on_sale` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否上架：0 否 1 是',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`plan_id`),
  KEY `idx_on_sale` (`is_on_sale`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='会员计划';

-- 6. 订单（业务分派依赖 biz_type，不解析 order_no 前缀）
CREATE TABLE IF NOT EXISTS `order` (
  `order_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '订单主键',
  `order_no` VARCHAR(64) NOT NULL COMMENT '业务订单号，仅作展示与查询，不解析前缀',
  `user_id` BIGINT NOT NULL COMMENT '下单用户',
  `biz_type` VARCHAR(16) NOT NULL COMMENT '业务类型：resource/vip/score/topic',
  `biz_id` BIGINT NOT NULL COMMENT '业务对象 ID，如 resource_id、vip_plan_id 等',
  `amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '订单金额',
  `status` VARCHAR(16) NOT NULL DEFAULT 'created' COMMENT '状态：created/paid/fulfilled/closed/refunded',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`order_id`),
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_user_status` (`user_id`, `status`),
  KEY `idx_biz_type_biz` (`biz_type`, `biz_id`),
  CONSTRAINT `fk_order_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`user_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单';

-- 7. 支付记录（transaction_id 唯一，回调幂等依据）
CREATE TABLE IF NOT EXISTS `payment_record` (
  `payment_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '支付记录主键',
  `order_id` BIGINT NOT NULL COMMENT '关联订单',
  `provider` VARCHAR(16) NOT NULL COMMENT '支付渠道：wechat/alipay',
  `transaction_id` VARCHAR(128) NOT NULL COMMENT '支付渠道交易号，回调幂等依据',
  `amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '支付金额',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '支付尝试结果：pending/success/failed/closed；退款由订单与 refund_record 表达，不双写本表状态',
  `paid_at` DATETIME NULL DEFAULT NULL COMMENT '支付成功时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`payment_id`),
  UNIQUE KEY `uk_transaction_id` (`transaction_id`),
  KEY `idx_order_id` (`order_id`),
  CONSTRAINT `fk_payment_record_order` FOREIGN KEY (`order_id`) REFERENCES `order` (`order_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='支付记录';

-- 8. 权益（显式授予，防重复授予唯一键）
CREATE TABLE IF NOT EXISTS `entitlement` (
  `entitlement_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '权益主键',
  `user_id` BIGINT NOT NULL COMMENT '用户',
  `resource_id` BIGINT NOT NULL COMMENT '资源',
  `source_type` VARCHAR(16) NOT NULL COMMENT '来源类型：membership/order/admin',
  `source_id` BIGINT NOT NULL COMMENT '来源记录 ID，如 order_id 或后台补发记录 ID',
  `granted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '授予时间',
  `expire_at` DATETIME NULL DEFAULT NULL COMMENT '过期时间；NULL 表示不过期',
  `status` VARCHAR(16) NOT NULL DEFAULT 'active' COMMENT '状态：active/expired/revoked',
  `version` INT NOT NULL DEFAULT 1 COMMENT '权益版本号',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`entitlement_id`),
  UNIQUE KEY `uk_entitlement` (`user_id`, `resource_id`, `source_type`, `source_id`),
  KEY `idx_user_status_expire` (`user_id`, `status`, `expire_at`),
  KEY `idx_resource_id` (`resource_id`),
  CONSTRAINT `fk_entitlement_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`user_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_entitlement_resource` FOREIGN KEY (`resource_id`) REFERENCES `resource` (`resource_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='权益';

-- 9. 系统配置（membership_unlocks_all 等，变更写版本与审计；默认值不含种子数据）
CREATE TABLE IF NOT EXISTS `setting` (
  `key` VARCHAR(64) NOT NULL COMMENT '配置键，如 membership_unlocks_all',
  `value` TEXT NOT NULL COMMENT '配置值（按 type 解释）',
  `type` VARCHAR(16) NOT NULL COMMENT '值类型：string/int/bool/json 等',
  `version` INT NOT NULL DEFAULT 1 COMMENT '配置版本，每次变更递增并写审计',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='系统配置';

-- 10. 后台管理员
CREATE TABLE IF NOT EXISTS `admin_user` (
  `admin_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '管理员主键',
  `username` VARCHAR(64) NOT NULL COMMENT '后台登录账号',
  `password_hash` VARCHAR(255) NOT NULL COMMENT 'password_hash 哈希，禁止固定盐 md5',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 启用，0 禁用',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`admin_id`),
  UNIQUE KEY `uk_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='后台管理员';

-- 11. 审计日志（只追加，记录前后值、IP、UA、request_id）
CREATE TABLE IF NOT EXISTS `audit_log` (
  `audit_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '审计日志主键',
  `actor_id` BIGINT NOT NULL DEFAULT 0 COMMENT '操作人（admin_user.admin_id）；系统任务为 0',
  `action` VARCHAR(64) NOT NULL COMMENT '动作标识，如 resource.update',
  `object_type` VARCHAR(64) NOT NULL COMMENT '对象类型，如表名/领域名',
  `object_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '对象 ID（字符串以兼容配置键等）',
  `before_value` JSON NULL COMMENT '变更前值（已脱敏）',
  `after_value` JSON NULL COMMENT '变更后值（已脱敏）',
  `ip` VARCHAR(45) NOT NULL DEFAULT '' COMMENT '操作 IP（IPv4/IPv6）',
  `user_agent` VARCHAR(512) NOT NULL DEFAULT '' COMMENT 'User-Agent',
  `request_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '请求链路 ID',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '操作时间',
  PRIMARY KEY (`audit_id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_actor_created` (`actor_id`, `created_at`),
  KEY `idx_object` (`object_type`, `object_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='审计日志';

-- 12. 发布任务（手动勾选端后生成；幂等键 resource_id + channel + platform）
CREATE TABLE IF NOT EXISTS `publish_task` (
  `task_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '发布任务主键',
  `resource_id` BIGINT NOT NULL COMMENT '待发布资源',
  `channel` VARCHAR(32) NOT NULL COMMENT '发布通道',
  `platform` VARCHAR(32) NOT NULL COMMENT '目标平台，如 h5/mp-weixin/android/ios/harmony',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '任务状态：pending/running/success/failed；枚举待契约确认',
  `retry_count` INT NOT NULL DEFAULT 0 COMMENT '已重试次数',
  `error_message` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '最近一次失败原因',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`task_id`),
  UNIQUE KEY `uk_resource_channel_platform` (`resource_id`, `channel`, `platform`),
  KEY `idx_status_updated` (`status`, `updated_at`),
  CONSTRAINT `fk_publish_task_resource` FOREIGN KEY (`resource_id`) REFERENCES `resource` (`resource_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='发布任务';

-- 13. 资讯文章与周报（独立资讯模型；type=article 日更资讯 / type=weekly 周报；resource 只做可下载素材）
CREATE TABLE IF NOT EXISTS `article` (
  `article_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '文章/周报主键',
  `type` VARCHAR(16) NOT NULL DEFAULT 'article' COMMENT '类型：article 资讯文章，weekly 周报',
  `category_id` BIGINT NULL DEFAULT NULL COMMENT '所属资讯分类/栏目 ID（逻辑引用 article_category.category_id；NULL 表示未归类，按小程序渠道可见性规则）',
  `issue_no` VARCHAR(32) NULL DEFAULT NULL COMMENT '周报期号（type=weekly 必填，如 2026-W51；type=article 为 NULL）',
  `period_start` DATE NULL DEFAULT NULL COMMENT '周报覆盖周期开始日期（type=weekly）',
  `period_end` DATE NULL DEFAULT NULL COMMENT '周报覆盖周期结束日期（type=weekly）',
  `title` VARCHAR(255) NOT NULL COMMENT '标题',
  `summary` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '摘要',
  `cover_key` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '封面对象存储 key（COS 私有桶）',
  `tags` JSON NULL COMMENT '标签数组（字符串数组）',
  `content_md` MEDIUMTEXT NOT NULL COMMENT 'Markdown 正文',
  `content_html` MEDIUMTEXT NULL COMMENT '服务端由 content_md 渲染的 HTML（C 端详情输出）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'draft' COMMENT '状态：draft 草稿，published 已发布，offline 已下线（不设独立审核步骤）',
  `source_type` VARCHAR(32) NOT NULL DEFAULT 'manual' COMMENT '来源：manual 后台手工创建，import_biji 得到大脑只读导入素材转换',
  `source_ref` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '来源引用（import_biji 时为 knowledge_item.knowledge_id 字符串）',
  `biji_source_key` VARCHAR(560) GENERATED ALWAYS AS (CASE WHEN `source_type` = 'import_biji' AND `source_ref` <> '' THEN CONCAT('import_biji:', `source_ref`) ELSE NULL END) STORED COMMENT '得到大脑转换幂等键（仅 source_type=import_biji 生效，其余为 NULL）',
  `published_at` DATETIME NULL DEFAULT NULL COMMENT '发布时间（首次/重新发布时写入）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`article_id`),
  UNIQUE KEY `uk_article_type_issue_no` (`type`, `issue_no`),
  UNIQUE KEY `uk_article_biji_source_key` (`biji_source_key`),
  KEY `idx_type_status_published` (`type`, `status`, `published_at`),
  KEY `idx_updated_at` (`updated_at`),
  KEY `idx_article_category_status` (`category_id`, `type`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资讯文章与周报';

-- 14. 资讯分类/栏目与资讯标签（小程序渠道可见性配置单元；仅小程序过滤，默认全部可见）
CREATE TABLE IF NOT EXISTS `article_category` (
  `category_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '资讯分类/栏目主键',
  `name` VARCHAR(64) NOT NULL COMMENT '分类/栏目名称（全局唯一）',
  `slug` VARCHAR(64) NULL DEFAULT NULL COMMENT '英文标识（空为 NULL，唯一）',
  `sort` INT NOT NULL DEFAULT 0 COMMENT '排序值（升序）',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 active，0 disabled',
  `mp_visible` TINYINT NOT NULL DEFAULT 1 COMMENT '小程序是否可见：1 可见，0 不可见（默认可见）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`category_id`),
  UNIQUE KEY `uk_article_category_name` (`name`),
  UNIQUE KEY `uk_article_category_slug` (`slug`),
  KEY `idx_article_category_status_sort` (`status`, `sort`),
  KEY `idx_article_category_mp_visible` (`mp_visible`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资讯分类/栏目（小程序渠道可见性）';

CREATE TABLE IF NOT EXISTS `article_tag` (
  `tag_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '资讯标签主键',
  `name` VARCHAR(32) NOT NULL COMMENT '标签名称（全局唯一；与 article.tags JSON 元素按名称精确匹配）',
  `slug` VARCHAR(64) NULL DEFAULT NULL COMMENT '英文标识（空为 NULL，唯一）',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 active，0 disabled',
  `mp_visible` TINYINT NOT NULL DEFAULT 1 COMMENT '小程序是否可见：1 可见，0 不可见（默认可见）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`tag_id`),
  UNIQUE KEY `uk_article_tag_name` (`name`),
  UNIQUE KEY `uk_article_tag_slug` (`slug`),
  KEY `idx_article_tag_mp_visible` (`mp_visible`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资讯标签（小程序渠道可见性）';

-- 15. 微信小程序审核合规拦截（本地可配置规则库 + 预留外部内容安全适配位；默认仅拦 mp 渠道）
CREATE TABLE IF NOT EXISTS `compliance_rule` (
  `rule_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '合规规则主键',
  `code` VARCHAR(64) NOT NULL COMMENT '规则稳定编码（唯一，如 forbidden_qrcode）',
  `name` VARCHAR(128) NOT NULL COMMENT '规则名称',
  `rule_type` VARCHAR(32) NOT NULL COMMENT '规则类型：keyword 关键词，regex 正则，category 品类，external_link 外链，qrcode 二维码，induced_share 诱导分享，medical_finance 医疗/金融承诺，other 其他',
  `severity` VARCHAR(16) NOT NULL DEFAULT 'warn' COMMENT '严重级别：hard 硬拦截（不可放行），warn 灰区警告（超管可带理由放行）',
  `applies_to` VARCHAR(16) NOT NULL DEFAULT 'all' COMMENT '适用内容：all 全部，resource 仅资源，article 仅资讯/周报',
  `match_field` VARCHAR(32) NOT NULL DEFAULT 'all' COMMENT '匹配字段：all/title/summary/content/extra/url/tags',
  `pattern` TEXT NULL COMMENT '匹配模式（关键词、正则或 JSON 片段；按 rule_type 解释）',
  `params` JSON NULL COMMENT '规则扩展参数（品类词表、重复阈值、正则 flags 等）',
  `channel` VARCHAR(16) NOT NULL DEFAULT 'mp' COMMENT '作用渠道：默认 mp（小程序）；APP/H5/WEB 不受影响',
  `engine` VARCHAR(16) NOT NULL DEFAULT 'local' COMMENT '规则来源/引擎：local 本地规则库；预留 tencent_cloud/wechat_sec 适配值，首版不接外部依赖',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 enabled，0 disabled',
  `version` INT NOT NULL DEFAULT 1 COMMENT '规则版本（创建为 1；每次更新 +1，用于重扫与扫描快照）',
  `description` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '规则说明/运营备注',
  `created_by` BIGINT NOT NULL DEFAULT 0 COMMENT '创建人 admin_user.admin_id（0 为系统种子）',
  `updated_by` BIGINT NOT NULL DEFAULT 0 COMMENT '最近更新人 admin_user.admin_id（0 为系统）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`rule_id`),
  UNIQUE KEY `uk_compliance_rule_code` (`code`),
  KEY `idx_compliance_rule_channel_status` (`channel`, `status`, `severity`),
  KEY `idx_compliance_rule_type` (`rule_type`),
  KEY `idx_compliance_rule_updated_at` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='合规规则库（小程序合规拦截）';

CREATE TABLE IF NOT EXISTS `compliance_scan` (
  `scan_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '合规扫描主键',
  `target_type` VARCHAR(16) NOT NULL COMMENT '目标类型：resource 资源，article 资讯/周报',
  `target_id` BIGINT NOT NULL COMMENT '目标 ID（resource.resource_id 或 article.article_id）',
  `channel` VARCHAR(16) NOT NULL DEFAULT 'mp' COMMENT '扫描渠道：默认 mp（小程序）',
  `trigger_type` VARCHAR(16) NOT NULL DEFAULT 'publish' COMMENT '触发来源：publish 发布前同步检查，batch_publish 批量发布逐条，manual 手动扫描，rescan_rule 规则更新后重扫',
  `engine` VARCHAR(16) NOT NULL DEFAULT 'local' COMMENT '扫描引擎：local 本地规则库；预留 tencent_cloud/wechat_sec 适配位',
  `rule_version` INT NOT NULL DEFAULT 0 COMMENT '扫描时生效规则集版本快照（参与扫描规则的最大 version）',
  `result` VARCHAR(16) NOT NULL COMMENT '扫描结果：pass 通过，warn 灰区警告，block 硬拦截',
  `hard_hit_count` INT NOT NULL DEFAULT 0 COMMENT 'hard 级命中条数',
  `warn_hit_count` INT NOT NULL DEFAULT 0 COMMENT 'warn 级命中条数',
  `operator_id` BIGINT NOT NULL DEFAULT 0 COMMENT '触发管理员 admin_user.admin_id（0 为系统/发布链路）',
  `request_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '关联请求 ID（与日志/审计 request_id 一致）',
  `scanned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '扫描时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`scan_id`),
  KEY `idx_compliance_scan_target` (`target_type`, `target_id`, `channel`, `scan_id`),
  KEY `idx_compliance_scan_result` (`result`, `scanned_at`),
  KEY `idx_compliance_scan_trigger` (`trigger_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='合规扫描记录（小程序合规拦截）';

CREATE TABLE IF NOT EXISTS `compliance_hit` (
  `hit_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '合规命中明细主键',
  `scan_id` BIGINT NOT NULL COMMENT '所属扫描 compliance_scan.scan_id',
  `target_type` VARCHAR(16) NOT NULL COMMENT '目标类型：resource/article',
  `target_id` BIGINT NOT NULL COMMENT '目标 ID',
  `rule_id` BIGINT NULL DEFAULT NULL COMMENT '命中规则 ID（逻辑引用 compliance_rule.rule_id；外部适配命中可为 NULL）',
  `rule_code` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '规则编码快照（规则后续改名/删除仍可追溯）',
  `rule_type` VARCHAR(32) NOT NULL COMMENT '规则类型快照',
  `severity` VARCHAR(16) NOT NULL COMMENT '严重级别快照：hard/warn',
  `field_name` VARCHAR(32) NOT NULL COMMENT '命中字段：title/summary/content/extra.link_url/tags 等',
  `matched_snippet` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '命中片段（截断/脱敏摘要，不存全文与密钥）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`hit_id`),
  KEY `idx_compliance_hit_scan` (`scan_id`),
  KEY `idx_compliance_hit_rule` (`rule_id`, `created_at`),
  CONSTRAINT `fk_compliance_hit_scan` FOREIGN KEY (`scan_id`) REFERENCES `compliance_scan` (`scan_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='合规命中明细（小程序合规拦截）';

CREATE TABLE IF NOT EXISTS `content_compliance_state` (
  `target_type` VARCHAR(16) NOT NULL COMMENT '目标类型：resource/article',
  `target_id` BIGINT NOT NULL COMMENT '目标 ID',
  `channel` VARCHAR(16) NOT NULL DEFAULT 'mp' COMMENT '渠道：默认 mp（小程序）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'not_scanned' COMMENT '合规状态：not_scanned 未扫描，pass 通过，warn 灰区警告，block 硬拦截，overridden 超管带理由放行',
  `reason` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '状态原因摘要（命中规则编码/级别摘要，不存全文）',
  `latest_scan_id` BIGINT NULL DEFAULT NULL COMMENT '最近一次扫描 compliance_scan.scan_id',
  `rule_version` INT NOT NULL DEFAULT 0 COMMENT '最近扫描规则版本快照',
  `hit_count` INT NOT NULL DEFAULT 0 COMMENT '最近扫描命中条数',
  `overridden_by` BIGINT NOT NULL DEFAULT 0 COMMENT '放行人 admin_user.admin_id（0 未放行）',
  `override_reason` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '超管放行理由（仅 warn 可放行，写审计）',
  `overridden_at` DATETIME NULL DEFAULT NULL COMMENT '放行时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`target_type`, `target_id`, `channel`),
  KEY `idx_content_compliance_state_status` (`channel`, `status`),
  KEY `idx_content_compliance_state_scan` (`latest_scan_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='内容/渠道合规状态与原因（小程序合规拦截）';

-- 16. WEB SEO/GEO 档案（资源/资讯/周报共用，保存/发布时服务端全自动生成，人工覆盖仅存 override JSON）
CREATE TABLE IF NOT EXISTS `content_seo` (
  `seo_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT 'SEO 档案主键',
  `content_type` VARCHAR(16) NOT NULL COMMENT 'WEB 内容类型：resource 资源，article 资讯，weekly 周报（对应路由命名空间）',
  `target_type` VARCHAR(16) NOT NULL COMMENT '目标表：resource 资源，article 资讯/周报',
  `target_id` BIGINT NOT NULL COMMENT '目标 ID（resource.resource_id 或 article.article_id）',
  `slug` VARCHAR(128) NOT NULL COMMENT 'URL slug（全局唯一，小写 [a-z0-9-]，2-96 字符；首次发布后不可自动变更）',
  `seo_title` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '有效 SEO 标题（自动生成或人工覆盖；生成目标 <=60 字符）',
  `seo_description` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '有效 SEO 描述（自动生成或人工覆盖；生成目标 80-160 字符）',
  `summary` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '有效摘要（自动提取或人工覆盖；不回写源表 summary）',
  `key_points` JSON NULL COMMENT '自动要点（字符串数组，3-5 条；详情页/llms.txt/JSON-LD 使用）',
  `related_links` JSON NULL COMMENT '自动相关内容内链（对象数组 [{content_type,slug,title}]，3-6 条；同分类/标签/关键词，排除自身/未发布/noindex）',
  `author_name` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '作者署名（自动回退或人工覆盖；不暴露管理员账号）',
  `source_name` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '来源展示名（自动回退或人工覆盖；不写入内部 source_ref）',
  `source_url` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '来源展示链接（仅 http/https 或站内路径；默认 WEB 站点根）',
  `og_image_key` VARCHAR(512) NOT NULL DEFAULT '' COMMENT 'WEB 公开 OG 图对象 key（封面派生或标题模板生成；非私有桶原始 key）',
  `og_image_source` VARCHAR(16) NOT NULL DEFAULT 'template' COMMENT 'OG 图来源：cover 封面派生，template 标题模板生成，override 人工覆盖',
  `canonical_path` VARCHAR(512) NOT NULL DEFAULT '' COMMENT 'WEB 站内 canonical 路径（如 /articles/example-slug）；绝对 URL 由站点域名拼装',
  `noindex` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否禁止搜索引擎/AI 索引：0 允许，1 noindex（不进入 sitemap/llms.txt；页面仍可访问）',
  `content_updated_at` DATETIME NULL DEFAULT NULL COMMENT '内容最后有效更新时间（sitemap lastmod 与 JSON-LD dateModified 依据）',
  `seo_generated_at` DATETIME NULL DEFAULT NULL COMMENT '自动字段最近生成时间',
  `seo_version` INT NOT NULL DEFAULT 1 COMMENT 'SEO 生成版本（生成规则或字段重算时递增）',
  `override` JSON NULL COMMENT '高级覆盖（仅存人工覆盖字段键值子集；空/NULL 表示全自动；不改写源内容表）',
  `override_updated_by` BIGINT NOT NULL DEFAULT 0 COMMENT '最近覆盖操作人 admin_user.admin_id（0 为未覆盖/系统）',
  `override_updated_at` DATETIME NULL DEFAULT NULL COMMENT '最近覆盖时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`seo_id`),
  UNIQUE KEY `uk_content_seo_slug` (`slug`),
  UNIQUE KEY `uk_content_seo_target` (`target_type`, `target_id`),
  KEY `idx_content_seo_type_noindex` (`content_type`, `noindex`),
  KEY `idx_content_seo_content_updated` (`content_updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='WEB SEO/GEO 档案';

-- 17. WEB 发布事件 outbox（发布/下线/已发布内容改标题等在同一事务写入，worker 增量构建、失败重试与告警）
CREATE TABLE IF NOT EXISTS `web_publish_event` (
  `event_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '事件主键',
  `event_key` VARCHAR(128) NOT NULL COMMENT '幂等键（内容类型:目标ID:事件类型:内容版本/请求指纹；唯一）',
  `content_type` VARCHAR(16) NOT NULL COMMENT '内容类型：resource/article/weekly',
  `target_type` VARCHAR(16) NOT NULL COMMENT '目标表：resource/article',
  `target_id` BIGINT NOT NULL COMMENT '目标 ID',
  `event_type` VARCHAR(24) NOT NULL COMMENT '事件类型：publish 发布，offline 下线，update 已发布内容更新（含改标题/摘要/正文/分类标签），slug_change 覆盖 slug，delete 删除',
  `slug` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '事件发生时 slug（旧 slug 下线或新 slug 上线）',
  `previous_slug` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'slug 变更前旧值（用于生成 301 重定向；无变更为空）',
  `payload` JSON NULL COMMENT '增量载荷快照（affected_paths/action/content_version 等；不含内部合规与密钥字段）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '状态：pending/running/success/failed',
  `retry_count` INT NOT NULL DEFAULT 0 COMMENT '已重试次数',
  `max_retries` INT NOT NULL DEFAULT 5 COMMENT '最大重试次数（达到后保持 failed 并告警）',
  `next_retry_at` DATETIME NULL DEFAULT NULL COMMENT '下次重试时间（指数退避：1m/5m/30m/2h/6h）',
  `error_message` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '最近一次失败原因（脱敏，不含密钥/堆栈）',
  `alerted_at` DATETIME NULL DEFAULT NULL COMMENT '告警记录时间（达到重试上限或首次失败告警；NULL 未告警）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`event_id`),
  UNIQUE KEY `uk_web_publish_event_key` (`event_key`),
  KEY `idx_web_publish_event_status_next` (`status`, `next_retry_at`),
  KEY `idx_web_publish_event_target` (`target_type`, `target_id`, `event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='WEB 发布事件 outbox';

-- 18. 网盘公开分享链接失效检测结果（任务/子项复用 job/job_item，job_type=netdisk_check；本表存每资源外链最近结果与人工处理态）
CREATE TABLE IF NOT EXISTS `netdisk_check_result` (
  `result_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '网盘检测结果主键',
  `resource_id` BIGINT NOT NULL COMMENT '目标资源 resource.resource_id（逻辑引用，不建外键以保留历史结果）',
  `link_hash` CHAR(64) NOT NULL COMMENT '规范化外链 URL（小写 scheme/host、去尾点、去 fragment）的 SHA-256；不存原始 URL/提取码',
  `link_host` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '外链 host（小写去尾点，最多 128 字符）',
  `platform` VARCHAR(16) NOT NULL COMMENT '网盘平台：baidu 百度网盘，aliyun 阿里云盘，quark 夸克，pan123 123 云盘，tianyi 天翼云盘，xunlei 迅雷云盘',
  `status` VARCHAR(24) NOT NULL DEFAULT 'unknown' COMMENT '最近检测状态：valid 有效，invalid 失效，password_required 需提取码，unknown 无法判定，rate_limited 平台限流',
  `http_status` INT NULL DEFAULT NULL COMMENT '最近一次探测 HTTP 状态码（无响应为 NULL）',
  `error_summary` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '最近一次 HTTP/适配器错误摘要（脱敏，不含原始 URL/提取码/堆栈，最长 255 字符）',
  `adapter_version` VARCHAR(16) NOT NULL DEFAULT '' COMMENT '执行检测的适配器版本快照（用于结果溯源与灰度）',
  `last_checked_at` DATETIME NOT NULL COMMENT '最近检测时间',
  `last_job_id` BIGINT NOT NULL DEFAULT 0 COMMENT '最近关联 job.job_id（0 表示无任务关联/历史初始化）',
  `last_item_id` BIGINT NOT NULL DEFAULT 0 COMMENT '最近关联 job_item.item_id（0 表示无任务关联/历史初始化）',
  `handle_status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '人工处理状态：pending 待处理，ignored 已忽略，offlined 已下线',
  `handled_by` BIGINT NOT NULL DEFAULT 0 COMMENT '人工处理人 admin_user.admin_id（0 未处理）',
  `handled_at` DATETIME NULL DEFAULT NULL COMMENT '人工处理时间',
  `handle_reason` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '人工处理备注（写审计，脱敏）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`result_id`),
  UNIQUE KEY `uk_netdisk_check_result_link` (`resource_id`, `link_hash`),
  KEY `idx_netdisk_check_result_status` (`status`, `last_checked_at`),
  KEY `idx_netdisk_check_result_platform` (`platform`, `status`),
  KEY `idx_netdisk_check_result_handle` (`handle_status`, `status`),
  KEY `idx_netdisk_check_result_job` (`last_job_id`),
  KEY `idx_netdisk_check_result_checked` (`last_checked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='网盘公开分享链接检测结果';

-- 19. 流量来源归因（匿名 visit_id + 登录绑定 + 首末触点 + 订单归因快照；仅存归因字段，IP 脱敏，不存个人信息）
CREATE TABLE IF NOT EXISTS `attribution_visit` (
  `visit_pk` BIGINT NOT NULL AUTO_INCREMENT COMMENT '访问记录主键',
  `visit_id` VARCHAR(64) NOT NULL COMMENT '匿名访问标识（16-32 位 [A-Za-z0-9_-]；推荐 32 位小写十六进制 UUID，兼容小程序 scene 32 字符上限）',
  `channel` VARCHAR(8) NOT NULL COMMENT '渠道：pc PC 浏览器，h5 移动 H5，mp 微信小程序，app 原生 App，web WEB SEO/GEO 出口',
  `source_type` VARCHAR(16) NOT NULL DEFAULT 'direct' COMMENT '来源类型：utm 显式 UTM 来源，referrer 外链来源分类，scene 小程序 scene 来源，direct 直接访问',
  `source` VARCHAR(64) NOT NULL DEFAULT 'direct' COMMENT '归一化来源：utm 时为白名单内 utm_source；referrer/scene 时为分类枚举（baidu/bing/doubao/deepseek/qwen/wechat/other/direct）；direct 时为 direct',
  `utm_source` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_source（白名单键 + 归一化截断，仅 [a-z0-9._-]；空表示未提供/被丢弃）',
  `utm_medium` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_medium（白名单键 + 归一化截断）',
  `utm_campaign` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'UTM utm_campaign（白名单键 + 归一化截断）',
  `referrer_source` VARCHAR(16) NOT NULL DEFAULT 'direct' COMMENT 'referrer 分类：baidu/bing/doubao/deepseek/qwen/wechat/other/direct（仅存分类，不存原始 referrer URL/host）',
  `scene` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '小程序 scene（脱敏白名单 token，仅 [A-Za-z0-9_-]；不存业务明文）',
  `carried_visit_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '跨端传递来源 visit_id（URL 查询/scene/深链携带，仅作绑定与首末触点参考，不存其他跨端标识）',
  `ip_masked` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '脱敏 IP（IPv4 掩码后一段置 0，IPv6 保留 /64 前缀；不存完整 IP）',
  `user_id` BIGINT NULL DEFAULT NULL COMMENT '绑定用户 user.user_id；NULL 表示匿名未绑定',
  `bound_at` DATETIME NULL DEFAULT NULL COMMENT '绑定用户时间；NULL 未绑定',
  `first_seen_at` DATETIME NOT NULL COMMENT '该 visit_id 首次上报时间（服务端时间，Asia/Shanghai）',
  `last_seen_at` DATETIME NOT NULL COMMENT '该 visit_id 最近上报时间（服务端时间）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`visit_pk`),
  UNIQUE KEY `uk_attribution_visit_id` (`visit_id`),
  KEY `idx_attribution_visit_user` (`user_id`, `last_seen_at`),
  KEY `idx_attribution_visit_dim` (`channel`, `source_type`, `source`, `first_seen_at`),
  KEY `idx_attribution_visit_first_seen` (`first_seen_at`),
  KEY `idx_attribution_visit_carried` (`carried_visit_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='流量归因匿名访问';

CREATE TABLE IF NOT EXISTS `attribution_touchpoint` (
  `touch_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '触点主键',
  `user_id` BIGINT NOT NULL COMMENT '用户 user.user_id',
  `touch_type` VARCHAR(8) NOT NULL COMMENT '触点类型：first 首访（注册归因），last 末访（下单归因）',
  `visit_id` VARCHAR(64) NOT NULL COMMENT '触点对应 visit_id（逻辑引用 attribution_visit.visit_id，不建外键保留历史）',
  `channel` VARCHAR(8) NOT NULL COMMENT '渠道：pc/h5/mp/app/web',
  `source_type` VARCHAR(16) NOT NULL COMMENT '来源类型：utm/referrer/scene/direct',
  `source` VARCHAR(64) NOT NULL COMMENT '归一化来源（同 attribution_visit.source）',
  `utm_source` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_source 快照',
  `utm_medium` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_medium 快照',
  `utm_campaign` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'UTM utm_campaign 快照',
  `referrer_source` VARCHAR(16) NOT NULL DEFAULT 'direct' COMMENT 'referrer 分类快照',
  `scene` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '小程序 scene 快照',
  `occurred_at` DATETIME NOT NULL COMMENT '触点发生时间（首访取对应 visit 的 first_seen_at，末访取最近 visit 的 last_seen_at）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`touch_id`),
  UNIQUE KEY `uk_attribution_touchpoint_user_type` (`user_id`, `touch_type`),
  KEY `idx_attribution_touchpoint_visit` (`visit_id`),
  KEY `idx_attribution_touchpoint_dim` (`touch_type`, `channel`, `source_type`, `source`, `occurred_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='流量归因首末触点（每用户仅 first/last 各一条）';

CREATE TABLE IF NOT EXISTS `attribution_order` (
  `order_id` BIGINT NOT NULL COMMENT '订单 order.order_id（1:1 归因快照主键，不建外键以保留历史）',
  `user_id` BIGINT NOT NULL COMMENT '下单用户 user.user_id',
  `visit_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '下单携带或末访命中的 visit_id',
  `touch_id` BIGINT NOT NULL DEFAULT 0 COMMENT '命中的末访触点 attribution_touchpoint.touch_id（0 表示无）',
  `attribution_status` VARCHAR(16) NOT NULL DEFAULT 'attributed' COMMENT '归因状态：attributed 已归因，unattributed 未归因（无有效 visit_id 且无末访触点；报表默认排除）',
  `channel` VARCHAR(8) NOT NULL DEFAULT '' COMMENT '渠道快照：pc/h5/mp/app/web（未归因为空）',
  `source_type` VARCHAR(16) NOT NULL DEFAULT '' COMMENT '来源类型快照：utm/referrer/scene/direct（未归因为空）',
  `source` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '归一化来源快照（未归因为空）',
  `utm_source` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_source 快照',
  `utm_medium` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_medium 快照',
  `utm_campaign` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'UTM utm_campaign 快照',
  `referrer_source` VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'referrer 分类快照',
  `order_created_at` DATETIME NOT NULL COMMENT '订单创建时间快照（order.created_at，用于报表时间过滤/分组索引）',
  `attributed_at` DATETIME NOT NULL COMMENT '归因写入时间（订单创建事务内）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`order_id`),
  KEY `idx_attribution_order_dim` (`channel`, `source_type`, `source`, `order_created_at`),
  KEY `idx_attribution_order_status` (`attribution_status`, `order_created_at`),
  KEY `idx_attribution_order_user` (`user_id`, `order_created_at`),
  KEY `idx_attribution_order_visit` (`visit_id`),
  KEY `idx_attribution_order_created` (`order_created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='流量归因订单快照（下单归末访，金额/状态以 order 为准）';

-- 20. 广告曝光与频控事件（广告位配置复用 setting.key=ad_slots 不建表；本表只记曝光/激励/降级事件，用于每日频控与 visit_id 归因；不记收益金额、不存 IP/UA/设备指纹）
CREATE TABLE IF NOT EXISTS `ad_event` (
  `event_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '广告事件主键',
  `dedup_key` VARCHAR(160) NULL DEFAULT NULL COMMENT '幂等/去重键（如 reward_complete:<slot>:<resource_id>:<actor>:<yyyymmdd>；NULL 不参与唯一去重；保证同一用户/设备同一资源同一位置自然日激励解锁只计 1 次）',
  `slot` VARCHAR(32) NOT NULL COMMENT '广告位位置编码：reward_download/reward_netdisk/banner_resource_list/banner_resource_detail/interstitial_transition/native_resource_list',
  `ad_type` VARCHAR(16) NOT NULL COMMENT '广告形态：reward_video/banner/interstitial/native',
  `event_type` VARCHAR(24) NOT NULL COMMENT '事件类型：exposure 曝光，reward_complete 激励视频完整观看并发奖，reward_abandon 激励视频中途退出未发奖，load_fail 加载失败/无填充，fallback 降级放行（未配置/超频/失败直放）',
  `visit_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '匿名访问标识（逻辑关联 attribution_visit.visit_id，不建外键；用于归因关联渠道/来源）',
  `channel` VARCHAR(8) NOT NULL COMMENT '归因渠道：pc/h5/mp/app/web（同 AttributionChannel）',
  `user_id` BIGINT NULL DEFAULT NULL COMMENT '登录用户 user.user_id；NULL 表示匿名',
  `device_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '匿名设备标识（客户端生成的 16-32 位 [A-Za-z0-9_-] 随机串，本地持久化；非硬件指纹，不存 IP/UA）',
  `resource_id` BIGINT NOT NULL DEFAULT 0 COMMENT '关联资源 resource.resource_id（0 表示不绑定具体资源，如列表 Banner/原生模板）',
  `reason` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '降级/失败原因（仅 load_fail/fallback 使用：not_configured/no_fill/load_fail/timeout/frequency_limit/already_unlocked 等；脱敏）',
  `occurred_at` DATETIME NOT NULL COMMENT '事件发生时间（服务端接收时间，Asia/Shanghai；用于按自然日频控）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`event_id`),
  UNIQUE KEY `uk_ad_event_dedup` (`dedup_key`),
  KEY `idx_ad_event_slot_time` (`slot`, `event_type`, `occurred_at`),
  KEY `idx_ad_event_user_time` (`user_id`, `occurred_at`),
  KEY `idx_ad_event_device_time` (`device_id`, `occurred_at`),
  KEY `idx_ad_event_resource_time` (`resource_id`, `slot`, `occurred_at`),
  KEY `idx_ad_event_visit` (`visit_id`),
  KEY `idx_ad_event_channel_time` (`channel`, `occurred_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='广告曝光与频控事件';

-- 21. 专题合集（首版免费聚合，专题与合集同表按 kind 区分（推荐口径待 TP-01 确认）；不建付费/订单/权益字段，`order.biz_type=topic` 继续保留未启用）
CREATE TABLE IF NOT EXISTS `topic` (
  `topic_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '专题/合集主键',
  `kind` VARCHAR(16) NOT NULL DEFAULT 'topic' COMMENT '类型：topic 专题 / collection 合集（同表，待 TP-01 确认）',
  `title` VARCHAR(120) NOT NULL COMMENT '标题',
  `subtitle` VARCHAR(200) NULL DEFAULT NULL COMMENT '副标题（可选）',
  `summary` VARCHAR(500) NULL DEFAULT NULL COMMENT '简介/摘要（列表卡片展示，纯文本）',
  `description` TEXT NULL COMMENT '详细说明（纯文本，不含 HTML；C 端按纯文本展示）',
  `cover_key` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '封面对象存储 key（COS 私有桶，不存永久 URL；最大 512 字符）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'draft' COMMENT '状态：draft 草稿 / published 已发布 / offline 已下线（发布直接生效，不设独立审核）',
  `mp_visible` TINYINT NOT NULL DEFAULT 1 COMMENT '小程序渠道可见性（小程序渠道可见性口径）：1 可见 / 0 仅小程序隐藏；APP/H5/WEB 不受影响',
  `sort` INT NOT NULL DEFAULT 0 COMMENT '排序值（越大越靠前；同值按 topic_id 倒序）',
  `item_count` INT NOT NULL DEFAULT 0 COMMENT '有效关联内容数（保存 items 时按去重后的条目总数维护；C 端返回按当前端可见内容计算）',
  `published_at` DATETIME NULL DEFAULT NULL COMMENT '首次/最近发布时间（已发布状态维护）',
  `created_by` BIGINT NOT NULL DEFAULT 0 COMMENT '创建管理员 admin_user.admin_id（0 表示系统/历史）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`topic_id`),
  KEY `idx_topic_status_sort` (`status`, `sort`, `topic_id`),
  KEY `idx_topic_kind_status` (`kind`, `status`),
  KEY `idx_topic_published` (`published_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='专题合集（首版免费聚合，同表 kind 区分专题/合集）';

CREATE TABLE IF NOT EXISTS `topic_item` (
  `item_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '关联条目主键',
  `topic_id` BIGINT NOT NULL COMMENT '所属专题 topic.topic_id（逻辑关联，不建外键）',
  `content_type` VARCHAR(16) NOT NULL COMMENT '内容类型：resource 资源 / article 资讯 / weekly 周报（对齐 ContentType；weekly 对应 article.type=weekly）',
  `content_id` BIGINT NOT NULL COMMENT '内容 ID：resource.resource_id 或 article.article_id',
  `sort` INT NOT NULL DEFAULT 0 COMMENT '专题内排序（升序，越小越靠前；同值按 item_id 升序）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`item_id`),
  UNIQUE KEY `uk_topic_item` (`topic_id`, `content_type`, `content_id`),
  KEY `idx_topic_item_topic_sort` (`topic_id`, `sort`, `item_id`),
  KEY `idx_topic_item_content` (`content_type`, `content_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='专题合集关联内容（唯一键 topic_id+content_type+content_id）';

-- 22. 用户行为记录（收藏 / 浏览历史 / 下载记录；仅登录用户写入，不含 IP/UA/设备指纹；收藏与浏览历史带标题快照用于内容下架兜底展示）
CREATE TABLE IF NOT EXISTS `favorite` (
  `favorite_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '收藏主键',
  `user_id` BIGINT NOT NULL COMMENT '用户 user.user_id',
  `content_type` VARCHAR(16) NOT NULL COMMENT '内容类型：resource / article / weekly',
  `content_id` BIGINT NOT NULL COMMENT '内容 ID（resource.resource_id 或 article.article_id）',
  `title_snapshot` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '收藏时标题快照（内容下架/不可见时兜底展示；不存正文/下载地址/外链 URL）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '收藏时间（列表默认倒序）',
  PRIMARY KEY (`favorite_id`),
  UNIQUE KEY `uk_favorite_user_content` (`user_id`, `content_type`, `content_id`),
  KEY `idx_favorite_user_time` (`user_id`, `created_at`),
  KEY `idx_favorite_content` (`content_type`, `content_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户收藏（唯一键 user_id+content_type+content_id，重复收藏幂等）';

CREATE TABLE IF NOT EXISTS `view_history` (
  `history_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '浏览历史主键',
  `user_id` BIGINT NOT NULL COMMENT '用户 user.user_id',
  `content_type` VARCHAR(16) NOT NULL COMMENT '内容类型：resource / article / weekly',
  `content_id` BIGINT NOT NULL COMMENT '内容 ID（resource.resource_id 或 article.article_id）',
  `title_snapshot` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '最近浏览时标题快照（内容下架/不可见时兜底展示）',
  `view_count` INT NOT NULL DEFAULT 1 COMMENT '累计浏览次数（同一用户同一内容重复浏览时 +1 并刷新 viewed_at）',
  `viewed_at` DATETIME NOT NULL COMMENT '最近浏览时间（列表默认倒序；保留期清理依据）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '首次浏览时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`history_id`),
  UNIQUE KEY `uk_view_history_user_content` (`user_id`, `content_type`, `content_id`),
  KEY `idx_view_history_user_time` (`user_id`, `viewed_at`),
  KEY `idx_view_history_viewed` (`viewed_at`),
  KEY `idx_view_history_content` (`content_type`, `content_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户浏览历史（唯一键 user_id+content_type+content_id；保留期待 VH-02 口径确认）';

CREATE TABLE IF NOT EXISTS `download_record` (
  `record_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '下载记录主键',
  `user_id` BIGINT NOT NULL COMMENT '用户 user.user_id（仅登录用户记录；游客下载/外链不写入）',
  `resource_id` BIGINT NOT NULL COMMENT '资源 resource.resource_id',
  `record_type` VARCHAR(16) NOT NULL DEFAULT 'download' COMMENT '记录类型：download 文件签名下载（download-url 签发）/ link 外链跳转（link-url 签发）',
  `asset_id` BIGINT NOT NULL DEFAULT 0 COMMENT '下载资产 resource_asset.asset_id（download 类型记录主文件资产；link 类型为 0）',
  `channel` VARCHAR(8) NOT NULL DEFAULT '' COMMENT '渠道：pc/h5/mp/app/web（同 AttributionChannel）',
  `visit_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '匿名访问标识（逻辑关联 attribution_visit.visit_id，不建外键；可空）',
  `title_snapshot` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '签发时资源标题快照（资源下架/不可见时兜底展示；不存存储定位/外链 URL/提取码）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '记录时间（列表默认倒序）',
  PRIMARY KEY (`record_id`),
  KEY `idx_download_record_user_time` (`user_id`, `created_at`),
  KEY `idx_download_record_user_resource` (`user_id`, `resource_id`, `created_at`),
  KEY `idx_download_record_resource_time` (`resource_id`, `created_at`),
  KEY `idx_download_record_channel_time` (`channel`, `created_at`),
  KEY `idx_download_record_visit` (`visit_id`),
  KEY `idx_download_record_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户下载与外链跳转记录（不存 IP/UA/设备指纹/存储定位/外链 URL）';
