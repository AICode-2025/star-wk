-- 星辰微库 D-027 · 微信小程序审核合规拦截（纯 DDL + 迁移登记；不含业务数据与规则种子）
-- 依据：contracts/db/core-12.sql 第 15 节、contracts/admin.yaml 1.2.0-stage3、openapi.yaml 1.9.0-stage3、
--       docs/02-进度&过程管理文档/ADR-D-027-小程序审核合规拦截.md
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含规则种子数据（规则由后台 CRUD 维护或后续 db:seed 按运营清单写入）；默认仅作用 mp 渠道。

-- 1. 合规规则库（本地可配置；预留外部内容安全引擎适配值）
CREATE TABLE IF NOT EXISTS `compliance_rule` (
  `rule_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '合规规则主键',
  `code` VARCHAR(64) NOT NULL COMMENT '规则稳定编码（唯一，如 forbidden_qrcode）',
  `name` VARCHAR(128) NOT NULL COMMENT '规则名称',
  `rule_type` VARCHAR(32) NOT NULL COMMENT '规则类型：keyword 关键词，regex 正则，category 品类，external_link 外链，qrcode 二维码，induced_share 诱导分享，medical_finance 医疗/金融承诺，other 其他',
  `severity` VARCHAR(16) NOT NULL DEFAULT 'warn' COMMENT '严重级别：hard 硬拦截（不可放行），warn 灰区警告（超管可带理由放行）',
  `applies_to` VARCHAR(16) NOT NULL DEFAULT 'all' COMMENT '适用内容：all 全部，resource 仅资源，article 仅资讯/周报',
  `match_field` VARCHAR(32) NOT NULL DEFAULT 'all' COMMENT '匹配字段：all/title/summary/content/extra/url/tags',
  `pattern` TEXT NULL COMMENT '匹配模式（关键词、正则或 JSON 片段；按 rule_type 解释）',
  `params` JSON NULL COMMENT '规则扩展参数（品类词表、重复阈值、正则 flags 等）',
  `channel` VARCHAR(16) NOT NULL DEFAULT 'mp' COMMENT '作用渠道：默认 mp（小程序）；APP/H5/WEB 不受影响（D-027）',
  `engine` VARCHAR(16) NOT NULL DEFAULT 'local' COMMENT '规则来源/引擎：local 本地规则库；预留 tencent_cloud/wechat_sec 适配值，首版不接外部依赖',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 enabled，0 disabled',
  `version` INT NOT NULL DEFAULT 1 COMMENT '规则版本（创建为 1；每次更新 +1，用于重扫与扫描快照）',
  `description` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '规则说明/运营备注',
  `created_by` BIGINT NOT NULL DEFAULT 0 COMMENT '创建人 admin_user.admin_id（0 为系统种子）',
  `updated_by` BIGINT NOT NULL DEFAULT 0 COMMENT '最近更新人 admin_user.admin_id（0 为系统）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`rule_id`),
  UNIQUE KEY `uk_compliance_rule_code` (`code`),
  KEY `idx_compliance_rule_channel_status` (`channel`, `status`, `severity`),
  KEY `idx_compliance_rule_type` (`rule_type`),
  KEY `idx_compliance_rule_updated_at` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='合规规则库（D-027）';

-- 2. 合规扫描记录（发布前同步扫描 / 手动扫描 / 重扫）
CREATE TABLE IF NOT EXISTS `compliance_scan` (
  `scan_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '合规扫描主键',
  `target_type` VARCHAR(16) NOT NULL COMMENT '目标类型：resource 资源，article 资讯/周报',
  `target_id` BIGINT NOT NULL COMMENT '目标 ID（resource.resource_id 或 article.article_id）',
  `channel` VARCHAR(16) NOT NULL DEFAULT 'mp' COMMENT '扫描渠道：默认 mp（小程序）',
  `trigger_type` VARCHAR(16) NOT NULL DEFAULT 'publish' COMMENT '触发来源：publish 发布前同步检查，batch_publish 批量发布逐条，manual 手动扫描，rescan_rule 规则更新后重扫',
  `engine` VARCHAR(16) NOT NULL DEFAULT 'local' COMMENT '扫描引擎：local 本地规则库；预留 tencent_cloud/wechat_sec 适配位',
  `rule_version` INT NOT NULL DEFAULT 0 COMMENT '扫描时生效规则集版本快照（参与扫描规则的最大 version）',
  `result` VARCHAR(16) NOT NULL COMMENT '扫描结果：pass 通过，warn 灰区警告，block 硬拦截',
  `hard_hit_count` INT NOT NULL DEFAULT 0 COMMENT 'hard 级命中条数',
  `warn_hit_count` INT NOT NULL DEFAULT 0 COMMENT 'warn 级命中条数',
  `operator_id` BIGINT NOT NULL DEFAULT 0 COMMENT '触发管理员 admin_user.admin_id（0 为系统/发布链路）',
  `request_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '关联请求 ID（与日志/审计 request_id 一致）',
  `scanned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '扫描时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`scan_id`),
  KEY `idx_compliance_scan_target` (`target_type`, `target_id`, `channel`, `scan_id`),
  KEY `idx_compliance_scan_result` (`result`, `scanned_at`),
  KEY `idx_compliance_scan_trigger` (`trigger_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='合规扫描记录（D-027）';

-- 3. 合规命中明细（扫描结果按规则命中逐条留痕，快照规则编码/级别）
CREATE TABLE IF NOT EXISTS `compliance_hit` (
  `hit_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '合规命中明细主键',
  `scan_id` BIGINT NOT NULL COMMENT '所属扫描 compliance_scan.scan_id',
  `target_type` VARCHAR(16) NOT NULL COMMENT '目标类型：resource/article',
  `target_id` BIGINT NOT NULL COMMENT '目标 ID',
  `rule_id` BIGINT NULL DEFAULT NULL COMMENT '命中规则 ID（逻辑引用 compliance_rule.rule_id；外部适配命中可为 NULL）',
  `rule_code` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '规则编码快照（规则后续改名/删除仍可追溯）',
  `rule_type` VARCHAR(32) NOT NULL COMMENT '规则类型快照',
  `severity` VARCHAR(16) NOT NULL COMMENT '严重级别快照：hard/warn',
  `field_name` VARCHAR(32) NOT NULL COMMENT '命中字段：title/summary/content/extra.link_url/tags 等',
  `matched_snippet` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '命中片段（截断/脱敏摘要，不存全文与密钥）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`hit_id`),
  KEY `idx_compliance_hit_scan` (`scan_id`),
  KEY `idx_compliance_hit_rule` (`rule_id`, `created_at`),
  CONSTRAINT `fk_compliance_hit_scan` FOREIGN KEY (`scan_id`) REFERENCES `compliance_scan` (`scan_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='合规命中明细（D-027）';

-- 4. 内容/渠道合规状态与原因（按 target+channel 聚合最新结果；超管放行落 overridden）
CREATE TABLE IF NOT EXISTS `content_compliance_state` (
  `target_type` VARCHAR(16) NOT NULL COMMENT '目标类型：resource/article',
  `target_id` BIGINT NOT NULL COMMENT '目标 ID',
  `channel` VARCHAR(16) NOT NULL DEFAULT 'mp' COMMENT '渠道：默认 mp（小程序）',
  `status` VARCHAR(16) NOT NULL DEFAULT 'not_scanned' COMMENT '合规状态：not_scanned 未扫描，pass 通过，warn 灰区警告，block 硬拦截，overridden 超管带理由放行',
  `reason` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '状态原因摘要（命中规则编码/级别摘要，不存全文）',
  `latest_scan_id` BIGINT NULL DEFAULT NULL COMMENT '最近一次扫描 compliance_scan.scan_id',
  `rule_version` INT NOT NULL DEFAULT 0 COMMENT '最近扫描规则版本快照',
  `hit_count` INT NOT NULL DEFAULT 0 COMMENT '最近扫描命中条数',
  `overridden_by` BIGINT NOT NULL DEFAULT 0 COMMENT '放行人 admin_user.admin_id（0 未放行）',
  `override_reason` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '超管放行理由（仅 warn 可放行，写审计）',
  `overridden_at` DATETIME NULL DEFAULT NULL COMMENT '放行时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`target_type`, `target_id`, `channel`),
  KEY `idx_content_compliance_state_status` (`channel`, `status`),
  KEY `idx_content_compliance_state_scan` (`latest_scan_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='内容/渠道合规状态与原因（D-027）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0022_create_compliance_tables', 'create_compliance_tables');
