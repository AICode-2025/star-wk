<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\AdSlotCatalog;
use app\support\AttributionNormalizer;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * C 端广告位配置与事件上报（openapi.yaml）。
 * - GET /api/ads/config：公开只读，仅返回全局与位置均启用且 ad_unit_id 非空的广告位；
 * - POST /api/ads/events：可选 JWT，写 ad_event（确定性/客户端幂等、日上限频控、限流、visit_id/channel 归因）。
 * 不记收益金额、不存 IP/UA/设备指纹/个人信息，日志不打印原始请求体。
 */
class AdService
{
    public const EVENT_TYPES = [
        'exposure',
        'click',
        'reward_complete',
        'reward_abandon',
        'load_fail',
        'fallback',
    ];

    public const REASONS = [
        'not_configured',
        'no_fill',
        'load_fail',
        'timeout',
        'frequency_limit',
        'already_unlocked',
        'content_unavailable',
        'not_supported',
        'other',
    ];

    public const CHANNELS = AttributionNormalizer::CHANNELS;
    public const TIMEZONE = 'Asia/Shanghai';
    public const RATE_LIMIT_SCOPE = 'ad_event';
    public const RATE_LIMIT_ACTOR_MAX = 60;
    public const RATE_LIMIT_ACTOR_WINDOW = 60;
    public const RATE_LIMIT_IP_MAX = 120;
    public const RATE_LIMIT_IP_WINDOW = 60;

    private const ID_PATTERN = '/^[A-Za-z0-9_-]{16,32}\z/';

    /**
     * C 端可渲染广告位配置（未配置/全局关闭/全部位置未生效返回 enabled=false、slots=[]）。
     *
     * @return array{enabled: bool, slots: array<int, array{slot: string, ad_type: string, ad_unit_id: string, daily_limit_per_user: int, min_interval_seconds: int}>}
     */
    public function getPublicConfig(): array
    {
        $setting = (new SettingService())->getAdSlotSetting();
        if (!(bool) $setting['enabled']) {
            return ['enabled' => false, 'slots' => []];
        }

        $slots = [];
        foreach ($setting['slots'] as $slot) {
            if (!(bool) ($slot['enabled'] ?? false)) {
                continue;
            }
            $adUnitId = (string) ($slot['ad_unit_id'] ?? '');
            if ($adUnitId === '') {
                continue;
            }
            $slots[] = [
                'slot'                 => (string) $slot['slot'],
                'ad_type'              => (string) $slot['ad_type'],
                'ad_unit_id'           => $adUnitId,
                'daily_limit_per_user' => (int) $slot['daily_limit_per_user'],
                'min_interval_seconds' => (int) $slot['min_interval_seconds'],
            ];
        }

        if ($slots === []) {
            return ['enabled' => false, 'slots' => []];
        }

        return ['enabled' => true, 'slots' => $slots];
    }

    /**
     * 上报广告事件（写 ad_event）。
     *
     * @param array<string, mixed> $data
     * @return array{event_id: int, slot: string, ad_type: string, event_type: string, deduplicated: bool, counted: bool, limit_exceeded: bool, occurred_at: string, daily_count: int}
     */
    public function reportEvent(array $data, int $userId, string $clientIp): array
    {
        $slot = InputValidator::enumValue('slot', $this->requiredValue($data, 'slot'), AdSlotCatalog::POSITIONS);
        $eventType = InputValidator::enumValue('event_type', $this->requiredValue($data, 'event_type'), self::EVENT_TYPES);
        $channel = InputValidator::enumValue('channel', $this->requiredValue($data, 'channel'), self::CHANNELS);
        $this->assertEventSlotCompatible($slot, $eventType);

        $visitId = $this->normalizeVisitId($data['visit_id'] ?? null);
        $deviceId = $this->normalizeDeviceId($data, $userId);
        $resourceId = $this->normalizeResourceId($data['resource_id'] ?? null);
        $reason = $this->normalizeReason($data, $eventType);
        $clientEventId = $this->normalizeClientEventId($data, $eventType);

        $adType = AdSlotCatalog::adTypeOf($slot);
        $actor = $userId > 0 ? 'u' . $userId : 'd' . $deviceId;

        $now = new \DateTimeImmutable('now', new \DateTimeZone(self::TIMEZONE));
        $occurredAt = $now->format('Y-m-d H:i:s');
        $dateKey = $now->format('Ymd');
        $dayStart = $now->format('Y-m-d 00:00:00');
        $dayEnd = $now->modify('+1 day')->format('Y-m-d 00:00:00');

        $this->enforceRateLimit($userId, $deviceId, $clientIp);

        $countingEvent = $adType === 'reward_video' ? 'reward_complete' : 'exposure';
        $isCountingEvent = $eventType === $countingEvent;

        $dedupKey = null;
        if ($eventType === 'reward_complete') {
            $dedupKey = sprintf('reward_complete:%s:%d:%s:%s', $slot, $resourceId, $actor, $dateKey);
        } elseif ($clientEventId !== null) {
            $dedupKey = sprintf('client:%s:%s:%s', $eventType, $actor, $clientEventId);
        }

        if ($dedupKey !== null) {
            $existing = Db::table('ad_event')->where('dedup_key', $dedupKey)->find();
            if ($existing !== null) {
                $dailyCount = $this->dailyCountingMax($slot, $countingEvent, $userId, $deviceId, $dayStart, $dayEnd);

                return $this->buildResult(
                    (int) $existing['event_id'],
                    $slot,
                    $adType,
                    $eventType,
                    true,
                    false,
                    false,
                    (string) $existing['occurred_at'],
                    $dailyCount
                );
            }
        }

        $dailyLimit = $this->dailyLimitForSlot($slot);
        $currentMaxCount = $this->dailyCountingMax(
            $slot,
            $countingEvent,
            $userId,
            $deviceId,
            $dayStart,
            $dayEnd
        );

        if ($isCountingEvent && $dailyLimit > 0 && $currentMaxCount >= $dailyLimit) {
            return $this->buildResult(
                0,
                $slot,
                $adType,
                $eventType,
                false,
                false,
                true,
                $occurredAt,
                $currentMaxCount
            );
        }

        $insert = [
            'dedup_key'   => $dedupKey,
            'slot'        => $slot,
            'ad_type'     => $adType,
            'event_type'  => $eventType,
            'visit_id'    => $visitId,
            'channel'     => $channel,
            'user_id'     => $userId > 0 ? $userId : null,
            'device_id'   => $deviceId,
            'resource_id' => $resourceId,
            'reason'      => $reason,
            'occurred_at' => $occurredAt,
            'created_at'  => $occurredAt,
        ];

        try {
            $eventId = (int) Db::table('ad_event')->insertGetId($insert);
        } catch (\Throwable $e) {
            if ($dedupKey !== null && $this->isDuplicateKey($e)) {
                $existing = Db::table('ad_event')->where('dedup_key', $dedupKey)->find();
                if ($existing !== null) {
                    $dailyCount = $this->dailyCountingMax(
                        $slot,
                        $countingEvent,
                        $userId,
                        $deviceId,
                        $dayStart,
                        $dayEnd
                    );

                    return $this->buildResult(
                        (int) $existing['event_id'],
                        $slot,
                        $adType,
                        $eventType,
                        true,
                        false,
                        false,
                        (string) $existing['occurred_at'],
                        $dailyCount
                    );
                }
            }
            throw $e;
        }
        if ($eventId <= 0) {
            throw new BusinessException(500, 50000, '广告事件写入失败');
        }

        $dailyCount = $isCountingEvent ? $currentMaxCount + 1 : $currentMaxCount;

        return $this->buildResult(
            $eventId,
            $slot,
            $adType,
            $eventType,
            false,
            $isCountingEvent,
            false,
            $occurredAt,
            $dailyCount
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requiredValue(array $data, string $field): mixed
    {
        if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
            throw new BusinessException(400, 40001, "{$field} 必填");
        }

        return $data[$field];
    }

    private function assertEventSlotCompatible(string $slot, string $eventType): void
    {
        if (in_array($eventType, ['reward_complete', 'reward_abandon'], true) && !AdSlotCatalog::isRewardSlot($slot)) {
            InputValidator::failField('event_type', 'event_type 与 slot 不兼容', 40002);
        }
        if ($eventType === 'click' && !AdSlotCatalog::isDisplaySlot($slot)) {
            InputValidator::failField('event_type', 'event_type 与 slot 不兼容', 40002);
        }
    }

    private function normalizeVisitId(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        if (mb_strlen($value) > 64 || preg_match(self::ID_PATTERN, $value) !== 1) {
            return '';
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function normalizeDeviceId(array $data, int $userId): string
    {
        $value = $data['device_id'] ?? null;
        if ($value === null || $value === '') {
            if ($userId <= 0) {
                InputValidator::failField('device_id', '未登录时 device_id 必填');
            }

            return '';
        }
        if (!is_string($value) || preg_match(self::ID_PATTERN, $value) !== 1) {
            InputValidator::failField('device_id', 'device_id 必须为 16-32 位 [A-Za-z0-9_-]');
        }

        return $value;
    }

    private function normalizeResourceId(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }
        if (is_int($value)) {
            if ($value < 0) {
                InputValidator::failField('resource_id', 'resource_id 必须为大于等于 0 的整数');
            }

            return $value;
        }
        if (!is_string($value)) {
            InputValidator::failField('resource_id', 'resource_id 必须为大于等于 0 的整数');
        }
        $raw = trim($value);
        if ($raw === '' || preg_match('/^\d+\z/', $raw) !== 1) {
            InputValidator::failField('resource_id', 'resource_id 必须为大于等于 0 的整数');
        }
        $digits = ltrim($raw, '0');
        if ($digits === '') {
            return 0;
        }
        $max = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            InputValidator::failField('resource_id', 'resource_id 超出范围');
        }

        return (int) $digits;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function normalizeReason(array $data, string $eventType): string
    {
        if (!in_array($eventType, ['load_fail', 'fallback'], true)) {
            return '';
        }
        $value = $data['reason'] ?? null;
        if ($value === null || $value === '') {
            return '';
        }

        return InputValidator::enumValue('reason', $value, self::REASONS);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function normalizeClientEventId(array $data, string $eventType): ?string
    {
        if ($eventType === 'reward_complete') {
            return null;
        }
        $value = $data['client_event_id'] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match(self::ID_PATTERN, $value) !== 1) {
            InputValidator::failField('client_event_id', 'client_event_id 必须为 16-32 位 [A-Za-z0-9_-]');
        }

        return $value;
    }

    private function enforceRateLimit(int $userId, string $deviceId, string $clientIp): void
    {
        $limiter = new RateLimitService();
        if (!$limiter->isEnabled()) {
            return;
        }

        if ($userId > 0) {
            $subject = 'user:' . $userId;
            $limit = self::RATE_LIMIT_ACTOR_MAX;
            $window = self::RATE_LIMIT_ACTOR_WINDOW;
        } elseif ($deviceId !== '') {
            $subject = 'device:' . $deviceId;
            $limit = self::RATE_LIMIT_ACTOR_MAX;
            $window = self::RATE_LIMIT_ACTOR_WINDOW;
        } else {
            $ip = trim($clientIp) !== '' ? trim($clientIp) : 'unknown';
            $subject = 'ip:' . $ip;
            $limit = self::RATE_LIMIT_IP_MAX;
            $window = self::RATE_LIMIT_IP_WINDOW;
        }

        $result = $limiter->hitSubject(self::RATE_LIMIT_SCOPE, $subject, $limit, $window);
        if (!$result['allowed']) {
            $headers = $limiter->headers($result);
            $headers['Retry-After'] = (string) $result['retry_after'];
            throw new BusinessException(429, 42901, '请求过于频繁', null, $headers);
        }
    }

    private function dailyLimitForSlot(string $slot): int
    {
        $setting = (new SettingService())->getAdSlotSetting();
        foreach ($setting['slots'] as $item) {
            if ((string) $item['slot'] === $slot) {
                return (int) $item['daily_limit_per_user'];
            }
        }

        return AdSlotCatalog::DEFAULT_DAILY_LIMIT[$slot] ?? 0;
    }

    private function dailyCountingMax(
        string $slot,
        string $countingEvent,
        int $userId,
        string $deviceId,
        string $dayStart,
        string $dayEnd
    ): int {
        $counts = [];
        if ($userId > 0) {
            $counts[] = $this->dailyCountingCount($slot, $countingEvent, $userId, '', $dayStart, $dayEnd);
        }
        if ($deviceId !== '') {
            $counts[] = $this->dailyCountingCount($slot, $countingEvent, 0, $deviceId, $dayStart, $dayEnd);
        }
        if ($counts === []) {
            return 0;
        }

        return max($counts);
    }

    private function dailyCountingCount(
        string $slot,
        string $countingEvent,
        int $userId,
        string $deviceId,
        string $dayStart,
        string $dayEnd
    ): int {
        $query = Db::table('ad_event')
            ->where('slot', $slot)
            ->where('event_type', $countingEvent)
            ->where('occurred_at', '>=', $dayStart)
            ->where('occurred_at', '<', $dayEnd);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        } elseif ($deviceId !== '') {
            $query->where('device_id', $deviceId);
        }

        return (int) $query->count();
    }

    /**
     * @return array{event_id: int, slot: string, ad_type: string, event_type: string, deduplicated: bool, counted: bool, limit_exceeded: bool, occurred_at: string, daily_count: int}
     */
    private function buildResult(
        int $eventId,
        string $slot,
        string $adType,
        string $eventType,
        bool $deduplicated,
        bool $counted,
        bool $limitExceeded,
        string $occurredAt,
        int $dailyCount
    ): array {
        return [
            'event_id'        => $eventId,
            'slot'            => $slot,
            'ad_type'         => $adType,
            'event_type'      => $eventType,
            'deduplicated'    => $deduplicated,
            'counted'         => $counted,
            'limit_exceeded'  => $limitExceeded,
            'occurred_at'     => TimeFormat::rfc3339($occurredAt) ?? $occurredAt,
            'daily_count'     => max(0, $dailyCount),
        ];
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }
}
