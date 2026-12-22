<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Cache;
use think\facade\Db;

/**
 * 得到大脑只读导入（contracts/admin.yaml / docs/05 §13.8）。
 * - 只读导入笔记落 knowledge_item（note_id 字符串唯一，content_hash 增量跳过，重复导入不产生重复行）；
 * - 任务复用 job(job_type=biji_import)/job_item(target_type=biji_note, target_key=note:<note_id>, resource_id=0)；
 * - 不提供任何写回得到大脑的文章/笔记端点，也不作为发布通道；
 * - 仅响应字段白名单，绝不返回 raw_payload、API Key、X-Client-ID、X-Grant-ID 或原始鉴权头；
 * - 写审计 import.create（对象 job，after.source=biji）与 import.retry；重试接口 retry-failed 上限 3、confirm=true。
 */
class BijiImportService
{
    public const JOB_TYPE = 'biji_import';
    public const ITEM_TARGET_TYPE = 'biji_note';
    public const SCOPE_ENUM = ['notes', 'knowledge_base'];
    public const MODE_ENUM = ['incremental', 'full'];
    public const JOB_STATUS_ENUM = ['pending', 'running', 'success', 'partial_failed', 'failed', 'cancelled'];
    public const ITEM_STATUS_ENUM = ['pending', 'running', 'success', 'failed', 'skipped'];
    public const KNOWLEDGE_STATUS_ENUM = ['active', 'archived'];

    public const DEFAULT_LIMIT = 100;
    public const MAX_LIMIT = 200;
    public const MAX_ITEMS = 200;
    public const MAX_RETRY = 3;
    public const MAX_RETRY_ITEMS = 500;
    public const MAX_CONTENT_CHARS = 1000000;
    public const MAX_SUMMARY_CHARS = 20000;
    public const IDEMPOTENCY_TTL_FALLBACK = 86400; // 24h

    public const JOB_SORT_FIELDS = ['job_id', 'created_at', 'updated_at'];
    public const ITEM_SORT_FIELDS = ['knowledge_id', 'note_updated_at', 'fetched_at', 'created_at', 'updated_at'];

    private const SENSITIVE_PAYLOAD_KEYS = [
        'authorization', 'api_key', 'apikey', 'token', 'access_token', 'refresh_token',
        'secret', 'client_secret', 'password', 'cookie', 'headers', 'x-client-id',
        'x-grant-id', 'client_id', 'grant_id',
    ];

    private BijiClient $client;

    public function __construct(?BijiClient $client = null)
    {
        $this->client = $client ?? new BijiClient();
    }

    /**
     * POST /biji/imports：创建只读导入任务并立即按批执行（失败项保留，可由 retry-failed 重放）。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function createImport(array $data, ?string $idempotencyKey, array $context): array
    {
        $this->assertPermission($context, 'integration.manage');
        $validated = $this->validateCreate($data);

        $cacheKey = null;
        $requestHash = null;
        $cacheTtl = (int) config('order.idempotency_ttl', self::IDEMPOTENCY_TTL_FALLBACK);
        if ($cacheTtl < 60) {
            $cacheTtl = self::IDEMPOTENCY_TTL_FALLBACK;
        }
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $key = trim($idempotencyKey);
            if (strlen($key) < 8 || strlen($key) > 64) {
                InputValidator::failField('Idempotency-Key', 'Idempotency-Key 长度须为 8-64');
            }
            $actorId = $this->adminIdOf($context);
            $cacheKey = 'biji_import_create:' . $actorId . ':' . hash('sha256', $key);
            $requestHash = hash('sha256', (string) json_encode($validated, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $cached = Cache::store()->get($cacheKey);
            if (is_array($cached) && isset($cached['request_hash'], $cached['data'])) {
                if (hash_equals((string) $cached['request_hash'], $requestHash)) {
                    return (array) $cached['data'];
                }
                throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致');
            }
        }

        $params = [
            'source'            => 'biji',
            'scope'             => $validated['scope'],
            'mode'              => $validated['mode'],
            'knowledge_base_id' => $validated['knowledge_base_id'],
            'directory_id'      => $validated['directory_id'],
            'cursor'            => $validated['cursor'],
            'limit'             => $validated['limit'],
            'dry_run'           => $validated['dry_run'],
            'reason'            => $validated['reason'],
        ];
        if ($params['mode'] === 'incremental' && ($params['cursor'] === null || $params['cursor'] === '')) {
            $params['cursor'] = $this->latestCursor();
        }

        $actorId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        $jobId = (int) Db::table('job')->insertGetId([
            'job_type'      => self::JOB_TYPE,
            'status'        => 'pending',
            'total_count'   => 0,
            'success_count' => 0,
            'failed_count'  => 0,
            'params'        => $this->encodeJson($params),
            'created_by'    => $actorId,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        if ($jobId <= 0) {
            throw new BusinessException(500, 50000, '创建导入任务失败');
        }

        $auditAfter = $params;
        $auditAfter['job_id'] = $jobId;
        $auditAfter['job_type'] = self::JOB_TYPE;
        $auditAfter['status'] = 'pending';
        (new AuditService())->write(
            $actorId,
            'import.create',
            'job',
            (string) $jobId,
            null,
            $auditAfter
        );

        $this->executeJob($jobId, $params, $context);

        $jobRow = $this->findJobOrFail($jobId);
        $detail = $this->buildDetail($jobRow);
        if ($cacheKey !== null && $requestHash !== null) {
            Cache::store()->set($cacheKey, [
                'request_hash' => $requestHash,
                'data'         => $detail,
            ], $cacheTtl);
        }

        return $detail;
    }

    /**
     * GET /biji/imports：分页查询 job_type=biji_import 任务。
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function listImports(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $this->assertPermission($context, 'integration.manage');
        $sortMap = array_fill_keys(self::JOB_SORT_FIELDS, true);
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
            $status = InputValidator::enumValue('status', $status, self::JOB_STATUS_ENUM);
            $query->where('status', $status);
        }
        $scope = $filters['scope'] ?? '';
        if ($scope !== null && $scope !== '') {
            $scope = InputValidator::enumValue('scope', $scope, self::SCOPE_ENUM);
            $query->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(`params`, '$.scope')) = ?", [$scope]);
        }

        $total = (int) $query->count();
        $rows = $query->order($sortField, $sortDir)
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

    /**
     * GET /biji/imports/{job_id}：任务摘要、子项（单批上限 200）与失败原因聚合。
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function getImport(int $jobId, array $context): array
    {
        $this->assertPermission($context, 'integration.manage');
        $job = $this->findJobOrFail($jobId);

        return $this->buildDetail($job);
    }

    /**
     * POST /biji/imports/{job_id}/retry-failed：仅重试 failed 子项（上限 3，confirm=true）。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function retryFailed(int $jobId, array $data, array $context): array
    {
        $this->assertPermission($context, 'integration.manage');
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        $itemIds = $this->parseItemIds($data['item_ids'] ?? null);

        $job = $this->findJobOrFail($jobId);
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

        $selected = $failedItems;
        if ($itemIds !== null && $itemIds !== []) {
            $allItems = Db::table('job_item')
                ->where('job_id', $jobId)
                ->select()
                ->toArray();
            $itemMap = [];
            foreach ($allItems as $row) {
                $itemMap[(int) $row['item_id']] = $row;
            }
            $selected = [];
            foreach ($itemIds as $wantedId) {
                if (!isset($itemMap[$wantedId]) || (string) $itemMap[$wantedId]['status'] !== 'failed') {
                    InputValidator::failField('item_ids', 'item_ids 包含非失败子项');
                }
                $selected[] = $itemMap[$wantedId];
            }
        }
        if ($selected === []) {
            throw new BusinessException(409, 40902, '无失败项可重试');
        }
        foreach ($selected as $item) {
            if ((int) $item['retry_count'] >= self::MAX_RETRY) {
                throw new BusinessException(409, 40902, '已达到重试上限');
            }
        }

        $jobParams = $this->decodeJson($job['params'] ?? null) ?? [];
        $beforeJob = $this->formatJob($job);
        $retriedItemIds = [];
        foreach ($selected as $item) {
            $itemId = (int) $item['item_id'];
            $retriedItemIds[] = $itemId;
            $nextRetry = (int) $item['retry_count'] + 1;
            $noteId = $this->itemNoteId($item);
            if ($noteId === null || $noteId === '') {
                $this->markItemFailed($itemId, 42210, '缺少 note_id，无法重试', $nextRetry);
                continue;
            }
            try {
                $rawNote = $this->client->fetchNote($noteId);
            } catch (BusinessException $e) {
                $code = $e->getBizCode() > 0 ? $e->getBizCode() : 50003;
                $this->markItemFailed($itemId, $code, $e->getMessage(), $nextRetry);
                continue;
            } catch (\Throwable $e) {
                $this->markItemFailed($itemId, 50003, '得到大脑上游错误', $nextRetry);
                continue;
            }
            $this->executeItem($jobId, $itemId, $rawNote, $jobParams, true, $nextRetry);
        }

        $updated = $this->recalcJob($jobId);
        $auditAfter = $this->formatJob($updated);
        $auditAfter['source'] = 'biji';
        $auditAfter['retried_item_ids'] = $retriedItemIds;
        $auditAfter['reason'] = $reason;
        (new AuditService())->write(
            $this->adminIdOf($context),
            'import.retry',
            'job',
            (string) $jobId,
            $beforeJob,
            $auditAfter
        );

        return $this->buildDetail($updated);
    }

    /**
     * GET /biji/items：分页查询 knowledge_item（不返回 content_text/raw_payload）。
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function listItems(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $this->assertPermission($context, 'integration.manage');
        $sortMap = array_fill_keys(self::ITEM_SORT_FIELDS, true);
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('knowledge_item');
        $keyword = $filters['keyword'] ?? '';
        if ($keyword !== null && $keyword !== '') {
            if (!is_string($keyword)) {
                InputValidator::failField('keyword', 'keyword 必须为字符串');
            }
            $keyword = trim($keyword);
            if ($keyword !== '') {
                if (mb_strlen($keyword) > 50) {
                    InputValidator::failField('keyword', 'keyword 长度不能超过 50');
                }
                $like = '%' . $keyword . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('title', 'like', $like)->whereOr('summary', 'like', $like);
                });
            }
        }
        $noteId = $filters['note_id'] ?? '';
        if ($noteId !== null && $noteId !== '') {
            if (!is_string($noteId)) {
                InputValidator::failField('note_id', 'note_id 必须为字符串');
            }
            $noteId = trim($noteId);
            if (mb_strlen($noteId) > 128) {
                InputValidator::failField('note_id', 'note_id 长度不能超过 128');
            }
            if ($noteId !== '') {
                $query->where('note_id', $noteId);
            }
        }
        $kbId = $filters['knowledge_base_id'] ?? '';
        if ($kbId !== null && $kbId !== '') {
            if (!is_string($kbId)) {
                InputValidator::failField('knowledge_base_id', 'knowledge_base_id 必须为字符串');
            }
            $kbId = trim($kbId);
            if (mb_strlen($kbId) > 128) {
                InputValidator::failField('knowledge_base_id', 'knowledge_base_id 长度不能超过 128');
            }
            if ($kbId !== '') {
                $query->where('knowledge_base_id', $kbId);
            }
        }
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $status = InputValidator::enumValue('status', $status, self::KNOWLEDGE_STATUS_ENUM);
            $query->where('status', $status);
        }

        $total = (int) $query->count();
        $rows = $query->order($sortField, $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => array_map(fn (array $row): array => $this->formatKnowledgeItem($row, false), $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * GET /biji/items/{knowledge_id}：只读素材详情（含 content_text，不返回 raw_payload）。
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function getItem(int $knowledgeId, array $context): array
    {
        $this->assertPermission($context, 'integration.manage');
        $row = Db::table('knowledge_item')->where('knowledge_id', $knowledgeId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '笔记素材不存在');
        }

        return $this->formatKnowledgeItem($row, true);
    }

    /**
     * GET /biji/quota：配额只读摘要（后台白名单字段，脱敏不返回凭据/原始报文）。
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function getQuota(array $context): array
    {
        $this->assertPermission($context, 'integration.manage');
        $data = $this->client->fetchQuota();

        return [
            'available'      => (bool) ($data['available'] ?? false),
            'read_limit'     => $this->nullableInt($data['read_limit'] ?? null),
            'read_remaining' => $this->nullableInt($data['read_remaining'] ?? null),
            'reset_at'       => $this->nullableRfc3339($data['reset_at'] ?? null),
            'retry_after_ms' => $this->nullableInt($data['retry_after_ms'] ?? null),
            'message'        => $this->nullableString($data['message'] ?? null),
            'fetched_at'     => $this->nullableRfc3339($data['fetched_at'] ?? null) ?? date('c'),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function validateCreate(array $data): array
    {
        $scope = InputValidator::optionalEnum($data, 'scope', self::SCOPE_ENUM, 'notes') ?? 'notes';
        $mode = InputValidator::optionalEnum($data, 'mode', self::MODE_ENUM, 'incremental') ?? 'incremental';
        $kbId = InputValidator::optionalString($data, 'knowledge_base_id', 128, true, '') ?? '';
        if ($scope === 'knowledge_base' && $kbId === '') {
            InputValidator::failField('knowledge_base_id', 'scope=knowledge_base 时 knowledge_base_id 必填');
        }
        $directoryId = InputValidator::optionalString($data, 'directory_id', 128, true, '') ?? '';
        $cursor = InputValidator::optionalString($data, 'cursor', 256, true, null);
        if ($cursor !== null && trim($cursor) === '') {
            $cursor = null;
        }
        $limit = self::DEFAULT_LIMIT;
        if (array_key_exists('limit', $data) && $data['limit'] !== null) {
            $limit = InputValidator::intValue('limit', $data['limit'], 1, self::MAX_LIMIT);
        }
        $dryRun = false;
        if (array_key_exists('dry_run', $data) && $data['dry_run'] !== null) {
            $dryRun = InputValidator::boolValue('dry_run', $data['dry_run']);
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        return [
            'scope'             => $scope,
            'mode'              => $mode,
            'knowledge_base_id' => $kbId,
            'directory_id'      => $directoryId,
            'cursor'            => $cursor,
            'limit'             => $limit,
            'dry_run'           => $dryRun,
            'reason'            => $reason,
        ];
    }

    /**
     * @return int[]|null
     */
    private function parseItemIds(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            InputValidator::failField('item_ids', 'item_ids 必须为数组');
        }
        if (count($raw) > self::MAX_RETRY_ITEMS) {
            InputValidator::failField('item_ids', 'item_ids 不能超过 ' . self::MAX_RETRY_ITEMS . ' 个');
        }
        $ids = [];
        foreach ($raw as $value) {
            if (is_int($value)) {
                $id = $value;
            } elseif (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
                $id = (int) trim($value);
            } else {
                InputValidator::failField('item_ids', 'item_ids 元素必须为正整数');
            }
            if ($id <= 0) {
                InputValidator::failField('item_ids', 'item_ids 元素必须为正整数');
            }
            if (in_array($id, $ids, true)) {
                InputValidator::failField('item_ids', 'item_ids 不能重复');
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * 执行导入批：只读拉取 -> 生成子项 -> 逐条 upsert -> 回填游标与汇总。
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $context
     */
    private function executeJob(int $jobId, array $params, array $context): void
    {
        $now = date('Y-m-d H:i:s');
        Db::table('job')->where('job_id', $jobId)->update([
            'status'     => 'running',
            'updated_at' => $now,
        ]);

        try {
            $result = $this->client->fetchNotes([
                'scope'             => $params['scope'] ?? 'notes',
                'mode'              => $params['mode'] ?? 'incremental',
                'knowledge_base_id' => $params['knowledge_base_id'] ?? '',
                'directory_id'      => $params['directory_id'] ?? '',
                'cursor'            => $params['cursor'] ?? null,
                'limit'             => $params['limit'] ?? self::DEFAULT_LIMIT,
            ]);
        } catch (\Throwable $e) {
            $message = $this->sanitizeErrorMessage($e instanceof BusinessException ? $e->getMessage() : '得到大脑上游错误');
            $row = Db::table('job')->where('job_id', $jobId)->find();
            $failedParams = $this->decodeJson($row['params'] ?? null) ?? $params;
            $failedParams['error_code'] = 50003;
            $failedParams['error_message'] = $message;
            Db::table('job')->where('job_id', $jobId)->update([
                'status'     => 'failed',
                'params'     => $this->encodeJson($failedParams),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            if ($e instanceof BusinessException && $e->getBizCode() === 50003) {
                throw $e;
            }
            throw new BusinessException(500, 50003, '得到大脑上游错误');
        }

        $notes = isset($result['notes']) && is_array($result['notes']) ? array_values($result['notes']) : [];
        $nextCursor = isset($result['next_cursor']) && is_string($result['next_cursor']) && trim($result['next_cursor']) !== ''
            ? trim($result['next_cursor'])
            : null;
        $seenKeys = [];
        foreach ($notes as $index => $rawNote) {
            $noteId = is_array($rawNote) ? $this->extractRawNoteId($rawNote) : '';
            $validKey = $noteId !== '' && mb_strlen($noteId) <= 128;
            if ($validKey) {
                $targetKey = $this->buildTargetKey($noteId);
                if (isset($seenKeys[$targetKey])) {
                    continue;
                }
                $seenKeys[$targetKey] = true;
                $before = [
                    'note_id' => $noteId,
                    'title'   => is_array($rawNote) ? $this->noteTitleHint($rawNote) : null,
                ];
            } else {
                $targetKey = 'invalid:' . $index . ':' . bin2hex(random_bytes(4));
                $before = [
                    'note_id' => $noteId !== '' ? mb_substr($noteId, 0, 128) : null,
                    'title'   => is_array($rawNote) ? $this->noteTitleHint($rawNote) : null,
                ];
            }
            $itemId = $this->insertItem($jobId, $targetKey, $before, $now);
            $this->executeItem($jobId, $itemId, $rawNote, $params, false, 0);
        }

        $row = Db::table('job')->where('job_id', $jobId)->find();
        $currentParams = $this->decodeJson($row['params'] ?? null) ?? $params;
        $currentParams['source'] = 'biji';
        $currentParams['cursor_after'] = $nextCursor !== null
            ? $nextCursor
            : ($currentParams['cursor'] ?? null);
        Db::table('job')->where('job_id', $jobId)->update([
            'params'     => $this->encodeJson($currentParams),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->recalcJob($jobId);
    }

    /**
     * @param array<string, mixed> $before
     */
    private function insertItem(int $jobId, string $targetKey, array $before, string $now): int
    {
        $itemId = (int) Db::table('job_item')->insertGetId([
            'job_id'        => $jobId,
            'target_type'   => self::ITEM_TARGET_TYPE,
            'target_key'    => $targetKey,
            'resource_id'   => 0,
            'status'        => 'pending',
            'retry_count'   => 0,
            'error_code'    => null,
            'error_message' => '',
            'before_value'  => $this->encodeJson($before),
            'after_value'   => null,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        if ($itemId <= 0) {
            throw new BusinessException(500, 50000, '创建导入子项失败');
        }

        return $itemId;
    }

    /**
     * 执行单个子项（独立事务）：按 note_id upsert knowledge_item，失败只落该子项。
     *
     * @param array<string, mixed> $jobParams
     */
    private function executeItem(
        int $jobId,
        int $itemId,
        mixed $rawNote,
        array $jobParams,
        bool $isRetry,
        int $retryCount
    ): void {
        $now = date('Y-m-d H:i:s');
        try {
            if (!is_array($rawNote)) {
                throw new BusinessException(422, 42210, '笔记条目格式无效');
            }
            $mapped = $this->mapNote($rawNote);
            $dryRun = (bool) ($jobParams['dry_run'] ?? false);
            if ($dryRun) {
                $existing = Db::table('knowledge_item')->where('note_id', $mapped['note_id'])->find();
                $after = [
                    'knowledge_id' => $existing !== null ? (int) $existing['knowledge_id'] : null,
                    'note_id'      => $mapped['note_id'],
                    'title'        => $mapped['title'],
                    'content_hash' => $mapped['content_hash'],
                    'dry_run'      => true,
                    'skipped'      => false,
                ];
                Db::table('job_item')->where('item_id', $itemId)->update([
                    'status'        => 'success',
                    'retry_count'   => $retryCount,
                    'error_code'    => null,
                    'error_message' => '',
                    'after_value'   => $this->encodeJson($after),
                    'updated_at'    => $now,
                ]);

                return;
            }

            Db::startTrans();
            try {
                $existing = Db::table('knowledge_item')->where('note_id', $mapped['note_id'])->find();
                $knowledgeId = 0;
                $skipped = false;
                if ($existing === null) {
                    $knowledgeId = (int) Db::table('knowledge_item')->insertGetId([
                        'note_id'           => $mapped['note_id'],
                        'knowledge_base_id' => $mapped['knowledge_base_id'],
                        'directory_id'      => $mapped['directory_id'],
                        'title'             => $mapped['title'],
                        'summary'           => $mapped['summary'],
                        'content_text'      => $mapped['content_text'],
                        'content_hash'      => $mapped['content_hash'],
                        'tags'              => $mapped['tags_json'],
                        'source'            => 'biji',
                        'source_url'        => $mapped['source_url'],
                        'raw_payload'       => $mapped['raw_payload_json'],
                        'note_updated_at'   => $mapped['note_updated_at'],
                        'fetched_at'        => $now,
                        'status'            => 'active',
                        'created_at'        => $now,
                        'updated_at'        => $now,
                    ]);
                    if ($knowledgeId <= 0) {
                        throw new \RuntimeException('insert knowledge item failed');
                    }
                } else {
                    $knowledgeId = (int) $existing['knowledge_id'];
                    if ((string) $existing['content_hash'] === $mapped['content_hash'] && !$isRetry) {
                        $skipped = true;
                    } else {
                        Db::table('knowledge_item')->where('knowledge_id', $knowledgeId)->update([
                            'knowledge_base_id' => $mapped['knowledge_base_id'],
                            'directory_id'      => $mapped['directory_id'],
                            'title'             => $mapped['title'],
                            'summary'           => $mapped['summary'],
                            'content_text'      => $mapped['content_text'],
                            'content_hash'      => $mapped['content_hash'],
                            'tags'              => $mapped['tags_json'],
                            'source'            => 'biji',
                            'source_url'        => $mapped['source_url'],
                            'raw_payload'       => $mapped['raw_payload_json'],
                            'note_updated_at'   => $mapped['note_updated_at'],
                            'fetched_at'        => $now,
                            'updated_at'        => $now,
                        ]);
                    }
                }
                $status = $skipped ? 'skipped' : 'success';
                $after = [
                    'knowledge_id' => $knowledgeId,
                    'note_id'      => $mapped['note_id'],
                    'title'        => $mapped['title'],
                    'content_hash' => $mapped['content_hash'],
                    'dry_run'      => false,
                    'skipped'      => $skipped,
                ];
                Db::table('job_item')->where('item_id', $itemId)->update([
                    'status'        => $status,
                    'retry_count'   => $retryCount,
                    'error_code'    => null,
                    'error_message' => '',
                    'after_value'   => $this->encodeJson($after),
                    'updated_at'    => $now,
                ]);
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                throw $e;
            }
        } catch (BusinessException $e) {
            $code = $e->getBizCode() > 0 ? $e->getBizCode() : 42210;
            $this->markItemFailed($itemId, $code, $e->getMessage(), $retryCount);
        } catch (\Throwable $e) {
            $this->markItemFailed($itemId, 50000, '内部错误', $retryCount);
        }
    }

    private function markItemFailed(int $itemId, int $errorCode, string $message, int $retryCount): void
    {
        Db::table('job_item')->where('item_id', $itemId)->update([
            'status'        => 'failed',
            'retry_count'   => $retryCount,
            'error_code'    => $errorCode,
            'error_message' => $this->sanitizeErrorMessage($message),
            'after_value'   => null,
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 上游笔记字段映射到 knowledge_item（草案默认；原文字段只在服务端脱敏存 raw_payload）。
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function mapNote(array $raw): array
    {
        $noteId = $this->extractRawNoteId($raw);
        if ($noteId === '') {
            throw new BusinessException(422, 42210, '笔记缺少 note_id');
        }
        if (mb_strlen($noteId) > 128) {
            throw new BusinessException(422, 42210, 'note_id 长度不能超过 128');
        }
        $kbId = $this->stringField($raw, ['knowledge_base_id', 'knowledgeBaseId', 'kb_id'], 128);
        $directoryId = $this->stringField($raw, ['directory_id', 'directoryId', 'dir_id'], 128);
        $title = $this->stringField($raw, ['title', 'name'], 255);
        // B2：上游不返回 knowledge_base_id/directory_id/summary 时降级为空值，不报错
        $summary = $this->nullableTextField($raw, ['summary', 'abstract']);
        if ($summary !== null) {
            $summary = mb_substr($summary, 0, self::MAX_SUMMARY_CHARS);
        }
        // B3：引用类型笔记正文优先取 ref_content，其余类型保持既有字段顺序
        $contentKeys = $this->isReferenceNote($raw)
            ? ['ref_content', 'content_text', 'content', 'content_md', 'markdown', 'text']
            : ['content_text', 'content', 'content_md', 'markdown', 'text', 'ref_content'];
        $content = $this->nullableTextField($raw, $contentKeys);
        if ($content !== null) {
            $content = mb_substr($content, 0, self::MAX_CONTENT_CHARS);
        }
        $tags = $this->normalizeTags($raw['tags'] ?? null);
        $sourceUrl = $this->stringField($raw, ['source_url', 'url'], 512);
        $noteUpdatedAt = $this->normalizeDateTime(
            $raw['note_updated_at'] ?? ($raw['updated_at'] ?? ($raw['updatedAt'] ?? null))
        );
        $hashPayload = json_encode([
            'title'           => $title,
            'summary'         => $summary,
            'content_text'    => $content,
            'tags'            => $tags,
            'source_url'      => $sourceUrl,
            'note_updated_at' => $noteUpdatedAt,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $contentHash = hash('sha256', $hashPayload === false ? '' : $hashPayload);
        $sanitized = $this->sanitizePayload($raw);
        $rawPayload = is_array($sanitized) ? $sanitized : [];

        return [
            'note_id'           => $noteId,
            'knowledge_base_id' => $kbId,
            'directory_id'      => $directoryId,
            'title'             => $title,
            'summary'           => $summary,
            'content_text'      => $content,
            'content_hash'      => $contentHash,
            'tags'              => $tags,
            'tags_json'         => $this->encodeJson($tags),
            'source_url'        => $sourceUrl,
            'raw_payload'       => $rawPayload,
            'raw_payload_json'  => $this->encodeJson($rawPayload),
            'note_updated_at'   => $noteUpdatedAt,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatJob(array $row): array
    {
        $params = $this->decodeJson($row['params'] ?? null) ?? [];
        $scope = (string) ($params['scope'] ?? 'notes');
        if (!in_array($scope, self::SCOPE_ENUM, true)) {
            $scope = 'notes';
        }
        $mode = (string) ($params['mode'] ?? 'incremental');
        if (!in_array($mode, self::MODE_ENUM, true)) {
            $mode = 'incremental';
        }
        $cursor = $params['cursor_after'] ?? ($params['cursor'] ?? null);
        if (!is_string($cursor) || $cursor === '') {
            $cursor = null;
        }

        return [
            'job_id'        => (int) $row['job_id'],
            'job_type'      => (string) $row['job_type'],
            'scope'         => $scope,
            'mode'          => $mode,
            'status'        => (string) $row['status'],
            'total_count'   => (int) $row['total_count'],
            'success_count' => (int) $row['success_count'],
            'failed_count'  => (int) $row['failed_count'],
            'skipped_count' => (int) ($params['skipped_count'] ?? 0),
            'cursor'        => $cursor,
            'created_by'    => (int) $row['created_by'],
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatImportItem(array $row): array
    {
        $before = $this->decodeJson($row['before_value'] ?? null) ?? [];
        $after = $this->decodeJson($row['after_value'] ?? null) ?? [];
        $knowledgeId = isset($after['knowledge_id']) && is_numeric($after['knowledge_id'])
            ? (int) $after['knowledge_id']
            : null;
        $title = $this->nullableString($after['title'] ?? ($before['title'] ?? null));

        return [
            'item_id'       => (int) $row['item_id'],
            'job_id'        => (int) $row['job_id'],
            'knowledge_id'  => $knowledgeId,
            'note_id'       => $this->itemNoteId($row),
            'title'         => $title,
            'status'        => (string) $row['status'],
            'retry_count'   => (int) $row['retry_count'],
            'error_code'    => isset($row['error_code']) && $row['error_code'] !== null ? (int) $row['error_code'] : null,
            'error_message' => $this->nullableString($row['error_message'] ?? null),
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function itemNoteId(array $row): ?string
    {
        $before = $this->decodeJson($row['before_value'] ?? null) ?? [];
        $after = $this->decodeJson($row['after_value'] ?? null) ?? [];
        $noteId = $this->nullableString($after['note_id'] ?? ($before['note_id'] ?? null));
        if ($noteId === null || $noteId === '') {
            $targetKey = (string) ($row['target_key'] ?? '');
            if (str_starts_with($targetKey, 'note:')) {
                $noteId = substr($targetKey, 5);
            }
        }

        return $noteId === '' ? null : $noteId;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatKnowledgeItem(array $row, bool $detail): array
    {
        $tagsRaw = $this->decodeJson($row['tags'] ?? null);
        $tags = [];
        if (is_array($tagsRaw)) {
            foreach ($tagsRaw as $tag) {
                if (is_string($tag) && $tag !== '') {
                    $tags[] = $tag;
                } elseif (is_int($tag)) {
                    $tags[] = (string) $tag;
                }
            }
        }
        $out = [
            'knowledge_id'      => (int) $row['knowledge_id'],
            'note_id'           => (string) $row['note_id'],
            'knowledge_base_id' => (string) ($row['knowledge_base_id'] ?? ''),
            'directory_id'      => (string) ($row['directory_id'] ?? ''),
            'title'             => (string) ($row['title'] ?? ''),
            'summary'           => $this->nullableString($row['summary'] ?? null),
            'content_hash'      => (string) ($row['content_hash'] ?? ''),
            'tags'              => $tags,
            'source'            => (string) ($row['source'] ?? 'biji'),
            'source_url'        => (string) ($row['source_url'] ?? ''),
            'note_updated_at'   => $this->nullableRfc3339($row['note_updated_at'] ?? null),
            'fetched_at'        => $this->nullableRfc3339($row['fetched_at'] ?? null),
            'status'            => (string) ($row['status'] ?? 'active'),
            'created_at'        => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'        => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
        if ($detail) {
            $out['content_text'] = $this->nullableString($row['content_text'] ?? null);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function buildDetail(array $job): array
    {
        $rows = Db::table('job_item')
            ->where('job_id', (int) $job['job_id'])
            ->order('item_id', 'asc')
            ->select()
            ->toArray();
        $summaryMap = [];
        foreach ($rows as $row) {
            if ((string) $row['status'] !== 'failed') {
                continue;
            }
            $code = isset($row['error_code']) && $row['error_code'] !== null ? (int) $row['error_code'] : null;
            $message = trim((string) ($row['error_message'] ?? ''));
            if ($message === '') {
                $message = '执行失败';
            }
            $groupKey = ($code === null ? 'null' : (string) $code) . '|' . $message;
            if (!isset($summaryMap[$groupKey])) {
                $summaryMap[$groupKey] = [
                    'error_code' => $code,
                    'message'    => $message,
                    'count'      => 0,
                ];
            }
            $summaryMap[$groupKey]['count']++;
        }
        $errorSummary = array_values($summaryMap);
        usort($errorSummary, static function (array $a, array $b): int {
            if ($a['count'] !== $b['count']) {
                return $b['count'] <=> $a['count'];
            }

            return strcmp((string) $a['message'], (string) $b['message']);
        });
        $items = array_map([$this, 'formatImportItem'], array_slice($rows, 0, self::MAX_ITEMS));

        return [
            'job'           => $this->formatJob($job),
            'items'         => $items,
            'error_summary' => $errorSummary,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recalcJob(int $jobId): array
    {
        $rows = Db::table('job_item')->where('job_id', $jobId)->select()->toArray();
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
        } elseif ($success + $skipped === 0) {
            $status = 'failed';
        } else {
            $status = 'partial_failed';
        }
        $job = Db::table('job')->where('job_id', $jobId)->find();
        $params = $this->decodeJson($job['params'] ?? null) ?? [];
        $params['source'] = 'biji';
        $params['skipped_count'] = $skipped;
        Db::table('job')->where('job_id', $jobId)->update([
            'status'        => $status,
            'total_count'   => $total,
            'success_count' => $success,
            'failed_count'  => $failed,
            'params'        => $this->encodeJson($params),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);

        return $this->findJobOrFail($jobId);
    }

    /**
     * @return array<string, mixed>
     */
    private function findJobOrFail(int $jobId): array
    {
        $row = Db::table('job')
            ->where('job_id', $jobId)
            ->where('job_type', self::JOB_TYPE)
            ->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '导入任务不存在');
        }

        return $row;
    }

    private function latestCursor(): ?string
    {
        $row = Db::table('job')
            ->where('job_type', self::JOB_TYPE)
            ->where('status', 'success')
            ->order('job_id', 'desc')
            ->find();
        if ($row === null) {
            return null;
        }
        $params = $this->decodeJson($row['params'] ?? null) ?? [];
        foreach (['cursor_after', 'cursor'] as $key) {
            if (isset($params[$key]) && is_string($params[$key]) && trim($params[$key]) !== '') {
                return trim($params[$key]);
            }
        }

        return null;
    }

    private function buildTargetKey(string $noteId): string
    {
        $key = 'note:' . $noteId;
        if (mb_strlen($key) <= 128) {
            return $key;
        }

        return 'note:' . mb_substr($noteId, 0, 110) . '#' . substr(hash('sha256', $noteId), 0, 12);
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function extractRawNoteId(array $raw): string
    {
        foreach (['note_id', 'noteId', 'id'] as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $value = $raw[$key];
            if (is_string($value)) {
                return trim($value);
            }
            if (is_int($value)) {
                return (string) $value;
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function noteTitleHint(array $raw): ?string
    {
        $title = $this->stringField($raw, ['title', 'name'], 255);

        return $title === '' ? null : $title;
    }

    /**
     * @param string[] $keys
     */
    private function stringField(array $raw, array $keys, int $maxLen): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $value = $raw[$key];
            if (is_string($value)) {
                $text = trim($value);
            } elseif (is_int($value)) {
                $text = (string) $value;
            } else {
                continue;
            }
            if ($text === '') {
                return '';
            }

            return mb_substr($text, 0, $maxLen);
        }

        return '';
    }

    /**
     * @param string[] $keys
     */
    private function nullableTextField(array $raw, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $value = $raw[$key];
            if ($value === null) {
                // B2：字段存在但为 null 时继续尝试后续候选字段，最终降级为 null
                continue;
            }
            if (is_string($value)) {
                if (trim($value) !== '') {
                    return $value;
                }
                continue;
            }
            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * B3：判断笔记是否为引用类型（多字段兼容；缺失字段按非引用降级）。
     *
     * @param array<string, mixed> $raw
     */
    private function isReferenceNote(array $raw): bool
    {
        foreach (['is_reference', 'isReference', 'is_ref', 'isRef'] as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $value = $raw[$key];
            if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
                return true;
            }
        }
        foreach (['note_type', 'noteType', 'type', 'category', 'kind', 'note_kind', 'source_type'] as $key) {
            if (!array_key_exists($key, $raw) || !is_string($raw[$key])) {
                continue;
            }
            $type = strtolower(trim($raw[$key]));
            if (in_array($type, ['reference', 'ref', 'quote', 'quoted', 'citation', 'refer', '引用', '参考', '摘录'], true)) {
                return true;
            }
        }

        // 上游只返回 ref_content 而 content 为空时也按引用类型处理
        $ref = $raw['ref_content'] ?? null;
        $content = $raw['content'] ?? null;
        if (is_string($ref) && trim($ref) !== '' && ($content === null || $content === '' || $content === [])) {
            return true;
        }

        return false;
    }

    /**
     * @return string[]
     */
    private function normalizeTags(mixed $value): array
    {
        $raw = [];
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_string($item)) {
                    $raw[] = trim($item);
                } elseif (is_array($item) && isset($item['name']) && is_string($item['name'])) {
                    $raw[] = trim($item['name']);
                } elseif (is_int($item)) {
                    $raw[] = (string) $item;
                }
            }
        } elseif (is_string($value) && trim($value) !== '') {
            $parts = preg_split('/[,，、]/u', $value) ?: [];
            foreach ($parts as $part) {
                $raw[] = trim($part);
            }
        }
        $tags = [];
        $seen = [];
        foreach ($raw as $tag) {
            $tag = mb_substr($tag, 0, 128);
            if ($tag === '' || isset($seen[$tag])) {
                continue;
            }
            $seen[$tag] = true;
            $tags[] = $tag;
            if (count($tags) >= 100) {
                break;
            }
        }

        return $tags;
    }

    private function normalizeDateTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $ts = (int) $value;
            if ($ts > 9999999999) {
                $ts = intdiv($ts, 1000);
            }

            return $ts > 0 ? date('Y-m-d H:i:s', $ts) : null;
        }
        if (is_string($value)) {
            $ts = strtotime($value);
            if ($ts !== false) {
                return date('Y-m-d H:i:s', $ts);
            }
        }

        return null;
    }

    private function sanitizePayload(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 4) {
            return null;
        }
        if (is_array($value)) {
            $out = [];
            $count = 0;
            foreach ($value as $key => $item) {
                $count++;
                $limit = array_is_list($value) ? 100 : 50;
                if ($count > $limit) {
                    break;
                }
                $lower = is_string($key) ? strtolower($key) : (string) $key;
                if (in_array($lower, self::SENSITIVE_PAYLOAD_KEYS, true)) {
                    continue;
                }
                if (str_contains($lower, 'token') || str_contains($lower, 'secret')
                    || str_contains($lower, 'password') || str_contains($lower, 'authorization')) {
                    continue;
                }
                $out[$key] = $this->sanitizePayload($item, $depth + 1);
            }

            return $out;
        }
        if (is_string($value)) {
            return mb_substr($value, 0, 4000);
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }

        return null;
    }

    private function sanitizeErrorMessage(string $message): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $message) ?? '');
        if ($text === '') {
            $text = '执行失败';
        }

        return mb_substr($text, 0, 255);
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = (string) $value;

        return $text === '' ? null : $text;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    private function nullableRfc3339(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = (string) $value;
        $ts = strtotime($text);
        if ($ts === false) {
            return null;
        }

        return date('c', $ts);
    }

    private function encodeJson(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? null : $encoded;
    }

    /**
     * @return array<string, mixed>|null
     */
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

    /**
     * @param array<string, mixed> $context
     */
    private function assertPermission(array $context, string $permission): void
    {
        $permissions = $context['permissions'] ?? ($context['admin']['permissions'] ?? []);
        if (!is_array($permissions) || !in_array($permission, $permissions, true)) {
            throw new BusinessException(403, 40301, "缺少 {$permission} 权限");
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}
