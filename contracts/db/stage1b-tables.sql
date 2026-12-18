-- 星辰微库 · 支付与退款相关表结构设计（3 张表，设计稿）
-- 说明：本文件为结构设计说明，不参与建库；结构与 `server/database/migrations/` 不一致时，以 migrations 为唯一真源。
-- 约束：MySQL 8 / InnoDB / utf8mb4；幂等（CREATE TABLE IF NOT EXISTS）；不含 app_id/tenant_id；金额 decimal(10,2)；不含种子数据。
-- 状态：结构设计稿，实际以 `server/database/migrations/` 为准。
-- 说明：复用核心 12 表 user/user_auth/vip_plan/order/payment_record/entitlement/setting 与 job 表，不改核心 12 表结构。

-- 30. 支付配置（按 provider + scene 唯一；密钥/证书只写不读，写 Vault，只存引用与掩码摘要）
CREATE TABLE IF NOT EXISTS `payment_config` (
  `config_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '配置主键',
  `provider` VARCHAR(16) NOT NULL COMMENT '支付渠道：wechat（当前启用）/alipay（后续预留）',
  `scene` VARCHAR(32) NOT NULL COMMENT '支付场景：mp_weixin_jsapi（当前启用）/h5_weixin_jsapi/h5_alipay_wap/app_wechat/app_alipay',
  `mch_id` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '商户号（接口掩码输出）',
  `app_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '与商户号绑定的微信小程序 AppID',
  `secret_ref` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Vault 密钥/证书引用路径（非明文，响应不暴露）',
  `api_v3_key_masked` VARCHAR(32) NOT NULL DEFAULT '' COMMENT 'API v3 Key 掩码',
  `private_key_masked` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '商户私钥掩码',
  `cert_masked` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '证书摘要/掩码',
  `cert_serial` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '证书序列号（非证书内容）',
  `has_api_v3_key` TINYINT NOT NULL DEFAULT 0 COMMENT '是否已配置 API v3 Key：1 是 0 否',
  `has_private_key` TINYINT NOT NULL DEFAULT 0 COMMENT '是否已配置商户私钥：1 是 0 否',
  `has_cert` TINYINT NOT NULL DEFAULT 0 COMMENT '是否已配置商户证书：1 是 0 否',
  `notify_url` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '回调地址（固定 /api/payments/wechat/notify）',
  `return_url` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '跳回地址（可为空串）',
  `enabled_platforms` JSON NULL COMMENT '启用端数组（当前仅 ["mp-weixin"]）',
  `mode` VARCHAR(16) NOT NULL DEFAULT 'sandbox' COMMENT '沙箱/生产：sandbox/production',
  `is_enabled` TINYINT NOT NULL DEFAULT 1 COMMENT '是否启用：1 是 0 否（关闭后下单/预支付 422/42209）',
  `last_test_result` JSON NULL COMMENT '最近连通性测试结果（不含密钥/证书明文）',
  `last_test_at` DATETIME NULL DEFAULT NULL COMMENT '最近测试时间',
  `created_by` BIGINT NOT NULL DEFAULT 0 COMMENT '创建管理员 admin_user.admin_id',
  `updated_by` BIGINT NOT NULL DEFAULT 0 COMMENT '最后更新管理员 admin_user.admin_id',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`config_id`),
  UNIQUE KEY `uk_payment_config_provider_scene` (`provider`, `scene`),
  KEY `idx_payment_config_enabled` (`provider`, `scene`, `is_enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='支付配置（密钥证书写 Vault，只存引用/掩码）';

-- 31. 每日对账差异（任务 pay_reconcile_daily 写入；对账日维度 biz_date）
CREATE TABLE IF NOT EXISTS `pay_reconcile_diff` (
  `diff_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '差异主键',
  `provider` VARCHAR(16) NOT NULL COMMENT '支付渠道：wechat（当前启用）',
  `biz_date` DATE NOT NULL COMMENT '对账业务日期（Asia/Shanghai）',
  `diff_type` VARCHAR(24) NOT NULL COMMENT '差异类型：missing_local/missing_provider/amount_mismatch/status_mismatch',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '处理状态：pending/resolved/ignored',
  `order_id` BIGINT NULL DEFAULT NULL COMMENT '本地订单 ID（missing_local 可为空）',
  `order_no` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '本地订单号',
  `local_transaction_id` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '本地渠道交易号',
  `provider_transaction_id` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '渠道交易号',
  `local_amount` DECIMAL(10,2) NULL DEFAULT NULL COMMENT '本地金额（元；接口换算 local_amount_cents）',
  `provider_amount` DECIMAL(10,2) NULL DEFAULT NULL COMMENT '渠道金额（元；接口换算 provider_amount_cents）',
  `local_status` VARCHAR(24) NOT NULL DEFAULT '' COMMENT '本地订单/支付状态',
  `provider_status` VARCHAR(24) NOT NULL DEFAULT '' COMMENT '渠道交易状态',
  `note` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '差异说明（脱敏）',
  `resolution_note` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '处理备注',
  `resolved_by` BIGINT NOT NULL DEFAULT 0 COMMENT '处理管理员 admin_user.admin_id（0 未处理）',
  `resolved_at` DATETIME NULL DEFAULT NULL COMMENT '处理时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`diff_id`),
  UNIQUE KEY `uk_pay_reconcile_diff` (`provider`, `biz_date`, `diff_type`, `order_no`, `provider_transaction_id`),
  KEY `idx_pay_reconcile_diff_biz` (`provider`, `biz_date`, `status`),
  KEY `idx_pay_reconcile_diff_order` (`order_id`),
  KEY `idx_pay_reconcile_diff_order_no` (`order_no`),
  CONSTRAINT `fk_pay_reconcile_diff_order` FOREIGN KEY (`order_id`) REFERENCES `order` (`order_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='每日对账差异';

-- 32. 人工退款记录（退款先人工：登记 -> 人工退款 -> 确认结果）
CREATE TABLE IF NOT EXISTS `refund_record` (
  `refund_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '退款记录主键',
  `order_id` BIGINT NOT NULL COMMENT '关联订单',
  `provider` VARCHAR(16) NOT NULL COMMENT '支付渠道：wechat（当前启用）',
  `amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '退款金额（元；接口换算 amount_cents；仅支持全额）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '状态：pending/success/failed',
  `reason` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '退款原因',
  `order_status_before` VARCHAR(16) NOT NULL DEFAULT '' COMMENT '申请前订单状态：paid/fulfilled',
  `provider_refund_no` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '人工线下退款凭证号/渠道退款单号（可选）',
  `remark` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '备注',
  `created_by` BIGINT NOT NULL DEFAULT 0 COMMENT '发起申请管理员 admin_user.admin_id',
  `completed_by` BIGINT NOT NULL DEFAULT 0 COMMENT '确认结果管理员 admin_user.admin_id',
  `completed_at` DATETIME NULL DEFAULT NULL COMMENT '完成时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`refund_id`),
  KEY `idx_refund_record_order_status` (`order_id`, `status`),
  KEY `idx_refund_record_status` (`status`),
  KEY `idx_refund_record_created_at` (`created_at`),
  CONSTRAINT `fk_refund_record_order` FOREIGN KEY (`order_id`) REFERENCES `order` (`order_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='人工退款记录';
