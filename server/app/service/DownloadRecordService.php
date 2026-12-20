<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;
use think\facade\Log;

/**
 * C 端下载记录服务（openapi.yaml，/download-records 2 path / 3 op）。
 * - 仅本人数据；记录由登录用户调用 download-url / link-url 签发成功时自动写入（默认），游客不记；
 * - 长期保留（默认），不自动清理；用户可单条删除/清空；
 * - 不返回签名 URL、storage_key、外链真实 URL/提取码、IP/UA；目标资源不可见时 available=false、resource=null；
 * - 记录写入失败不阻断签发，仅记录日志。
 */
class DownloadRecordService
{
    public const RECORD_TYPE_ENUM = ['download', 'link'];
    public const TITLE_SNAPSHOT_MAX_LENGTH = 200;
    public const VISIT_ID_PATTERN = '/^[A-Za-z0-9_-]{16,32}$/';

    /**
     * @return array{list: array<int, array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function listForUser(
        int $userId,
        array $viewer,
        mixed $recordTypeRaw,
        mixed $resourceIdRaw,
        int $page,
        int $pageSize
    ): array {
        $recordType = $this->parseRecordTypeFilter($recordTypeRaw);
        $resourceId = $this->parseResourceIdFilter($resourceIdRaw);

        $query = Db::table('download_record')->where('user_id', $userId);
        if ($recordType !== null) {
            $query->where('record_type', $recordType);
        }
        if ($resourceId !== null) {
            $query->where('resource_id', $resourceId);
        }
        $total = (int) $query->count();
        $rows = $query->order('created_at', 'desc')
            ->order('record_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->formatRecords($rows, $viewer),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * 管理端用户下载/外链跳转记录只读查询（GET /adminapi/download-records；脱敏）。
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function adminList(array $filters, int $page, int $pageSize): array
    {
        $query = Db::table('download_record');

        $userId = $this->optionalPositiveInt($filters, 'user_id');
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }
        $resourceId = $this->optionalPositiveInt($filters, 'resource_id');
        if ($resourceId !== null) {
            $query->where('resource_id', $resourceId);
        }

        $recordTypeRaw = $filters['record_type'] ?? null;
        if ($recordTypeRaw !== null && $recordTypeRaw !== '') {
            $query->where('record_type', InputValidator::enumValue('record_type', $recordTypeRaw, self::RECORD_TYPE_ENUM));
        }

        $channelRaw = $filters['channel'] ?? null;
        if ($channelRaw !== null && $channelRaw !== '') {
            $query->where('channel', InputValidator::enumValue(
                'channel',
                $channelRaw,
                ['pc', 'h5', 'mp', 'app', 'web']
            ));
        }

        foreach (['created_from' => '>=', 'created_to' => '<='] as $field => $op) {
            $raw = $filters[$field] ?? '';
            if ($raw !== null && $raw !== '') {
                $dt = InputValidator::dateTime($field, $raw);
                if ($dt !== null) {
                    $query->where('created_at', $op, $dt);
                }
            }
        }

        $total = (int) $query->count();
        $rows = $query->order('created_at', 'desc')
            ->order('record_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->formatAdminRecords($rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    private function optionalPositiveInt(array $filters, string $field): ?int
    {
        if (!array_key_exists($field, $filters) || $filters[$field] === null || $filters[$field] === '') {
            return null;
        }
        if (is_array($filters[$field])) {
            InputValidator::failField($field, "{$field} 必须为大于等于 1 的整数");
        }

        return InputValidator::intValue($field, $filters[$field], 1);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function formatAdminRecords(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $resourceIds = [];
        foreach ($rows as $row) {
            $resourceIds[] = (int) $row['resource_id'];
        }
        $uniqueIds = array_values(array_unique($resourceIds));
        $viewer = ['platform' => 'h5', 'channel' => 'h5', 'os' => 'other', 'user_id' => null];
        $visibleMap = (new PublicResourceService())->publicItemsByIds($uniqueIds, $viewer);
        $titleMap = [];
        foreach (Db::table('resource')
            ->whereIn('resource_id', $uniqueIds)
            ->field('resource_id,title')
            ->select()
            ->toArray() as $target) {
            $titleMap[(int) $target['resource_id']] = (string) $target['title'];
        }

        $out = [];
        foreach ($rows as $row) {
            $resourceId = (int) $row['resource_id'];
            $out[] = [
                'record_id'      => (int) $row['record_id'],
                'user_id'        => (int) $row['user_id'],
                'resource_id'    => $resourceId,
                'record_type'    => (string) $row['record_type'],
                'asset_id'       => (int) ($row['asset_id'] ?? 0),
                'channel'        => (string) ($row['channel'] ?? ''),
                'visit_id'       => (string) ($row['visit_id'] ?? ''),
                'title_snapshot' => (string) ($row['title_snapshot'] ?? ''),
                'resource_title' => $titleMap[$resourceId] ?? null,
                'available'      => isset($visibleMap[$resourceId]),
                'created_at'     => TimeFormat::rfc3339((string) $row['created_at']),
            ];
        }

        return $out;
    }

    /**
     * @return array{deleted_count: int}
     */
    public function removeForUser(int $userId, int $recordId): array
    {
        $deleted = (int) Db::table('download_record')
            ->where('record_id', $recordId)
            ->where('user_id', $userId)
            ->delete();
        if ($deleted <= 0) {
            throw new BusinessException(404, 40401, '下载记录不存在');
        }

        return ['deleted_count' => $deleted];
    }

    /**
     * @return array{deleted_count: int}
     */
    public function clearForUser(int $userId): array
    {
        $deleted = (int) Db::table('download_record')->where('user_id', $userId)->delete();

        return ['deleted_count' => $deleted];
    }

    /**
     * 签发成功时写入下载/外链跳转记录（仅登录用户；失败不阻断签发，仅记录日志）。
     */
    public function recordIssued(
        int $userId,
        int $resourceId,
        string $recordType,
        int $assetId,
        string $channel,
        string $visitId,
        string $title
    ): void {
        if ($userId <= 0 || $resourceId <= 0) {
            return;
        }
        if (!in_array($recordType, self::RECORD_TYPE_ENUM, true)) {
            return;
        }
        $channel = in_array($channel, ['pc', 'h5', 'mp', 'app', 'web'], true) ? $channel : '';
        if ($visitId === '' || preg_match(self::VISIT_ID_PATTERN, $visitId) !== 1) {
            $visitId = '';
        }

        try {
            Db::table('download_record')->insert([
                'user_id'        => $userId,
                'resource_id'    => $resourceId,
                'record_type'    => $recordType,
                'asset_id'       => max(0, $assetId),
                'channel'        => $channel,
                'visit_id'       => $visitId,
                'title_snapshot' => mb_substr(trim($title), 0, self::TITLE_SNAPSHOT_MAX_LENGTH, 'UTF-8'),
                'created_at'     => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning(sprintf(
                'download_record write skipped user_id=%d resource_id=%d type=%s class=%s',
                $userId,
                $resourceId,
                $recordType,
                get_class($e)
            ));
        }
    }

    /**
     * 当前端头映射到 AttributionChannel：`mp-weixin→mp`、`h5→h5`、`ios/android/harmony/app→app`。
     */
    public static function channelFromViewer(array $viewer): string
    {
        $raw = strtolower(trim((string) ($viewer['channel'] ?? '')));

        return match ($raw) {
            'mp-weixin', 'mp'               => 'mp',
            'h5'                            => 'h5',
            'pc'                            => 'pc',
            'web'                           => 'web',
            'app', 'ios', 'android', 'harmony' => 'app',
            default                         => '',
        };
    }

    /**
     * 可选 visit_id（匿名访问标识）：仅接受 16-32 位 [A-Za-z0-9_-]，缺失/非法归一化为空串。
     */
    public static function visitIdFromViewer(array $viewer): string
    {
        $raw = trim((string) ($viewer['visit_id'] ?? ''));
        if ($raw === '' || preg_match(self::VISIT_ID_PATTERN, $raw) !== 1) {
            return '';
        }

        return $raw;
    }

    private function parseRecordTypeFilter(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return null;
            }
        }

        return InputValidator::enumValue('record_type', $raw, self::RECORD_TYPE_ENUM);
    }

    private function parseResourceIdFilter(mixed $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return null;
            }
        }

        return InputValidator::intValue('resource_id', $raw, 1);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function formatRecords(array $rows, array $viewer): array
    {
        if ($rows === []) {
            return [];
        }
        $resourceIds = [];
        foreach ($rows as $row) {
            $resourceIds[] = (int) $row['resource_id'];
        }
        $resourceMap = (new PublicResourceService())->publicItemsByIds($resourceIds, $viewer);

        $out = [];
        foreach ($rows as $row) {
            $resourceId = (int) $row['resource_id'];
            $resource = $resourceMap[$resourceId] ?? null;
            $out[] = [
                'record_id'      => (int) $row['record_id'],
                'resource_id'    => $resourceId,
                'record_type'    => (string) $row['record_type'],
                'asset_id'       => (int) ($row['asset_id'] ?? 0),
                'channel'        => (string) ($row['channel'] ?? ''),
                'visit_id'       => (string) ($row['visit_id'] ?? ''),
                'title_snapshot' => (string) ($row['title_snapshot'] ?? ''),
                'available'      => $resource !== null,
                'resource'       => $resource,
                'created_at'     => TimeFormat::rfc3339((string) $row['created_at']),
            ];
        }

        return $out;
    }
}
