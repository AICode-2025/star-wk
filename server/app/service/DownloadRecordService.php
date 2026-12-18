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
