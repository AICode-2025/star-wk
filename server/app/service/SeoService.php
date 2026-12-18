<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * WEB SEO/GEO 生成器与服务（content_seo）。
 * - 自动生成：seo_title / seo_description / summary / key_points / related_links /
 *   author_name / source_name / source_url / og_image_key / canonical_path / noindex；
 * - 人工覆盖：仅 seo_override 显式字段写入 override JSON 并叠加到生效列，清除后回退自动值；
 * - slug：首次保存生成并全局唯一，冲突追加 -2..-9 / -<target_id>；发布后仅显式覆盖才变；
 * - 不写线上域名/模板值：域名、公开 OG 前缀、模板占位全部读 config/seo.php（env 占位）。
 */
class SeoService
{
    public const CONTENT_TYPE_ENUM = ['resource', 'article', 'weekly'];
    public const TARGET_TYPE_ENUM = ['resource', 'article'];
    public const OG_IMAGE_SOURCE_ENUM = ['cover', 'template', 'override'];
    public const OVERRIDE_FIELDS = [
        'slug', 'seo_title', 'seo_description', 'summary', 'key_points',
        'author_name', 'source_name', 'source_url', 'og_image_key', 'canonical_path', 'noindex',
    ];

    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
    public const SLUG_MIN_LENGTH = 2;
    public const SLUG_MAX_LENGTH = 96;
    public const SEO_TITLE_TARGET = 60;
    public const SEO_DESCRIPTION_MIN = 80;
    public const SEO_DESCRIPTION_MAX = 160;
    public const SUMMARY_TARGET_MAX = 200;
    public const KEY_POINT_MAX_ITEMS = 5;
    public const KEY_POINT_MAX_LENGTH = 100;
    public const RELATED_LINKS_MAX = 6;

    private const RESOURCE_TYPE_LABELS = [
        'book'     => '电子书',
        'course'   => '课程',
        'video'    => '视频',
        'audio'    => '音频',
        'document' => '文档',
        'image'    => '图片',
        'software' => '软件',
        'archive'  => '压缩包',
        'dataset'  => '数据集',
        'template' => '模板',
        'link'     => '外链',
        'pan'      => '网盘',
    ];

    // ============================================================
    // 1. seo_override 输入解析与校验
    // ============================================================

    /**
     * 解析请求中的 seo_override（可选、默认折叠）。
     * - 未传：present=false，保持现状；
     * - null / {}：present=true 且返回 []（清空全部覆盖）；
     * - 字段传 null 或 key_points=[]：该字段值为 null（清除该字段覆盖）。
     *
     * @return array{0: bool, 1: array<string, mixed>|null}
     */
    public function parseOverrideInput(array $data, string $field = 'seo_override'): array
    {
        if (!array_key_exists($field, $data)) {
            return [false, null];
        }
        $raw = $data[$field];
        if ($raw === null) {
            return [true, []];
        }
        if (!is_array($raw)) {
            InputValidator::failField($field, 'seo_override 必须为 JSON 对象');
        }
        if ($raw === []) {
            return [true, []];
        }
        if (array_is_list($raw)) {
            InputValidator::failField($field, 'seo_override 必须为 JSON 对象');
        }
        $out = [];
        foreach ($raw as $key => $value) {
            if (!is_string($key) || !in_array($key, self::OVERRIDE_FIELDS, true)) {
                InputValidator::failField($field . '.' . (string) $key, '不支持的 SEO 覆盖字段');
            }
            $out[$key] = $this->validateOverrideField($key, $value, $field . '.' . $key);
        }

        return [true, $out];
    }

    private function validateOverrideField(string $key, mixed $value, string $field): mixed
    {
        if ($value === null) {
            return null;
        }
        switch ($key) {
            case 'slug':
                if (!is_string($value)) {
                    InputValidator::failField($field, 'slug 必须为字符串');
                }
                $slug = trim($value);
                if (mb_strlen($slug) < self::SLUG_MIN_LENGTH || mb_strlen($slug) > self::SLUG_MAX_LENGTH
                    || preg_match(self::SLUG_PATTERN, $slug) !== 1) {
                    InputValidator::failField($field, 'slug 格式非法（小写字母/数字/短横线，2-96 字符）');
                }

                return $slug;
            case 'seo_title':
                if (!is_string($value)) {
                    InputValidator::failField($field, 'seo_title 必须为字符串');
                }
                $text = trim($value);
                if ($text === '' || mb_strlen($text) > 255) {
                    InputValidator::failField($field, 'seo_title 长度需为 1-255 字符');
                }

                return $text;
            case 'seo_description':
                if (!is_string($value)) {
                    InputValidator::failField($field, 'seo_description 必须为字符串');
                }
                if (mb_strlen($value) > 500) {
                    InputValidator::failField($field, 'seo_description 长度不能超过 500');
                }

                return trim($value);
            case 'summary':
                if (!is_string($value)) {
                    InputValidator::failField($field, 'summary 必须为字符串');
                }
                if (mb_strlen($value) > 500) {
                    InputValidator::failField($field, 'summary 长度不能超过 500');
                }

                return trim($value);
            case 'key_points':
                if (!is_array($value) || (!array_is_list($value) && $value !== [])) {
                    InputValidator::failField($field, 'key_points 必须为字符串数组');
                }
                if ($value === []) {
                    return null;
                }
                if (count($value) > self::KEY_POINT_MAX_ITEMS) {
                    InputValidator::failField($field, 'key_points 最多 5 条');
                }
                $points = [];
                foreach ($value as $item) {
                    if (!is_string($item)) {
                        InputValidator::failField($field, 'key_points 元素必须为字符串');
                    }
                    $point = trim($item);
                    if ($point === '' || mb_strlen($point) > self::KEY_POINT_MAX_LENGTH) {
                        InputValidator::failField($field, 'key_points 单项长度需为 1-100 字符');
                    }
                    $points[] = $point;
                }

                return array_values($points);
            case 'author_name':
            case 'source_name':
                if (!is_string($value)) {
                    InputValidator::failField($field, "{$key} 必须为字符串");
                }
                $text = trim($value);
                if (mb_strlen($text) > 128) {
                    InputValidator::failField($field, "{$key} 长度不能超过 128");
                }

                return $text;
            case 'source_url':
                if (!is_string($value)) {
                    InputValidator::failField($field, 'source_url 必须为字符串');
                }
                $url = trim($value);
                if (mb_strlen($url) > 512 || preg_match('/^(https?:\/\/|\/)/', $url) !== 1) {
                    InputValidator::failField($field, 'source_url 仅允许 http/https 或站内路径');
                }

                return $url;
            case 'og_image_key':
                if (!is_string($value)) {
                    InputValidator::failField($field, 'og_image_key 必须为字符串');
                }
                $key = trim($value);
                if ($key === '' || mb_strlen($key) > 512) {
                    InputValidator::failField($field, 'og_image_key 长度需为 1-512 字符');
                }

                return $key;
            case 'canonical_path':
                if (!is_string($value)) {
                    InputValidator::failField($field, 'canonical_path 必须为字符串');
                }
                $path = trim($value);
                if ($path === '' || mb_strlen($path) > 512 || !str_starts_with($path, '/')) {
                    InputValidator::failField($field, 'canonical_path 必须以 / 开头且不超过 512 字符');
                }

                return $path;
            case 'noindex':
                if (!is_bool($value)) {
                    InputValidator::failField($field, 'noindex 必须为布尔值');
                }

                return $value;
        }

        InputValidator::failField($field, '不支持的 SEO 覆盖字段');

        return null;
    }

    // ============================================================
    // 2. 生成/刷新 content_seo（保存与发布共用）
    // ============================================================

    /**
     * 保存/发布时同步 content_seo：先算自动值，再叠加 override 得生效列。
     * 必须在业务写事务内调用（或与发布同事务），保证 outbox 事件与内容一致。
     *
     * @param array{
     *   seo_override_present?: bool,
     *   seo_override?: array<string, mixed>|null,
     *   content_changed?: bool,
     *   actor_id?: int,
     *   write_audit?: bool
     * } $options
     * @return array{seo_id: int, row: array, profile: array, previous_slug: string, slug_changed: bool, override_changed: bool}
     */
    public function sync(string $targetType, int $targetId, array $options = []): array
    {
        if (!in_array($targetType, self::TARGET_TYPE_ENUM, true)) {
            throw new \InvalidArgumentException('unsupported seo target_type');
        }
        $row = $this->loadSourceRow($targetType, $targetId);
        $contentType = $this->contentTypeOf($targetType, $row);
        $existing = Db::table('content_seo')
            ->where('target_type', $targetType)
            ->where('target_id', $targetId)
            ->find();
        $existingOverride = $this->decodeOverride($existing['override'] ?? null);

        $overridePresent = (bool) ($options['seo_override_present'] ?? false);
        $overrideInput = $options['seo_override'] ?? null;
        $newOverride = $existingOverride;
        if ($overridePresent) {
            if ($overrideInput === null || $overrideInput === []) {
                $newOverride = [];
            } else {
                foreach ($overrideInput as $key => $value) {
                    if (!in_array($key, self::OVERRIDE_FIELDS, true)) {
                        continue;
                    }
                    if ($value === null) {
                        unset($newOverride[$key]);
                    } else {
                        $newOverride[$key] = $value;
                    }
                }
            }
        }
        $newOverride = $this->normalizeOverrideOrder($newOverride);

        $manualSlug = isset($newOverride['slug']) && is_string($newOverride['slug']) && $newOverride['slug'] !== '';
        $existingSlug = $existing !== null ? (string) ($existing['slug'] ?? '') : '';
        $clearedManualSlug = array_key_exists('slug', $existingOverride) && !array_key_exists('slug', $newOverride);
        if ($manualSlug) {
            $manualSlugValue = (string) $newOverride['slug'];
            if ($this->isSlugTaken($manualSlugValue, $targetType, $targetId)) {
                throw new BusinessException(409, 40901, 'slug 已存在', [
                    'fields' => ['seo_override.slug' => ['slug 已存在']],
                ]);
            }
            $slug = $manualSlugValue;
        } elseif ($existingSlug !== '' && !$clearedManualSlug) {
            // 首次保存生成后保持稳定，发布后不随标题自动变化
            $slug = $existingSlug;
        } else {
            // 首次生成，或人工覆盖 slug 被清除后回退自动值
            $slug = $this->generateAutoSlug(
                $contentType,
                $targetId,
                (string) $row['title'],
                isset($row['issue_no']) && $row['issue_no'] !== null ? (string) $row['issue_no'] : null
            );
        }

        $previousSlug = $existingSlug;
        $slugChanged = $existingSlug !== '' && $slug !== $existingSlug;

        $now = date('Y-m-d H:i:s');
        $auto = $this->buildAutoFields($targetType, $row, $slug, $contentType);
        $effective = $auto;
        foreach (self::OVERRIDE_FIELDS as $field) {
            if ($field === 'slug') {
                continue;
            }
            if (array_key_exists($field, $newOverride) && $newOverride[$field] !== null) {
                $effective[$field] = $newOverride[$field];
            }
        }
        $ogImageSource = array_key_exists('og_image_key', $newOverride)
            ? 'override'
            : (string) $auto['og_image_source'];
        if (isset($newOverride['canonical_path']) && is_string($newOverride['canonical_path'])) {
            $effective['canonical_path'] = $newOverride['canonical_path'];
        } else {
            $effective['canonical_path'] = $this->buildCanonicalPath($contentType, $slug);
        }

        $contentChanged = (bool) ($options['content_changed'] ?? true);
        $sourceUpdatedAt = isset($row['updated_at']) && $row['updated_at'] !== null
            ? (string) $row['updated_at']
            : $now;
        if ($existing === null || $contentChanged || empty($existing['content_updated_at'])) {
            $contentUpdatedAt = $sourceUpdatedAt;
        } else {
            $contentUpdatedAt = (string) $existing['content_updated_at'];
        }

        $actorId = (int) ($options['actor_id'] ?? 0);
        $overrideChanged = $overridePresent && !$this->overrideEquals($existingOverride, $newOverride);
        $overrideUpdatedBy = $existing !== null ? (int) ($existing['override_updated_by'] ?? 0) : 0;
        $overrideUpdatedAt = $existing !== null && isset($existing['override_updated_at']) && $existing['override_updated_at'] !== null
            ? (string) $existing['override_updated_at']
            : null;
        if ($overrideChanged) {
            $overrideUpdatedBy = $actorId;
            $overrideUpdatedAt = $now;
        }
        $seoVersion = $existing !== null ? max(1, (int) $existing['seo_version']) + 1 : 1;

        $payloadBase = [
            'content_type'        => $contentType,
            'target_type'         => $targetType,
            'target_id'           => $targetId,
            'seo_title'           => (string) $effective['seo_title'],
            'seo_description'     => (string) $effective['seo_description'],
            'summary'             => (string) $effective['summary'],
            'key_points'          => $this->encodeJson($effective['key_points']),
            'related_links'       => $this->encodeJson($effective['related_links']),
            'author_name'         => (string) $effective['author_name'],
            'source_name'         => (string) $effective['source_name'],
            'source_url'          => (string) $effective['source_url'],
            'og_image_key'        => (string) $effective['og_image_key'],
            'og_image_source'     => $ogImageSource,
            'canonical_path'      => (string) $effective['canonical_path'],
            'noindex'             => $effective['noindex'] ? 1 : 0,
            'content_updated_at'  => $contentUpdatedAt,
            'seo_generated_at'    => $now,
            'seo_version'         => $seoVersion,
            'override'            => $newOverride === [] ? null : $this->encodeJson($newOverride),
            'override_updated_by' => $overrideUpdatedBy,
            'override_updated_at' => $overrideUpdatedAt,
            'updated_at'          => $now,
        ];

        $seoId = 0;
        $slug = $this->fitSlugLength($slug);
        $payload = $payloadBase;
        $payload['slug'] = $slug;
        if (!isset($newOverride['canonical_path'])) {
            $payload['canonical_path'] = $this->buildCanonicalPath($contentType, $slug);
        }

        $attempt = 0;
        while (true) {
            try {
                if ($existing === null) {
                    $payload['created_at'] = $now;
                    if ($attempt > 0) {
                        $payload['seo_version'] = 1;
                    }
                    $seoId = (int) Db::table('content_seo')->insertGetId($payload);
                    if ($seoId <= 0) {
                        throw new \RuntimeException('create content_seo failed');
                    }
                } else {
                    $seoId = (int) $existing['seo_id'];
                    Db::table('content_seo')->where('seo_id', $seoId)->update($payload);
                }
                break;
            } catch (\Throwable $e) {
                if (!$this->isDuplicateKey($e)) {
                    throw $e;
                }
                if ($manualSlug) {
                    throw new BusinessException(409, 40901, 'slug 已存在', [
                        'fields' => ['seo_override.slug' => ['slug 已存在']],
                    ]);
                }
                $attempt++;
                if ($attempt >= 5) {
                    throw new BusinessException(409, 40901, 'slug 生成冲突，请重试');
                }
                $slug = $this->generateAutoSlug(
                    $contentType,
                    $targetId,
                    (string) $row['title'],
                    isset($row['issue_no']) && $row['issue_no'] !== null ? (string) $row['issue_no'] : null,
                    $attempt
                );
                $payload['slug'] = $slug;
                if (!isset($newOverride['canonical_path'])) {
                    $payload['canonical_path'] = $this->buildCanonicalPath($contentType, $slug);
                }
            }
        }

        if ($overrideChanged && ($options['write_audit'] ?? true)) {
            (new AuditService())->write(
                $actorId,
                'seo.override',
                'content_seo',
                (string) $seoId,
                [
                    'overridden_fields' => array_values(array_keys($existingOverride)),
                    'override'          => $existingOverride,
                ],
                [
                    'overridden_fields' => array_values(array_keys($newOverride)),
                    'override'          => $newOverride,
                ]
            );
        }

        $saved = Db::table('content_seo')->where('seo_id', $seoId)->find();
        if ($saved === null) {
            throw new \RuntimeException('content_seo missing after save');
        }

        return [
            'seo_id'          => $seoId,
            'row'             => $saved,
            'profile'         => $this->formatAdminProfile($saved),
            'previous_slug'   => $previousSlug,
            'slug_changed'    => $slugChanged,
            'override_changed' => $overrideChanged,
        ];
    }

    // ============================================================
    // 3. 自动字段生成规则
    // ============================================================

    /**
     * @return array<string, mixed>
     */
    private function buildAutoFields(string $targetType, array $row, string $slug, string $contentType): array
    {
        $brand = $this->brandName();
        $rawTitle = $this->cleanInline((string) ($row['title'] ?? ''));
        $title = $rawTitle !== '' ? $rawTitle : $brand;
        $typeLabel = $this->typeLabel($targetType, $contentType, (string) ($row['type'] ?? ''));

        // seo_title：标题已含品牌不重复追加；目标 <=60 字符，超长截断加 …
        $seoTitle = $title;
        if (!str_contains($title, $brand)) {
            $seoTitle = $title . ' - ' . $brand;
        }
        $seoTitle = $this->truncateText($seoTitle, self::SEO_TITLE_TARGET);

        // 源摘要与正文纯文本
        $sourceSummary = $this->cleanInline((string) ($row['summary'] ?? ''));
        $contentPlain = '';
        if ($targetType === 'article') {
            $contentPlain = $this->plainTextFromMarkdown((string) ($row['content_md'] ?? ''));
        }
        $metadata = $this->decodeArray($row['metadata'] ?? null);

        // seo_description：源摘要 → 正文/元数据纯文本 → 模板；目标 80-160 字符
        $descSource = $sourceSummary;
        if ($descSource === '') {
            $descSource = $contentPlain;
        }
        if ($descSource === '') {
            $metaLine = $this->metadataDescription($metadata);
            $descSource = $metaLine;
        }
        if ($descSource === '') {
            $descSource = $title . '：' . $typeLabel . ' - ' . $brand;
        }
        if (mb_strlen($descSource) < self::SEO_DESCRIPTION_MIN && !str_contains($descSource, $brand)) {
            $descSource .= ' - ' . $brand;
        }
        $seoDescription = $this->truncateText($this->cleanInline($descSource), self::SEO_DESCRIPTION_MAX);

        // summary：源摘要 → 正文抽取（目标 120-200）→ 标题 + 类型说明兜底
        $summary = $sourceSummary;
        if ($summary === '' && $contentPlain !== '') {
            $summary = $this->truncateText($contentPlain, self::SUMMARY_TARGET_MAX);
        }
        if ($summary === '') {
            $metaLine = $this->metadataDescription($metadata);
            if ($metaLine !== '') {
                $summary = $metaLine;
            }
        }
        if ($summary === '') {
            $summary = $title . '（' . $typeLabel . '） - ' . $brand;
        }
        $summary = $this->truncateText($this->cleanInline($summary), self::SUMMARY_TARGET_MAX);

        $keyPoints = $this->extractKeyPoints($targetType, $row, $contentPlain, $summary, $metadata, $title, $typeLabel, $brand);
        $relatedLinks = $this->computeRelatedLinks($targetType, (int) $row[$targetType === 'resource' ? 'resource_id' : 'article_id'], $contentType, $row);

        $authorName = $this->resolveAuthorName($targetType, (int) $row[$targetType === 'resource' ? 'resource_id' : 'article_id'], $metadata, $brand);
        $sourceName = $brand;
        $siteUrl = $this->siteUrl();
        $sourceUrl = $siteUrl !== '' ? $siteUrl . '/' : '/';

        [$ogImageKey, $ogImageSource] = $this->buildOgImage($targetType, $row, $title, $contentType, $brand);
        $canonicalPath = $this->buildCanonicalPath($contentType, $slug);

        return [
            'seo_title'       => $seoTitle,
            'seo_description' => $seoDescription,
            'summary'         => $summary,
            'key_points'      => $keyPoints,
            'related_links'   => $relatedLinks,
            'author_name'     => $authorName,
            'source_name'     => $sourceName,
            'source_url'      => $sourceUrl,
            'og_image_key'    => $ogImageKey,
            'og_image_source' => $ogImageSource,
            'canonical_path'  => $canonicalPath,
            'noindex'         => false,
        ];
    }

    /**
     * 要点：Markdown 标题/列表项取 3-5 条 → 摘要/metadata 提炼 2-3 条 → 模板兜底。
     *
     * @return string[]
     */
    private function extractKeyPoints(
        string $targetType,
        array $row,
        string $contentPlain,
        string $summary,
        array $metadata,
        string $title,
        string $typeLabel,
        string $brand
    ): array {
        $points = [];
        if ($targetType === 'article') {
            $md = (string) ($row['content_md'] ?? '');
            if (preg_match_all('/^\s{0,3}#{1,6}\s+(.+)$/mu', $md, $m) > 0) {
                foreach ($m[1] as $line) {
                    $points[] = $this->cleanInline($this->stripMarkdownInline((string) $line));
                }
            }
            if (preg_match_all('/^\s{0,3}(?:[-*+]|\d+\.)\s+(.+)$/mu', $md, $m2) > 0) {
                foreach ($m2[1] as $line) {
                    $points[] = $this->cleanInline($this->stripMarkdownInline((string) $line));
                }
            }
        }
        if (count($points) < self::KEY_POINT_MAX_ITEMS) {
            foreach ($this->extractSentences($summary !== '' ? $summary : $contentPlain) as $sentence) {
                $points[] = $sentence;
                if (count($points) >= self::KEY_POINT_MAX_ITEMS) {
                    break;
                }
            }
        }
        if (count($points) < 2 && $metadata !== []) {
            foreach (['author' => '作者', 'publisher' => '出版方', 'language' => '语言', 'format' => '格式'] as $key => $label) {
                if (isset($metadata[$key]) && is_scalar($metadata[$key])) {
                    $value = $this->cleanInline((string) $metadata[$key]);
                    if ($value !== '') {
                        $points[] = $label . '：' . $value;
                    }
                }
                if (count($points) >= self::KEY_POINT_MAX_ITEMS) {
                    break;
                }
            }
        }
        if ($points === []) {
            $points = [
                $typeLabel . '：' . $title,
                '来源：' . $brand,
                '内容摘要见正文与资源详情',
            ];
        }

        $clean = [];
        $seen = [];
        foreach ($points as $point) {
            $text = $this->truncateText($this->cleanInline((string) $point), self::KEY_POINT_MAX_LENGTH);
            if ($text === '') {
                continue;
            }
            $dedupeKey = mb_strtolower($text);
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;
            $clean[] = $text;
            if (count($clean) >= self::KEY_POINT_MAX_ITEMS) {
                break;
            }
        }

        return $clean;
    }

    /**
     * 相关内链：同分类/标签的已发布、WEB 可见、noindex=0 内容，排除自身，按相关度 3-6 条。
     *
     * @return array<int, array{content_type: string, slug: string, title: string}>
     */
    private function computeRelatedLinks(string $targetType, int $targetId, string $contentType, array $row): array
    {
        try {
            if ($targetType === 'resource') {
                return $this->relatedResourceLinks($targetId);
            }

            return $this->relatedArticleLinks($targetId, $row);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * @return array<int, array{content_type: string, slug: string, title: string}>
     */
    private function relatedResourceLinks(int $resourceId): array
    {
        $categoryIds = array_values(array_map('intval', Db::table('resource_category_rel')
            ->where('resource_id', $resourceId)
            ->column('category_id')));
        $tagIds = array_values(array_map('intval', Db::table('resource_tag_rel')
            ->where('resource_id', $resourceId)
            ->column('tag_id')));
        if ($categoryIds === [] && $tagIds === []) {
            return [];
        }

        $clauses = [];
        $clauseBindings = [];
        if ($categoryIds !== []) {
            $clauses[] = 'EXISTS (SELECT 1 FROM `resource_category_rel` rcr WHERE rcr.resource_id = cs.target_id AND rcr.category_id IN ('
                . implode(',', array_fill(0, count($categoryIds), '?')) . '))';
            $clauseBindings = array_merge($clauseBindings, $categoryIds);
        }
        if ($tagIds !== []) {
            $clauses[] = 'EXISTS (SELECT 1 FROM `resource_tag_rel` rtr WHERE rtr.resource_id = cs.target_id AND rtr.tag_id IN ('
                . implode(',', array_fill(0, count($tagIds), '?')) . '))';
            $clauseBindings = array_merge($clauseBindings, $tagIds);
        }
        $sql = 'SELECT cs.content_type, cs.slug, cs.target_id, r.title, r.updated_at
                FROM `content_seo` cs
                INNER JOIN `resource` r ON r.resource_id = cs.target_id
                WHERE cs.target_type = ? AND cs.content_type = ? AND cs.noindex = 0
                  AND r.status = ? AND cs.target_id <> ?
                  AND (' . implode(' OR ', $clauses) . ')
                  AND (EXISTS (SELECT 1 FROM `resource_channel` rc WHERE rc.resource_id = r.resource_id AND rc.is_visible = 1 AND rc.channel = \'web\')
                       OR (NOT EXISTS (SELECT 1 FROM `resource_channel` rc0 WHERE rc0.resource_id = r.resource_id)
                           AND JSON_CONTAINS(COALESCE(r.extra, JSON_OBJECT()), JSON_QUOTE(\'web\'), \'$.channels\')))
                ORDER BY r.updated_at DESC
                LIMIT 30';
        $params = array_merge(['resource', 'resource', 'published', $resourceId], $clauseBindings);
        $rows = Db::query($sql, $params);
        if ($rows === []) {
            return [];
        }

        $candidateIds = array_values(array_unique(array_map(fn ($r) => (int) $r['target_id'], $rows)));
        $catMap = [];
        foreach (Db::table('resource_category_rel')->whereIn('resource_id', $candidateIds)->field('resource_id,category_id')->select()->toArray() as $rel) {
            $catMap[(int) $rel['resource_id']][] = (int) $rel['category_id'];
        }
        $tagMap = [];
        foreach (Db::table('resource_tag_rel')->whereIn('resource_id', $candidateIds)->field('resource_id,tag_id')->select()->toArray() as $rel) {
            $tagMap[(int) $rel['resource_id']][] = (int) $rel['tag_id'];
        }
        $scored = [];
        foreach ($rows as $row) {
            $rid = (int) $row['target_id'];
            $score = count(array_intersect($categoryIds, $catMap[$rid] ?? []))
                + count(array_intersect($tagIds, $tagMap[$rid] ?? []));
            $scored[] = [
                'score' => $score,
                'updated_at' => (string) ($row['updated_at'] ?? ''),
                'item' => [
                    'content_type' => (string) $row['content_type'],
                    'slug'         => (string) $row['slug'],
                    'title'        => $this->cleanInline((string) $row['title']),
                ],
            ];
        }
        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            return strcmp($b['updated_at'], $a['updated_at']);
        });

        return array_map(fn ($item) => $item['item'], array_slice($scored, 0, self::RELATED_LINKS_MAX));
    }

    /**
     * @return array<int, array{content_type: string, slug: string, title: string}>
     */
    private function relatedArticleLinks(int $articleId, array $row): array
    {
        $categoryId = isset($row['category_id']) && $row['category_id'] !== null ? (int) $row['category_id'] : null;
        $tags = $this->decodeStringList($row['tags'] ?? null);
        if ($categoryId === null && $tags === []) {
            return [];
        }
        $clauses = [];
        $bindings = [];
        if ($categoryId !== null) {
            $clauses[] = 'a.category_id = ?';
            $bindings[] = $categoryId;
        }
        foreach ($tags as $tag) {
            $clauses[] = 'JSON_CONTAINS(COALESCE(a.tags, JSON_ARRAY()), JSON_QUOTE(?))';
            $bindings[] = $tag;
        }
        $sql = 'SELECT cs.content_type, cs.slug, cs.target_id, a.title, a.updated_at
                FROM `content_seo` cs
                INNER JOIN `article` a ON a.article_id = cs.target_id
                WHERE cs.target_type = ? AND cs.content_type IN (\'article\', \'weekly\') AND cs.noindex = 0
                  AND a.status = ? AND cs.target_id <> ?
                  AND (' . implode(' OR ', $clauses) . ')
                ORDER BY a.updated_at DESC
                LIMIT 30';
        $params = array_merge(['article', 'published', $articleId], $bindings);
        $rows = Db::query($sql, $params);
        if ($rows === []) {
            return [];
        }

        $candidateIds = array_values(array_unique(array_map(fn ($r) => (int) $r['target_id'], $rows)));
        $articleRows = Db::table('article')->whereIn('article_id', $candidateIds)->field('article_id,category_id,tags')->select()->toArray();
        $info = [];
        foreach ($articleRows as $aRow) {
            $info[(int) $aRow['article_id']] = [
                'category_id' => isset($aRow['category_id']) && $aRow['category_id'] !== null ? (int) $aRow['category_id'] : null,
                'tags'        => $this->decodeStringList($aRow['tags'] ?? null),
            ];
        }
        $scored = [];
        foreach ($rows as $r) {
            $aid = (int) $r['target_id'];
            $sharedTags = count(array_intersect($tags, $info[$aid]['tags'] ?? []));
            $sameCategory = $categoryId !== null && ($info[$aid]['category_id'] ?? null) === $categoryId ? 2 : 0;
            $scored[] = [
                'score' => $sameCategory + $sharedTags,
                'updated_at' => (string) ($r['updated_at'] ?? ''),
                'item' => [
                    'content_type' => (string) $r['content_type'],
                    'slug'         => (string) $r['slug'],
                    'title'        => $this->cleanInline((string) $r['title']),
                ],
            ];
        }
        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            return strcmp($b['updated_at'], $a['updated_at']);
        });

        return array_map(fn ($item) => $item['item'], array_slice($scored, 0, self::RELATED_LINKS_MAX));
    }

    private function resolveAuthorName(string $targetType, int $targetId, array $metadata, string $brand): string
    {
        if (isset($metadata['author']) && is_scalar($metadata['author'])) {
            $author = $this->cleanInline((string) $metadata['author']);
            if ($author !== '') {
                return mb_substr($author, 0, 128);
            }
        }
        if ($targetType === 'resource') {
            $createdBy = (int) Db::table('resource_owner')->where('resource_id', $targetId)->value('created_by');
            if ($createdBy > 0) {
                $displayName = trim((string) Db::table('admin_profile')->where('admin_id', $createdBy)->value('display_name'));
                if ($displayName !== '') {
                    return mb_substr($displayName, 0, 128);
                }
            }
        }

        return $brand;
    }

    /**
     * @return array{0: string, 1: string} [og_image_key, og_image_source]
     */
    private function buildOgImage(string $targetType, array $row, string $title, string $contentType, string $brand): array
    {
        $coverKey = '';
        if ($targetType === 'article') {
            $coverKey = trim((string) ($row['cover_key'] ?? ''));
        } else {
            $coverKey = trim((string) ($row['preview_key'] ?? ''));
            if ($coverKey === '') {
                $resourceId = (int) ($row['resource_id'] ?? 0);
                $assetKey = Db::table('resource_asset')
                    ->where('resource_id', $resourceId)
                    ->whereIn('status', ['ready'])
                    ->where(function ($q) {
                        $q->where('role', 'preview')->whereOr('kind', 'thumb');
                    })
                    ->order('sort', 'asc')
                    ->order('asset_id', 'asc')
                    ->value('storage_key');
                if (is_string($assetKey)) {
                    $coverKey = trim($assetKey);
                }
            }
        }
        if ($coverKey !== '') {
            // 公开 WEB 对象 key 占位：实际转存由 web 构建侧完成，绝不落私有桶原始 key
            return ['og/cover/' . substr(sha1($coverKey), 0, 24) . '.png', 'cover'];
        }
        $templateSeed = $title . '|' . $contentType . '|' . $brand;

        return ['og/template/' . substr(sha1($templateSeed), 0, 24) . '.png', 'template'];
    }

    // ============================================================
    // 4. slug / canonical
    // ============================================================

    public function generateAutoSlug(
        string $contentType,
        int $targetId,
        string $title,
        ?string $issueNo = null,
        int $suffixOffset = 0
    ): string {
        $base = $this->slugifyTitle($title);
        if (mb_strlen($base) < self::SLUG_MIN_LENGTH) {
            if ($contentType === 'weekly' && $issueNo !== null && trim($issueNo) !== '') {
                $normalizedIssue = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($issueNo))), '-');
                if ($normalizedIssue !== '') {
                    $base = 'w-' . $normalizedIssue;
                } else {
                    $base = 'w-' . $targetId;
                }
            } elseif ($contentType === 'article') {
                $base = 'a-' . $targetId;
            } elseif ($contentType === 'weekly') {
                $base = 'w-' . $targetId;
            } else {
                $base = 'r-' . $targetId;
            }
        }
        $base = $this->sanitizeSlugBase($base, 80);
        $candidates = [];
        $maxSuffix = (int) config('seo.slug.max_suffix', 9);
        if ($maxSuffix < 1) {
            $maxSuffix = 9;
        }
        $targetType = $contentType === 'resource' ? 'resource' : 'article';
        if ($suffixOffset === 0 && !$this->isSlugTaken($base, $targetType, $targetId)) {
            return $base;
        }
        $start = max(2, $suffixOffset + 1);
        for ($i = $start; $i <= $maxSuffix; $i++) {
            $candidates[] = $base . '-' . $i;
        }
        $candidates[] = $this->sanitizeSlugBase($base, self::SLUG_MAX_LENGTH - strlen((string) $targetId) - 1) . '-' . $targetId;
        for ($i = $maxSuffix + 1; $i <= $maxSuffix + 10; $i++) {
            $candidates[] = $base . '-' . $i;
        }
        foreach ($candidates as $candidate) {
            $candidate = $this->fitSlugLength($candidate);
            if (mb_strlen($candidate) < self::SLUG_MIN_LENGTH) {
                continue;
            }
            if (!$this->isSlugTaken($candidate, $targetType, $targetId)) {
                return $candidate;
            }
        }

        return $this->fitSlugLength($base . '-' . $targetId . '-' . substr(sha1((string) microtime(true)), 0, 6));
    }

    private function slugifyTitle(string $title): string
    {
        $lower = strtolower($this->cleanInline($title));
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', $lower);

        return trim($slug, '-');
    }

    private function sanitizeSlugBase(string $slug, int $maxLength): string
    {
        $slug = trim($slug, '-');
        if (mb_strlen($slug) > $maxLength) {
            $slug = rtrim(mb_substr($slug, 0, $maxLength), '-');
        }
        if (mb_strlen($slug) < self::SLUG_MIN_LENGTH) {
            $slug = trim($slug . '-item', '-');
        }

        return $slug;
    }

    private function fitSlugLength(string $slug): string
    {
        if (mb_strlen($slug) > self::SLUG_MAX_LENGTH) {
            $slug = rtrim(mb_substr($slug, 0, self::SLUG_MAX_LENGTH), '-');
        }

        return $slug;
    }

    private function isSlugTaken(string $slug, string $targetType, int $targetId): bool
    {
        $row = Db::table('content_seo')
            ->where('slug', $slug)
            ->where(function ($q) use ($targetType, $targetId) {
                $q->where('target_type', '<>', $targetType)->whereOr('target_id', '<>', $targetId);
            })
            ->find();

        return $row !== null;
    }

    public function buildCanonicalPath(string $contentType, string $slug): string
    {
        $prefix = $contentType === 'resource' ? 'resources' : ($contentType === 'weekly' ? 'weeklies' : 'articles');
        $slug = strtolower(trim($slug, '/'));

        return '/' . $prefix . '/' . $slug;
    }

    /**
     * 公开列表 `slug` 查询参数校验（格式非法 422/40001 字段 slug）。
     */
    public static function normalizeSlugQuery(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (!is_string($raw)) {
            InputValidator::failField('slug', 'slug 格式非法');
        }
        $slug = trim($raw);
        if ($slug === '') {
            return null;
        }
        if (mb_strlen($slug) < self::SLUG_MIN_LENGTH || mb_strlen($slug) > self::SLUG_MAX_LENGTH
            || preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            InputValidator::failField('slug', 'slug 格式非法');
        }

        return $slug;
    }

    // ============================================================
    // 5. 读取与格式化（管理端 SeoProfile / C 端 SeoMeta）
    // ============================================================

    /**
     * 批量读取目标 content_seo 行。
     *
     * @param int[] $targetIds
     * @return array<int, array<string, mixed>>
     */
    public function loadRowsByTargetIds(string $targetType, array $targetIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $targetIds)));
        if ($ids === []) {
            return [];
        }
        $rows = Db::table('content_seo')
            ->where('target_type', $targetType)
            ->whereIn('target_id', $ids)
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['target_id']] = $row;
        }

        return $map;
    }

    /**
     * 管理端批量 SeoProfile（无档案返回 null）。
     *
     * @param int[] $targetIds
     * @return array<int, array<string, mixed>|null>
     */
    public function adminProfileMap(string $targetType, array $targetIds): array
    {
        $rows = $this->loadRowsByTargetIds($targetType, $targetIds);
        $map = [];
        foreach ($targetIds as $id) {
            $id = (int) $id;
            $map[$id] = isset($rows[$id]) ? $this->formatAdminProfile($rows[$id]) : null;
        }

        return $map;
    }

    /**
     * C 端批量公开字段（slug + SeoMeta）；未生成时为 null。
     *
     * @param int[] $targetIds
     * @return array<int, array{slug: string|null, seo: array<string, mixed>|null}>
     */
    public function publicProfileMap(string $targetType, array $targetIds): array
    {
        $rows = $this->loadRowsByTargetIds($targetType, $targetIds);
        $map = [];
        foreach ($targetIds as $id) {
            $id = (int) $id;
            if (!isset($rows[$id])) {
                $map[$id] = ['slug' => null, 'seo' => null];
                continue;
            }
            $map[$id] = [
                'slug' => (string) $rows[$id]['slug'],
                'seo'  => $this->formatPublicMeta($rows[$id]),
            ];
        }

        return $map;
    }

    /**
     * 管理端 SeoProfile（只读，不暴露 override 原始 JSON/内部字段）。
     *
     * @return array<string, mixed>
     */
    public function formatAdminProfile(array $row): array
    {
        $override = $this->decodeOverride($row['override'] ?? null);
        $overriddenFields = array_values(array_intersect(self::OVERRIDE_FIELDS, array_keys($override)));
        $ogKey = trim((string) ($row['og_image_key'] ?? ''));

        return [
            'slug'                => (string) $row['slug'],
            'seo_title'           => (string) ($row['seo_title'] ?? ''),
            'seo_description'     => (string) ($row['seo_description'] ?? ''),
            'summary'             => (string) ($row['summary'] ?? ''),
            'key_points'          => $this->decodeStringList($row['key_points'] ?? null),
            'related_links'       => $this->decodeRelatedLinks($row['related_links'] ?? null),
            'author_name'         => (string) ($row['author_name'] ?? ''),
            'source_name'         => (string) ($row['source_name'] ?? ''),
            'source_url'          => (string) ($row['source_url'] ?? '') !== '' ? (string) $row['source_url'] : null,
            'og_image_key'        => $ogKey !== '' ? $ogKey : null,
            'og_image_url'        => $ogKey !== '' ? $this->buildOgImageUrl($ogKey) : $this->defaultOgImageUrl(),
            'og_image_source'     => (string) ($row['og_image_source'] ?? 'template'),
            'canonical_path'      => (string) ($row['canonical_path'] ?? ''),
            'noindex'             => (int) ($row['noindex'] ?? 0) === 1,
            'content_updated_at'  => isset($row['content_updated_at']) && $row['content_updated_at'] !== null
                ? TimeFormat::rfc3339((string) $row['content_updated_at'])
                : null,
            'seo_generated_at'    => isset($row['seo_generated_at']) && $row['seo_generated_at'] !== null
                ? TimeFormat::rfc3339((string) $row['seo_generated_at'])
                : null,
            'seo_version'         => max(1, (int) ($row['seo_version'] ?? 1)),
            'overridden_fields'   => $overriddenFields,
            'override_updated_at' => isset($row['override_updated_at']) && $row['override_updated_at'] !== null
                ? TimeFormat::rfc3339((string) $row['override_updated_at'])
                : null,
        ];
    }

    /**
     * C 端 SeoMeta（只返回生效公开值；不含 override/seo_version/og_image_key/内部字段）。
     *
     * @return array<string, mixed>
     */
    public function formatPublicMeta(array $row): array
    {
        $ogKey = trim((string) ($row['og_image_key'] ?? ''));
        $summary = (string) ($row['summary'] ?? '');
        $author = (string) ($row['author_name'] ?? '');
        $sourceName = (string) ($row['source_name'] ?? '');
        $sourceUrl = (string) ($row['source_url'] ?? '');

        return [
            'seo_title'          => (string) ($row['seo_title'] ?? ''),
            'seo_description'    => (string) ($row['seo_description'] ?? ''),
            'summary'             => $summary !== '' ? $summary : null,
            'key_points'          => $this->decodeStringList($row['key_points'] ?? null),
            'related_links'       => $this->decodeRelatedLinks($row['related_links'] ?? null),
            'author_name'         => $author !== '' ? $author : null,
            'source_name'         => $sourceName !== '' ? $sourceName : null,
            'source_url'          => $sourceUrl !== '' ? $sourceUrl : null,
            'canonical_path'      => (string) ($row['canonical_path'] ?? ''),
            'og_image_url'        => $ogKey !== '' ? $this->buildOgImageUrl($ogKey) : $this->defaultOgImageUrl(),
            'noindex'             => (int) ($row['noindex'] ?? 0) === 1,
            'content_updated_at'  => isset($row['content_updated_at']) && $row['content_updated_at'] !== null
                ? TimeFormat::rfc3339((string) $row['content_updated_at'])
                : null,
        ];
    }

    private function buildOgImageUrl(string $ogImageKey): ?string
    {
        $base = $this->ogImageBaseUrl();
        if ($base !== '') {
            return $base . '/' . ltrim($ogImageKey, '/');
        }

        return $this->defaultOgImageUrl();
    }

    private function defaultOgImageUrl(): ?string
    {
        $fallback = trim((string) config('seo.default_og_image_url', ''));

        return $fallback !== '' ? $fallback : null;
    }

    // ============================================================
    // 6. 渠道可见性辅助与配置读取
    // ============================================================

    /**
     * 资源是否已发布且对 WEB 渠道可见（resource_channel web/web 可见，或旧数据 extra.channels 含 web）。
     */
    public function isResourceWebVisible(array $resourceRow): bool
    {
        if ((string) ($resourceRow['status'] ?? '') !== 'published') {
            return false;
        }
        $resourceId = (int) ($resourceRow['resource_id'] ?? 0);
        if ($resourceId <= 0) {
            return false;
        }
        $webRow = Db::table('resource_channel')
            ->where('resource_id', $resourceId)
            ->where('channel', 'web')
            ->where('platform', 'web')
            ->find();
        if ($webRow !== null) {
            return (int) $webRow['is_visible'] === 1;
        }
        $hasChannels = (int) Db::table('resource_channel')->where('resource_id', $resourceId)->count() > 0;
        if ($hasChannels) {
            return false;
        }
        $extra = $this->decodeArray($resourceRow['extra'] ?? null);
        $channels = $extra['channels'] ?? null;

        return is_array($channels) && in_array('web', $channels, true);
    }

    public function brandName(): string
    {
        $brand = trim((string) config('seo.brand_name', ''));

        return $brand !== '' ? $brand : '星辰微库';
    }

    public function siteUrl(): string
    {
        return rtrim(trim((string) config('seo.site_url', '')), '/');
    }

    private function ogImageBaseUrl(): string
    {
        $base = rtrim(trim((string) config('seo.og_image_base_url', '')), '/');
        if ($base === '') {
            $base = $this->siteUrl();
        }

        return $base;
    }

    // ============================================================
    // 7. 内部工具
    // ============================================================

    private function loadSourceRow(string $targetType, int $targetId): array
    {
        $table = $targetType === 'resource' ? 'resource' : 'article';
        $pk = $targetType === 'resource' ? 'resource_id' : 'article_id';
        $row = Db::table($table)->where($pk, $targetId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, $targetType === 'resource' ? '资源不存在' : '资讯不存在');
        }

        return $row;
    }

    private function contentTypeOf(string $targetType, array $row): string
    {
        if ($targetType === 'resource') {
            return 'resource';
        }

        return (string) ($row['type'] ?? 'article') === 'weekly' ? 'weekly' : 'article';
    }

    private function typeLabel(string $targetType, string $contentType, string $rawType): string
    {
        if ($targetType === 'resource') {
            return self::RESOURCE_TYPE_LABELS[$rawType] ?? '资源';
        }

        return $contentType === 'weekly' ? '周报' : '资讯';
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeOverride(mixed $raw): array
    {
        $decoded = $this->decodeArray($raw);
        $out = [];
        foreach (self::OVERRIDE_FIELDS as $field) {
            if (array_key_exists($field, $decoded) && $decoded[$field] !== null) {
                $out[$field] = $decoded[$field];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private function normalizeOverrideOrder(array $override): array
    {
        $ordered = [];
        foreach (self::OVERRIDE_FIELDS as $field) {
            if (array_key_exists($field, $override) && $override[$field] !== null) {
                $ordered[$field] = $override[$field];
            }
        }

        return $ordered;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function overrideEquals(array $a, array $b): bool
    {
        $aNorm = $this->normalizeOverrideOrder($a);
        $bNorm = $this->normalizeOverrideOrder($b);
        ksort($aNorm);
        ksort($bNorm);

        return json_encode($aNorm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            === json_encode($bNorm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function cleanInline(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);
        $text = (string) preg_replace('/[\s\x{00A0}\x{3000}]+/u', ' ', $text);

        return trim($text);
    }

    /**
     * 截断规则：<=limit 原样返回；超长保留 limit-1 字符，优先退到最近空白/标点后加 …。
     */
    private function truncateText(string $text, int $limit): string
    {
        $text = trim($text);
        if ($limit <= 0 || mb_strlen($text) <= $limit) {
            return $text;
        }
        $cut = mb_substr($text, 0, max(1, $limit - 1));
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace >= (int) floor(mb_strlen($cut) * 0.6)) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }
        $cut = rtrim($cut, " \t\n\r\0\x0B,，、;；:：");

        return $cut . '…';
    }

    private function plainTextFromMarkdown(string $markdown): string
    {
        $text = $markdown;
        $text = (string) preg_replace('/```[\s\S]*?```/u', ' ', $text);
        $text = (string) preg_replace('/`([^`]*)`/u', '$1', $text);
        $text = (string) preg_replace('/!\[([^\]]*)\]\([^\)]*\)/u', '$1', $text);
        $text = (string) preg_replace('/\[([^\]]*)\]\([^\)]*\)/u', '$1', $text);
        $text = (string) preg_replace('/<[^>]+>/u', ' ', $text);
        $text = (string) preg_replace('/^\s{0,3}#{1,6}\s+/mu', '', $text);
        $text = (string) preg_replace('/^\s{0,3}(?:[-*+]|\d+\.)\s+/mu', '', $text);
        $text = (string) preg_replace('/(\*\*|__|\*|_|~~)/u', '', $text);

        return $this->cleanInline($text);
    }

    private function stripMarkdownInline(string $text): string
    {
        $text = (string) preg_replace('/\[([^\]]*)\]\([^\)]*\)/u', '$1', $text);
        $text = (string) preg_replace('/[`*_~]+/u', '', $text);

        return $text;
    }

    /**
     * @return string[]
     */
    private function extractSentences(string $text): array
    {
        $text = $this->cleanInline($text);
        if ($text === '') {
            return [];
        }
        $parts = preg_split('/(?<=[。！？!?])|\s*\|\s*/u', $text) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $sentence = $this->cleanInline((string) $part);
            if (mb_strlen($sentence) >= 4) {
                $out[] = $sentence;
            }
        }

        return $out;
    }

    private function metadataDescription(array $metadata): string
    {
        $parts = [];
        foreach (['author' => '作者', 'publisher' => '出品方', 'language' => '语言'] as $key => $label) {
            if (isset($metadata[$key]) && is_scalar($metadata[$key])) {
                $value = $this->cleanInline((string) $metadata[$key]);
                if ($value !== '') {
                    $parts[] = $label . '：' . $value;
                }
            }
        }

        return implode('，', $parts);
    }

    /**
     * @return string[]
     */
    private function decodeStringList(mixed $raw): array
    {
        if (is_array($raw)) {
            $values = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $values = is_array($decoded) ? $decoded : [];
        } else {
            $values = [];
        }
        $out = [];
        foreach ($values as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        return array_values($out);
    }

    /**
     * @return array<int, array{content_type: string, slug: string, title: string}>
     */
    private function decodeRelatedLinks(mixed $raw): array
    {
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $items = is_array($decoded) ? $decoded : [];
        } else {
            $items = [];
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $contentType = (string) ($item['content_type'] ?? '');
            $slug = (string) ($item['slug'] ?? '');
            $title = (string) ($item['title'] ?? '');
            if (!in_array($contentType, self::CONTENT_TYPE_ENUM, true) || $slug === '' || $title === '') {
                continue;
            }
            $out[] = [
                'content_type' => $contentType,
                'slug'         => $slug,
                'title'        => $title,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeArray(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private function encodeJson(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? null : $encoded;
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }
}
