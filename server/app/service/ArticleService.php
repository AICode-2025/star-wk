<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\storage\StorageFactory;
use app\support\InputValidator;
use app\support\MarkdownRenderer;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 资讯文章与周报服务（独立 article 表）。
 * - 管理端：列表、周报列表、详情、创建草稿、更新、Markdown 预览、发布、下线；
 * - C 端：仅 published 的资讯/周报列表与详情（不返回 content_md/source_ref/内部字段）；
 * - content_html 统一由 MarkdownRenderer 由 content_md 渲染；
 * - 不自动发布、不生成 publish_task、不写 entitlement。
 */
class ArticleService
{
    public const TYPE_ENUM = ['article', 'weekly'];
    public const STATUS_ENUM = ['draft', 'published', 'offline'];
    public const SOURCE_TYPE_ENUM = ['manual', 'import_biji'];

    public const SORT_FIELDS = ['article_id', 'updated_at', 'published_at', 'issue_no'];
    public const WEEKLY_SORT_FIELDS = ['issue_no', 'period_start', 'published_at', 'article_id'];

    public const PUBLIC_ARTICLE_SORTS = [
        'published_at:asc',
        'published_at:desc',
        'created_at:asc',
        'created_at:desc',
    ];
    public const PUBLIC_WEEKLY_SORTS = [
        'issue_no:asc',
        'issue_no:desc',
        'period_start:asc',
        'period_start:desc',
        'published_at:asc',
        'published_at:desc',
    ];

    private const LIST_FIELDS = [
        'article_id', 'type', 'category_id', 'issue_no', 'period_start', 'period_end',
        'title', 'summary', 'cover_key', 'tags', 'status', 'source_type',
        'source_ref', 'published_at', 'created_at', 'updated_at',
    ];

    public function adminList(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir
    ): array {
        $sortMap = [
            'article_id'   => 'article_id',
            'updated_at'   => 'updated_at',
            'published_at' => 'published_at',
            'issue_no'     => 'issue_no',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('article');
        $this->applyAdminFilters($query, $filters);
        $total = (int) $query->count();

        $rows = $query->field(self::LIST_FIELDS)
            ->order($sortMap[$sortField], $sortDir)
            ->order('article_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->formatAdminListItems($rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function adminWeeklies(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir
    ): array {
        $sortMap = [
            'issue_no'     => 'issue_no',
            'period_start' => 'period_start',
            'published_at' => 'published_at',
            'article_id'   => 'article_id',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('article')->where('type', 'weekly');
        $keyword = $this->normalizeKeyword($filters['keyword'] ?? '');
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $query->where(function ($q) use ($like) {
                $q->where('title', 'like', $like)->whereOr('summary', 'like', $like);
            });
        }
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $periodFrom = $this->nullableDateValue($filters['period_from'] ?? null, 'period_from');
        if ($periodFrom !== null) {
            $query->where('period_start', '>=', $periodFrom);
        }
        $periodTo = $this->nullableDateValue($filters['period_to'] ?? null, 'period_to');
        if ($periodTo !== null) {
            $query->where('period_end', '<=', $periodTo);
        }
        $mpVisibleFilter = ContentVisibilityService::parseBoolFilter($filters['mp_visible'] ?? null, 'mp_visible');
        if ($mpVisibleFilter !== null) {
            (new ContentVisibilityService())->applyArticleMpVisibleFilter($query, $mpVisibleFilter);
        }

        $total = (int) $query->count();
        $rows = $query->field(self::LIST_FIELDS)
            ->order($sortMap[$sortField], $sortDir)
            ->order('published_at', 'desc')
            ->order('article_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->formatAdminListItems($rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function adminDetail(int $articleId): array
    {
        return $this->formatAdminDetail($this->findRowOrFail($articleId));
    }

    public function create(array $data, array $context): array
    {
        $type = InputValidator::optionalEnum($data, 'type', self::TYPE_ENUM, 'article') ?? 'article';
        $title = InputValidator::requireString($data, 'title', 255);
        $contentMd = $this->requireContentMd($data, 'content_md');
        $summary = InputValidator::optionalString($data, 'summary', 500, true, '') ?? '';
        $coverKey = $this->validatedCoverKey($data);
        $tags = array_key_exists('tags', $data) ? $this->parseTags($data['tags']) : [];
        $categoryId = $this->resolveCategoryId($data, true);

        $issueNoRaw = InputValidator::optionalString($data, 'issue_no', 32, true, '') ?? '';
        $periodStart = $this->nullableDateValue($data['period_start'] ?? null, 'period_start');
        $periodEnd = $this->nullableDateValue($data['period_end'] ?? null, 'period_end');

        $issueNo = $this->resolveIssueNoForType($type, $issueNoRaw);
        $this->assertPeriodPair($periodStart, $periodEnd);
        if ($type === 'weekly') {
            $this->assertWeeklyIssueUnique((string) $issueNo, null);
        }

        $seoService = new SeoService();
        [$seoOverridePresent, $seoOverride] = $seoService->parseOverrideInput($data);
        $actorId = $this->adminIdOf($context);
        $now = date('Y-m-d H:i:s');
        $insert = [
            'type'         => $type,
            'category_id'  => $categoryId,
            'issue_no'     => $issueNo,
            'period_start' => $periodStart,
            'period_end'   => $periodEnd,
            'title'        => $title,
            'summary'      => $summary,
            'cover_key'    => $coverKey,
            'tags'         => $this->encodeTags($tags),
            'content_md'   => $contentMd,
            'content_html' => MarkdownRenderer::render($contentMd),
            'status'       => 'draft',
            'source_type'  => 'manual',
            'source_ref'   => '',
            'published_at' => null,
            'created_at'   => $now,
            'updated_at'   => $now,
        ];

        Db::startTrans();
        try {
            $articleId = (int) Db::table('article')->insertGetId($insert);
            if ($articleId <= 0) {
                throw new \RuntimeException('create article failed');
            }
            // 草稿保存即生成/刷新 content_seo（不触发 WEB 构建事件）
            $seoService->sync('article', $articleId, [
                'seo_override_present' => $seoOverridePresent,
                'seo_override'         => $seoOverride,
                'content_changed'      => true,
                'actor_id'             => $actorId,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '周报期号已存在');
            }
            throw $e;
        }

        $created = $this->findRowOrFail($articleId);
        $this->writeAudit($actorId, 'article.create', $articleId, null, $created);

        return $this->formatAdminDetail($created);
    }

    public function update(int $articleId, array $data, array $context): array
    {
        $row = $this->findRowOrFail($articleId);

        foreach (['status', 'type', 'source_type', 'source_ref'] as $forbidden) {
            if (array_key_exists($forbidden, $data)) {
                InputValidator::failField($forbidden, "{$forbidden} 不可更新");
            }
        }

        $type = (string) $row['type'];
        $updates = [];

        if (array_key_exists('title', $data)) {
            $updates['title'] = InputValidator::requireString($data, 'title', 255);
        }
        if (array_key_exists('summary', $data)) {
            $updates['summary'] = InputValidator::optionalString($data, 'summary', 500, true, '') ?? '';
        }
        if (array_key_exists('cover_key', $data)) {
            $updates['cover_key'] = $this->validatedCoverKey($data);
        }
        if (array_key_exists('tags', $data)) {
            $updates['tags'] = $this->encodeTags($this->parseTags($data['tags']));
        }
        if (array_key_exists('category_id', $data)) {
            $updates['category_id'] = $this->resolveCategoryId($data, false);
        }
        if (array_key_exists('content_md', $data)) {
            $contentMd = $this->requireContentMd($data, 'content_md');
            $updates['content_md'] = $contentMd;
            $updates['content_html'] = MarkdownRenderer::render($contentMd);
        }
        if (array_key_exists('issue_no', $data)) {
            $issueNoRaw = InputValidator::optionalString($data, 'issue_no', 32, true, '') ?? '';
            $updates['issue_no'] = $this->resolveIssueNoForType($type, $issueNoRaw);
        }
        if (array_key_exists('period_start', $data) || array_key_exists('period_end', $data)) {
            $newStart = array_key_exists('period_start', $data)
                ? $this->nullableDateValue($data['period_start'], 'period_start')
                : $this->rowDateOrNull($row, 'period_start');
            $newEnd = array_key_exists('period_end', $data)
                ? $this->nullableDateValue($data['period_end'], 'period_end')
                : $this->rowDateOrNull($row, 'period_end');
            $this->assertPeriodPair($newStart, $newEnd);
            $updates['period_start'] = $newStart;
            $updates['period_end'] = $newEnd;
        }

        $seoService = new SeoService();
        [$seoOverridePresent, $seoOverride] = $seoService->parseOverrideInput($data);
        $contentChanged = $updates !== [];
        if (!$contentChanged && !$seoOverridePresent) {
            throw new BusinessException(422, 40001, '没有可更新字段');
        }

        if ($type === 'weekly' && array_key_exists('issue_no', $updates)) {
            $this->assertWeeklyIssueUnique((string) $updates['issue_no'], $articleId);
        }

        $actorId = $this->adminIdOf($context);
        $wasPublished = (string) $row['status'] === 'published';
        $contentType = $type === 'weekly' ? 'weekly' : 'article';
        $now = date('Y-m-d H:i:s');
        if ($contentChanged) {
            $updates['updated_at'] = $now;
        }

        Db::startTrans();
        try {
            if ($contentChanged) {
                Db::table('article')->where('article_id', $articleId)->update($updates);
            }
            $seoResult = $seoService->sync('article', $articleId, [
                'seo_override_present' => $seoOverridePresent,
                'seo_override'         => $seoOverride,
                'content_changed'      => $contentChanged,
                'actor_id'             => $actorId,
            ]);
            // 已发布资讯/周报内容或覆盖变更写 outbox（改 slug 写 slug_change 携带 previous_slug）
            if ($wasPublished && ($contentChanged || $seoResult['override_changed'] || $seoResult['slug_changed'])) {
                $eventType = $seoResult['slug_changed'] ? 'slug_change' : 'update';
                (new WebPublishEventService())->record(
                    $contentType,
                    'article',
                    $articleId,
                    $eventType,
                    [
                        'slug'            => (string) ($seoResult['row']['slug'] ?? ''),
                        'previous_slug'   => $seoResult['slug_changed'] ? (string) $seoResult['previous_slug'] : '',
                        'content_version' => $now,
                        'payload'         => ['reason' => 'article.update'],
                    ]
                );
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '周报期号已存在');
            }
            throw $e;
        }

        $after = $this->findRowOrFail($articleId);
        $this->writeAudit($actorId, 'article.update', $articleId, $row, $after);

        return $this->formatAdminDetail($after);
    }

    public function preview(array $data): array
    {
        $contentMd = $this->requireContentMd($data, 'content_md');

        return ['content_html' => MarkdownRenderer::render($contentMd)];
    }

    public function publish(int $articleId, array $context, array $data = []): array
    {
        return $this->executePublish($articleId, $context, $data, 'publish', false)['detail'];
    }

    /**
     * 批量内容发布：复用单条发布逻辑，mp 合规扫描 trigger_type=batch_publish；
     * 已发布内容仍同步扫描合规但不重置 published_at。
     *
     * @return array{detail: array<string, mixed>, compliance: ?array<string, mixed>}
     */
    public function publishForBatch(int $articleId, array $context, array $data = []): array
    {
        return $this->executePublish($articleId, $context, $data, 'batch_publish', true);
    }

    /**
     * @return array{detail: array<string, mixed>, compliance: ?array<string, mixed>}
     */
    private function executePublish(
        int $articleId,
        array $context,
        array $data,
        string $triggerType,
        bool $forceScan
    ): array {
        $row = $this->findRowOrFail($articleId);
        $status = (string) $row['status'];
        if (!in_array($status, self::STATUS_ENUM, true)) {
            throw new BusinessException(409, 40902, '当前状态不允许发布');
        }
        if ($status === 'published' && !$forceScan) {
            return ['detail' => $this->formatAdminDetail($row), 'compliance' => null];
        }
        if ($status !== 'published') {
            if (trim((string) $row['title']) === '') {
                InputValidator::failField('title', '发布前标题不能为空');
            }
            if (trim((string) $row['content_md']) === '') {
                InputValidator::failField('content_md', '发布前正文不能为空');
            }
        }
        $overrideReason = $this->parseComplianceOverride($data);

        // 发布前同步扫描 mp 渠道；文章仍发布到 APP/H5/WEB，mp 不可见由合规状态控制
        $compliance = (new ComplianceService())->checkForPublish(
            'article',
            $articleId,
            $triggerType,
            $context,
            $overrideReason
        );

        $now = date('Y-m-d H:i:s');
        $actorId = $this->adminIdOf($context);
        $contentType = (string) $row['type'] === 'weekly' ? 'weekly' : 'article';
        if ($status !== 'published') {
            $updates = [
                'status'       => 'published',
                'published_at' => $now,
                'updated_at'   => $now,
            ];
        } else {
            $updates = ['updated_at' => $now];
        }
        Db::startTrans();
        try {
            Db::table('article')->where('article_id', $articleId)->update($updates);
            // 发布同事务生成/刷新 content_seo 并写 web_publish_event(publish)
            $seoResult = (new SeoService())->sync('article', $articleId, [
                'seo_override_present' => false,
                'content_changed'      => true,
                'actor_id'             => $actorId,
            ]);
            (new WebPublishEventService())->record(
                $contentType,
                'article',
                $articleId,
                'publish',
                [
                    'slug'            => (string) ($seoResult['row']['slug'] ?? ''),
                    'content_version' => $now,
                    'payload'         => [
                        'reason'       => 'article.publish',
                        'published_at' => $status !== 'published' ? $now : (string) ($row['published_at'] ?? $now),
                    ],
                ]
            );
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $after = $this->findRowOrFail($articleId);
        $this->writeAudit($actorId, 'article.publish', $articleId, $row, $after);

        return ['detail' => $this->formatAdminDetail($after), 'compliance' => $compliance];
    }

    public function offline(int $articleId, array $context): array
    {
        return $this->executeOffline($articleId, $context, '');
    }

    /**
     * 批量下线：复用单条下线语义，reason 写入既有 article.offline 审计。
     */
    public function offlineForBatch(int $articleId, array $context, string $reason = ''): array
    {
        return $this->executeOffline($articleId, $context, $reason);
    }

    private function executeOffline(int $articleId, array $context, string $reason): array
    {
        $row = $this->findRowOrFail($articleId);
        if ((string) $row['status'] !== 'published') {
            throw new BusinessException(409, 40902, '仅已发布内容允许下线');
        }

        $now = date('Y-m-d H:i:s');
        $actorId = $this->adminIdOf($context);
        $contentType = (string) $row['type'] === 'weekly' ? 'weekly' : 'article';
        $seoService = new SeoService();
        $seoRow = $seoService->loadRowsByTargetIds('article', [$articleId])[$articleId] ?? null;
        Db::startTrans();
        try {
            Db::table('article')->where('article_id', $articleId)->update([
                'status'     => 'offline',
                'updated_at' => $now,
            ]);
            // 下线同事务写 outbox offline 事件
            (new WebPublishEventService())->record(
                $contentType,
                'article',
                $articleId,
                'offline',
                [
                    'slug'            => $seoRow !== null ? (string) $seoRow['slug'] : '',
                    'content_version' => $now,
                    'payload'         => ['reason' => 'article.offline'],
                ]
            );
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $after = $this->findRowOrFail($articleId);
        $this->writeAudit(
            $actorId,
            'article.offline',
            $articleId,
            $row,
            $after,
            $reason !== '' ? ['reason' => $reason] : []
        );

        return $this->formatAdminDetail($after);
    }

    public function publicList(array $filters, int $page, int $pageSize, mixed $sort, ?string $channel = null): array
    {
        [$sortField, $sortDir] = $this->parsePublicSort($sort, self::PUBLIC_ARTICLE_SORTS, 'published_at:desc');
        $channel = ContentVisibilityService::parseChannelQuery($channel);

        $query = Db::table('article')
            ->where('type', 'article')
            ->where('status', 'published');
        if ($channel === 'mp') {
            $visibility = new ContentVisibilityService();
            $visibility->applyMpArticleVisibilityFilter($query);
            $visibility->applyMpComplianceFilter($query, 'article');
        }

        $tag = $this->normalizeTagFilter($filters['tag'] ?? null);
        if ($tag !== null) {
            $query->whereRaw('JSON_CONTAINS(`tags`, JSON_QUOTE(?))', [$tag]);
        }
        $slug = SeoService::normalizeSlugQuery($filters['slug'] ?? null);
        if ($slug !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `content_seo` cs WHERE cs.target_type = ? AND cs.target_id = `article`.`article_id` AND cs.content_type = ? AND cs.slug = ?)',
                ['article', 'article', $slug]
            );
        }

        $total = (int) $query->count();
        $rows = $query->field(self::LIST_FIELDS)
            ->order($sortField, $sortDir)
            ->order('article_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->formatPublicItems($rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function publicDetail(int $articleId, ?string $channel = null): array
    {
        $row = $this->findPublicRowOrFail($articleId, 'article', $channel);
        $seoMap = (new SeoService())->publicProfileMap('article', [(int) $row['article_id']]);

        return $this->formatPublicDetail($row, $seoMap[(int) $row['article_id']] ?? null);
    }

    public function publicWeeklies(
        int $page,
        int $pageSize,
        mixed $sort,
        ?string $channel = null,
        mixed $slug = null
    ): array {
        [$sortField, $sortDir] = $this->parsePublicSort($sort, self::PUBLIC_WEEKLY_SORTS, 'issue_no:desc');
        $channel = ContentVisibilityService::parseChannelQuery($channel);

        $query = Db::table('article')
            ->where('type', 'weekly')
            ->where('status', 'published');
        if ($channel === 'mp') {
            $visibility = new ContentVisibilityService();
            $visibility->applyMpArticleVisibilityFilter($query);
            $visibility->applyMpComplianceFilter($query, 'article');
        }
        $slug = SeoService::normalizeSlugQuery($slug);
        if ($slug !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `content_seo` cs WHERE cs.target_type = ? AND cs.target_id = `article`.`article_id` AND cs.content_type = ? AND cs.slug = ?)',
                ['article', 'weekly', $slug]
            );
        }

        $total = (int) $query->count();
        $rows = $query->field(self::LIST_FIELDS)
            ->order($sortField, $sortDir)
            ->order('published_at', 'desc')
            ->order('article_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->formatPublicItems($rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function publicWeeklyDetail(int $articleId, ?string $channel = null): array
    {
        $row = $this->findPublicRowOrFail($articleId, 'weekly', $channel);
        $seoMap = (new SeoService())->publicProfileMap('article', [(int) $row['article_id']]);

        return $this->formatPublicDetail($row, $seoMap[(int) $row['article_id']] ?? null);
    }

    /**
     * 批量格式化当前端可见的资讯/周报列表项（供收藏列表内嵌 ArticleListItem 与收藏目标校验复用）。
     *
     * @param int[] $articleIds
     * @return array<int, array<string, mixed>> article_id => ArticleListItem
     */
    public function publicItemsByIds(array $articleIds, string $type, ?string $channel = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $articleIds)));
        if ($ids === [] || !in_array($type, self::TYPE_ENUM, true)) {
            return [];
        }
        $channel = ContentVisibilityService::parseChannelQuery($channel);
        $query = Db::table('article')
            ->whereIn('article_id', $ids)
            ->where('type', $type)
            ->where('status', 'published');
        if ($channel === 'mp') {
            $visibility = new ContentVisibilityService();
            $visibility->applyMpArticleVisibilityFilter($query);
            $visibility->applyMpComplianceFilter($query, 'article');
        }
        $rows = $query->field(self::LIST_FIELDS)->select()->toArray();
        $map = [];
        foreach ($this->formatPublicItems($rows) as $item) {
            $map[(int) $item['article_id']] = $item;
        }

        return $map;
    }

    /**
     * C 端列表批量附加 slug 与 SeoMeta（未生成时为 null）。
     */
    private function formatPublicItems(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map(fn ($r) => (int) $r['article_id'], $rows)));
        $seoMap = (new SeoService())->publicProfileMap('article', $ids);
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->formatPublicListItem($row, $seoMap[(int) $row['article_id']] ?? null);
        }

        return $out;
    }

    private function applyAdminFilters($query, array $filters): void
    {
        $keyword = $this->normalizeKeyword($filters['keyword'] ?? '');
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $query->where(function ($q) use ($like) {
                $q->where('title', 'like', $like)->whereOr('summary', 'like', $like);
            });
        }
        $type = $filters['type'] ?? '';
        if ($type !== null && $type !== '') {
            $query->where('type', InputValidator::enumValue('type', $type, self::TYPE_ENUM));
        }
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $sourceType = $filters['source_type'] ?? '';
        if ($sourceType !== null && $sourceType !== '') {
            $query->where('source_type', InputValidator::enumValue('source_type', $sourceType, self::SOURCE_TYPE_ENUM));
        }
        $tag = $this->normalizeTagFilter($filters['tag'] ?? null);
        if ($tag !== null) {
            $query->whereRaw('JSON_CONTAINS(`tags`, JSON_QUOTE(?))', [$tag]);
        }
        $categoryId = $filters['category_id'] ?? null;
        if ($categoryId !== null && $categoryId !== '') {
            $query->where('category_id', InputValidator::intValue('category_id', $categoryId, 1));
        }
        $mpVisibleFilter = ContentVisibilityService::parseBoolFilter($filters['mp_visible'] ?? null, 'mp_visible');
        if ($mpVisibleFilter !== null) {
            (new ContentVisibilityService())->applyArticleMpVisibleFilter($query, $mpVisibleFilter);
        }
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

    private function normalizeTagFilter(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw)) {
            InputValidator::failField('tag', 'tag 必须为字符串');
        }
        $tag = trim($raw);
        if ($tag === '') {
            return null;
        }
        if (mb_strlen($tag) > 32) {
            InputValidator::failField('tag', 'tag 长度不能超过 32');
        }

        return $tag;
    }

    private function requireContentMd(array $data, string $field): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            InputValidator::failField($field, "{$field} 必填");
        }
        if (!is_string($data[$field])) {
            InputValidator::failField($field, "{$field} 必须为字符串");
        }
        if (trim($data[$field]) === '') {
            InputValidator::failField($field, "{$field} 不能为空");
        }

        return $data[$field];
    }

    private function validatedCoverKey(array $data): string
    {
        $coverKey = InputValidator::optionalString($data, 'cover_key', 512, true, '') ?? '';
        if ($coverKey === '') {
            return '';
        }
        if ((new UploadService())->getVerifiedUpload($coverKey) === null) {
            InputValidator::failField('cover_key', 'cover_key 未通过上传校验');
        }

        return $coverKey;
    }

    /**
     * @return string[]
     */
    private function parseTags(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            InputValidator::failField('tags', 'tags 必须为字符串数组');
        }
        if (count($raw) > 20) {
            InputValidator::failField('tags', 'tags 最多 20 个');
        }
        $tags = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                InputValidator::failField('tags', 'tags 元素必须为字符串');
            }
            $tag = trim($item);
            if ($tag === '' || mb_strlen($tag) > 32) {
                InputValidator::failField('tags', 'tags 单项长度需为 1-32 字符');
            }
            $tags[] = $tag;
        }

        return array_values($tags);
    }

    private function resolveIssueNoForType(string $type, string $issueNoRaw): ?string
    {
        if ($type === 'weekly') {
            if ($issueNoRaw === '') {
                InputValidator::failField('issue_no', '周报期号必填');
            }

            return $issueNoRaw;
        }
        if ($issueNoRaw !== '') {
            InputValidator::failField('issue_no', '资讯文章不可填写期号');
        }

        return null;
    }

    private function assertPeriodPair(?string $periodStart, ?string $periodEnd): void
    {
        if (($periodStart === null) !== ($periodEnd === null)) {
            $missing = $periodStart === null ? 'period_start' : 'period_end';
            InputValidator::failField($missing, 'period_start 与 period_end 必须成对提供');
        }
        if ($periodStart !== null && $periodEnd !== null && $periodStart > $periodEnd) {
            InputValidator::failField('period_end', 'period_end 不能早于 period_start');
        }
    }

    private function nullableDateValue(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            InputValidator::failField($field, "{$field} 格式无效，应为 YYYY-MM-DD");
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            InputValidator::failField($field, "{$field} 格式无效，应为 YYYY-MM-DD");
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($dt === false || $dt->format('Y-m-d') !== $value) {
            InputValidator::failField($field, "{$field} 格式无效，应为 YYYY-MM-DD");
        }

        return $value;
    }

    private function rowDateOrNull(array $row, string $field): ?string
    {
        $value = $row[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        return substr((string) $value, 0, 10);
    }

    private function assertWeeklyIssueUnique(string $issueNo, ?int $excludeId): void
    {
        $query = Db::table('article')->where('type', 'weekly')->where('issue_no', $issueNo);
        if ($excludeId !== null) {
            $query->where('article_id', '<>', $excludeId);
        }
        if ($query->find() !== null) {
            throw new BusinessException(409, 40901, '周报期号已存在');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findRowOrFail(int $articleId): array
    {
        $row = Db::table('article')->where('article_id', $articleId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '资讯不存在');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function findPublicRowOrFail(int $articleId, string $type, ?string $channel = null): array
    {
        $channel = ContentVisibilityService::parseChannelQuery($channel);
        $query = Db::table('article')
            ->where('article_id', $articleId)
            ->where('type', $type)
            ->where('status', 'published');
        if ($channel === 'mp') {
            $visibility = new ContentVisibilityService();
            $visibility->applyMpArticleVisibilityFilter($query);
            $visibility->applyMpComplianceFilter($query, 'article');
        }
        $row = $query->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '资讯不存在');
        }

        return $row;
    }

    /**
     * @param mixed $sort
     * @param string[] $allowed
     * @return array{0: string, 1: string}
     */
    private function parsePublicSort(mixed $sort, array $allowed, string $default): array
    {
        if ($sort === null || $sort === '') {
            $sort = $default;
        }
        if (!is_string($sort)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        $sort = trim($sort);
        if ($sort === '') {
            $sort = $default;
        }
        if (!in_array($sort, $allowed, true)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        [$field, $dir] = explode(':', $sort, 2);

        return [$field, $dir];
    }

    private function formatAdminListItems(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $visibility = new ContentVisibilityService();
        $ids = array_values(array_unique(array_map(fn ($r) => (int) $r['article_id'], $rows)));
        $mpMap = $visibility->articleMpVisibleMap($rows);
        $complianceMap = $visibility->complianceSummaryMap('article', $ids);
        $seoMap = (new SeoService())->adminProfileMap('article', $ids);
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['article_id'];
            $out[] = $this->formatAdminListItem(
                $row,
                $mpMap[$id] ?? true,
                $complianceMap[$id] ?? $visibility->defaultComplianceSummary(),
                $seoMap[$id] ?? null
            );
        }

        return $out;
    }

    private function formatAdminListItem(
        array $row,
        bool $mpVisible = true,
        ?array $mpCompliance = null,
        ?array $seoProfile = null
    ): array
    {
        $coverKey = $this->nullableString($row['cover_key'] ?? null);
        $summary = $this->nullableString($row['summary'] ?? null);
        $categoryId = isset($row['category_id']) && $row['category_id'] !== null ? (int) $row['category_id'] : null;

        return [
            'article_id'   => (int) $row['article_id'],
            'type'         => (string) $row['type'],
            'category_id'  => $categoryId,
            'issue_no'     => $this->nullableString($row['issue_no'] ?? null),
            'period_start' => $this->nullableDateOut($row['period_start'] ?? null),
            'period_end'   => $this->nullableDateOut($row['period_end'] ?? null),
            'title'        => (string) $row['title'],
            'summary'      => $summary,
            'cover_key'    => $coverKey,
            'cover_url'    => $this->signCoverUrl($coverKey),
            'tags'         => $this->decodeTags($row['tags'] ?? null),
            'status'       => (string) $row['status'],
            'mp_visible'   => $mpVisible,
            'mp_compliance' => $mpCompliance ?? [
                'channel' => 'mp', 'status' => 'not_scanned', 'reason' => null,
                'latest_scan_id' => null, 'rule_version' => null, 'hit_count' => 0,
                'overridden_by' => null, 'override_reason' => null, 'overridden_at' => null,
            ],
            'seo'          => $seoProfile,
            'source_type'  => (string) $row['source_type'],
            'source_ref'   => $this->nullableString($row['source_ref'] ?? null),
            'published_at' => $this->nullableTime($row['published_at'] ?? null),
            'created_at'   => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'   => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatAdminDetail(array $row): array
    {
        $item = $this->formatAdminListItems([$row])[0];
        $item['content_md'] = (string) ($row['content_md'] ?? '');
        $item['content_html'] = isset($row['content_html']) && $row['content_html'] !== null
            ? (string) $row['content_html']
            : null;

        return $item;
    }

    private function formatPublicListItem(array $row, ?array $seoProfile = null): array
    {
        return [
            'article_id'   => (int) $row['article_id'],
            'type'         => (string) $row['type'],
            'content_type' => (string) $row['type'] === 'weekly' ? 'weekly' : 'article',
            'slug'         => $seoProfile['slug'] ?? null,
            'issue_no'     => $this->nullableString($row['issue_no'] ?? null),
            'period_start' => $this->nullableDateOut($row['period_start'] ?? null),
            'period_end'   => $this->nullableDateOut($row['period_end'] ?? null),
            'title'        => (string) $row['title'],
            'summary'      => $this->nullableString($row['summary'] ?? null),
            'cover_url'    => $this->signCoverUrl($this->nullableString($row['cover_key'] ?? null)),
            'tags'         => $this->decodeTags($row['tags'] ?? null),
            'published_at' => $this->nullableTime($row['published_at'] ?? null),
            'seo'          => $seoProfile['seo'] ?? null,
        ];
    }

    private function formatPublicDetail(array $row, ?array $seoProfile = null): array
    {
        $item = $this->formatPublicListItem($row, $seoProfile);
        $item['content_html'] = isset($row['content_html']) && $row['content_html'] !== null
            ? (string) $row['content_html']
            : null;

        return $item;
    }

    private function resolveCategoryId(array $data, bool $requiredKey): ?int
    {
        if (!array_key_exists('category_id', $data)) {
            return null;
        }
        if ($data['category_id'] === null || $data['category_id'] === '') {
            return null;
        }
        $categoryId = InputValidator::intValue('category_id', $data['category_id'], 1);
        if ((new ArticleCategoryService())->exists($categoryId) === false) {
            InputValidator::failField('category_id', '资讯分类不存在', 40002);
        }

        return $categoryId;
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

    private function nullableDateOut(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return substr((string) $value, 0, 10);
    }

    private function nullableTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return TimeFormat::rfc3339((string) $value);
    }

    /**
     * @return string[]
     */
    private function decodeTags(mixed $raw): array
    {
        if (is_array($raw)) {
            $tags = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $tags = is_array($decoded) ? $decoded : [];
        } else {
            $tags = [];
        }
        $out = [];
        foreach ($tags as $tag) {
            if (is_string($tag) && $tag !== '') {
                $out[] = $tag;
            }
        }

        return array_values($out);
    }

    /**
     * @param string[] $tags
     */
    private function encodeTags(array $tags): string
    {
        $encoded = json_encode(array_values($tags), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? '[]' : $encoded;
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
        int $articleId,
        ?array $beforeRow,
        array $afterRow,
        array $extra = []
    ): void {
        $before = $beforeRow !== null ? $this->auditPayload($beforeRow) : null;
        $after = $this->auditPayload($afterRow);
        if ($extra !== []) {
            $after = array_merge($after, $extra);
        }
        (new AuditService())->write($actorId, $action, 'article', (string) $articleId, $before, $after);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditPayload(array $row): array
    {
        $payload = $this->formatAdminDetail($row);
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
