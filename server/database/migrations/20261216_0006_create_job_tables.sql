-- 星辰微库 1A · P1 第二批：通用批量任务表 job / job_item（契约 0.2.2-stage1a A-17）
-- 依据：docs/04-架构&技术设计文档/数据字典-核心12表.md 第 28–29 节、contracts/admin.yaml 0.2.2-stage1a
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不改已冻结的核心 12 表结构；不含 app_id/tenant_id；不含种子数据。
-- 说明：
--   1) 1A 仅承载 job_type=batch_resource_pricing（批量改价/付费策略），请求内同步逐条执行并落终态；
--   2) job_item 保留 (job_id, resource_id) 唯一键；不建 resource_id → resource.resource_id 外键：
--      契约要求不存在资源记为该子项失败（error_code=40401）并落库，同时保留历史任务，外键 RESTRICT 会阻止落库/删除资源；
--      索引 idx_job_item_resource_id 保留用于按资源查询（与 P1A-43 字段口径差异见交付说明）。

-- 1. 通用批量任务
CREATE TABLE IF NOT EXISTS `job` (
  `job_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '批量任务主键',
  `job_type` VARCHAR(32) NOT NULL COMMENT '任务类型：batch_resource_pricing（新增类型须同步契约）',
  `status` VARCHAR(24) NOT NULL DEFAULT 'success' COMMENT '汇总状态：success/partial_failed/failed（异步态 pending/running 留 1B）',
  `total_count` INT NOT NULL DEFAULT 0 COMMENT '子项总数',
  `success_count` INT NOT NULL DEFAULT 0 COMMENT '成功数',
  `failed_count` INT NOT NULL DEFAULT 0 COMMENT '失败数',
  `params` JSON NULL COMMENT '任务参数快照（resource_ids/access_mode/is_paid/price_cents/reason）',
  `created_by` BIGINT NOT NULL DEFAULT 0 COMMENT '创建人 admin_user.admin_id',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`job_id`),
  KEY `idx_job_type_status` (`job_type`, `status`),
  KEY `idx_job_created_by` (`created_by`),
  KEY `idx_job_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='通用批量任务';

-- 2. 批量任务子项（每目标资源一条，唯一键 (job_id, resource_id)）
CREATE TABLE IF NOT EXISTS `job_item` (
  `item_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '子项主键',
  `job_id` BIGINT NOT NULL COMMENT '所属批量任务',
  `resource_id` BIGINT NOT NULL COMMENT '目标资源 ID',
  `status` VARCHAR(16) NOT NULL DEFAULT 'success' COMMENT '状态：success/failed',
  `retry_count` INT NOT NULL DEFAULT 0 COMMENT '已重试次数（上限 3）',
  `error_code` INT NULL DEFAULT NULL COMMENT '失败业务码（如 40401/40301/40902；成功为 NULL）',
  `error_message` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '失败原因摘要（不返回堆栈/SQL/密钥）',
  `before_value` JSON NULL COMMENT '变更前付费字段快照（access_mode/is_paid/price_cents）',
  `after_value` JSON NULL COMMENT '变更后付费字段快照',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`item_id`),
  UNIQUE KEY `uk_job_item_job_resource` (`job_id`, `resource_id`),
  KEY `idx_job_item_status` (`status`),
  KEY `idx_job_item_resource_id` (`resource_id`),
  CONSTRAINT `fk_job_item_job` FOREIGN KEY (`job_id`) REFERENCES `job` (`job_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='批量任务子项';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261216_0006_create_job_tables', 'create_job_tables');
