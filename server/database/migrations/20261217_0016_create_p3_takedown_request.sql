-- 星辰微库 阶段 3 · p3_complaint：版权投诉工单 takedown_request
-- 依据：contracts/admin.yaml 0.6.0-stage3 /takedown-requests*、openapi.yaml 1.6.0-stage3 POST /copyright/complaints
-- 约束：MySQL 8 / InnoDB / utf8mb4；幂等（CREATE TABLE IF NOT EXISTS）；不含 app_id/tenant_id；不含种子数据；不含删表/清空语句。
-- 状态机：pending -> temp_takedown -> confirmed；pending -> rejected；temp_takedown -> restored（终态 dedupe_key 置 NULL）。

CREATE TABLE IF NOT EXISTS `takedown_request` (
  `request_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '投诉工单主键',
  `complaint_no` VARCHAR(64) NOT NULL COMMENT '投诉工单号（不透明字符串，仅展示与查询）',
  `resource_id` BIGINT NOT NULL COMMENT '被投诉资源 resource.resource_id',
  `resource_title` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '被投诉资源标题快照',
  `complainant_name` VARCHAR(100) NOT NULL COMMENT '投诉人姓名/名称',
  `complainant_contact` VARCHAR(128) NOT NULL COMMENT '投诉人联系方式（仅服务端处理，输出掩码，不写日志/审计明文）',
  `complainant_contact_hash` CHAR(64) NOT NULL DEFAULT '' COMMENT '联系方式规范化 SHA-256（去重/防刷用，不反向展示）',
  `claim_type` VARCHAR(16) NOT NULL COMMENT '投诉类型：copyright/trademark/portrait/other',
  `reason` VARCHAR(2000) NOT NULL COMMENT '投诉理由与权属说明',
  `evidence_urls` JSON NULL COMMENT '证据链接列表（JSON 数组，仅 http/https）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '状态：pending/temp_takedown/confirmed/rejected/restored',
  `sla_deadline_at` DATETIME NOT NULL COMMENT '临时下架 SLA 截止时间（创建时间 + 48 小时，Asia/Shanghai）',
  `temp_takedown_at` DATETIME NULL DEFAULT NULL COMMENT '临时下架时间',
  `confirmed_at` DATETIME NULL DEFAULT NULL COMMENT '确认下架时间',
  `rejected_at` DATETIME NULL DEFAULT NULL COMMENT '驳回时间',
  `restored_at` DATETIME NULL DEFAULT NULL COMMENT '申诉恢复时间',
  `handled_by` BIGINT NOT NULL DEFAULT 0 COMMENT '最近处理管理员 admin_user.admin_id（0 表示未处理）',
  `resolution_note` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '处理说明/驳回/恢复原因',
  `channel_snapshot` JSON NULL COMMENT '临时下架前通道可见性快照（extra.channels 与 resource_channel 可见行，申诉恢复用）',
  `dedupe_key` CHAR(64) NULL DEFAULT NULL COMMENT '未结单去重键 sha256(resource_id|contact_hash)；终态置 NULL，唯一键防并发重复投诉',
  `user_id` BIGINT NOT NULL DEFAULT 0 COMMENT '提交用户 user.user_id（匿名 C 端为 0）',
  `source` VARCHAR(16) NOT NULL DEFAULT 'c_end' COMMENT '来源：c_end（C 端公开入口）/admin（后台代录）',
  `version` INT NOT NULL DEFAULT 1 COMMENT '乐观锁版本号（状态迁移原子条件）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`request_id`),
  UNIQUE KEY `uk_takedown_complaint_no` (`complaint_no`),
  UNIQUE KEY `uk_takedown_request_active_dedupe` (`dedupe_key`),
  KEY `idx_takedown_status_sla` (`status`, `sla_deadline_at`),
  KEY `idx_takedown_resource` (`resource_id`),
  KEY `idx_takedown_claim_type` (`claim_type`),
  KEY `idx_takedown_contact_hash` (`complainant_contact_hash`),
  KEY `idx_takedown_created_at` (`created_at`),
  CONSTRAINT `fk_takedown_request_resource` FOREIGN KEY (`resource_id`) REFERENCES `resource` (`resource_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='版权投诉工单（临时下架/确认下架/驳回/申诉恢复）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261217_0016_create_p3_takedown_request', 'create_p3_takedown_request');
