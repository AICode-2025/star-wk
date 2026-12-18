-- 星辰微库 阶段 3 · p3_withdraw：withdraw_apply / withdraw_transfer / rebate_record / reconcile_task / reconcile_diff_retry
-- 依据：docs/04-架构&技术设计文档/总体架构与数据模型.md §4.1（资金域 withdraw_apply/withdraw_transfer、交易域 rebate_record/pay_reconcile_diff）
-- 约束：MySQL 8 / InnoDB / utf8mb4；幂等（CREATE TABLE IF NOT EXISTS）；不含 app_id/tenant_id；金额 decimal(10,2)；不含种子数据。

-- 1. 提现申请（状态机：pending_review -> approved/rejected；approved -> paying；paying -> succeeded/failed）
CREATE TABLE IF NOT EXISTS `withdraw_apply` (
  `withdraw_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '提现申请主键',
  `withdraw_no` VARCHAR(64) NOT NULL COMMENT '提现单号（仅展示与查询，不解析前缀）',
  `user_id` BIGINT NOT NULL COMMENT '申请用户 user.user_id',
  `amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '申请提现金额（元；接口 amount_cents 整数分）',
  `fee` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '手续费（元）',
  `actual_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '实际打款金额（元 = amount - fee）',
  `account_type` VARCHAR(16) NOT NULL DEFAULT 'wechat' COMMENT '收款账户类型：wechat/alipay/bank',
  `account_no` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '收款账号（接口掩码输出，不返回明文）',
  `account_name` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '收款人姓名（脱敏输出）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending_review' COMMENT '状态：pending_review/approved/rejected/paying/succeeded/failed',
  `review_note` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '审核备注/驳回原因',
  `reviewed_by` BIGINT NOT NULL DEFAULT 0 COMMENT '审核管理员 admin_user.admin_id',
  `reviewed_at` DATETIME NULL DEFAULT NULL COMMENT '审核时间',
  `paid_by` BIGINT NOT NULL DEFAULT 0 COMMENT '打款操作管理员 admin_user.admin_id',
  `paid_at` DATETIME NULL DEFAULT NULL COMMENT '打款完成时间',
  `fail_reason` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '打款失败原因',
  `idempotency_key` VARCHAR(64) NULL DEFAULT NULL COMMENT '申请幂等键（Idempotency-Key，8-64）',
  `request_hash` CHAR(64) NOT NULL DEFAULT '' COMMENT '幂等请求体 SHA-256（冲突检测）',
  `version` INT NOT NULL DEFAULT 1 COMMENT '乐观锁版本号（状态迁移原子条件）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`withdraw_id`),
  UNIQUE KEY `uk_withdraw_no` (`withdraw_no`),
  UNIQUE KEY `uk_withdraw_user_idem` (`user_id`, `idempotency_key`),
  KEY `idx_withdraw_status_created` (`status`, `created_at`),
  KEY `idx_withdraw_user_created` (`user_id`, `created_at`),
  CONSTRAINT `fk_withdraw_apply_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`user_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='提现申请（申请/审核/打款状态机）';

-- 2. 提现打款流水（防重复打款：唯一键 withdraw_id + attempt；渠道调用结果留痕）
CREATE TABLE IF NOT EXISTS `withdraw_transfer` (
  `transfer_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '打款流水主键',
  `withdraw_id` BIGINT NOT NULL COMMENT '关联提现申请',
  `channel` VARCHAR(16) NOT NULL DEFAULT 'mock' COMMENT '打款渠道：mock（显式开关）/wechat/alipay',
  `transfer_no` VARCHAR(64) NOT NULL COMMENT '打款单号（商户批次/转账单号）',
  `amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '打款金额（元，等于实际打款金额）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'processing' COMMENT '状态：processing/success/failed',
  `channel_tx_id` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '渠道交易号/回单号',
  `fail_reason` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '失败原因（脱敏）',
  `attempt` INT NOT NULL DEFAULT 1 COMMENT '第几次打款尝试',
  `request_payload` JSON NULL COMMENT '发往渠道的脱敏请求快照（不含明文账号/密钥）',
  `response_payload` JSON NULL COMMENT '渠道返回快照（脱敏）',
  `created_by` BIGINT NOT NULL DEFAULT 0 COMMENT '发起打款管理员 admin_user.admin_id',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`transfer_id`),
  UNIQUE KEY `uk_withdraw_transfer_no` (`transfer_no`),
  UNIQUE KEY `uk_withdraw_transfer_attempt` (`withdraw_id`, `attempt`),
  KEY `idx_withdraw_transfer_status` (`status`),
  CONSTRAINT `fk_withdraw_transfer_apply` FOREIGN KEY (`withdraw_id`) REFERENCES `withdraw_apply` (`withdraw_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='提现打款流水';

-- 3. 分润台账（按订单创作者/平台分成，整数分计算后落 decimal(10,2)；退款/关闭写冲正）
CREATE TABLE IF NOT EXISTS `rebate_record` (
  `rebate_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '分润明细主键',
  `order_id` BIGINT NOT NULL COMMENT '关联订单 order.order_id',
  `order_no` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '订单号（冗余展示）',
  `biz_type` VARCHAR(16) NOT NULL DEFAULT '' COMMENT '订单业务类型（冗余）',
  `biz_id` BIGINT NOT NULL DEFAULT 0 COMMENT '业务对象 ID（资源/会员计划等）',
  `beneficiary_user_id` BIGINT NOT NULL DEFAULT 0 COMMENT '受益用户 ID（平台为 0）',
  `beneficiary_type` VARCHAR(16) NOT NULL COMMENT '受益方：creator（创作者）/platform（平台）',
  `base_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '分成基数（订单金额，元）',
  `rate_bps` INT NOT NULL DEFAULT 0 COMMENT '分成比例（基点，10000=100%）',
  `rebate_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '分成金额（元；整数分计算后转换）',
  `direction` VARCHAR(16) NOT NULL DEFAULT 'settle' COMMENT '方向：settle（结算）/reversal（冲正）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'active' COMMENT '状态：active/reversed（冲正后原结算置 reversed）',
  `reversal_of` BIGINT NULL DEFAULT NULL COMMENT '冲正对应的原结算 rebate_id',
  `reason` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '冲正原因（refund/close 等）',
  `settled_at` DATETIME NULL DEFAULT NULL COMMENT '结算时间',
  `reversed_at` DATETIME NULL DEFAULT NULL COMMENT '冲正时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`rebate_id`),
  UNIQUE KEY `uk_rebate_order_beneficiary_direction` (`order_id`, `beneficiary_type`, `direction`),
  KEY `idx_rebate_beneficiary_status` (`beneficiary_user_id`, `beneficiary_type`, `status`),
  KEY `idx_rebate_order` (`order_id`),
  KEY `idx_rebate_created_at` (`created_at`),
  CONSTRAINT `fk_rebate_order` FOREIGN KEY (`order_id`) REFERENCES `order` (`order_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='分润台账（创作者/平台分成与冲正）';

-- 4. 日对账任务日志（每次运行/重试留痕，幂等键 provider+biz_date+attempt）
CREATE TABLE IF NOT EXISTS `reconcile_task` (
  `task_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '对账任务主键',
  `provider` VARCHAR(16) NOT NULL DEFAULT 'wechat' COMMENT '支付渠道：wechat/alipay',
  `biz_date` DATE NOT NULL COMMENT '对账业务日期（Asia/Shanghai）',
  `attempt` INT NOT NULL DEFAULT 1 COMMENT '第几次运行',
  `status` VARCHAR(16) NOT NULL DEFAULT 'running' COMMENT '状态：running/success/failed',
  `mock` TINYINT NOT NULL DEFAULT 0 COMMENT '是否使用 mock 账单：1 是 0 否',
  `stats` JSON NULL COMMENT '对账统计摘要（脱敏）',
  `error_message` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '失败原因（脱敏）',
  `triggered_by` BIGINT NOT NULL DEFAULT 0 COMMENT '触发管理员 admin_user.admin_id（0 表示 cron/CLI）',
  `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '开始时间',
  `finished_at` DATETIME NULL DEFAULT NULL COMMENT '结束时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`task_id`),
  UNIQUE KEY `uk_reconcile_task_attempt` (`provider`, `biz_date`, `attempt`),
  KEY `idx_reconcile_task_status` (`status`, `biz_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='日对账任务日志';

-- 5. 对账差异重试记录（不改既有 pay_reconcile_diff 结构）
CREATE TABLE IF NOT EXISTS `reconcile_diff_retry` (
  `retry_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '重试记录主键',
  `diff_id` BIGINT NOT NULL COMMENT '关联差异 pay_reconcile_diff.diff_id',
  `provider` VARCHAR(16) NOT NULL DEFAULT 'wechat' COMMENT '支付渠道',
  `biz_date` DATE NOT NULL COMMENT '对账业务日期',
  `attempt` INT NOT NULL DEFAULT 1 COMMENT '第几次重试',
  `status` VARCHAR(16) NOT NULL DEFAULT 'running' COMMENT '状态：running/success/failed',
  `note` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '重试结果说明（脱敏）',
  `triggered_by` BIGINT NOT NULL DEFAULT 0 COMMENT '触发管理员 admin_user.admin_id',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`retry_id`),
  UNIQUE KEY `uk_reconcile_diff_retry_attempt` (`diff_id`, `attempt`),
  KEY `idx_reconcile_diff_retry_diff` (`diff_id`),
  CONSTRAINT `fk_reconcile_diff_retry_diff` FOREIGN KEY (`diff_id`) REFERENCES `pay_reconcile_diff` (`diff_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='对账差异重试记录';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261217_0014_create_p3_withdraw_tables', 'create_p3_withdraw_tables');
