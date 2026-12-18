-- 星辰微库 阶段 2 · 管理端支付配置：payment_config 支付宝公钥掩码字段
-- 依据：contracts/db/stage2-tables.sql 二之一（幂等 ALTER）
-- 约束：幂等可重复执行；不含 app_id/tenant_id；不删表不删列；迁移前备份。
-- 待决：P1B-27（Vault 接入）/ P2-14（支付宝凭据接入）。

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_config' AND COLUMN_NAME = 'alipay_public_key_masked'
);
SET @ddl := IF(@has_col = 0,
  'ALTER TABLE `payment_config` ADD COLUMN `alipay_public_key_masked` VARCHAR(64) NOT NULL DEFAULT '''' COMMENT ''支付宝公钥掩码（阶段 2 支付宝场景；绝不回显明文）'' AFTER `cert_masked`',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_config' AND COLUMN_NAME = 'has_alipay_public_key'
);
SET @ddl := IF(@has_col = 0,
  'ALTER TABLE `payment_config` ADD COLUMN `has_alipay_public_key` TINYINT NOT NULL DEFAULT 0 COMMENT ''是否已配置支付宝公钥：1 是 0 否（阶段 2 支付宝场景）'' AFTER `has_cert`',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261217_0013_add_payment_config_alipay_columns', 'add_payment_config_alipay_columns');
