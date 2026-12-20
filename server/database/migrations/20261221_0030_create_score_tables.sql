-- 星辰微库 D-046 · 积分签到域表（纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：docs/02-进度&过程管理文档/决策台账.md D-046（积分与资格落点、索引与唯一约束清单）、
--       openapi.yaml 2.0.0（ScoreSummary/ScoreSignData/ScoreRecord/UserProfile.integral）
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含 DML 回填、不建外键（user_id/resource_id 为逻辑引用）；积分为整数，不混用金额单位；
--       业务数值（sign_in_score/sign_video_required/unlock_daily_limit 等）沿用 setting 表，不新建配置表。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) 确认无新增数据后删除登记：DELETE FROM `schema_migrations` WHERE `version` = '20261221_0030_create_score_tables';
--   2) 删表：DROP TABLE `user_signin`, `score_record`, `user_score_account`。

-- 1. 用户积分余额账户（user_id 主键；无记录视为 0，承载 UserProfile.integral 与 ScoreSummary.user_score）
CREATE TABLE IF NOT EXISTS `user_score_account` (
  `user_id` BIGINT NOT NULL COMMENT '用户 user.user_id（主键，一个用户一条余额记录）',
  `balance` BIGINT NOT NULL DEFAULT 0 COMMENT '可用积分余额（整数；无记录按 0 处理，不涉及金额分）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户积分余额账户（D-046）';

-- 2. 积分流水（只追加；score 正负表示增减；type 对齐 openapi ScoreRecordType 枚举）
CREATE TABLE IF NOT EXISTS `score_record` (
  `score_record_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '积分流水主键',
  `user_id` BIGINT NOT NULL COMMENT '用户 user.user_id',
  `type` VARCHAR(32) NOT NULL COMMENT '积分流水类型：sign_in/resource_purchase/referral/membership_open/resource_unlock/membership_upgrade/author_publish/topic_unlock',
  `score` BIGINT NOT NULL COMMENT '积分变动值（正数增加、负数扣减；整数）',
  `balance_after` BIGINT NOT NULL DEFAULT 0 COMMENT '变动后可用积分余额（整数）',
  `remark` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '变动说明（可空串；不返回内部订单/用户敏感信息）',
  `resource_id` BIGINT NULL DEFAULT NULL COMMENT '关联资源 ID（资源购买/解锁/发布奖励时有值，其余为 NULL）',
  `order_no` VARCHAR(64) NULL DEFAULT NULL COMMENT '关联订单号（仅展示，不解析前缀；无关联为 NULL）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`score_record_id`),
  KEY `idx_score_record_user_created` (`user_id`, `created_at`),
  KEY `idx_score_record_user_type` (`user_id`, `type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='积分流水（D-046；score 正负表示增减）';

-- 3. 每日签到记录（Asia/Shanghai 自然日一人一次；唯一键 user_id + sign_date）
CREATE TABLE IF NOT EXISTS `user_signin` (
  `signin_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '签到记录主键',
  `user_id` BIGINT NOT NULL COMMENT '用户 user.user_id',
  `sign_date` DATE NOT NULL COMMENT '签到自然日（YYYY-MM-DD，按 Asia/Shanghai 计算）',
  `score` BIGINT NOT NULL DEFAULT 0 COMMENT '本次签到获得积分（整数；来自业务参数 sign_in_score，未配置时不写记录）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '签到记录创建时间（ScoreSignData.created_at）',
  PRIMARY KEY (`signin_id`),
  UNIQUE KEY `uk_user_signin_user_date` (`user_id`, `sign_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='每日签到记录（D-046；唯一键 user_id+sign_date）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261221_0030_create_score_tables', 'create_score_tables');
