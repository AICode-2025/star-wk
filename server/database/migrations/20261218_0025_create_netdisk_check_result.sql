-- 星辰微库 D-030 · 网盘公开分享链接失效检测结果（纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：contracts/db/core-12.sql 第 18 节、contracts/admin.yaml 1.5.0-stage3、
--       docs/02-进度&过程管理文档/ADR-D-030-网盘链接失效检测.md
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含 DML 回填。任务与子项复用 job/job_item（job_type=netdisk_check），本表仅存每个资源外链的最近检测结果与人工处理状态；
--       不存原始 URL/提取码（只存 link_hash/link_host），错误摘要脱敏。

CREATE TABLE IF NOT EXISTS `netdisk_check_result` (
  `result_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '网盘检测结果主键',
  `resource_id` BIGINT NOT NULL COMMENT '目标资源 resource.resource_id（逻辑引用，不建外键以保留历史结果）',
  `link_hash` CHAR(64) NOT NULL COMMENT '规范化外链 URL（小写 scheme/host、去尾点、去 fragment）的 SHA-256；不存原始 URL/提取码',
  `link_host` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '外链 host（小写去尾点，最多 128 字符）',
  `platform` VARCHAR(16) NOT NULL COMMENT '网盘平台：baidu 百度网盘，aliyun 阿里云盘，quark 夸克，pan123 123 云盘，tianyi 天翼云盘，xunlei 迅雷云盘',
  `status` VARCHAR(24) NOT NULL DEFAULT 'unknown' COMMENT '最近检测状态：valid 有效，invalid 失效，password_required 需提取码，unknown 无法判定，rate_limited 平台限流',
  `http_status` INT NULL DEFAULT NULL COMMENT '最近一次探测 HTTP 状态码（无响应为 NULL）',
  `error_summary` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '最近一次 HTTP/适配器错误摘要（脱敏，不含原始 URL/提取码/堆栈，最长 255 字符）',
  `adapter_version` VARCHAR(16) NOT NULL DEFAULT '' COMMENT '执行检测的适配器版本快照（用于结果溯源与灰度）',
  `last_checked_at` DATETIME NOT NULL COMMENT '最近检测时间',
  `last_job_id` BIGINT NOT NULL DEFAULT 0 COMMENT '最近关联 job.job_id（0 表示无任务关联/历史初始化）',
  `last_item_id` BIGINT NOT NULL DEFAULT 0 COMMENT '最近关联 job_item.item_id（0 表示无任务关联/历史初始化）',
  `handle_status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '人工处理状态：pending 待处理，ignored 已忽略，offlined 已下线',
  `handled_by` BIGINT NOT NULL DEFAULT 0 COMMENT '人工处理人 admin_user.admin_id（0 未处理）',
  `handled_at` DATETIME NULL DEFAULT NULL COMMENT '人工处理时间',
  `handle_reason` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '人工处理备注（写审计，脱敏）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`result_id`),
  UNIQUE KEY `uk_netdisk_check_result_link` (`resource_id`, `link_hash`),
  KEY `idx_netdisk_check_result_status` (`status`, `last_checked_at`),
  KEY `idx_netdisk_check_result_platform` (`platform`, `status`),
  KEY `idx_netdisk_check_result_handle` (`handle_status`, `status`),
  KEY `idx_netdisk_check_result_job` (`last_job_id`),
  KEY `idx_netdisk_check_result_checked` (`last_checked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='网盘公开分享链接检测结果（D-030）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0025_create_netdisk_check_result', 'create_netdisk_check_result');
