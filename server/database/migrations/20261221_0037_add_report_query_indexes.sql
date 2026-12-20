-- 星辰微库 G-7 · 报表查询索引：order(created_at) 与 payment_record(status, paid_at)
-- 依据：全端审查报告 G-7（ReportService 概览按 created_at 聚合订单、趋势按 status+paid_at 聚合支付）
-- 约束：幂等（索引先查 information_schema.STATISTICS 再动态执行，重复执行不生效，不改既有列）；
--       不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；无 DML 回填。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) 删除新增索引：ALTER TABLE `order` DROP INDEX `idx_order_created_at`;
--      ALTER TABLE `payment_record` DROP INDEX `idx_payment_status_paid_at`;
--   2) 删除登记：DELETE FROM `schema_migrations` WHERE `version` = '20261221_0037_add_report_query_indexes';

-- 1. 订单按创建时间范围聚合索引
SET @has_order_created_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order' AND INDEX_NAME = 'idx_order_created_at'
);
SET @ddl := IF(@has_order_created_idx = 0,
  'ALTER TABLE `order` ADD KEY `idx_order_created_at` (`created_at`)',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. 支付成功记录按支付时间范围聚合索引
SET @has_payment_status_paid_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_record' AND INDEX_NAME = 'idx_payment_status_paid_at'
);
SET @ddl := IF(@has_payment_status_paid_idx = 0,
  'ALTER TABLE `payment_record` ADD KEY `idx_payment_status_paid_at` (`status`, `paid_at`)',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261221_0037_add_report_query_indexes', 'add_report_query_indexes');
