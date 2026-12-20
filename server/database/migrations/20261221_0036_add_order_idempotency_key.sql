-- 星辰微库 G-2 · 下单幂等落库：order 增加 idempotency_key / idempotency_hash 与 (user_id, idempotency_key) 唯一键
-- 依据：全端审查报告 G-2（OrderService 仅靠缓存幂等，并发/缓存失效会重复建单）
-- 约束：幂等（列/索引先查 information_schema 再动态执行，重复执行不生效，不改既有列、不删列）；
--       不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；无 DML 回填；
--       idempotency_key 为 NULL 的历史/普通订单不受唯一键约束（MySQL 唯一索引允许多个 NULL）。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) 删除新增索引：ALTER TABLE `order` DROP INDEX `uk_order_user_idem`;
--   2) 删除新增列：ALTER TABLE `order` DROP COLUMN `idempotency_hash`, DROP COLUMN `idempotency_key`;
--   3) 删除登记：DELETE FROM `schema_migrations` WHERE `version` = '20261221_0036_add_order_idempotency_key';

-- 1. 新增幂等键列 idempotency_key（Idempotency-Key 原文，8-64 字符）
SET @has_order_idem_key_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order' AND COLUMN_NAME = 'idempotency_key'
);
SET @ddl := IF(@has_order_idem_key_col = 0,
  'ALTER TABLE `order` ADD COLUMN `idempotency_key` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL COMMENT ''下单幂等键（Idempotency-Key 原文，8-64，区分大小写）'' AFTER `status`',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. 新增请求哈希列 idempotency_hash（sha256 hex，冲突回读时校验请求体一致性）
SET @has_order_idem_hash_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order' AND COLUMN_NAME = 'idempotency_hash'
);
SET @ddl := IF(@has_order_idem_hash_col = 0,
  'ALTER TABLE `order` ADD COLUMN `idempotency_hash` CHAR(64) NULL DEFAULT NULL COMMENT ''下单幂等请求体 sha256 哈希'' AFTER `idempotency_key`',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. 新增唯一键 uk_order_user_idem(user_id, idempotency_key)
SET @has_order_idem_uk := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order' AND INDEX_NAME = 'uk_order_user_idem'
);
SET @ddl := IF(@has_order_idem_uk = 0,
  'ALTER TABLE `order` ADD UNIQUE KEY `uk_order_user_idem` (`user_id`, `idempotency_key`)',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261221_0036_add_order_idempotency_key', 'add_order_idempotency_key');
