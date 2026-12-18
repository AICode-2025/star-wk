<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\storage\CosStorage;
use app\support\ImportFileParser;
use app\support\InputValidator;
use app\support\LinkWhitelist;
use app\support\TimeFormat;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * 资源导入服务（contracts/admin.yaml · /imports*）。
 * 复用 job/job_item（job_type=resource_import，target_type=resource，target_key=row:<n>|zip:<sha1(path)>）。
 * 边界：
 * - 创建默认 status=pending，由单实例 worker（php think import:run）消费；
 * - CSV/ZIP 经 ready upload_record 引用，ZIP 内含 manifest.csv 与相对路径文件；
 * - 逐条独立事务执行（校验/去重/创建 draft 资源/绑定上传资产），失败不中断其他项；
 * - Idempotency-Key 24h（管理员+路由+key，同 key 同请求体返回首次结果，不同请求体 409/40901）；
 * - 失败重试仅 failed 子项、retry_count 上限 3；取消 pending/running；写审计 import.create/retry/cancel；
 * - 子项唯一键 uk_job_item_target(job_id, target_type, target_key) 防重复；
 * - 成功项创建资源由 ResourceService 写 audit_log action='resource.create'；
 * - 外部凭据（COS 等）只用配置/环境变量占位或本地 mock，不写死密钥。
 */
class ImportService
{
    public const JOB_TYPE = 'resource_import';
    public const ASYNC_JOB_TYPES = ['resource_import', 'biji_import', 'link_check', 'stat_daily_rollup'];
    public const FORMAT_ENUM = ['csv', 'zip', 'batch'];
    public const DEDUPE_ENUM = ['skip', 'update', 'create'];
    public const STATUS_ENUM = ['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled'];
    public const ITEM_STATUS_ENUM = ['pending', 'running', 'success', 'failed', 'skipped'];
    public const ITEM_TARGET_TYPE = 'resource';
    public const MAX_RETRY = 3;
    public const MAX_BATCH_ITEMS = 200;
    public const MAX_RETRY_ITEM_IDS = 500;
    public const BACKLOG_THRESHOLD_DEFAULT = 500;
    public const THRESHOLD_SETTING_KEY = 'import_backlog_threshold';
    public const IDEMPOTENCY_TTL_DEFAULT = 86400; // 24h
    public const IDEMPOTENCY_ROUTE = '/adminapi/imports';
    public const MIN_IDEMPOTENCY_KEY_LEN = 8;
    public const MAX_IDEMPOTENCY_KEY_LEN = 64;

    private array $uploadConfig;
    private ImportFileParser $parser;
    private int $idempotencyTtl;

    public function __construct(?array $config = null, ?ImportFileParser $parser = null)
    {
        $base = [];
        try {
            $base = config('upload');
            $base = is_array($base) ? $base : [];
        } catch (\Throwable $e) {
            $base = [];
        }
        $merged = $config === null ? $base : array_replace_recursive($base, $config);
        $this->uploadConfig = array_merge([
            'provider'       => 'local',
            'app_env'        => 'local',
            'storage_driver' => 'local',
            'local_root'     => root_path('runtime/storage'),
            'cos'            => [],
        ], $merged);
        $this->parser = $parser ?? new ImportFileParser();
        $ttl = (int) ($this->uploadConfig['idempotency_ttl'] ?? 0);
        if ($ttl <= 0) {
            try {
                $ttl = (int) config('order.idempotency_ttl', self::IDEMPOTENCY_TTL_DEFAULT);
            } catch (\Throwable $e) {
                $ttl = self::IDEMPOTENCY_TTL_DEFAULT;
            }
        }
        $this->idempotencyTtl = $ttl > 0 ? $ttl : self::IDEMPOTENCY_TTL_DEFAULT;
    }

    // ============================================================
    // 1. 创建导入任务
    // ============================================================

    /**
     * @return array{job: array<string, mixed>, error_summary: array<int, array<string, mixed>>}
     */
    public function createImportJob(array $data, array $context, ?string $idempotencyKey = null): array
    {
        $this->assertPermission($context, 'resource.import');
        $actorId = $this->adminIdOf($context);

        $cacheKey = null;
        $requestHash = null;
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $key = trim($idempotencyKey);
            if (strlen($key) < self::MIN_IDEMPOTENCY_KEY_LEN || strlen($key) > self::MAX_IDEMPOTENCY_KEY_LEN) {
                InputValidator::failField('Idempotency-Key', 'Idempotency-Key 长度须为 8-64');
            }
            $cacheKey = 'import_create:' . $actorId . ':' . hash('sha256', $key);
            $requestHash = hash(
                'sha256',
                (string) json_encode($this->canonicalize($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
            $cached = Cache::store()->get($cacheKey);
            if (is_array($cached) && isset($cached['request_hash'], $cached['data'])) {
                if (hash_equals((string) $cached['request_hash'], $requestHash)) {
                    return (array) $cached['data'];
                }
                throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致');
            }
            $idempotencyKey = $key;
        } else {
            $idempotencyKey = null;
        }

        // 请求级字段校验（不创建 job）
        $format = InputValidator::requireEnum($data, 'format', self::FORMAT_ENUM);
        $dryRun = false;
        if (array_key_exists('dry_run', $data) && $data['dry_run'] !== null) {
            if (!is_bool($data['dry_run'])) {
                InputValidator::failField('dry_run', 'dry_run 必须为布尔值');
            }
            $dryRun = (bool) $data['dry_run'];
        }
        $dedupePolicy = InputValidator::optionalEnum($data, 'dedupe_policy', self::DEDUPE_ENUM, 'skip') ?? 'skip';
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        $manifestPath = InputValidator::optionalString($data, 'manifest_path', 255, true, 'manifest.csv') ?? 'manifest.csv';

        $uploadId = 0;
        $uploadRecord = null;
        if ($format === 'csv' || $format === 'zip') {
            if (!array_key_exists('upload_id', $data) || $data['upload_id'] === null || $data['upload_id'] === '') {
                InputValidator::failField('upload_id', 'upload_id 必填');
            }
            $uploadId = InputValidator::intValue('upload_id', $data['upload_id'], 1);
        }

        // 积压阈值（超过拒绝新建并告警）
        $backlog = $this->getBacklog();
        if (($backlog['backlog_exceeded'] ?? false) === true) {
            throw new BusinessException(429, 42902, '导入任务积压超过阈值，请稍后重试');
        }

        // 解析条目（请求级格式错误 422/42210 不创建任务）
        $entries = [];
        if ($format === 'batch') {
            if (!array_key_exists('items', $data) || $data['items'] === null) {
                InputValidator::failField('items', 'items 必填');
            }
            $entries = $this->parser->parseBatch($data['items']);
        } else {
            $uploadRecord = $this->findUploadRecord((int) $uploadId);
            if ($uploadRecord === null || (string) ($uploadRecord['status'] ?? '') !== 'ready') {
                throw new BusinessException(
                    422,
                    42210,
                    'upload_id 对应上传记录不存在或未就绪',
                    ['fields' => ['upload_id' => ['upload_id 对应上传记录不存在或未就绪']]]
                );
            }
            $this->assertUploadMatchesFormat($uploadRecord, $format);
            $content = $this->readUploadContent($uploadRecord);
            if ($format === 'csv') {
                $entries = $this->parser->parseCsv($content);
            } else {
                $manifestPath = $this->parser->validateRelativePath($manifestPath, 'manifest_path');
                $tmpZip = $this->writeTempFile($content);
                try {
                    $entries = $this->parser->parseZip($tmpZip, $manifestPath);
                } finally {
                    if (is_file($tmpZip)) {
                        @unlink($tmpZip);
                    }
                }
            }
        }

        // 归一化目标键并校验任务内唯一
        $itemPlans = [];
        $seenTargetKeys = [];
        foreach ($entries as $entry) {
            $rowNo = (int) ($entry['row_no'] ?? 0);
            $file = isset($entry['file']) && is_string($entry['file']) && $entry['file'] !== '' ? $entry['file'] : null;
            if ($format !== 'zip') {
                $file = null;
            }
            $targetKey = $this->parser->computeTargetKey($format, $rowNo, $file);
            if (isset($seenTargetKeys[$targetKey])) {
                throw new BusinessException(
                    422,
                    42210,
                    '导入清单存在重复目标键: ' . $targetKey,
                    ['fields' => ['file' => ['导入清单存在重复目标键']]]
                );
            }
            $seenTargetKeys[$targetKey] = true;
            $before = is_array($entry['data'] ?? null) ? $entry['data'] : [];
            $before['_row_no'] = $rowNo;
            if ($file !== null) {
                $before['_file'] = $file;
            }
            $itemPlans[] = [
                'row_no'     => $rowNo,
                'target_key' => $targetKey,
                'before'     => $before,
            ];
        }
        if ($itemPlans === []) {
            throw new BusinessException(422, 42210, '导入任务没有可执行条目', ['fields' => ['items' => ['导入任务没有可执行条目']]]);
        }

        $params = [
            'format'        => $format,
            'dry_run'       => $dryRun,
            'dedupe_policy' => $dedupePolicy,
            'reason'        => $reason,
        ];
        if ($format === 'zip') {
            $params['manifest_path'] = $manifestPath;
        }
        if ($uploadRecord !== null) {
            $params['upload_id'] = (int) $uploadId;
            $filename = (string) ($uploadRecord['original_name'] ?? '');
            if ($filename !== '') {
                $params['filename'] = mb_substr($filename, 0, 255);
            }
        }
        if ($idempotencyKey !== null) {
            $params['idempotency_key'] = $idempotencyKey;
        }

        $now = date('Y-m-d H:i:s');
        $jobId = 0;
        Db::startTrans();
        try {
            $jobId = (int) Db::table('job')->insertGetId([
                'job_type'      => self::JOB_TYPE,
                'status'        => 'pending',
                'total_count'   => count($itemPlans),
                'success_count' => 0,
                'failed_count'  => 0,
                'params'        => $this->encodeJson($params),
                'created_by'    => $actorId,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            if ($jobId <= 0) {
                throw new \RuntimeException('create import job failed');
            }
            foreach ($itemPlans as $plan) {
                Db::table('job_item')->insert([
                    'job_id'        => $jobId,
                    'target_type'   => self::ITEM_TARGET_TYPE,
                    'target_key'    => $plan['target_key'],
                    'row_no'        => $plan['row_no'],
                    'resource_id'   => 0,
                    'status'        => 'pending',
                    'retry_count'   => 0,
                    'error_code'    => null,
                    'error_message' => '',
                    'before_value'  => $this->encodeJson($plan['before']),
                    'after_value'   => null,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $jobRow = $this->findJobOrFail($jobId);
        $detail = $this->buildDetail($jobRow);
        (new AuditService())->write(
            $actorId,
            'import.create',
            'job',
            (string) $jobId,
            null,
            $this->auditJobSummary($jobRow, ['reason' => $reason])
        );
        if ($cacheKey !== null && $requestHash !== null) {
            Cache::store()->set($cacheKey, [
                'request_hash' => $requestHash,
                'data'         => $detail,
            ], $this->idempotencyTtl);
        }

        return $detail;
    }

    // ============================================================
    // 2. 查询：列表 / 详情 / 逐条明细 / 积压
    // ============================================================

    public function listImportJobs(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $this->assertPermission($context, 'resource.import');
        $sortMap = ['job_id' => 'job_id', 'created_at' => 'created_at', 'updated_at' => 'updated_at'];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('job')->where('job_type', self::JOB_TYPE);

        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $format = $filters['format'] ?? '';
        if ($format !== null && $format !== '') {
            $format = InputValidator::enumValue('format', $format, self::FORMAT_ENUM);
            $query->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(`params`, '$.format')) = ?", [$format]);
        }
        if (!empty($filters['created_from'])) {
            $query->where('created_at', '>=', TimeFormat::parseDateTime($filters['created_from'], 'created_from'));
        }
        if (!empty($filters['created_to'])) {
            $query->where('created_at', '<=', TimeFormat::parseDateTime($filters['created_to'], 'created_to'));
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
                $query->where('created_by', $adminId);
            } else {
                $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
                $query->whereRaw(
                    '(`job`.`created_by` = ? OR EXISTS (SELECT 1 FROM `job_item` ji '
                    . 'INNER JOIN `resource_category_rel` rcr ON rcr.resource_id = ji.resource_id '
                    . 'WHERE ji.job_id = `job`.`job_id` AND rcr.category_id IN (' . $placeholders . ')))',
                    array_merge([$adminId], $allowedIds)
                );
            }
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

    public function getImportJob(int $jobId, array $context): array
    {
        $this->assertPermission($context, 'resource.import');
        $job = $this->findImportJobOrFail($jobId);
        $this->assertJobAccess($job, $context);

        return $this->buildDetail($job);
    }

    public function listImportItems(
        int $jobId,
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $this->assertPermission($context, 'resource.import');
        $job = $this->findImportJobOrFail($jobId);
        $this->assertJobAccess($job, $context);

        $sortMap = ['item_id' => 'item_id', 'created_at' => 'created_at', 'updated_at' => 'updated_at'];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('job_item')->where('job_id', $jobId);
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::ITEM_STATUS_ENUM));
        }
        $keyword = $filters['keyword'] ?? '';
        if ($keyword !== null && $keyword !== '') {
            if (!is_string($keyword)) {
                InputValidator::failField('keyword', 'keyword 必须为字符串');
            }
            $keyword = trim($keyword);
            if (mb_strlen($keyword) > 128) {
                InputValidator::failField('keyword', 'keyword 长度不能超过 128');
            }
            if ($keyword !== '') {
                $query->where('target_key', 'like', '%' . $keyword . '%');
            }
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => array_map([$this, 'formatItem'], $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function getBacklog(): array
    {
        $threshold = $this->getBacklogThreshold();
        $types = self::ASYNC_JOB_TYPES;

        $activeJobs = Db::table('job')
            ->whereIn('job_type', $types)
            ->whereIn('status', ['pending', 'running'])
            ->select()
            ->toArray();

        $byType = [];
        foreach ($types as $type) {
            $byType[$type] = ['job_type' => $type, 'pending_jobs' => 0, 'running_jobs' => 0, 'queued_items' => 0];
        }
        $pendingJobs = 0;
        $runningJobs = 0;
        $oldestPending = null;
        foreach ($activeJobs as $row) {
            $type = (string) $row['job_type'];
            if (!isset($byType[$type])) {
                continue;
            }
            if ((string) $row['status'] === 'pending') {
                $pendingJobs++;
                $byType[$type]['pending_jobs']++;
                $created = (string) $row['created_at'];
                if ($oldestPending === null || strcmp($created, $oldestPending) < 0) {
                    $oldestPending = $created;
                }
            } elseif ((string) $row['status'] === 'running') {
                $runningJobs++;
                $byType[$type]['running_jobs']++;
            }
        }

        $queuedItems = (int) Db::table('job_item')
            ->alias('ji')
            ->join('job j', 'j.job_id = ji.job_id')
            ->whereIn('j.job_type', $types)
            ->whereIn('ji.status', ['pending', 'running'])
            ->count();
        $queuedByTypeRows = Db::table('job_item')
            ->alias('ji')
            ->join('job j', 'j.job_id = ji.job_id')
            ->whereIn('j.job_type', $types)
            ->whereIn('ji.status', ['pending', 'running'])
            ->field('j.job_type AS job_type, COUNT(*) AS c')
            ->group('j.job_type')
            ->select()
            ->toArray();
        foreach ($queuedByTypeRows as $row) {
            $type = (string) $row['job_type'];
            if (isset($byType[$type])) {
                $byType[$type]['queued_items'] = (int) $row['c'];
            }
        }

        $since = date('Y-m-d H:i:s', time() - 86400);
        $failedJobs24h = (int) Db::table('job')
            ->whereIn('job_type', $types)
            ->where('status', 'failed')
            ->where('updated_at', '>=', $since)
            ->count();

        $oldestPendingAt = $oldestPending !== null ? TimeFormat::rfc3339($oldestPending) : null;
        $oldestPendingAge = null;
        if ($oldestPending !== null) {
            $ts = strtotime($oldestPending);
            if ($ts !== false) {
                $oldestPendingAge = max(0, time() - $ts);
            }
        }

        $exceeded = ($pendingJobs + $runningJobs) > $threshold || $queuedItems > $threshold;
        if ($exceeded) {
            Log::warning(sprintf(
                'import backlog exceeded: threshold=%d pending_jobs=%d running_jobs=%d queued_items=%d',
                $threshold,
                $pendingJobs,
                $runningJobs,
                $queuedItems
            ));
            (new AlertService())->notify(
                'import.backlog_exceeded',
                '导入任务积压超过阈值',
                [
                    'threshold'       => $threshold,
                    'pending_jobs'    => $pendingJobs,
                    'running_jobs'    => $runningJobs,
                    'queued_items'    => $queuedItems,
                    'failed_jobs_24h' => $failedJobs24h,
                ],
                ['level' => 'warning', 'dedupe_key' => 'import.backlog_exceeded']
            );
        }

        return [
            'sampled_at'                 => date('c'),
            'backlog_threshold'          => $threshold,
            'backlog_exceeded'           => $exceeded,
            'alert_active'               => $exceeded,
            'pending_jobs'               => $pendingJobs,
            'running_jobs'               => $runningJobs,
            'queued_items'               => $queuedItems,
            'failed_jobs_24h'            => $failedJobs24h,
            'oldest_pending_at'          => $oldestPendingAt,
            'oldest_pending_age_seconds' => $oldestPendingAge,
            'by_type'                    => array_values($byType),
            'threshold_setting_key'      => self::THRESHOLD_SETTING_KEY,
        ];
    }

    // ============================================================
    // 3. 执行（worker / 测试直调）：CSV/ZIP/batch 逐条处理
    // ============================================================

    public function executeJob(int $jobId, array $context = []): array
    {
        if ($context !== []) {
            $this->assertPermission($context, 'resource.import');
        }
        $job = $this->findImportJobOrFail($jobId);
        if ((string) $job['status'] !== 'pending') {
            return $this->buildDetail($job);
        }

        $now = date('Y-m-d H:i:s');
        $claimed = Db::table('job')
            ->where('job_id', $jobId)
            ->where('status', 'pending')
            ->where('job_type', self::JOB_TYPE)
            ->update(['status' => 'running', 'updated_at' => $now]);
        if ((int) $claimed === 0) {
            return $this->buildDetail($this->findJobOrFail($jobId));
        }
        $job = $this->findJobOrFail($jobId);
        $params = $this->decodeJson($job['params'] ?? null) ?? [];
        $format = (string) ($params['format'] ?? '');
        $actorId = $context !== [] ? $this->adminIdOf($context) : (int) ($job['created_by'] ?? 0);
        $execContext = $context !== [] ? $context : $this->workerContext($actorId);

        $zipPath = null;
        $zipError = null;
        if ($format === 'zip') {
            try {
                $uploadId = (int) ($params['upload_id'] ?? 0);
                $record = $this->findUploadRecord($uploadId);
                if ($record === null || (string) ($record['status'] ?? '') !== 'ready') {
                    throw new BusinessException(422, 42210, 'ZIP 源文件上传记录不存在或未就绪');
                }
                $zipPath = $this->materializeUploadFilePath($record);
            } catch (\Throwable $e) {
                $zipError = $e instanceof BusinessException ? $e->getMessage() : 'ZIP 源文件不可用';
            }
        }

        $items = Db::table('job_item')->where('job_id', $jobId)->order('item_id', 'asc')->select()->toArray();
        try {
            foreach ($items as $item) {
                $currentParams = $this->decodeJson(
                    (string) Db::table('job')->where('job_id', $jobId)->value('params')
                ) ?? [];
                if (!empty($currentParams['cancel_requested'])) {
                    $this->skipPendingItems($jobId, (string) $item['item_id']);
                    break;
                }
                if ((string) $item['status'] !== 'pending') {
                    continue;
                }
                $this->processItem($job, $item, $params, $execContext, $zipPath, $zipError);
            }
        } finally {
            if ($zipPath !== null && $format === 'zip' && $zipPath !== $this->localPathOfUploadRecord(
                $this->findUploadRecord((int) ($params['upload_id'] ?? 0)) ?? []
            )) {
                if (is_file($zipPath)) {
                    @unlink($zipPath);
                }
            }
        }

        $updatedJob = $this->recalcJob($jobId);
        Log::info(sprintf(
            'import job executed: job_id=%d status=%s success=%d failed=%d',
            $jobId,
            (string) $updatedJob['status'],
            (int) $updatedJob['success_count'],
            (int) $updatedJob['failed_count']
        ));

        return $this->buildDetail($updatedJob);
    }

    /**
     * worker 批量取 pending 任务执行（单实例 cron/worker 调用）。
     *
     * @return array{processed:int, job_ids:array<int,int>, failed:array<int,string>}
     */
    public function runPendingJobs(int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));
        $jobIds = Db::table('job')
            ->where('job_type', self::JOB_TYPE)
            ->where('status', 'pending')
            ->order('job_id', 'asc')
            ->limit($limit)
            ->column('job_id');
        $processed = 0;
        $done = [];
        $failed = [];
        foreach ($jobIds as $id) {
            $jobId = (int) $id;
            try {
                $this->executeJob($jobId);
                $processed++;
                $done[] = $jobId;
            } catch (\Throwable $e) {
                $failed[$jobId] = $e->getMessage();
                Log::error(sprintf('import job execute failed: job_id=%d %s', $jobId, $e->getMessage()));
            }
        }

        return ['processed' => $processed, 'job_ids' => $done, 'failed' => $failed];
    }

    // ============================================================
    // 4. 重试失败项 / 取消
    // ============================================================

    public function retryFailed(int $jobId, array $data, array $context): array
    {
        $this->assertPermission($context, 'resource.import');
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        $requestedIds = null;
        if (array_key_exists('item_ids', $data) && $data['item_ids'] !== null) {
            $rawIds = $data['item_ids'];
            if (!is_array($rawIds) || $rawIds === []) {
                InputValidator::failField('item_ids', 'item_ids 必须为非空数组');
            }
            if (count($rawIds) > self::MAX_RETRY_ITEM_IDS) {
                InputValidator::failField('item_ids', 'item_ids 最多 ' . self::MAX_RETRY_ITEM_IDS . ' 项');
            }
            $requestedIds = [];
            $seen = [];
            foreach ($rawIds as $raw) {
                if (is_int($raw)) {
                    $id = $raw;
                } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
                    $id = (int) trim($raw);
                } else {
                    InputValidator::failField('item_ids', 'item_ids 元素必须为正整数');
                }
                if ($id <= 0) {
                    InputValidator::failField('item_ids', 'item_ids 元素必须为正整数');
                }
                if (isset($seen[$id])) {
                    InputValidator::failField('item_ids', 'item_ids 不能重复');
                }
                $seen[$id] = true;
                $requestedIds[] = $id;
            }
        }

        $job = $this->findImportJobOrFail($jobId);
        $this->assertJobAccess($job, $context);
        $jobStatus = (string) $job['status'];
        if (!in_array($jobStatus, ['failed', 'partial_failed'], true)) {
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
        $failedMap = [];
        foreach ($failedItems as $item) {
            $failedMap[(int) $item['item_id']] = $item;
        }
        $selected = [];
        if ($requestedIds !== null) {
            $jobItemIds = array_map('intval', Db::table('job_item')->where('job_id', $jobId)->column('item_id'));
            foreach ($requestedIds as $id) {
                if (!in_array($id, $jobItemIds, true) || !isset($failedMap[$id])) {
                    InputValidator::failField('item_ids', 'item_ids 含不存在或非失败状态的子项');
                }
                $selected[] = $failedMap[$id];
            }
        } else {
            $selected = $failedItems;
        }
        foreach ($selected as $item) {
            if ((int) $item['retry_count'] >= self::MAX_RETRY) {
                throw new BusinessException(409, 40902, '失败项已达到重试上限');
            }
        }

        $params = $this->decodeJson($job['params'] ?? null) ?? [];
        $beforeJob = $this->formatJob($job);
        $now = date('Y-m-d H:i:s');
        $selectedIds = array_map(fn ($it) => (int) $it['item_id'], $selected);
        Db::startTrans();
        try {
            foreach ($selected as $item) {
                Db::table('job_item')
                    ->where('item_id', (int) $item['item_id'])
                    ->update([
                        'status'        => 'pending',
                        'retry_count'   => (int) $item['retry_count'] + 1,
                        'error_code'    => null,
                        'error_message' => '',
                        'after_value'   => null,
                        'updated_at'    => $now,
                    ]);
            }
            Db::table('job')->where('job_id', $jobId)->update([
                'status'     => 'running',
                'updated_at' => $now,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $job = $this->findJobOrFail($jobId);
        $actorId = $this->adminIdOf($context);
        $format = (string) ($params['format'] ?? '');
        $zipPath = null;
        $zipError = null;
        if ($format === 'zip') {
            try {
                $record = $this->findUploadRecord((int) ($params['upload_id'] ?? 0));
                if ($record === null || (string) ($record['status'] ?? '') !== 'ready') {
                    throw new BusinessException(422, 42210, 'ZIP 源文件上传记录不存在或未就绪');
                }
                $zipPath = $this->materializeUploadFilePath($record);
            } catch (\Throwable $e) {
                $zipError = $e instanceof BusinessException ? $e->getMessage() : 'ZIP 源文件不可用';
            }
        }
        try {
            foreach ($selectedIds as $itemId) {
                $item = Db::table('job_item')->where('item_id', $itemId)->find();
                if ($item === null) {
                    continue;
                }
                $this->processItem($job, $item, $params, $context, $zipPath, $zipError);
            }
        } finally {
            if ($format === 'zip' && $zipPath !== null && is_file($zipPath)) {
                $record = $this->findUploadRecord((int) ($params['upload_id'] ?? 0));
                if ($record === null || $zipPath !== $this->localPathOfUploadRecord($record)) {
                    @unlink($zipPath);
                }
            }
        }

        $updatedJob = $this->recalcJob($jobId);
        $afterJob = $this->formatJob($updatedJob);
        $afterJob['retried_item_ids'] = $selectedIds;
        $afterJob['reason'] = $reason;
        (new AuditService())->write(
            $actorId,
            'import.retry',
            'job',
            (string) $jobId,
            $beforeJob,
            $afterJob
        );

        return $this->buildDetail($updatedJob);
    }

    public function cancelImportJob(int $jobId, array $data, array $context): array
    {
        $this->assertPermission($context, 'resource.import');
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        $job = $this->findImportJobOrFail($jobId);
        $this->assertJobAccess($job, $context);
        $status = (string) $job['status'];
        if (!in_array($status, ['pending', 'running'], true)) {
            throw new BusinessException(409, 40902, '终态任务不可取消');
        }

        $beforeJob = $this->formatJob($job);
        $params = $this->decodeJson($job['params'] ?? null) ?? [];
        $params['cancel_requested'] = true;
        $params['cancel_reason'] = $reason;
        $now = date('Y-m-d H:i:s');
        $actorId = $this->adminIdOf($context);

        Db::startTrans();
        try {
            $newStatus = $status;
            if ($status === 'pending') {
                $newStatus = 'cancelled';
            }
            Db::table('job')->where('job_id', $jobId)->update([
                'status'     => $newStatus,
                'params'     => $this->encodeJson($params),
                'updated_at' => $now,
            ]);
            // 停止派发新子项：待执行子项置 skipped
            Db::table('job_item')
                ->where('job_id', $jobId)
                ->where('status', 'pending')
                ->update([
                    'status'        => 'skipped',
                    'error_code'    => null,
                    'error_message' => '',
                    'after_value'   => $this->encodeJson(['skipped_reason' => 'cancelled']),
                    'updated_at'    => $now,
                ]);
            if ($status === 'running') {
                // 已有子项执行中：等其完成后由 worker 收敛为 cancelled；无执行中子项时可直接 cancelled
                $runningCount = (int) Db::table('job_item')
                    ->where('job_id', $jobId)
                    ->where('status', 'running')
                    ->count();
                if ($runningCount === 0) {
                    $newStatus = 'cancelled';
                    Db::table('job')->where('job_id', $jobId)->update([
                        'status'     => 'cancelled',
                        'updated_at' => $now,
                    ]);
                }
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $updated = $this->findJobOrFail($jobId);
        $afterJob = $this->formatJob($updated);
        $afterJob['reason'] = $reason;
        $afterJob['cancel_requested'] = true;
        (new AuditService())->write(
            $actorId,
            'import.cancel',
            'job',
            (string) $jobId,
            $beforeJob,
            $afterJob
        );

        return $this->formatJob($updated);
    }

    // ============================================================
    // 5. 内部：逐条执行 / 去重 / 资产绑定 / 状态收敛
    // ============================================================

    private function processItem(
        array $job,
        array $item,
        array $params,
        array $context,
        ?string $zipPath,
        ?string $zipError
    ): void {
        $jobId = (int) $job['job_id'];
        $itemId = (int) $item['item_id'];
        $now = date('Y-m-d H:i:s');
        Db::table('job_item')->where('item_id', $itemId)->update([
            'status'     => 'running',
            'updated_at' => $now,
        ]);

        $result = [
            'status'        => 'failed',
            'resource_id'   => 0,
            'error_code'    => 50000,
            'error_message' => '导入条目处理失败',
            'after'         => null,
        ];
        try {
            $result = $this->executeItem($job, $item, $params, $context, $zipPath, $zipError);
        } catch (BusinessException $e) {
            $result = [
                'status'        => 'failed',
                'resource_id'   => 0,
                'error_code'    => $e->getBizCode(),
                'error_message' => mb_substr($e->getMessage(), 0, 255),
                'after'         => null,
            ];
        } catch (\Throwable $e) {
            Log::error(sprintf(
                'import item failed: job_id=%d item_id=%d %s',
                $jobId,
                $itemId,
                $e->getMessage()
            ));
            $result = [
                'status'        => 'failed',
                'resource_id'   => 0,
                'error_code'    => 50000,
                'error_message' => '导入条目处理失败',
                'after'         => null,
            ];
        }

        Db::table('job_item')->where('item_id', $itemId)->update([
            'status'        => $result['status'],
            'resource_id'   => (int) $result['resource_id'],
            'error_code'    => $result['status'] === 'failed' ? (int) $result['error_code'] : null,
            'error_message' => $result['status'] === 'failed' ? (string) $result['error_message'] : '',
            'after_value'   => $result['after'] === null ? null : $this->encodeJson((array) $result['after']),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array{status:string, resource_id:int, error_code:?int, error_message:string, after:?array}
     */
    private function executeItem(
        array $job,
        array $item,
        array $params,
        array $context,
        ?string $zipPath,
        ?string $zipError
    ): array {
        $format = (string) ($params['format'] ?? '');
        $dryRun = (bool) ($params['dry_run'] ?? false);
        $dedupePolicy = (string) ($params['dedupe_policy'] ?? 'skip');
        $before = $this->decodeJson($item['before_value'] ?? null) ?? [];
        $rowNo = (int) ($before['_row_no'] ?? $item['row_no'] ?? 0);
        $file = isset($before['_file']) && is_string($before['_file']) && $before['_file'] !== ''
            ? $before['_file']
            : null;
        unset($before['_row_no'], $before['_file']);
        $data = $before;

        $uploadService = new UploadService($this->uploadConfig);
        $resourceService = new ResourceService(LinkWhitelist::fromSetting(), $uploadService);

        if ($format === 'zip' && $file !== null) {
            if ($zipError !== null) {
                throw new BusinessException(422, 42210, $zipError);
            }
            if ($zipPath === null) {
                throw new BusinessException(422, 42210, 'ZIP 源文件不可用');
            }
            $content = $this->parser->readZipEntry($zipPath, $file);
            if ($content === null) {
                throw new BusinessException(422, 42210, 'ZIP 条目不存在: ' . $file);
            }
            $storageKind = (string) ($data['storage_kind'] ?? '');
            if ($storageKind === 'hosted') {
                $attached = $this->storeImportAsset($content, $file, $job, $context);
                $assets = isset($data['assets']) && is_array($data['assets']) ? $data['assets'] : [];
                $assets[] = $attached['asset_input'];
                $data['assets'] = $assets;
                if (!isset($data['size_bytes'])) {
                    $data['size_bytes'] = $attached['size_bytes'];
                }
                if (!isset($data['checksum_sha256']) || $data['checksum_sha256'] === '') {
                    $data['checksum_sha256'] = $attached['checksum_sha256'];
                }
                if (!isset($data['format']) || $data['format'] === '') {
                    $data['format'] = $attached['format'];
                }
                if (!isset($data['storage_provider']) || $data['storage_provider'] === '') {
                    $data['storage_provider'] = $attached['provider'];
                }
            }
        }

        // 去重：checksum_sha256 / source_ref
        $checksum = '';
        if (isset($data['checksum_sha256']) && is_string($data['checksum_sha256'])
            && preg_match('/^[a-fA-F0-9]{64}$/', trim($data['checksum_sha256'])) === 1) {
            $checksum = strtolower(trim($data['checksum_sha256']));
        }
        $sourceRef = isset($data['source_ref']) && is_string($data['source_ref']) ? trim($data['source_ref']) : '';
        if ($dedupePolicy !== 'create') {
            $existing = $this->findDedupeTarget($checksum, $sourceRef);
            if ($existing !== null) {
                $existingId = (int) $existing['resource_id'];
                $by = $checksum !== '' && strtolower((string) ($existing['checksum_sha256'] ?? '')) === $checksum
                    ? 'checksum_sha256'
                    : 'source_ref';
                if ($dedupePolicy === 'skip') {
                    return [
                        'status'        => 'skipped',
                        'resource_id'   => 0,
                        'error_code'    => null,
                        'error_message' => '',
                        'after'         => [
                            'dedupe_hit'          => true,
                            'dedupe_by'           => $by,
                            'existing_resource_id' => $existingId,
                            'dry_run'             => $dryRun,
                        ],
                    ];
                }
                // update：仅更新既有草稿；非草稿按 skipped 处理
                if ((string) ($existing['status'] ?? '') !== 'draft') {
                    return [
                        'status'        => 'skipped',
                        'resource_id'   => 0,
                        'error_code'    => null,
                        'error_message' => '',
                        'after'         => [
                            'dedupe_hit'           => true,
                            'dedupe_by'            => $by,
                            'existing_resource_id' => $existingId,
                            'skipped_reason'       => 'existing_not_draft',
                            'dry_run'              => $dryRun,
                        ],
                    ];
                }
                if ($dryRun) {
                    $this->dryRunValidate(function () use ($resourceService, $existingId, $data, $context) {
                        $resourceService->update($existingId, $data, $context);
                    });

                    return [
                        'status'        => 'success',
                        'resource_id'   => 0,
                        'error_code'    => null,
                        'error_message' => '',
                        'after'         => [
                            'dry_run'                => true,
                            'dedupe_hit'             => true,
                            'dedupe_by'              => $by,
                            'would_update_resource_id' => $existingId,
                        ],
                    ];
                }
                $updated = $resourceService->update($existingId, $data, $context);

                return [
                    'status'        => 'success',
                    'resource_id'   => (int) $updated['resource_id'],
                    'error_code'    => null,
                    'error_message' => '',
                    'after'         => [
                        'resource_id' => (int) $updated['resource_id'],
                        'status'      => (string) ($updated['status'] ?? 'draft'),
                        'dedupe_hit'  => true,
                        'dedupe_by'   => $by,
                        'updated'     => true,
                        'dry_run'     => false,
                    ],
                ];
            }
        }

        // 创建草稿资源（dry_run 走事务回滚校验，不落库）
        if ($dryRun) {
            $this->dryRunValidate(function () use ($resourceService, $data, $context) {
                $resourceService->create($data, $context);
            });

            return [
                'status'        => 'success',
                'resource_id'   => 0,
                'error_code'    => null,
                'error_message' => '',
                'after'         => [
                    'dry_run' => true,
                    'status'  => 'draft',
                    'row_no'  => $rowNo,
                ],
            ];
        }

        $created = $resourceService->create($data, $context);
        $resourceId = (int) ($created['resource_id'] ?? 0);

        return [
            'status'        => 'success',
            'resource_id'   => $resourceId,
            'error_code'    => null,
            'error_message' => '',
            'after'         => [
                'resource_id' => $resourceId,
                'status'      => (string) ($created['status'] ?? 'draft'),
                'dry_run'     => false,
            ],
        ];
    }

    private function dryRunValidate(callable $callback): void
    {
        Db::startTrans();
        try {
            $callback();
            Db::rollback();
        } catch (\Throwable $e) {
            try {
                Db::rollback();
            } catch (\Throwable $rollbackError) {
                // 内层校验已回滚/无活动事务时忽略二次回滚异常
            }
            throw $e;
        }
    }

    private function findDedupeTarget(string $checksum, string $sourceRef): ?array
    {
        $query = Db::table('resource');
        if ($checksum !== '') {
            $row = (clone $query)->where('checksum_sha256', $checksum)->order('resource_id', 'asc')->find();
            if (is_array($row)) {
                return $row;
            }
        }
        if ($sourceRef !== '') {
            $row = Db::table('resource')->where('source_ref', $sourceRef)->order('resource_id', 'asc')->find();
            if (is_array($row)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * 将 ZIP 条目写入存储并登记 ready upload_record（本地 mock 或 COS 占位）。
     *
     * @return array{asset_input: array<string, mixed>, size_bytes:int, checksum_sha256:string, format:string, provider:string}
     */
    private function storeImportAsset(string $content, string $relativePath, array $job, array $context): array
    {
        $extension = strtolower((string) pathinfo($relativePath, PATHINFO_EXTENSION));
        if ($extension === '' || preg_match('/^[a-z0-9]{1,16}$/', $extension) !== 1) {
            $extension = 'bin';
        }
        $checksum = hash('sha256', $content);
        $size = strlen($content);
        $provider = $this->resolveStorageProvider();
        $storageKey = 'uploads/' . date('Ymd') . '/' . bin2hex(random_bytes(16)) . '.' . $extension;
        $mime = $this->guessMime($extension);
        if ($provider === 'local') {
            $filePath = $this->localRoot() . '/' . $storageKey;
            $dir = dirname($filePath);
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new BusinessException(500, 50001, '导入文件本地存储目录创建失败');
            }
            $tmp = $filePath . '.tmp.' . bin2hex(random_bytes(4));
            if (file_put_contents($tmp, $content, LOCK_EX) === false || !rename($tmp, $filePath)) {
                @unlink($tmp);
                throw new BusinessException(500, 50001, '导入文件写入失败');
            }
        } else {
            try {
                $cosConfig = is_array($this->uploadConfig['cos'] ?? null) ? $this->uploadConfig['cos'] : [];
                (new CosStorage($cosConfig))->put($storageKey, $content);
            } catch (\Throwable $e) {
                Log::error('import asset cos put failed: ' . $e->getMessage());
                throw new BusinessException(500, 50001, '导入文件写入对象存储失败');
            }
        }

        $now = date('Y-m-d H:i:s');
        $uploadedBy = $this->adminIdOf($context);
        if ($uploadedBy <= 0) {
            $uploadedBy = (int) ($job['created_by'] ?? 0);
        }
        $uploadId = (int) Db::table('upload_record')->insertGetId([
            'storage_key'      => $storageKey,
            'storage_provider' => $provider,
            'mime_type'        => $mime,
            'size_bytes'       => $size,
            'checksum_sha256'  => $checksum,
            'original_name'    => mb_substr((string) basename($relativePath), 0, 255),
            'status'           => 'ready',
            'uploaded_by'      => $uploadedBy,
            'callback_at'      => $now,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
        if ($uploadId <= 0) {
            throw new BusinessException(500, 50001, '导入资产登记失败');
        }

        return [
            'asset_input'     => [
                'role'             => 'main',
                'storage_key'      => $storageKey,
                'storage_provider' => $provider,
                'size_bytes'       => $size,
                'checksum_sha256'  => $checksum,
                'format'           => $extension,
            ],
            'size_bytes'      => $size,
            'checksum_sha256' => $checksum,
            'format'          => $extension,
            'provider'        => $provider,
        ];
    }

    private function recalcJob(int $jobId): array
    {
        $job = $this->findJobOrFail($jobId);
        $params = $this->decodeJson($job['params'] ?? null) ?? [];
        $rows = Db::table('job_item')->where('job_id', $jobId)->select()->toArray();
        $total = count($rows);
        $success = 0;
        $failed = 0;
        $skipped = 0;
        $pending = 0;
        $running = 0;
        foreach ($rows as $row) {
            $st = (string) $row['status'];
            if ($st === 'success') {
                $success++;
            } elseif ($st === 'failed') {
                $failed++;
            } elseif ($st === 'skipped') {
                $skipped++;
            } elseif ($st === 'pending') {
                $pending++;
            } elseif ($st === 'running') {
                $running++;
            }
        }
        $cancelRequested = !empty($params['cancel_requested']);
        if ($pending > 0 || $running > 0) {
            $status = 'running';
        } elseif ($cancelRequested) {
            $status = 'cancelled';
        } elseif ($failed === 0) {
            $status = 'success';
        } elseif ($success > 0 || $skipped > 0) {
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

    private function skipPendingItems(int $jobId, string $fromItemId): void
    {
        $now = date('Y-m-d H:i:s');
        Db::table('job_item')
            ->where('job_id', $jobId)
            ->where('status', 'pending')
            ->where('item_id', '>=', (int) $fromItemId)
            ->update([
                'status'        => 'skipped',
                'error_code'    => null,
                'error_message' => '',
                'after_value'   => $this->encodeJson(['skipped_reason' => 'cancelled']),
                'updated_at'    => $now,
            ]);
    }

    // ============================================================
    // 6. 内部：访问控制 / 上传读取 / 输出格式化
    // ============================================================

    private function findUploadRecord(int $uploadId): ?array
    {
        if ($uploadId <= 0) {
            return null;
        }
        $row = Db::table('upload_record')->where('upload_id', $uploadId)->find();

        return is_array($row) ? $row : null;
    }

    private function assertUploadMatchesFormat(array $record, string $format): void
    {
        $name = strtolower((string) ($record['original_name'] ?? ''));
        $key = strtolower((string) ($record['storage_key'] ?? ''));
        $ext = strtolower((string) pathinfo($name !== '' ? $name : $key, PATHINFO_EXTENSION));
        $mime = strtolower(trim((string) ($record['mime_type'] ?? '')));
        $pos = strpos($mime, ';');
        if ($pos !== false) {
            $mime = trim(substr($mime, 0, $pos));
        }
        $ok = false;
        if ($format === 'csv') {
            $ok = $ext === 'csv' || in_array($mime, ['text/csv', 'application/csv', 'application/vnd.ms-excel'], true);
        } elseif ($format === 'zip') {
            $ok = $ext === 'zip' || in_array($mime, ['application/zip', 'application/x-zip-compressed'], true);
        }
        if (!$ok) {
            throw new BusinessException(
                422,
                42210,
                '上传文件类型与导入格式不匹配',
                ['fields' => ['upload_id' => ['上传文件类型与导入格式不匹配']]]
            );
        }
    }

    private function readUploadContent(array $record): string
    {
        $storageKey = (string) ($record['storage_key'] ?? '');
        if ($storageKey === '') {
            throw new BusinessException(422, 42210, '上传记录缺少存储键', ['fields' => ['upload_id' => ['上传记录缺少存储键']]]);
        }
        $provider = $this->resolveUploadProvider($record);
        if ($provider === 'local') {
            $path = $this->localPathOfUploadRecord($record);
            if ($path === null || !is_file($path)) {
                throw new BusinessException(422, 42210, '导入文件不存在', ['fields' => ['upload_id' => ['导入文件不存在']]]);
            }
            $content = file_get_contents($path);
            if (!is_string($content)) {
                throw new BusinessException(422, 42210, '导入文件读取失败', ['fields' => ['upload_id' => ['导入文件读取失败']]]);
            }
            $expected = (int) ($record['size_bytes'] ?? 0);
            if ($expected > 0 && strlen($content) !== $expected) {
                throw new BusinessException(422, 42210, '导入文件大小与上传记录不一致', ['fields' => ['upload_id' => ['导入文件大小与上传记录不一致']]]);
            }
            $expectedHash = strtolower((string) ($record['checksum_sha256'] ?? ''));
            if ($expectedHash !== '' && hash('sha256', $content) !== $expectedHash) {
                throw new BusinessException(422, 42210, '导入文件校验和与上传记录不一致', ['fields' => ['upload_id' => ['导入文件校验和与上传记录不一致']]]);
            }

            return $content;
        }
        try {
            $cosConfig = is_array($this->uploadConfig['cos'] ?? null) ? $this->uploadConfig['cos'] : [];
            return (new CosStorage($cosConfig))->get($storageKey);
        } catch (\Throwable $e) {
            Log::error('import file cos get failed: ' . $e->getMessage());
            throw new BusinessException(500, 50001, '导入文件读取失败');
        }
    }

    private function materializeUploadFilePath(array $record): string
    {
        $provider = $this->resolveUploadProvider($record);
        if ($provider === 'local') {
            $path = $this->localPathOfUploadRecord($record);
            if ($path === null || !is_file($path)) {
                throw new BusinessException(422, 42210, '导入文件不存在');
            }

            return $path;
        }

        return $this->writeTempFile($this->readUploadContent($record));
    }

    private function localPathOfUploadRecord(array $record): ?string
    {
        $storageKey = trim((string) ($record['storage_key'] ?? ''));
        if ($storageKey === '' || str_contains($storageKey, '..')) {
            return null;
        }

        return $this->localRoot() . '/' . ltrim($storageKey, '/');
    }

    private function resolveUploadProvider(array $record): string
    {
        $provider = strtolower(trim((string) ($record['storage_provider'] ?? '')));
        if ($provider === 'local' || $provider === 'cos') {
            return $provider;
        }

        return $this->resolveStorageProvider();
    }

    private function resolveStorageProvider(): string
    {
        $provider = strtolower(trim((string) ($this->uploadConfig['provider'] ?? '')));
        if ($provider === 'local' || $provider === 'cos') {
            return $provider;
        }
        $appEnv = strtolower(trim((string) ($this->uploadConfig['app_env'] ?? 'local')));
        $driver = strtolower(trim((string) ($this->uploadConfig['storage_driver'] ?? 'local')));

        return ($appEnv !== 'production' && $driver === 'local') ? 'local' : 'cos';
    }

    private function localRoot(): string
    {
        $root = (string) ($this->uploadConfig['local_root'] ?? '');
        if ($root === '') {
            $root = root_path('runtime/storage');
        }

        return rtrim($root, '/\\');
    }

    private function writeTempFile(string $content): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xcwk_import_');
        if ($tmp === false || file_put_contents($tmp, $content) === false) {
            if (is_string($tmp) && is_file($tmp)) {
                @unlink($tmp);
            }
            throw new BusinessException(500, 50001, '导入临时文件创建失败');
        }

        return $tmp;
    }

    private function findJobOrFail(int $jobId): array
    {
        $row = Db::table('job')->where('job_id', $jobId)->find();
        if (!is_array($row)) {
            throw new BusinessException(404, 40401, '任务不存在');
        }

        return $row;
    }

    private function findImportJobOrFail(int $jobId): array
    {
        $row = Db::table('job')->where('job_id', $jobId)->find();
        if (!is_array($row) || (string) ($row['job_type'] ?? '') !== self::JOB_TYPE) {
            throw new BusinessException(404, 40401, '导入任务不存在');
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
        $adminId = $this->adminIdOf($context);
        if ($scope === 'self') {
            if ((int) $job['created_by'] === $adminId) {
                return;
            }
            throw new BusinessException(403, 40301, '超出数据范围');
        }
        if ($scope === 'category') {
            if ((int) $job['created_by'] === $adminId) {
                return;
            }
            $allowedIds = (new ResourceService())->allowedCategoryIds($context);
            if ($allowedIds !== []) {
                $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
                $count = (int) Db::table('job_item')
                    ->alias('ji')
                    ->join('resource_category_rel rcr', 'rcr.resource_id = ji.resource_id')
                    ->where('ji.job_id', $jobId)
                    ->whereIn('rcr.category_id', $allowedIds)
                    ->count();
                if ($count > 0) {
                    return;
                }
            }
            throw new BusinessException(403, 40301, '超出数据范围');
        }
        throw new BusinessException(403, 40301, '无权限访问该任务');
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

    private function workerContext(int $actorId): array
    {
        return [
            'admin'           => ['admin_id' => $actorId, 'data_scope' => 'all', 'category_ids' => []],
            'permissions'     => ['resource.import', 'resource.view', 'resource.edit'],
            'active_role_ids' => [],
            'data_scope'      => 'all',
            'category_ids'    => [],
        ];
    }

    private function getBacklogThreshold(): int
    {
        $row = Db::table('setting')->where('key', self::THRESHOLD_SETTING_KEY)->find();
        if (is_array($row)) {
            $raw = trim((string) ($row['value'] ?? ''));
            if (preg_match('/^\d+$/', $raw) === 1) {
                $value = (int) $raw;
                if ($value >= 1) {
                    return $value;
                }
            }
        }

        return self::BACKLOG_THRESHOLD_DEFAULT;
    }

    private function buildDetail(array $jobRow): array
    {
        $jobId = (int) $jobRow['job_id'];
        $rows = Db::table('job_item')
            ->where('job_id', $jobId)
            ->where('status', 'failed')
            ->field('error_code, error_message, COUNT(*) AS cnt')
            ->group('error_code, error_message')
            ->order('cnt', 'desc')
            ->order('error_code', 'asc')
            ->select()
            ->toArray();
        $summary = [];
        foreach ($rows as $row) {
            $summary[] = [
                'error_code' => $row['error_code'] === null ? null : (int) $row['error_code'],
                'message'    => (string) ($row['error_message'] ?? ''),
                'count'      => (int) ($row['cnt'] ?? 0),
            ];
        }

        return ['job' => $this->formatJob($jobRow), 'error_summary' => $summary];
    }

    private function formatJob(array $row): array
    {
        $jobId = (int) $row['job_id'];
        $params = $this->decodeJson($row['params'] ?? null) ?? [];
        $format = (string) ($params['format'] ?? '');
        if (!in_array($format, self::FORMAT_ENUM, true)) {
            $format = 'batch';
        }
        $skippedCount = (int) Db::table('job_item')
            ->where('job_id', $jobId)
            ->where('status', 'skipped')
            ->count();
        $source = [];
        foreach (['filename', 'upload_id', 'dry_run', 'dedupe_policy', 'manifest_path'] as $key) {
            if (array_key_exists($key, $params) && $params[$key] !== null && $params[$key] !== '') {
                $source[$key] = $params[$key];
            }
        }
        $createdBy = (int) ($row['created_by'] ?? 0);
        $displayName = null;
        if ($createdBy > 0) {
            $raw = Db::table('admin_profile')->where('admin_id', $createdBy)->value('display_name');
            if (is_string($raw) && trim($raw) !== '') {
                $displayName = trim($raw);
            }
        }

        return [
            'job_id'          => $jobId,
            'job_type'        => (string) $row['job_type'],
            'format'          => $format,
            'status'          => (string) $row['status'],
            'total_count'     => (int) $row['total_count'],
            'success_count'   => (int) $row['success_count'],
            'failed_count'    => (int) $row['failed_count'],
            'skipped_count'   => $skippedCount,
            'source'          => $source === [] ? null : $source,
            'created_by'      => $createdBy,
            'created_by_name' => $displayName,
            'created_at'      => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'      => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatItem(array $row): array
    {
        $targetKey = (string) ($row['target_key'] ?? '');
        $rowNo = null;
        if (array_key_exists('row_no', $row) && $row['row_no'] !== null) {
            $rowNo = (int) $row['row_no'];
        } elseif (preg_match('/^row:(\d+)$/', $targetKey, $m) === 1) {
            $rowNo = (int) $m[1];
        }
        $resourceId = (int) ($row['resource_id'] ?? 0);
        $errorCode = $row['error_code'] ?? null;
        $errorMessage = trim((string) ($row['error_message'] ?? ''));
        $before = $this->decodeJson($row['before_value'] ?? null);
        $after = $this->decodeJson($row['after_value'] ?? null);

        return [
            'item_id'       => (int) $row['item_id'],
            'job_id'        => (int) $row['job_id'],
            'target_type'   => (string) (($row['target_type'] ?? '') !== '' ? $row['target_type'] : self::ITEM_TARGET_TYPE),
            'target_key'    => $targetKey,
            'row_no'        => $rowNo,
            'resource_id'   => $resourceId > 0 ? $resourceId : null,
            'status'        => (string) $row['status'],
            'retry_count'   => (int) ($row['retry_count'] ?? 0),
            'error_code'    => $errorCode === null ? null : (int) $errorCode,
            'error_message' => $errorMessage === '' ? null : $errorMessage,
            'before'        => $before === null ? null : $this->sanitizeSnapshot($before),
            'after'         => $after === null ? null : $this->sanitizeSnapshot($after),
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function sanitizeSnapshot(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $lower = is_string($key) ? strtolower((string) $key) : (string) $key;
            if (str_starts_with($lower, '_')) {
                continue;
            }
            if (in_array($lower, [
                'password', 'password_hash', 'secret', 'token', 'private_key', 'api_v3_key',
                'link_code', 'link_url', 'storage_key', 'authorization', 'cookie', 'openid',
            ], true)) {
                $out[$key] = '***';
                continue;
            }
            if (is_array($value)) {
                $out[$key] = $this->sanitizeSnapshot($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private function auditJobSummary(array $jobRow, array $extra = []): array
    {
        $job = $this->formatJob($jobRow);

        return array_merge($job, $extra);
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
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function guessMime(string $ext): string
    {
        return match ($ext) {
            'txt', 'md', 'csv' => $ext === 'csv' ? 'text/csv' : 'text/plain',
            'json' => 'application/json',
            'pdf'  => 'application/pdf',
            'png'  => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'zip'  => 'application/zip',
            'mp3'  => 'audio/mpeg',
            'mp4'  => 'video/mp4',
            default => 'application/octet-stream',
        };
    }
}
