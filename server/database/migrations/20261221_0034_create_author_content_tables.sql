-- 星辰微库 D-046 · 作者发布域表（author_resource / author_submission；纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：docs/02-进度&过程管理文档/决策台账.md D-046（作者发布落点、2A/3A 状态派生、索引与唯一约束清单）、
--       openapi.yaml 2.0.0（AuthorResource/AuthorResourceStatus/AuthorOrder）、
--       contracts/admin.yaml 2.0.0（AuthorSubmission/AuthorSubmissionStatus）
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含 DML 回填、不建外键（resource_id/author_user_id 为逻辑引用）；
--       主记录复用 resource（resource.status 枚举不变，不写入 pending_publish/rejected），
--       author_resource 仅承载作者归属与发布时间，不写入 resource_owner.created_by；
--       审核状态存 author_submission.status；C 端 AuthorResourceStatus 由 author_submission.status、
--       author_submission.draft_edited_at、author_submission.reviewed_at 与 resource.status 派生，不落库；
--       reviewed_at/draft_edited_at（及本表全部时间字段）使用 DATETIME(3) 避免同秒误判；
--       重新提交时清空 reviewed_at/reviewed_by/review_note/reject_reason，保留 draft_edited_at。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) 确认无新增数据后删除登记：DELETE FROM `schema_migrations` WHERE `version` = '20261221_0034_create_author_content_tables';
--   2) 删表：DROP TABLE `author_submission`, `author_resource`。

-- 1. 作者资源归属与发布时间（resource_id 主键；一条资源至多一条作者归属；不写 resource_owner）
CREATE TABLE IF NOT EXISTS `author_resource` (
  `resource_id` BIGINT NOT NULL COMMENT '资源 resource.resource_id（主键；逻辑引用，一条资源至多一条作者归属）',
  `author_user_id` BIGINT NOT NULL COMMENT '作者 user.user_id（NOT NULL；不写 resource_owner.created_by）',
  `published_at` DATETIME NULL DEFAULT NULL COMMENT '发布时间（审核通过并发布时写入，未发布为 NULL；AuthorResource.published_at 取该值）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`resource_id`),
  KEY `idx_author_resource_author` (`author_user_id`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='作者资源归属与发布时间（D-046）';

-- 2. 作者内容提交记录（一条资源至多一条提交记录；状态机 pending -> approved | rejected，重提 approved/rejected -> pending）
CREATE TABLE IF NOT EXISTS `author_submission` (
  `submission_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '提交记录主键',
  `resource_id` BIGINT NOT NULL COMMENT '资源 resource.resource_id（唯一，一条资源一条提交记录）',
  `author_user_id` BIGINT NOT NULL COMMENT '作者 user.user_id',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '审核状态：pending/approved/rejected（C 端状态派生与管理端列表依赖）',
  `review_note` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '审核备注/驳回原因（可空串；仅 rejected 时回显，重新提交清空为空串，原值写审计 author_submission.resubmit）',
  `reject_reason` VARCHAR(500) NULL DEFAULT NULL COMMENT '驳回原因（仅 status=rejected 时有值，其余/重新提交后为 NULL；用于 C 端 AuthorResource.reject_reason 回显，与 review_note 同源）',
  `reviewed_by` BIGINT NULL DEFAULT NULL COMMENT '审核管理员 admin_user.admin_id（未审核或重新提交后为 NULL）',
  `reviewed_at` DATETIME(3) NULL DEFAULT NULL COMMENT '审核时间（未审核或重新提交后为 NULL；DATETIME(3) 与 draft_edited_at 比较避免同秒误判）',
  `draft_edited_at` DATETIME(3) NULL DEFAULT NULL COMMENT '驳回后作者最近一次编辑保存时间（未编辑为 NULL；DATETIME(3)，用于区分 C 端 rejected/draft，重新提交保留）',
  `submitted_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '最近一次提交时间（重新提交时更新）',
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '创建时间',
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3) COMMENT '更新时间',
  PRIMARY KEY (`submission_id`),
  UNIQUE KEY `uk_author_submission_resource` (`resource_id`),
  KEY `idx_author_submission_author_status` (`author_user_id`, `status`),
  KEY `idx_author_submission_status_created` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='作者内容发布审核提交记录（D-046；DATETIME(3) 支撑 rejected/draft 派生）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261221_0034_create_author_content_tables', 'create_author_content_tables');
