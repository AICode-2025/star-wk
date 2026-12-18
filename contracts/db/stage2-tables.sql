-- 星辰微库 · 导入与报表相关表结构设计（设计稿）
-- 说明：本文件为结构设计说明，不参与建库；结构与 `server/database/migrations/` 不一致时，以 migrations 为唯一真源。
-- 约束：MySQL 8 / InnoDB / utf8mb4；幂等可重复执行；不含 app_id/tenant_id；金额 decimal(10,2)（本文件新增表无金额列）；不含种子数据。
-- 状态：结构设计稿，实际以 `server/database/migrations/` 为准。
-- 去重口径：
--   1) 导入任务/子项、外链巡检任务/子项、得到大脑导入任务/子项均复用既有 job/job_item（不新建 import_batch/import_item/link_check 表）；
--   2) 外链巡检结果写 resource.extra，白名单写 setting.key=link_domain_whitelist，签名跳转无状态不建表；
--   3) H5 微信登录复用 user/user_auth（platform='h5'），支付宝/H5 支付复用 order/payment_record/payment_config；
--   4) 仅新增 2 张必要表：knowledge_item（33，得到大脑笔记素材）、stat_daily（34，报表日汇总）；
--   5) 不改核心 12 表列结构；仅在 resource 上新增 FULLTEXT 索引（搜索口径，待 P2-17 评审）；job/job_item 扩展见 P2-19 待决。

-- ============================================================================
-- 一、新增表（33–34）
-- ============================================================================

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

-- ============================================================================
-- 二、既有表扩展（仅 job/job_item，支持非资源子项；不新增表）
-- ============================================================================
-- 背景：job_item 原唯一键 (job_id, resource_id) 只能表达资源目标；资源导入（行/压缩包条目）、
-- 得到大脑笔记（note_id 字符串）需要通用目标键。统一改为 (job_id, target_type, target_key)，
-- 既有行回填 target_type='resource'、target_key=CAST(resource_id AS CHAR)；
-- resource_id 对非资源目标写 0，接口输出为 null。原唯一索引条件删除前先完成回填。
-- 待 P2-19 评审：如不批准改 job_item，则退回新建 import_item 表（不推荐）。

-- 1) 增加 target_type / target_key 列（幂等：information_schema 判断）
SET @has_target_type := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND COLUMN_NAME = 'target_type'
);
SET @ddl := IF(@has_target_type = 0,
  'ALTER TABLE `job_item` ADD COLUMN `target_type` VARCHAR(24) NOT NULL DEFAULT ''resource'' COMMENT ''目标类型：resource/biji_note（新增类型须同步契约）'' AFTER `job_id`, ADD COLUMN `target_key` VARCHAR(128) NOT NULL DEFAULT '''' COMMENT ''目标键：resource:<id> / row:<n> / zip:<hash> / note:<note_id>'' AFTER `target_type`',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2) 回填既有子项（批量改价）：target_type=resource，target_key=CAST(resource_id AS CHAR)
UPDATE `job_item`
SET `target_type` = 'resource',
    `target_key` = CAST(`resource_id` AS CHAR)
WHERE (`target_key` = '' OR `target_key` IS NULL)
  AND `target_type` = 'resource';

-- 3) 非资源目标 resource_id 写 0；调整默认值（幂等）
ALTER TABLE `job_item`
  MODIFY COLUMN `resource_id` BIGINT NOT NULL DEFAULT 0 COMMENT '目标资源 ID；非资源目标（得到大脑笔记/导入行）为 0，接口输出 null';

-- 4) 切换唯一键：先删旧唯一索引（幂等），再建新唯一索引（幂等）
SET @has_old_uk := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND INDEX_NAME = 'uk_job_item_job_resource'
);
SET @ddl := IF(@has_old_uk > 0,
  'ALTER TABLE `job_item` DROP INDEX `uk_job_item_job_resource`',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_new_uk := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND INDEX_NAME = 'uk_job_item_target'
);
SET @ddl := IF(@has_new_uk = 0,
  'ALTER TABLE `job_item` ADD UNIQUE KEY `uk_job_item_target` (`job_id`, `target_type`, `target_key`)',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5) 子项状态/汇总状态枚举扩展（pending/running/skipped/cancelled）仅扩展 VARCHAR 值域，无需改列；
--    job.params 承载 source/upload_id/dry_run/dedupe_policy/cursor/limit/scope 等任务参数快照（JSON）。

-- ============================================================================
-- 二之一、payment_config 支付宝公钥掩码字段（多 provider；幂等）
-- ============================================================================
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_config' AND COLUMN_NAME = 'alipay_public_key_masked'
);
SET @ddl := IF(@has_col = 0,
  'ALTER TABLE `payment_config` ADD COLUMN `alipay_public_key_masked` VARCHAR(64) NOT NULL DEFAULT '''' COMMENT ''支付宝公钥掩码（支付宝场景；绝不回显明文）'' AFTER `cert_masked`',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_config' AND COLUMN_NAME = 'has_alipay_public_key'
);
SET @ddl := IF(@has_col = 0,
  'ALTER TABLE `payment_config` ADD COLUMN `has_alipay_public_key` TINYINT NOT NULL DEFAULT 0 COMMENT ''是否已配置支付宝公钥：1 是 0 否（支付宝场景）'' AFTER `has_cert`',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 三、search 全文索引（仅新增索引，不改核心 12 表列；待 P2-17 评审）
-- ============================================================================
-- GET /api/search 全文检索口径：MySQL 8 FULLTEXT WITH PARSER ngram 覆盖 title/subtitle/summary；
-- 1 字符关键词服务端回落 LIKE；不引入外部引擎。索引待评审通过后随迁移执行。
SET @has_ft_index := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resource' AND INDEX_NAME = 'ft_resource_search'
);
SET @ddl := IF(@has_ft_index = 0,
  'ALTER TABLE `resource` ADD FULLTEXT INDEX `ft_resource_search` (`title`, `subtitle`, `summary`) WITH PARSER ngram',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 四、复用既有表字段语义（无 DDL）
-- ============================================================================
-- user_auth：platform='h5'，openid=公众号网页授权 openid，unionid 优先打通；不建 user_wechat。
-- order：不改列；biz_type 仍为 resource/vip；状态机沿用 created/paid/fulfilled/closed/refunding/refunded。
-- payment_record：provider 扩展 alipay；transaction_id 唯一（微信 transaction_id / 支付宝 trade_no）。
-- payment_config：provider 扩展 alipay；scene 扩展 h5_weixin_jsapi/h5_weixin_mweb/h5_alipay_wap；
--   新增 alipay_public_key_masked/has_alipay_public_key 见二之一幂等 ALTER；密钥/公钥内容仍只写 Vault。
-- resource.extra：link_url/link_code/link_expire_at/link_status/valid/expired/removed +
--   last_checked_at/last_http_status/fail_count/last_error（巡检结果，无 DDL）。
-- setting：link_domain_whitelist（已有）、import_backlog_threshold（默认 500）、link_check_batch_size（默认 200）等种子/配置。
-- job：job_type 扩展 resource_import/biji_import/link_check/pay_reconcile_daily/stat_daily_rollup（无 DDL）。
