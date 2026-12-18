-- 星辰微库 TP-04 修复 · 扩展 topic.cover_key 列宽至 VARCHAR(512)（纯 DDL + 迁移登记；不含业务数据）
-- 依据：contracts/db/core-12.sql 第 21 节、contracts/admin.yaml TopicCreateRequest/TopicUpdateRequest
--       cover_key maxLength=512（已定方案：扩列，不改契约）；增量迁移 20261218_0028 建表时为 VARCHAR(255)。
-- 约束：幂等（先查 information_schema.COLUMNS 当前列宽 < 512 再动态执行，重复执行不生效，不改表不删列）；
--       不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；无 DML 回填；仅扩列，不改列可空性与默认值。
-- 回滚方式（人工审批后执行，禁止自动流程回滚；回滚前先确认无超长数据会导致截断/报错）：
--   1) 检查超长数据：SELECT COUNT(*) FROM `topic` WHERE CHAR_LENGTH(`cover_key`) > 255;
--   2) 列宽回退：ALTER TABLE `topic` MODIFY COLUMN `cover_key` VARCHAR(255) NOT NULL DEFAULT ''
--      COMMENT '封面对象存储 key（COS 私有桶，不存永久 URL）';
--   3) 删除登记：DELETE FROM `schema_migrations` WHERE `version` = '20261218_0029_extend_topic_cover_key';

SET @need_extend := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'topic'
    AND COLUMN_NAME = 'cover_key'
    AND CHARACTER_MAXIMUM_LENGTH < 512
);
SET @ddl := IF(@need_extend > 0,
  'ALTER TABLE `topic` MODIFY COLUMN `cover_key` VARCHAR(512) NOT NULL DEFAULT '''' COMMENT ''封面对象存储 key（COS 私有桶，不存永久 URL；最大 512 字符）''',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0029_extend_topic_cover_key', 'extend_topic_cover_key');
