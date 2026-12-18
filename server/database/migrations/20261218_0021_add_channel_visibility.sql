-- 星辰微库 D-026 · 按分类/标签配置小程序渠道可见性（纯 DDL + 迁移登记；不含业务数据回填）
-- 依据：contracts/db/core-12.sql 第 13/14 节、contracts/admin.yaml 1.1.0-stage3、openapi.yaml 1.8.0-stage3、
--       docs/02-进度&过程管理文档/ADR-D-026-小程序渠道可见性.md
-- 约束：幂等（列/索引先查 information_schema 再动态执行，表用 CREATE TABLE IF NOT EXISTS）；
--       不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；默认 mp_visible=1，迁移不改变现有内容在小程序的可见性。

-- 1. 资源分类：新增小程序可见开关（默认 1 可见）
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resource_category' AND COLUMN_NAME = 'mp_visible'
);
SET @ddl := IF(@has_col = 0,
  'ALTER TABLE `resource_category` ADD COLUMN `mp_visible` TINYINT NOT NULL DEFAULT 1 COMMENT ''小程序是否可见：1 可见，0 不可见（D-026，默认可见）'' AFTER `status`',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resource_category' AND INDEX_NAME = 'idx_resource_category_mp_visible'
);
SET @ddl := IF(@has_idx = 0,
  'ALTER TABLE `resource_category` ADD KEY `idx_resource_category_mp_visible` (`mp_visible`)',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. 资源标签：新增小程序可见开关（默认 1 可见）
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resource_tag' AND COLUMN_NAME = 'mp_visible'
);
SET @ddl := IF(@has_col = 0,
  'ALTER TABLE `resource_tag` ADD COLUMN `mp_visible` TINYINT NOT NULL DEFAULT 1 COMMENT ''小程序是否可见：1 可见，0 不可见（D-026，默认可见）'' AFTER `status`',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resource_tag' AND INDEX_NAME = 'idx_resource_tag_mp_visible'
);
SET @ddl := IF(@has_idx = 0,
  'ALTER TABLE `resource_tag` ADD KEY `idx_resource_tag_mp_visible` (`mp_visible`)',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. 资讯分类/栏目表（配置单元：单级扁平分类，无 parent_id）
CREATE TABLE IF NOT EXISTS `article_category` (
  `category_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '资讯分类/栏目主键',
  `name` VARCHAR(64) NOT NULL COMMENT '分类/栏目名称（全局唯一）',
  `slug` VARCHAR(64) NULL DEFAULT NULL COMMENT '英文标识（空为 NULL，唯一）',
  `sort` INT NOT NULL DEFAULT 0 COMMENT '排序值（升序）',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 active，0 disabled',
  `mp_visible` TINYINT NOT NULL DEFAULT 1 COMMENT '小程序是否可见：1 可见，0 不可见（D-026，默认可见）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`category_id`),
  UNIQUE KEY `uk_article_category_name` (`name`),
  UNIQUE KEY `uk_article_category_slug` (`slug`),
  KEY `idx_article_category_status_sort` (`status`, `sort`),
  KEY `idx_article_category_mp_visible` (`mp_visible`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资讯分类/栏目（D-026）';

-- 4. 资讯标签词典表（不建关联表：按名称匹配 article.tags JSON 数组，不改变既有 JSON 存储）
CREATE TABLE IF NOT EXISTS `article_tag` (
  `tag_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '资讯标签主键',
  `name` VARCHAR(32) NOT NULL COMMENT '标签名称（全局唯一；与 article.tags JSON 元素按名称精确匹配）',
  `slug` VARCHAR(64) NULL DEFAULT NULL COMMENT '英文标识（空为 NULL，唯一）',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 active，0 disabled',
  `mp_visible` TINYINT NOT NULL DEFAULT 1 COMMENT '小程序是否可见：1 可见，0 不可见（D-026，默认可见）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`tag_id`),
  UNIQUE KEY `uk_article_tag_name` (`name`),
  UNIQUE KEY `uk_article_tag_slug` (`slug`),
  KEY `idx_article_tag_mp_visible` (`mp_visible`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资讯标签（D-026）';

-- 5. 资讯/周报：新增所属分类字段（单分类；NULL 表示未归类，默认继承为各渠道可见）
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'article' AND COLUMN_NAME = 'category_id'
);
SET @ddl := IF(@has_col = 0,
  'ALTER TABLE `article` ADD COLUMN `category_id` BIGINT NULL DEFAULT NULL COMMENT ''所属资讯分类/栏目 ID（逻辑引用 article_category.category_id；NULL 表示未归类，D-026）'' AFTER `type`',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'article' AND INDEX_NAME = 'idx_article_category_status'
);
SET @ddl := IF(@has_idx = 0,
  'ALTER TABLE `article` ADD KEY `idx_article_category_status` (`category_id`, `type`, `status`)',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0021_add_channel_visibility', 'add_channel_visibility');
