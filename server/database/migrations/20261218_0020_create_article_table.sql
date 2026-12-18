-- D-024 资讯独立建模：新增 article 表（资讯文章 type=article / 周报 type=weekly）。
-- 依据：contracts/db/core-12.sql 第 13 节；contracts/admin.yaml 1.0.0-stage3；openapi.yaml 1.7.0-stage3。
-- 幂等：CREATE TABLE IF NOT EXISTS + INSERT IGNORE 登记 schema_migrations；不执行 DROP/TRUNCATE/DELETE。

CREATE TABLE IF NOT EXISTS `article` (
  `article_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '文章/周报主键',
  `type` VARCHAR(16) NOT NULL DEFAULT 'article' COMMENT '类型：article 资讯文章，weekly 周报',
  `issue_no` VARCHAR(32) NULL DEFAULT NULL COMMENT '周报期号（type=weekly 必填，如 2026-W51；type=article 为 NULL）',
  `period_start` DATE NULL DEFAULT NULL COMMENT '周报覆盖周期开始日期（type=weekly）',
  `period_end` DATE NULL DEFAULT NULL COMMENT '周报覆盖周期结束日期（type=weekly）',
  `title` VARCHAR(255) NOT NULL COMMENT '标题',
  `summary` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '摘要',
  `cover_key` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '封面对象存储 key（COS 私有桶）',
  `tags` JSON NULL COMMENT '标签数组（字符串数组）',
  `content_md` MEDIUMTEXT NOT NULL COMMENT 'Markdown 正文',
  `content_html` MEDIUMTEXT NULL COMMENT '服务端由 content_md 渲染的 HTML（C 端详情输出）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'draft' COMMENT '状态：draft 草稿，published 已发布，offline 已下线（D-022 不设独立审核步骤）',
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
  KEY `idx_updated_at` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资讯文章与周报';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0020_create_article_table', 'create_article_table');
