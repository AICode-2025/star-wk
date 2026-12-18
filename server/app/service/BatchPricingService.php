<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 批量改价/付费策略（契约 contracts/admin.yaml；4 个端点沿用既有语义、不重复设计）。
 * - 请求级预校验失败不创建 job；
 * - 同步逐条执行，每条独立事务，逐条成功/失败原因落 job_item；
 * - 失败项可重试（上限 3 次），按 job.params 重放失败项；
 * - 成功项写 resource.update 审计，任务级写 resource.batch_price（对象 job）；
 * - JobType/JobStatus/JobItemStatus 枚举对齐契约，供通用任务表筛选复用。
 */
class BatchPricingService
{
    public const JOB_TYPE_BATCH_PRICING = 'batch_resource_pricing';
    public const JOB_TYPE_ENUM = [
        self::JOB_TYPE_BATCH_PRICING,
        'resource_import',
        'biji_import',
        'link_check',
        'pay_reconcile_daily',
        'stat_daily_rollup',
        'compliance_rescan',
    ];
    public const JOB_STATUS_ENUM = [
        'pending',
        'running',
        'success',
        'partial_failed',
        'failed',
        'cancelled',
    ];
    public const ITEM_STATUS_ENUM = [
        'pending',
        'running',
        'success',
        'failed',
        'skipped',
    ];
    public const MAX_RESOURCE_IDS = 200;
    public const MAX_RETRY = 3;

    public function createBatchPricing(array $data, array $context): array
    {
        $this->assertPermission($context, 'resource.edit');
        $this->assertPermission($context, 'resource.price');
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $resourceIds = $this->parseResourceIds($data['resource_ids'] ?? null);
        [$target, $reason] = $this->validateTargetFields($data);

        $params = ['resource_ids' => $resourceIds];
        foreach (['access_mode', 'is_paid', 'price_cents'] as $field) {
            if (array_key_exists($field, $target)) {
                $params[$field] = $target[$field];
            }
        }
        $params['reason'] = $reason;

        $actorId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        $jobId = 0;
        $itemIds = [];

        Db::startTrans();
        try {
            $jobId = (int) Db::table('job')->insertGetId([
                'job_type'      => self::JOB_TYPE_BATCH_PRICING,
                'status'        => 'success',
                'total_count'   => count($resourceIds),
                'success_count' => 0,
                'failed_count'  => 0,
                'params'        => $this->encodeJson($params),
                'created_by'    => $actorId,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            if ($jobId <= 0) {
                throw new \RuntimeException('create job failed');
            }
            foreach ($resourceIds as $resourceId) {
                $itemId = (int) Db::table('job_item')->insertGetId([
                    'job_id'        => $jobId,
                    'target_type'   => 'resource',
                    'target_key'    => 'resource:' . $resourceId,
                    'resource_id'   => $resourceId,
                    'status'        => 'failed',
                    'retry_count'   => 0,
                    'error_code'    => null,
                    'error_message' => '',
                    'before_value'  => null,
                    'after_value'   => null,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
                if ($itemId <= 0) {
                    throw new \RuntimeException('create job item failed');
                }
                $itemIds[$resourceId] = $itemId;
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        foreach ($itemIds as $resourceId => $itemId) {
            $this->executeItem($jobId, $itemId, (int) $resourceId, $target, $context, false, $reason);
        }

        $jobRow = $this->recalcJob($jobId);
        $detail = $this->buildDetail($jobRow);
        (new AuditService())->write(
            $actorId,
            'resource.batch_price',
            'job',
            (string) $jobId,
            null,
            $this->formatJob($jobRow)
        );

        return $detail;
    }

    public function listJobs(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $sortMap = [
            'job_id'     => 'job_id',
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('job');
        $jobType = $filters['job_type'] ?? null;
        if ($jobType !== null && $jobType !== '') {
            $query->where('job_type', InputValidator::enumValue('job_type', $jobType, self::JOB_TYPE_ENUM));
        }
        $status = $filters['status'] ?? null;
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::JOB_STATUS_ENUM));
        }

        $scope = $this->scopeOf($context);
        $adminId = $this->adminIdOf($context);
        if ($scope === 'all') {
            // 全部范围
        } elseif ($scope === 'self') {
            $query->where('created_by', $adminId);
        } elseif ($scope === 'category') {
            $allowedIds = (new ResourceService())->allowedCategoryIds($context);
            if ($allowedIds === []) {
                return ['list' => [], 'total' => 0, 'page' => $page, 'page_size' => $pageSize];
            }
            $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `job_item` ji INNER JOIN `resource_category_rel` rcr '
                . 'ON rcr.resource_id = ji.resource_id WHERE ji.job_id = `job`.`job_id` '
                . 'AND rcr.category_id IN (' . $placeholders . '))',
                $allowedIds
            );
        } else {
            return ['list' => [], 'total' => 0, 'page' => $page, 'page_size' => $pageSize];
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => array_map([$this, 'formatJob'], $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function getJob(int $jobId, array $context): array
    {
        $job = $this->findJobOrFail($jobId);
        $this->assertJobAccess($job, $context);

        return $this->buildDetail($job);
    }

    public function retryFailed(int $jobId, array $data, array $context): array
    {
        $this->assertPermission($context, 'resource.edit');
        $this->assertPermission($context, 'resource.price');
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        $job = $this->findJobOrFail($jobId);
        $this->assertJobAccess($job, $context);
        if ((string) ($job['job_type'] ?? '') === ComplianceService::JOB_TYPE) {
            return (new ComplianceService())->rescanRetryFailed($jobId, $context);
        }
        if (!in_array((string) $job['status'], ['failed', 'partial_failed'], true)) {
            throw new BusinessException(409, 40902, '仅 failed/partial_failed 状态任务可重试');
        }
        $failedItems = Db::table('job_item')
            ->where('job_id', $jobId)
            ->where('status', 'failed')
            ->order('item_id', 'asc')
            ->select()
            ->toArray();
        if ($failedItems === []) {
            throw new BusinessException(409, 40902, '无失败项可重试');
        }
        foreach ($failedItems as $item) {
            if ((int) $item['retry_count'] >= self::MAX_RETRY) {
                throw new BusinessException(409, 40902, '已达到重试上限');
            }
        }

        $params = $this->decodeJson($job['params'] ?? null) ?? [];
        $target = [];
        if (array_key_exists('access_mode', $params)) {
            $target['access_mode'] = (string) $params['access_mode'];
        }
        if (array_key_exists('is_paid', $params)) {
            $target['is_paid'] = (bool) $params['is_paid'];
        }
        if (array_key_exists('price_cents', $params)) {
            $target['price_cents'] = (int) $params['price_cents'];
        }
        if ($target === []) {
            throw new BusinessException(409, 40902, '任务参数缺失，无法重试');
        }

        $beforeJob = $this->formatJob($job);
        $retriedItemIds = [];
        foreach ($failedItems as $item) {
            $itemId = (int) $item['item_id'];
            $retriedItemIds[] = $itemId;
            $this->executeItem(
                $jobId,
                $itemId,
                (int) $item['resource_id'],
                $target,
                $context,
                true,
                $reason
            );
        }

        $updated = $this->recalcJob($jobId);
        $auditAfter = $this->formatJob($updated);
        $auditAfter['retried_item_ids'] = $retriedItemIds;
        $auditAfter['reason'] = $reason;
        (new AuditService())->write(
            $this->adminIdOf($context),
            'resource.batch_price',
            'job',
            (string) $jobId,
            $beforeJob,
            $auditAfter
        );

        return $this->buildDetail($updated);
    }

    /**
     * 执行单个子项（独立事务）；失败落 job_item.error_code/error_message 且不影响其他项。
     */
    private function executeItem(
        int $jobId,
        int $itemId,
        int $resourceId,
        array $target,
        array $context,
        bool $isRetry,
        string $reason
    ): void {
        $itemRow = Db::table('job_item')->where('item_id', $itemId)->find();
        $currentRetry = $itemRow !== null ? (int) $itemRow['retry_count'] : 0;
        $nextRetry = $isRetry ? $currentRetry + 1 : $currentRetry;
        $beforeSnapshot = null;

        try {
            $row = Db::table('resource')->where('resource_id', $resourceId)->find();
            if ($row === null) {
                throw new BusinessException(404, 40401, '资源不存在');
            }
            (new ResourceService())->assertAccess($row, $context);

            $before = [
                'access_mode' => (string) $row['access_mode'],
                'is_paid'     => (int) $row['is_paid'] === 1,
                'price_cents' => InputValidator::centsFromDecimal((string) ($row['price'] ?? '0.00')),
            ];
            $beforeSnapshot = $before;
            $after = [
                'access_mode' => array_key_exists('access_mode', $target)
                    ? (string) $target['access_mode']
                    : $before['access_mode'],
                'is_paid'     => array_key_exists('is_paid', $target)
                    ? (bool) $target['is_paid']
                    : $before['is_paid'],
                'price_cents' => array_key_exists('price_cents', $target)
                    ? (int) $target['price_cents']
                    : $before['price_cents'],
            ];
            $now = date('Y-m-d H:i:s');
            $newVersion = (int) $row['version'] + 1;

            Db::startTrans();
            try {
                $affected = Db::table('resource')
                    ->where('resource_id', $resourceId)
                    ->where('version', (int) $row['version'])
                    ->update([
                        'access_mode' => $after['access_mode'],
                        'is_paid'     => $after['is_paid'] ? 1 : 0,
                        'price'       => InputValidator::decimalFromCents($after['price_cents']),
                        'version'     => $newVersion,
                        'updated_at'  => $now,
                    ]);
                if ((int) $affected === 0) {
                    throw new BusinessException(409, 40902, '资源版本已变化，请重试');
                }
                Db::table('job_item')->where('item_id', $itemId)->update([
                    'status'        => 'success',
                    'retry_count'   => $nextRetry,
                    'error_code'    => null,
                    'error_message' => '',
                    'before_value'  => $this->encodeJson($before),
                    'after_value'   => $this->encodeJson($after),
                    'updated_at'    => $now,
                ]);
                (new AuditService())->write(
                    $this->adminIdOf($context),
                    'resource.update',
                    'resource',
                    (string) $resourceId,
                    array_merge(['resource_id' => $resourceId], $before),
                    array_merge(['resource_id' => $resourceId], $after, [
                        'version' => $newVersion,
                        'job_id'  => $jobId,
                        'item_id' => $itemId,
                        'reason'  => $reason,
                    ])
                );
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                throw $e;
            }
        } catch (BusinessException $e) {
            $this->markItemFailed(
                $itemId,
                $e->getBizCode(),
                $e->getMessage(),
                $beforeSnapshot,
                $nextRetry
            );
        } catch (\Throwable $e) {
            $this->markItemFailed($itemId, 50000, '内部错误', $beforeSnapshot, $nextRetry);
        }
    }

    private function markItemFailed(
        int $itemId,
        int $errorCode,
        string $message,
        ?array $before,
        int $retryCount
    ): void {
        $now = date('Y-m-d H:i:s');
        $safeMessage = trim($message);
        if ($safeMessage === '') {
            $safeMessage = '执行失败';
        }
        Db::table('job_item')->where('item_id', $itemId)->update([
            'status'        => 'failed',
            'retry_count'   => $retryCount,
            'error_code'    => $errorCode,
            'error_message' => mb_substr($safeMessage, 0, 255),
            'before_value'  => $before === null ? null : $this->encodeJson($before),
            'after_value'   => null,
            'updated_at'    => $now,
        ]);
    }

    private function recalcJob(int $jobId): array
    {
        $rows = Db::table('job_item')->where('job_id', $jobId)->select()->toArray();
        $total = count($rows);
        $success = 0;
        foreach ($rows as $row) {
            if ((string) $row['status'] === 'success') {
                $success++;
            }
        }
        $failed = $total - $success;
        if ($failed === 0) {
            $status = 'success';
        } elseif ($success === 0) {
            $status = 'failed';
        } else {
            $status = 'partial_failed';
        }
        Db::table('job')->where('job_id', $jobId)->update([
            'status'        => $status,
            'total_count'   => $total,
            'success_count' => $success,
            'failed_count'  => $failed,
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);

        return $this->findJobOrFail($jobId);
    }

    private function buildDetail(array $job): array
    {
        $rows = Db::table('job_item')
            ->where('job_id', (int) $job['job_id'])
            ->order('item_id', 'asc')
            ->select()
            ->toArray();

        return [
            'job'   => $this->formatJob($job),
            'items' => array_map([$this, 'formatItem'], $rows),
        ];
    }

    private function findJobOrFail(int $jobId): array
    {
        $row = Db::table('job')->where('job_id', $jobId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '批量任务不存在');
        }

        return $row;
    }

    private function assertJobAccess(array $job, array $context): void
    {
        $scope = $this->scopeOf($context);
        if ($scope === 'all') {
            return;
        }
        $jobId = (int) $job['job_id'];
        if ($scope === 'self') {
            if ((int) $job['created_by'] === $this->adminIdOf($context)) {
                return;
            }
            throw new BusinessException(403, 40301, '超出数据范围');
        }
        if ($scope === 'category') {
            $allowedIds = (new ResourceService())->allowedCategoryIds($context);
            if ($allowedIds !== []) {
                $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
                $rows = Db::query(
                    'SELECT COUNT(*) AS `cnt` FROM `job_item` ji INNER JOIN `resource_category_rel` rcr '
                    . 'ON rcr.resource_id = ji.resource_id WHERE ji.job_id = ? '
                    . 'AND rcr.category_id IN (' . $placeholders . ')',
                    array_merge([$jobId], $allowedIds)
                );
                $count = (int) (($rows[0]['cnt'] ?? 0));
                if ($count > 0) {
                    return;
                }
            }
            throw new BusinessException(403, 40301, '超出数据范围');
        }
        throw new BusinessException(403, 40301, '无权限访问该任务');
    }

    /**
     * @return int[]
     */
    private function parseResourceIds(mixed $raw): array
    {
        if ($raw === null) {
            InputValidator::failField('resource_ids', 'resource_ids 必填');
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            InputValidator::failField('resource_ids', 'resource_ids 必须为数组');
        }
        if ($raw === []) {
            InputValidator::failField('resource_ids', 'resource_ids 至少包含 1 个资源');
        }
        if (count($raw) > self::MAX_RESOURCE_IDS) {
            InputValidator::failField(
                'resource_ids',
                'resource_ids 不能超过 ' . self::MAX_RESOURCE_IDS . ' 个'
            );
        }
        $ids = [];
        foreach ($raw as $item) {
            if (is_int($item)) {
                $id = $item;
            } elseif (is_string($item) && preg_match('/^\d+$/', trim($item)) === 1) {
                $id = (int) trim($item);
            } else {
                InputValidator::failField('resource_ids', 'resource_ids 元素必须为正整数');
            }
            if ($id <= 0) {
                InputValidator::failField('resource_ids', 'resource_ids 元素必须为正整数');
            }
            $ids[] = $id;
        }
        if (count($ids) !== count(array_unique($ids))) {
            InputValidator::failField('resource_ids', 'resource_ids 不能重复');
        }

        return $ids;
    }

    /**
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function validateTargetFields(array $data): array
    {
        $target = [];
        if (array_key_exists('access_mode', $data)) {
            $target['access_mode'] = InputValidator::requireEnum(
                $data,
                'access_mode',
                ResourceService::ACCESS_MODE_ENUM
            );
        }
        if (array_key_exists('is_paid', $data)) {
            $target['is_paid'] = InputValidator::boolValue('is_paid', $data['is_paid']);
        }
        if (array_key_exists('price_cents', $data)) {
            $target['price_cents'] = InputValidator::intValue(
                'price_cents',
                $data['price_cents'],
                0,
                9999999999
            );
        }
        if ($target === []) {
            InputValidator::failField('fields', 'access_mode、is_paid、price_cents 至少提供 1 个');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        return [$target, $reason];
    }

    private function formatJob(array $row): array
    {
        $params = $this->decodeJson($row['params'] ?? null);

        return [
            'job_id'        => (int) $row['job_id'],
            'job_type'      => (string) $row['job_type'],
            'status'        => (string) $row['status'],
            'total_count'   => (int) $row['total_count'],
            'success_count' => (int) $row['success_count'],
            'failed_count'  => (int) $row['failed_count'],
            'params'        => $params ?? [],
            'created_by'    => (int) $row['created_by'],
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatItem(array $row): array
    {
        $status = (string) $row['status'];
        $errorCode = array_key_exists('error_code', $row) && $row['error_code'] !== null
            ? (int) $row['error_code']
            : null;
        $errorMessage = (string) ($row['error_message'] ?? '');
        $before = $this->decodeJson($row['before_value'] ?? null);
        $after = $this->decodeJson($row['after_value'] ?? null);

        return [
            'item_id'       => (int) $row['item_id'],
            'job_id'        => (int) $row['job_id'],
            'resource_id'   => (int) $row['resource_id'],
            'status'        => $status,
            'retry_count'   => (int) $row['retry_count'],
            'error_code'    => $errorCode,
            'error_message' => ($status === 'success' || $errorMessage === '') ? null : $errorMessage,
            'before'        => $before,
            'after'         => $after,
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function assertPermission(array $context, string $permission): void
    {
        $permissions = $context['permissions'] ?? ($context['admin']['permissions'] ?? []);
        if (!is_array($permissions) || !in_array($permission, $permissions, true)) {
            throw new BusinessException(403, 40301, "缺少 {$permission} 权限");
        }
    }

    private function scopeOf(array $context): string
    {
        $scope = $context['data_scope'] ?? ($context['admin']['data_scope'] ?? 'self');

        return is_string($scope) ? $scope : 'self';
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }

    private function encodeJson(?array $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? null : $encoded;
    }

    private function decodeJson(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
