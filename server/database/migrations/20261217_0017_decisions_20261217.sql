-- 2026-12-17 全量问卷决策落地（仅 server/）
-- P0-10：vip_plan 周期模型 duration_value + duration_unit + is_lifetime（保留 duration_days 作契约兼容列）；
--        终身计划（is_lifetime=1）周期列可为 NULL；补齐字段存在性检查、兼容回填与 CHECK 约束。
--        price_cents 为接口整数分字段，库表仍为 decimal(10,2) 列 price，不新增 price_cents 列。
-- P1B-17：payment_record.status 默认 pending，仅表达支付尝试结果（pending/success/failed/closed），退款由 order/refund_record 表达
-- 幂等：ADD COLUMN / ADD CONSTRAINT 通过 information_schema 判断后动态执行；MODIFY/UPDATE 可重复执行。

SET @has_vip_duration_value := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND COLUMN_NAME = 'duration_value');
SET @sql_add_duration_value := IF(@has_vip_duration_value = 0, 'ALTER TABLE `vip_plan` ADD COLUMN `duration_value` INT NULL DEFAULT NULL COMMENT ''周期数值（配合 duration_unit；终身计划为 NULL）'' AFTER `price`', 'SELECT 1');
PREPARE stmt_add_duration_value FROM @sql_add_duration_value;
EXECUTE stmt_add_duration_value;
DEALLOCATE PREPARE stmt_add_duration_value;

SET @has_vip_duration_unit := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND COLUMN_NAME = 'duration_unit');
SET @sql_add_duration_unit := IF(@has_vip_duration_unit = 0, 'ALTER TABLE `vip_plan` ADD COLUMN `duration_unit` VARCHAR(16) NULL DEFAULT NULL COMMENT ''周期单位：day/week/month/year；终身计划为 NULL'' AFTER `duration_value`', 'SELECT 1');
PREPARE stmt_add_duration_unit FROM @sql_add_duration_unit;
EXECUTE stmt_add_duration_unit;
DEALLOCATE PREPARE stmt_add_duration_unit;

SET @has_vip_is_lifetime := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND COLUMN_NAME = 'is_lifetime');
SET @sql_add_is_lifetime := IF(@has_vip_is_lifetime = 0, 'ALTER TABLE `vip_plan` ADD COLUMN `is_lifetime` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''是否终身会员：0 否 1 是'' AFTER `duration_unit`', 'SELECT 1');
PREPARE stmt_add_is_lifetime FROM @sql_add_is_lifetime;
EXECUTE stmt_add_is_lifetime;
DEALLOCATE PREPARE stmt_add_is_lifetime;

-- 兼容旧数据：duration_value 缺失时由 duration_days 回填（按 day 解释）
UPDATE `vip_plan`
SET `duration_value` = `duration_days`, `duration_unit` = 'day'
WHERE `is_lifetime` = 0
  AND `duration_value` IS NULL
  AND `duration_days` IS NOT NULL
  AND `duration_days` > 0;

UPDATE `vip_plan`
SET `duration_value` = `duration_days`, `duration_unit` = 'day'
WHERE `is_lifetime` = 0
  AND `duration_value` = 0
  AND `duration_days` IS NOT NULL
  AND `duration_days` > 0;

-- 统一周期列定义：非终身仍保持正整数约束由应用与 CHECK 保障；终身周期允许 NULL
SET @has_vip_duration_days := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND COLUMN_NAME = 'duration_days');
SET @sql_modify_duration := IF(@has_vip_duration_days > 0,
  'ALTER TABLE `vip_plan` MODIFY COLUMN `duration_days` INT NULL DEFAULT NULL COMMENT ''有效周期（天，兼容列；终身计划为 NULL）'', MODIFY COLUMN `duration_value` INT NULL DEFAULT NULL COMMENT ''周期数值（配合 duration_unit；终身计划为 NULL）'', MODIFY COLUMN `duration_unit` VARCHAR(16) NULL DEFAULT NULL COMMENT ''周期单位：day/week/month/year；终身计划为 NULL''',
  'SELECT 1');
PREPARE stmt_modify_duration FROM @sql_modify_duration;
EXECUTE stmt_modify_duration;
DEALLOCATE PREPARE stmt_modify_duration;

UPDATE `vip_plan`
SET `duration_value` = NULL, `duration_unit` = NULL, `duration_days` = NULL
WHERE `is_lifetime` = 1
  AND (`duration_value` IS NOT NULL OR `duration_unit` IS NOT NULL OR `duration_days` IS NOT NULL);

-- CHECK 约束补齐（幂等：已存在则跳过）
SET @has_chk_is_lifetime := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND CONSTRAINT_NAME = 'chk_vip_plan_is_lifetime');
SET @sql_chk_is_lifetime := IF(@has_chk_is_lifetime = 0, 'ALTER TABLE `vip_plan` ADD CONSTRAINT `chk_vip_plan_is_lifetime` CHECK (`is_lifetime` IN (0, 1))', 'SELECT 1');
PREPARE stmt_chk_is_lifetime FROM @sql_chk_is_lifetime;
EXECUTE stmt_chk_is_lifetime;
DEALLOCATE PREPARE stmt_chk_is_lifetime;

SET @has_chk_duration_unit := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND CONSTRAINT_NAME = 'chk_vip_plan_duration_unit');
SET @sql_chk_duration_unit := IF(@has_chk_duration_unit = 0, 'ALTER TABLE `vip_plan` ADD CONSTRAINT `chk_vip_plan_duration_unit` CHECK (`duration_unit` IS NULL OR `duration_unit` IN (''day'', ''week'', ''month'', ''year''))', 'SELECT 1');
PREPARE stmt_chk_duration_unit FROM @sql_chk_duration_unit;
EXECUTE stmt_chk_duration_unit;
DEALLOCATE PREPARE stmt_chk_duration_unit;

SET @has_chk_duration_value := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND CONSTRAINT_NAME = 'chk_vip_plan_duration_value');
SET @sql_chk_duration_value := IF(@has_chk_duration_value = 0, 'ALTER TABLE `vip_plan` ADD CONSTRAINT `chk_vip_plan_duration_value` CHECK (`duration_value` IS NULL OR `duration_value` >= 0)', 'SELECT 1');
PREPARE stmt_chk_duration_value FROM @sql_chk_duration_value;
EXECUTE stmt_chk_duration_value;
DEALLOCATE PREPARE stmt_chk_duration_value;

SET @has_chk_duration_days := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND CONSTRAINT_NAME = 'chk_vip_plan_duration_days');
SET @sql_chk_duration_days := IF(@has_chk_duration_days = 0, 'ALTER TABLE `vip_plan` ADD CONSTRAINT `chk_vip_plan_duration_days` CHECK (`duration_days` IS NULL OR `duration_days` > 0)', 'SELECT 1');
PREPARE stmt_chk_duration_days FROM @sql_chk_duration_days;
EXECUTE stmt_chk_duration_days;
DEALLOCATE PREPARE stmt_chk_duration_days;

SET @has_chk_price := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND CONSTRAINT_NAME = 'chk_vip_plan_price');
SET @sql_chk_price := IF(@has_chk_price = 0, 'ALTER TABLE `vip_plan` ADD CONSTRAINT `chk_vip_plan_price` CHECK (`price` >= 0)', 'SELECT 1');
PREPARE stmt_chk_price FROM @sql_chk_price;
EXECUTE stmt_chk_price;
DEALLOCATE PREPARE stmt_chk_price;

ALTER TABLE `payment_record`
  MODIFY COLUMN `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '支付尝试结果：pending/success/failed/closed；退款由订单与 refund_record 表达，不双写本表状态';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261217_0017_decisions_20261217', 'decisions_20261217');
