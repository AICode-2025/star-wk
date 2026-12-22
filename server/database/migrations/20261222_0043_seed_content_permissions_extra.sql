-- 星辰微库 · 管理端 RBAC 种子（BullFlow 内容创作 content.* 权限码 · 第二批）
-- 依据：contracts/admin.yaml v2.3.0 PermissionCode（enum 实际 53 码）/ x-permission；admin/src/router/contentRoutes.ts 前端路由 meta
-- 约束：
--   幂等：permission 用 INSERT IGNORE（uk_perm_code），role_permission 用 INSERT IGNORE（PK role_id+permission_id）；
--   不执行 DROP/TRUNCATE/DELETE；不改表结构；不含 app_id/tenant_id；
--   超管（role.name='超管'）与运营（role.name='运营'）均绑定本次新增的 9 个码（与 admin 前端路由所需权限一致）；
--   空库/未跑 db:seed 时以 INSERT IGNORE 补齐内置角色行，已存在则不覆盖；
--   末尾 INSERT IGNORE 登记 schema_migrations。
-- 回滚方式（人工审批后执行，禁止自动流程回滚）：
--   1) DELETE rp FROM `role_permission` rp JOIN `permission` p ON p.`permission_id` = rp.`permission_id` WHERE p.`perm_code` LIKE 'content.knowledge.%' OR p.`perm_code` LIKE 'content.media.%' OR p.`perm_code` LIKE 'content.chat.%' OR p.`perm_code` = 'content.review.view' OR p.`perm_code` LIKE 'content.workspace.%';
--   2) DELETE FROM `permission` WHERE `perm_code` IN ('content.knowledge.view','content.knowledge.manage','content.media.view','content.media.manage','content.chat.view','content.chat.use','content.review.view','content.workspace.view','content.workspace.manage');
--   3) DELETE FROM `schema_migrations` WHERE `version` = '20261222_0043_seed_content_permissions_extra';

-- 1. 内置角色兜底（已存在则跳过，不覆盖人工调整）
INSERT IGNORE INTO `role` (`name`, `description`, `data_scope`, `is_builtin`, `status`) VALUES
  ('超管', '内置超管角色，拥有全部权限，数据范围全部', 'all', 1, 1),
  ('运营', '运营（D-022 合并原内容编辑/审核员）：录入/编辑/导入/发布/下架资源，通道可见性，只读审计，资讯/周报编辑与发布，专题合集编辑与发布；数据范围全部', 'all', 1, 1);

-- 2. BullFlow 内容创作 content.* 9 个权限码（只补缺，不覆盖已有名称/说明）
INSERT IGNORE INTO `permission` (`perm_code`, `name`, `module`, `description`) VALUES
  ('content.knowledge.view', '知识库查看', 'content', '查看知识库（企业/品牌/产品/客户/案例/检索）只读'),
  ('content.knowledge.manage', '知识库管理', 'content', '新建/编辑/删除知识库条目（敏感操作）'),
  ('content.media.view', '媒体库查看', 'content', '查看图片/视频/音频库只读'),
  ('content.media.manage', '媒体库管理', 'content', '上传/删除媒体文件（敏感操作）'),
  ('content.chat.view', 'AI 对话查看', 'content', '查看 AI 对话会话与历史消息只读'),
  ('content.chat.use', 'AI 对话使用', 'content', '发起 AI 对话、上传素材、TTS/转写调用'),
  ('content.review.view', '数据复盘查看', 'content', '查看数据复盘仪表盘（内容/渠道/趋势）只读'),
  ('content.workspace.view', '工作台查看', 'content', '查看工作台、账号、反馈、订阅账单、消息等工作室页面只读'),
  ('content.workspace.manage', '工作台管理', 'content', '修改账号设置、提交反馈、订阅与账单相关操作（敏感操作）');

-- 3. 角色绑定：超管 + 运营均绑定全部 9 个新码（INSERT IGNORE 依赖 PK 去重）
INSERT IGNORE INTO `role_permission` (`role_id`, `permission_id`)
SELECT r.`role_id`, p.`permission_id`
FROM `role` r
JOIN `permission` p ON p.`perm_code` IN (
  'content.knowledge.view',
  'content.knowledge.manage',
  'content.media.view',
  'content.media.manage',
  'content.chat.view',
  'content.chat.use',
  'content.review.view',
  'content.workspace.view',
  'content.workspace.manage'
)
WHERE r.`name` IN ('超管', '运营');

-- 4. 登记迁移版本
INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261222_0043_seed_content_permissions_extra', 'seed_content_permissions_extra');
