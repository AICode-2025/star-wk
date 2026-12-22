<?php
declare(strict_types=1);

namespace app\service\content;

use app\exception\BusinessException;
use app\job\ContentGenerationJob;
use app\service\AuditService;
use app\support\InputValidator;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;

/**
 * 内容中台 · AI 生成任务（contracts/admin.yaml 2.1.0，G3 /content/generations*）。
 * - 创建：校验文档已切块、Provider 凭据与模型白名单，拼装 prompt 落 generation_task(pending) 并入队；
 * - 执行：队列 worker 调外部 AI Provider，成功写 result_text/result_meta/reference_slices，失败落 error_*；
 * - 审核：仅 succeeded 且 audit_status=pending 可执行 approve/reject/withdraw，写审计。
 */
class ContentGenerationService extends ContentBaseService
{
    public const PROVIDER_ENUM = ['bailian', 'deepseek', 'doubao'];
    public const STATUS_ENUM = ['pending', 'running', 'succeeded', 'failed'];
    public const AUDIT_STATUS_ENUM = ['pending', 'approved', 'rejected', 'withdrawn'];
    public const AUDIT_ACTION_ENUM = ['approve', 'reject', 'withdraw'];
    public const AUDIT_ACTION_MAP = [
        'approve'  => 'approved',
        'reject'   => 'rejected',
        'withdraw' => 'withdrawn',
    ];
    public const SORT_FIELDS = ['id', 'created_at', 'updated_at'];
    public const PROMPT_PREVIEW_CHARS = 500;
    public const LIST_RESULT_PREVIEW_CHARS = 2000;
    public const DEFAULT_PROMPT_VERSION = 'v1';

    private ContentAiProvider $provider;

    public function __construct(?ContentAiProvider $provider = null)
    {
        $this->provider = $provider ?? new ContentAiProvider();
    }

    /**
     * POST /content/generations
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function create(array $data, array $context): array
    {
        $this->assertPermission($context, 'content.generations.manage');
        $this->assertDataScope($context);

        if (!array_key_exists('document_id', $data) || $data['document_id'] === null) {
            InputValidator::failField('document_id', 'document_id 必填');
        }
        $documentId = InputValidator::intValue('document_id', $data['document_id'], 1);
        $provider = InputValidator::requireEnum($data, 'provider', self::PROVIDER_ENUM);
        $model = InputValidator::requireString($data, 'model', 64);
        $promptVersion = InputValidator::optionalString($data, 'prompt_version', 16, true, self::DEFAULT_PROMPT_VERSION)
            ?? self::DEFAULT_PROMPT_VERSION;
        if ($promptVersion === '') {
            $promptVersion = self::DEFAULT_PROMPT_VERSION;
        }
        $temperature = $this->parseTemperature($data);

        $sliceIdsInput = null;
        if (array_key_exists('slice_ids', $data) && $data['slice_ids'] !== null) {
            if (!is_array($data['slice_ids']) || !array_is_list($data['slice_ids'])) {
                InputValidator::failField('slice_ids', 'slice_ids 必须为数组');
            }
            $sliceIdsInput = InputValidator::intList('slice_ids', $data['slice_ids']);
            if ($sliceIdsInput === []) {
                InputValidator::failField('slice_ids', 'slice_ids 不能为空');
            }
        }

        $document = Db::table('content_document')->where('id', $documentId)->find();
        if ($document === null) {
            throw new BusinessException(404, 40401, '内容文档不存在');
        }
        if (in_array((string) $document['status'], ['draft', 'slicing', 'archived'], true)) {
            throw new BusinessException(409, 40902, '文档未切块或已归档，不可生成');
        }

        if ($sliceIdsInput !== null) {
            $slices = Db::table('content_slice')
                ->where('document_id', $documentId)
                ->whereIn('id', $sliceIdsInput)
                ->order('chunk_seq', 'asc')
                ->order('id', 'asc')
                ->select()
                ->toArray();
            if (count($slices) !== count($sliceIdsInput)) {
                InputValidator::failField('slice_ids', '切片不存在或不属于该文档', 40002);
            }
        } else {
            $slices = Db::table('content_slice')
                ->where('document_id', $documentId)
                ->order('chunk_seq', 'asc')
                ->order('id', 'asc')
                ->select()
                ->toArray();
            if ($slices === []) {
                throw new BusinessException(409, 40902, '文档尚未切块，不可生成');
            }
        }

        if (!$this->provider->isModelAllowed($provider, $model)) {
            InputValidator::failField('model', '模型不在 Provider 配置白名单内', 40002);
        }
        $this->provider->assertConfigured($provider);

        $sliceIds = array_map(static fn (array $s): int => (int) $s['id'], $slices);
        $promptText = $this->buildPrompt($document, $slices);
        $resultMeta = [
            'temperature'    => $temperature,
            'prompt_version' => $promptVersion,
        ];
        $now = $this->now();
        $actorId = $this->adminIdOf($context);

        Db::startTrans();
        try {
            $taskId = (int) Db::table('generation_task')->insertGetId([
                'document_id'      => $documentId,
                'provider'         => $provider,
                'model'            => $model,
                'prompt_version'   => $promptVersion,
                'prompt_text'      => $promptText,
                'slice_ids'        => $this->encodeJson($sliceIds),
                'reference_slices' => null,
                'status'           => 'pending',
                'audit_status'     => 'pending',
                'result_text'      => null,
                'result_meta'      => $this->encodeJson($resultMeta),
                'duration_ms'      => null,
                'retry_count'      => 0,
                'error_code'       => null,
                'error_message'    => null,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
            if ($taskId <= 0) {
                throw new \RuntimeException('create generation task failed');
            }
            Db::table('content_document')->where('id', $documentId)->update([
                'status'     => 'generating',
                'updated_at' => $now,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw new BusinessException(500, 50000, '创建生成任务失败');
        }

        (new AuditService())->write(
            $actorId,
            'content_generation.create',
            'generation_task',
            (string) $taskId,
            null,
            [
                'id'             => $taskId,
                'document_id'    => $documentId,
                'provider'       => $provider,
                'model'          => $model,
                'prompt_version' => $promptVersion,
                'slice_ids'      => $sliceIds,
                'status'         => 'pending',
                'audit_status'   => 'pending',
            ]
        );

        $this->dispatchTask($taskId);

        return $this->formatTask($this->findOrFail($taskId), false);
    }

    /**
     * GET /content/generations
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function listTasks(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $this->assertPermission($context, 'content.generations.view');
        $this->assertDataScope($context);
        $sortMap = ['id' => 'id', 'created_at' => 'created_at', 'updated_at' => 'updated_at'];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('generation_task');
        if (array_key_exists('document_id', $filters) && $filters['document_id'] !== null && $filters['document_id'] !== '') {
            $query->where('document_id', InputValidator::intValue('document_id', $filters['document_id'], 1));
        }
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $auditStatus = $filters['audit_status'] ?? '';
        if ($auditStatus !== null && $auditStatus !== '') {
            $query->where('audit_status', InputValidator::enumValue('audit_status', $auditStatus, self::AUDIT_STATUS_ENUM));
        }
        $provider = $filters['provider'] ?? '';
        if ($provider !== null && $provider !== '') {
            if (!is_string($provider)) {
                InputValidator::failField('provider', 'provider 必须为字符串');
            }
            $query->where('provider', trim($provider));
        }
        $model = $filters['model'] ?? '';
        if ($model !== null && $model !== '') {
            if (!is_string($model)) {
                InputValidator::failField('model', 'model 必须为字符串');
            }
            $query->where('model', trim($model));
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->order('id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->formatTask($row, true);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * GET /content/generations/{generation_id}
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function detail(int $generationId, array $context): array
    {
        $this->assertPermission($context, 'content.generations.view');
        $this->assertDataScope($context);

        return $this->formatTask($this->findOrFail($generationId), false);
    }

    /**
     * POST /content/generations/{generation_id}/retry
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function retry(int $generationId, array $context): array
    {
        $this->assertPermission($context, 'content.generations.manage');
        $this->assertDataScope($context);
        $row = $this->findOrFail($generationId);
        if ((string) $row['status'] !== 'failed') {
            throw new BusinessException(409, 40902, '仅失败任务可重试');
        }
        $maxRetry = config('content.generation_max_retry', null);
        if (is_int($maxRetry) && $maxRetry >= 0 && (int) $row['retry_count'] >= $maxRetry) {
            throw new BusinessException(409, 40902, '重试次数已达上限');
        }

        $now = $this->now();
        Db::table('generation_task')->where('id', $generationId)->update([
            'status'        => 'pending',
            'error_code'    => null,
            'error_message' => null,
            'retry_count'   => (int) $row['retry_count'] + 1,
            'updated_at'    => $now,
        ]);
        $after = $this->findOrFail($generationId);
        (new AuditService())->write(
            $this->adminIdOf($context),
            'content_generation.retry',
            'generation_task',
            (string) $generationId,
            $this->auditPayload($row),
            $this->auditPayload($after)
        );

        $this->dispatchTask($generationId);

        return $this->formatTask($this->findOrFail($generationId), false);
    }

    /**
     * POST /content/generations/{generation_id}/audit
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function audit(int $generationId, array $data, array $context): array
    {
        $this->assertPermission($context, 'content.generations.audit');
        $this->assertDataScope($context);
        $action = InputValidator::requireEnum($data, 'action', self::AUDIT_ACTION_ENUM);
        $reason = InputValidator::optionalString($data, 'reason', 500, true, '') ?? '';

        $row = $this->findOrFail($generationId);
        if ((string) $row['status'] !== 'succeeded') {
            throw new BusinessException(409, 40902, '仅生成成功的任务可审核');
        }
        if ((string) $row['audit_status'] !== 'pending') {
            throw new BusinessException(409, 40902, '仅待审核状态可执行审核');
        }
        $targetAuditStatus = self::AUDIT_ACTION_MAP[$action];
        $now = $this->now();
        Db::table('generation_task')->where('id', $generationId)->update([
            'audit_status' => $targetAuditStatus,
            'updated_at'   => $now,
        ]);
        $after = $this->findOrFail($generationId);
        (new AuditService())->write(
            $this->adminIdOf($context),
            'content_generation.audit',
            'generation_task',
            (string) $generationId,
            $this->auditPayload($row),
            array_merge($this->auditPayload($after), [
                'action' => $action,
                'reason' => $reason,
            ])
        );

        return $this->formatTask($after, false);
    }

    /**
     * 队列执行入口：调用 AI Provider 并回写任务终态。
     */
    public function executeTask(int $taskId): void
    {
        $row = Db::table('generation_task')->where('id', $taskId)->find();
        if ($row === null) {
            return;
        }
        $status = (string) $row['status'];
        if (!in_array($status, ['pending', 'running'], true)) {
            return;
        }
        $now = $this->now();
        Db::table('generation_task')->where('id', $taskId)->update([
            'status'     => 'running',
            'updated_at' => $now,
        ]);

        $startedAt = microtime(true);
        $sliceIds = $this->decodeIntList($row['slice_ids'] ?? null) ?? [];
        $meta = $this->decodeJson($row['result_meta'] ?? null);
        $meta = is_array($meta) ? $meta : [];
        $temperature = isset($meta['temperature']) && is_numeric($meta['temperature'])
            ? (float) $meta['temperature']
            : 0.7;

        try {
            $result = $this->provider->chat(
                (string) $row['provider'],
                (string) $row['model'],
                (string) ($row['prompt_text'] ?? ''),
                $temperature
            );
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $references = $this->extractReferenceSlices($result['text'], $sliceIds);
            $meta['provider_result'] = $result['meta'];
            $finishedAt = $this->now();
            Db::table('generation_task')->where('id', $taskId)->update([
                'status'           => 'succeeded',
                'result_text'      => $result['text'],
                'reference_slices' => $references === [] ? null : $this->encodeJson($references),
                'result_meta'      => $this->encodeJson($meta),
                'duration_ms'      => $durationMs,
                'error_code'       => null,
                'error_message'    => null,
                'updated_at'       => $finishedAt,
            ]);
            Db::table('content_document')
                ->where('id', (int) $row['document_id'])
                ->where('status', '<>', 'archived')
                ->update([
                    'status'     => 'generated',
                    'updated_at' => $finishedAt,
                ]);
        } catch (\Throwable $e) {
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $errorCode = '50003';
            $message = 'AI Provider 调用失败';
            if ($e instanceof BusinessException) {
                $httpStatus = $e->getHttpStatus();
                $errorCode = $httpStatus === 429 ? '429' : (string) $e->getBizCode();
                $message = $e->getMessage();
            } else {
                Log::error(sprintf(
                    'content generation task=%d failed: %s: %s',
                    $taskId,
                    get_class($e),
                    $e->getMessage()
                ));
            }
            $meta['error'] = ['code' => $errorCode, 'type' => get_class($e)];
            $finishedAt = $this->now();
            Db::table('generation_task')->where('id', $taskId)->update([
                'status'        => 'failed',
                'result_meta'   => $this->encodeJson($meta),
                'duration_ms'   => $durationMs,
                'error_code'    => $errorCode,
                'error_message' => $this->sanitizeMessage($message),
                'updated_at'    => $finishedAt,
            ]);
            Db::table('content_document')
                ->where('id', (int) $row['document_id'])
                ->where('status', '<>', 'archived')
                ->update([
                    'status'     => 'sliced',
                    'updated_at' => $finishedAt,
                ]);
        }
    }

    private function dispatchTask(int $taskId): void
    {
        try {
            Queue::push(ContentGenerationJob::class, ['task_id' => $taskId]);
        } catch (\Throwable $e) {
            Log::error(sprintf(
                'content generation dispatch task=%d failed: %s: %s',
                $taskId,
                get_class($e),
                $e->getMessage()
            ));
            Db::table('generation_task')->where('id', $taskId)->update([
                'status'        => 'failed',
                'error_code'    => '50003',
                'error_message' => '生成任务入队失败',
                'updated_at'    => $this->now(),
            ]);
            Db::table('content_document')
                ->where('id', (int) Db::table('generation_task')->where('id', $taskId)->value('document_id'))
                ->where('status', '<>', 'archived')
                ->update(['status' => 'sliced', 'updated_at' => $this->now()]);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function parseTemperature(array $data): float
    {
        if (!array_key_exists('temperature', $data) || $data['temperature'] === null) {
            return 0.7;
        }
        $raw = $data['temperature'];
        if (is_int($raw) || is_float($raw)) {
            $value = (float) $raw;
        } elseif (is_string($raw) && is_numeric(trim($raw))) {
            $value = (float) trim($raw);
        } else {
            InputValidator::failField('temperature', 'temperature 必须为数字');
        }
        if ($value < 0 || $value > 2) {
            InputValidator::failField('temperature', 'temperature 范围为 0-2');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $document
     * @param array<int, array<string, mixed>> $slices
     */
    private function buildPrompt(array $document, array $slices): string
    {
        $lines = [
            '你是星辰微库的内容编辑。请基于以下素材切片生成一篇结构清晰的资讯文章。',
            '要求：只使用给定切片中的事实；引用切片时在句末标注 [slice:切片ID]；输出 Markdown。',
            '文档标题：' . (string) ($document['title'] ?? ''),
        ];
        foreach ($slices as $slice) {
            $lines[] = '[slice:' . (int) $slice['id'] . "]\n" . (string) ($slice['text'] ?? '');
        }

        return implode("\n\n", $lines);
    }

    /**
     * @param int[] $inputSliceIds
     * @return int[]
     */
    private function extractReferenceSlices(string $text, array $inputSliceIds): array
    {
        $refs = [];
        if (preg_match_all('/\[slice:(\d+)\]/', $text, $matches)) {
            foreach ($matches[1] as $id) {
                $intId = (int) $id;
                if (in_array($intId, $inputSliceIds, true) && !in_array($intId, $refs, true)) {
                    $refs[] = $intId;
                }
            }
        }

        return $refs;
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $generationId): array
    {
        $row = Db::table('generation_task')->where('id', $generationId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '生成任务不存在');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatTask(array $row, bool $listMode): array
    {
        $sliceIds = $this->decodeIntList($row['slice_ids'] ?? null) ?? [];
        $referenceSlices = $this->decodeIntList($row['reference_slices'] ?? null) ?? [];
        $resultText = $row['result_text'] ?? null;
        if ($resultText !== null) {
            $resultText = (string) $resultText;
            if ($listMode) {
                $resultText = $this->truncate($resultText, self::LIST_RESULT_PREVIEW_CHARS);
            }
        }
        $meta = $this->decodeJson($row['result_meta'] ?? null);
        $duration = $row['duration_ms'] ?? null;
        $errorCode = $row['error_code'] ?? null;
        $errorMessage = $row['error_message'] ?? null;

        return [
            'id'                 => (int) $row['id'],
            'document_id'        => (int) $row['document_id'],
            'provider'           => (string) $row['provider'],
            'model'              => (string) $row['model'],
            'prompt_version'     => (string) ($row['prompt_version'] ?? 'v1'),
            'prompt_text_preview' => $this->truncate((string) ($row['prompt_text'] ?? ''), self::PROMPT_PREVIEW_CHARS),
            'slice_ids'          => $sliceIds,
            'reference_slices'   => $referenceSlices,
            'status'             => (string) $row['status'],
            'audit_status'       => (string) $row['audit_status'],
            'result_text'        => $resultText,
            'result_meta'        => is_array($meta) ? $meta : null,
            'duration_ms'        => $duration === null ? null : (int) $duration,
            'retry_count'        => (int) ($row['retry_count'] ?? 0),
            'error_code'         => ($errorCode === null || $errorCode === '') ? null : (string) $errorCode,
            'error_message'      => ($errorMessage === null || $errorMessage === '') ? null : (string) $errorMessage,
            'created_at'         => $this->formatTime($row['created_at'] ?? null),
            'updated_at'         => $this->formatTime($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function auditPayload(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'document_id'  => (int) $row['document_id'],
            'provider'     => (string) $row['provider'],
            'model'        => (string) $row['model'],
            'status'       => (string) $row['status'],
            'audit_status' => (string) $row['audit_status'],
            'retry_count'  => (int) ($row['retry_count'] ?? 0),
            'error_code'   => $row['error_code'] ?? null,
        ];
    }

    /**
     * @return int[]|null
     */
    private function decodeIntList(mixed $raw): ?array
    {
        $decoded = $this->decodeJson($raw);
        if (!is_array($decoded)) {
            return null;
        }
        $ids = [];
        foreach ($decoded as $item) {
            if (is_int($item) || (is_string($item) && preg_match('/^\d+$/', $item) === 1)) {
                $ids[] = (int) $item;
            }
        }

        return $ids;
    }
}
