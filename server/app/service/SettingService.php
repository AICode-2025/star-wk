<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\AdSlotCatalog;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 系统配置读写（会员设置）。
 * 外链域名白名单真源：setting.key=link_domain_whitelist（type=json，JSON 字符串数组，fail-closed）。
 * 会员设置真源（多键聚合）：
 *   setting.key=membership_discount_percent（int，1-100，默认 80）、
 *   setting.key=membership_monthly_free_quota（int，>=0，默认 0）、
 *   setting.key=membership_free_quota_enabled（bool，默认 false）。
 * 变更递增 setting.version 并写 setting.update 审计（object_type=setting、object_id=membership）。
 * membership_unlocks_all 仅保留历史兼容读写，不再影响访问判定/权益授予。
 */
class SettingService
{
    public const LINK_DOMAIN_WHITELIST = 'link_domain_whitelist';
    public const AD_SLOTS_KEY = 'ad_slots';
    public const MEMBERSHIP_DISCOUNT_KEY = 'membership_discount_percent';
    public const MEMBERSHIP_QUOTA_KEY = 'membership_monthly_free_quota';
    public const MEMBERSHIP_FREE_QUOTA_ENABLED_KEY = 'membership_free_quota_enabled';
    public const MEMBERSHIP_UNLOCKS_ALL = 'membership_unlocks_all';
    public const MEMBERSHIP_SETTINGS_DEFAULTS = [
        'member_discount_percent' => 80,
        'monthly_free_quota'      => 0,
        'free_quota_enabled'      => false,
    ];

    /**
     * 读取会员设置（三键聚合）：未配置按默认值返回，version 取各键最大值（默认 1）。
     *
     * @return array{key: string, member_discount_percent: int, monthly_free_quota: int, free_quota_enabled: bool, version: int, updated_at: ?string}
     */
    public function getMembershipSettings(): array
    {
        $keys = [
            self::MEMBERSHIP_DISCOUNT_KEY,
            self::MEMBERSHIP_QUOTA_KEY,
            self::MEMBERSHIP_FREE_QUOTA_ENABLED_KEY,
        ];
        $rows = Db::table('setting')->whereIn('key', $keys)->select()->toArray();
        $byKey = [];
        $version = 1;
        $latestUpdatedAt = null;
        foreach ($rows as $row) {
            $key = (string) $row['key'];
            $byKey[$key] = $row;
            $rowVersion = (int) ($row['version'] ?? 1);
            if ($rowVersion > $version) {
                $version = $rowVersion;
            }
            $rowUpdatedAt = (string) ($row['updated_at'] ?? '');
            if ($rowUpdatedAt !== '' && ($latestUpdatedAt === null || $rowUpdatedAt > $latestUpdatedAt)) {
                $latestUpdatedAt = $rowUpdatedAt;
            }
        }

        $percent = self::MEMBERSHIP_SETTINGS_DEFAULTS['member_discount_percent'];
        if (isset($byKey[self::MEMBERSHIP_DISCOUNT_KEY])) {
            $raw = trim((string) $byKey[self::MEMBERSHIP_DISCOUNT_KEY]['value']);
            if ($raw !== '') {
                $parsed = (int) $raw;
                if ($parsed >= 1 && $parsed <= 100) {
                    $percent = $parsed;
                }
            }
        }
        $quota = self::MEMBERSHIP_SETTINGS_DEFAULTS['monthly_free_quota'];
        if (isset($byKey[self::MEMBERSHIP_QUOTA_KEY])) {
            $raw = trim((string) $byKey[self::MEMBERSHIP_QUOTA_KEY]['value']);
            if ($raw !== '') {
                $parsed = (int) $raw;
                if ($parsed >= 0) {
                    $quota = $parsed;
                }
            }
        }
        $enabled = self::MEMBERSHIP_SETTINGS_DEFAULTS['free_quota_enabled'];
        if (isset($byKey[self::MEMBERSHIP_FREE_QUOTA_ENABLED_KEY])) {
            $enabled = $this->parseBool((string) $byKey[self::MEMBERSHIP_FREE_QUOTA_ENABLED_KEY]['value']);
        }

        return [
            'key'                     => 'membership',
            'member_discount_percent' => $percent,
            'monthly_free_quota'      => $quota,
            'free_quota_enabled'      => $enabled,
            'version'                 => $version,
            'updated_at'              => $latestUpdatedAt !== null ? TimeFormat::rfc3339($latestUpdatedAt) : null,
        ];
    }

    /**
     * 更新会员设置：confirm=true 二次确认、expected_version 乐观锁、三键同批写 version+1 与 setting.update 审计。
     *
     * @return array{key: string, member_discount_percent: int, monthly_free_quota: int, free_quota_enabled: bool, version: int, updated_at: ?string}
     */
    public function updateMembershipSettings(array $data, array $context): array
    {
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        $expectedVersion = null;
        if (array_key_exists('expected_version', $data) && $data['expected_version'] !== null) {
            $expectedVersion = InputValidator::intValue('expected_version', $data['expected_version'], 1);
        }

        $current = $this->getMembershipSettings();
        $currentVersion = (int) $current['version'];
        if ($expectedVersion !== null && $expectedVersion !== $currentVersion) {
            throw new BusinessException(409, 40902, '配置版本不一致，请刷新后重试');
        }

        $next = [
            'member_discount_percent' => (int) $current['member_discount_percent'],
            'monthly_free_quota'      => (int) $current['monthly_free_quota'],
            'free_quota_enabled'      => (bool) $current['free_quota_enabled'],
        ];
        $touched = false;
        if (array_key_exists('member_discount_percent', $data)) {
            $next['member_discount_percent'] = InputValidator::intValue(
                'member_discount_percent',
                $data['member_discount_percent'],
                1,
                100
            );
            $touched = true;
        }
        if (array_key_exists('monthly_free_quota', $data)) {
            $next['monthly_free_quota'] = InputValidator::intValue(
                'monthly_free_quota',
                $data['monthly_free_quota'],
                0
            );
            $touched = true;
        }
        if (array_key_exists('free_quota_enabled', $data)) {
            $next['free_quota_enabled'] = InputValidator::boolValue('free_quota_enabled', $data['free_quota_enabled']);
            $touched = true;
        }
        if (!$touched) {
            InputValidator::failField('member_discount_percent', '至少提供一个可更新字段');
        }

        $now = date('Y-m-d H:i:s');
        $newVersion = $currentVersion + 1;
        $writes = [
            self::MEMBERSHIP_DISCOUNT_KEY => [
                'value' => (string) $next['member_discount_percent'],
                'type'  => 'int',
            ],
            self::MEMBERSHIP_QUOTA_KEY => [
                'value' => (string) $next['monthly_free_quota'],
                'type'  => 'int',
            ],
            self::MEMBERSHIP_FREE_QUOTA_ENABLED_KEY => [
                'value' => $next['free_quota_enabled'] ? 'true' : 'false',
                'type'  => 'bool',
            ],
        ];
        foreach ($writes as $key => $write) {
            $existing = Db::table('setting')->where('key', $key)->find();
            if ($existing === null) {
                Db::table('setting')->insert([
                    'key'        => $key,
                    'value'      => $write['value'],
                    'type'       => $write['type'],
                    'version'    => $newVersion,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                Db::table('setting')->where('key', $key)->update([
                    'value'      => $write['value'],
                    'type'       => $write['type'],
                    'version'    => $newVersion,
                    'updated_at' => $now,
                ]);
            }
        }

        $beforeFields = [
            'member_discount_percent' => (int) $current['member_discount_percent'],
            'monthly_free_quota'      => (int) $current['monthly_free_quota'],
            'free_quota_enabled'      => (bool) $current['free_quota_enabled'],
            'version'                 => $currentVersion,
        ];
        $afterFields = [
            'member_discount_percent' => $next['member_discount_percent'],
            'monthly_free_quota'      => $next['monthly_free_quota'],
            'free_quota_enabled'      => $next['free_quota_enabled'],
            'version'                 => $newVersion,
            'reason'                  => $reason,
        ];
        (new AuditService())->write(
            $this->adminIdOf($context),
            'setting.update',
            'setting',
            'membership',
            $beforeFields,
            $afterFields
        );

        return $this->getMembershipSettings();
    }

    /**
     * 读取会员全域解锁开关（已废弃，仅历史兼容；不再影响访问判定/权益授予）。
     *
     * @return array{key: string, enabled: bool, version: int, updated_at: ?string}
     */
    public function getMembershipUnlocksAll(): array
    {
        $row = Db::table('setting')->where('key', self::MEMBERSHIP_UNLOCKS_ALL)->find();
        if ($row === null) {
            return [
                'key'        => self::MEMBERSHIP_UNLOCKS_ALL,
                'enabled'    => false,
                'version'    => 1,
                'updated_at' => null,
            ];
        }

        return [
            'key'        => self::MEMBERSHIP_UNLOCKS_ALL,
            'enabled'    => $this->parseBool((string) $row['value']),
            'version'    => (int) $row['version'],
            'updated_at' => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * 更新会员全域解锁开关（已废弃，仅历史兼容）：confirm=true、version+1 与 setting.update 审计。
     *
     * @return array{key: string, enabled: bool, version: int, updated_at: ?string}
     */
    public function setMembershipUnlocksAll(array $data, array $context): array
    {
        if (!array_key_exists('enabled', $data) || !is_bool($data['enabled'])) {
            InputValidator::failField('enabled', 'enabled 必须为布尔值');
        }
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $enabled = (bool) $data['enabled'];
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        $expectedVersion = null;
        if (array_key_exists('expected_version', $data) && $data['expected_version'] !== null) {
            $expectedVersion = InputValidator::intValue('expected_version', $data['expected_version'], 1);
        }

        $now = date('Y-m-d H:i:s');
        $existing = Db::table('setting')->where('key', self::MEMBERSHIP_UNLOCKS_ALL)->find();
        if ($existing === null) {
            $currentVersion = 1;
            if ($expectedVersion !== null && $expectedVersion !== $currentVersion) {
                throw new BusinessException(409, 40902, '配置版本不一致，请刷新后重试');
            }
            $value = $enabled ? 'true' : 'false';
            Db::table('setting')->insert([
                'key'        => self::MEMBERSHIP_UNLOCKS_ALL,
                'value'      => $value,
                'type'       => 'bool',
                'version'    => $currentVersion,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            (new AuditService())->write(
                $this->adminIdOf($context),
                'setting.update',
                'setting',
                self::MEMBERSHIP_UNLOCKS_ALL,
                ['enabled' => false, 'version' => 0],
                ['enabled' => $enabled, 'version' => $currentVersion, 'reason' => $reason]
            );

            return $this->getMembershipUnlocksAll();
        }

        $currentVersion = (int) $existing['version'];
        if ($expectedVersion !== null && $expectedVersion !== $currentVersion) {
            throw new BusinessException(409, 40902, '配置版本不一致，请刷新后重试');
        }
        $currentEnabled = $this->parseBool((string) $existing['value']);
        if ($currentEnabled === $enabled) {
            return [
                'key'        => self::MEMBERSHIP_UNLOCKS_ALL,
                'enabled'    => $currentEnabled,
                'version'    => $currentVersion,
                'updated_at' => TimeFormat::rfc3339((string) $existing['updated_at']),
            ];
        }

        $newVersion = $currentVersion + 1;
        Db::table('setting')->where('key', self::MEMBERSHIP_UNLOCKS_ALL)->update([
            'value'      => $enabled ? 'true' : 'false',
            'type'       => 'bool',
            'version'    => $newVersion,
            'updated_at' => $now,
        ]);
        (new AuditService())->write(
            $this->adminIdOf($context),
            'setting.update',
            'setting',
            self::MEMBERSHIP_UNLOCKS_ALL,
            ['enabled' => $currentEnabled, 'version' => $currentVersion],
            ['enabled' => $enabled, 'version' => $newVersion, 'reason' => $reason]
        );

        return $this->getMembershipUnlocksAll();
    }

    /**
     * 读取广告位配置（setting.key=ad_slots，type=json）。
     * 未配置时返回默认值：全局 enabled=false、6 个位置按枚举顺序返回默认值（enabled=false、ad_unit_id=""）、version=1。
     *
     * @return array{key: string, enabled: bool, slots: array<int, array{slot: string, ad_type: string, enabled: bool, ad_unit_id: string, daily_limit_per_user: int, min_interval_seconds: int}>, version: int, updated_at: ?string}
     */
    public function getAdSlotSetting(): array
    {
        $row = Db::table('setting')->where('key', self::AD_SLOTS_KEY)->find();
        if ($row === null) {
            return [
                'key'        => self::AD_SLOTS_KEY,
                'enabled'    => false,
                'slots'      => AdSlotCatalog::defaultSlots(),
                'version'    => 1,
                'updated_at' => null,
            ];
        }

        $decoded = json_decode((string) $row['value'], true);
        $enabled = false;
        $storedSlots = [];
        if (is_array($decoded)) {
            $enabled = $this->parseJsonBool($decoded['enabled'] ?? false);
            $rawSlots = $decoded['slots'] ?? [];
            if (is_array($rawSlots)) {
                foreach ($rawSlots as $rawSlot) {
                    if (!is_array($rawSlot)) {
                        continue;
                    }
                    $slotCode = $rawSlot['slot'] ?? null;
                    if (!is_string($slotCode) || !in_array($slotCode, AdSlotCatalog::POSITIONS, true)) {
                        continue;
                    }
                    $storedSlots[$slotCode] = $rawSlot;
                }
            }
        }

        $slots = [];
        foreach (AdSlotCatalog::POSITIONS as $slotCode) {
            $default = AdSlotCatalog::defaultSlot($slotCode);
            $stored = $storedSlots[$slotCode] ?? null;
            if ($stored === null) {
                $slots[] = $default;
                continue;
            }

            $adUnitId = $stored['ad_unit_id'] ?? '';
            if (
                !is_string($adUnitId)
                || mb_strlen($adUnitId) > 64
                || preg_match('/^[A-Za-z0-9_-]*\z/', $adUnitId) !== 1
            ) {
                $adUnitId = '';
            }

            $dailyLimit = $default['daily_limit_per_user'];
            if (array_key_exists('daily_limit_per_user', $stored) && is_numeric($stored['daily_limit_per_user'])) {
                $parsed = (int) $stored['daily_limit_per_user'];
                if ($parsed >= 0 && $parsed <= 1000) {
                    $dailyLimit = $parsed;
                }
            }

            $minInterval = $default['min_interval_seconds'];
            if (array_key_exists('min_interval_seconds', $stored) && is_numeric($stored['min_interval_seconds'])) {
                $parsed = (int) $stored['min_interval_seconds'];
                if ($parsed >= 0 && $parsed <= 86400) {
                    $minInterval = $parsed;
                }
            }

            $slots[] = [
                'slot'                 => $slotCode,
                'ad_type'              => AdSlotCatalog::adTypeOf($slotCode),
                'enabled'              => $this->parseJsonBool($stored['enabled'] ?? false),
                'ad_unit_id'           => $adUnitId,
                'daily_limit_per_user' => $dailyLimit,
                'min_interval_seconds' => $minInterval,
            ];
        }

        return [
            'key'        => self::AD_SLOTS_KEY,
            'enabled'    => $enabled,
            'slots'      => $slots,
            'version'    => max(1, (int) $row['version']),
            'updated_at' => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * 更新广告位配置：confirm=true 二次确认、expected_version 乐观锁、slots 按 slot 合并、
     * setting.version+1 并写 setting.update 审计（object_type=setting、object_id=ad_slots）。
     *
     * @return array{key: string, enabled: bool, slots: array<int, array<string, mixed>>, version: int, updated_at: ?string}
     */
    public function updateAdSlotSetting(array $data, array $context): array
    {
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        $expectedVersion = null;
        if (array_key_exists('expected_version', $data) && $data['expected_version'] !== null) {
            $expectedVersion = InputValidator::intValue('expected_version', $data['expected_version'], 1);
        }

        $hasEnabled = array_key_exists('enabled', $data);
        $hasSlots = array_key_exists('slots', $data);
        if (!$hasEnabled && !$hasSlots) {
            InputValidator::failField('enabled', '至少提供 enabled 或 slots 之一');
        }

        $nextEnabled = null;
        if ($hasEnabled) {
            $nextEnabled = InputValidator::boolValue('enabled', $data['enabled']);
        }

        $slotUpdates = [];
        if ($hasSlots) {
            $rawSlots = $data['slots'];
            if (!is_array($rawSlots) || !array_is_list($rawSlots)) {
                InputValidator::failField('slots', 'slots 必须为数组');
            }
            $count = count($rawSlots);
            if ($count < 1 || $count > 6) {
                InputValidator::failField('slots', 'slots 必须为 1-6 项');
            }
            foreach ($rawSlots as $raw) {
                if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
                    InputValidator::failField('slots', 'slots 元素必须为对象');
                }
                $slot = InputValidator::requireEnum($raw, 'slot', AdSlotCatalog::POSITIONS);
                if (isset($slotUpdates[$slot])) {
                    InputValidator::failField('slot', '同一请求 slot 不得重复');
                }
                $derivedType = AdSlotCatalog::adTypeOf($slot);
                if (
                    array_key_exists('ad_type', $raw)
                    && $raw['ad_type'] !== null
                    && $raw['ad_type'] !== $derivedType
                ) {
                    InputValidator::failField('ad_type', 'ad_type 由 slot 固定映射推导，不可修改');
                }
                if (!array_key_exists('enabled', $raw) || $raw['enabled'] === null) {
                    InputValidator::failField('enabled', 'enabled 必填');
                }
                $slotEnabled = InputValidator::boolValue('enabled', $raw['enabled']);
                if (!array_key_exists('ad_unit_id', $raw) || $raw['ad_unit_id'] === null) {
                    InputValidator::failField('ad_unit_id', 'ad_unit_id 必填');
                }
                if (
                    !is_string($raw['ad_unit_id'])
                    || mb_strlen($raw['ad_unit_id']) > 64
                    || preg_match('/^[A-Za-z0-9_-]*\z/', $raw['ad_unit_id']) !== 1
                ) {
                    InputValidator::failField('ad_unit_id', 'ad_unit_id 长度不能超过 64 且仅允许字母数字下划线连字符');
                }
                if (!array_key_exists('daily_limit_per_user', $raw) || $raw['daily_limit_per_user'] === null) {
                    InputValidator::failField('daily_limit_per_user', 'daily_limit_per_user 必填');
                }
                $dailyLimit = InputValidator::intValue('daily_limit_per_user', $raw['daily_limit_per_user'], 0, 1000);
                if (!array_key_exists('min_interval_seconds', $raw) || $raw['min_interval_seconds'] === null) {
                    InputValidator::failField('min_interval_seconds', 'min_interval_seconds 必填');
                }
                $minInterval = InputValidator::intValue('min_interval_seconds', $raw['min_interval_seconds'], 0, 86400);

                $slotUpdates[$slot] = [
                    'slot'                 => $slot,
                    'ad_type'              => $derivedType,
                    'enabled'              => $slotEnabled,
                    'ad_unit_id'           => $raw['ad_unit_id'],
                    'daily_limit_per_user' => $dailyLimit,
                    'min_interval_seconds' => $minInterval,
                ];
            }
        }

        $current = $this->getAdSlotSetting();
        $currentVersion = (int) $current['version'];
        if ($expectedVersion !== null && $expectedVersion !== $currentVersion) {
            throw new BusinessException(409, 40902, '配置版本不一致，请刷新后重试');
        }

        $existing = Db::table('setting')->where('key', self::AD_SLOTS_KEY)->find();
        $nextEnabledBool = $hasEnabled ? (bool) $nextEnabled : (bool) $current['enabled'];
        $nextSlots = [];
        foreach ($current['slots'] as $currentSlot) {
            $slotCode = (string) $currentSlot['slot'];
            $nextSlots[] = $slotUpdates[$slotCode] ?? $currentSlot;
        }

        $encoded = json_encode(
            ['enabled' => $nextEnabledBool, 'slots' => $nextSlots],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($encoded === false) {
            throw new BusinessException(500, 50000, '配置序列化失败');
        }

        $now = date('Y-m-d H:i:s');
        $newVersion = $currentVersion + 1;
        if ($existing === null) {
            Db::table('setting')->insert([
                'key'        => self::AD_SLOTS_KEY,
                'value'      => $encoded,
                'type'       => 'json',
                'version'    => $newVersion,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            Db::table('setting')->where('key', self::AD_SLOTS_KEY)->update([
                'value'      => $encoded,
                'type'       => 'json',
                'version'    => $newVersion,
                'updated_at' => $now,
            ]);
        }

        $beforeFields = [
            'enabled' => (bool) $current['enabled'],
            'slots'   => $current['slots'],
            'version' => $existing === null ? 0 : $currentVersion,
        ];
        $afterFields = [
            'enabled' => $nextEnabledBool,
            'slots'   => $nextSlots,
            'version' => $newVersion,
            'reason'  => $reason,
        ];
        (new AuditService())->write(
            $this->adminIdOf($context),
            'setting.update',
            'setting',
            self::AD_SLOTS_KEY,
            $beforeFields,
            $afterFields
        );

        return $this->getAdSlotSetting();
    }

    private function parseJsonBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }

    private function parseBool(string $raw): bool
    {
        $value = strtolower(trim($raw));

        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * 读取外链域名白名单配置视图（LinkDomainWhitelist）：未配置/为空返回 []，version 默认 1（fail-closed）。
     *
     * @return array{key: string, domains: string[], version: int, updated_at: ?string}
     */
    public function getLinkDomainWhitelistSetting(): array
    {
        $row = Db::table('setting')->where('key', self::LINK_DOMAIN_WHITELIST)->find();
        if ($row === null) {
            return [
                'key'        => self::LINK_DOMAIN_WHITELIST,
                'domains'    => [],
                'version'    => 1,
                'updated_at' => null,
            ];
        }

        return [
            'key'        => self::LINK_DOMAIN_WHITELIST,
            'domains'    => $this->getLinkDomainWhitelist(),
            'version'    => (int) $row['version'],
            'updated_at' => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * 更新外链域名白名单（全量替换、confirm=true、expected_version 乐观锁、version+1、审计 link.whitelist_update）。
     * 规则：精确域名或 `*.` 通配子域名；仅 http/https；禁止 IP 与 userinfo；空数组 fail-closed。
     *
     * @return array{key: string, domains: string[], version: int, updated_at: ?string}
     */
    public function updateLinkDomainWhitelist(array $data, array $context): array
    {
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
        if (!array_key_exists('domains', $data) || !is_array($data['domains']) || !array_is_list($data['domains'])) {
            InputValidator::failField('domains', 'domains 必须为数组');
        }
        if (count($data['domains']) > 200) {
            InputValidator::failField('domains', 'domains 不能超过 200 个');
        }
        $normalized = [];
        foreach ($data['domains'] as $rawDomain) {
            $rule = $this->normalizeWhitelistDomainRule($rawDomain);
            if (!in_array($rule, $normalized, true)) {
                $normalized[] = $rule;
            }
        }
        $expectedVersion = null;
        if (array_key_exists('expected_version', $data) && $data['expected_version'] !== null) {
            $expectedVersion = InputValidator::intValue('expected_version', $data['expected_version'], 1);
        }
        $reason = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';

        $existing = Db::table('setting')->where('key', self::LINK_DOMAIN_WHITELIST)->find();
        $currentVersion = $existing === null ? 1 : (int) $existing['version'];
        if ($expectedVersion !== null && $expectedVersion !== $currentVersion) {
            throw new BusinessException(409, 40902, '配置版本不一致，请刷新后重试');
        }
        $oldDomains = $existing === null ? [] : $this->getLinkDomainWhitelist();
        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new BusinessException(500, 50000, '配置序列化失败');
        }
        $now = date('Y-m-d H:i:s');
        $actorId = $this->adminIdOf($context);

        if ($existing !== null && $oldDomains === $normalized) {
            return [
                'key'        => self::LINK_DOMAIN_WHITELIST,
                'domains'    => $normalized,
                'version'    => $currentVersion,
                'updated_at' => TimeFormat::rfc3339((string) $existing['updated_at']),
            ];
        }

        if ($existing === null) {
            Db::table('setting')->insert([
                'key'        => self::LINK_DOMAIN_WHITELIST,
                'value'      => $encoded,
                'type'       => 'json',
                'version'    => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            (new AuditService())->write(
                $actorId,
                'link.whitelist_update',
                'setting',
                self::LINK_DOMAIN_WHITELIST,
                ['domains' => [], 'version' => 0],
                ['domains' => $normalized, 'version' => 1, 'reason' => $reason]
            );

            return $this->getLinkDomainWhitelistSetting();
        }

        $newVersion = $currentVersion + 1;
        Db::table('setting')->where('key', self::LINK_DOMAIN_WHITELIST)->update([
            'value'      => $encoded,
            'type'       => 'json',
            'version'    => $newVersion,
            'updated_at' => $now,
        ]);
        (new AuditService())->write(
            $actorId,
            'link.whitelist_update',
            'setting',
            self::LINK_DOMAIN_WHITELIST,
            ['domains' => $oldDomains, 'version' => $currentVersion],
            ['domains' => $normalized, 'version' => $newVersion, 'reason' => $reason]
        );

        return $this->getLinkDomainWhitelistSetting();
    }

    private function normalizeWhitelistDomainRule(mixed $raw): string
    {
        if (!is_string($raw)) {
            InputValidator::failField('domains', '域名必须为字符串');
        }
        $value = trim($raw);
        $length = mb_strlen($value);
        if ($length < 1 || $length > 255) {
            InputValidator::failField('domains', '域名长度必须为 1-255');
        }
        if (str_contains($value, '@')) {
            InputValidator::failField('domains', '域名规则禁止包含 userinfo');
        }
        if (str_contains($value, '://')) {
            $parts = parse_url($value);
            if (!is_array($parts)) {
                InputValidator::failField('domains', '域名规则格式非法');
            }
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            if (!in_array($scheme, ['http', 'https'], true)) {
                InputValidator::failField('domains', '域名规则仅支持 http/https');
            }
            if (isset($parts['user']) || isset($parts['pass'])) {
                InputValidator::failField('domains', '域名规则禁止包含 userinfo');
            }
            $host = (string) ($parts['host'] ?? '');
        } else {
            if (preg_match('#[/\\\\?\#]#', $value) === 1 || str_contains($value, ':')) {
                InputValidator::failField('domains', '域名规则格式非法');
            }
            $host = $value;
        }
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            InputValidator::failField('domains', '域名规则禁止使用 IP');
        }
        $wildcard = false;
        if (str_starts_with($host, '*.')) {
            $wildcard = true;
            $host = substr($host, 2);
        }
        if ($host === '' || str_contains($host, '*')) {
            InputValidator::failField('domains', '通配域名格式非法');
        }
        if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) !== 1) {
            InputValidator::failField('domains', '域名规则格式非法');
        }

        return $wildcard ? '*.' . $host : $host;
    }

    /**
     * 读取外链域名白名单；未配置、为空或 JSON 非法均返回 []（fail-closed）。
     *
     * @return string[]
     */
    public function getLinkDomainWhitelist(): array
    {
        try {
            $raw = Db::table('setting')->where('key', self::LINK_DOMAIN_WHITELIST)->value('value');
        } catch (\Throwable $e) {
            return [];
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [];
        }
        $domains = [];
        foreach ($decoded as $item) {
            if (!is_string($item)) {
                continue;
            }
            $value = trim($item);
            if ($value !== '') {
                $domains[] = $value;
            }
        }

        return array_values(array_unique($domains));
    }

    /**
     * 写入外链域名白名单（JSON 字符串数组）；值变化时 version+1 并写审计。
     *
     * @param string[] $domains
     * @return array{key:string,value:string[],type:string,version:int}
     */
    public function setLinkDomainWhitelist(array $domains, array $context): array
    {
        $normalized = [];
        foreach ($domains as $item) {
            if (!is_string($item)) {
                throw new BusinessException(422, 40001, '域名白名单元素必须为字符串');
            }
            $value = trim($item);
            if ($value !== '' && !in_array($value, $normalized, true)) {
                $normalized[] = $value;
            }
        }
        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new BusinessException(500, 50000, '配置序列化失败');
        }

        $now = date('Y-m-d H:i:s');
        $existing = Db::table('setting')->where('key', self::LINK_DOMAIN_WHITELIST)->find();
        if ($existing !== null) {
            $oldDomains = $this->getLinkDomainWhitelist();
            $same = json_encode($oldDomains, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) === $encoded;
            if ($same) {
                return [
                    'key'     => self::LINK_DOMAIN_WHITELIST,
                    'value'   => $normalized,
                    'type'    => 'json',
                    'version' => (int) $existing['version'],
                ];
            }
            $newVersion = (int) $existing['version'] + 1;
            $before = [
                'key'     => self::LINK_DOMAIN_WHITELIST,
                'value'   => $oldDomains,
                'version' => (int) $existing['version'],
            ];
            Db::table('setting')->where('key', self::LINK_DOMAIN_WHITELIST)->update([
                'value'      => $encoded,
                'type'       => 'json',
                'version'    => $newVersion,
                'updated_at' => $now,
            ]);
            $after = [
                'key'     => self::LINK_DOMAIN_WHITELIST,
                'value'   => $normalized,
                'version' => $newVersion,
            ];
            (new AuditService())->write(
                $this->adminIdOf($context),
                'setting.update',
                'setting',
                self::LINK_DOMAIN_WHITELIST,
                $before,
                $after
            );

            return [
                'key'     => self::LINK_DOMAIN_WHITELIST,
                'value'   => $normalized,
                'type'    => 'json',
                'version' => $newVersion,
            ];
        }

        Db::table('setting')->insert([
            'key'        => self::LINK_DOMAIN_WHITELIST,
            'value'      => $encoded,
            'type'       => 'json',
            'version'    => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $after = [
            'key'     => self::LINK_DOMAIN_WHITELIST,
            'value'   => $normalized,
            'version' => 1,
        ];
        (new AuditService())->write(
            $this->adminIdOf($context),
            'setting.update',
            'setting',
            self::LINK_DOMAIN_WHITELIST,
            null,
            $after
        );

        return [
            'key'     => self::LINK_DOMAIN_WHITELIST,
            'value'   => $normalized,
            'type'    => 'json',
            'version' => 1,
        ];
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}
