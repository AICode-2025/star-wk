<?php
declare(strict_types=1);

namespace app\service\content;

use app\exception\BusinessException;
use app\support\TimeFormat;

/**
 * 内容中台服务公共基类：权限/数据范围校验、JSON 编解码、重复键识别等。
 */
abstract class ContentBaseService
{
    /**
     * @param array<string, mixed> $context
     */
    protected function assertPermission(array $context, string $permission): void
    {
        $permissions = $context['permissions'] ?? ($context['admin']['permissions'] ?? []);
        if (!is_array($permissions) || !in_array($permission, $permissions, true)) {
            throw new BusinessException(403, 40301, "缺少 {$permission} 权限");
        }
    }

    /**
     * 内容中台数据未按人/分类分区，仅 data_scope=all（或未提供）可访问，其余返回 403/40301。
     *
     * @param array<string, mixed> $context
     */
    protected function assertDataScope(array $context): void
    {
        $scope = $context['data_scope'] ?? ($context['admin']['data_scope'] ?? 'all');
        if ($scope !== '' && $scope !== 'all') {
            throw new BusinessException(403, 40301, '超出数据范围');
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }

    protected function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    protected function formatTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return TimeFormat::rfc3339((string) $value);
    }

    protected function encodeJson(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? null : $encoded;
    }

    protected function decodeJson(mixed $raw): mixed
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode((string) $raw, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    protected function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }

    protected function truncate(string $text, int $maxChars): string
    {
        if ($maxChars <= 0 || mb_strlen($text) <= $maxChars) {
            return $text;
        }

        return mb_substr($text, 0, $maxChars);
    }

    protected function sanitizeMessage(string $message, int $maxLen = 1000): string
    {
        $clean = preg_replace('/\s+/u', ' ', trim($message)) ?? '';
        $clean = preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/i', '$1***', $clean) ?? $clean;

        return mb_substr($clean, 0, $maxLen);
    }
}
