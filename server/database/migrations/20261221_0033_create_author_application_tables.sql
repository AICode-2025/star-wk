-- 星辰微库 D-046 · 作者入驻申请域表（纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：docs/02-进度&过程管理文档/决策台账.md D-046（作者入驻与归属落点、索引与唯一约束清单）、
--       openapi.yaml 2.0.0（AuthorApplication/AuthorApplicationRequest）、
--       contracts/admin.yaml 2.0.0（AuthorApplication）
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含 DML 回填、不建外键（user_id 为逻辑引用）；结构同 promoter_application；
--       「同一用户至多一条 approved」由生成列 approved_flag + 唯一键落库，应用层不得写入 approved_flag；
--       生成列依赖原字段 user_id/status 均为 NOT NULL；
--       UserProfile.is_author 派生口径为存在 author_application.status=approved。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) 确认无新增数据后删除登记：DELETE FROM `schema_migrations` WHERE `version` = '20261221_0033_create_author_application_tables';
--   2) 删表：DROP TABLE `author_application`。

-- 1. 作者入驻申请（状态机：none/rejected -> pending -> approved | rejected；同一用户至多一条 approved）
CREATE TABLE IF NOT EXISTS `author_application` (
  `application_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '作者入驻申请主键',
  `user_id` BIGINT NOT NULL COMMENT '申请人 user.user_id（NOT NULL，生成列 approved_flag 依赖）',
  `realname` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '真实姓名',
  `mobilephone` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '手机号（列表脱敏、详情完整）',
  `wechat` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '微信号（列表脱敏、详情完整）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '状态：pending/approved/rejected（NOT NULL，生成列 approved_flag 依赖）',
  `review_note` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '审核备注/驳回原因（可空串）',
  `reviewed_by` BIGINT NULL DEFAULT NULL COMMENT '审核管理员 admin_user.admin_id（未审核为 NULL）',
  `reviewed_at` DATETIME NULL DEFAULT NULL COMMENT '审核时间（未审核为 NULL）',
  `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '提交时间（重新提交时更新）',
  `approved_flag` TINYINT GENERATED ALWAYS AS (IF(`status` = 'approved', 1, NULL)) STORED COMMENT '生成列：仅 approved 为 1，其余为 NULL（应用层不得写入）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`application_id`),
  UNIQUE KEY `uk_author_application_approved` (`user_id`, `approved_flag`),
  KEY `idx_author_application_user_status` (`user_id`, `status`),
  KEY `idx_author_application_status_created` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='作者入驻申请（D-046；同一用户至多一条 approved）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261221_0033_create_author_application_tables', 'create_author_application_tables');
