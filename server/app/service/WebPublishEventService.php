<?php
declare(strict_types=1);

namespace app\service;

use app\support\TimeFormat;
use think\facade\Db;
use think\facade\Log;

/**
 * WEB 发布事件 outbox（web_publish_event）。
 * - 在发布/下线/已发布内容更新/改 slug 的同一业务事务内写入事件（event_key 幂等）；
 * - 不接外部队列：提供 claimPending/consume/complete/fail 内部消费与标记方法；
 * - 失败按 1m/5m/30m/2h/6h 指数退避，达到 max_retries 置 failed、记录 alerted_at 并打结构化告警日志；
 * - running 超时按 updated_at 租约回收（reclaimStale）。
 */
class WebPublishEventService
{
    public const EVENT_TYPE_ENUM = ['publish', 'offline', 'update', 'slug_change', 'delete'];
    public const STATUS_ENUM = ['pending', 'running', 'success', 'failed'];
    public const CONTENT_TYPE_ENUM = ['resource', 'article', 'weekly'];
    public const TARGET_TYPE_ENUM = ['resource', 'article'];
    public const DEFAULT_MAX_RETRIES = 5;
    public const BACKOFF_SECONDS = [60, 300, 1800, 7200, 21600];

    /**
     * 写入一条 outbox 事件（同事务调用；同一 event_key 重放不重复生成）。
     *
     * @param array{
     *   slug?: string,
     *   previous_slug?: string,
     *   payload?: array<string, mixed>,
     *   content_version?: string|int,
     *   fingerprint?: string,
     *   max_retries?: int
     * } $options
     * @return array{event_id: int, event_key: string, created: bool, row: array}
     */
    public function record(
        string $contentType,
        string $targetType,
        int $targetId,
        string $eventType,
        array $options = []
    ): array {
        if (!in_array($contentType, self::CONTENT_TYPE_ENUM, true)) {
            throw new \InvalidArgumentException('unsupported web event content_type');
        }
        if (!in_array($targetType, self::TARGET_TYPE_ENUM, true)) {
            throw new \InvalidArgumentException('unsupported web event target_type');
        }
        if (!in_array($eventType, self::EVENT_TYPE_ENUM, true)) {
            throw new \InvalidArgumentException('unsupported web event event_type');
        }
        if ($targetId <= 0) {
            throw new \InvalidArgumentException('invalid web event target_id');
        }

        $slug = trim((string) ($options['slug'] ?? ''));
        $previousSlug = trim((string) ($options['previous_slug'] ?? ''));
        $payload = isset($options['payload']) && is_array($options['payload']) ? $options['payload'] : [];
        $payload = $this->sanitizePayload($payload);
        if (!isset($payload['action'])) {
            $payload['action'] = $eventType;
        }
        if (!isset($payload['affected_paths']) || !is_array($payload['affected_paths'])) {
            $payload['affected_paths'] = $this->buildAffectedPaths($contentType, $eventType, $slug, $previousSlug);
        }
        if (isset($options['content_version']) && $options['content_version'] !== null && $options['content_version'] !== '') {
            $payload['content_version'] = (string) $options['content_version'];
        }
        if ($slug !== '') {
            $payload['slug'] = $slug;
        }
        if ($previousSlug !== '') {
            $payload['previous_slug'] = $previousSlug;
        }

        $fingerprint = isset($options['fingerprint']) && is_string($options['fingerprint']) && trim($options['fingerprint']) !== ''
            ? trim($options['fingerprint'])
            : $this->fingerprint($payload, $slug, $previousSlug);
        $eventKey = $this->buildEventKey($contentType, $targetId, $eventType, $fingerprint);

        $existing = Db::table('web_publish_event')->where('event_key', $eventKey)->find();
        if ($existing !== null) {
            return [
                'event_id'  => (int) $existing['event_id'],
                'event_key' => $eventKey,
                'created'   => false,
                'row'       => $existing,
            ];
        }

        $now = date('Y-m-d H:i:s');
        $maxRetries = (int) ($options['max_retries'] ?? config('seo.event.max_retries', self::DEFAULT_MAX_RETRIES));
        if ($maxRetries < 1) {
            $maxRetries = self::DEFAULT_MAX_RETRIES;
        }
        $insert = [
            'event_key'     => $eventKey,
            'content_type'  => $contentType,
            'target_type'   => $targetType,
            'target_id'     => $targetId,
            'event_type'    => $eventType,
            'slug'          => $slug,
            'previous_slug' => $previousSlug,
            'payload'       => $this->encodeJson($payload),
            'status'        => 'pending',
            'retry_count'   => 0,
            'max_retries'   => $maxRetries,
            'next_retry_at' => $now,
            'error_message' => '',
            'alerted_at'    => null,
            'created_at'    => $now,
            'updated_at'    => $now,
        ];

        try {
            $eventId = (int) Db::table('web_publish_event')->insertGetId($insert);
            if ($eventId <= 0) {
                throw new \RuntimeException('create web_publish_event failed');
            }
            $row = Db::table('web_publish_event')->where('event_id', $eventId)->find();
            if ($row === null) {
                throw new \RuntimeException('web_publish_event missing after insert');
            }

            return [
                'event_id'  => $eventId,
                'event_key' => $eventKey,
                'created'   => true,
                'row'       => $row,
            ];
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                $row = Db::table('web_publish_event')->where('event_key', $eventKey)->find();
                if ($row !== null) {
                    return [
                        'event_id'  => (int) $row['event_id'],
                        'event_key' => $eventKey,
                        'created'   => false,
                        'row'       => $row,
                    ];
                }
            }
            throw $e;
        }
    }

    /**
     * 回收 running 租约超时的事件回 pending（由 worker 周期性调用）。
     */
    public function reclaimStale(?int $leaseSeconds = null): int
    {
        if ($leaseSeconds === null || $leaseSeconds <= 0) {
            $leaseSeconds = (int) config('seo.event.lease_seconds', 600);
        }
        if ($leaseSeconds < 30) {
            $leaseSeconds = 30;
        }
        $now = date('Y-m-d H:i:s');
        $cutoff = date('Y-m-d H:i:s', time() - $leaseSeconds);
        $affected = Db::table('web_publish_event')
            ->where('status', 'running')
            ->where('updated_at', '<', $cutoff)
            ->update([
                'status'        => 'pending',
                'next_retry_at' => $now,
                'error_message' => 'running 租约超时回收',
                'updated_at'    => $now,
            ]);

        return (int) $affected;
    }

    /**
     * 按 status=pending AND next_retry_at<=now 认领事件并置 running（单实例 worker 语义）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function claimPending(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $now = date('Y-m-d H:i:s');
        $rows = Db::table('web_publish_event')
            ->where('status', 'pending')
            ->where(function ($q) use ($now) {
                $q->whereNull('next_retry_at')->whereOr('next_retry_at', '<=', $now);
            })
            ->order('event_id', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();
        $claimed = [];
        foreach ($rows as $row) {
            $eventId = (int) $row['event_id'];
            $affected = Db::table('web_publish_event')
                ->where('event_id', $eventId)
                ->where('status', 'pending')
                ->update([
                    'status'        => 'running',
                    'next_retry_at' => null,
                    'updated_at'    => $now,
                ]);
            if ((int) $affected === 0) {
                continue;
            }
            $row['status'] = 'running';
            $row['next_retry_at'] = null;
            $row['updated_at'] = $now;
            $claimed[] = $row;
        }

        return $claimed;
    }

    /**
     * 标记 running 完成（success）。
     */
    public function complete(int $eventId): array
    {
        $now = date('Y-m-d H:i:s');
        Db::table('web_publish_event')
            ->where('event_id', $eventId)
            ->whereIn('status', ['pending', 'running'])
            ->update([
                'status'        => 'success',
                'next_retry_at' => null,
                'error_message' => '',
                'updated_at'    => $now,
            ]);

        return $this->requireEvent($eventId);
    }

    /**
     * 标记失败：未达上限回 pending + 指数退避；达到 max_retries 置 failed、记录 alerted_at 并告警。
     */
    public function fail(int $eventId, string $errorMessage): array
    {
        $row = $this->requireEvent($eventId);
        $nowTs = time();
        $now = date('Y-m-d H:i:s', $nowTs);
        if ((string) $row['status'] === 'success') {
            return $row;
        }
        $retryCount = (int) $row['retry_count'] + 1;
        $maxRetries = max(1, (int) ($row['max_retries'] ?? self::DEFAULT_MAX_RETRIES));
        $error = $this->sanitizeErrorMessage($errorMessage);

        if ($retryCount >= $maxRetries) {
            $update = [
                'status'        => 'failed',
                'retry_count'   => $retryCount,
                'next_retry_at' => null,
                'error_message' => $error,
                'alerted_at'    => $row['alerted_at'] ?? $now,
                'updated_at'    => $now,
            ];
            Db::table('web_publish_event')->where('event_id', $eventId)->update($update);
            Log::error('web_publish_event failed and alerted', [
                'event_id'     => $eventId,
                'content_type' => (string) $row['content_type'],
                'target_type'  => (string) $row['target_type'],
                'target_id'    => (int) $row['target_id'],
                'event_type'   => (string) $row['event_type'],
                'retry_count'  => $retryCount,
                'max_retries'  => $maxRetries,
            ]);
            (new AlertService())->notify(
                'web_publish.failed',
                'WEB 发布事件失败',
                [
                    'event_id'     => $eventId,
                    'content_type' => (string) $row['content_type'],
                    'target_type'  => (string) $row['target_type'],
                    'target_id'    => (int) $row['target_id'],
                    'event_type'   => (string) $row['event_type'],
                    'retry_count'  => $retryCount,
                    'max_retries'  => $maxRetries,
                ],
                ['dedupe_key' => 'web_publish.failed:' . $eventId]
            );
        } else {
            $backoff = $this->backoffSeconds($retryCount);
            $update = [
                'status'        => 'pending',
                'retry_count'   => $retryCount,
                'next_retry_at' => date('Y-m-d H:i:s', $nowTs + $backoff),
                'error_message' => $error,
                'updated_at'    => $now,
            ];
            Db::table('web_publish_event')->where('event_id', $eventId)->update($update);
            Log::warning('web_publish_event failed, scheduled retry', [
                'event_id'     => $eventId,
                'content_type' => (string) $row['content_type'],
                'target_type'  => (string) $row['target_type'],
                'target_id'    => (int) $row['target_id'],
                'event_type'   => (string) $row['event_type'],
                'retry_count'  => $retryCount,
                'next_retry_at' => $update['next_retry_at'],
            ]);
        }

        return $this->requireEvent($eventId);
    }

    /**
     * 内部消费入口（不接外部队列）：认领 pending → 调 handler → success 或按退避 fail。
     * handler 收到格式化事件（payload 已解码为数组），抛出异常视为构建失败。
     *
     * @return array{claimed: int, success: int, failed: int, results: array<int, array<string, mixed>>}
     */
    public function consume(callable $handler, int $limit = 20, bool $reclaimStale = true): array
    {
        if ($reclaimStale) {
            $this->reclaimStale();
        }
        $events = $this->claimPending($limit);
        $success = 0;
        $failed = 0;
        $results = [];
        foreach ($events as $row) {
            $eventId = (int) $row['event_id'];
            $formatted = $this->formatEvent($row);
            try {
                $handler($formatted);
                $after = $this->complete($eventId);
                $success++;
                $results[] = ['event_id' => $eventId, 'status' => (string) $after['status']];
            } catch (\Throwable $e) {
                $after = $this->fail($eventId, $e->getMessage());
                $failed++;
                $results[] = [
                    'event_id'   => $eventId,
                    'status'     => (string) $after['status'],
                    'retry_count' => (int) $after['retry_count'],
                ];
            }
        }

        return [
            'claimed' => count($events),
            'success' => $success,
            'failed'  => $failed,
            'results' => $results,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatEvent(array $row, bool $decodePayload = true): array
    {
        $payload = null;
        if (isset($row['payload']) && $row['payload'] !== null && $row['payload'] !== '') {
            if ($decodePayload) {
                $decoded = json_decode((string) $row['payload'], true);
                $payload = is_array($decoded) ? $decoded : null;
            } else {
                $payload = (string) $row['payload'];
            }
        }

        return [
            'event_id'      => (int) $row['event_id'],
            'event_key'     => (string) $row['event_key'],
            'content_type'  => (string) $row['content_type'],
            'target_type'   => (string) $row['target_type'],
            'target_id'     => (int) $row['target_id'],
            'event_type'    => (string) $row['event_type'],
            'slug'          => (string) ($row['slug'] ?? ''),
            'previous_slug' => (string) ($row['previous_slug'] ?? ''),
            'payload'       => $payload,
            'status'        => (string) $row['status'],
            'retry_count'   => (int) ($row['retry_count'] ?? 0),
            'max_retries'   => (int) ($row['max_retries'] ?? self::DEFAULT_MAX_RETRIES),
            'next_retry_at' => isset($row['next_retry_at']) && $row['next_retry_at'] !== null
                ? TimeFormat::rfc3339((string) $row['next_retry_at'])
                : null,
            'error_message' => (string) ($row['error_message'] ?? ''),
            'alerted_at'    => isset($row['alerted_at']) && $row['alerted_at'] !== null
                ? TimeFormat::rfc3339((string) $row['alerted_at'])
                : null,
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    public function backoffSeconds(int $retryCount): int
    {
        $backoffs = config('seo.event.backoff_seconds', self::BACKOFF_SECONDS);
        if (!is_array($backoffs) || $backoffs === []) {
            $backoffs = self::BACKOFF_SECONDS;
        }
        $index = max(0, $retryCount - 1);
        if ($index >= count($backoffs)) {
            $index = count($backoffs) - 1;
        }

        return max(0, (int) $backoffs[$index]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return string[]
     */
    private function buildAffectedPaths(string $contentType, string $eventType, string $slug, string $previousSlug): array
    {
        $prefix = $contentType === 'resource' ? 'resources' : ($contentType === 'weekly' ? 'weeklies' : 'articles');
        $paths = [];
        if ($slug !== '') {
            $paths[] = '/' . $prefix . '/' . $slug;
        }
        if ($previousSlug !== '' && $previousSlug !== $slug) {
            $paths[] = '/' . $prefix . '/' . $previousSlug;
        }
        $paths[] = '/' . $prefix;
        if ($eventType === 'publish' || $eventType === 'offline' || $eventType === 'delete') {
            $paths[] = '/';
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function fingerprint(array $payload, string $slug, string $previousSlug): string
    {
        $normalized = $this->normalizeForHash($payload);
        $raw = $this->encodeJson($normalized) . '|' . $slug . '|' . $previousSlug;

        return sha1($raw);
    }

    private function normalizeForHash(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $k => $v) {
            $value[$k] = $this->normalizeForHash($v);
        }

        return $value;
    }

    private function buildEventKey(string $contentType, int $targetId, string $eventType, string $fingerprint): string
    {
        $fp = trim($fingerprint);
        if ($fp === '' || preg_match('/^[A-Za-z0-9._-]+$/', $fp) !== 1 || strlen($fp) > 48) {
            $fp = substr(sha1($fp), 0, 32);
        }
        $key = $contentType . ':' . $targetId . ':' . $eventType . ':' . $fp;

        return mb_substr($key, 0, 128);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        $forbidden = ['compliance', 'compliance_hit', 'compliance_hits', 'compliance_status', 'mp_compliance', 'source_ref', 'storage_key', 'preview_key', 'secret'];
        $out = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $forbidden, true)) {
                continue;
            }
            $out[$key] = $value;
        }

        return $out;
    }

    private function sanitizeErrorMessage(string $message): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $message));
        if (mb_strlen($text) > 500) {
            $text = mb_substr($text, 0, 500);
        }

        return $text;
    }

    private function requireEvent(int $eventId): array
    {
        $row = Db::table('web_publish_event')->where('event_id', $eventId)->find();
        if ($row === null) {
            throw new \RuntimeException('web_publish_event not found: ' . $eventId);
        }

        return $row;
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
