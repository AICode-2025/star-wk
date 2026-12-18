<?php
declare(strict_types=1);

namespace app\support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * 会员周期模型：duration_value + duration_unit + is_lifetime。
 * duration_days 仅作契约兼容展示列，由新模型推导并保持同步；到期计算按自然月/年。
 * 终身计划（is_lifetime=1）的周期字段允许为 NULL。
 */
final class VipPlanDuration
{
    public const UNIT_ENUM = ['day', 'week', 'month', 'year'];
    public const MAX_DAYS = 36500;
    public const LEGACY_LIFETIME_DAYS = 36500;

    public static function normalizeUnit(mixed $unit): string
    {
        if (!is_string($unit)) {
            InputValidator::failField('duration_unit', 'duration_unit 必须为字符串');
        }
        $normalized = strtolower(trim($unit));
        if (!in_array($normalized, self::UNIT_ENUM, true)) {
            InputValidator::failField('duration_unit', 'duration_unit 仅支持 day/week/month/year');
        }

        return $normalized;
    }

    public static function isLifetime(array $plan): bool
    {
        $raw = $plan['is_lifetime'] ?? 0;

        return $raw === true || $raw === 1 || $raw === '1' || $raw === 'true';
    }

    public static function value(array $plan): int
    {
        $value = (int) ($plan['duration_value'] ?? 0);
        if ($value > 0) {
            return $value;
        }

        return max(0, (int) ($plan['duration_days'] ?? 0));
    }

    public static function unit(array $plan): string
    {
        $unit = strtolower(trim((string) ($plan['duration_unit'] ?? '')));
        if ($unit === '' || !in_array($unit, self::UNIT_ENUM, true)) {
            return 'day';
        }

        return $unit;
    }

    /**
     * 按天折算的兼容展示周期（天）；终身计划返回契约兼容上限值 36500（契约周期字段待变更）。
     */
    public static function legacyDays(int $value, string $unit, bool $isLifetime): int
    {
        if ($isLifetime) {
            return self::LEGACY_LIFETIME_DAYS;
        }
        $factor = match ($unit) {
            'week'  => 7,
            'month' => 30,
            'year'  => 365,
            default => 1,
        };
        $days = $value * $factor;

        return max(1, min(self::MAX_DAYS, $days));
    }

    public static function legacyDaysFromPlan(array $plan): int
    {
        if (self::isLifetime($plan)) {
            return self::LEGACY_LIFETIME_DAYS;
        }

        return self::legacyDays(self::value($plan), self::unit($plan), false);
    }

    /**
     * 接口展示用兼容天数：终身计划返回 null（周期可空），非终身按新模型折算。
     */
    public static function legacyDaysOrNull(array $plan): ?int
    {
        if (self::isLifetime($plan)) {
            return null;
        }

        return self::legacyDays(self::value($plan), self::unit($plan), false);
    }

    public static function valueOrNull(array $plan): ?int
    {
        if (self::isLifetime($plan)) {
            return null;
        }
        $value = self::value($plan);

        return $value > 0 ? $value : null;
    }

    public static function unitOrNull(array $plan): ?string
    {
        if (self::isLifetime($plan)) {
            return null;
        }
        $unit = strtolower(trim((string) ($plan['duration_unit'] ?? '')));
        if (!in_array($unit, self::UNIT_ENUM, true)) {
            return null;
        }

        return $unit;
    }

    /**
     * 从基准时间（支付时间/续费基准）按计划周期计算到期时间；终身返回 null。
     */
    public static function expiryFrom(string $base, array $plan): ?string
    {
        if (self::isLifetime($plan)) {
            return null;
        }
        $value = self::value($plan);
        if ($value <= 0) {
            $value = 30;
        }
        $unit = self::unit($plan);

        return self::addDuration($base, $value, $unit);
    }

    public static function addDuration(string $base, int $value, string $unit): string
    {
        $value = max(1, $value);
        $unit = in_array($unit, self::UNIT_ENUM, true) ? $unit : 'day';
        try {
            $tz = new DateTimeZone('Asia/Shanghai');
            $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $base, $tz);
            if ($dt === false) {
                $dt = new DateTimeImmutable($base, $tz);
            }
            $modified = $dt->modify('+' . $value . ' ' . $unit . 's');
            if ($modified === false) {
                $modified = $dt->modify('+' . $value . ' days');
            }
            if ($modified === false) {
                return date('Y-m-d H:i:s', time() + $value * 86400);
            }

            return $modified->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return date('Y-m-d H:i:s', time() + $value * 86400);
        }
    }
}
