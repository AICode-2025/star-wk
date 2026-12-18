<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\LinkWhitelist;
use app\support\TimeFormat;
use think\facade\Db;

class PublishService
{
    private LinkWhitelist $linkWhitelist;

    public function __construct(?LinkWhitelist $linkWhitelist = null)
    {
        $this->linkWhitelist = $linkWhitelist ?? LinkWhitelist::fromSetting();
    }

    public const CHANNEL_ENUM = ['h5', 'mp-weixin', 'app', 'web'];
    public const PLATFORM_ENUM = ['h5', 'mp-weixin', 'android', 'ios', 'harmony', 'web'];
    public const TASK_STATUS_ENUM = ['pending', 'running', 'success', 'failed'];
    public const MAX_RETRY = 3;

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

    public function publish(
        int $resourceId,
        array $data,
        array $context,
        string $triggerType = 'publish'
    ): array
    {
        $resourceService = new ResourceService($this->linkWhitelist);
        $resource = $resourceService->get($resourceId, $context);
        $actorId = (int) ($context['admin']['admin_id'] ?? 0);

        if (!array_key_exists('channels', $data) || !is_array($data['channels'])) {
            InputValidator::failField('channels', 'channels 必填且为数组');
        }
        if ($data['channels'] === []) {
            InputValidator::failField('channels', 'channels 至少选择 1 个发布端');
        }
        $channels = [];
        foreach ($data['channels'] as $item) {
            $channels[] = InputValidator::enumValue('channels', $item, self::CHANNEL_ENUM);
        }
        if (count($channels) !== count(array_unique($channels))) {
            InputValidator::failField('channels', 'channels 不能重复');
        }
        $channels = array_values(array_unique($channels));

        $platforms = null;
        if (array_key_exists('platforms', $data) && $data['platforms'] !== null) {
            if (!is_array($data['platforms'])) {
                InputValidator::failField('platforms', 'platforms 必须为数组');
            }
            $platforms = [];
            foreach ($data['platforms'] as $item) {
                $platforms[] = InputValidator::enumValue('platforms', $item, self::PLATFORM_ENUM);
            }
            if (count($platforms) !== count(array_unique($platforms))) {
                InputValidator::failField('platforms', 'platforms 不能重复');
            }
            $platforms = array_values(array_unique($platforms));

            if ($platforms === []) {
                InputValidator::failField('platforms', 'platforms 不能为空数组');
            }
            $allowedUnion = [];
            foreach ($channels as $channel) {
                $allowedUnion = array_merge($allowedUnion, self::CHANNEL_PLATFORMS[$channel]);
            }
            foreach ($platforms as $platform) {
                if (!in_array($platform, $allowedUnion, true)) {
                    InputValidator::failField('platforms', 'platforms 与 channels 不一致', 40002);
                }
            }
        }

        $pairs = [];
        if ($platforms === null) {
            foreach ($channels as $channel) {
                $pairs[] = [$channel, self::CHANNEL_DEFAULT_PLATFORM[$channel]];
            }
        } else {
            foreach ($channels as $channel) {
                $matched = array_values(array_intersect($platforms, self::CHANNEL_PLATFORMS[$channel]));
                if ($matched === []) {
                    InputValidator::failField('platforms', 'platforms 与 channels 不一致', 40002);
                }
                foreach ($matched as $platform) {
                    $pairs[] = [$channel, $platform];
                }
            }
        }

        if ((string) $resource['storage_kind'] === 'link_only' && in_array('mp-weixin', $channels, true)) {
            InputValidator::failField('channels', 'link_only 资源不可发布到小程序', 40002);
        }
        if (!in_array((string) $resource['status'], ['draft', 'published', 'offline'], true)) {
            throw new BusinessException(409, 40902, '当前资源状态不允许发布');
        }
        if ((string) $resource['storage_kind'] === 'link_only') {
            $resourceExtra = isset($resource['extra']) && is_array($resource['extra']) ? $resource['extra'] : null;
            $this->linkWhitelist->assertExtraAllowed($resourceExtra);
        }

        // 发布前同步合规检查（mp-weixin）：hard 不可放行；warn 需超管 compliance.override + 理由
        $overrideReason = $this->parseComplianceOverride($data);
        $blockedChannels = [];
        $publishChannels = $channels;
        $publishPairs = $pairs;
        if (in_array('mp-weixin', $channels, true)) {
            $check = (new ComplianceService())->checkForPublish('resource', $resourceId, $triggerType, $context, $overrideReason);
            if ($check['blocked']) {
                $errorCode = (int) $check['error_code'];
                $blockData = $check['block_data'];
                $blockedChannels[] = [
                    'channel'    => 'mp-weixin',
                    'error_code' => $errorCode,
                    'scan_id'    => (int) $check['scan']['scan_id'],
                    'result'     => (string) $blockData['result'],
                    'reason'     => (string) ($blockData['reason'] ?? ''),
                    'hits'       => $check['hits'],
                ];
                $publishChannels = array_values(array_filter($channels, static fn ($c) => $c !== 'mp-weixin'));
                if ($publishChannels === []) {
                    throw new BusinessException(
                        422,
                        $errorCode,
                        $errorCode === ComplianceService::ERROR_CODE_HARD
                            ? '小程序审核合规硬拦截，不可放行'
                            : '小程序审核合规灰区命中，需具备放行权限的超管带理由放行',
                        ['compliance' => $blockData]
                    );
                }
                $publishPairs = array_values(array_filter($pairs, static fn ($pair) => $pair[0] !== 'mp-weixin'));
            }
        }

        $before = [
            'resource_id' => $resourceId,
            'status'      => $resource['status'],
            'extra'       => $resource['extra'],
        ];
        $extra = is_array($resource['extra']) ? $resource['extra'] : [];
        $existingChannels = isset($extra['channels']) && is_array($extra['channels']) ? $extra['channels'] : [];
        $extra['channels'] = array_values(array_unique(array_merge($existingChannels, $publishChannels)));

        $now = date('Y-m-d H:i:s');
        $taskIds = [];
        Db::startTrans();
        try {
            Db::table('resource')->where('resource_id', $resourceId)->update([
                'status'     => 'published',
                'extra'      => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => $now,
            ]);

            foreach ($publishPairs as [$channel, $platform]) {
                $channelRow = Db::table('resource_channel')
                    ->where('resource_id', $resourceId)
                    ->where('channel', $channel)
                    ->where('platform', $platform)
                    ->find();
                if ($channelRow === null) {
                    Db::table('resource_channel')->insert([
                        'resource_id' => $resourceId,
                        'channel'     => $channel,
                        'platform'    => $platform,
                        'is_visible'  => 1,
                        'sort'        => 0,
                        'created_at'  => $now,
                        'updated_at'  => $now,
                    ]);
                } else {
                    Db::table('resource_channel')
                        ->where('channel_id', (int) $channelRow['channel_id'])
                        ->update(['is_visible' => 1, 'updated_at' => $now]);
                }

                $task = Db::table('publish_task')
                    ->where('resource_id', $resourceId)
                    ->where('channel', $channel)
                    ->where('platform', $platform)
                    ->find();
                if ($task === null) {
                    $taskId = (int) Db::table('publish_task')->insertGetId([
                        'resource_id'   => $resourceId,
                        'channel'       => $channel,
                        'platform'      => $platform,
                        'status'        => 'pending',
                        'retry_count'   => 0,
                        'error_message' => '',
                        'created_at'    => $now,
                        'updated_at'    => $now,
                    ]);
                    if ($taskId <= 0) {
                        throw new \RuntimeException('create publish task failed');
                    }
                    $taskIds[] = $taskId;
                } else {
                    $taskIds[] = (int) $task['task_id'];
                }
            }

            // 勾选 web 时同事务自动生成/刷新 content_seo 并写 web_publish_event；
            // web 渠道不受小程序合规拦截影响。
            if (in_array('web', $publishChannels, true)) {
                $seoResult = (new SeoService())->sync('resource', $resourceId, [
                    'seo_override_present' => false,
                    'content_changed'      => true,
                    'actor_id'             => $actorId,
                ]);
                (new WebPublishEventService())->record(
                    'resource',
                    'resource',
                    $resourceId,
                    'publish',
                    [
                        'slug'            => (string) ($seoResult['row']['slug'] ?? ''),
                        'content_version' => (string) $resource['version'],
                        'payload'         => [
                            'reason'        => 'resource.publish',
                            'channels'      => $publishChannels,
                            'published_at'  => $now,
                        ],
                    ]
                );
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $taskIds = array_values(array_unique($taskIds));
        sort($taskIds);
        $taskRows = $taskIds === [] ? [] : Db::table('publish_task')
            ->whereIn('task_id', $taskIds)
            ->order('task_id', 'asc')
            ->select()
            ->toArray();
        $tasks = array_map([$this, 'formatTask'], $taskRows);

        $afterResource = $resourceService->get($resourceId, $context);
        $after = [
            'resource_id'      => $resourceId,
            'status'           => $afterResource['status'],
            'channels'         => $extra['channels'],
            'task_ids'         => $taskIds,
            'blocked_channels' => $blockedChannels,
        ];
        (new AuditService())->write($actorId, 'resource.publish', 'resource', (string) $resourceId, $before, $after);

        $result = [
            'resource'         => $afterResource,
            'tasks'            => $tasks,
            'blocked_channels' => $blockedChannels,
        ];

        return $result;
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

    public function listTasks(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $sortMap = [
            'task_id'    => 'task_id',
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

        $query = Db::table('publish_task');
        $resourceId = $filters['resource_id'] ?? null;
        if ($resourceId !== null && $resourceId !== '') {
            $query->where('resource_id', InputValidator::intValue('resource_id', $resourceId, 1));
        }
        foreach (['channel' => self::CHANNEL_ENUM, 'platform' => self::PLATFORM_ENUM, 'status' => self::TASK_STATUS_ENUM] as $field => $allowed) {
            $value = $filters[$field] ?? '';
            if ($value !== null && $value !== '') {
                $query->where($field, InputValidator::enumValue($field, $value, $allowed));
            }
        }

        $resourceService = new ResourceService();
        $scope = $context['data_scope'] ?? ($context['admin']['data_scope'] ?? 'self');
        if ($scope === 'self') {
            $adminId = (int) ($context['admin']['admin_id'] ?? 0);
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `resource_owner` ro WHERE ro.resource_id = `publish_task`.`resource_id` AND ro.created_by = ?)',
                [$adminId]
            );
        } elseif ($scope === 'category') {
            $allowedIds = $resourceService->allowedCategoryIds($context);
            if ($allowedIds === []) {
                return ['list' => [], 'total' => 0, 'page' => $page, 'page_size' => $pageSize];
            }
            $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `resource_category_rel` rcr WHERE rcr.resource_id = `publish_task`.`resource_id` AND rcr.category_id IN (' . $placeholders . '))',
                $allowedIds
            );
        } elseif ($scope !== 'all') {
            return ['list' => [], 'total' => 0, 'page' => $page, 'page_size' => $pageSize];
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => array_map([$this, 'formatTask'], $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function retryTask(int $taskId, array $context): array
    {
        $task = Db::table('publish_task')->where('task_id', $taskId)->find();
        if ($task === null) {
            throw new BusinessException(404, 40401, '发布任务不存在');
        }
        $resourceService = new ResourceService();
        $resourceRow = $resourceService->getRow((int) $task['resource_id']);
        $resourceService->assertAccess($resourceRow, $context);

        if ((string) $task['status'] !== 'failed') {
            throw new BusinessException(409, 40902, '仅 failed 状态任务可重试');
        }
        if ((int) $task['retry_count'] >= self::MAX_RETRY) {
            throw new BusinessException(409, 40902, '已达到重试上限');
        }

        $before = $this->formatTask($task);
        $now = date('Y-m-d H:i:s');
        $newRetryCount = (int) $task['retry_count'] + 1;
        Db::table('publish_task')->where('task_id', $taskId)->update([
            'status'       => 'pending',
            'retry_count'  => $newRetryCount,
            'updated_at'   => $now,
        ]);
        $updatedRow = Db::table('publish_task')->where('task_id', $taskId)->find();
        if ($updatedRow === null) {
            throw new BusinessException(404, 40401, '发布任务不存在');
        }
        $after = $this->formatTask($updatedRow);
        $actorId = (int) ($context['admin']['admin_id'] ?? 0);
        (new AuditService())->write($actorId, 'resource.publish_retry', 'publish_task', (string) $taskId, $before, $after);

        return $after;
    }

    private function formatTask(array $row): array
    {
        return [
            'task_id'       => (int) $row['task_id'],
            'resource_id'   => (int) $row['resource_id'],
            'channel'       => (string) $row['channel'],
            'platform'      => (string) $row['platform'],
            'status'        => (string) $row['status'],
            'retry_count'   => (int) $row['retry_count'],
            'error_message' => (string) ($row['error_message'] ?? ''),
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }
}
