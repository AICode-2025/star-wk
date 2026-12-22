-- 星辰微库 · 管理端 RBAC 种子（内容创作 content.* 权限码）
-- 依据：contracts/admin.yaml v2.2.0 PermissionCode / x-permission；server/app/support/AdminSeedData.php
-- 约束：
--   幂等：permission 用 INSERT IGNORE（uk_perm_code），role_permission 用 INSERT IGNORE（PK role_id+permission_id）；
--   不执行 DROP/TRUNCATE/DELETE；不改表结构；不含 app_id/tenant_id；
--   超管（role.name='超管'）绑定全部 10 个 content.* 新码；
--   运营（role.name='运营'）绑定本次新增的全部 10 个 content.* 码（与 AdminSeedData::roles() 运营默认权限一致）；
--   空库/未跑 db:seed 时以 INSERT IGNORE 补齐内置角色行，已存在则不覆盖；
--   末尾 INSERT IGNORE 登记 schema_migrations。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) DELETE rp FROM `role_permission` rp JOIN `permission` p ON p.`permission_id` = rp.`permission_id` WHERE p.`perm_code` LIKE 'content.%';
--   2) DELETE FROM `permission` WHERE `perm_code` LIKE 'content.%';
--   3) DELETE FROM `schema_migrations` WHERE `version` = '20261222_0042_seed_content_permissions';

-- 1. 内置角色兜底（已存在则跳过，不覆盖人工调整）
INSERT IGNORE INTO `role` (`name`, `description`, `data_scope`, `is_builtin`, `status`) VALUES
  ('超管', '内置超管角色，拥有全部权限，数据范围全部', 'all', 1, 1),
  ('运营', '运营（D-022 合并原内容编辑/审核员）：录入/编辑/导入/发布/下架资源，通道可见性，只读审计，资讯/周报编辑与发布，专题合集编辑与发布；数据范围全部', 'all', 1, 1);

-- 2. 内容创作 content.* 10 个权限码（只补缺，不覆盖已有名称/说明）
INSERT IGNORE INTO `permission` (`perm_code`, `name`, `module`, `description`) VALUES
  ('content.documents.view', '查看内容文档', 'content', '查看内容中台文档列表与详情（只读）'),
  ('content.documents.manage', '归档内容文档', 'content', '归档删除内容文档（敏感操作）'),
  ('content.documents.import', '导入内容文档', 'content', '得到大脑导入与本地上传 PDF/Word'),
  ('content.slices.view', '检索内容切片', 'content', '关键词检索内容切片（只读）'),
  ('content.slices.manage', '切块与转草稿', 'content', '手动触发切块、切片转资讯草稿'),
  ('content.generations.view', '查看生成任务', 'content', '查看 AI 生成任务列表与详情（只读）'),
  ('content.generations.manage', '发起/重试生成任务', 'content', '创建与重试 AI 生成任务'),
  ('content.generations.audit', '审核生成内容', 'content', '人工审核 AI 生成内容（通过/拒绝/撤回，敏感操作）'),
  ('content.distributions.view', '查看渠道分发', 'content', '查看分发记录与飞书配置占位（只读）'),
  ('content.distributions.manage', '执行渠道分发/撤回', 'content', '触发渠道分发与撤回（敏感操作）');

-- 3. 角色绑定：超管 + 运营均绑定全部 10 个 content.* 码（INSERT IGNORE 依赖 PK 去重）
INSERT IGNORE INTO `role_permission` (`role_id`, `permission_id`)
SELECT r.`role_id`, p.`permission_id`
FROM `role` r
JOIN `permission` p ON p.`perm_code` IN (
  'content.documents.view',
  'content.documents.manage',
  'content.documents.import',
  'content.slices.view',
  'content.slices.manage',
  'content.generations.view',
  'content.generations.manage',
  'content.generations.audit',
  'content.distributions.view',
  'content.distributions.manage'
)
WHERE r.`name` IN ('超管', '运营');

-- 4. 登记迁移版本
INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261222_0042_seed_content_permissions', 'seed_content_permissions');
