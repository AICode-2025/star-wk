-- 星辰微库 · 阶段 2 · p2_import 最小切片：幂等扩展通用任务子项表 job_item
-- 依据：contracts/admin.yaml 0.4.0-stage2（ImportItem/JobStatus/JobItemStatus）、docs/04 阶段2数据模型与状态机 §4.1（P2-19 待评审）
-- 前置：20261216_0006_create_job_tables.sql（job/job_item 已存在）
-- 约束：
--   1) 幂等：所有列/索引/唯一键变更均先查 INFORMATION_SCHEMA，可重复执行；
--   2) 不改核心 12 表结构与既有列含义；不新增 import_batch/import_item 表；
--   3) 唯一键由 (job_id, resource_id) 切换为 (job_id, target_type, target_key)；
--      切换前先回填既有批量改价行的 target_type='resource'、target_key=CAST(resource_id AS CHAR)；
--   4) 非资源目标 resource_id 写 0（接口输出 null）；导入项额外记录 row_no（CSV/ZIP 清单/批量项序号）；
--   5) 自动流程不做删表/清表；仅唯一索引切换按 P2-19 草案执行（需迁移评审）。

-- ========== 1. 新增列 target_type / target_key / row_no ==========

SET @has_target_type := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND COLUMN_NAME = 'target_type'
);
SET @sql := IF(@has_target_type = 0,
  'ALTER TABLE `job_item` ADD COLUMN `target_type` VARCHAR(24) NOT NULL DEFAULT ''resource'' COMMENT ''目标类型：resource/biji_note（新增须同步契约）'' AFTER `job_id`',
  'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_target_key := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND COLUMN_NAME = 'target_key'
);
SET @sql := IF(@has_target_key = 0,
  'ALTER TABLE `job_item` ADD COLUMN `target_key` VARCHAR(128) NOT NULL DEFAULT '''' COMMENT ''目标键：resource:<id> / row:<n> / zip:<sha1(path)> / note:<id>'' AFTER `target_type`',
  'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_row_no := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND COLUMN_NAME = 'row_no'
);
SET @sql := IF(@has_row_no = 0,
  'ALTER TABLE `job_item` ADD COLUMN `row_no` INT NULL DEFAULT NULL COMMENT ''CSV/批量项序号或 ZIP 清单行号（从 1 开始；非导入为 NULL）'' AFTER `target_key`',
  'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ========== 2. 回填既有 1A 批量改价子项 ==========

UPDATE `job_item`
SET `target_type` = 'resource',
    `target_key` = CAST(`resource_id` AS CHAR)
WHERE (`target_key` IS NULL OR `target_key` = '')
  AND `resource_id` > 0;

UPDATE `job_item`
SET `target_type` = 'resource',
    `target_key` = CONCAT('legacy:', `item_id`)
WHERE (`target_key` IS NULL OR `target_key` = '')
  AND `resource_id` = 0;

UPDATE `job_item`
SET `target_type` = 'resource'
WHERE `target_type` IS NULL OR `target_type` = '';

-- ========== 3. resource_id 默认值 0（非资源目标写 0） ==========

SET @resource_default := (
  SELECT COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND COLUMN_NAME = 'resource_id'
);
SET @sql := IF(@resource_default IS NULL OR @resource_default <> '0',
  'ALTER TABLE `job_item` MODIFY COLUMN `resource_id` BIGINT NOT NULL DEFAULT 0 COMMENT ''目标资源 ID；非资源目标（得到大脑笔记/无资源导入项）写 0，接口输出 null''',
  'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ========== 4. 唯一键切换：先删旧唯一键（若存在），再建新唯一键（若不存在） ==========

-- 4-0) MySQL 8 外键 fk_job_item_job(job_id) 要求始终存在以 job_id 开头的索引；
--      旧唯一键 uk_job_item_job_resource 是当前唯一可用索引，直接 DROP 会报 1553。
--      先幂等补单列索引 idx_job_item_job，再删除旧唯一键（空库与已执行库重复执行均通过）。
SET @has_job_idx := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND INDEX_NAME = 'idx_job_item_job'
);
SET @sql := IF(@has_job_idx = 0,
  'ALTER TABLE `job_item` ADD KEY `idx_job_item_job` (`job_id`)',
  'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_old_uk := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND INDEX_NAME = 'uk_job_item_job_resource'
);
SET @sql := IF(@has_old_uk > 0,
  'ALTER TABLE `job_item` DROP INDEX `uk_job_item_job_resource`',
  'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_new_uk := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND INDEX_NAME = 'uk_job_item_target'
);
SET @sql := IF(@has_new_uk = 0,
  'ALTER TABLE `job_item` ADD UNIQUE KEY `uk_job_item_target` (`job_id`, `target_type`, `target_key`)',
  'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ========== 5. 辅助索引（按目标键查询） ==========

SET @has_target_idx := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'job_item' AND INDEX_NAME = 'idx_job_item_target'
);
SET @sql := IF(@has_target_idx = 0,
  'ALTER TABLE `job_item` ADD KEY `idx_job_item_target` (`target_type`, `target_key`)',
  'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`, `name`)
VALUES ('20261216_0009_extend_job_item_for_import', 'extend_job_item_for_import');
