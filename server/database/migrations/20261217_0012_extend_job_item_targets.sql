-- 星辰微库 阶段 2 · p2_biji：扩展 job_item 支持非资源目标（得到大脑 note_id 等）
-- 依据：contracts/db/stage2-tables.sql 二节、docs/04-架构&技术设计文档/阶段2数据模型与状态机.md §4.1
-- 去重口径：复用 job/job_item，不新建表；knowledge_item 已由 0011 建表（原 0009，集成重编号），本迁移不重复建表。
-- 约束：幂等可重复执行；不含 app_id/tenant_id；不删表不删列；迁移前备份。
-- 待决：P2-19（若评审不批准改 job_item 唯一键则退回新建 import_item 表）。

-- 1) 增加 target_type / target_key 列（幂等：information_schema 判断）
SET @has_target_type := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND COLUMN_NAME = 'target_type'
);
SET @ddl := IF(@has_target_type = 0,
  'ALTER TABLE `job_item` ADD COLUMN `target_type` VARCHAR(24) NOT NULL DEFAULT ''resource'' COMMENT ''目标类型：resource/biji_note（新增类型须同步契约）'' AFTER `job_id`, ADD COLUMN `target_key` VARCHAR(128) NOT NULL DEFAULT '''' COMMENT ''目标键：resource:<id> / row:<n> / zip:<hash> / note:<note_id>'' AFTER `target_type`',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2) 回填既有 1A 子项（批量改价）：target_type=resource，target_key=CAST(resource_id AS CHAR)
UPDATE `job_item`
SET `target_type` = 'resource',
    `target_key` = CAST(`resource_id` AS CHAR)
WHERE (`target_key` = '' OR `target_key` IS NULL)
  AND `target_type` = 'resource';

-- 3) 非资源目标 resource_id 写 0；调整默认值（幂等：information_schema 判断，避免重跑重建表）
SET @resource_default := (
  SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND COLUMN_NAME = 'resource_id'
);
SET @ddl := IF(@resource_default IS NULL OR @resource_default <> '0',
  'ALTER TABLE `job_item` MODIFY COLUMN `resource_id` BIGINT NOT NULL DEFAULT 0 COMMENT ''目标资源 ID；非资源目标（得到大脑笔记/导入行）为 0，接口输出 null''',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4) 切换唯一键：先删旧唯一索引（幂等，受 information_schema 保护），再建新唯一索引（幂等）

-- 4-0) MySQL 8 外键 fk_job_item_job(job_id) 依赖以 job_id 开头的索引；
--      删旧唯一键 uk_job_item_job_resource 前先幂等补 idx_job_item_job，否则报 1553。
SET @has_job_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND INDEX_NAME = 'idx_job_item_job'
);
SET @ddl := IF(@has_job_idx = 0,
  'ALTER TABLE `job_item` ADD KEY `idx_job_item_job` (`job_id`)',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_old_uk := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND INDEX_NAME = 'uk_job_item_job_resource'
);
SET @ddl := IF(@has_old_uk > 0,
  'ALTER TABLE `job_item` DROP INDEX `uk_job_item_job_resource`',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_new_uk := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND INDEX_NAME = 'uk_job_item_target'
);
SET @ddl := IF(@has_new_uk = 0,
  'ALTER TABLE `job_item` ADD UNIQUE KEY `uk_job_item_target` (`job_id`, `target_type`, `target_key`)',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261217_0012_extend_job_item_targets', 'extend_job_item_targets');
