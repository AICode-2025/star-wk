-- 星辰微库 · 内容中台 DDL（阶段一）：内容切片表
-- 依据：docs/05-开发文档/内容中台开发交接-20261222.md §1.2 / §1.3（T2 内容切片；§二阶段二"切块 + 检索 + AI 生成"）
-- 约束：
--   幂等（CREATE TABLE IF NOT EXISTS + INSERT IGNORE 登记 schema_migrations）；
--   不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--   FULLTEXT ... WITH PARSER ngram（MySQL 8 官方支持），中文分词粒度由 MySQL ngram_token_size 控制；
--   embedding 列用 BLOB 存储原始二进制向量（FLOAT32 拼接，维度由切块策略/AI Provider 决定），
--     不用 MySQL VECTOR 原生类型（仅 MySQL 8.4+ 或企业版支持，可移植性差）；PHP 读回后 unpack('f*') 还原算余弦；
--   段落级引用：归属文档 id、字节偏移起止（content_text 的 UTF-8 字节偏移）、分片序号、分片规则版本、内容 hash。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) DROP TABLE `content_slice`;
--   2) DELETE FROM `schema_migrations` WHERE `version` = '20261222_0039_create_content_slice';

CREATE TABLE IF NOT EXISTS `content_slice` (
  `id`              BIGINT       NOT NULL AUTO_INCREMENT  COMMENT '切片主键',
  `document_id`     BIGINT       NOT NULL                 COMMENT '归属 content_document.id',
  `chunk_seq`       INT          NOT NULL DEFAULT 0       COMMENT '分片序号（同一 document_id 内从 0 或 1 起，按切块顺序）',
  `chunk_strategy`  VARCHAR(16)  NOT NULL DEFAULT 'v1'    COMMENT '切块规则版本号（v1/v2... 用于后续切块策略切换，切后新写入用新版本）',
  `text`            MEDIUMTEXT   NOT NULL                 COMMENT '切片文本（段落级；UTF-8）',
  `content_hash`    CHAR(64)     NOT NULL                 COMMENT '切片文本 sha256 十六进制（同文档内去重）',
  `offset_start`    INT          NOT NULL DEFAULT 0       COMMENT '在 content_document.content_text 中的 UTF-8 字节偏移起点（含）',
  `offset_end`      INT          NOT NULL DEFAULT 0       COMMENT '在 content_document.content_text 中的 UTF-8 字节偏移终点（不含）',
  `tokens_count`    INT          NOT NULL DEFAULT 0       COMMENT 'token 数（由切块策略统计；无 token 模型时按字符数兜底）',
  `embedding`       BLOB         NULL                     COMMENT '向量嵌入（FLOAT32 小端字节拼接；维度由 Provider 决定，如 1024/1536；无向量模型时为 NULL）',
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_content_slice_doc_seq` (`document_id`, `chunk_seq`),
  KEY `idx_content_slice_doc_hash` (`document_id`, `content_hash`),
  FULLTEXT KEY `ft_content_slice_text` (`text`) WITH PARSER ngram
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='内容切片（切块后段落级载体；ngram 全文索引 + BLOB 向量，PHP 算余弦）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261222_0039_create_content_slice', 'create_content_slice');
