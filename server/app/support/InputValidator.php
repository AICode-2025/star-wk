<?php
declare(strict_types=1);

namespace app\support;

use app\exception\BusinessException;

/**
 * 管理端写接口字段校验辅助：422 统一返回 data.fields，枚举/引用非法使用 40002。
 */
final class InputValidator
{
    public static function failField(string $field, string $reason, int $bizCode = 40001): never
    {
        throw new BusinessException(422, $bizCode, $reason, ['fields' => [$field => [$reason]]]);
    }

    public static function requireString(array $data, string $field, int $maxLen = 0, bool $trim = true): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            self::failField($field, "{$field} 必填");
        }
        if (!is_string($data[$field])) {
            self::failField($field, "{$field} 必须为字符串");
        }
        $value = $trim ? trim($data[$field]) : $data[$field];
        if ($value === '') {
            self::failField($field, "{$field} 不能为空");
        }
        if ($maxLen > 0 && mb_strlen($value) > $maxLen) {
            self::failField($field, "{$field} 长度不能超过 {$maxLen}");
        }

        return $value;
    }

    public static function optionalString(
        array $data,
        string $field,
        int $maxLen = 0,
        bool $trim = true,
        ?string $default = ''
    ): ?string {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $default;
        }
        if (!is_string($data[$field])) {
            self::failField($field, "{$field} 必须为字符串");
        }
        $value = $trim ? trim($data[$field]) : $data[$field];
        if ($maxLen > 0 && mb_strlen($value) > $maxLen) {
            self::failField($field, "{$field} 长度不能超过 {$maxLen}");
        }

        return $value;
    }

    /**
     * @param string[] $allowed
     */
    public static function requireEnum(array $data, string $field, array $allowed): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
            self::failField($field, "{$field} 必填");
        }

        return self::enumValue($field, $data[$field], $allowed);
    }

    /**
     * @param string[] $allowed
     */
    public static function enumValue(string $field, mixed $value, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            self::failField($field, "{$field} 枚举值非法", 40002);
        }

        return $value;
    }

    /**
     * @param string[] $allowed
     */
    public static function optionalEnum(array $data, string $field, array $allowed, ?string $default = null): ?string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $default;
        }

        return self::enumValue($field, $data[$field], $allowed);
    }

    public static function intValue(string $field, mixed $value, ?int $min = null, ?int $max = null): int
    {
        if (is_int($value)) {
            $number = $value;
        } elseif (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            $number = (int) trim($value);
        } else {
            self::failField($field, "{$field} 必须为整数");
        }
        if ($min !== null && $number < $min) {
            self::failField($field, "{$field} 不能小于 {$min}");
        }
        if ($max !== null && $number > $max) {
            self::failField($field, "{$field} 不能大于 {$max}");
        }

        return $number;
    }

    /**
     * @return int[]
     */
    public static function intList(string $field, mixed $value): array
    {
        if (!is_array($value)) {
            self::failField($field, "{$field} 必须为数组");
        }
        $ids = [];
        foreach ($value as $item) {
            if (is_int($item)) {
                $id = $item;
            } elseif (is_string($item) && preg_match('/^\d+$/', trim($item)) === 1) {
                $id = (int) trim($item);
            } else {
                self::failField($field, "{$field} 元素必须为正整数");
            }
            if ($id <= 0) {
                self::failField($field, "{$field} 元素必须为正整数");
            }
            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    public static function boolValue(string $field, mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 0 || $value === 1) {
            return $value === 1;
        }
        if ($value === '0' || $value === '1') {
            return $value === '1';
        }
        self::failField($field, "{$field} 必须为布尔值");
    }

    public static function statusToInt(mixed $value): int
    {
        if ($value === null) {
            return 1;
        }
        $normalized = is_string($value) ? strtolower(trim($value)) : $value;
        if ($normalized === 1 || $normalized === '1' || $normalized === 'active') {
            return 1;
        }
        if ($normalized === 0 || $normalized === '0' || $normalized === 'disabled') {
            return 0;
        }
        self::failField('status', 'status 枚举非法', 40002);

        return 1;
    }

    public static function statusLabel(int $status): string
    {
        return $status === 1 ? 'active' : 'disabled';
    }

    public static function jsonObject(array $data, string $field): ?array
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return null;
        }
        $value = $data[$field];
        if (!is_array($value)) {
            self::failField($field, "{$field} 必须为 JSON 对象");
        }
        if ($value === []) {
            return null;
        }
        if (array_is_list($value)) {
            self::failField($field, "{$field} 必须为 JSON 对象");
        }

        return $value;
    }

    public static function dateTime(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            self::failField($field, "{$field} 时间格式无效");
        }
        try {
            return TimeFormat::parseDateTime($value, $field);
        } catch (BusinessException $e) {
            self::failField($field, "{$field} 时间格式无效");
        }

        return null;
    }

    public static function centsFromDecimal(?string $price): int
    {
        $price = trim((string) $price);
        if ($price === '' || preg_match('/^\d+(\.\d+)?$/', $price) !== 1) {
            return 0;
        }
        $parts = explode('.', $price, 2);
        $intPart = (int) $parts[0];
        $frac = substr($parts[1] ?? '', 0, 2);
        $frac = str_pad($frac, 2, '0', STR_PAD_RIGHT);

        return $intPart * 100 + (int) $frac;
    }

    public static function decimalFromCents(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
