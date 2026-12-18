-- 迁移执行记录表（幂等）
CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `version` varchar(100) NOT NULL COMMENT '迁移版本号',
  `name` varchar(255) NOT NULL DEFAULT '' COMMENT '迁移说明',
  `checksum` char(64) NOT NULL DEFAULT '' COMMENT '脚本摘要',
  `applied_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `applied_by` varchar(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_schema_migrations_version` (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='迁移执行记录';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261216_0001_create_schema_migrations', 'create_schema_migrations');
