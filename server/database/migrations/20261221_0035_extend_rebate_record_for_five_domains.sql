-- 星辰微库 D-046 · 复用扩展 rebate_record（补业务对象索引 + beneficiary_type 注释纳入 promoter）
-- 依据：docs/02-进度&过程管理文档/决策台账.md D-046（复用扩展：rebate_record.beneficiary_type 增 promoter、
--       补索引 idx_rebate_biz(biz_type, biz_id)；既有 idx_rebate_beneficiary_status 保留）
-- 约束：幂等（列/索引先查 information_schema 再动态执行，重复执行不生效，不改表结构、不删列）；
--       不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；无 DML 回填；
--       beneficiary_type 仍为 VARCHAR(16) NOT NULL，仅扩展注释值域（creator/platform/promoter）；
--       withdraw_apply 复用既有表（可提现口径 beneficiary_type in (creator,promoter)），本迁移不改其结构。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) 删除新增索引：ALTER TABLE `rebate_record` DROP INDEX `idx_rebate_biz`;
--   2) 恢复列注释：ALTER TABLE `rebate_record` MODIFY COLUMN `beneficiary_type` VARCHAR(16) NOT NULL COMMENT '受益方：creator（创作者）/platform（平台）';
--   3) 删除登记：DELETE FROM `schema_migrations` WHERE `version` = '20261221_0035_extend_rebate_record_for_five_domains';

-- 1. 补单内容分成聚合/业务对象查询索引 idx_rebate_biz(biz_type, biz_id)
SET @has_rebate_biz_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rebate_record' AND INDEX_NAME = 'idx_rebate_biz'
);
SET @ddl := IF(@has_rebate_biz_idx = 0,
  'ALTER TABLE `rebate_record` ADD KEY `idx_rebate_biz` (`biz_type`, `biz_id`)',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. 扩展 beneficiary_type 注释值域：新增 promoter（推广直推佣金），保留 creator/platform；列类型/可空性不变
SET @has_promoter_comment := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rebate_record'
    AND COLUMN_NAME = 'beneficiary_type' AND COLUMN_COMMENT LIKE '%promoter%'
);
SET @ddl := IF(@has_promoter_comment = 0,
  'ALTER TABLE `rebate_record` MODIFY COLUMN `beneficiary_type` VARCHAR(16) NOT NULL COMMENT ''受益方：creator（创作者）/platform（平台）/promoter（推广直推佣金）''',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261221_0035_extend_rebate_record_for_five_domains', 'extend_rebate_record_for_five_domains');
