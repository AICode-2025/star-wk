-- 星辰微库 阶段 2 · p2_report：stat_daily（34）与 knowledge_item（33，概览 biji 统计依赖）
-- 依据：contracts/db/stage2-tables.sql、docs/04-架构&技术设计文档/阶段2数据模型与状态机.md §3
-- 约束：MySQL 8 / InnoDB / utf8mb4；幂等（CREATE TABLE IF NOT EXISTS）；不含 app_id/tenant_id；金额类指标存整数分；不含种子数据。

-- 33. 得到大脑只读导入笔记素材（只读素材，不写回得到大脑；note_id 用字符串）
CREATE TABLE IF NOT EXISTS `knowledge_item` (
  `knowledge_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '素材主键',
  `note_id` VARCHAR(128) NOT NULL COMMENT '得到大脑笔记 ID（字符串，避免大整数精度丢失）',
  `knowledge_base_id` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '知识库 ID（字符串）',
  `directory_id` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '目录 ID（字符串）',
  `title` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '笔记标题',
  `summary` TEXT NULL COMMENT '笔记摘要',
  `content_text` MEDIUMTEXT NULL COMMENT '笔记正文/文本（只读素材；不含鉴权头/凭据）',
  `content_hash` CHAR(64) NOT NULL DEFAULT '' COMMENT '笔记内容 SHA-256，用于增量去重',
  `tags` JSON NULL COMMENT '标签名称数组（字符串数组）',
  `source` VARCHAR(16) NOT NULL DEFAULT 'biji' COMMENT '来源固定 biji（得到大脑；只读导入）',
  `source_url` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '来源链接（只读记录，可为空串）',
  `raw_payload` JSON NULL COMMENT '上游原始字段快照（脱敏，不含凭据/鉴权头；仅服务端排障与字段补齐）',
  `note_updated_at` DATETIME NULL DEFAULT NULL COMMENT '上游笔记更新时间',
  `fetched_at` DATETIME NULL DEFAULT NULL COMMENT '最近成功拉取时间',
  `status` VARCHAR(16) NOT NULL DEFAULT 'active' COMMENT '状态：active/archived（不物理删除；不回写得到大脑）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`knowledge_id`),
  UNIQUE KEY `uk_knowledge_item_note_id` (`note_id`),
  KEY `idx_knowledge_item_kb_updated` (`knowledge_base_id`, `note_updated_at`),
  KEY `idx_knowledge_item_fetched_at` (`fetched_at`),
  KEY `idx_knowledge_item_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='得到大脑只读导入笔记素材';

-- 34. 报表日汇总（stat_daily_rollup 任务按 Asia/Shanghai 自然日 upsert；金额类指标存整数分）
CREATE TABLE IF NOT EXISTS `stat_daily` (
  `stat_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '汇总主键',
  `stat_date` DATE NOT NULL COMMENT '统计日期（Asia/Shanghai 自然日）',
  `metric` VARCHAR(64) NOT NULL COMMENT '指标键：resources_created/resources_published/orders_paid_count/orders_paid_amount_cents/memberships_activated/imports_succeeded/imports_failed/links_invalid/users_new 等',
  `dimension` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '维度名（默认空串表示全局；如 provider/type）',
  `dimension_key` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '维度值（默认空串；如 wechat/alipay/resource_csv）',
  `value` BIGINT NOT NULL DEFAULT 0 COMMENT '指标值（计数或整数分金额）',
  `extra` JSON NULL COMMENT '扩展信息（口径版本/说明，脱敏）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`stat_id`),
  UNIQUE KEY `uk_stat_daily` (`stat_date`, `metric`, `dimension`, `dimension_key`),
  KEY `idx_stat_daily_metric_date` (`metric`, `stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='报表日汇总';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261217_0011_create_stage2_report_tables', 'create_stage2_report_tables');
