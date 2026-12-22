-- 星辰微库 · 内容中台 DDL（阶段一）：AI 生成任务表
-- 依据：docs/05-开发文档/内容中台开发交接-20261222.md §1.2 / §1.3（T3 AI 生成任务；§二阶段二"AI 生成 → 人工审核"）
-- 约束：
--   幂等（CREATE TABLE IF NOT EXISTS + INSERT IGNORE 登记 schema_migrations）；
--   不执行 DROP/TRUNCATE/DELETE；不含 app_id/tenant_id；
--   status 生成态：pending → running → succeeded/failed；失败可 retry 后再次 running；
--   audit_status 审核态：pending → approved/rejected/withdrawn；审核必须 succeeded 后才能进行；
--   prompt_version / prompt 原文落表（AI 出问题时可复现与审计）；
--   slice_ids JSON 记本次输入切片，reference_slices JSON 记生成正文的引用片段 id；
--   错误信息按规范分 error_code（422/42218 等业务码或 Provider 映射）与 error_message。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) DROP TABLE `generation_task`;
--   2) DELETE FROM `schema_migrations` WHERE `version` = '20261222_0040_create_generation_task';

CREATE TABLE IF NOT EXISTS `generation_task` (
  `id`              BIGINT       NOT NULL AUTO_INCREMENT  COMMENT '生成任务主键',
  `document_id`     BIGINT       NOT NULL                 COMMENT '归属 content_document.id',
  `provider`        VARCHAR(32)  NOT NULL                 COMMENT 'AI Provider 标识：bailian 阿里百炼 / deepseek 深度求索 / doubao 豆包；（服务端适配层可切换；不可绑具体 SDK）',
  `model`           VARCHAR(64)  NOT NULL                 COMMENT '模型 ID（如 deepseek-chat / doubao-pro-32k；由 Provider 侧配置）',
  `prompt_version`  VARCHAR(16)  NOT NULL DEFAULT 'v1'    COMMENT '提示词模板版本号（v1/v2... 用于后续模板迭代）',
  `prompt_text`     MEDIUMTEXT   NULL                     COMMENT '本次实际发送给模型的完整 prompt（原始输入 + 模板拼装后的成品；便于复现）',
  `slice_ids`       JSON         NULL                     COMMENT '输入切片 ID 数组（content_slice.id 列表；服务端切块时由后端组装）',
  `reference_slices` JSON        NULL                     COMMENT '生成正文明确引用的切片 ID 数组（结果侧由模型标注或后处理抽取；用于溯源）',
  `status`          VARCHAR(16)  NOT NULL DEFAULT 'pending' COMMENT '生成状态：pending 待运行 / running 运行中 / succeeded 成功 / failed 失败',
  `audit_status`    VARCHAR(16)  NOT NULL DEFAULT 'pending' COMMENT '审核状态：pending 待审核 / approved 已通过 / rejected 已拒绝 / withdrawn 已撤回（仅 succeeded 可进入审核）',
  `result_text`     MEDIUMTEXT   NULL                     COMMENT '生成正文（succeeded 时必填；审核阶段会做二次编辑，最终内容写 article.content_md）',
  `result_meta`     JSON         NULL                     COMMENT '生成元信息：token 数、finish_reason、Provider 返回原始 payload 摘要等',
  `duration_ms`     INT          NULL                     COMMENT '本次 Provider 调用耗时（毫秒，running→succeeded/failed 时写入）',
  `retry_count`     INT          NOT NULL DEFAULT 0       COMMENT '重试次数（每次 retry 自增；上限由业务配置控制）',
  `error_code`      VARCHAR(32)  NULL DEFAULT NULL        COMMENT '失败错误码（业务码或 Provider 映射：422/42218 Provider 未配置 / 429 Provider 限流 / Provider 原生错误码；成功为 NULL）',
  `error_message`   VARCHAR(1000) NULL DEFAULT NULL       COMMENT '失败错误信息（脱敏；不回显 Provider 密钥或堆栈）',
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_gen_task_doc_status` (`document_id`, `status`, `audit_status`),
  KEY `idx_gen_task_created_at` (`created_at`),
  KEY `idx_gen_task_provider_model` (`provider`, `model`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='AI 生成任务（Provider 适配层调用 + 审核状态机；结果落 article）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261222_0040_create_generation_task', 'create_generation_task');
