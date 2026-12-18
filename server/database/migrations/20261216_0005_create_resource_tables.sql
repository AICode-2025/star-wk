-- 星辰微库 1A · p1a_resource：分类/标签/通道/归属等资源域辅助表
-- 依据：contracts/admin.yaml 0.2.0-stage1a、D-016（单 resource + 可选 resource_asset + resource_channel + entitlement）、
--       docs/04-架构&技术设计文档/总体架构与数据模型.md §4.5
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不改已冻结的核心 12 表结构；不含 app_id/tenant_id；不含种子数据。
-- 说明：
--   1) CF-01（resource_channel 建表 vs extra.channels+publish_task）尚未拍板，本迁移按已批准 D-016 暂补 resource_channel；
--   2) 契约中分类关系写作 resource_category（与分类主表同名冲突），本迁移采用 resource_category_rel；
--   3) resource_owner 为数据范围 self 提供创建人归属，不改核心 resource 表结构。

-- 1. 资源分类（树形 parent_id；status 1 active / 0 disabled）
CREATE TABLE IF NOT EXISTS `resource_category` (
  `category_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '分类主键',
  `parent_id` BIGINT NOT NULL DEFAULT 0 COMMENT '父分类 ID，0 为顶层',
  `name` VARCHAR(64) NOT NULL COMMENT '分类名称',
  `slug` VARCHAR(64) NULL DEFAULT NULL COMMENT '英文标识（空为 NULL，唯一）',
  `sort` INT NOT NULL DEFAULT 0 COMMENT '排序值（升序）',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 active，0 disabled',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`category_id`),
  UNIQUE KEY `uk_resource_category_slug` (`slug`),
  UNIQUE KEY `uk_resource_category_parent_name` (`parent_id`, `name`),
  KEY `idx_resource_category_parent_sort` (`parent_id`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资源分类';

-- 2. 资源标签（status 1 active / 0 disabled）
CREATE TABLE IF NOT EXISTS `resource_tag` (
  `tag_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '标签主键',
  `name` VARCHAR(64) NOT NULL COMMENT '标签名称',
  `slug` VARCHAR(64) NULL DEFAULT NULL COMMENT '英文标识（空为 NULL，唯一）',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 active，0 disabled',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`tag_id`),
  UNIQUE KEY `uk_resource_tag_name` (`name`),
  UNIQUE KEY `uk_resource_tag_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资源标签';

-- 3. 资源-分类关联（多对多；契约 Resource.category_ids）
CREATE TABLE IF NOT EXISTS `resource_category_rel` (
  `resource_id` BIGINT NOT NULL COMMENT '资源 ID',
  `category_id` BIGINT NOT NULL COMMENT '分类 ID',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`resource_id`, `category_id`),
  KEY `idx_rcr_category` (`category_id`),
  CONSTRAINT `fk_resource_category_rel_resource` FOREIGN KEY (`resource_id`) REFERENCES `resource` (`resource_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_resource_category_rel_category` FOREIGN KEY (`category_id`) REFERENCES `resource_category` (`category_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资源分类关联';

-- 4. 资源-标签关联（多对多；契约 Resource.tag_ids / resource_tag_rel）
CREATE TABLE IF NOT EXISTS `resource_tag_rel` (
  `resource_id` BIGINT NOT NULL COMMENT '资源 ID',
  `tag_id` BIGINT NOT NULL COMMENT '标签 ID',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`resource_id`, `tag_id`),
  KEY `idx_rtr_tag` (`tag_id`),
  CONSTRAINT `fk_resource_tag_rel_resource` FOREIGN KEY (`resource_id`) REFERENCES `resource` (`resource_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_resource_tag_rel_tag` FOREIGN KEY (`tag_id`) REFERENCES `resource_tag` (`tag_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资源标签关联';

-- 5. 资源通道（按 D-016 暂建；CF-01 未拍板；通道可见性同时镜像 resource.extra.channels）
CREATE TABLE IF NOT EXISTS `resource_channel` (
  `channel_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '通道记录主键',
  `resource_id` BIGINT NOT NULL COMMENT '资源 ID',
  `channel` VARCHAR(32) NOT NULL COMMENT '发布通道：h5/mp-weixin/app',
  `platform` VARCHAR(32) NOT NULL COMMENT '目标平台：h5/mp-weixin/android/ios/harmony',
  `is_visible` TINYINT NOT NULL DEFAULT 1 COMMENT '是否可见：1 是，0 否（下架置 0）',
  `sort` INT NOT NULL DEFAULT 0 COMMENT '排序',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`channel_id`),
  UNIQUE KEY `uk_resource_channel_platform` (`resource_id`, `channel`, `platform`),
  KEY `idx_resource_channel_channel_platform` (`channel`, `platform`),
  CONSTRAINT `fk_resource_channel_resource` FOREIGN KEY (`resource_id`) REFERENCES `resource` (`resource_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资源通道（按 D-016，CF-01 暂缓拍板）';

-- 6. 资源创建人归属（数据范围 self 过滤依据；不改核心 resource 表）
CREATE TABLE IF NOT EXISTS `resource_owner` (
  `resource_id` BIGINT NOT NULL COMMENT '资源 ID',
  `created_by` BIGINT NOT NULL DEFAULT 0 COMMENT '创建人 admin_user.admin_id',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`resource_id`),
  KEY `idx_resource_owner_created_by` (`created_by`),
  CONSTRAINT `fk_resource_owner_resource` FOREIGN KEY (`resource_id`) REFERENCES `resource` (`resource_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资源创建人归属';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261216_0005_create_resource_tables', 'create_resource_tables');
