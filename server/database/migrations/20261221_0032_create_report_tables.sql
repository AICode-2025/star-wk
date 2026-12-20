-- 星辰微库 D-046 · 举报域表（纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：docs/02-进度&过程管理文档/决策台账.md D-046（推广与举报落点、索引与唯一约束清单）、
--       openapi.yaml 2.0.0（ReportType/Report/ReportCreateRequest）、
--       contracts/admin.yaml 2.0.0（AbuseReport/AbuseReportHandleRequest）
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含 DML 回填、不建外键（resource_id/report_type_id/reporter_user_id 为逻辑引用）；
--       「同一用户对同一资源同一类型存在 pending/processing 时不可重复提交」由生成列 active_flag + 唯一键落库
--       （终态为 NULL，MySQL 唯一索引允许多个 NULL，终态后可再次举报）；应用层不得写入 active_flag；
--       生成列依赖原字段 reporter_user_id/resource_id/report_type_id/status 均为 NOT NULL；
--       举报不发放奖励，不新增奖励字段与奖励流水类型（D-046 明确不做）。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) 确认无新增数据后删除登记：DELETE FROM `schema_migrations` WHERE `version` = '20261221_0032_create_report_tables';
--   2) 删表：DROP TABLE `abuse_report`, `report_type`。

-- 1. 举报类型（公开只读；/api/report-types 返回启用项并 sort 升序全量返回）
CREATE TABLE IF NOT EXISTS `report_type` (
  `report_type_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '举报类型主键',
  `name` VARCHAR(64) NOT NULL COMMENT '举报类型名称（对应旧 sucai_report_type_name）',
  `sort` INT NOT NULL DEFAULT 0 COMMENT '排序值（升序）',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 启用 / 0 停用（仅启用项对外返回）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`report_type_id`),
  KEY `idx_report_type_status_sort` (`status`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='举报类型（D-046；公开只读）';

-- 2. 资源举报工单（状态机：pending -> processing -> resolved | rejected；终态后再次举报由 active_flag 放行）
CREATE TABLE IF NOT EXISTS `abuse_report` (
  `report_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '举报工单主键',
  `resource_id` BIGINT NOT NULL COMMENT '被举报资源 resource.resource_id（NOT NULL，生成列 active_flag 依赖）',
  `resource_title` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '被举报资源标题快照（资源下架后仍可展示）',
  `report_type_id` BIGINT NOT NULL COMMENT '举报类型 report_type.report_type_id（NOT NULL，生成列 active_flag 依赖）',
  `reporter_user_id` BIGINT NOT NULL COMMENT '举报人 user.user_id（NOT NULL，生成列 active_flag 依赖）',
  `reason` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '补充说明（最多 200 字，可空串）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '状态：pending/processing/resolved/rejected（NOT NULL，生成列 active_flag 依赖）',
  `result_note` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '处置结果说明（管理端 handle 写入；C 端返回受业务参数 report_note_visibility 控制）',
  `processed_by` BIGINT NULL DEFAULT NULL COMMENT '处置管理员 admin_user.admin_id（未处置为 NULL）',
  `processed_at` DATETIME NULL DEFAULT NULL COMMENT '处置完成时间（未处置为 NULL）',
  `active_flag` TINYINT GENERATED ALWAYS AS (IF(`status` IN ('pending', 'processing'), 1, NULL)) STORED COMMENT '生成列：仅 pending/processing 为 1，终态为 NULL（唯一索引允许多个 NULL；应用层不得写入）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`report_id`),
  UNIQUE KEY `uk_abuse_report_active` (`reporter_user_id`, `resource_id`, `report_type_id`, `active_flag`),
  KEY `idx_abuse_report_status_created` (`status`, `created_at`),
  KEY `idx_abuse_report_reporter_created` (`reporter_user_id`, `created_at`),
  KEY `idx_abuse_report_resource` (`resource_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='资源举报工单（D-046；active_flag 防重复举报）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261221_0032_create_report_tables', 'create_report_tables');
