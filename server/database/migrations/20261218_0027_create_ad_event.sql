-- 星辰微库 D-034 · 小程序流量主广告事件表（纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：contracts/db/core-12.sql 第 20 节、contracts/admin.yaml 1.8.0-stage3、openapi.yaml 1.12.0-stage3、
--       docs/02-进度&过程管理文档/ADR-D-034-小程序流量主广告位配置.md
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含 DML 回填。广告位配置复用既有 setting 表（key=ad_slots, type=json），不新建配置表；
--       本表只记曝光/激励/降级事件用于每日频控与 D-032 visit_id 归因；不记收益金额（以微信后台为准），
--       不存 IP、UA、设备指纹或任何个人信息；不改 entitlement/order 等既有表结构。

CREATE TABLE IF NOT EXISTS `ad_event` (
  `event_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '广告事件主键',
  `dedup_key` VARCHAR(160) NULL DEFAULT NULL COMMENT '幂等/去重键（如 reward_complete:<slot>:<resource_id>:<actor>:<yyyymmdd>；NULL 不参与唯一去重；保证同一用户/设备同一资源同一位置自然日激励解锁只计 1 次）',
  `slot` VARCHAR(32) NOT NULL COMMENT '广告位位置编码：reward_download/reward_netdisk/banner_resource_list/banner_resource_detail/interstitial_transition/native_resource_list',
  `ad_type` VARCHAR(16) NOT NULL COMMENT '广告形态：reward_video/banner/interstitial/native',
  `event_type` VARCHAR(24) NOT NULL COMMENT '事件类型：exposure 曝光，reward_complete 激励视频完整观看并发奖，reward_abandon 激励视频中途退出未发奖，load_fail 加载失败/无填充，fallback 降级放行（未配置/超频/失败直放）',
  `visit_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'D-032 匿名访问标识（逻辑关联 attribution_visit.visit_id，不建外键；用于归因关联渠道/来源）',
  `channel` VARCHAR(8) NOT NULL COMMENT '归因渠道：pc/h5/mp/app/web（同 D-032 AttributionChannel）',
  `user_id` BIGINT NULL DEFAULT NULL COMMENT '登录用户 user.user_id；NULL 表示匿名',
  `device_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '匿名设备标识（客户端生成的 16-32 位 [A-Za-z0-9_-] 随机串，本地持久化；非硬件指纹，不存 IP/UA）',
  `resource_id` BIGINT NOT NULL DEFAULT 0 COMMENT '关联资源 resource.resource_id（0 表示不绑定具体资源，如列表 Banner/原生模板）',
  `reason` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '降级/失败原因（仅 load_fail/fallback 使用：not_configured/no_fill/load_fail/timeout/frequency_limit/already_unlocked 等；脱敏）',
  `occurred_at` DATETIME NOT NULL COMMENT '事件发生时间（服务端接收时间，Asia/Shanghai；用于按自然日频控）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`event_id`),
  UNIQUE KEY `uk_ad_event_dedup` (`dedup_key`),
  KEY `idx_ad_event_slot_time` (`slot`, `event_type`, `occurred_at`),
  KEY `idx_ad_event_user_time` (`user_id`, `occurred_at`),
  KEY `idx_ad_event_device_time` (`device_id`, `occurred_at`),
  KEY `idx_ad_event_resource_time` (`resource_id`, `slot`, `occurred_at`),
  KEY `idx_ad_event_visit` (`visit_id`),
  KEY `idx_ad_event_channel_time` (`channel`, `occurred_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='广告曝光与频控事件（D-034）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0027_create_ad_event', 'create_ad_event');
