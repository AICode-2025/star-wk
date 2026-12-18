-- 2026-12-17 全量问卷决策落地（仅 server/）
-- P0-10：vip_plan 周期模型 duration_value + duration_unit + is_lifetime（保留 duration_days 作契约兼容列）
-- P1B-17：payment_record.status 默认 pending，仅表达支付尝试结果（pending/success/failed/closed），退款由 order/refund_record 表达
-- 幂等：ADD COLUMN 通过 information_schema 判断后动态执行；MODIFY/UPDATE 可重复执行。

SET @has_vip_duration_value := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND COLUMN_NAME = 'duration_value');
SET @sql_add_duration_value := IF(@has_vip_duration_value = 0, 'ALTER TABLE `vip_plan` ADD COLUMN `duration_value` INT NOT NULL DEFAULT 0 COMMENT ''周期数值（配合 duration_unit；终身计划为 0）'' AFTER `price`', 'SELECT 1');
PREPARE stmt_add_duration_value FROM @sql_add_duration_value;
EXECUTE stmt_add_duration_value;
DEALLOCATE PREPARE stmt_add_duration_value;

SET @has_vip_duration_unit := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND COLUMN_NAME = 'duration_unit');
SET @sql_add_duration_unit := IF(@has_vip_duration_unit = 0, 'ALTER TABLE `vip_plan` ADD COLUMN `duration_unit` VARCHAR(16) NOT NULL DEFAULT ''day'' COMMENT ''周期单位：day/week/month/year'' AFTER `duration_value`', 'SELECT 1');
PREPARE stmt_add_duration_unit FROM @sql_add_duration_unit;
EXECUTE stmt_add_duration_unit;
DEALLOCATE PREPARE stmt_add_duration_unit;

SET @has_vip_is_lifetime := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vip_plan' AND COLUMN_NAME = 'is_lifetime');
SET @sql_add_is_lifetime := IF(@has_vip_is_lifetime = 0, 'ALTER TABLE `vip_plan` ADD COLUMN `is_lifetime` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''是否终身会员：0 否 1 是'' AFTER `duration_unit`', 'SELECT 1');
PREPARE stmt_add_is_lifetime FROM @sql_add_is_lifetime;
EXECUTE stmt_add_is_lifetime;
DEALLOCATE PREPARE stmt_add_is_lifetime;

UPDATE `vip_plan`
SET `duration_value` = `duration_days`, `duration_unit` = 'day'
WHERE `duration_value` = 0 AND `duration_days` > 0 AND `is_lifetime` = 0;

ALTER TABLE `payment_record`
  MODIFY COLUMN `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '支付尝试结果：pending/success/failed/closed；退款由订单与 refund_record 表达，不双写本表状态';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261217_0015_decisions_20261217', 'decisions_20261217');
