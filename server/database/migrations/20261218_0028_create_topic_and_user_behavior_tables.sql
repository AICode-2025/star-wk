-- 星辰微库 D-035 · 专题合集与用户行为记录表（纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：contracts/db/core-12.sql 第 21/22 节、contracts/admin.yaml 1.9.0-stage3、openapi.yaml 1.13.0-stage3、
--       docs/02-进度&过程管理文档/ADR-D-035-专题合集与用户行为记录.md
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含 DML 回填、不建外键；不改既有表结构；仅登录用户写入行为记录，不存 IP/UA/设备指纹/存储定位/外链 URL。

-- 21. 专题合集
CREATE TABLE IF NOT EXISTS `topic` (
  `topic_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '专题/合集主键',
  `kind` VARCHAR(16) NOT NULL DEFAULT 'topic' COMMENT '类型：topic 专题 / collection 合集（同表，待 TP-01 确认）',
  `title` VARCHAR(120) NOT NULL COMMENT '标题',
  `subtitle` VARCHAR(200) NULL DEFAULT NULL COMMENT '副标题（可选）',
  `summary` VARCHAR(500) NULL DEFAULT NULL COMMENT '简介/摘要（列表卡片展示，纯文本）',
  `description` TEXT NULL COMMENT '详细说明（纯文本，不含 HTML；C 端按纯文本展示）',
  `cover_key` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '封面对象存储 key（COS 私有桶，不存永久 URL）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'draft' COMMENT '状态：draft 草稿 / published 已发布 / offline 已下线（发布直接生效，不设独立审核，D-022）',
  `mp_visible` TINYINT NOT NULL DEFAULT 1 COMMENT '小程序渠道可见性（D-026 口径）：1 可见 / 0 仅小程序隐藏；APP/H5/WEB 不受影响',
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='专题合集（D-035；首版免费聚合，同表 kind 区分专题/合集）';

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='专题合集关联内容（D-035；唯一键 topic_id+content_type+content_id）';

-- 22. 用户行为记录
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户收藏（D-035；唯一键 user_id+content_type+content_id，重复收藏幂等）';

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户浏览历史（D-035；唯一键 user_id+content_type+content_id；保留期待 VH-02 口径确认）';

CREATE TABLE IF NOT EXISTS `download_record` (
  `record_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '下载记录主键',
  `user_id` BIGINT NOT NULL COMMENT '用户 user.user_id（仅登录用户记录；游客下载/外链不写入）',
  `resource_id` BIGINT NOT NULL COMMENT '资源 resource.resource_id',
  `record_type` VARCHAR(16) NOT NULL DEFAULT 'download' COMMENT '记录类型：download 文件签名下载（download-url 签发）/ link 外链跳转（link-url 签发）',
  `asset_id` BIGINT NOT NULL DEFAULT 0 COMMENT '下载资产 resource_asset.asset_id（download 类型记录主文件资产；link 类型为 0）',
  `channel` VARCHAR(8) NOT NULL DEFAULT '' COMMENT '渠道：pc/h5/mp/app/web（同 D-032 AttributionChannel）',
  `visit_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'D-032 匿名访问标识（逻辑关联 attribution_visit.visit_id，不建外键；可空）',
  `title_snapshot` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '签发时资源标题快照（资源下架/不可见时兜底展示；不存存储定位/外链 URL/提取码）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '记录时间（列表默认倒序）',
  PRIMARY KEY (`record_id`),
  KEY `idx_download_record_user_time` (`user_id`, `created_at`),
  KEY `idx_download_record_user_resource` (`user_id`, `resource_id`, `created_at`),
  KEY `idx_download_record_resource_time` (`resource_id`, `created_at`),
  KEY `idx_download_record_channel_time` (`channel`, `created_at`),
  KEY `idx_download_record_visit` (`visit_id`),
  KEY `idx_download_record_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户下载与外链跳转记录（D-035；不存 IP/UA/设备指纹/存储定位/外链 URL）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0028_create_topic_and_user_behavior_tables', 'create_topic_and_user_behavior_tables');
