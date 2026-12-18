-- 星辰微库 D-028 · WEB SEO/GEO 档案（纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：contracts/db/core-12.sql 第 16 节、contracts/admin.yaml 1.3.0-stage3、openapi.yaml 1.10.0-stage3、
--       docs/02-进度&过程管理文档/ADR-D-028-WEB-SEO-GEO发布出口.md
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含 DML 回填（SEO 字段由服务端保存/发布时自动生成）。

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='WEB SEO/GEO 档案（D-028）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0023_create_content_seo', 'create_content_seo');
