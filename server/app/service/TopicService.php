<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\storage\StorageFactory;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 管理端专题合集服务（contracts/admin.yaml，/topics 系列 5 path / 7 op）。
 * - 专题与合集同表 topic（kind 区分），关联内容存 topic_item，全量替换并同步 item_count；
 * - 发布直接生效；发布/下线需 confirm=true 二次确认，expected_version 为 updated_at 秒级时间戳；
 * - 写审计 topic.create/update/items_update/publish/offline（对象 topic）；
 * - 首版免费聚合，不处理付费/订单/权益。
 */
class TopicService
{
    public const KIND_ENUM = ['topic', 'collection'];
    public const STATUS_ENUM = ['draft', 'published', 'offline'];
    public const CONTENT_TYPE_ENUM = ['resource', 'article', 'weekly'];
    public const SORT_FIELDS = ['topic_id', 'sort', 'updated_at', 'published_at'];
    public const MAX_ITEMS = 200;

    private const LIST_FIELDS = [
        'topic_id', 'kind', 'title', 'subtitle', 'summary', 'cover_key', 'status',
        'mp_visible', 'sort', 'item_count', 'published_at', 'created_at', 'updated_at',
    ];

    public function adminList(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir
    ): array {
        if (!in_array($sortField, self::SORT_FIELDS, true)) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('topic');

        $keyword = $this->normalizeKeyword($filters['keyword'] ?? null);
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $query->where(function ($q) use ($like) {
                $q->where('title', 'like', $like)
                    ->whereOr('subtitle', 'like', $like)
                    ->whereOr('summary', 'like', $like);
            });
        }

        $kind = $this->parseEnumFilter($filters['kind'] ?? null, 'kind', self::KIND_ENUM);
        if ($kind !== null) {
            $query->where('kind', $kind);
        }

        $status = $this->parseEnumFilter($filters['status'] ?? null, 'status', self::STATUS_ENUM);
        if ($status !== null) {
            $query->where('status', $status);
        }

        $mpVisible = ContentVisibilityService::parseBoolFilter($filters['mp_visible'] ?? null, 'mp_visible');
        if ($mpVisible !== null) {
            $query->where('mp_visible', $mpVisible ? 1 : 0);
        }

        $total = (int) $query->count();
        $rows = $query->field(self::LIST_FIELDS)
            ->order($sortField, $sortDir)
            ->order('topic_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->formatListItem($row);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function adminDetail(int $topicId): array
    {
        return $this->formatDetail($this->findRowOrFail($topicId));
    }

    public function create(array $data, array $context): array
    {
        $kind = InputValidator::optionalEnum($data, 'kind', self::KIND_ENUM, 'topic') ?? 'topic';
        $title = InputValidator::requireString($data, 'title', 120);
        $subtitle = $this->nullableTextField($data, 'subtitle', 200);
        $summary = $this->nullableTextField($data, 'summary', 500);
        $description = $this->nullableDescriptionField($data);
        $coverKey = $this->validatedCoverKey($data);
        $mpVisible = $this->boolField($data, 'mp_visible', true);
        $sort = $this->intField($data, 'sort', 0);

        $actorId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        $insert = [
            'kind'         => $kind,
            'title'        => $title,
            'subtitle'     => $subtitle,
            'summary'      => $summary,
            'description'  => $description,
            'cover_key'    => $coverKey,
            'status'       => 'draft',
            'mp_visible'   => $mpVisible ? 1 : 0,
            'sort'         => $sort,
            'item_count'   => 0,
            'published_at' => null,
            'created_by'   => $actorId,
            'created_at'   => $now,
            'updated_at'   => $now,
        ];
        $topicId = (int) Db::table('topic')->insertGetId($insert);
        if ($topicId <= 0) {
            throw new \RuntimeException('create topic failed');
        }

        $row = $this->findRowOrFail($topicId);
        $this->writeAudit($actorId, 'topic.create', $topicId, null, $row);

        return $this->formatDetail($row);
    }

    public function update(int $topicId, array $data, array $context): array
    {
        $row = $this->findRowOrFail($topicId);

        foreach (['status', 'published_at', 'item_count', 'created_by'] as $forbidden) {
            if (array_key_exists($forbidden, $data)) {
                InputValidator::failField($forbidden, "{$forbidden} 不可更新");
            }
        }

        $updates = [];
        if (array_key_exists('kind', $data)) {
            $updates['kind'] = InputValidator::enumValue('kind', $data['kind'], self::KIND_ENUM);
        }
        if (array_key_exists('title', $data)) {
            $updates['title'] = InputValidator::requireString($data, 'title', 120);
        }
        if (array_key_exists('subtitle', $data)) {
            $updates['subtitle'] = $this->nullableTextField($data, 'subtitle', 200);
        }
        if (array_key_exists('summary', $data)) {
            $updates['summary'] = $this->nullableTextField($data, 'summary', 500);
        }
        if (array_key_exists('description', $data)) {
            $updates['description'] = $this->nullableDescriptionField($data);
        }
        if (array_key_exists('cover_key', $data)) {
            $updates['cover_key'] = $this->validatedCoverKey($data);
        }
        if (array_key_exists('mp_visible', $data)) {
            $updates['mp_visible'] = InputValidator::boolValue('mp_visible', $data['mp_visible']) ? 1 : 0;
        }
        if (array_key_exists('sort', $data)) {
            $updates['sort'] = InputValidator::intValue('sort', $data['sort']);
        }

        if ($updates === []) {
            throw new BusinessException(422, 40001, '至少提供一个可更新字段');
        }

        $updates['updated_at'] = date('Y-m-d H:i:s');
        Db::table('topic')->where('topic_id', $topicId)->update($updates);

        $after = $this->findRowOrFail($topicId);
        $this->writeAudit($this->adminIdOf($context), 'topic.update', $topicId, $row, $after);

        return $this->formatDetail($after);
    }

    public function replaceItems(int $topicId, array $data, array $context): array
    {
        $this->findRowOrFail($topicId);

        if (!array_key_exists('items', $data) || !is_array($data['items']) || !array_is_list($data['items'])) {
            InputValidator::failField('items', 'items 必须为数组');
        }
        $rawItems = $data['items'];
        if (count($rawItems) > self::MAX_ITEMS) {
            InputValidator::failField('items', 'items 不能超过 ' . self::MAX_ITEMS . ' 条');
        }

        $normalized = [];
        $seen = [];
        foreach ($rawItems as $raw) {
            if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
                InputValidator::failField('items', 'items 元素必须为对象');
            }
            if (!array_key_exists('content_type', $raw) || $raw['content_type'] === null || $raw['content_type'] === '') {
                InputValidator::failField('items', 'content_type 必填');
            }
            if (!is_string($raw['content_type']) || !in_array($raw['content_type'], self::CONTENT_TYPE_ENUM, true)) {
                InputValidator::failField('items', 'content_type 枚举值非法', 40002);
            }
            if (!array_key_exists('content_id', $raw) || $raw['content_id'] === null || $raw['content_id'] === '') {
                InputValidator::failField('items', 'content_id 必填');
            }
            $contentId = InputValidator::intValue('items', $raw['content_id'], 1);
            $sort = 0;
            if (array_key_exists('sort', $raw) && $raw['sort'] !== null) {
                $sort = InputValidator::intValue('items', $raw['sort']);
            }

            $contentType = $raw['content_type'];
            $key = $contentType . ':' . $contentId;
            if (isset($seen[$key])) {
                InputValidator::failField('items', '关联内容重复');
            }
            $seen[$key] = true;

            $normalized[] = [
                'content_type' => $contentType,
                'content_id'   => $contentId,
                'sort'         => $sort,
            ];
        }

        $this->assertTargetsExist($normalized);

        $beforeItems = $this->loadItemSummaries($topicId);
        $actorId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            Db::table('topic_item')->where('topic_id', $topicId)->delete();
            foreach ($normalized as $item) {
                Db::table('topic_item')->insert([
                    'topic_id'     => $topicId,
                    'content_type' => $item['content_type'],
                    'content_id'   => $item['content_id'],
                    'sort'         => $item['sort'],
                    'created_at'   => $now,
                ]);
            }
            Db::table('topic')->where('topic_id', $topicId)->update([
                'item_count' => count($normalized),
                'updated_at' => $now,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($this->isDuplicateKey($e)) {
                InputValidator::failField('items', '关联内容重复');
            }
            throw $e;
        }

        $afterRow = $this->findRowOrFail($topicId);
        $afterItems = $this->loadItemSummaries($topicId);
        (new AuditService())->write(
            $actorId,
            'topic.items_update',
            'topic',
            (string) $topicId,
            ['items' => $beforeItems],
            ['items' => $afterItems, 'item_count' => count($normalized)]
        );

        return $this->formatDetail($afterRow);
    }

    public function publish(int $topicId, array $context, array $data = []): array
    {
        $row = $this->findRowOrFail($topicId);
        [$expectedVersion, $reason] = $this->parseConfirmAndVersion($data);
        $this->assertExpectedVersion($row, $expectedVersion);

        $status = (string) $row['status'];
        if (!in_array($status, self::STATUS_ENUM, true)) {
            throw new BusinessException(409, 40902, '当前状态不允许发布');
        }
        $this->assertPublishable($row, $topicId);

        $now = date('Y-m-d H:i:s');
        $updates = [
            'status'     => 'published',
            'updated_at' => $now,
        ];
        if ($status !== 'published') {
            $updates['published_at'] = $now;
        }
        Db::table('topic')->where('topic_id', $topicId)->update($updates);

        $after = $this->findRowOrFail($topicId);
        $this->writeAudit(
            $this->adminIdOf($context),
            'topic.publish',
            $topicId,
            $row,
            $after,
            $reason !== '' ? ['reason' => $reason] : []
        );

        return $this->formatDetail($after);
    }

    public function offline(int $topicId, array $context, array $data = []): array
    {
        $row = $this->findRowOrFail($topicId);
        [$expectedVersion, $reason] = $this->parseConfirmAndVersion($data);
        $this->assertExpectedVersion($row, $expectedVersion);

        if ((string) $row['status'] !== 'published') {
            throw new BusinessException(409, 40902, '仅已发布专题允许下线');
        }

        $now = date('Y-m-d H:i:s');
        Db::table('topic')->where('topic_id', $topicId)->update([
            'status'     => 'offline',
            'updated_at' => $now,
        ]);

        $after = $this->findRowOrFail($topicId);
        $this->writeAudit(
            $this->adminIdOf($context),
            'topic.offline',
            $topicId,
            $row,
            $after,
            $reason !== '' ? ['reason' => $reason] : []
        );

        return $this->formatDetail($after);
    }

    /**
     * C 端专题合集列表（openapi.yaml，GET /api/topics；仅 published，公开字段）。
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $viewer
     * @return array<string, mixed>
     */
    public function publicList(array $filters, int $page, int $pageSize, array $viewer, ?string $channel = null): array
    {
        $channel = ContentVisibilityService::parseChannelQuery($channel);
        $kind = $this->parseEnumFilter($filters['kind'] ?? null, 'kind', self::KIND_ENUM);

        $query = Db::table('topic')->where('status', 'published');
        if ($kind !== null) {
            $query->where('kind', $kind);
        }
        if ($channel === 'mp') {
            $query->where('mp_visible', 1);
        }

        $total = (int) $query->count();
        $rows = $query->field(self::LIST_FIELDS)
            ->order('sort', 'desc')
            ->order('topic_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $topicIds = array_map(fn (array $row): int => (int) $row['topic_id'], $rows);
        $counts = $this->visibleItemCounts($topicIds, $viewer, $channel);
        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->formatPublicTopic($row, $counts[(int) $row['topic_id']] ?? 0);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * C 端专题合集详情（GET /api/topics/{topic_id}；未发布/下线/mp 不可见/不存在 404/40401）。
     *
     * @param array<string, mixed> $viewer
     * @return array<string, mixed>
     */
    public function publicDetail(int $topicId, array $viewer, ?string $channel = null): array
    {
        $channel = ContentVisibilityService::parseChannelQuery($channel);
        $row = $this->findPublicTopicOrFail($topicId, $channel);
        $counts = $this->visibleItemCounts([$topicId], $viewer, $channel);
        $item = $this->formatPublicTopic($row, $counts[$topicId] ?? 0);
        $item['description'] = $this->nullableString($row['description'] ?? null);

        return $item;
    }

    /**
     * C 端专题关联内容列表（GET /api/topics/{topic_id}/items；仅返回当前端可见且已发布内容）。
     *
     * @param array<string, mixed> $viewer
     * @return array<string, mixed>
     */
    public function publicItems(int $topicId, array $viewer, ?string $channel, int $page, int $pageSize): array
    {
        $channel = ContentVisibilityService::parseChannelQuery($channel);
        $this->findPublicTopicOrFail($topicId, $channel);

        $itemRows = Db::table('topic_item')
            ->where('topic_id', $topicId)
            ->order('sort', 'asc')
            ->order('item_id', 'asc')
            ->select()
            ->toArray();
        $targets = $this->loadVisibleTargets($itemRows, $viewer, $channel);

        $items = [];
        foreach ($itemRows as $row) {
            $contentType = (string) $row['content_type'];
            $contentId = (int) $row['content_id'];
            if (!$this->isTargetVisible($contentType, $contentId, $targets)) {
                continue;
            }
            $resource = null;
            $article = null;
            if ($contentType === 'resource') {
                $resource = $targets['resources'][$contentId] ?? null;
            } elseif ($contentType === 'article') {
                $article = $targets['articles'][$contentId] ?? null;
            } elseif ($contentType === 'weekly') {
                $article = $targets['weeklies'][$contentId] ?? null;
            }
            $items[] = [
                'content_type' => $contentType,
                'content_id'   => $contentId,
                'sort'         => (int) $row['sort'],
                'resource'     => $resource,
                'article'      => $article,
            ];
        }

        $total = count($items);
        $offset = max(0, ($page - 1) * $pageSize);

        return [
            'list'      => array_values(array_slice($items, $offset, $pageSize)),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function findPublicTopicOrFail(int $topicId, ?string $channel): array
    {
        $query = Db::table('topic')->where('topic_id', $topicId)->where('status', 'published');
        if ($channel === 'mp') {
            $query->where('mp_visible', 1);
        }
        $row = $query->find();
        if (!is_array($row)) {
            throw new BusinessException(404, 40401, '专题不存在');
        }

        return $row;
    }

    /**
     * @param int[] $topicIds
     * @param array<string, mixed> $viewer
     * @return array<int, int>
     */
    private function visibleItemCounts(array $topicIds, array $viewer, ?string $channel): array
    {
        if ($topicIds === []) {
            return [];
        }
        $itemRows = Db::table('topic_item')
            ->whereIn('topic_id', $topicIds)
            ->field('topic_id,content_type,content_id')
            ->select()
            ->toArray();
        $targets = $this->loadVisibleTargets($itemRows, $viewer, $channel);
        $counts = [];
        foreach ($itemRows as $row) {
            $topicId = (int) $row['topic_id'];
            if (!isset($counts[$topicId])) {
                $counts[$topicId] = 0;
            }
            if ($this->isTargetVisible((string) $row['content_type'], (int) $row['content_id'], $targets)) {
                $counts[$topicId]++;
            }
        }

        return $counts;
    }

    /**
     * 批量加载当前端可见的目标内容摘要（资源 ResourceListItem / 资讯·周报 ArticleListItem）。
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $viewer
     * @return array{resources: array<int, array<string, mixed>>, articles: array<int, array<string, mixed>>, weeklies: array<int, array<string, mixed>>}
     */
    private function loadVisibleTargets(array $items, array $viewer, ?string $channel): array
    {
        $resourceIds = [];
        $articleIds = [];
        $weeklyIds = [];
        foreach ($items as $item) {
            $type = (string) ($item['content_type'] ?? '');
            $id = (int) ($item['content_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            if ($type === 'resource') {
                $resourceIds[] = $id;
            } elseif ($type === 'article') {
                $articleIds[] = $id;
            } elseif ($type === 'weekly') {
                $weeklyIds[] = $id;
            }
        }

        $viewerWithChannel = $viewer;
        $viewerWithChannel['query_channel'] = $channel;
        $resources = $resourceIds !== []
            ? (new PublicResourceService())->publicItemsByIds($resourceIds, $viewerWithChannel)
            : [];
        $articleChannel = ($channel === 'mp' || ($viewer['channel'] ?? '') === 'mp-weixin') ? 'mp' : null;
        $articles = $articleIds !== []
            ? (new ArticleService())->publicItemsByIds($articleIds, 'article', $articleChannel)
            : [];
        $weeklies = $weeklyIds !== []
            ? (new ArticleService())->publicItemsByIds($weeklyIds, 'weekly', $articleChannel)
            : [];

        return [
            'resources' => $resources,
            'articles'  => $articles,
            'weeklies'  => $weeklies,
        ];
    }

    /**
     * @param array{resources: array<int, array<string, mixed>>, articles: array<int, array<string, mixed>>, weeklies: array<int, array<string, mixed>>} $targets
     */
    private function isTargetVisible(string $contentType, int $contentId, array $targets): bool
    {
        return match ($contentType) {
            'resource' => isset($targets['resources'][$contentId]),
            'article'  => isset($targets['articles'][$contentId]),
            'weekly'   => isset($targets['weeklies'][$contentId]),
            default    => false,
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatPublicTopic(array $row, int $itemCount): array
    {
        $coverKey = $this->nullableString($row['cover_key'] ?? null);

        return [
            'topic_id'     => (int) $row['topic_id'],
            'kind'         => (string) $row['kind'],
            'title'        => (string) $row['title'],
            'subtitle'     => $this->nullableString($row['subtitle'] ?? null),
            'summary'      => $this->nullableString($row['summary'] ?? null),
            'cover_url'    => $this->signCoverUrl($coverKey),
            'item_count'   => $itemCount,
            'published_at' => $this->nullableTime($row['published_at'] ?? null),
        ];
    }

    private function findRowOrFail(int $topicId): array
    {
        $row = Db::table('topic')->where('topic_id', $topicId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '专题不存在');
        }

        return $row;
    }

    /**
     * @return array{0: ?int, 1: string}
     */
    private function parseConfirmAndVersion(array $data): array
    {
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }

        $expectedVersion = null;
        if (array_key_exists('expected_version', $data) && $data['expected_version'] !== null) {
            $expectedVersion = InputValidator::intValue('expected_version', $data['expected_version'], 1);
        }

        $reason = '';
        if (array_key_exists('reason', $data) && $data['reason'] !== null) {
            $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        }

        return [$expectedVersion, $reason];
    }

    private function assertExpectedVersion(array $row, ?int $expectedVersion): void
    {
        if ($expectedVersion === null) {
            return;
        }
        $raw = $row['updated_at'] ?? null;
        $current = is_string($raw) && trim($raw) !== '' ? strtotime($raw) : false;
        if ($current === false || $expectedVersion !== $current) {
            throw new BusinessException(409, 40902, '专题版本不一致，请刷新后重试');
        }
    }

    private function assertPublishable(array $row, int $topicId): void
    {
        if (trim((string) ($row['title'] ?? '')) === '') {
            InputValidator::failField('items', '发布前标题不能为空');
        }
        $itemCount = (int) Db::table('topic_item')->where('topic_id', $topicId)->count();
        if ($itemCount < 1) {
            InputValidator::failField('items', '发布前至少需要 1 条关联内容');
        }
    }

    /**
     * @param array<int, array{content_type: string, content_id: int, sort: int}> $items
     */
    private function assertTargetsExist(array $items): void
    {
        $resourceIds = [];
        $articleIds = [];
        foreach ($items as $item) {
            if ($item['content_type'] === 'resource') {
                $resourceIds[] = $item['content_id'];
            } else {
                $articleIds[] = $item['content_id'];
            }
        }

        $resourceMap = [];
        if ($resourceIds !== []) {
            $rows = Db::table('resource')
                ->whereIn('resource_id', array_values(array_unique($resourceIds)))
                ->field('resource_id,title,status')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $resourceMap[(int) $row['resource_id']] = $row;
            }
        }

        $articleMap = [];
        if ($articleIds !== []) {
            $rows = Db::table('article')
                ->whereIn('article_id', array_values(array_unique($articleIds)))
                ->field('article_id,type,title,status')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $articleMap[(int) $row['article_id']] = $row;
            }
        }

        foreach ($items as $item) {
            $contentId = $item['content_id'];
            if ($item['content_type'] === 'resource') {
                if (!isset($resourceMap[$contentId])) {
                    InputValidator::failField('items', '关联内容不存在或类型不匹配', 40002);
                }
                continue;
            }
            $expectedType = $item['content_type'] === 'weekly' ? 'weekly' : 'article';
            $article = $articleMap[$contentId] ?? null;
            if ($article === null || (string) $article['type'] !== $expectedType) {
                InputValidator::failField('items', '关联内容不存在或类型不匹配', 40002);
            }
        }
    }

    /**
     * @return array<int, array{item_id: int, content_type: string, content_id: int, sort: int}>
     */
    private function loadItemSummaries(int $topicId): array
    {
        $rows = Db::table('topic_item')
            ->where('topic_id', $topicId)
            ->order('sort', 'asc')
            ->order('item_id', 'asc')
            ->select()
            ->toArray();
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'item_id'      => (int) $row['item_id'],
                'content_type' => (string) $row['content_type'],
                'content_id'   => (int) $row['content_id'],
                'sort'         => (int) $row['sort'],
            ];
        }

        return $out;
    }

    private function formatListItem(array $row): array
    {
        $coverKey = $this->nullableString($row['cover_key'] ?? null);

        return [
            'topic_id'     => (int) $row['topic_id'],
            'kind'         => (string) $row['kind'],
            'title'        => (string) $row['title'],
            'subtitle'     => $this->nullableString($row['subtitle'] ?? null),
            'summary'      => $this->nullableString($row['summary'] ?? null),
            'cover_key'    => $coverKey,
            'cover_url'    => $this->signCoverUrl($coverKey),
            'status'       => (string) $row['status'],
            'mp_visible'   => (int) ($row['mp_visible'] ?? 1) === 1,
            'sort'         => (int) ($row['sort'] ?? 0),
            'item_count'   => (int) ($row['item_count'] ?? 0),
            'published_at' => $this->nullableTime($row['published_at'] ?? null),
            'created_at'   => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'   => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatDetail(array $row): array
    {
        $item = $this->formatListItem($row);
        $item['description'] = $this->nullableString($row['description'] ?? null);
        $item['created_by'] = (int) ($row['created_by'] ?? 0);
        $item['items'] = $this->loadItemsWithContent((int) $row['topic_id']);

        return $item;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadItemsWithContent(int $topicId): array
    {
        $itemRows = Db::table('topic_item')
            ->where('topic_id', $topicId)
            ->order('sort', 'asc')
            ->order('item_id', 'asc')
            ->select()
            ->toArray();
        if ($itemRows === []) {
            return [];
        }

        $resourceIds = [];
        $articleIds = [];
        foreach ($itemRows as $row) {
            if ((string) $row['content_type'] === 'resource') {
                $resourceIds[] = (int) $row['content_id'];
            } else {
                $articleIds[] = (int) $row['content_id'];
            }
        }

        $resourceMap = [];
        if ($resourceIds !== []) {
            $rows = Db::table('resource')
                ->whereIn('resource_id', array_values(array_unique($resourceIds)))
                ->field('resource_id,title,status')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $resourceMap[(int) $row['resource_id']] = $row;
            }
        }

        $articleMap = [];
        if ($articleIds !== []) {
            $rows = Db::table('article')
                ->whereIn('article_id', array_values(array_unique($articleIds)))
                ->field('article_id,type,title,status')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $articleMap[(int) $row['article_id']] = $row;
            }
        }

        $out = [];
        foreach ($itemRows as $row) {
            $contentType = (string) $row['content_type'];
            $contentId = (int) $row['content_id'];
            $exists = false;
            $title = null;
            $status = null;

            if ($contentType === 'resource') {
                $target = $resourceMap[$contentId] ?? null;
                if ($target !== null) {
                    $exists = true;
                    $title = $this->nullableString($target['title'] ?? null);
                    $status = $this->mapContentStatus($target['status'] ?? null);
                }
            } else {
                $expectedType = $contentType === 'weekly' ? 'weekly' : 'article';
                $target = $articleMap[$contentId] ?? null;
                if ($target !== null && (string) $target['type'] === $expectedType) {
                    $exists = true;
                    $title = $this->nullableString($target['title'] ?? null);
                    $status = $this->mapContentStatus($target['status'] ?? null);
                }
            }

            $out[] = [
                'item_id'        => (int) $row['item_id'],
                'content_type'   => $contentType,
                'content_id'     => $contentId,
                'sort'           => (int) $row['sort'],
                'content_title'  => $title,
                'content_status' => $status,
                'content_exists' => $exists,
                'created_at'     => TimeFormat::rfc3339((string) $row['created_at']),
            ];
        }

        return $out;
    }

    private function mapContentStatus(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $status = (string) $value;
        if (in_array($status, ['draft', 'published', 'offline'], true)) {
            return $status;
        }

        // TopicItem.content_status 契约枚举仅 draft/published/offline；资源 takedown 等状态归入 offline
        return 'offline';
    }

    private function normalizeKeyword(mixed $raw): string
    {
        if ($raw === null) {
            return '';
        }
        if (!is_string($raw)) {
            InputValidator::failField('keyword', 'keyword 必须为字符串');
        }
        $keyword = trim($raw);
        if ($keyword === '') {
            return '';
        }
        if (mb_strlen($keyword) > 50) {
            InputValidator::failField('keyword', 'keyword 长度不能超过 50');
        }

        return $keyword;
    }

    /**
     * @param string[] $allowed
     */
    private function parseEnumFilter(mixed $raw, string $field, array $allowed): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return null;
            }
        }

        return InputValidator::enumValue($field, $raw, $allowed);
    }

    private function nullableTextField(array $data, string $field, int $maxLen): ?string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return null;
        }
        if (!is_string($data[$field])) {
            InputValidator::failField($field, "{$field} 必须为字符串");
        }
        $value = trim($data[$field]);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $maxLen) {
            InputValidator::failField($field, "{$field} 长度不能超过 {$maxLen}");
        }

        return $value;
    }

    private function nullableDescriptionField(array $data): ?string
    {
        $value = $this->nullableTextField($data, 'description', 20000);
        if ($value !== null && preg_match('/<[a-zA-Z\/!][^>]*>/', $value) === 1) {
            InputValidator::failField('description', 'description 仅支持纯文本，不接受 HTML');
        }

        return $value;
    }

    private function validatedCoverKey(array $data): string
    {
        if (!array_key_exists('cover_key', $data) || $data['cover_key'] === null) {
            return '';
        }
        if (!is_string($data['cover_key'])) {
            InputValidator::failField('cover_key', 'cover_key 必须为字符串');
        }
        $coverKey = trim($data['cover_key']);
        if ($coverKey === '') {
            return '';
        }
        if (mb_strlen($coverKey) > 512) {
            InputValidator::failField('cover_key', 'cover_key 长度不能超过 512');
        }
        if ((new UploadService())->getVerifiedUpload($coverKey) === null) {
            InputValidator::failField('cover_key', 'cover_key 未通过上传校验');
        }

        return $coverKey;
    }

    private function boolField(array $data, string $field, bool $default): bool
    {
        if (!array_key_exists($field, $data)) {
            return $default;
        }

        return InputValidator::boolValue($field, $data[$field]);
    }

    private function intField(array $data, string $field, int $default): int
    {
        if (!array_key_exists($field, $data)) {
            return $default;
        }

        return InputValidator::intValue($field, $data[$field]);
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = (string) $value;
        if (trim($text) === '') {
            return null;
        }

        return $text;
    }

    private function nullableTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return TimeFormat::rfc3339((string) $value);
    }

    private function signCoverUrl(?string $coverKey): ?string
    {
        if ($coverKey === null || $coverKey === '') {
            return null;
        }
        try {
            $ttl = (int) config('download.ttl', 300);
            if ($ttl <= 0) {
                $ttl = 300;
            }

            return StorageFactory::make()->url($coverKey, $ttl);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function writeAudit(
        int $actorId,
        string $action,
        int $topicId,
        ?array $beforeRow,
        array $afterRow,
        array $extra = []
    ): void {
        $before = $beforeRow !== null ? $this->auditPayload($beforeRow) : null;
        $after = $this->auditPayload($afterRow);
        if ($extra !== []) {
            $after = array_merge($after, $extra);
        }
        (new AuditService())->write($actorId, $action, 'topic', (string) $topicId, $before, $after);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditPayload(array $row): array
    {
        $payload = $this->formatDetail($row);
        unset($payload['cover_url']);

        return $payload;
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }

    /**
     * @param array<string, mixed> $context
     */
    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}
