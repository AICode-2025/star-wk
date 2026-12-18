<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\LinkWhitelist;
use app\support\TimeFormat;
use think\facade\Cache;
use think\facade\Db;

/**
 * 内容手动发布任务（contracts/admin.yaml /publish-jobs*）。
 * - 复用 job/job_item（job_type=content_publish），不新建表、不改核心表；
 * - 请求级校验失败不创建任务；同步逐条独立事务执行，单条失败不中断其他条目；
 * - 权限按 content_type 条件校验 resource.publish / article.publish（不新增权限码）；
 * - 合规沿用既有规则：mp-weixin hard 拦截、warn 需 compliance.override + 理由；web 不受拦截；
 * - 下线复用既有下架语义，不撤销 entitlement；任务级写 publish.batch 审计。
 */
class PublishJobService
{
    public const JOB_TYPE = 'content_publish';
    public const CONTENT_TYPE_ENUM = ['resource', 'article', 'weekly'];
    public const ACTION_ENUM = ['publish', 'offline'];
    public const CHANNEL_ENUM = PublishService::CHANNEL_ENUM;
    public const PLATFORM_ENUM = PublishService::PLATFORM_ENUM;
    public const CHANNEL_OUTCOME_ENUM = ['published', 'blocked', 'offline', 'skipped', 'failed'];
    public const STATUS_ENUM = ['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled'];
    public const ITEM_STATUS_ENUM = ['pending', 'running', 'success', 'failed', 'skipped'];
    public const MAX_IDS = 100;
    public const MAX_CHANNELS = 4;
    public const MAX_RETRY = 3;
    public const IDEMPOTENCY_TTL_DEFAULT = 86400;
    public const IDEMPOTENCY_ROUTE = '/adminapi/publish-jobs';
    public const MIN_IDEMPOTENCY_KEY_LEN = 8;
    public const MAX_IDEMPOTENCY_KEY_LEN = 64;

    private const CHANNEL_PLATFORMS = [
        'h5'        => ['h5'],
        'mp-weixin' => ['mp-weixin'],
        'app'       => ['android', 'ios', 'harmony'],
        'web'       => ['web'],
    ];

    private const CHANNEL_DEFAULT_PLATFORM = [
        'h5'        => 'h5',
        'mp-weixin' => 'mp-weixin',
        'app'       => 'android',
        'web'       => 'web',
    ];

    private const ARTICLE_CHANNELS = ['h5', 'mp-weixin', 'app', 'web'];

    private ?LinkWhitelist $linkWhitelist;
    private int $idempotencyTtl;

    public function __construct(?LinkWhitelist $linkWhitelist = null)
    {
        $this->linkWhitelist = $linkWhitelist;
        $ttl = 0;
        try {
            $ttl = (int) config('order.idempotency_ttl', self::IDEMPOTENCY_TTL_DEFAULT);
        } catch (\Throwable $e) {
            $ttl = 0;
        }
        $this->idempotencyTtl = $ttl > 0 ? $ttl : self::IDEMPOTENCY_TTL_DEFAULT;
    }

    // ============================================================
    // 1. 创建并同步执行发布/下线任务
    // ============================================================

    public function createJob(array $data, array $context, ?string $idempotencyKey = null): array
    {
        $contentType = InputValidator::requireEnum($data, 'content_type', self::CONTENT_TYPE_ENUM);
        $this->assertPermission($context, $this->permissionForContentType($contentType));
        $actorId = $this->adminIdOf($context);

        $cacheKey = null;
        $requestHash = null;
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $key = trim($idempotencyKey);
            if (strlen($key) < self::MIN_IDEMPOTENCY_KEY_LEN || strlen($key) > self::MAX_IDEMPOTENCY_KEY_LEN) {
                InputValidator::failField('Idempotency-Key', 'Idempotency-Key 长度须为 8-64');
            }
            $cacheKey = 'publish_job_create:' . $actorId . ':' . hash(
                'sha256',
                self::IDEMPOTENCY_ROUTE . '|' . $key
            );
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
        }

        // 请求级校验（失败不创建 job）
        $action = InputValidator::optionalEnum($data, 'action', self::ACTION_ENUM, 'publish') ?? 'publish';
        $ids = $this->parseIds($data['ids'] ?? null);
        $channelsProvided = array_key_exists('channels', $data) && $data['channels'] !== null;
        $channels = $channelsProvided ? $this->parseChannels($data['channels']) : [];
        $isResourcePublish = $contentType === 'resource' && $action === 'publish';
        if ($isResourcePublish && !$channelsProvided) {
            InputValidator::failField('channels', 'channels 必填');
        }
        $platforms = $isResourcePublish ? $this->parsePlatforms($data, $channels) : null;
        $reason = InputValidator::optionalString($data, 'reason', 512, true, '') ?? '';
        $overrideReason = $this->parseComplianceOverride($data);

        $params = [
            'content_type' => $contentType,
            'action'       => $action,
            'ids'          => $ids,
        ];
        if ($channelsProvided || $isResourcePublish) {
            $params['channels'] = $channels;
        }
        if ($isResourcePublish) {
            $params['platforms'] = $platforms ?? [];
        }
        $params['reason'] = $reason;
        if ($overrideReason !== null) {
            $params['compliance_override'] = ['reason' => $overrideReason];
        }

        $now = date('Y-m-d H:i:s');
        $jobId = 0;
        $itemIds = [];
        Db::startTrans();
        try {
            $jobId = (int) Db::table('job')->insertGetId([
                'job_type'      => self::JOB_TYPE,
                'status'        => 'running',
                'total_count'   => count($ids),
                'success_count' => 0,
                'failed_count'  => 0,
                'params'        => $this->encodeJson($params),
                'created_by'    => $actorId,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            if ($jobId <= 0) {
                throw new \RuntimeException('create publish job failed');
            }
            foreach ($ids as $id) {
                $itemId = (int) Db::table('job_item')->insertGetId([
                    'job_id'        => $jobId,
                    'target_type'   => $contentType,
                    'target_key'    => $contentType . ':' . $id,
                    'resource_id'   => $contentType === 'resource' ? $id : 0,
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
                    throw new \RuntimeException('create publish job item failed');
                }
                $itemIds[$id] = $itemId;
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        foreach ($itemIds as $targetId => $itemId) {
            $this->executeItem($jobId, $itemId, $contentType, (int) $targetId, $params, $context, false);
        }

        $jobRow = $this->recalcJob($jobId);
        $detail = $this->buildDetail($jobRow);
        $auditAfter = $this->formatJob($jobRow);
        $auditAfter['content_type'] = $contentType;
        $auditAfter['action'] = $action;
        $auditAfter['ids'] = $ids;
        $auditAfter['channels'] = $channels;
        $auditAfter['platforms'] = $platforms ?? [];
        $auditAfter['job_id'] = $jobId;
        $auditAfter['failed_count'] = (int) $jobRow['failed_count'];
        $auditAfter['reason'] = $reason;
        if ($overrideReason !== null) {
            $auditAfter['compliance_override'] = ['reason' => $overrideReason];
        }
        (new AuditService())->write($actorId, 'publish.batch', 'job', (string) $jobId, null, $auditAfter);

        if ($cacheKey !== null && $requestHash !== null) {
            Cache::store()->set($cacheKey, [
                'request_hash' => $requestHash,
                'data'         => $detail,
            ], $this->idempotencyTtl);
        }

        return $detail;
    }

    // ============================================================
    // 2. 列表 / 详情 / 失败项重试
    // ============================================================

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

        $allowedTypes = $this->allowedContentTypes($context);
        if ($allowedTypes === []) {
            throw new BusinessException(403, 40301, '无发布权限');
        }
        $contentTypeFilter = $filters['content_type'] ?? '';
        if ($contentTypeFilter !== null && $contentTypeFilter !== '') {
            $contentTypeFilter = InputValidator::enumValue('content_type', $contentTypeFilter, self::CONTENT_TYPE_ENUM);
            if (!in_array($contentTypeFilter, $allowedTypes, true)) {
                throw new BusinessException(403, 40301, '无发布权限');
            }
            $allowedTypes = [$contentTypeFilter];
        }
        $actionFilter = $filters['action'] ?? '';
        if ($actionFilter !== null && $actionFilter !== '') {
            $actionFilter = InputValidator::enumValue('action', $actionFilter, self::ACTION_ENUM);
        }
        $statusFilter = $filters['status'] ?? '';
        if ($statusFilter !== null && $statusFilter !== '') {
            $statusFilter = InputValidator::enumValue('status', $statusFilter, self::STATUS_ENUM);
        }

        $contentTypeExpr = "JSON_UNQUOTE(JSON_EXTRACT(`params`, '$.content_type'))";
        $actionExpr = "JSON_UNQUOTE(JSON_EXTRACT(`params`, '$.action'))";
        $query = Db::table('job')->where('job_type', self::JOB_TYPE);
        $placeholders = implode(',', array_fill(0, count($allowedTypes), '?'));
        $query->whereRaw("{$contentTypeExpr} IN ({$placeholders})", $allowedTypes);
        if ($contentTypeFilter !== null && $contentTypeFilter !== '') {
            $query->whereRaw("{$contentTypeExpr} = ?", [$contentTypeFilter]);
        }
        if ($actionFilter !== null && $actionFilter !== '') {
            $query->whereRaw("{$actionExpr} = ?", [$actionFilter]);
        }
        if ($statusFilter !== null && $statusFilter !== '') {
            $query->where('status', $statusFilter);
        }

        $scope = $this->scopeOf($context);
        $adminId = $this->adminIdOf($context);
        if ($scope === 'self') {
            $query->whereRaw("({$contentTypeExpr} <> 'resource' OR `created_by` = ?)", [$adminId]);
        } elseif ($scope === 'category') {
            $allowedIds = (new ResourceService($this->linkWhitelist))->allowedCategoryIds($context);
            if ($allowedIds === []) {
                $query->whereRaw("{$contentTypeExpr} <> 'resource'");
            } else {
                $catPlaceholders = implode(',', array_fill(0, count($allowedIds), '?'));
                $query->whereRaw(
                    "({$contentTypeExpr} <> 'resource' OR EXISTS (SELECT 1 FROM `job_item` ji "
                    . 'INNER JOIN `resource_category_rel` rcr ON rcr.resource_id = ji.resource_id '
                    . 'WHERE ji.job_id = `job`.`job_id` AND ji.target_type = \'resource\' '
                    . "AND rcr.category_id IN ({$catPlaceholders})))",
                    $allowedIds
                );
            }
        } elseif ($scope !== 'all') {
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
        $job = $this->findContentPublishJobOrFail($jobId);
        $params = $this->decodeJson($job['params'] ?? null) ?? [];
        $contentType = (string) ($params['content_type'] ?? '');
        if (!in_array($contentType, self::CONTENT_TYPE_ENUM, true)) {
            throw new BusinessException(404, 40401, '发布任务不存在');
        }
        $this->assertPermission($context, $this->permissionForContentType($contentType));
        $this->assertJobAccess($job, $contentType, $context);

        return $this->buildDetail($job);
    }

    public function retryFailed(int $jobId, array $data, array $context): array
    {
        $job = $this->findContentPublishJobOrFail($jobId);
        $params = $this->decodeJson($job['params'] ?? null) ?? [];
        $contentType = (string) ($params['content_type'] ?? '');
        if (!in_array($contentType, self::CONTENT_TYPE_ENUM, true)) {
            throw new BusinessException(404, 40401, '发布任务不存在');
        }
        $this->assertPermission($context, $this->permissionForContentType($contentType));
        $this->assertJobAccess($job, $contentType, $context);

        $overrideReason = $this->parseComplianceOverride($data);
        $retryReason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        if ($overrideReason !== null) {
            $params['compliance_override'] = ['reason' => $overrideReason];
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

        $beforeJob = $this->formatJob($job);
        $retriedItemIds = [];
        foreach ($failedItems as $item) {
            $itemId = (int) $item['item_id'];
            $retriedItemIds[] = $itemId;
            $targetId = $this->targetIdOfItem($item, $contentType);
            $this->executeItem($jobId, $itemId, $contentType, $targetId, $params, $context, true);
        }

        $updated = $this->recalcJob($jobId);
        $auditAfter = $this->formatJob($updated);
        $auditAfter['content_type'] = $contentType;
        $auditAfter['action'] = (string) ($params['action'] ?? 'publish');
        $auditAfter['ids'] = $this->jobTargetIds($jobId, $contentType);
        $auditAfter['channels'] = is_array($params['channels'] ?? null) ? $params['channels'] : [];
        $auditAfter['platforms'] = is_array($params['platforms'] ?? null) ? $params['platforms'] : [];
        $auditAfter['job_id'] = $jobId;
        $auditAfter['failed_count'] = (int) $updated['failed_count'];
        $auditAfter['retried_item_ids'] = $retriedItemIds;
        $auditAfter['reason'] = $retryReason !== '' ? $retryReason : (string) ($params['reason'] ?? '');
        (new AuditService())->write(
            $this->adminIdOf($context),
            'publish.batch',
            'job',
            (string) $jobId,
            $beforeJob,
            $auditAfter
        );

        return $this->buildDetail($updated);
    }

    // ============================================================
    // 3. 逐条执行（单条失败不中断其他条目）
    // ============================================================

    private function executeItem(
        int $jobId,
        int $itemId,
        string $contentType,
        int $targetId,
        array $params,
        array $context,
        bool $isRetry
    ): void {
        $itemRow = Db::table('job_item')->where('item_id', $itemId)->find();
        $currentRetry = $itemRow !== null ? (int) $itemRow['retry_count'] : 0;
        $nextRetry = $isRetry ? $currentRetry + 1 : $currentRetry;
        $action = (string) ($params['action'] ?? 'publish');

        try {
            $result = $this->runItem($contentType, $targetId, $action, $params, $context);
        } catch (BusinessException $e) {
            $result = $this->itemFailure($e->getBizCode(), $e->getMessage(), null, null, []);
        } catch (\Throwable $e) {
            $result = $this->itemFailure(50000, '内部错误', null, null, []);
        }

        $ok = ($result['ok'] ?? false) === true;
        $errorCode = $ok ? null : (int) ($result['error_code'] ?? 50000);
        $errorMessage = $ok ? '' : trim((string) ($result['error_message'] ?? '执行失败'));
        if ($errorMessage === '') {
            $errorMessage = '执行失败';
        }
        $before = isset($result['before']) && is_array($result['before']) ? $result['before'] : null;
        $after = isset($result['after']) && is_array($result['after']) ? $result['after'] : null;
        $now = date('Y-m-d H:i:s');
        Db::table('job_item')->where('item_id', $itemId)->update([
            'status'        => $ok ? 'success' : 'failed',
            'retry_count'   => $nextRetry,
            'error_code'    => $errorCode,
            'error_message' => mb_substr($errorMessage, 0, 255),
            'before_value'  => $before === null ? null : $this->encodeJson($before),
            'after_value'   => $after === null ? null : $this->encodeJson($after),
            'updated_at'    => $now,
        ]);
    }

    private function runItem(
        string $contentType,
        int $targetId,
        string $action,
        array $params,
        array $context
    ): array {
        if ($contentType === 'resource') {
            return $action === 'offline'
                ? $this->runResourceOffline($targetId, $params, $context)
                : $this->runResourcePublish($targetId, $params, $context);
        }

        return $action === 'offline'
            ? $this->runArticleOffline($contentType, $targetId, $params, $context)
            : $this->runArticlePublish($contentType, $targetId, $params, $context);
    }

    private function runResourcePublish(int $targetId, array $params, array $context): array
    {
        $channels = is_array($params['channels'] ?? null) ? array_values($params['channels']) : [];
        $row = Db::table('resource')->where('resource_id', $targetId)->find();
        if ($row === null) {
            return $this->itemFailure(40401, '资源不存在', null, null, []);
        }
        $before = $this->resourceSnapshot($row);
        try {
            (new ResourceService($this->linkWhitelist))->assertAccess($row, $context);
        } catch (BusinessException $e) {
            return $this->itemFailure($e->getBizCode(), $e->getMessage(), $before, $before, $channels);
        }

        $publishData = ['channels' => $channels];
        if (isset($params['platforms']) && is_array($params['platforms'])) {
            $publishData['platforms'] = $params['platforms'];
        }
        if (isset($params['compliance_override']) && is_array($params['compliance_override'])) {
            $publishData['compliance_override'] = $params['compliance_override'];
        }

        try {
            $result = (new PublishService($this->linkWhitelist))
                ->publish($targetId, $publishData, $context, 'batch_publish');
        } catch (BusinessException $e) {
            $data = $e->getData();
            $compliance = is_array($data) && isset($data['compliance']) && is_array($data['compliance'])
                ? $data['compliance']
                : null;
            if (
                in_array($e->getBizCode(), [ComplianceService::ERROR_CODE_HARD, ComplianceService::ERROR_CODE_WARN], true)
                && $compliance !== null
            ) {
                $scanId = (int) ($compliance['scan_id'] ?? 0);
                $blocked = [[
                    'channel'    => 'mp-weixin',
                    'error_code' => (int) ($compliance['error_code'] ?? $e->getBizCode()),
                    'scan_id'    => $scanId,
                    'result'     => (string) ($compliance['result'] ?? 'block'),
                    'reason'     => (string) ($compliance['reason'] ?? ''),
                    'hits'       => is_array($compliance['hits'] ?? null) ? $compliance['hits'] : [],
                ]];
                $after = [
                    'status'           => (string) $row['status'],
                    'channels'         => $before['channels'],
                    'task_ids'         => [],
                    'blocked_channels' => $blocked,
                    'channel_results'  => $this->blockedChannelResults($channels, $blocked),
                    'mp_compliance'    => $this->mpComplianceSummary('resource', $targetId),
                ];

                return [
                    'ok'            => false,
                    'error_code'    => $e->getBizCode(),
                    'error_message' => $e->getMessage(),
                    'before'        => $before,
                    'after'         => $after,
                ];
            }

            return $this->itemFailure($e->getBizCode(), $e->getMessage(), $before, $before, $channels);
        }

        $blockedChannels = is_array($result['blocked_channels'] ?? null) ? $result['blocked_channels'] : [];
        $taskIds = [];
        foreach (($result['tasks'] ?? []) as $task) {
            if (is_array($task) && isset($task['task_id'])) {
                $taskIds[] = (int) $task['task_id'];
            }
        }
        $taskIds = array_values(array_unique($taskIds));
        sort($taskIds);
        $blockedNames = array_values(array_map(
            static fn ($item) => is_array($item) ? (string) ($item['channel'] ?? '') : '',
            $blockedChannels
        ));
        $publishedChannels = array_values(array_filter(
            $channels,
            static fn ($channel) => !in_array($channel, $blockedNames, true)
        ));
        $mergedChannels = array_values(array_unique(array_merge($before['channels'], $publishedChannels)));
        $after = [
            'status'           => 'published',
            'channels'         => $mergedChannels,
            'task_ids'         => $taskIds,
            'blocked_channels' => $blockedChannels,
            'channel_results'  => $this->publishedChannelResults($channels, $blockedChannels),
            'mp_compliance'    => in_array('mp-weixin', $channels, true)
                ? $this->mpComplianceSummary('resource', $targetId)
                : null,
        ];

        return [
            'ok'            => true,
            'error_code'    => null,
            'error_message' => '',
            'before'        => $before,
            'after'         => $after,
        ];
    }

    private function runResourceOffline(int $targetId, array $params, array $context): array
    {
        $resourceService = new ResourceService($this->linkWhitelist);
        $row = Db::table('resource')->where('resource_id', $targetId)->find();
        if ($row === null) {
            return $this->itemFailure(40401, '资源不存在', null, null, []);
        }
        $before = $this->resourceSnapshot($row);
        try {
            $resourceService->assertAccess($row, $context);
            $reason = (string) ($params['reason'] ?? '');
            $updated = $resourceService->offline($targetId, ['reason' => $reason], $context);
        } catch (BusinessException $e) {
            return $this->itemFailure($e->getBizCode(), $e->getMessage(), $before, $before, []);
        }

        $after = [
            'status'           => (string) ($updated['status'] ?? 'offline'),
            'channels'         => [],
            'task_ids'         => [],
            'blocked_channels' => [],
            'channel_results'  => [],
            'mp_compliance'    => null,
        ];

        return [
            'ok'            => true,
            'error_code'    => null,
            'error_message' => '',
            'before'        => $before,
            'after'         => $after,
        ];
    }

    private function runArticlePublish(string $contentType, int $targetId, array $params, array $context): array
    {
        $row = Db::table('article')->where('article_id', $targetId)->find();
        $expectedType = $contentType === 'weekly' ? 'weekly' : 'article';
        if ($row === null || (string) $row['type'] !== $expectedType) {
            return $this->itemFailure(40401, '内容不存在或类型不符', null, null, []);
        }
        $before = ['status' => (string) $row['status']];
        $publishData = [];
        if (isset($params['compliance_override']) && is_array($params['compliance_override'])) {
            $publishData['compliance_override'] = $params['compliance_override'];
        }

        try {
            $result = (new ArticleService())->publishForBatch($targetId, $context, $publishData);
        } catch (BusinessException $e) {
            return $this->itemFailure($e->getBizCode(), $e->getMessage(), $before, $before, self::ARTICLE_CHANNELS);
        }

        $detail = is_array($result['detail'] ?? null) ? $result['detail'] : [];
        $compliance = is_array($result['compliance'] ?? null) ? $result['compliance'] : null;
        $summary = null;
        $hits = [];
        if ($compliance !== null) {
            $summary = is_array($compliance['compliance'] ?? null) ? $compliance['compliance'] : null;
            $hits = is_array($compliance['hits'] ?? null) ? $compliance['hits'] : [];
        }
        if ($summary === null) {
            $summary = $this->mpComplianceSummary('article', $targetId);
        }
        $mpStatus = (string) ($summary['status'] ?? 'not_scanned');
        $scanId = isset($summary['latest_scan_id']) && $summary['latest_scan_id'] !== null
            ? (int) $summary['latest_scan_id']
            : null;
        $blocked = [];
        $channelResults = [];
        foreach (self::ARTICLE_CHANNELS as $channel) {
            if ($channel === 'mp-weixin' && in_array($mpStatus, ['block', 'warn'], true)) {
                $errorCode = $mpStatus === 'block'
                    ? ComplianceService::ERROR_CODE_HARD
                    : ComplianceService::ERROR_CODE_WARN;
                $reason = (string) ($summary['reason'] ?? '');
                $blocked[] = [
                    'channel'    => 'mp-weixin',
                    'error_code' => $errorCode,
                    'scan_id'    => $scanId ?? 0,
                    'result'     => $mpStatus,
                    'reason'     => $reason,
                    'hits'       => $hits,
                ];
                $channelResults[] = [
                    'channel'    => 'mp-weixin',
                    'result'     => 'blocked',
                    'scan_id'    => $scanId,
                    'error_code' => $errorCode,
                    'reason'     => $reason,
                    'hits'       => $hits,
                ];
            } else {
                $channelResults[] = ['channel' => $channel, 'result' => 'published'];
            }
        }

        $after = [
            'status'           => (string) ($detail['status'] ?? 'published'),
            'channels'         => self::ARTICLE_CHANNELS,
            'task_ids'         => [],
            'blocked_channels' => $blocked,
            'channel_results'  => $channelResults,
            'mp_compliance'    => $summary,
        ];

        return [
            'ok'            => true,
            'error_code'    => null,
            'error_message' => '',
            'before'        => $before,
            'after'         => $after,
        ];
    }

    private function runArticleOffline(
        string $contentType,
        int $targetId,
        array $params,
        array $context
    ): array {
        $row = Db::table('article')->where('article_id', $targetId)->find();
        $expectedType = $contentType === 'weekly' ? 'weekly' : 'article';
        if ($row === null || (string) $row['type'] !== $expectedType) {
            return $this->itemFailure(40401, '内容不存在或类型不符', null, null, []);
        }
        $before = ['status' => (string) $row['status']];
        try {
            $reason = (string) ($params['reason'] ?? '');
            $detail = (new ArticleService())->offlineForBatch($targetId, $context, $reason);
        } catch (BusinessException $e) {
            return $this->itemFailure($e->getBizCode(), $e->getMessage(), $before, $before, []);
        }

        $after = [
            'status'           => (string) ($detail['status'] ?? 'offline'),
            'channels'         => [],
            'task_ids'         => [],
            'blocked_channels' => [],
            'channel_results'  => [],
            'mp_compliance'    => null,
        ];

        return [
            'ok'            => true,
            'error_code'    => null,
            'error_message' => '',
            'before'        => $before,
            'after'         => $after,
        ];
    }

    // ============================================================
    // 4. 结果构造与格式化
    // ============================================================

    private function itemFailure(
        int $errorCode,
        string $message,
        ?array $before,
        ?array $beforeStatus,
        array $channels
    ): array {
        $after = null;
        if ($beforeStatus !== null) {
            $after = [
                'status'           => (string) ($beforeStatus['status'] ?? ''),
                'channels'         => is_array($beforeStatus['channels'] ?? null) ? $beforeStatus['channels'] : [],
                'task_ids'         => [],
                'blocked_channels' => [],
                'channel_results'  => $this->failedChannelResults($channels, $errorCode, $message),
                'mp_compliance'    => null,
            ];
        }

        return [
            'ok'            => false,
            'error_code'    => $errorCode,
            'error_message' => $message,
            'before'        => $before,
            'after'         => $after,
        ];
    }

    private function publishedChannelResults(array $channels, array $blockedChannels): array
    {
        $blockedMap = [];
        foreach ($blockedChannels as $blocked) {
            if (is_array($blocked) && isset($blocked['channel'])) {
                $blockedMap[(string) $blocked['channel']] = $blocked;
            }
        }
        $out = [];
        foreach ($channels as $channel) {
            if (isset($blockedMap[$channel])) {
                $blocked = $blockedMap[$channel];
                $out[] = [
                    'channel'    => $channel,
                    'result'     => 'blocked',
                    'scan_id'    => isset($blocked['scan_id']) ? (int) $blocked['scan_id'] : null,
                    'error_code' => isset($blocked['error_code']) ? (int) $blocked['error_code'] : null,
                    'reason'     => isset($blocked['reason']) ? (string) $blocked['reason'] : null,
                    'hits'       => is_array($blocked['hits'] ?? null) ? $blocked['hits'] : [],
                ];
            } else {
                $out[] = ['channel' => $channel, 'result' => 'published'];
            }
        }

        return $out;
    }

    private function blockedChannelResults(array $channels, array $blockedChannels): array
    {
        return $this->publishedChannelResults($channels, $blockedChannels);
    }

    private function failedChannelResults(array $channels, int $errorCode, string $message): array
    {
        $out = [];
        foreach ($channels as $channel) {
            $out[] = [
                'channel'    => $channel,
                'result'     => 'failed',
                'error_code' => $errorCode,
                'reason'     => $message,
            ];
        }

        return $out;
    }

    private function resourceSnapshot(array $row): array
    {
        $extra = $this->decodeJson($row['extra'] ?? null);
        $channels = [];
        if (is_array($extra) && isset($extra['channels']) && is_array($extra['channels'])) {
            foreach ($extra['channels'] as $channel) {
                if (is_string($channel) && $channel !== '') {
                    $channels[] = $channel;
                }
            }
        }

        return [
            'status'   => (string) $row['status'],
            'channels' => array_values(array_unique($channels)),
        ];
    }

    private function mpComplianceSummary(string $targetType, int $targetId): ?array
    {
        $row = Db::table('content_compliance_state')
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->where('channel', 'mp')
            ->find();
        if ($row === null) {
            return null;
        }

        return (new ContentVisibilityService())->formatComplianceSummary($row);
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

        return $this->findContentPublishJobOrFail($jobId);
    }

    private function buildDetail(array $job): array
    {
        $params = $this->decodeJson($job['params'] ?? null) ?? [];
        $paramsType = (string) ($params['content_type'] ?? '');
        $rows = Db::table('job_item')
            ->where('job_id', (int) $job['job_id'])
            ->order('item_id', 'asc')
            ->select()
            ->toArray();
        $items = [];
        foreach ($rows as $row) {
            $contentType = in_array($paramsType, self::CONTENT_TYPE_ENUM, true)
                ? $paramsType
                : (string) ($row['target_type'] ?? '');
            $items[] = $this->formatItem($row, $contentType);
        }

        return [
            'job'   => $this->formatJob($job),
            'items' => $items,
        ];
    }

    private function findContentPublishJobOrFail(int $jobId): array
    {
        $row = Db::table('job')->where('job_id', $jobId)->find();
        if ($row === null || (string) $row['job_type'] !== self::JOB_TYPE) {
            throw new BusinessException(404, 40401, '发布任务不存在');
        }

        return $row;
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

    private function formatItem(array $row, string $contentType): array
    {
        $status = (string) $row['status'];
        $errorCode = array_key_exists('error_code', $row) && $row['error_code'] !== null
            ? (int) $row['error_code']
            : null;
        $errorMessage = (string) ($row['error_message'] ?? '');
        $before = $this->decodeJson($row['before_value'] ?? null);
        $after = $this->decodeJson($row['after_value'] ?? null);

        $contentStatus = null;
        if (is_array($after) && isset($after['status']) && is_string($after['status'])) {
            $contentStatus = in_array($after['status'], ['draft', 'published', 'offline'], true)
                ? $after['status']
                : null;
        }
        $taskIds = is_array($after) && isset($after['task_ids']) && is_array($after['task_ids'])
            ? array_values(array_map('intval', $after['task_ids']))
            : [];
        $blockedChannels = is_array($after) && isset($after['blocked_channels']) && is_array($after['blocked_channels'])
            ? $after['blocked_channels']
            : [];
        $channelResults = is_array($after) && isset($after['channel_results']) && is_array($after['channel_results'])
            ? $after['channel_results']
            : [];
        $mpCompliance = is_array($after) && isset($after['mp_compliance']) && is_array($after['mp_compliance'])
            ? $after['mp_compliance']
            : null;

        return [
            'item_id'          => (int) $row['item_id'],
            'job_id'           => (int) $row['job_id'],
            'content_type'     => $contentType,
            'target_id'        => $this->targetIdOfItem($row, $contentType),
            'status'           => $status,
            'retry_count'      => (int) $row['retry_count'],
            'error_code'       => $errorCode,
            'error_message'    => ($status === 'success' || $errorMessage === '') ? null : $errorMessage,
            'content_status'   => $contentStatus,
            'task_ids'         => $taskIds,
            'blocked_channels' => $blockedChannels,
            'channel_results'  => $channelResults,
            'mp_compliance'    => $mpCompliance,
            'before'           => $before,
            'after'            => $after,
            'created_at'       => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'       => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    // ============================================================
    // 5. 权限、数据范围与校验辅助
    // ============================================================

    private function permissionForContentType(string $contentType): string
    {
        return $contentType === 'resource' ? 'resource.publish' : 'article.publish';
    }

    /**
     * @return string[]
     */
    private function allowedContentTypes(array $context): array
    {
        $types = [];
        $rbac = new RbacService();
        if ($rbac->hasPermission($context, 'resource.publish')) {
            $types[] = 'resource';
        }
        if ($rbac->hasPermission($context, 'article.publish')) {
            $types[] = 'article';
            $types[] = 'weekly';
        }

        return $types;
    }

    private function assertPermission(array $context, string $permission): void
    {
        if (!(new RbacService())->hasPermission($context, $permission)) {
            throw new BusinessException(403, 40301, "缺少 {$permission} 权限");
        }
    }

    private function assertJobAccess(array $job, string $contentType, array $context): void
    {
        if ($contentType !== 'resource') {
            return;
        }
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
            $allowedIds = (new ResourceService($this->linkWhitelist))->allowedCategoryIds($context);
            if ($allowedIds !== []) {
                $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
                $rows = Db::query(
                    'SELECT COUNT(*) AS `cnt` FROM `job_item` ji INNER JOIN `resource_category_rel` rcr '
                    . 'ON rcr.resource_id = ji.resource_id WHERE ji.job_id = ? '
                    . 'AND ji.target_type = \'resource\' AND rcr.category_id IN (' . $placeholders . ')',
                    array_merge([$jobId], $allowedIds)
                );
                if ((int) ($rows[0]['cnt'] ?? 0) > 0) {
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
    private function parseIds(mixed $raw): array
    {
        if ($raw === null) {
            InputValidator::failField('ids', 'ids 必填');
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            InputValidator::failField('ids', 'ids 必须为数组');
        }
        if ($raw === []) {
            InputValidator::failField('ids', 'ids 至少包含 1 个内容');
        }
        if (count($raw) > self::MAX_IDS) {
            InputValidator::failField('ids', 'ids 不能超过 ' . self::MAX_IDS . ' 个');
        }
        $ids = [];
        foreach ($raw as $item) {
            if (is_int($item)) {
                $id = $item;
            } elseif (is_string($item) && preg_match('/^\d+$/', trim($item)) === 1) {
                $id = (int) trim($item);
            } else {
                InputValidator::failField('ids', 'ids 元素必须为正整数');
            }
            if ($id <= 0) {
                InputValidator::failField('ids', 'ids 元素必须为正整数');
            }
            $ids[] = $id;
        }
        if (count($ids) !== count(array_unique($ids))) {
            InputValidator::failField('ids', 'ids 不能重复');
        }

        return $ids;
    }

    /**
     * @return string[]
     */
    private function parseChannels(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            InputValidator::failField('channels', 'channels 必须为数组');
        }
        if ($raw === []) {
            InputValidator::failField('channels', 'channels 至少选择 1 个发布端');
        }
        if (count($raw) > self::MAX_CHANNELS) {
            InputValidator::failField('channels', 'channels 不能超过 ' . self::MAX_CHANNELS . ' 个');
        }
        $channels = [];
        foreach ($raw as $item) {
            $channels[] = InputValidator::enumValue('channels', $item, self::CHANNEL_ENUM);
        }
        if (count($channels) !== count(array_unique($channels))) {
            InputValidator::failField('channels', 'channels 不能重复');
        }

        return array_values(array_unique($channels));
    }

    /**
     * @param string[] $channels
     * @return string[]
     */
    private function parsePlatforms(array $data, array $channels): array
    {
        if (!array_key_exists('platforms', $data) || $data['platforms'] === null) {
            $defaults = [];
            foreach ($channels as $channel) {
                $defaults[] = self::CHANNEL_DEFAULT_PLATFORM[$channel];
            }

            return array_values(array_unique($defaults));
        }
        $raw = $data['platforms'];
        if (!is_array($raw) || !array_is_list($raw)) {
            InputValidator::failField('platforms', 'platforms 必须为数组');
        }
        if ($raw === []) {
            InputValidator::failField('platforms', 'platforms 不能为空数组');
        }
        $platforms = [];
        foreach ($raw as $item) {
            $platforms[] = InputValidator::enumValue('platforms', $item, self::PLATFORM_ENUM);
        }
        if (count($platforms) !== count(array_unique($platforms))) {
            InputValidator::failField('platforms', 'platforms 不能重复');
        }
        $platforms = array_values(array_unique($platforms));

        $allowedUnion = [];
        foreach ($channels as $channel) {
            $allowedUnion = array_merge($allowedUnion, self::CHANNEL_PLATFORMS[$channel]);
        }
        foreach ($platforms as $platform) {
            if (!in_array($platform, $allowedUnion, true)) {
                InputValidator::failField('platforms', 'platforms 与 channels 不一致', 40002);
            }
        }
        foreach ($channels as $channel) {
            if (array_intersect($platforms, self::CHANNEL_PLATFORMS[$channel]) === []) {
                InputValidator::failField('platforms', 'platforms 与 channels 不一致', 40002);
            }
        }

        return $platforms;
    }

    private function parseComplianceOverride(array $data): ?string
    {
        if (!array_key_exists('compliance_override', $data) || $data['compliance_override'] === null) {
            return null;
        }
        $override = $data['compliance_override'];
        if (!is_array($override) || array_is_list($override)) {
            InputValidator::failField('compliance_override', 'compliance_override 必须为对象');
        }
        if (!array_key_exists('reason', $override) || !is_string($override['reason'])) {
            InputValidator::failField('compliance_override.reason', '放行理由必填且为 4-500 字符');
        }
        $reason = trim($override['reason']);
        $len = mb_strlen($reason);
        if ($len < 4 || $len > 500) {
            InputValidator::failField('compliance_override.reason', '放行理由必填且为 4-500 字符');
        }

        return $reason;
    }

    private function targetIdOfItem(array $item, string $contentType): int
    {
        $key = (string) ($item['target_key'] ?? '');
        $prefix = $contentType . ':';
        if (str_starts_with($key, $prefix)) {
            $id = (int) substr($key, strlen($prefix));
            if ($id > 0) {
                return $id;
            }
        }
        if ($contentType === 'resource') {
            return (int) ($item['resource_id'] ?? 0);
        }

        return 0;
    }

    /**
     * @return int[]
     */
    private function jobTargetIds(int $jobId, string $contentType): array
    {
        $rows = Db::table('job_item')
            ->where('job_id', $jobId)
            ->order('item_id', 'asc')
            ->select()
            ->toArray();
        $ids = [];
        foreach ($rows as $row) {
            $id = $this->targetIdOfItem($row, $contentType);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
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
}
