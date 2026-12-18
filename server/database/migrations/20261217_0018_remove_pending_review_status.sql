-- D-022 取消内容审核：resource.status 移除 pending_review，发布链路改为 draft -> published 直接生效。
-- 兼容策略：既有 pending_review 数据映射为 draft（不自动发布，不删除任何数据），并在 audit_log 留痕；
-- 取舍：pending_review 仅代表「已提交待审核」、尚无审核通过结论，映射 published 会令未审核内容直接对外可见，
--       因此映射 draft，由运营人员确认后手动发布。
-- 幂等：仅处理 status='pending_review' 的行，条件更新重复执行无副作用；不执行 DROP/TRUNCATE/DELETE。

INSERT INTO `audit_log` (`actor_id`, `action`, `object_type`, `object_id`, `before_value`, `after_value`, `ip`, `user_agent`, `request_id`, `created_at`)
SELECT 0,
       'resource.update',
       'resource',
       CAST(`resource_id` AS CHAR),
       JSON_OBJECT('status', 'pending_review'),
       JSON_OBJECT('status', 'draft', 'migration', 'D-022:pending_review->draft', 'reason', '内容审核取消，pending_review 映射为 draft，待手动发布'),
       '',
       'migration:20261217_0018_remove_pending_review_status',
       'migration:20261217_0018_remove_pending_review_status',
       NOW()
FROM `resource`
WHERE `status` = 'pending_review';

UPDATE `resource`
SET `status` = 'draft', `updated_at` = NOW()
WHERE `status` = 'pending_review';

ALTER TABLE `resource`
  MODIFY COLUMN `status` VARCHAR(24) NOT NULL DEFAULT 'draft' COMMENT '状态：draft/published/offline/takedown_pending/takedown/blocked；发布直接生效不设独立审核步骤（D-022）';

INSERT IGNORE INTO `schema_migrations` (`version`, `name`) VALUES ('20261217_0018_remove_pending_review_status', 'remove_pending_review_status');
