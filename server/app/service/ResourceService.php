<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\LinkWhitelist;
use app\support\TimeFormat;
use think\facade\Db;

class ResourceService
{
    private LinkWhitelist $linkWhitelist;
    private UploadService $uploadService;

    public function __construct(?LinkWhitelist $linkWhitelist = null, ?UploadService $uploadService = null)
    {
        $this->linkWhitelist = $linkWhitelist ?? LinkWhitelist::fromSetting();
        $this->uploadService = $uploadService ?? new UploadService();
    }

    public const TYPE_ENUM = [
        'book', 'course', 'video', 'audio', 'document', 'image',
        'software', 'archive', 'dataset', 'template', 'link', 'pan',
    ];
    public const STORAGE_KIND_ENUM = ['hosted', 'link_only'];
    public const ACCESS_MODE_ENUM = ['free', 'membership', 'single_purchase', 'both'];
    public const STATUS_ENUM = ['draft', 'published', 'offline', 'takedown_pending', 'takedown', 'blocked'];
    public const LICENSE_TYPE_ENUM = ['original', 'authorized', 'cc', 'public_domain', 'external_unverified'];
    public const LICENSE_STATUS_ENUM = ['valid', 'expired', 'pending', 'unknown'];
    public const STORAGE_PROVIDER_ENUM = ['cos', 'local', 'oss', 'qiniu'];
    public const SOURCE_TYPE_ENUM = ['import_biji'];
    public const ASSET_ROLE_ENUM = ['main', 'preview', 'attachment', 'package'];
    public const ASSET_KIND_ENUM = ['thumb', 'sample', 'transcode', 'ocr', 'source_zip'];

    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField,
        string $sortDir,
        array $context
    ): array {
        $sortMap = [
            'resource_id' => 'resource_id',
            'updated_at'  => 'updated_at',
            'created_at'  => 'created_at',
            'price'       => 'price',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('resource');
        $keyword = $filters['keyword'] ?? '';
        if (!is_string($keyword)) {
            InputValidator::failField('keyword', 'keyword 必须为字符串');
        }
        $keyword = trim($keyword);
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
        $storageKind = $filters['storage_kind'] ?? '';
        if ($storageKind !== null && $storageKind !== '') {
            $query->where('storage_kind', InputValidator::enumValue('storage_kind', $storageKind, self::STORAGE_KIND_ENUM));
        }
        $accessMode = $filters['access_mode'] ?? '';
        if ($accessMode !== null && $accessMode !== '') {
            $query->where('access_mode', InputValidator::enumValue('access_mode', $accessMode, self::ACCESS_MODE_ENUM));
        }
        $sourceType = $filters['source_type'] ?? '';
        if ($sourceType !== null && $sourceType !== '') {
            $query->where('source_type', InputValidator::enumValue('source_type', $sourceType, self::SOURCE_TYPE_ENUM));
        }
        $categoryId = $filters['category_id'] ?? null;
        if ($categoryId !== null && $categoryId !== '') {
            $cid = InputValidator::intValue('category_id', $categoryId, 1);
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `resource_category_rel` rcr WHERE rcr.resource_id = `resource`.`resource_id` AND rcr.category_id = ?)',
                [$cid]
            );
        }
        $tagId = $filters['tag_id'] ?? null;
        if ($tagId !== null && $tagId !== '') {
            $tid = InputValidator::intValue('tag_id', $tagId, 1);
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `resource_tag_rel` rtr WHERE rtr.resource_id = `resource`.`resource_id` AND rtr.tag_id = ?)',
                [$tid]
            );
        }

        $mpVisibleFilter = ContentVisibilityService::parseBoolFilter($filters['mp_visible'] ?? null, 'mp_visible');
        if ($mpVisibleFilter !== null) {
            (new ContentVisibilityService())->applyResourceMpVisibleFilter($query, $mpVisibleFilter);
        }

        $scope = $this->scopeOf($context);
        $adminId = $this->adminIdOf($context);
        if ($scope === 'all') {
            // 全部范围
        } elseif ($scope === 'self') {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `resource_owner` ro WHERE ro.resource_id = `resource`.`resource_id` AND ro.created_by = ?)',
                [$adminId]
            );
        } elseif ($scope === 'category') {
            $allowedIds = $this->allowedCategoryIds($context);
            if ($allowedIds === []) {
                return ['list' => [], 'total' => 0, 'page' => $page, 'page_size' => $pageSize];
            }
            $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM `resource_category_rel` rcr WHERE rcr.resource_id = `resource`.`resource_id` AND rcr.category_id IN (' . $placeholders . '))',
                $allowedIds
            );
        } else {
            return ['list' => [], 'total' => 0, 'page' => $page, 'page_size' => $pageSize];
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->hydrateResources($rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function get(int $resourceId, array $context): array
    {
        $row = $this->findRow($resourceId);
        $this->assertAccess($row, $context);

        return $this->hydrateResources([$row])[0];
    }

    public function create(array $data, array $context): array
    {
        $type = InputValidator::requireEnum($data, 'type', self::TYPE_ENUM);
        $title = InputValidator::requireString($data, 'title', 255);
        $storageKind = InputValidator::requireEnum($data, 'storage_kind', self::STORAGE_KIND_ENUM);
        $accessMode = InputValidator::requireEnum($data, 'access_mode', self::ACCESS_MODE_ENUM);

        $subtitle = InputValidator::optionalString($data, 'subtitle', 255, true, '') ?? '';
        $summary = InputValidator::optionalString($data, 'summary', 0, false, null);
        $format = InputValidator::optionalString($data, 'format', 32, true, '') ?? '';
        $sizeBytes = array_key_exists('size_bytes', $data) && $data['size_bytes'] !== null
            ? InputValidator::intValue('size_bytes', $data['size_bytes'], 0)
            : 0;
        $storageKey = InputValidator::optionalString($data, 'storage_key', 512, true, '') ?? '';
        $storageProvider = $this->nullableEnum($data, 'storage_provider', self::STORAGE_PROVIDER_ENUM);
        $bucket = InputValidator::optionalString($data, 'bucket', 64, true, '') ?? '';
        $region = InputValidator::optionalString($data, 'region', 64, true, '') ?? '';
        $checksum = $this->checksumField($data, 'checksum_sha256');
        $previewKey = InputValidator::optionalString($data, 'preview_key', 512, true, '') ?? '';
        $metadata = InputValidator::jsonObject($data, 'metadata');
        $licenseType = $this->nullableEnum($data, 'license_type', self::LICENSE_TYPE_ENUM) ?: 'original';
        $licenseStatus = $this->nullableEnum($data, 'license_status', self::LICENSE_STATUS_ENUM) ?: 'unknown';
        $licenseExpireAt = array_key_exists('license_expire_at', $data) && $data['license_expire_at'] !== null
            ? InputValidator::dateTime('license_expire_at', $data['license_expire_at'])
            : null;
        $sourceType = InputValidator::optionalString($data, 'source_type', 32, true, '') ?? '';
        $sourceRef = InputValidator::optionalString($data, 'source_ref', 512, true, '') ?? '';
        $versionOf = array_key_exists('version_of', $data) && $data['version_of'] !== null
            ? InputValidator::intValue('version_of', $data['version_of'], 1)
            : null;
        $isPaid = array_key_exists('is_paid', $data) && $data['is_paid'] !== null
            ? InputValidator::boolValue('is_paid', $data['is_paid'])
            : false;
        $priceCents = array_key_exists('price_cents', $data) && $data['price_cents'] !== null
            ? InputValidator::intValue('price_cents', $data['price_cents'], 0, 9999999999)
            : 0;
        $extra = InputValidator::jsonObject($data, 'extra');

        $categoryIds = [];
        if (array_key_exists('category_ids', $data) && $data['category_ids'] !== null) {
            $categoryIds = InputValidator::intList('category_ids', $data['category_ids']);
            $this->assertCategoryIdsExist($categoryIds);
        }
        $tagIds = [];
        if (array_key_exists('tag_ids', $data) && $data['tag_ids'] !== null) {
            $tagIds = InputValidator::intList('tag_ids', $data['tag_ids']);
            $this->assertTagIdsExist($tagIds);
        }
        $assets = [];
        if (array_key_exists('assets', $data) && $data['assets'] !== null) {
            $assets = $this->normalizeAssets($data['assets']);
        }

        if ($storageKind === 'link_only') {
            if ($sizeBytes !== 0) {
                InputValidator::failField('size_bytes', 'link_only 资源 size_bytes 必须为 0');
            }
            $storageKey = '';
            $this->linkWhitelist->assertExtraAllowed($extra);
        }
        $assets = $this->assertAssetsVerified($assets);

        $seoService = new SeoService();
        [$seoOverridePresent, $seoOverride] = $seoService->parseOverrideInput($data);

        $now = date('Y-m-d H:i:s');
        $insert = [
            'type'             => $type,
            'extra'            => $this->encodeJson($extra),
            'format'           => $format,
            'title'            => $title,
            'subtitle'         => $subtitle,
            'summary'          => $summary,
            'size_bytes'       => $sizeBytes,
            'storage_kind'     => $storageKind,
            'storage_key'      => $storageKey,
            'storage_provider' => $storageProvider ?? '',
            'bucket'           => $bucket,
            'region'           => $region,
            'checksum_sha256'  => $checksum,
            'preview_key'      => $previewKey,
            'metadata'         => $this->encodeJson($metadata),
            'license_type'     => $licenseType,
            'license_status'   => $licenseStatus,
            'license_expire_at' => $licenseExpireAt,
            'source_type'      => $sourceType,
            'source_ref'       => $sourceRef,
            'version'          => 1,
            'version_of'       => $versionOf,
            'is_paid'          => $isPaid ? 1 : 0,
            'price'            => InputValidator::decimalFromCents($priceCents),
            'access_mode'      => $accessMode,
            'status'           => 'draft',
            'created_at'       => $now,
            'updated_at'       => $now,
        ];

        $actorId = $this->adminIdOf($context);
        Db::startTrans();
        try {
            $resourceId = (int) Db::table('resource')->insertGetId($insert);
            if ($resourceId <= 0) {
                throw new \RuntimeException('create resource failed');
            }
            Db::table('resource_owner')->insert([
                'resource_id' => $resourceId,
                'created_by'  => $actorId,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            foreach ($categoryIds as $categoryId) {
                Db::table('resource_category_rel')->insert([
                    'resource_id' => $resourceId,
                    'category_id' => $categoryId,
                    'created_at'  => $now,
                ]);
            }
            foreach ($tagIds as $tagId) {
                Db::table('resource_tag_rel')->insert([
                    'resource_id' => $resourceId,
                    'tag_id'      => $tagId,
                    'created_at'  => $now,
                ]);
            }
            foreach ($assets as $asset) {
                $asset['resource_id'] = $resourceId;
                $asset['status'] = 'ready';
                $asset['created_at'] = $now;
                $asset['updated_at'] = $now;
                Db::table('resource_asset')->insert($asset);
            }
            // 保存（草稿/更新）时生成/刷新 content_seo，不触发 WEB 构建事件
            $seoService->sync('resource', $resourceId, [
                'seo_override_present' => $seoOverridePresent,
                'seo_override'         => $seoOverride,
                'content_changed'      => true,
                'actor_id'             => $actorId,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $created = $this->getById($resourceId);
        (new AuditService())->write($actorId, 'resource.create', 'resource', (string) $resourceId, null, $created);

        return $created;
    }

    public function update(int $resourceId, array $data, array $context): array
    {
        $row = $this->findRow($resourceId);
        $this->assertAccess($row, $context);
        $before = $this->hydrateResources([$row])[0];
        $actorId = $this->adminIdOf($context);

        if (array_key_exists('version', $data)) {
            $expectedVersion = InputValidator::intValue('version', $data['version'], 1);
            if ($expectedVersion !== (int) $row['version']) {
                throw new BusinessException(409, 40902, '资源版本已变化，请刷新后重试');
            }
        }
        if (array_key_exists('status', $data)) {
            InputValidator::failField('status', '状态字段不可直接修改');
        }

        $updates = [];
        $categoryIds = null;
        $tagIds = null;
        $assets = null;

        if (array_key_exists('title', $data)) {
            $updates['title'] = InputValidator::requireString($data, 'title', 255);
        }
        if (array_key_exists('subtitle', $data)) {
            $updates['subtitle'] = InputValidator::optionalString($data, 'subtitle', 255, true, '') ?? '';
        }
        if (array_key_exists('summary', $data)) {
            $updates['summary'] = InputValidator::optionalString($data, 'summary', 0, false, null);
        }
        if (array_key_exists('type', $data)) {
            $updates['type'] = InputValidator::requireEnum($data, 'type', self::TYPE_ENUM);
        }
        if (array_key_exists('format', $data)) {
            $updates['format'] = InputValidator::optionalString($data, 'format', 32, true, '') ?? '';
        }
        if (array_key_exists('storage_kind', $data)) {
            $updates['storage_kind'] = InputValidator::requireEnum($data, 'storage_kind', self::STORAGE_KIND_ENUM);
        }
        if (array_key_exists('size_bytes', $data)) {
            $updates['size_bytes'] = $data['size_bytes'] === null
                ? 0
                : InputValidator::intValue('size_bytes', $data['size_bytes'], 0);
        }
        if (array_key_exists('storage_key', $data)) {
            $updates['storage_key'] = InputValidator::optionalString($data, 'storage_key', 512, true, '') ?? '';
        }
        if (array_key_exists('storage_provider', $data)) {
            $updates['storage_provider'] = $this->nullableEnum($data, 'storage_provider', self::STORAGE_PROVIDER_ENUM) ?? '';
        }
        if (array_key_exists('bucket', $data)) {
            $updates['bucket'] = InputValidator::optionalString($data, 'bucket', 64, true, '') ?? '';
        }
        if (array_key_exists('region', $data)) {
            $updates['region'] = InputValidator::optionalString($data, 'region', 64, true, '') ?? '';
        }
        if (array_key_exists('checksum_sha256', $data)) {
            $updates['checksum_sha256'] = $this->checksumField($data, 'checksum_sha256');
        }
        if (array_key_exists('preview_key', $data)) {
            $updates['preview_key'] = InputValidator::optionalString($data, 'preview_key', 512, true, '') ?? '';
        }
        if (array_key_exists('metadata', $data)) {
            $metadata = InputValidator::jsonObject($data, 'metadata');
            $updates['metadata'] = $this->encodeJson($metadata);
        }
        if (array_key_exists('license_type', $data)) {
            $updates['license_type'] = $this->nullableEnum($data, 'license_type', self::LICENSE_TYPE_ENUM) ?: 'original';
        }
        if (array_key_exists('license_status', $data)) {
            $updates['license_status'] = $this->nullableEnum($data, 'license_status', self::LICENSE_STATUS_ENUM) ?: 'unknown';
        }
        if (array_key_exists('license_expire_at', $data)) {
            $updates['license_expire_at'] = $data['license_expire_at'] === null
                ? null
                : InputValidator::dateTime('license_expire_at', $data['license_expire_at']);
        }
        if (array_key_exists('source_type', $data)) {
            $updates['source_type'] = InputValidator::optionalString($data, 'source_type', 32, true, '') ?? '';
        }
        if (array_key_exists('source_ref', $data)) {
            $updates['source_ref'] = InputValidator::optionalString($data, 'source_ref', 512, true, '') ?? '';
        }
        if (array_key_exists('version_of', $data)) {
            $updates['version_of'] = $data['version_of'] === null
                ? null
                : InputValidator::intValue('version_of', $data['version_of'], 1);
        }

        $priceChanged = false;
        $paidChanged = false;
        $modeChanged = false;
        if (array_key_exists('is_paid', $data)) {
            $newPaid = InputValidator::boolValue('is_paid', $data['is_paid']);
            if ($newPaid !== ((int) $row['is_paid'] === 1)) {
                $paidChanged = true;
            }
            $updates['is_paid'] = $newPaid ? 1 : 0;
        }
        if (array_key_exists('price_cents', $data)) {
            $newPriceCents = InputValidator::intValue('price_cents', $data['price_cents'], 0, 9999999999);
            if ($newPriceCents !== InputValidator::centsFromDecimal((string) ($row['price'] ?? '0.00'))) {
                $priceChanged = true;
            }
            $updates['price'] = InputValidator::decimalFromCents($newPriceCents);
        }
        if (array_key_exists('access_mode', $data)) {
            $newAccessMode = InputValidator::requireEnum($data, 'access_mode', self::ACCESS_MODE_ENUM);
            if ($newAccessMode !== (string) $row['access_mode']) {
                $modeChanged = true;
            }
            $updates['access_mode'] = $newAccessMode;
        }
        if ($priceChanged || $paidChanged || $modeChanged) {
            $permissions = $context['permissions'] ?? ($context['admin']['permissions'] ?? []);
            if (!is_array($permissions) || !in_array('resource.price', $permissions, true)) {
                throw new BusinessException(403, 40301, '修改价格或付费策略需要 resource.price 权限');
            }
            if (($data['confirm'] ?? false) !== true) {
                InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
            }
        }

        $effectiveExtra = $this->decodeJsonField($row['extra'] ?? null) ?? [];
        if (array_key_exists('extra', $data)) {
            $newExtra = InputValidator::jsonObject($data, 'extra');
            if ($newExtra === null) {
                $updates['extra'] = null;
                $effectiveExtra = [];
            } else {
                $merged = array_merge($effectiveExtra, $newExtra);
                $updates['extra'] = $this->encodeJson($merged);
                $effectiveExtra = $merged;
            }
        }
        if (array_key_exists('category_ids', $data)) {
            $categoryIds = InputValidator::intList('category_ids', $data['category_ids']);
            $this->assertCategoryIdsExist($categoryIds);
        }
        if (array_key_exists('tag_ids', $data)) {
            $tagIds = InputValidator::intList('tag_ids', $data['tag_ids']);
            $this->assertTagIdsExist($tagIds);
        }
        if (array_key_exists('assets', $data)) {
            $assets = $this->assertAssetsVerified($this->normalizeAssets($data['assets']));
        }

        $effectiveKind = $updates['storage_kind'] ?? (string) $row['storage_kind'];
        $effectiveSize = $updates['size_bytes'] ?? (int) $row['size_bytes'];
        if ($effectiveKind === 'link_only') {
            if ($effectiveSize !== 0) {
                InputValidator::failField('size_bytes', 'link_only 资源 size_bytes 必须为 0');
            }
            if (array_key_exists('storage_key', $updates) || array_key_exists('storage_kind', $updates)) {
                $updates['storage_key'] = '';
            }
            $this->linkWhitelist->assertExtraAllowed($effectiveExtra);
        }

        $seoService = new SeoService();
        [$seoOverridePresent, $seoOverride] = $seoService->parseOverrideInput($data);
        $contentChanged = $updates !== [] || $categoryIds !== null || $tagIds !== null || $assets !== null;
        $hasChanges = $contentChanged || $seoOverridePresent;
        if (!$hasChanges) {
            throw new BusinessException(422, 40001, '没有可更新字段');
        }

        $now = date('Y-m-d H:i:s');
        $newVersion = (int) $row['version'] + 1;
        $updates['version'] = $newVersion;
        $updates['updated_at'] = $now;
        $wasWebVisible = $seoService->isResourceWebVisible($row);

        Db::startTrans();
        try {
            Db::table('resource')->where('resource_id', $resourceId)->update($updates);
            if ($categoryIds !== null) {
                Db::table('resource_category_rel')->where('resource_id', $resourceId)->delete();
                foreach ($categoryIds as $categoryId) {
                    Db::table('resource_category_rel')->insert([
                        'resource_id' => $resourceId,
                        'category_id' => $categoryId,
                        'created_at'  => $now,
                    ]);
                }
            }
            if ($tagIds !== null) {
                Db::table('resource_tag_rel')->where('resource_id', $resourceId)->delete();
                foreach ($tagIds as $tagId) {
                    Db::table('resource_tag_rel')->insert([
                        'resource_id' => $resourceId,
                        'tag_id'      => $tagId,
                        'created_at'  => $now,
                    ]);
                }
            }
            if ($assets !== null) {
                Db::table('resource_asset')->where('resource_id', $resourceId)->delete();
                foreach ($assets as $asset) {
                    $asset['resource_id'] = $resourceId;
                    $asset['status'] = 'ready';
                    $asset['created_at'] = $now;
                    $asset['updated_at'] = $now;
                    Db::table('resource_asset')->insert($asset);
                }
            }

            $seoResult = $seoService->sync('resource', $resourceId, [
                'seo_override_present' => $seoOverridePresent,
                'seo_override'         => $seoOverride,
                'content_changed'      => $contentChanged,
                'actor_id'             => $actorId,
            ]);
            // 已发布且 WEB 可见资源的内容/覆盖变更写 outbox（改 slug 写 slug_change 携带 previous_slug）
            if ($wasWebVisible && ($contentChanged || $seoResult['override_changed'] || $seoResult['slug_changed'])) {
                $eventType = $seoResult['slug_changed'] ? 'slug_change' : 'update';
                (new WebPublishEventService())->record(
                    'resource',
                    'resource',
                    $resourceId,
                    $eventType,
                    [
                        'slug'            => (string) ($seoResult['row']['slug'] ?? ''),
                        'previous_slug'   => $seoResult['slug_changed'] ? (string) $seoResult['previous_slug'] : '',
                        'content_version' => (string) $newVersion,
                        'payload'         => ['reason' => 'resource.update'],
                    ]
                );
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $after = $this->getById($resourceId);
        (new AuditService())->write($actorId, 'resource.update', 'resource', (string) $resourceId, $before, $after);

        return $after;
    }

    public function delete(int $resourceId, array $context): void
    {
        $row = $this->findRow($resourceId);
        $this->assertAccess($row, $context);
        $status = (string) $row['status'];
        if (!in_array($status, ['draft', 'offline'], true)) {
            throw new BusinessException(409, 40902, '仅 draft/offline 状态资源允许删除');
        }
        if ((int) Db::table('entitlement')->where('resource_id', $resourceId)->count() > 0) {
            throw new BusinessException(409, 40902, '资源存在权益记录，禁止删除');
        }
        if ((int) Db::table('order')->where('biz_type', 'resource')->where('biz_id', $resourceId)->count() > 0) {
            throw new BusinessException(409, 40902, '资源存在订单引用，禁止删除');
        }
        $before = $this->hydrateResources([$row])[0];
        $actorId = $this->adminIdOf($context);

        Db::startTrans();
        try {
            Db::table('publish_task')->where('resource_id', $resourceId)->delete();
            Db::table('resource_channel')->where('resource_id', $resourceId)->delete();
            Db::table('resource_asset')->where('resource_id', $resourceId)->delete();
            Db::table('resource_category_rel')->where('resource_id', $resourceId)->delete();
            Db::table('resource_tag_rel')->where('resource_id', $resourceId)->delete();
            Db::table('resource_owner')->where('resource_id', $resourceId)->delete();
            Db::table('resource')->where('resource_id', $resourceId)->delete();
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        (new AuditService())->write($actorId, 'resource.delete', 'resource', (string) $resourceId, $before, null);
    }

    public function offline(int $resourceId, array $data, array $context): array
    {
        $row = $this->findRow($resourceId);
        $this->assertAccess($row, $context);
        if ((string) $row['status'] !== 'published') {
            throw new BusinessException(409, 40902, '仅 published 状态资源可下架');
        }
        $reason = InputValidator::optionalString($data, 'reason', 512, true, '') ?? '';
        $actorId = $this->adminIdOf($context);
        $before = $this->hydrateResources([$row])[0];

        $extra = $this->decodeJsonField($row['extra'] ?? null);
        if ($extra !== null) {
            $extra['channels'] = [];
        }
        $now = date('Y-m-d H:i:s');
        $seoService = new SeoService();
        $wasWebVisible = $seoService->isResourceWebVisible($row);
        $seoRow = $seoService->loadRowsByTargetIds('resource', [$resourceId])[$resourceId] ?? null;

        Db::startTrans();
        try {
            Db::table('resource')->where('resource_id', $resourceId)->update([
                'status'     => 'offline',
                'extra'      => $extra === null ? null : $this->encodeJson($extra),
                'updated_at' => $now,
            ]);
            Db::table('resource_channel')->where('resource_id', $resourceId)->update([
                'is_visible' => 0,
                'updated_at' => $now,
            ]);
            // 已发布且 WEB 可见资源下架同事务写 outbox offline 事件
            if ($wasWebVisible) {
                (new WebPublishEventService())->record(
                    'resource',
                    'resource',
                    $resourceId,
                    'offline',
                    [
                        'slug'            => $seoRow !== null ? (string) $seoRow['slug'] : '',
                        'content_version' => (string) ((int) $row['version']),
                        'payload'         => ['reason' => 'resource.offline'],
                    ]
                );
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $after = $this->getById($resourceId);
        $auditAfter = $after;
        $auditAfter['reason'] = $reason;
        (new AuditService())->write($actorId, 'resource.offline', 'resource', (string) $resourceId, $before, $auditAfter);

        return $after;
    }

    /**
     * 侵权投诉临时下架：published -> takedown_pending。
     * 同事务清空通道可见性，不修改 publish_task、不撤销权益；写审计 resource.takedown_pending。
     */
    public function startTakedown(int $resourceId, array $data, array $context): array
    {
        $row = $this->findRow($resourceId);
        $this->assertAccess($row, $context);
        $this->assertPermission($context, 'resource.takedown');
        $reason = InputValidator::requireString($data, 'reason', 512);
        $ticketNo = InputValidator::optionalString($data, 'ticket_no', 64, true, '') ?? '';
        if ((string) $row['status'] !== 'published') {
            throw new BusinessException(409, 40902, '仅 published 状态资源可进入侵权临时下架');
        }
        $actorId = $this->adminIdOf($context);
        $before = $this->hydrateResources([$row])[0];

        $extra = $this->decodeJsonField($row['extra'] ?? null);
        if ($extra !== null) {
            $extra['channels'] = [];
        }
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $affected = Db::table('resource')
                ->where('resource_id', $resourceId)
                ->where('status', 'published')
                ->update([
                    'status'     => 'takedown_pending',
                    'extra'      => $extra === null ? null : $this->encodeJson($extra),
                    'updated_at' => $now,
                ]);
            if ((int) $affected === 0) {
                throw new BusinessException(409, 40902, '仅 published 状态资源可进入侵权临时下架');
            }
            Db::table('resource_channel')->where('resource_id', $resourceId)->update([
                'is_visible' => 0,
                'updated_at' => $now,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $after = $this->getById($resourceId);
        $auditAfter = $after;
        $auditAfter['reason'] = $reason;
        $auditAfter['ticket_no'] = $ticketNo;
        $auditAfter['takedown_stage'] = 'takedown_pending';
        (new AuditService())->write($actorId, 'resource.takedown_pending', 'resource', (string) $resourceId, $before, $auditAfter);

        return $after;
    }

    /**
     * 确认侵权下架：takedown_pending -> takedown。
     * 同事务撤销该资源 active 权益（status=revoked、version+1、记录保留），expired/revoked 不动；
     * 写审计 resource.takedown（after 含 revoked_entitlement_count），返回 resource 与撤销数量。
     */
    public function confirmTakedown(int $resourceId, array $data, array $context): array
    {
        $row = $this->findRow($resourceId);
        $this->assertAccess($row, $context);
        $this->assertPermission($context, 'resource.takedown');
        $reason = InputValidator::requireString($data, 'reason', 512);
        $ticketNo = InputValidator::optionalString($data, 'ticket_no', 64, true, '') ?? '';
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        if ((string) $row['status'] !== 'takedown_pending') {
            throw new BusinessException(409, 40902, '仅 takedown_pending 状态资源可确认下架');
        }
        $actorId = $this->adminIdOf($context);
        $before = $this->hydrateResources([$row])[0];

        $extra = $this->decodeJsonField($row['extra'] ?? null);
        if ($extra !== null) {
            $extra['channels'] = [];
        }
        $now = date('Y-m-d H:i:s');
        $revokedAudit = [];

        Db::startTrans();
        try {
            $affected = Db::table('resource')
                ->where('resource_id', $resourceId)
                ->where('status', 'takedown_pending')
                ->update([
                    'status'     => 'takedown',
                    'extra'      => $extra === null ? null : $this->encodeJson($extra),
                    'updated_at' => $now,
                ]);
            if ((int) $affected === 0) {
                throw new BusinessException(409, 40902, '仅 takedown_pending 状态资源可确认下架');
            }
            Db::table('resource_channel')->where('resource_id', $resourceId)->update([
                'is_visible' => 0,
                'updated_at' => $now,
            ]);

            $activeRows = Db::table('entitlement')
                ->where('resource_id', $resourceId)
                ->where('status', 'active')
                ->order('entitlement_id', 'asc')
                ->select()
                ->toArray();
            foreach ($activeRows as $entRow) {
                $entId = (int) $entRow['entitlement_id'];
                $newVersion = (int) $entRow['version'] + 1;
                $entAffected = Db::table('entitlement')
                    ->where('entitlement_id', $entId)
                    ->where('status', 'active')
                    ->update([
                        'status'     => 'revoked',
                        'version'    => $newVersion,
                        'updated_at' => $now,
                    ]);
                if ((int) $entAffected === 0) {
                    continue;
                }
                $afterRow = $entRow;
                $afterRow['status'] = 'revoked';
                $afterRow['version'] = $newVersion;
                $afterRow['updated_at'] = $now;
                $revokedAudit[] = [
                    'entitlement_id' => $entId,
                    'before'         => $this->formatEntitlementRow($entRow),
                    'after'          => $this->formatEntitlementRow($afterRow),
                ];
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $after = $this->getById($resourceId);
        $revokedIds = array_map(fn (array $item): int => $item['entitlement_id'], $revokedAudit);
        $auditAfter = $after;
        $auditAfter['reason'] = $reason;
        $auditAfter['ticket_no'] = $ticketNo;
        $auditAfter['takedown_stage'] = 'takedown';
        $auditAfter['revoked_entitlement_count'] = count($revokedIds);
        $auditAfter['revoked_entitlement_ids'] = $revokedIds;
        $auditService = new AuditService();
        $auditService->write($actorId, 'resource.takedown', 'resource', (string) $resourceId, $before, $auditAfter);
        foreach ($revokedAudit as $item) {
            $entAfter = $item['after'];
            $entAfter['reason'] = $reason;
            $entAfter['via'] = 'resource.takedown';
            $auditService->write(
                $actorId,
                'entitlement.revoke',
                'entitlement',
                (string) $item['entitlement_id'],
                $item['before'],
                $entAfter
            );
        }

        return [
            'resource'                 => $after,
            'revoked_entitlement_count' => count($revokedIds),
        ];
    }

    public function getRow(int $resourceId): array
    {
        return $this->findRow($resourceId);
    }

    public function assertAccess(array $row, array $context): void
    {
        $scope = $this->scopeOf($context);
        if ($scope === 'all') {
            return;
        }
        $resourceId = (int) $row['resource_id'];
        if ($scope === 'self') {
            $owner = Db::table('resource_owner')->where('resource_id', $resourceId)->find();
            if ($owner !== null && (int) $owner['created_by'] === $this->adminIdOf($context)) {
                return;
            }
            throw new BusinessException(403, 40301, '超出数据范围');
        }
        if ($scope === 'category') {
            $allowedIds = $this->allowedCategoryIds($context);
            if ($allowedIds !== []) {
                $count = (int) Db::table('resource_category_rel')
                    ->where('resource_id', $resourceId)
                    ->whereIn('category_id', $allowedIds)
                    ->count();
                if ($count > 0) {
                    return;
                }
            }
            throw new BusinessException(403, 40301, '超出数据范围');
        }
        throw new BusinessException(403, 40301, '无权限访问该资源');
    }

    /**
     * @return int[]
     */
    public function allowedCategoryIds(array $context): array
    {
        $scope = $this->scopeOf($context);
        if ($scope !== 'category') {
            return [];
        }
        if (array_key_exists('category_ids', $context) && is_array($context['category_ids'])) {
            return array_values(array_unique(array_map('intval', $context['category_ids'])));
        }
        if (isset($context['admin']['category_ids']) && is_array($context['admin']['category_ids'])) {
            return array_values(array_unique(array_map('intval', $context['admin']['category_ids'])));
        }
        $roleIds = $context['active_role_ids'] ?? [];
        if (!is_array($roleIds) || $roleIds === []) {
            return [];
        }
        $ids = Db::table('role_category')
            ->whereIn('role_id', array_values(array_map('intval', $roleIds)))
            ->column('category_id');

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function findRow(int $resourceId): array
    {
        $row = Db::table('resource')->where('resource_id', $resourceId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '资源不存在');
        }

        return $row;
    }

    private function getById(int $resourceId): array
    {
        return $this->hydrateResources([$this->findRow($resourceId)])[0];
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

    private function hydrateResources(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map(fn ($row) => (int) $row['resource_id'], $rows)));
        $categoryMap = [];
        foreach (Db::table('resource_category_rel')
            ->whereIn('resource_id', $ids)
            ->order('category_id', 'asc')
            ->select()
            ->toArray() as $rel) {
            $categoryMap[(int) $rel['resource_id']][] = (int) $rel['category_id'];
        }
        $tagMap = [];
        foreach (Db::table('resource_tag_rel')
            ->whereIn('resource_id', $ids)
            ->order('tag_id', 'asc')
            ->select()
            ->toArray() as $rel) {
            $tagMap[(int) $rel['resource_id']][] = (int) $rel['tag_id'];
        }
        $assetMap = [];
        foreach (Db::table('resource_asset')
            ->whereIn('resource_id', $ids)
            ->order('sort', 'asc')
            ->order('asset_id', 'asc')
            ->select()
            ->toArray() as $asset) {
            $assetMap[(int) $asset['resource_id']][] = $this->formatAsset($asset);
        }
        $ownerMap = [];
        foreach (Db::table('resource_owner')
            ->whereIn('resource_id', $ids)
            ->select()
            ->toArray() as $owner) {
            $ownerMap[(int) $owner['resource_id']] = (int) ($owner['created_by'] ?? 0);
        }

        $visibility = new ContentVisibilityService();
        $mpVisibleMap = $visibility->resourceMpVisibleMap($ids);
        $complianceMap = $visibility->complianceSummaryMap('resource', $ids);
        $seoMap = (new SeoService())->adminProfileMap('resource', $ids);
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['resource_id'];
            $out[] = $this->formatResource(
                $row,
                $categoryMap[$id] ?? [],
                $tagMap[$id] ?? [],
                $assetMap[$id] ?? [],
                $ownerMap[$id] ?? 0,
                $mpVisibleMap[$id] ?? true,
                $complianceMap[$id] ?? $visibility->defaultComplianceSummary(),
                $seoMap[$id] ?? null
            );
        }

        return $out;
    }

    private function formatResource(
        array $row,
        array $categoryIds,
        array $tagIds,
        array $assets,
        int $ownerId = 0,
        bool $mpVisible = true,
        ?array $mpCompliance = null,
        ?array $seoProfile = null
    ): array
    {
        $storageProvider = (string) ($row['storage_provider'] ?? '');
        $extra = $this->decodeJsonField($row['extra'] ?? null);
        $metadata = $this->decodeJsonField($row['metadata'] ?? null);
        $licenseExpireAt = isset($row['license_expire_at']) && $row['license_expire_at'] !== null
            ? TimeFormat::rfc3339((string) $row['license_expire_at'])
            : null;

        return [
            'resource_id'       => (int) $row['resource_id'],
            'created_by'        => $ownerId > 0 ? $ownerId : null,
            'type'              => (string) $row['type'],
            'extra'             => $extra,
            'format'            => (string) ($row['format'] ?? ''),
            'title'             => (string) $row['title'],
            'subtitle'          => (string) ($row['subtitle'] ?? ''),
            'summary'           => isset($row['summary']) && $row['summary'] !== null ? (string) $row['summary'] : null,
            'size_bytes'        => (int) $row['size_bytes'],
            'storage_kind'      => (string) $row['storage_kind'],
            'storage_key'       => (string) ($row['storage_key'] ?? ''),
            'storage_provider'  => $storageProvider !== '' ? $storageProvider : null,
            'bucket'            => (string) ($row['bucket'] ?? ''),
            'region'            => (string) ($row['region'] ?? ''),
            'checksum_sha256'   => (string) ($row['checksum_sha256'] ?? ''),
            'preview_key'       => (string) ($row['preview_key'] ?? ''),
            'metadata'          => $metadata,
            'license_type'      => (string) ($row['license_type'] ?? ''),
            'license_status'    => (string) ($row['license_status'] ?? ''),
            'license_expire_at' => $licenseExpireAt,
            'source_type'       => (string) ($row['source_type'] ?? ''),
            'source_ref'        => (string) ($row['source_ref'] ?? ''),
            'version'           => (int) $row['version'],
            'version_of'        => isset($row['version_of']) && $row['version_of'] !== null ? (int) $row['version_of'] : null,
            'is_paid'           => (int) $row['is_paid'] === 1,
            'price_cents'       => InputValidator::centsFromDecimal((string) ($row['price'] ?? '0.00')),
            'access_mode'       => (string) $row['access_mode'],
            'status'            => (string) $row['status'],
            'category_ids'      => array_values(array_map('intval', $categoryIds)),
            'tag_ids'           => array_values(array_map('intval', $tagIds)),
            'mp_visible'        => $mpVisible,
            'mp_compliance'     => $mpCompliance ?? [
                'channel' => 'mp', 'status' => 'not_scanned', 'reason' => null,
                'latest_scan_id' => null, 'rule_version' => null, 'hit_count' => 0,
                'overridden_by' => null, 'override_reason' => null, 'overridden_at' => null,
            ],
            'seo'               => $seoProfile,
            'assets'            => $assets,
            'created_at'        => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'        => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatAsset(array $asset): array
    {
        $provider = (string) ($asset['storage_provider'] ?? '');

        return [
            'asset_id'         => (int) $asset['asset_id'],
            'resource_id'      => (int) $asset['resource_id'],
            'role'             => (string) $asset['role'],
            'kind'             => (string) ($asset['kind'] ?? ''),
            'storage_key'      => (string) $asset['storage_key'],
            'storage_provider' => $provider !== '' ? $provider : null,
            'bucket'           => (string) ($asset['bucket'] ?? ''),
            'region'           => (string) ($asset['region'] ?? ''),
            'format'           => (string) ($asset['format'] ?? ''),
            'size_bytes'       => (int) ($asset['size_bytes'] ?? 0),
            'checksum_sha256'  => (string) ($asset['checksum_sha256'] ?? ''),
            'status'           => (string) ($asset['status'] ?? ''),
            'sort'             => (int) ($asset['sort'] ?? 0),
        ];
    }

    private function normalizeAssets(mixed $raw): array
    {
        if (!is_array($raw)) {
            InputValidator::failField('assets', 'assets 必须为数组');
        }
        $maxAssets = (int) config('upload.max_assets', 20);
        if ($maxAssets <= 0) {
            $maxAssets = 20;
        }
        if (count($raw) > $maxAssets) {
            InputValidator::failField('assets', "assets 数量不能超过 {$maxAssets}");
        }
        $assets = [];
        foreach ($raw as $item) {
            if (!is_array($item) || array_is_list($item)) {
                InputValidator::failField('assets', 'assets 元素必须为对象');
            }
            if (array_key_exists('status', $item)) {
                InputValidator::failField('assets.status', '资产不接受内联 status 字段');
            }
            if (!array_key_exists('role', $item) || $item['role'] === null || $item['role'] === '') {
                InputValidator::failField('assets.role', '资产 role 必填');
            }
            $role = InputValidator::enumValue('assets.role', $item['role'], self::ASSET_ROLE_ENUM);
            if (!array_key_exists('storage_key', $item)) {
                InputValidator::failField('assets.storage_key', '资产 storage_key 必填');
            }
            $storageKey = InputValidator::requireString($item, 'storage_key', 512);
            $kind = '';
            if (array_key_exists('kind', $item) && $item['kind'] !== null && $item['kind'] !== '') {
                $kind = InputValidator::enumValue('assets.kind', $item['kind'], self::ASSET_KIND_ENUM);
            }
            $provider = '';
            if (array_key_exists('storage_provider', $item) && $item['storage_provider'] !== null && $item['storage_provider'] !== '') {
                $provider = InputValidator::enumValue('assets.storage_provider', $item['storage_provider'], self::STORAGE_PROVIDER_ENUM);
            }
            $checksum = '';
            if (array_key_exists('checksum_sha256', $item) && $item['checksum_sha256'] !== null && $item['checksum_sha256'] !== '') {
                if (!is_string($item['checksum_sha256']) || preg_match('/^[a-fA-F0-9]{64}$/', $item['checksum_sha256']) !== 1) {
                    InputValidator::failField('assets.checksum_sha256', 'checksum_sha256 必须为 64 位十六进制');
                }
                $checksum = strtolower($item['checksum_sha256']);
            }
            $assets[] = [
                'role'             => $role,
                'kind'             => $kind,
                'storage_key'      => $storageKey,
                'storage_provider' => $provider,
                'bucket'           => InputValidator::optionalString($item, 'bucket', 64, true, '') ?? '',
                'region'           => InputValidator::optionalString($item, 'region', 64, true, '') ?? '',
                'format'           => InputValidator::optionalString($item, 'format', 32, true, '') ?? '',
                'size_bytes'       => array_key_exists('size_bytes', $item) && $item['size_bytes'] !== null
                    ? InputValidator::intValue('assets.size_bytes', $item['size_bytes'], 0)
                    : 0,
                'checksum_sha256'  => $checksum,
                'sort'             => array_key_exists('sort', $item) && $item['sort'] !== null
                    ? InputValidator::intValue('assets.sort', $item['sort'])
                    : 0,
            ];
        }

        return $assets;
    }

    private function checksumField(array $data, string $field): string
    {
        $value = InputValidator::optionalString($data, $field, 64, true, '') ?? '';
        if ($value === '') {
            return '';
        }
        if (preg_match('/^[a-fA-F0-9]{64}$/', $value) !== 1) {
            InputValidator::failField($field, "{$field} 必须为 64 位十六进制");
        }

        return strtolower($value);
    }

    private function nullableEnum(array $data, string $field, array $allowed): ?string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
            return null;
        }

        return InputValidator::enumValue($field, $data[$field], $allowed);
    }

    private function assertCategoryIdsExist(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $found = Db::table('resource_category')->whereIn('category_id', $ids)->column('category_id');
        if (count(array_map('intval', $found)) !== count($ids)) {
            InputValidator::failField('category_ids', 'category_ids 含不存在的分类', 40002);
        }
    }

    private function assertTagIdsExist(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $found = Db::table('resource_tag')->whereIn('tag_id', $ids)->column('tag_id');
        if (count(array_map('intval', $found)) !== count($ids)) {
            InputValidator::failField('tag_ids', 'tag_ids 含不存在的标签', 40002);
        }
    }

    /**
     * 校验 assets 均来自 upload_record(status=ready)：
     * storage_key 必须命中 ready 上传记录，传入的 size_bytes/checksum_sha256/storage_provider 必须一致，
     * 服务端以 upload_record 回填；不匹配/伪造返回 422/42204（data.fields.assets）。
     *
     * @param array<int, array<string, mixed>> $assets
     * @return array<int, array<string, mixed>>
     */
    private function assertAssetsVerified(array $assets): array
    {
        foreach ($assets as $index => $asset) {
            $storageKey = (string) ($asset['storage_key'] ?? '');
            $verified = $storageKey === '' ? null : $this->uploadService->getVerifiedUpload($storageKey);
            if ($verified === null || ($verified['status'] ?? '') !== 'ready') {
                InputValidator::failField('assets', '资产未通过上传回调校验或不匹配', 42204);
            }
            $expectedChecksum = strtolower((string) ($verified['checksum_sha256'] ?? ''));
            $assetChecksum = strtolower((string) ($asset['checksum_sha256'] ?? ''));
            if ($expectedChecksum === '') {
                InputValidator::failField('assets', '资产未通过上传回调校验或不匹配', 42204);
            }
            if ($assetChecksum !== '' && !hash_equals($expectedChecksum, $assetChecksum)) {
                InputValidator::failField('assets', '资产未通过上传回调校验或不匹配', 42204);
            }
            $verifiedSize = (int) ($verified['size_bytes'] ?? 0);
            $assetSize = (int) ($asset['size_bytes'] ?? 0);
            if ($assetSize !== 0 && $assetSize !== $verifiedSize) {
                InputValidator::failField('assets', '资产未通过上传回调校验或不匹配', 42204);
            }
            $verifiedProvider = (string) ($verified['provider'] ?? '');
            $provider = (string) ($asset['storage_provider'] ?? '');
            if ($provider !== '' && $provider !== $verifiedProvider) {
                InputValidator::failField('assets', '资产未通过上传回调校验或不匹配', 42204);
            }
            $assets[$index]['size_bytes'] = $verifiedSize;
            $assets[$index]['checksum_sha256'] = $expectedChecksum;
            $assets[$index]['storage_provider'] = $verifiedProvider;
            $assets[$index]['status'] = 'ready';
        }

        return $assets;
    }

    private function assertPermission(array $context, string $permission): void
    {
        $permissions = $context['permissions'] ?? ($context['admin']['permissions'] ?? []);
        if (!is_array($permissions) || !in_array($permission, $permissions, true)) {
            throw new BusinessException(403, 40301, "缺少 {$permission} 权限");
        }
    }

    private function formatEntitlementRow(array $row): array
    {
        return [
            'entitlement_id' => (int) $row['entitlement_id'],
            'user_id'        => (int) $row['user_id'],
            'resource_id'    => (int) $row['resource_id'],
            'source_type'    => (string) $row['source_type'],
            'source_id'      => (int) $row['source_id'],
            'granted_at'     => TimeFormat::rfc3339((string) $row['granted_at']),
            'expire_at'      => isset($row['expire_at']) && $row['expire_at'] !== null
                ? TimeFormat::rfc3339((string) $row['expire_at'])
                : null,
            'status'         => (string) $row['status'],
            'version'        => (int) $row['version'],
            'updated_at'     => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function encodeJson(?array $value): ?string
    {
        if ($value === null || $value === []) {
            return null;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? null : $encoded;
    }

    private function decodeJsonField(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
