<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\NetdiskAdapterRegistry;
use app\support\NetdiskHttpProbe;
use app\support\NetdiskPageClassifier;
use app\support\NetdiskRateLimiter;
use app\support\TimeFormat;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * 网盘公开分享链接失效检测服务。
 * - 复用 job/job_item（job_type=netdisk_check，target_type=resource，target_key=resource:<id>）；
 * - 结果落 netdisk_check_result（唯一键 resource_id+link_hash，每资源外链最近一条；不存原始 URL/提取码）；
 * - 默认只标记、不自动下架；invalid 仅由后台人工 offline/ignore（confirm=true + 审计）；
 * - 适配器只做解析/探测/分类，不写库、不写审计；限流/冷却/落库/审计由本服务统一完成。
 */
class NetdiskCheckService
{
    public const JOB_TYPE = 'netdisk_check';
    public const STATUS_ENUM = ['valid', 'invalid', 'password_required', 'unknown', 'rate_limited'];
    public const PLATFORM_ENUM = ['baidu', 'aliyun', 'quark', 'pan123', 'tianyi', 'xunlei'];
    public const HANDLE_STATUS_ENUM = ['pending', 'ignored', 'offlined'];
    public const SCOPE_ENUM = ['due', 'resources'];
    public const SKIP_REASON_ENUM = ['unsupported_domain', 'missing_link', 'invalid_url'];
    public const JOB_STATUS_ENUM = ['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled'];
    public const ITEM_STATUS_ENUM = ['pending', 'running', 'success', 'failed', 'skipped'];
    public const ACTION_ENUM = ['offline', 'ignore'];
    public const MAX_RESOURCE_IDS = 200;
    public const MAX_LIMIT = 500;
    public const DEFAULT_LIMIT = 200;
    public const DETAIL_ITEM_LIMIT = 500;
    public const MAX_IDEMPOTENCY_KEY_LEN = 64;
    public const IDEMPOTENCY_TTL_DEFAULT = 86400;
    public const ERROR_CONFLICT = 40902;
    public const ERROR_RATE_LIMITED = 42901;

    private ?array $configCache = null;
    private ?NetdiskHttpProbe $httpProbe = null;
    private ?NetdiskRateLimiter $rateLimiter = null;

    public function __construct(?NetdiskHttpProbe $httpProbe = null, ?NetdiskRateLimiter $rateLimiter = null)
    {
        $this->httpProbe = $httpProbe;
        $this->rateLimiter = $rateLimiter;
    }

    // ============================================================
    // 1. 任务创建（异步，202）与幂等
    // ============================================================

    /**
     * @return array<string, mixed> NetdiskCheckTask
     */
    public function createTask(array $data, array $context, ?string $idempotencyKey = null): array
    {
        $this->assertPermission($context);
        $actorId = $this->adminIdOf($context);

        $cacheKey = null;
        $requestHash = null;
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $key = trim($idempotencyKey);
            if (strlen($key) > self::MAX_IDEMPOTENCY_KEY_LEN) {
                InputValidator::failField('Idempotency-Key', 'Idempotency-Key 长度不能超过 64');
            }
            $cacheKey = 'netdisk_check_create:' . $actorId . ':' . hash('sha256', $key);
            $requestHash = hash(
                'sha256',
                (string) json_encode($this->canonicalize($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
            $cached = Cache::store()->get($cacheKey);
            if (is_array($cached) && isset($cached['request_hash'], $cached['job_id'])) {
                if (!hash_equals((string) $cached['request_hash'], $requestHash)) {
                    throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致');
                }
                $cachedJobId = (int) $cached['job_id'];
                $cachedJob = Db::table('job')
                    ->where('job_id', $cachedJobId)
                    ->where('job_type', self::JOB_TYPE)
                    ->find();
                if ($cachedJob !== null) {
                    return $this->formatTask($cachedJob, $this->computeCounts($cachedJobId));
                }
            }
            $idempotencyKey = $key;
        } else {
            $idempotencyKey = null;
        }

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

        $now = date('Y-m-d H:i:s');
        $total = count($rows);
        $jobId = 0;
        Db::startTrans();
        try {
            $jobId = (int) Db::table('job')->insertGetId([
                'job_type'      => self::JOB_TYPE,
                'status'        => $total > 0 ? 'pending' : 'success',
                'total_count'   => $total,
                'success_count' => 0,
                'failed_count'  => 0,
                'params'        => $this->encodeJson($params),
                'created_by'    => $actorId,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            if ($jobId <= 0) {
                throw new \RuntimeException('create netdisk check job failed');
            }
            foreach ($rows as $row) {
                $resourceId = (int) $row['resource_id'];
                $inserted = (int) Db::table('job_item')->insertGetId([
                    'job_id'        => $jobId,
                    'target_type'   => 'resource',
                    'target_key'    => 'resource:' . $resourceId,
                    'resource_id'   => $resourceId,
                    'status'        => 'pending',
                    'retry_count'   => 0,
                    'error_code'    => null,
                    'error_message' => '',
                    'before_value'  => null,
                    'after_value'   => null,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
                if ($inserted <= 0) {
                    throw new \RuntimeException('create netdisk check job item failed');
                }
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $jobRow = $this->findJobOrFail($jobId);
        $formatted = $this->formatTask($jobRow, $this->computeCounts($jobId));
        $auditAfter = $formatted;
        $auditAfter['reason'] = $this->sanitizeText($reason, 255);
        (new AuditService())->write($actorId, 'netdisk.check', 'job', (string) $jobId, null, $auditAfter);

        if ($cacheKey !== null && $requestHash !== null) {
            Cache::store()->set($cacheKey, [
                'request_hash' => $requestHash,
                'job_id'       => $jobId,
            ], $this->idempotencyTtl());
        }

        return $formatted;
    }

    // ============================================================
    // 2. 任务列表 / 详情
    // ============================================================

    public function listTasks(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $this->assertPermission($context);
        $sortMap = ['job_id' => 'job_id', 'created_at' => 'created_at', 'updated_at' => 'updated_at'];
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
        $countsMap = $this->countsMap($jobIds);

        $list = [];
        foreach ($rows as $row) {
            $id = (int) $row['job_id'];
            $list[] = $this->formatTask($row, $countsMap[$id] ?? $this->emptyCounts());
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
        $this->assertPermission($context);
        $job = $this->findJobOrFail($jobId);
        $rows = Db::table('job_item')
            ->where('job_id', $jobId)
            ->order('item_id', 'asc')
            ->limit(self::DETAIL_ITEM_LIMIT)
            ->select()
            ->toArray();

        return [
            'job'   => $this->formatTask($job, $this->computeCounts($jobId)),
            'items' => array_map([$this, 'formatItem'], $rows),
        ];
    }

    // ============================================================
    // 3. 结果列表 / 单条重检 / 人工处理
    // ============================================================

    public function listResults(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $this->assertPermission($context);
        $sortMap = [
            'result_id'       => 'result_id',
            'last_checked_at' => 'last_checked_at',
            'updated_at'      => 'updated_at',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('netdisk_check_result');
        foreach ([
            'status'        => self::STATUS_ENUM,
            'platform'      => self::PLATFORM_ENUM,
            'handle_status' => self::HANDLE_STATUS_ENUM,
        ] as $field => $allowed) {
            $value = $filters[$field] ?? null;
            if ($value !== null && $value !== '') {
                $query->where($field, InputValidator::enumValue($field, $value, $allowed));
            }
        }
        $resourceId = $filters['resource_id'] ?? null;
        if ($resourceId !== null && $resourceId !== '') {
            $query->where('resource_id', InputValidator::intValue('resource_id', $resourceId, 1));
        }
        $keyword = $filters['keyword'] ?? null;
        if ($keyword !== null && $keyword !== '') {
            if (!is_string($keyword)) {
                InputValidator::failField('keyword', 'keyword 必须为字符串');
            }
            $keyword = trim($keyword);
            if (mb_strlen($keyword) > 128) {
                InputValidator::failField('keyword', 'keyword 长度不能超过 128');
            }
            if ($keyword !== '') {
                $query->where('link_host', 'like', '%' . $keyword . '%');
            }
        }
        if (!empty($filters['last_checked_from'])) {
            $query->where(
                'last_checked_at',
                '>=',
                TimeFormat::parseDateTime($filters['last_checked_from'], 'last_checked_from')
            );
        }
        if (!empty($filters['last_checked_to'])) {
            $query->where(
                'last_checked_at',
                '<=',
                TimeFormat::parseDateTime($filters['last_checked_to'], 'last_checked_to')
            );
        }

        $total = (int) $query->count();
        $query->order($sortMap[$sortField], $sortDir);
        if ($sortField !== 'result_id') {
            $query->order('result_id', 'desc');
        }
        $rows = $query->page($page, $pageSize)->select()->toArray();

        return [
            'list'      => array_map([$this, 'formatResult'], $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * 单条同步重检：按资源当前外链重算 link_hash，外链变更/缺失/不支持返回 409/40902，冷却中 429/42901。
     *
     * @param callable(string, ?string, string): array<string, mixed>|null $prober
     * @return array<string, mixed> NetdiskCheckResult
     */
    public function recheck(int $resultId, array $context, ?callable $prober = null): array
    {
        $this->assertPermission($context);
        $row = $this->findResultOrFail($resultId);

        $resourceId = (int) $row['resource_id'];
        $resource = Db::table('resource')->where('resource_id', $resourceId)->find();
        if ($resource === null) {
            throw new BusinessException(409, self::ERROR_CONFLICT, '资源外链已变更或缺失，请重新创建检测任务');
        }
        $extra = $this->decodeJson($resource['extra'] ?? null) ?? [];
        $url = isset($extra['link_url']) && is_string($extra['link_url']) ? trim($extra['link_url']) : '';
        $code = isset($extra['link_code']) && is_string($extra['link_code']) && trim($extra['link_code']) !== ''
            ? trim($extra['link_code'])
            : null;

        $info = NetdiskAdapterRegistry::analyze($url);
        if (!$info['ok'] || $info['platform'] === null || $info['link_hash'] === null) {
            throw new BusinessException(409, self::ERROR_CONFLICT, '外链已变更或域名不受支持，请重新创建检测任务');
        }
        if (!hash_equals((string) $row['link_hash'], (string) $info['link_hash'])) {
            throw new BusinessException(409, self::ERROR_CONFLICT, '外链已变更，请重新创建检测任务');
        }

        $platform = (string) $info['platform'];
        $host = (string) $info['host'];
        $limiter = $this->rateLimiter();
        if ($limiter->isCoolingDown($host)) {
            throw new BusinessException(429, self::ERROR_RATE_LIMITED, '平台限流冷却中，请稍后重试');
        }

        $probe = $this->probeWithRetry($url, $code, $platform, $host, $prober);
        if ((string) $probe['status'] === 'rate_limited') {
            $limiter->markCooldown($host);
        }

        $beforeAudit = $this->detectionSnapshot($row);
        $now = date('Y-m-d H:i:s');
        Db::table('netdisk_check_result')->where('result_id', $resultId)->update([
            'link_host'       => mb_substr($host, 0, 128),
            'platform'        => $platform,
            'status'          => (string) $probe['status'],
            'http_status'     => $probe['http_status'],
            'error_summary'   => $this->sanitizeText((string) $probe['error_summary'], 255, $code, $url),
            'adapter_version' => $this->adapterVersion(),
            'last_checked_at' => $now,
            'updated_at'      => $now,
        ]);
        $updated = $this->findResultOrFail($resultId);
        $afterAudit = $this->detectionSnapshot($updated);
        (new AuditService())->write(
            $this->adminIdOf($context),
            'netdisk.result_recheck',
            'netdisk_check_result',
            (string) $resultId,
            $beforeAudit,
            $afterAudit
        );

        return $this->formatResult($updated);
    }

    /**
     * 人工处理 invalid 结果：action=offline|ignore，confirm=true 必填；不撤销权益、不批量自动下架。
     *
     * @return array<string, mixed> NetdiskCheckResult
     */
    public function mark(int $resultId, array $data, array $context): array
    {
        $this->assertPermission($context);
        $action = InputValidator::requireEnum($data, 'action', self::ACTION_ENUM);
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        $reason = $this->sanitizeText($reason, 255);

        $row = $this->findResultOrFail($resultId);
        if ((string) $row['status'] !== 'invalid' || (string) $row['handle_status'] !== 'pending') {
            throw new BusinessException(409, self::ERROR_CONFLICT, '仅 invalid 且待处理结果可标记处理');
        }

        $actorId = $this->adminIdOf($context);
        $before = $this->formatResult($row);
        $now = date('Y-m-d H:i:s');

        if ($action === 'ignore') {
            $affected = (int) Db::table('netdisk_check_result')
                ->where('result_id', $resultId)
                ->where('status', 'invalid')
                ->where('handle_status', 'pending')
                ->update([
                    'handle_status' => 'ignored',
                    'handled_by'    => $actorId,
                    'handled_at'    => $now,
                    'handle_reason' => $reason,
                    'updated_at'    => $now,
                ]);
            if ($affected === 0) {
                throw new BusinessException(409, self::ERROR_CONFLICT, '结果状态已变化，请刷新后重试');
            }
        } else {
            $resourceId = (int) $row['resource_id'];
            $resource = Db::table('resource')->where('resource_id', $resourceId)->find();
            if ($resource === null) {
                throw new BusinessException(404, 40401, '资源不存在');
            }
            if ((string) $resource['status'] !== 'published') {
                throw new BusinessException(409, self::ERROR_CONFLICT, '仅 published 状态资源可下架');
            }
            // 复用既有资源下架语义：置 offline、清空 channels、resource_channel 不可见、
            // 同事务写 web_publish_event(offline)、不撤销既有权益、写 resource.offline 审计。
            (new ResourceService())->offline($resourceId, ['reason' => $reason], $context);
            $affected = (int) Db::table('netdisk_check_result')
                ->where('result_id', $resultId)
                ->where('status', 'invalid')
                ->where('handle_status', 'pending')
                ->update([
                    'handle_status' => 'offlined',
                    'handled_by'    => $actorId,
                    'handled_at'    => $now,
                    'handle_reason' => $reason,
                    'updated_at'    => $now,
                ]);
            if ($affected === 0) {
                throw new BusinessException(409, self::ERROR_CONFLICT, '结果状态已变化，请刷新后重试');
            }
        }

        $updated = $this->findResultOrFail($resultId);
        $after = $this->formatResult($updated);
        $after['action'] = $action;
        $after['reason'] = $reason;
        (new AuditService())->write(
            $actorId,
            'netdisk.result_mark',
            'netdisk_check_result',
            (string) $resultId,
            $before,
            $after
        );

        return $this->formatResult($updated);
    }

    // ============================================================
    // 4. 异步 worker 执行
    // ============================================================

    /**
     * @return array<string, mixed> NetdiskCheckTask
     */
    public function executeJob(int $jobId, ?callable $prober = null): array
    {
        $job = $this->findJobOrFail($jobId);
        if ((string) $job['status'] !== 'pending') {
            return $this->formatTask($job, $this->computeCounts($jobId));
        }
        $now = date('Y-m-d H:i:s');
        $claimed = (int) Db::table('job')
            ->where('job_id', $jobId)
            ->where('job_type', self::JOB_TYPE)
            ->where('status', 'pending')
            ->update(['status' => 'running', 'updated_at' => $now]);
        if ($claimed === 0) {
            $current = $this->findJobOrFail($jobId);

            return $this->formatTask($current, $this->computeCounts($jobId));
        }

        $items = Db::table('job_item')
            ->where('job_id', $jobId)
            ->order('item_id', 'asc')
            ->select()
            ->toArray();
        foreach ($items as $item) {
            if ((string) $item['status'] !== 'pending') {
                continue;
            }
            $this->executeItem($jobId, $item, $prober);
            if ($prober === null) {
                $this->sleepBetweenItems();
            }
        }

        $updated = $this->recalcJob($jobId);

        return $this->formatTask($updated, $this->computeCounts($jobId));
    }

    /**
     * @return array{processed: int, failed: array<int, string>}
     */
    public function runPending(int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));
        $jobIds = Db::table('job')
            ->where('job_type', self::JOB_TYPE)
            ->where('status', 'pending')
            ->order('job_id', 'asc')
            ->limit($limit)
            ->column('job_id');
        $processed = 0;
        $failed = [];
        foreach ($jobIds as $id) {
            $jobId = (int) $id;
            try {
                $this->executeJob($jobId);
                $processed++;
            } catch (\Throwable $e) {
                $failed[$jobId] = $e->getMessage();
                Log::error(sprintf('netdisk check job failed: job_id=%d %s', $jobId, $e->getMessage()));
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }

    /**
     * @param callable(string, ?string, string): array<string, mixed>|null $prober
     */
    private function executeItem(int $jobId, array $item, ?callable $prober): void
    {
        $itemId = (int) $item['item_id'];
        $resourceId = (int) $item['resource_id'];
        $now = date('Y-m-d H:i:s');
        Db::table('job_item')->where('item_id', $itemId)->update([
            'status'     => 'running',
            'updated_at' => $now,
        ]);

        try {
            $resource = Db::table('resource')->where('resource_id', $resourceId)->find();
            if ($resource === null) {
                Db::table('job_item')->where('item_id', $itemId)->update([
                    'status'        => 'failed',
                    'error_code'    => 40401,
                    'error_message' => '资源不存在',
                    'updated_at'    => date('Y-m-d H:i:s'),
                ]);

                return;
            }

            $extra = $this->decodeJson($resource['extra'] ?? null) ?? [];
            $url = isset($extra['link_url']) && is_string($extra['link_url']) ? trim($extra['link_url']) : '';
            $code = isset($extra['link_code']) && is_string($extra['link_code']) && trim($extra['link_code']) !== ''
                ? trim($extra['link_code'])
                : null;

            $info = NetdiskAdapterRegistry::analyze($url);
            if (!$info['ok']) {
                $skipReason = $info['skip_reason'];
                if (!is_string($skipReason) || !in_array($skipReason, self::SKIP_REASON_ENUM, true)) {
                    $skipReason = 'invalid_url';
                }
                Db::table('job_item')->where('item_id', $itemId)->update([
                    'status'        => 'skipped',
                    'error_code'    => null,
                    'error_message' => '',
                    'after_value'   => $this->encodeJson([
                        'platform'     => null,
                        'result_id'    => null,
                        'check_status' => null,
                        'http_status'  => null,
                        'skip_reason'  => $skipReason,
                    ]),
                    'updated_at'    => date('Y-m-d H:i:s'),
                ]);

                return;
            }

            $platform = (string) $info['platform'];
            $host = (string) $info['host'];
            $linkHash = (string) $info['link_hash'];
            $limiter = $this->rateLimiter();
            if ($limiter->isCoolingDown($host)) {
                $probe = [
                    'status'          => 'rate_limited',
                    'http_status'     => null,
                    'error_summary'   => '平台限流冷却中',
                    'adapter_version' => $this->adapterVersion(),
                ];
            } else {
                $probe = $this->probeWithRetry($url, $code, $platform, $host, $prober);
                if ((string) $probe['status'] === 'rate_limited') {
                    $limiter->markCooldown($host);
                }
            }

            Db::startTrans();
            try {
                $resultId = $this->upsertResult(
                    $resourceId,
                    $linkHash,
                    $host,
                    $platform,
                    (string) $probe['status'],
                    $probe['http_status'] !== null ? (int) $probe['http_status'] : null,
                    $this->sanitizeText((string) $probe['error_summary'], 255, $code, $url),
                    $this->adapterVersion(),
                    $jobId,
                    $itemId
                );

                Db::table('job_item')->where('item_id', $itemId)->update([
                    'status'        => 'success',
                    'error_code'    => null,
                    'error_message' => '',
                    'after_value'   => $this->encodeJson([
                        'platform'     => $platform,
                        'result_id'    => $resultId,
                        'check_status' => (string) $probe['status'],
                        'http_status'  => $probe['http_status'] !== null ? (int) $probe['http_status'] : null,
                        'skip_reason'  => null,
                    ]),
                    'updated_at'    => date('Y-m-d H:i:s'),
                ]);
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                throw $e;
            }
        } catch (\Throwable $e) {
            $code = $e instanceof BusinessException ? $e->getBizCode() : 50000;
            $message = $e instanceof BusinessException ? $e->getMessage() : '检测执行失败';
            Db::table('job_item')->where('item_id', $itemId)->update([
                'status'        => 'failed',
                'error_code'    => $code,
                'error_message' => $this->sanitizeText($message, 255),
                'updated_at'    => date('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * @param callable(string, ?string, string): array<string, mixed>|null $prober
     * @return array{status: string, http_status: ?int, error_summary: string, adapter_version: string}
     */
    private function probeWithRetry(
        string $url,
        ?string $code,
        string $platform,
        string $host,
        ?callable $prober
    ): array {
        $attempts = (int) $this->cfg('retry_attempts', 2);
        if ($attempts < 1) {
            $attempts = 1;
        }
        if ($attempts > 3) {
            $attempts = 3;
        }
        $version = $this->adapterVersion();
        $last = [
            'status'          => 'unknown',
            'http_status'     => null,
            'error_summary'   => '检测失败',
            'adapter_version' => $version,
        ];

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $limiter = $this->rateLimiter();
            if (!$limiter->acquire($host)) {
                $last = [
                    'status'          => 'unknown',
                    'http_status'     => null,
                    'error_summary'   => '平台并发受限',
                    'adapter_version' => $version,
                ];
                if ($attempt < $attempts) {
                    usleep(200000);
                    continue;
                }
                break;
            }

            $raw = ['http_status' => null, 'body' => '', 'error' => ''];
            try {
                $res = $prober !== null
                    ? $prober($url, $code, $platform)
                    : $this->httpProbe()->probe($url, $code);
                if (is_array($res)) {
                    if (array_key_exists('http_status', $res) && $res['http_status'] !== null) {
                        $raw['http_status'] = (int) $res['http_status'];
                    }
                    if (isset($res['body']) && is_string($res['body'])) {
                        $raw['body'] = $res['body'];
                    }
                    if (isset($res['error']) && is_string($res['error'])) {
                        $raw['error'] = $res['error'];
                    }
                } else {
                    $raw['error'] = '检测结果无效';
                }
            } catch (\Throwable $e) {
                $raw['error'] = '检测异常';
            } finally {
                $limiter->release($host);
            }

            $classified = NetdiskPageClassifier::classify(
                $platform,
                $raw['http_status'],
                $raw['body'],
                $raw['error']
            );
            $last = [
                'status'          => (string) ($classified['status'] ?? 'unknown'),
                'http_status'     => $raw['http_status'],
                'error_summary'   => $this->sanitizeText(
                    (string) ($classified['error_summary'] ?? ''),
                    255,
                    $code,
                    $url
                ),
                'adapter_version' => $version,
            ];

            $transient = ($raw['http_status'] === null && trim($raw['error']) !== '')
                || ($raw['http_status'] !== null && $raw['http_status'] >= 500);
            if (!$transient) {
                break;
            }
            if ($attempt < $attempts) {
                usleep(200000 * $attempt);
            }
        }

        return $last;
    }

    private function upsertResult(
        int $resourceId,
        string $linkHash,
        string $linkHost,
        string $platform,
        string $status,
        ?int $httpStatus,
        string $errorSummary,
        string $adapterVersion,
        int $jobId,
        int $itemId
    ): int {
        if (!in_array($status, self::STATUS_ENUM, true)) {
            $status = 'unknown';
        }
        if (!in_array($platform, self::PLATFORM_ENUM, true)) {
            $platform = 'baidu';
        }
        $now = date('Y-m-d H:i:s');
        $fields = [
            'link_host'       => mb_substr($linkHost, 0, 128),
            'platform'        => $platform,
            'status'          => $status,
            'http_status'     => $httpStatus,
            'error_summary'   => mb_substr($errorSummary, 0, 255),
            'adapter_version' => mb_substr($adapterVersion, 0, 16),
            'last_checked_at' => $now,
            'updated_at'      => $now,
        ];

        $existing = Db::table('netdisk_check_result')
            ->where('resource_id', $resourceId)
            ->where('link_hash', $linkHash)
            ->find();
        if ($existing !== null) {
            $update = $fields;
            if ($jobId > 0) {
                $update['last_job_id'] = $jobId;
                $update['last_item_id'] = $itemId;
            }
            Db::table('netdisk_check_result')
                ->where('result_id', (int) $existing['result_id'])
                ->update($update);

            return (int) $existing['result_id'];
        }

        $insert = array_merge($fields, [
            'resource_id'    => $resourceId,
            'link_hash'      => $linkHash,
            'last_job_id'    => $jobId > 0 ? $jobId : 0,
            'last_item_id'   => $itemId > 0 ? $itemId : 0,
            'handle_status'  => 'pending',
            'handled_by'     => 0,
            'handled_at'     => null,
            'handle_reason'  => '',
            'created_at'     => $now,
        ]);
        try {
            $resultId = (int) Db::table('netdisk_check_result')->insertGetId($insert);
            if ($resultId <= 0) {
                throw new \RuntimeException('create netdisk check result failed');
            }

            return $resultId;
        } catch (\Throwable $e) {
            if (!$this->isDuplicateKey($e)) {
                throw $e;
            }
            $row = Db::table('netdisk_check_result')
                ->where('resource_id', $resourceId)
                ->where('link_hash', $linkHash)
                ->find();
            if ($row === null) {
                throw $e;
            }
            $update = $fields;
            if ($jobId > 0) {
                $update['last_job_id'] = $jobId;
                $update['last_item_id'] = $itemId;
            }
            Db::table('netdisk_check_result')
                ->where('result_id', (int) $row['result_id'])
                ->update($update);

            return (int) $row['result_id'];
        }
    }

    private function recalcJob(int $jobId): array
    {
        $rows = Db::table('job_item')->where('job_id', $jobId)->field('status')->select()->toArray();
        $total = count($rows);
        $success = 0;
        $failed = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $status = (string) $row['status'];
            if ($status === 'success') {
                $success++;
            } elseif ($status === 'failed') {
                $failed++;
            } elseif ($status === 'skipped') {
                $skipped++;
            }
        }
        if ($failed === 0) {
            $status = 'success';
        } elseif ($success > 0) {
            $status = 'partial_failed';
        } else {
            $status = 'failed';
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

    // ============================================================
    // 5. 选择范围与结果格式化
    // ============================================================

    /**
     * scope=due：已发布 link_only 资源，无结果优先 → last_checked_at 升序 → resource_id 升序。
     *
     * @return array<int, array<string, mixed>>
     */
    private function selectDueResources(int $limit): array
    {
        $resources = Db::table('resource')
            ->where('storage_kind', 'link_only')
            ->where('status', 'published')
            ->field('resource_id,storage_kind,status,extra')
            ->order('resource_id', 'asc')
            ->select()
            ->toArray();
        if ($resources === []) {
            return [];
        }

        $ids = array_map(static fn (array $row): int => (int) $row['resource_id'], $resources);
        $resultMap = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = Db::table('netdisk_check_result')
                ->whereIn('resource_id', $chunk)
                ->field('resource_id,link_hash,last_checked_at')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $rid = (int) $row['resource_id'];
                $resultMap[$rid][(string) $row['link_hash']] = (string) $row['last_checked_at'];
            }
        }

        $items = [];
        foreach ($resources as $row) {
            $rid = (int) $row['resource_id'];
            $extra = $this->decodeJson($row['extra'] ?? null) ?? [];
            $url = isset($extra['link_url']) && is_string($extra['link_url']) ? $extra['link_url'] : '';
            $info = NetdiskAdapterRegistry::analyze($url);
            $hash = $info['ok'] && $info['link_hash'] !== null ? (string) $info['link_hash'] : null;
            $checkedAt = ($hash !== null && isset($resultMap[$rid][$hash])) ? $resultMap[$rid][$hash] : null;
            $items[] = [
                'row'             => $row,
                'no_result'       => $checkedAt === null,
                'last_checked_at' => $checkedAt ?? '',
                'resource_id'     => $rid,
            ];
        }
        usort($items, static function (array $a, array $b): int {
            if ($a['no_result'] !== $b['no_result']) {
                return $a['no_result'] ? -1 : 1;
            }
            $cmp = strcmp((string) $a['last_checked_at'], (string) $b['last_checked_at']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return (int) $a['resource_id'] <=> (int) $b['resource_id'];
        });

        $out = [];
        foreach (array_slice($items, 0, $limit) as $item) {
            $out[] = $item['row'];
        }

        return $out;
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

    private function emptyCounts(): array
    {
        return [
            'total'                   => 0,
            'success'                 => 0,
            'failed'                  => 0,
            'skipped'                 => 0,
            'valid_count'             => 0,
            'invalid_count'           => 0,
            'password_required_count' => 0,
            'unknown_count'           => 0,
            'rate_limited_count'      => 0,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function computeCounts(int $jobId): array
    {
        $map = $this->countsMap([$jobId]);

        return $map[$jobId] ?? $this->emptyCounts();
    }

    /**
     * @param int[] $jobIds
     * @return array<int, array<string, int>>
     */
    private function countsMap(array $jobIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $jobIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }
        $map = [];
        foreach ($ids as $id) {
            $map[$id] = $this->emptyCounts();
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = Db::table('job_item')
                ->whereIn('job_id', $chunk)
                ->field('job_id,status,after_value')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $jid = (int) $row['job_id'];
                if (!isset($map[$jid])) {
                    continue;
                }
                $map[$jid]['total']++;
                $status = (string) $row['status'];
                if ($status === 'success') {
                    $map[$jid]['success']++;
                    $after = $this->decodeJson($row['after_value'] ?? null) ?? [];
                    $checkStatus = $after['check_status'] ?? null;
                    if (is_string($checkStatus) && in_array($checkStatus, self::STATUS_ENUM, true)) {
                        $key = $checkStatus . '_count';
                        if (array_key_exists($key, $map[$jid])) {
                            $map[$jid][$key]++;
                        }
                    }
                } elseif ($status === 'failed') {
                    $map[$jid]['failed']++;
                } elseif ($status === 'skipped') {
                    $map[$jid]['skipped']++;
                }
            }
        }

        return $map;
    }

    private function formatTask(array $row, array $counts): array
    {
        $params = $this->decodeJson($row['params'] ?? null) ?? [];
        $scope = 'due';
        if (isset($params['scope']) && is_string($params['scope']) && in_array($params['scope'], self::SCOPE_ENUM, true)) {
            $scope = $params['scope'];
        }

        return [
            'job_id'                  => (int) $row['job_id'],
            'job_type'                => (string) $row['job_type'],
            'scope'                   => $scope,
            'status'                  => (string) $row['status'],
            'total_count'             => (int) ($counts['total'] ?? 0),
            'success_count'           => (int) ($counts['success'] ?? 0),
            'failed_count'            => (int) ($counts['failed'] ?? 0),
            'skipped_count'           => (int) ($counts['skipped'] ?? 0),
            'valid_count'             => (int) ($counts['valid_count'] ?? 0),
            'invalid_count'           => (int) ($counts['invalid_count'] ?? 0),
            'password_required_count' => (int) ($counts['password_required_count'] ?? 0),
            'unknown_count'           => (int) ($counts['unknown_count'] ?? 0),
            'rate_limited_count'      => (int) ($counts['rate_limited_count'] ?? 0),
            'created_by'              => (int) $row['created_by'],
            'created_at'              => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'              => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatItem(array $row): array
    {
        $after = $this->decodeJson($row['after_value'] ?? null) ?? [];
        $status = (string) $row['status'];

        $platform = $after['platform'] ?? null;
        if (!is_string($platform) || !in_array($platform, self::PLATFORM_ENUM, true)) {
            $platform = null;
        }
        $resultId = isset($after['result_id']) && is_numeric($after['result_id']) && (int) $after['result_id'] > 0
            ? (int) $after['result_id']
            : null;
        $checkStatus = $after['check_status'] ?? null;
        if (!is_string($checkStatus) || !in_array($checkStatus, self::STATUS_ENUM, true)) {
            $checkStatus = null;
        }
        $httpStatus = null;
        if (array_key_exists('http_status', $after) && $after['http_status'] !== null && is_numeric($after['http_status'])) {
            $httpStatus = (int) $after['http_status'];
        }
        $skipReason = $after['skip_reason'] ?? null;
        if (!is_string($skipReason) || !in_array($skipReason, self::SKIP_REASON_ENUM, true)) {
            $skipReason = null;
        }
        $errorCode = array_key_exists('error_code', $row) && $row['error_code'] !== null
            ? (int) $row['error_code']
            : null;
        $errorMessage = trim((string) ($row['error_message'] ?? ''));
        if ($status !== 'failed' || $errorMessage === '') {
            $errorMessage = null;
        }

        return [
            'item_id'       => (int) $row['item_id'],
            'job_id'        => (int) $row['job_id'],
            'resource_id'   => (int) $row['resource_id'],
            'platform'      => $platform,
            'status'        => $status,
            'result_id'     => $resultId,
            'check_status'  => $checkStatus,
            'http_status'   => $httpStatus,
            'skip_reason'   => $skipReason,
            'retry_count'   => (int) $row['retry_count'],
            'error_code'    => $errorCode,
            'error_message' => $errorMessage,
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatResult(array $row): array
    {
        $httpStatus = array_key_exists('http_status', $row) && $row['http_status'] !== null
            ? (int) $row['http_status']
            : null;
        $lastJobId = (int) ($row['last_job_id'] ?? 0);
        $lastItemId = (int) ($row['last_item_id'] ?? 0);
        $handledBy = (int) ($row['handled_by'] ?? 0);
        $handledAt = isset($row['handled_at']) && $row['handled_at'] !== null && $row['handled_at'] !== ''
            ? TimeFormat::rfc3339((string) $row['handled_at'])
            : null;

        return [
            'result_id'       => (int) $row['result_id'],
            'resource_id'     => (int) $row['resource_id'],
            'link_host'       => (string) $row['link_host'],
            'platform'        => (string) $row['platform'],
            'status'          => (string) $row['status'],
            'http_status'     => $httpStatus,
            'error_summary'   => (string) ($row['error_summary'] ?? ''),
            'adapter_version' => (string) ($row['adapter_version'] ?? ''),
            'last_checked_at' => TimeFormat::rfc3339((string) $row['last_checked_at']),
            'last_job_id'     => $lastJobId > 0 ? $lastJobId : null,
            'last_item_id'    => $lastItemId > 0 ? $lastItemId : null,
            'handle_status'   => (string) $row['handle_status'],
            'handled_by'      => $handledBy > 0 ? $handledBy : null,
            'handled_at'      => $handledAt,
            'handle_reason'   => (string) ($row['handle_reason'] ?? ''),
            'created_at'      => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'      => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detectionSnapshot(array $row): array
    {
        return [
            'resource_id'     => (int) $row['resource_id'],
            'link_host'       => (string) $row['link_host'],
            'platform'        => (string) $row['platform'],
            'status'          => (string) $row['status'],
            'http_status'     => $row['http_status'] !== null ? (int) $row['http_status'] : null,
            'error_summary'   => (string) ($row['error_summary'] ?? ''),
            'adapter_version' => (string) ($row['adapter_version'] ?? ''),
            'last_checked_at' => TimeFormat::rfc3339((string) $row['last_checked_at']),
        ];
    }

    private function findJobOrFail(int $jobId): array
    {
        $row = Db::table('job')
            ->where('job_id', $jobId)
            ->where('job_type', self::JOB_TYPE)
            ->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '网盘检测任务不存在');
        }

        return $row;
    }

    private function findResultOrFail(int $resultId): array
    {
        $row = Db::table('netdisk_check_result')->where('result_id', $resultId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '网盘检测结果不存在');
        }

        return $row;
    }

    // ============================================================
    // 6. 配置、限流、脱敏与通用辅助
    // ============================================================

    private function configArray(): array
    {
        if ($this->configCache === null) {
            $cfg = [];
            try {
                $loaded = config('netdisk');
                if (is_array($loaded)) {
                    $cfg = $loaded;
                }
            } catch (\Throwable $e) {
                $cfg = [];
            }
            $this->configCache = $cfg;
        }

        return $this->configCache;
    }

    private function cfg(string $key, mixed $default = null): mixed
    {
        $cfg = $this->configArray();

        return array_key_exists($key, $cfg) ? $cfg[$key] : $default;
    }

    private function httpProbe(): NetdiskHttpProbe
    {
        if ($this->httpProbe === null) {
            $this->httpProbe = new NetdiskHttpProbe($this->configArray());
        }

        return $this->httpProbe;
    }

    private function rateLimiter(): NetdiskRateLimiter
    {
        if ($this->rateLimiter === null) {
            $this->rateLimiter = new NetdiskRateLimiter($this->configArray());
        }

        return $this->rateLimiter;
    }

    private function adapterVersion(): string
    {
        $version = trim((string) $this->cfg('adapter_version', NetdiskAdapterRegistry::ADAPTER_VERSION));

        return $version !== '' ? mb_substr($version, 0, 16) : NetdiskAdapterRegistry::ADAPTER_VERSION;
    }

    private function idempotencyTtl(): int
    {
        $ttl = (int) $this->cfg('idempotency_ttl', self::IDEMPOTENCY_TTL_DEFAULT);
        if ($ttl <= 0) {
            try {
                $ttl = (int) config('order.idempotency_ttl', self::IDEMPOTENCY_TTL_DEFAULT);
            } catch (\Throwable $e) {
                $ttl = self::IDEMPOTENCY_TTL_DEFAULT;
            }
        }

        return $ttl > 0 ? $ttl : self::IDEMPOTENCY_TTL_DEFAULT;
    }

    private function sleepBetweenItems(): void
    {
        $interval = (int) $this->cfg('interval_ms', 1000);
        if ($interval <= 0) {
            return;
        }
        $jitter = max(0, (int) $this->cfg('jitter_ms', 1000));
        $ms = $interval + ($jitter > 0 ? random_int(0, $jitter) : 0);
        usleep($ms * 1000);
    }

    private function sanitizeText(string $text, int $maxLen = 255, ?string $code = null, ?string $url = null): string
    {
        $text = trim($text);
        if ($url !== null && $url !== '') {
            $text = str_replace($url, '[URL]', $text);
        }
        $text = (string) preg_replace('#https?://\S+#i', '[URL]', $text);
        if ($code !== null && $code !== '') {
            $text = str_replace($code, '***', $text);
        }
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
        $text = (string) preg_replace('/\s+/', ' ', $text);
        $text = trim($text);

        return mb_substr($text, 0, max(1, $maxLen));
    }

    private function assertPermission(array $context): void
    {
        if (!(new RbacService())->hasPermission($context, 'link.manage')) {
            throw new BusinessException(403, 40301, '无权限');
        }
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }

    private function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map([$this, 'canonicalize'], $value);
        }
        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = $this->canonicalize($v);
        }

        return $value;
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

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }
}
