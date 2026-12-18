<?php
declare(strict_types=1);

namespace app\support;

use app\exception\BusinessException;

final class TimeFormat
{
    public static function rfc3339(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $ts = strtotime($value);
        if ($ts === false) {
            return $value;
        }

        return date('c', $ts);
    }

    public static function parseDateTime(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new BusinessException(422, 40001, "{$field} 格式无效");
        }
        try {
            $dt = new \DateTimeImmutable(trim($value));
        } catch (\Throwable $e) {
            throw new BusinessException(422, 40001, "{$field} 格式无效");
        }

        return $dt->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }
}
