<?php
declare(strict_types=1);

namespace app\service\content;

use app\exception\BusinessException;
use app\service\AuditService;
use app\support\InputValidator;
use think\facade\Db;

/**
 * 内容中台 · 渠道分发记录（contracts/admin.yaml 2.1.0，G4 /content/distributions*）。
 * - 分发前置：generation_task.audit_status=approved；幂等键 (generation_task_id, channel)；
 * - 渠道适配器见 ContentChannelAdapter；自有渠道直接发布，外部渠道配置缺失 422/42218；
 * - 撤回仅 published 可执行，第三方失败保持 published 并写 error_message。
 */
class ContentDistributionService extends ContentBaseService
{
    public const CHANNEL_ENUM = ['h5', 'wechat_miniapp', 'app', 'weibo', 'third_party_gateway'];
    public const STATUS_ENUM = ['pending', 'published', 'failed', 'revoked'];
    public const SORT_FIELDS = ['id', 'created_at', 'published_at', 'revoked_at'];

    private ContentChannelAdapter $adapter;

    public function __construct(?ContentChannelAdapter $adapter = null)
    {
        $this->adapter = $adapter ?? new ContentChannelAdapter();
    }

    /**
     * POST /content/distributions
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function dispatch(array $data, array $context): array
    {
        $this->assertPermission($context, 'content.distributions.manage');
        $this->assertDataScope($context);

        if (!array_key_exists('generation_task_id', $data) || $data['generation_task_id'] === null) {
            InputValidator::failField('generation_task_id', 'generation_task_id 必填');
        }
        $generationTaskId = InputValidator::intValue('generation_task_id', $data['generation_task_id'], 1);
        if (!array_key_exists('channels', $data) || !is_array($data['channels']) || !array_is_list($data['channels'])) {
            InputValidator::failField('channels', 'channels 必须为数组');
        }
        if (count($data['channels']) < 1 || count($data['channels']) > 5) {
            InputValidator::failField('channels', 'channels 条数须为 1-5');
        }
        $channels = [];
        foreach ($data['channels'] as $channelRaw) {
            $channel = InputValidator::enumValue('channels', $channelRaw, self::CHANNEL_ENUM);
            if (in_array($channel, $channels, true)) {
                InputValidator::failField('channels', 'channels 不可重复');
            }
            $channels[] = $channel;
        }
        $externalPlatform = InputValidator::optionalString($data, 'external_platform', 64, true, '') ?? '';
        $note = InputValidator::optionalString($data, 'note', 255, true, '') ?? '';

        if (in_array('third_party_gateway', $channels, true) && $externalPlatform === '') {
            InputValidator::failField('external_platform', 'external_platform 必填');
        }

        $task = Db::table('generation_task')->where('id', $generationTaskId)->find();
        if ($task === null) {
            throw new BusinessException(404, 40401, '生成任务不存在');
        }
        if ((string) $task['audit_status'] !== 'approved' || (string) $task['status'] !== 'succeeded') {
            throw new BusinessException(409, 40902, '生成内容未审核通过，不可分发');
        }

        $existing = Db::table('distribution_record')
            ->where('generation_task_id', $generationTaskId)
            ->whereIn('channel', $channels)
            ->select()
            ->toArray();
        if ($existing !== []) {
            throw new BusinessException(409, 40902, '该生成任务在所选渠道已存在分发记录');
        }

        // 先校验全部渠道配置，避免部分渠道落库后才报 42218
        foreach ($channels as $channel) {
            $this->adapter->assertDispatchable($channel, $externalPlatform);
        }

        $content = (string) ($task['result_text'] ?? '');
        $now = $this->now();
        $records = [];

        Db::startTrans();
        try {
            foreach ($channels as $channel) {
                $platform = $channel === 'third_party_gateway' ? $externalPlatform : '';
                $recordId = (int) Db::table('distribution_record')->insertGetId([
                    'generation_task_id' => $generationTaskId,
                    'channel'            => $channel,
                    'external_platform'  => $platform,
                    'external_id'        => '',
                    'external_url'       => '',
                    'status'             => 'pending',
                    'error_code'         => null,
                    'error_message'      => null,
                    'retry_count'        => 0,
                    'published_at'       => null,
                    'revoked_at'         => null,
                    'created_at'         => $now,
                    'updated_at'         => $now,
                ]);
                if ($recordId <= 0) {
                    throw new \RuntimeException('create distribution record failed');
                }
                $records[] = [
                    'id'                 => $recordId,
                    'generation_task_id' => $generationTaskId,
                    'channel'            => $channel,
                    'external_platform'  => $platform,
                ];
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40902, '该生成任务在所选渠道已存在分发记录');
            }
            throw new BusinessException(500, 50000, '创建分发记录失败');
        }

        $auditRecords = [];
        foreach ($records as $record) {
            $dispatchResult = [
                'status'        => 'failed',
                'external_id'   => null,
                'external_url'  => null,
                'error_code'    => '50003',
                'error_message' => '渠道分发失败',
            ];
            try {
                $dispatchResult = $this->adapter->dispatch($record, $content);
            } catch (\Throwable $e) {
                $dispatchResult['error_message'] = $this->sanitizeMessage($e->getMessage());
            }
            $finishedAt = $this->now();
            $status = $dispatchResult['status'] === 'published' ? 'published' : 'failed';
            Db::table('distribution_record')->where('id', $record['id'])->update([
                'status'         => $status,
                'external_id'    => $dispatchResult['external_id'] === null ? '' : (string) $dispatchResult['external_id'],
                'external_url'   => $dispatchResult['external_url'] === null ? '' : (string) $dispatchResult['external_url'],
                'error_code'     => $dispatchResult['error_code'],
                'error_message'  => $dispatchResult['error_message'] === null
                    ? null
                    : $this->sanitizeMessage((string) $dispatchResult['error_message']),
                'published_at'   => $status === 'published' ? $finishedAt : null,
                'updated_at'     => $finishedAt,
            ]);
            $auditRecords[] = [
                'id'                => $record['id'],
                'channel'           => $record['channel'],
                'external_platform' => $record['external_platform'],
                'status'            => $status,
                'external_id'       => $dispatchResult['external_id'],
                'error_code'        => $dispatchResult['error_code'],
            ];
        }

        (new AuditService())->write(
            $this->adminIdOf($context),
            'content_distribution.dispatch',
            'generation_task',
            (string) $generationTaskId,
            null,
            [
                'generation_task_id' => $generationTaskId,
                'records'            => $auditRecords,
                'note'               => $note,
            ]
        );

        $firstId = $records[0]['id'];

        return $this->formatRecord($this->findOrFail($firstId));
    }

    /**
     * GET /content/distributions
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function listRecords(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $this->assertPermission($context, 'content.distributions.view');
        $this->assertDataScope($context);
        $sortMap = [
            'id'           => 'id',
            'created_at'   => 'created_at',
            'published_at' => 'published_at',
            'revoked_at'   => 'revoked_at',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('distribution_record');
        if (array_key_exists('generation_task_id', $filters)
            && $filters['generation_task_id'] !== null
            && $filters['generation_task_id'] !== ''
        ) {
            $query->where('generation_task_id', InputValidator::intValue('generation_task_id', $filters['generation_task_id'], 1));
        }
        $channel = $filters['channel'] ?? '';
        if ($channel !== null && $channel !== '') {
            $query->where('channel', InputValidator::enumValue('channel', $channel, self::CHANNEL_ENUM));
        }
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->order('id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->formatRecord($row);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * GET /content/distributions/{distribution_id}
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function detail(int $distributionId, array $context): array
    {
        $this->assertPermission($context, 'content.distributions.view');
        $this->assertDataScope($context);

        return $this->formatRecord($this->findOrFail($distributionId));
    }

    /**
     * POST /content/distributions/{distribution_id}/revoke
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function revoke(int $distributionId, array $context): array
    {
        $this->assertPermission($context, 'content.distributions.manage');
        $this->assertDataScope($context);
        $row = $this->findOrFail($distributionId);
        if ((string) $row['status'] !== 'published') {
            throw new BusinessException(409, 40902, '仅已发布的分发记录可撤回');
        }

        $result = ['success' => false, 'error_code' => null, 'error_message' => '渠道撤回失败'];
        try {
            $result = $this->adapter->revoke($row);
        } catch (\Throwable $e) {
            $result = [
                'success'       => false,
                'error_code'    => '50003',
                'error_message' => $this->sanitizeMessage($e->getMessage()),
            ];
        }
        $now = $this->now();
        if ($result['success']) {
            Db::table('distribution_record')->where('id', $distributionId)->update([
                'status'        => 'revoked',
                'revoked_at'    => $now,
                'error_code'    => null,
                'error_message' => null,
                'updated_at'    => $now,
            ]);
        } else {
            Db::table('distribution_record')->where('id', $distributionId)->update([
                'status'        => 'published',
                'error_code'    => $result['error_code'],
                'error_message' => $this->sanitizeMessage((string) ($result['error_message'] ?? '渠道撤回失败')),
                'updated_at'    => $now,
            ]);
        }

        $after = $this->findOrFail($distributionId);
        (new AuditService())->write(
            $this->adminIdOf($context),
            'content_distribution.revoke',
            'distribution_record',
            (string) $distributionId,
            $this->auditPayload($row),
            array_merge($this->auditPayload($after), [
                'revoke_success' => $result['success'],
            ])
        );

        return $this->formatRecord($after);
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $distributionId): array
    {
        $row = Db::table('distribution_record')->where('id', $distributionId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '分发记录不存在');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatRecord(array $row): array
    {
        $externalPlatform = $row['external_platform'] ?? null;
        $externalId = $row['external_id'] ?? null;
        $externalUrl = $row['external_url'] ?? null;
        $errorCode = $row['error_code'] ?? null;
        $errorMessage = $row['error_message'] ?? null;

        return [
            'id'                 => (int) $row['id'],
            'generation_task_id' => (int) $row['generation_task_id'],
            'channel'            => (string) $row['channel'],
            'external_platform'  => ($externalPlatform === null || $externalPlatform === '') ? '' : (string) $externalPlatform,
            'external_id'        => ($externalId === null || $externalId === '') ? '' : (string) $externalId,
            'external_url'       => ($externalUrl === null || $externalUrl === '') ? '' : (string) $externalUrl,
            'status'             => (string) $row['status'],
            'error_code'         => ($errorCode === null || $errorCode === '') ? null : (string) $errorCode,
            'error_message'      => ($errorMessage === null || $errorMessage === '') ? null : (string) $errorMessage,
            'retry_count'        => (int) ($row['retry_count'] ?? 0),
            'published_at'       => $this->formatTime($row['published_at'] ?? null),
            'revoked_at'         => $this->formatTime($row['revoked_at'] ?? null),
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
            'id'                 => (int) $row['id'],
            'generation_task_id' => (int) $row['generation_task_id'],
            'channel'            => (string) $row['channel'],
            'external_platform'  => (string) ($row['external_platform'] ?? ''),
            'external_id'        => $row['external_id'] ?? null,
            'status'             => (string) $row['status'],
            'error_code'         => $row['error_code'] ?? null,
        ];
    }
}
