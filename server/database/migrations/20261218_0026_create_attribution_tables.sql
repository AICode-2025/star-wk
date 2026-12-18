-- 星辰微库 D-032 · 流量来源归因（纯 DDL + 迁移登记；不含业务数据与种子）
-- 依据：contracts/db/core-12.sql 第 19 节、contracts/admin.yaml 1.6.0-stage3、openapi.yaml 1.11.0-stage3、
--       docs/02-进度&过程管理文档/ADR-D-032-流量来源归因.md
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不删表不删列，不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--       不含 DML 回填。仅存归因字段（渠道/来源/UTM 白名单/referrer 分类/scene/脱敏 IP），不存原始 IP、UA、
--       完整 referrer URL、页面路径或任何个人信息；不改 order/user/entitlement 既有表结构。

CREATE TABLE IF NOT EXISTS `attribution_visit` (
  `visit_pk` BIGINT NOT NULL AUTO_INCREMENT COMMENT '访问记录主键',
  `visit_id` VARCHAR(64) NOT NULL COMMENT '匿名访问标识（16-32 位 [A-Za-z0-9_-]；推荐 32 位小写十六进制 UUID，兼容小程序 scene 32 字符上限）',
  `channel` VARCHAR(8) NOT NULL COMMENT '渠道：pc PC 浏览器，h5 移动 H5，mp 微信小程序，app 原生 App，web WEB SEO/GEO 出口',
  `source_type` VARCHAR(16) NOT NULL DEFAULT 'direct' COMMENT '来源类型：utm 显式 UTM 来源，referrer 外链来源分类，scene 小程序 scene 来源，direct 直接访问',
  `source` VARCHAR(64) NOT NULL DEFAULT 'direct' COMMENT '归一化来源：utm 时为白名单内 utm_source；referrer/scene 时为分类枚举（baidu/bing/doubao/deepseek/qwen/wechat/other/direct）；direct 时为 direct',
  `utm_source` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_source（白名单键 + 归一化截断，仅 [a-z0-9._-]；空表示未提供/被丢弃）',
  `utm_medium` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_medium（白名单键 + 归一化截断）',
  `utm_campaign` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'UTM utm_campaign（白名单键 + 归一化截断）',
  `referrer_source` VARCHAR(16) NOT NULL DEFAULT 'direct' COMMENT 'referrer 分类：baidu/bing/doubao/deepseek/qwen/wechat/other/direct（仅存分类，不存原始 referrer URL/host）',
  `scene` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '小程序 scene（脱敏白名单 token，仅 [A-Za-z0-9_-]；不存业务明文）',
  `carried_visit_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '跨端传递来源 visit_id（URL 查询/scene/深链携带，仅作绑定与首末触点参考，不存其他跨端标识）',
  `ip_masked` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '脱敏 IP（IPv4 掩码后一段置 0，IPv6 保留 /64 前缀；不存完整 IP）',
  `user_id` BIGINT NULL DEFAULT NULL COMMENT '绑定用户 user.user_id；NULL 表示匿名未绑定',
  `bound_at` DATETIME NULL DEFAULT NULL COMMENT '绑定用户时间；NULL 未绑定',
  `first_seen_at` DATETIME NOT NULL COMMENT '该 visit_id 首次上报时间（服务端时间，Asia/Shanghai）',
  `last_seen_at` DATETIME NOT NULL COMMENT '该 visit_id 最近上报时间（服务端时间）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`visit_pk`),
  UNIQUE KEY `uk_attribution_visit_id` (`visit_id`),
  KEY `idx_attribution_visit_user` (`user_id`, `last_seen_at`),
  KEY `idx_attribution_visit_dim` (`channel`, `source_type`, `source`, `first_seen_at`),
  KEY `idx_attribution_visit_first_seen` (`first_seen_at`),
  KEY `idx_attribution_visit_carried` (`carried_visit_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='流量归因匿名访问（D-032）';

CREATE TABLE IF NOT EXISTS `attribution_touchpoint` (
  `touch_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '触点主键',
  `user_id` BIGINT NOT NULL COMMENT '用户 user.user_id',
  `touch_type` VARCHAR(8) NOT NULL COMMENT '触点类型：first 首访（注册归因），last 末访（下单归因）',
  `visit_id` VARCHAR(64) NOT NULL COMMENT '触点对应 visit_id（逻辑引用 attribution_visit.visit_id，不建外键保留历史）',
  `channel` VARCHAR(8) NOT NULL COMMENT '渠道：pc/h5/mp/app/web',
  `source_type` VARCHAR(16) NOT NULL COMMENT '来源类型：utm/referrer/scene/direct',
  `source` VARCHAR(64) NOT NULL COMMENT '归一化来源（同 attribution_visit.source）',
  `utm_source` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_source 快照',
  `utm_medium` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_medium 快照',
  `utm_campaign` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'UTM utm_campaign 快照',
  `referrer_source` VARCHAR(16) NOT NULL DEFAULT 'direct' COMMENT 'referrer 分类快照',
  `scene` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '小程序 scene 快照',
  `occurred_at` DATETIME NOT NULL COMMENT '触点发生时间（首访取对应 visit 的 first_seen_at，末访取最近 visit 的 last_seen_at）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`touch_id`),
  UNIQUE KEY `uk_attribution_touchpoint_user_type` (`user_id`, `touch_type`),
  KEY `idx_attribution_touchpoint_visit` (`visit_id`),
  KEY `idx_attribution_touchpoint_dim` (`touch_type`, `channel`, `source_type`, `source`, `occurred_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='流量归因首末触点（D-032；每用户仅 first/last 各一条）';

CREATE TABLE IF NOT EXISTS `attribution_order` (
  `order_id` BIGINT NOT NULL COMMENT '订单 order.order_id（1:1 归因快照主键，不建外键以保留历史）',
  `user_id` BIGINT NOT NULL COMMENT '下单用户 user.user_id',
  `visit_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '下单携带或末访命中的 visit_id',
  `touch_id` BIGINT NOT NULL DEFAULT 0 COMMENT '命中的末访触点 attribution_touchpoint.touch_id（0 表示无）',
  `attribution_status` VARCHAR(16) NOT NULL DEFAULT 'attributed' COMMENT '归因状态：attributed 已归因，unattributed 未归因（无有效 visit_id 且无末访触点；报表默认排除）',
  `channel` VARCHAR(8) NOT NULL DEFAULT '' COMMENT '渠道快照：pc/h5/mp/app/web（未归因为空）',
  `source_type` VARCHAR(16) NOT NULL DEFAULT '' COMMENT '来源类型快照：utm/referrer/scene/direct（未归因为空）',
  `source` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '归一化来源快照（未归因为空）',
  `utm_source` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_source 快照',
  `utm_medium` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'UTM utm_medium 快照',
  `utm_campaign` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'UTM utm_campaign 快照',
  `referrer_source` VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'referrer 分类快照',
  `order_created_at` DATETIME NOT NULL COMMENT '订单创建时间快照（order.created_at，用于报表时间过滤/分组索引）',
  `attributed_at` DATETIME NOT NULL COMMENT '归因写入时间（订单创建事务内）',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`order_id`),
  KEY `idx_attribution_order_dim` (`channel`, `source_type`, `source`, `order_created_at`),
  KEY `idx_attribution_order_status` (`attribution_status`, `order_created_at`),
  KEY `idx_attribution_order_user` (`user_id`, `order_created_at`),
  KEY `idx_attribution_order_visit` (`visit_id`),
  KEY `idx_attribution_order_created` (`order_created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='流量归因订单快照（D-032；下单归末访，金额/状态以 order 为准）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261218_0026_create_attribution_tables', 'create_attribution_tables');
