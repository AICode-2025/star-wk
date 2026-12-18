<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\HttpLinkProbe;
use app\support\InputValidator;
use app\support\LinkWhitelist;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 外链巡检。
 * - 复用 job/job_item（job_type=link_check），结果写 resource.extra；
 * - scope=due 按 last_checked_at 轮转（NULL 优先）；scope=resources 显式资源（仅 link_only）；
 * - 单次检查失败重试 2 次（共 3 次尝试）；连续 2 次失败将 link_status 置 invalid；
 * - 失败项可重试（job_item.retry_count 上限 3）；错误摘要脱敏，不含真实 URL/提取码。
 */
class LinkCheckService
{
    public const JOB_TYPE = 'link_check';
    public const SCOPE_ENUM = ['due', 'resources'];
    public const JOB_STATUS_ENUM = ['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled'];
    public const LINK_STATUS_ENUM = ['valid', 'invalid', 'expired', 'removed'];
    public const MAX_RESOURCE_IDS = 200;
    public const MAX_LIMIT = 500;
    public const DEFAULT_LIMIT = 200;
    public const MAX_RETRY = 3;
    public const DETAIL_ITEM_LIMIT = 500;
    /** 首次检查 + 失败重试 2 次 */
    public const PROBE_ATTEMPTS = 3;

    private ?LinkWhitelist $whitelistCache = null;

    /**
     * 创建并同步执行外链巡检任务（外部 HTTP 可通过 $prober 注入替身，便于测试）。
     *
     * @param callable(string, ?string): array<string, mixed>|null $prober
     * @return array{job: array<string, mixed>, items: array<int, array<string, mixed>>}
     */
    public function create(array $data, array $context, ?callable $prober = null): array
    {
        $this->assertPermission($context, 'link.manage');

        $scope = InputValidator::optionalEnum($data, 'scope', self::SCOPE_ENUM, 'due') ?? 'due';
        $limit = self::DEFAULT_LIMIT;
        if (array_key_exists('limit', $data) && $data['limit'] !== null) {
            $limit = InputValidator::intValue('limit', $data['limit'], 1, self::MAX_LIMIT);
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        $resourceIds = [];
        if ($scope === 'resources') {
            $resourceIds = $this->parseResourceIds($data['resource_ids'] ?? null);
            $rows = $this->loadResourcesByIds($resourceIds);
        } else {
            $rows = $this->selectDueResources($limit);
        }

        $params = [
            'scope'  => $scope,
            'limit'  => $limit,
            'reason' => $reason,
        ];
        if ($scope === 'resources') {
            $params['resource_ids'] = $resourceIds;
        }

        $actorId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        $jobId = 0;
        $itemIds = [];

        Db::startTrans();
        try {
            $jobId = (int) Db::table('job')->insertGetId([
                'job_type'      => self::JOB_TYPE,
                'status'        => 'pending',
                'total_count'   => count($rows),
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
            foreach ($rows as $row) {
                $resourceId = (int) $row['resource_id'];
                $itemId = (int) Db::table('job_item')->insertGetId([
                    'job_id'        => $jobId,
                    'resource_id'   => $resourceId,
                    'target_type'   => 'resource',
                    'target_key'    => 'resource:' . $resourceId,
                    'status'        => 'pending',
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

        foreach ($rows as $row) {
            $resourceId = (int) $row['resource_id'];
            $this->executeCheck($jobId, $itemIds[$resourceId], $resourceId, $prober, false);
        }

        $jobRow = $this->recalcJob($jobId);
        $auditAfter = $this->formatJob($jobRow, $this->invalidCountMap([$jobId])[$jobId] ?? 0);
        $auditAfter['reason'] = $reason;
        (new AuditService())->write($actorId, 'link.check', 'job', (string) $jobId, null, $auditAfter);

        return $this->buildDetail($jobRow);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{list: array<int, array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $this->assertPermission($context, 'link.manage');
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

        $query = Db::table('job')->where('job_type', self::JOB_TYPE);
        $status = $filters['status'] ?? null;
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::JOB_STATUS_ENUM));
        }
        if (!empty($filters['created_from'])) {
            $query->where('created_at', '>=', TimeFormat::parseDateTime($filters['created_from'], 'created_from'));
        }
        if (!empty($filters['created_to'])) {
            $query->where('created_at', '<=', TimeFormat::parseDateTime($filters['created_to'], 'created_to'));
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();
        $jobIds = array_map(static fn (array $row): int => (int) $row['job_id'], $rows);
        $invalidMap = $this->invalidCountMap($jobIds);

        $list = [];
        foreach ($rows as $row) {
            $id = (int) $row['job_id'];
            $list[] = $this->formatJob($row, $invalidMap[$id] ?? 0);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * @return array{job: array<string, mixed>, items: array<int, array<string, mixed>>}
     */
    public function detail(int $jobId, array $context): array
    {
        $this->assertPermission($context, 'link.manage');
        $job = $this->findJobOrFail($jobId);

        return $this->buildDetail($job);
    }

    /**
     * 重试失败子项（仅 job_item.status=failed；retry_count 上限 3；confirm=true 必填）。
     *
     * @param callable(string, ?string): array<string, mixed>|null $prober
     * @return array{job: array<string, mixed>, items: array<int, array<string, mixed>>}
     */
    public function retryFailed(int $jobId, array $data, array $context, ?callable $prober = null): array
    {
        $this->assertPermission($context, 'link.manage');
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        $job = $this->findJobOrFail($jobId);

        $itemIds = null;
        if (array_key_exists('item_ids', $data) && $data['item_ids'] !== null) {
            $raw = $data['item_ids'];
            if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
                InputValidator::failField('item_ids', 'item_ids 必须为非空数组');
            }
            if (count($raw) > self::DETAIL_ITEM_LIMIT) {
                InputValidator::failField('item_ids', 'item_ids 数量不能超过 ' . self::DETAIL_ITEM_LIMIT);
            }
            $ids = InputValidator::intList('item_ids', $raw);
            if (count($ids) !== count($raw)) {
                InputValidator::failField('item_ids', 'item_ids 不能重复');
            }
            $itemIds = $ids;
        }

        $query = Db::table('job_item')
            ->where('job_id', $jobId)
            ->where('status', 'failed')
            ->order('item_id', 'asc');
        if ($itemIds !== null) {
            $query->whereIn('item_id', $itemIds);
        }
        $failedItems = $query->select()->toArray();
        if ($itemIds !== null && count($failedItems) !== count($itemIds)) {
            InputValidator::failField('item_ids', '仅可重试 failed 子项');
        }
        if ($failedItems === []) {
            throw new BusinessException(409, 40902, '无失败项可重试');
        }
        foreach ($failedItems as $item) {
            if ((int) $item['retry_count'] >= self::MAX_RETRY) {
                throw new BusinessException(409, 40902, '已达到重试上限');
            }
        }

        $beforeJob = $this->formatJob($job, $this->invalidCountMap([$jobId])[$jobId] ?? 0);
        $retriedItemIds = [];
        foreach ($failedItems as $item) {
            $itemId = (int) $item['item_id'];
            $retriedItemIds[] = $itemId;
            $this->executeCheck($jobId, $itemId, (int) $item['resource_id'], $prober, true);
        }

        $updated = $this->recalcJob($jobId);
        $auditAfter = $this->formatJob($updated, $this->invalidCountMap([$jobId])[$jobId] ?? 0);
        $auditAfter['retried_item_ids'] = $retriedItemIds;
        $auditAfter['reason'] = $reason;
        (new AuditService())->write(
            $this->adminIdOf($context),
            'link.check_retry',
            'job',
            (string) $jobId,
            $beforeJob,
            $auditAfter
        );

        return $this->buildDetail($updated);
    }

    /**
     * 执行单个巡检子项：探测（含 2 次重试）→ 更新 job_item 与 resource.extra → 状态变更审计。
     *
     * @param callable(string, ?string): array<string, mixed>|null $prober
     */
    private function executeCheck(
        int $jobId,
        int $itemId,
        int $resourceId,
        ?callable $prober,
        bool $isRetry
    ): void {
        $itemRow = Db::table('job_item')->where('item_id', $itemId)->find();
        $currentRetry = $itemRow !== null ? (int) $itemRow['retry_count'] : 0;
        $nextRetry = $isRetry ? $currentRetry + 1 : $currentRetry;
        $now = date('Y-m-d H:i:s');

        $row = Db::table('resource')->where('resource_id', $resourceId)->find();
        if ($row === null) {
            Db::table('job_item')->where('item_id', $itemId)->update([
                'status'        => 'failed',
                'retry_count'   => $nextRetry,
                'error_code'    => 40401,
                'error_message' => '资源不存在',
                'updated_at'    => $now,
            ]);

            return;
        }

        $extra = $this->decodeJson($row['extra'] ?? null) ?? [];
        $before = $this->buildSnapshot($extra, null);
        $oldStatus = $before['link_status'];
        $oldFail = (int) $before['fail_count'];

        $url = isset($extra['link_url']) && is_string($extra['link_url']) ? trim($extra['link_url']) : '';
        $codeRaw = $extra['link_code'] ?? null;
        $code = is_string($codeRaw) && trim($codeRaw) !== '' ? trim($codeRaw) : null;

        $result = $this->runProbe($url, $code, $prober);
        $ok = (bool) ($result['ok'] ?? false);
        $httpStatus = isset($result['http_status']) && $result['http_status'] !== null
            ? (int) $result['http_status']
            : null;
        $durationMs = isset($result['duration_ms']) ? (int) $result['duration_ms'] : 0;

        $expireRaw = $extra['link_expire_at'] ?? null;
        $expired = false;
        if (is_string($expireRaw) && trim($expireRaw) !== '') {
            $expireTs = strtotime(trim($expireRaw));
            if ($expireTs === false || $expireTs <= time()) {
                $expired = true;
            }
        }

        if ($ok) {
            $newFail = 0;
            $newStatus = $oldStatus === 'removed' ? 'removed' : 'valid';
            $newError = null;
            $itemStatus = 'success';
            $errorCode = null;
            $errorMessage = '';
        } else {
            $newFail = $oldFail + 1;
            $rawError = isset($result['error']) && is_string($result['error']) ? $result['error'] : '检查失败';
            $newError = $this->sanitizeError($rawError, $code, $url);
            if ($oldStatus === 'removed') {
                $newStatus = 'removed';
            } elseif ($newFail >= 2) {
                $newStatus = 'invalid';
            } else {
                $newStatus = $oldStatus;
            }
            $itemStatus = 'failed';
            $errorCode = isset($result['error_code']) ? (int) $result['error_code'] : 42202;
            $errorMessage = $newError;
        }
        if ($expired && $newStatus !== 'removed') {
            $newStatus = 'expired';
        }

        $checkedAt = date('c');
        $newExtra = $extra;
        if ($newStatus !== null) {
            $newExtra['link_status'] = $newStatus;
        } else {
            unset($newExtra['link_status']);
        }
        $newExtra['last_checked_at'] = $checkedAt;
        $newExtra['last_http_status'] = $httpStatus;
        $newExtra['fail_count'] = $newFail;
        $newExtra['last_error'] = $newError;
        $after = $this->buildSnapshot($newExtra, $durationMs);

        $update = [
            'status'        => $itemStatus,
            'retry_count'   => $nextRetry,
            'error_code'    => $errorCode,
            'error_message' => $errorMessage,
            'before_value'  => $this->encodeJson($before),
            'after_value'   => $this->encodeJson($after),
            'updated_at'    => $now,
        ];

        Db::startTrans();
        try {
            Db::table('resource')->where('resource_id', $resourceId)->update([
                'extra' => $this->encodeJson($newExtra),
            ]);
            Db::table('job_item')->where('item_id', $itemId)->update($update);
            if ($oldStatus !== $newStatus) {
                (new AuditService())->write(
                    0,
                    'link.status_change',
                    'resource',
                    (string) $resourceId,
                    ['link_status' => $oldStatus, 'fail_count' => $oldFail],
                    [
                        'link_status' => $newStatus,
                        'fail_count'  => $newFail,
                        'http_status' => $httpStatus,
                        'error'       => $newError,
                        'job_id'      => $jobId,
                        'item_id'     => $itemId,
                    ]
                );
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * 校验外链 URL 并执行单次检查（失败重试 2 次，共 3 次尝试）。
     *
     * @param callable(string, ?string): array<string, mixed>|null $prober
     * @return array{ok: bool, http_status: ?int, error: ?string, duration_ms: int, error_code?: int}
     */
    private function runProbe(string $url, ?string $code, ?callable $prober): array
    {
        if ($url === '') {
            return ['ok' => false, 'http_status' => null, 'error' => '外链 URL 缺失', 'duration_ms' => 0, 'error_code' => 42203];
        }
        $parts = parse_url($url);
        $scheme = is_array($parts) && isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = is_array($parts) && isset($parts['host']) ? strtolower(rtrim(trim((string) $parts['host']), '.')) : '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return ['ok' => false, 'http_status' => null, 'error' => '外链 URL 格式非法', 'duration_ms' => 0, 'error_code' => 42203];
        }
        if (!$this->whitelist()->isHostAllowed($host)) {
            return ['ok' => false, 'http_status' => null, 'error' => '外链域名不在白名单', 'duration_ms' => 0, 'error_code' => 42203];
        }

        $last = ['ok' => false, 'http_status' => null, 'error' => '检查失败', 'duration_ms' => 0];
        for ($attempt = 1; $attempt <= self::PROBE_ATTEMPTS; $attempt++) {
            $started = microtime(true);
            try {
                if ($prober !== null) {
                    $res = $prober($url, $code);
                } else {
                    $res = (new HttpLinkProbe())->probe($url, $code);
                }
            } catch (\Throwable $e) {
                $res = [
                    'ok'          => false,
                    'http_status' => null,
                    'error'       => '检查异常',
                    'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                ];
            }
            if (!is_array($res)) {
                $res = ['ok' => false, 'http_status' => null, 'error' => '检查结果无效'];
            }
            $status = array_key_exists('http_status', $res) && $res['http_status'] !== null
                ? (int) $res['http_status']
                : null;
            $ok = array_key_exists('ok', $res)
                ? (bool) $res['ok']
                : ($status !== null && $status >= 200 && $status < 400);
            $error = null;
            if (!$ok) {
                if (isset($res['error']) && is_string($res['error']) && trim($res['error']) !== '') {
                    $error = trim($res['error']);
                } else {
                    $error = $status !== null ? 'HTTP ' . $status : '检查失败';
                }
            }
            $duration = isset($res['duration_ms']) && is_numeric($res['duration_ms'])
                ? (int) $res['duration_ms']
                : (int) round((microtime(true) - $started) * 1000);
            $last = [
                'ok'          => $ok,
                'http_status' => $status,
                'error'       => $error,
                'duration_ms' => $duration,
            ];
            if ($ok) {
                break;
            }
        }

        return $last;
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

    /**
     * @return array{job: array<string, mixed>, items: array<int, array<string, mixed>>}
     */
    private function buildDetail(array $job): array
    {
        $jobId = (int) $job['job_id'];
        $rows = Db::table('job_item')
            ->where('job_id', $jobId)
            ->order('item_id', 'asc')
            ->limit(self::DETAIL_ITEM_LIMIT)
            ->select()
            ->toArray();

        return [
            'job'   => $this->formatJob($job, $this->invalidCountMap([$jobId])[$jobId] ?? 0),
            'items' => array_map([$this, 'formatItem'], $rows),
        ];
    }

    private function findJobOrFail(int $jobId): array
    {
        $row = Db::table('job')
            ->where('job_id', $jobId)
            ->where('job_type', self::JOB_TYPE)
            ->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '巡检任务不存在');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatJob(array $row, int $invalidCount): array
    {
        $params = $this->decodeJson($row['params'] ?? null) ?? [];
        $scope = 'due';
        if (isset($params['scope']) && is_string($params['scope']) && in_array($params['scope'], self::SCOPE_ENUM, true)) {
            $scope = $params['scope'];
        }

        return [
            'job_id'        => (int) $row['job_id'],
            'job_type'      => (string) $row['job_type'],
            'scope'         => $scope,
            'status'        => (string) $row['status'],
            'total_count'   => (int) $row['total_count'],
            'success_count' => (int) $row['success_count'],
            'failed_count'  => (int) $row['failed_count'],
            'invalid_count' => $invalidCount,
            'created_by'    => (int) $row['created_by'],
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatItem(array $row): array
    {
        $status = (string) $row['status'];
        $errorCode = array_key_exists('error_code', $row) && $row['error_code'] !== null
            ? (int) $row['error_code']
            : null;
        $errorMessage = trim((string) ($row['error_message'] ?? ''));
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
            'before'        => $before === null ? null : $this->normalizeSnapshot($before),
            'after'         => $after === null ? null : $this->normalizeSnapshot($after),
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function normalizeSnapshot(array $snapshot): array
    {
        $status = $snapshot['link_status'] ?? null;
        if (!is_string($status) || !in_array($status, self::LINK_STATUS_ENUM, true)) {
            $status = null;
        }
        $checkedAt = isset($snapshot['checked_at']) && is_string($snapshot['checked_at']) && $snapshot['checked_at'] !== ''
            ? TimeFormat::rfc3339($snapshot['checked_at'])
            : null;
        $error = isset($snapshot['error']) && is_string($snapshot['error']) && trim($snapshot['error']) !== ''
            ? $snapshot['error']
            : null;

        return [
            'link_status' => $status,
            'http_status' => isset($snapshot['http_status']) && $snapshot['http_status'] !== null
                ? (int) $snapshot['http_status']
                : null,
            'fail_count'  => isset($snapshot['fail_count']) ? (int) $snapshot['fail_count'] : 0,
            'checked_at'  => $checkedAt,
            'duration_ms' => isset($snapshot['duration_ms']) && $snapshot['duration_ms'] !== null
                ? (int) $snapshot['duration_ms']
                : null,
            'error'       => $error,
        ];
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function buildSnapshot(array $extra, ?int $durationMs): array
    {
        $status = isset($extra['link_status']) && is_string($extra['link_status'])
            && in_array($extra['link_status'], self::LINK_STATUS_ENUM, true)
            ? $extra['link_status']
            : null;
        $http = isset($extra['last_http_status']) && $extra['last_http_status'] !== null
            && is_numeric($extra['last_http_status'])
            ? (int) $extra['last_http_status']
            : null;
        $fail = isset($extra['fail_count']) && is_numeric($extra['fail_count'])
            ? (int) $extra['fail_count']
            : 0;
        $checkedAt = isset($extra['last_checked_at']) && is_string($extra['last_checked_at'])
            && trim($extra['last_checked_at']) !== ''
            ? TimeFormat::rfc3339($extra['last_checked_at'])
            : null;
        $error = isset($extra['last_error']) && is_string($extra['last_error'])
            && trim($extra['last_error']) !== ''
            ? $extra['last_error']
            : null;

        return [
            'link_status' => $status,
            'http_status' => $http,
            'fail_count'  => $fail,
            'checked_at'  => $checkedAt,
            'duration_ms' => $durationMs,
            'error'       => $error,
        ];
    }

    /**
     * @return array<int, int>
     */
    private function invalidCountMap(array $jobIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $jobIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Db::query(
            "SELECT `job_id`, COUNT(*) AS `cnt` FROM `job_item` WHERE `job_id` IN ({$placeholders}) "
            . "AND JSON_UNQUOTE(JSON_EXTRACT(`after_value`, '$.link_status')) = 'invalid' GROUP BY `job_id`",
            $ids
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['job_id']] = (int) ($row['cnt'] ?? 0);
        }

        return $map;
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
            InputValidator::failField('resource_ids', 'resource_ids 不能超过 ' . self::MAX_RESOURCE_IDS);
        }
        $ids = InputValidator::intList('resource_ids', $raw);
        if (count($ids) !== count($raw)) {
            InputValidator::failField('resource_ids', 'resource_ids 不能重复');
        }

        return $ids;
    }

    /**
     * @param int[] $resourceIds
     * @return array<int, array<string, mixed>>
     */
    private function loadResourcesByIds(array $resourceIds): array
    {
        $rows = Db::table('resource')
            ->whereIn('resource_id', $resourceIds)
            ->field('resource_id,storage_kind,status,extra')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['resource_id']] = $row;
        }
        $ordered = [];
        foreach ($resourceIds as $resourceId) {
            $row = $map[$resourceId] ?? null;
            if ($row === null || (string) ($row['storage_kind'] ?? '') !== 'link_only') {
                InputValidator::failField('resource_ids', '仅允许 link_only 资源');
            }
            $ordered[] = $row;
        }

        return $ordered;
    }

    /**
     * scope=due：按 last_checked_at 升序（NULL 优先）轮转取到期外链；频率/低峰待定。
     *
     * @return array<int, array<string, mixed>>
     */
    private function selectDueResources(int $limit): array
    {
        return Db::table('resource')
            ->where('storage_kind', 'link_only')
            ->where('status', 'published')
            ->field('resource_id,storage_kind,status,extra')
            ->orderRaw('((`extra` IS NULL OR JSON_EXTRACT(`extra`, \'$.last_checked_at\') IS NULL)) DESC, JSON_UNQUOTE(JSON_EXTRACT(`extra`, \'$.last_checked_at\')) ASC, `resource_id` ASC')
            ->limit($limit)
            ->select()
            ->toArray();
    }

    private function sanitizeError(string $error, ?string $code, ?string $url): string
    {
        $text = trim($error);
        if ($text === '') {
            $text = '检查失败';
        }
        if ($url !== null && $url !== '') {
            $text = str_replace($url, '[URL]', $text);
        }
        $text = (string) preg_replace('#https?://\S+#i', '[URL]', $text);
        if ($code !== null && $code !== '') {
            $text = str_replace($code, '***', $text);
        }
        $text = (string) preg_replace('/\s+/', ' ', $text);
        $text = trim($text);
        if ($text === '') {
            $text = '检查失败';
        }

        return mb_substr($text, 0, 200);
    }

    private function whitelist(): LinkWhitelist
    {
        if ($this->whitelistCache === null) {
            $this->whitelistCache = LinkWhitelist::fromSetting();
        }

        return $this->whitelistCache;
    }

    private function assertPermission(array $context, string $permission): void
    {
        $permissions = $context['permissions'] ?? ($context['admin']['permissions'] ?? []);
        if (!is_array($permissions) || !in_array($permission, $permissions, true)) {
            throw new BusinessException(403, 40301, "缺少 {$permission} 权限");
        }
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
