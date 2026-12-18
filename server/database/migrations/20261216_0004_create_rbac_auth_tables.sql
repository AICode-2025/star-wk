-- 星辰微库 1A · p1a_auth：RBAC、管理端会话与登录防护表
-- 依据：docs/04-架构&技术设计文档/总体架构与数据模型.md §4.6、docs/05-开发文档/开发规范与接口约定.md §3.2、contracts/admin.yaml
-- 约束：幂等（CREATE TABLE IF NOT EXISTS）；不改已冻结的核心 12 表；不含 app_id/tenant_id；不含种子数据。

-- 1. 后台角色（数据范围：self/category/all；is_builtin 标记内置角色）
CREATE TABLE IF NOT EXISTS `role` (
  `role_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '角色主键',
  `name` VARCHAR(64) NOT NULL COMMENT '角色名称',
  `description` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '角色说明',
  `data_scope` VARCHAR(16) NOT NULL DEFAULT 'self' COMMENT '数据范围：self/category/all',
  `is_builtin` TINYINT NOT NULL DEFAULT 0 COMMENT '是否内置角色：1 是，0 否',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态：1 启用，0 禁用',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`role_id`),
  UNIQUE KEY `uk_role_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='后台角色';

-- 2. 权限码（perm_code 全局唯一）
CREATE TABLE IF NOT EXISTS `permission` (
  `permission_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '权限主键',
  `perm_code` VARCHAR(64) NOT NULL COMMENT '权限码：domain.action',
  `name` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '权限名称',
  `module` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '所属模块',
  `description` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '权限说明',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`permission_id`),
  UNIQUE KEY `uk_perm_code` (`perm_code`),
  KEY `idx_module` (`module`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='后台权限码';

-- 3. 角色-权限关联
CREATE TABLE IF NOT EXISTS `role_permission` (
  `role_id` BIGINT NOT NULL COMMENT '角色 ID',
  `permission_id` BIGINT NOT NULL COMMENT '权限 ID',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`role_id`, `permission_id`),
  KEY `idx_rp_permission` (`permission_id`),
  CONSTRAINT `fk_role_permission_role` FOREIGN KEY (`role_id`) REFERENCES `role` (`role_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_role_permission_permission` FOREIGN KEY (`permission_id`) REFERENCES `permission` (`permission_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色权限关联';

-- 4. 管理员-角色关联
CREATE TABLE IF NOT EXISTS `user_role` (
  `admin_id` BIGINT NOT NULL COMMENT '管理员 ID',
  `role_id` BIGINT NOT NULL COMMENT '角色 ID',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`admin_id`, `role_id`),
  KEY `idx_ur_role` (`role_id`),
  CONSTRAINT `fk_user_role_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_user` (`admin_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_user_role_role` FOREIGN KEY (`role_id`) REFERENCES `role` (`role_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='管理员角色关联';

-- 5. 角色数据范围-指定分类（resource_category 尚未建模，暂不设外键；契约暂未暴露 category_ids 字段）
CREATE TABLE IF NOT EXISTS `role_category` (
  `role_id` BIGINT NOT NULL COMMENT '角色 ID',
  `category_id` BIGINT NOT NULL COMMENT '指定分类 ID',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`role_id`, `category_id`),
  KEY `idx_rc_category` (`category_id`),
  CONSTRAINT `fk_role_category_role` FOREIGN KEY (`role_id`) REFERENCES `role` (`role_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色数据范围指定分类';

-- 6. 管理员扩展资料（display_name / last_login_at 不修改已冻结的 admin_user 表）
CREATE TABLE IF NOT EXISTS `admin_profile` (
  `admin_id` BIGINT NOT NULL COMMENT '管理员 ID',
  `display_name` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '显示名',
  `last_login_at` DATETIME NULL DEFAULT NULL COMMENT '最近登录时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`admin_id`),
  CONSTRAINT `fk_admin_profile_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_user` (`admin_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='管理员扩展资料';

-- 7. 管理端 Session（session_id 保存令牌 SHA-256 摘要，不存明文令牌）
CREATE TABLE IF NOT EXISTS `admin_session` (
  `session_id` CHAR(64) NOT NULL COMMENT 'Session 令牌 SHA-256 摘要',
  `admin_id` BIGINT NOT NULL COMMENT '管理员 ID',
  `csrf_token` VARCHAR(64) NOT NULL COMMENT 'CSRF 令牌',
  `ip` VARCHAR(45) NOT NULL DEFAULT '' COMMENT '登录 IP',
  `user_agent` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '登录 User-Agent',
  `expires_at` DATETIME NOT NULL COMMENT '过期时间',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `last_seen_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '最近访问时间',
  PRIMARY KEY (`session_id`),
  KEY `idx_session_admin` (`admin_id`),
  KEY `idx_session_expires` (`expires_at`),
  CONSTRAINT `fk_admin_session_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin_user` (`admin_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='管理端 Session';

-- 8. 登录失败/成功计数（用于失败锁定，不泄露账号是否存在）
CREATE TABLE IF NOT EXISTS `admin_login_attempt` (
  `attempt_id` BIGINT NOT NULL AUTO_INCREMENT COMMENT '记录主键',
  `username` VARCHAR(64) NOT NULL COMMENT '归一化后的登录账号',
  `ip` VARCHAR(45) NOT NULL DEFAULT '' COMMENT '来源 IP',
  `success` TINYINT NOT NULL DEFAULT 0 COMMENT '是否成功：1 成功，0 失败',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '尝试时间',
  PRIMARY KEY (`attempt_id`),
  KEY `idx_attempt_username_created` (`username`, `created_at`),
  KEY `idx_attempt_ip_created` (`ip`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='管理端登录尝试记录';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261216_0004_create_rbac_auth_tables', 'create_rbac_auth_tables');
