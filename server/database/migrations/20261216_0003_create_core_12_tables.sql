-- 核心 12 张表迁移（生成自 contracts/db/core-12.sql，幂等）
-- 执行入口：php think db:migrate；核心表清单以契约文件为准，勿在本文件手改字段。

-- 星辰微库新项目 · 核心 12 张表 DDL
-- 依据：docs/01-项目规划文档/星辰微库新项目规划.md §6、§9
--       docs/04-架构&技术设计文档/总体架构与数据模型.md §4
--       docs/05-开发文档/开发规范与接口约定.md §2.4、§2.5、§9
--       docs/02-进度&过程管理文档/决策台账.md D-015、D-016
-- 约束：MySQL 8 / InnoDB / utf8mb4；金额 decimal(10,2)；时间 datetime；不含多应用/租户列；不含种子数据。
-- 说明：表间关系见 docs/04-架构&技术设计文档/ERD-核心12表.md；字段级说明见 数据字典-核心12表.md。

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
  `version` INT NOT NULL DEFAULT 1 COMMENT '版本号',
  `version_of` BIGINT NULL DEFAULT NULL COMMENT '前一版本资源 ID',
  `is_paid` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否付费：0 否 1 是',
  `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '资源价格',
  `access_mode` VARCHAR(24) NOT NULL COMMENT '访问模式：free/membership/single_purchase/both',
  `status` VARCHAR(24) NOT NULL DEFAULT 'draft' COMMENT '状态：draft/pending_review/published/offline/takedown_pending/takedown/blocked',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`resource_id`),
  KEY `idx_type_status` (`type`, `status`),
  KEY `idx_storage_kind` (`storage_kind`),
  KEY `idx_updated_at` (`updated_at`),
  KEY `idx_license_expire` (`license_status`, `license_expire_at`),
  KEY `idx_checksum_sha256` (`checksum_sha256`)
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
  `duration_days` INT NOT NULL COMMENT '有效周期（天）',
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
  `status` VARCHAR(16) NOT NULL COMMENT '支付记录状态；值域待支付契约冻结',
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

-- 9. 系统配置（会员设置多键 membership_discount_percent 等，变更写版本与审计；默认值含种子数据）
CREATE TABLE IF NOT EXISTS `setting` (
  `key` VARCHAR(64) NOT NULL COMMENT '配置键，如 membership_discount_percent',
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

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261216_0003_create_core_12_tables', 'create_core_12_tables');
