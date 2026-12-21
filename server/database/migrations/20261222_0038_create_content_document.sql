-- 星辰微库 · 内容中台 DDL（阶段一）：内容文档表
-- 依据：docs/05-开发文档/内容中台开发交接-20261222.md §1.2 / §1.3（T1 内容文档）
-- 约束：
--   幂等（CREATE TABLE IF NOT EXISTS + INSERT IGNORE 登记 schema_migrations）；
--   不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--   source_id 为区分大小写的外部唯一标识，用 ascii_bin；
--   status 为生命周期：draft → slicing → sliced → generating → generated → archived。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) DROP TABLE `content_document`;
--   2) DELETE FROM `schema_migrations` WHERE `version` = '20261222_0038_create_content_document';

CREATE TABLE IF NOT EXISTS `content_document` (
  `id`             BIGINT       NOT NULL AUTO_INCREMENT  COMMENT '内容文档主键',
  `source_type`    VARCHAR(32)  NOT NULL                 COMMENT '来源类型：biji 得到大脑 / feishu 飞书云文档（本轮空壳）/ local_upload 本地上传 / manual 后台手工',
  `source_id`      VARCHAR(255) NOT NULL                 COMMENT '来源外部唯一标识（biji 为知识节点 ID 字符串；local_upload 为上传记录 key 或本表幂等键；ascii 大小写敏感）',
  `source_url`     VARCHAR(1024) NULL DEFAULT NULL        COMMENT '来源原始 URL（可选，biji 笔记链接或本地文件原始 key）',
  `title`          VARCHAR(512) NOT NULL DEFAULT ''      COMMENT '标题/笔记标题',
  `summary`        VARCHAR(1000) NOT NULL DEFAULT ''     COMMENT '摘要（AI/解析器生成；空表示未生成）',
  `content_text`   MEDIUMTEXT   NOT NULL                 COMMENT '解析后的纯文本正文（原始来源经转码/去格式化后的文本）',
  `media_type`     VARCHAR(16)  NOT NULL DEFAULT 'text'  COMMENT '媒体类型：text 纯文本 / image 图文 / pdf PDF / word Word（音视频本轮不做，枚举预留）',
  `word_count`     INT          NOT NULL DEFAULT 0       COMMENT '正文词数（中文按字符计）',
  `extra`          JSON         NULL                     COMMENT '扩展元数据：解析配置、原始来源 payload、AI 生成摘要来源、外部同步时间等',
  `status`         VARCHAR(16)  NOT NULL DEFAULT 'draft' COMMENT '生命周期：draft 草稿 / slicing 切块中 / sliced 已切块 / generating 生成中 / generated 已生成 / archived 已归档',
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_content_document_source` (`source_type`, `source_id`),
  KEY `idx_content_document_status_created` (`status`, `created_at`),
  KEY `idx_content_document_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='内容文档（来源接入后解析成纯文本的原始/中间载体）';

-- 强制 source_id 使用区分大小写的排序（ascii_bin），覆盖 utf8mb4_0900_ai_ci 的默认忽略大小写行为
SET @has_source_id_bin := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_document'
    AND COLUMN_NAME = 'source_id' AND COLLATION_NAME = 'ascii_bin'
);
SET @ddl := IF(@has_source_id_bin = 0,
  'ALTER TABLE `content_document` MODIFY COLUMN `source_id` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT ''来源外部唯一标识（biji 为知识节点 ID 字符串；local_upload 为上传记录 key 或本表幂等键；ascii 大小写敏感）''',
  'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261222_0038_create_content_document', 'create_content_document');
