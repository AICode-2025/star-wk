-- 星辰微库 · 内容中台 DDL（阶段一）：分发记录表
-- 依据：docs/05-开发文档/内容中台开发交接-20261222.md §1.2 / §1.3（T4 分发记录；§二阶段三"渠道分发"）
-- 约束：
--   幂等（CREATE TABLE IF NOT EXISTS + INSERT IGNORE 登记 schema_migrations）；
--   不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--   channel 枚举（渠道适配器实现：自有 H5/小程序/App、微博、第三方网关；微博权限/第三方网关未到时适配器只留壳）；
--   同一 generation_task_id + channel 组合唯一（幂等：同一内容同一渠道只能发一次）；
--   status：pending 待分发 → published 已发布 / failed 失败；已 published 可 revoked；
--   external_id / external_url 存第三方平台返回的发布标识；
--   失败重试次数 retry_count，上限由业务配置控制。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) DROP TABLE `distribution_record`;
--   2) DELETE FROM `schema_migrations` WHERE `version` = '20261222_0041_create_distribution_record';

CREATE TABLE IF NOT EXISTS `distribution_record` (
  `id`                BIGINT       NOT NULL AUTO_INCREMENT  COMMENT '分发记录主键',
  `generation_task_id` BIGINT      NOT NULL                 COMMENT '归属 generation_task.id（审核通过后才能分发）',
  `channel`           VARCHAR(32)  NOT NULL                 COMMENT '渠道：h5 自有 H5 / wechat_miniapp 微信小程序 / app 自有 App / weibo 微博官方开放平台 / third_party_gateway 第三方分发网关',
  `external_platform` VARCHAR(64)  NOT NULL DEFAULT ''      COMMENT '外部平台标识（channel=third_party_gateway 时具体网关 ID；其余留空）',
  `external_id`       VARCHAR(255) NOT NULL DEFAULT ''      COMMENT '第三方平台返回的发布 ID（如微博 status_id / 第三方网关 post_id；为空表示尚未成功发布到外部）',
  `external_url`      VARCHAR(1024) NOT NULL DEFAULT ''     COMMENT '第三方平台发布后的可访问 URL（为空表示外部未返回）',
  `status`            VARCHAR(16)  NOT NULL DEFAULT 'pending' COMMENT '分发状态：pending 待分发 / published 已发布 / failed 失败 / revoked 已撤回',
  `error_code`        VARCHAR(32)  NULL DEFAULT NULL        COMMENT '失败错误码（422/42218 渠道未配置 / 429 限流 / 第三方平台错误码；成功为 NULL）',
  `error_message`     VARCHAR(1000) NULL DEFAULT NULL       COMMENT '失败/撤回原因（脱敏；不回显第三方密钥或堆栈）',
  `retry_count`       INT          NOT NULL DEFAULT 0       COMMENT '分发重试次数（每次 retry 自增；上限由业务配置控制）',
  `published_at`      DATETIME     NULL DEFAULT NULL        COMMENT '首次成功发布时间（published 时写入；后续撤回不覆盖）',
  `revoked_at`        DATETIME     NULL DEFAULT NULL        COMMENT '撤回时间（revoked 时写入）',
  `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_dist_gen_channel` (`generation_task_id`, `channel`),
  KEY `idx_dist_status_created` (`status`, `created_at`),
  KEY `idx_dist_published_at` (`published_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='分发记录（渠道适配器写入；同一内容同一渠道唯一；审核通过后才能分发）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261222_0041_create_distribution_record', 'create_distribution_record');
