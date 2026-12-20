-- 星辰微库 D-046 · 推广返佣域表（纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：docs/02-进度&过程管理文档/决策台账.md D-046（推广与举报落点、1A 修订绑定规则、索引与唯一约束清单）、
--       openapi.yaml 2.0.0（ReferralApplication/ReferralUser/ReferralRebate/ReferralSummary）、
--       contracts/admin.yaml 2.0.0（PromotionApplication）
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含 DML 回填、不建外键（user_id 为逻辑引用）；仅一级直推，不做多级分销；
--       「同一用户至多一条 approved」由生成列 approved_flag + 唯一键落库，应用层不得写入 approved_flag；
--       生成列依赖原字段 user_id/status 均为 NOT NULL；
--       佣金比例等业务数值沿用 setting 表（business_params），不新建配置表。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) 确认无新增数据后删除登记：DELETE FROM `schema_migrations` WHERE `version` = '20261221_0031_create_referral_tables';
--   2) 删表：DROP TABLE `user_referral`, `promoter_ref`, `promoter_application`。

-- 1. 推广员申请（状态机：none/rejected -> pending -> approved | rejected；同一用户至多一条 approved）
CREATE TABLE IF NOT EXISTS `promoter_application` (
  `application_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '推广员申请主键',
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
  UNIQUE KEY `uk_promoter_application_approved` (`user_id`, `approved_flag`),
  KEY `idx_promoter_application_user_status` (`user_id`, `status`),
  KEY `idx_promoter_application_status_created` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='推广员申请（D-046；同一用户至多一条 approved）';

-- 2. 推广员不透明分享 ref 映射（ref -> user_id；服务端随机生成固定 32 字符 base64url，192 位熵，非 user_id、不可枚举）
CREATE TABLE IF NOT EXISTS `promoter_ref` (
  `ref` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '不透明分享 ref（服务端随机生成固定 32 字符 base64url，大小写敏感；ascii_bin 按字节比较，响应格式 ^[A-Za-z0-9_-]{22,64}$）',
  `user_id` BIGINT NOT NULL COMMENT '推广员 user.user_id（已通过 promoter_application 审核；一个用户一个当前 ref）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`ref`),
  UNIQUE KEY `uk_promoter_ref_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='推广员分享 ref 映射（D-046；首次按需生成后幂等返回）';

-- 3. 直推绑定关系（谁邀请了谁；仅一级直推，绑定后不可改绑；created_at 对外取 bound_at）
CREATE TABLE IF NOT EXISTS `user_referral` (
  `user_id` BIGINT NOT NULL COMMENT '被邀请用户 user.user_id（主键；同一用户仅一条绑定记录）',
  `inviter_user_id` BIGINT NOT NULL COMMENT '直推邀请人 user.user_id（NOT NULL；一级直推，非多级）',
  `bound_at` DATETIME(3) NOT NULL COMMENT '绑定时间（ReferralUser.created_at 取该值；DATETIME(3)）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`user_id`),
  KEY `idx_user_referral_inviter_bound` (`inviter_user_id`, `bound_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='直推用户绑定关系（D-046；一级直推，绑定后不可改绑）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261221_0031_create_referral_tables', 'create_referral_tables');
