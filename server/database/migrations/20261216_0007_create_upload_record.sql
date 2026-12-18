-- 星辰微库 1A · P1 第三批：上传回调就绪凭据表 upload_record（契约 0.2.2-stage1a P1-6/A-27）
-- 依据：docs/04-架构&技术设计文档/数据字典-核心12表.md 第 27 节、contracts/admin.yaml 0.2.2-stage1a
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不改已冻结的核心 12 表结构；不含 app_id/tenant_id；不含种子数据。
-- 说明：
--   1) POST /uploads/callback 校验通过后写入/更新为 status=ready；
--   2) 资源创建/更新 assets[] 仅可引用 storage_key 命中本表 status=ready 的记录；
--   3) 汇总字段（storage_provider/mime_type/size_bytes/checksum_sha256/original_name）由服务端回调回填。

CREATE TABLE IF NOT EXISTS `upload_record` (
  `upload_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '上传记录主键',
  `storage_key` VARCHAR(512) NOT NULL COMMENT '服务端签名预分配的对象 key（唯一）',
  `storage_provider` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '存储供应商：cos/local/oss/qiniu（1A 使用 cos/local）',
  `mime_type` VARCHAR(128) NOT NULL DEFAULT '' COMMENT '校验后的 MIME 类型',
  `size_bytes` BIGINT NOT NULL DEFAULT 0 COMMENT '实际文件大小（字节）',
  `checksum_sha256` CHAR(64) NOT NULL DEFAULT '' COMMENT '实际文件 SHA-256（小写十六进制）',
  `original_name` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '原始文件名',
  `status` VARCHAR(16) NOT NULL DEFAULT 'uploading' COMMENT '状态：uploading/ready/failed（回调校验通过置 ready）',
  `uploaded_by` BIGINT NOT NULL DEFAULT 0 COMMENT '上传管理员 admin_user.admin_id',
  `callback_at` DATETIME NULL DEFAULT NULL COMMENT '回调校验通过时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`upload_id`),
  UNIQUE KEY `uk_upload_record_storage_key` (`storage_key`),
  KEY `idx_upload_record_checksum_status` (`checksum_sha256`, `status`),
  KEY `idx_upload_record_uploaded_by` (`uploaded_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='上传记录（回调就绪凭据）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261216_0007_create_upload_record', 'create_upload_record');
