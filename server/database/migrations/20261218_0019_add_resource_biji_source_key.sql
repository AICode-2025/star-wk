-- 得到大脑素材转资源草稿（contracts/admin.yaml 0.7.0-stage3 bijiItemConvert / bijiItemConvertBatch）：
-- 为 resource 表新增生成列 biji_source_key 与唯一索引，保证同一 knowledge_id 只生成一条草稿（幂等）。
-- 生成列仅对 source_type='import_biji' 生效（其余为 NULL，MySQL 唯一索引允许多个 NULL），不改 JSON 列、不新建表。
-- 幂等：列/索引均先查 information_schema 再动态执行；不执行 DROP/TRUNCATE/DELETE。

SET @has_biji_key := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resource' AND COLUMN_NAME = 'biji_source_key'
);
SET @ddl := IF(@has_biji_key = 0,
  'ALTER TABLE `resource` ADD COLUMN `biji_source_key` VARCHAR(560) GENERATED ALWAYS AS (CASE WHEN `source_type` = ''import_biji'' AND `source_ref` <> '''' THEN CONCAT(''import_biji:'', `source_ref`) ELSE NULL END) STORED COMMENT ''得到大脑转换幂等键（仅 source_type=import_biji 生效，其余为 NULL）'' AFTER `source_ref`',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_biji_uk := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resource' AND INDEX_NAME = 'uk_resource_biji_source_key'
);
SET @ddl := IF(@has_biji_uk = 0,
  'ALTER TABLE `resource` ADD UNIQUE KEY `uk_resource_biji_source_key` (`biji_source_key`)',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0019_add_resource_biji_source_key', 'add_resource_biji_source_key');
