-- 星辰微库 D-028 · WEB 发布事件 outbox（纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：contracts/db/core-12.sql 第 17 节、contracts/admin.yaml 1.3.0-stage3、openapi.yaml 1.10.0-stage3、
--       docs/02-进度&过程管理文档/ADR-D-028-WEB-SEO-GEO发布出口.md
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       发布/下线/改标题在同一事务写事件，worker 增量更新 web/ 静态产物，失败按 next_retry_at 重试并告警。

CREATE TABLE IF NOT EXISTS `web_publish_event` (
  `event_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '事件主键',
  `event_key` VARCHAR(128) NOT NULL COMMENT '幂等键（内容类型:目标ID:事件类型:内容版本/请求指纹；唯一）',
  `content_type` VARCHAR(16) NOT NULL COMMENT '内容类型：resource/article/weekly',
  `target_type` VARCHAR(16) NOT NULL COMMENT '目标表：resource/article',
  `target_id` BIGINT NOT NULL COMMENT '目标 ID',
  `event_type` VARCHAR(24) NOT NULL COMMENT '事件类型：publish 发布，offline 下线，update 已发布内容更新（含改标题/摘要/正文/分类标签），slug_change 覆盖 slug，delete 删除',
  `slug` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '事件发生时 slug（旧 slug 下线或新 slug 上线）',
  `previous_slug` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'slug 变更前旧值（用于生成 301 重定向；无变更为空）',
  `payload` JSON NULL COMMENT '增量载荷快照（affected_paths/action/content_version 等；不含内部合规与密钥字段）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '状态：pending/running/success/failed',
  `retry_count` INT NOT NULL DEFAULT 0 COMMENT '已重试次数',
  `max_retries` INT NOT NULL DEFAULT 5 COMMENT '最大重试次数（达到后保持 failed 并告警）',
  `next_retry_at` DATETIME NULL DEFAULT NULL COMMENT '下次重试时间（指数退避：1m/5m/30m/2h/6h）',
  `error_message` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '最近一次失败原因（脱敏，不含密钥/堆栈）',
  `alerted_at` DATETIME NULL DEFAULT NULL COMMENT '告警记录时间（达到重试上限或首次失败告警；NULL 未告警）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`event_id`),
  UNIQUE KEY `uk_web_publish_event_key` (`event_key`),
  KEY `idx_web_publish_event_status_next` (`status`, `next_retry_at`),
  KEY `idx_web_publish_event_target` (`target_type`, `target_id`, `event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='WEB 发布事件 outbox（D-028）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0024_create_web_publish_event', 'create_web_publish_event');
