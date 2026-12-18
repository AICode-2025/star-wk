-- 阶段 2 p2_search：resource 新增 FULLTEXT ngram 索引（仅索引，不改核心 12 表列结构）
-- 依据：openapi.yaml 1.4.0-stage2 GET /search、docs/05 §13.6、待决 P2-17 推荐默认 A、D-016
-- 约束：幂等（information_schema 检查 + 动态 DDL，重复执行不报错）；不含 DROP/TRUNCATE；不改列。
-- 降级：MySQL 8 且存在 ngram 解析器时创建 `ft_resource_search`（title/subtitle/summary）；
--       其他兼容环境（如本地 MariaDB 无 ngram 解析器）跳过建索引，后端搜索自动回落 LIKE。

SET @ft_exists := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resource' AND INDEX_NAME = 'ft_resource_search'
);
SET @ngram_exists := (
  SELECT COUNT(*) FROM information_schema.PLUGINS
  WHERE PLUGIN_NAME = 'ngram' AND PLUGIN_STATUS = 'ACTIVE'
);
SET @ft_ddl := IF(
  @ft_exists = 0 AND @ngram_exists > 0,
  'ALTER TABLE `resource` ADD FULLTEXT INDEX `ft_resource_search` (`title`, `subtitle`, `summary`) WITH PARSER ngram',
  'DO 0'
);
PREPARE ft_stmt FROM @ft_ddl;
EXECUTE ft_stmt;
DEALLOCATE PREPARE ft_stmt;
INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261217_0010_add_resource_fulltext_search_index', 'add_resource_fulltext_search_index');
