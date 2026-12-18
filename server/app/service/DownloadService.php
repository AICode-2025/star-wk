<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\storage\LocalStorage;
use app\storage\StorageFactory;
use app\support\InputValidator;
use think\facade\Db;

/**
 * 短时签名下载（含付费权益解锁）。
 * - C 端：published 且当前端可见的 hosted 资源；免费直下，付费需登录且持有有效权益
 *   （未登录 401/40101；已登录无权益 422/42201；link_only 422/42202；未就绪 409/40902）；
 * - 管理端：resource.view + 数据范围，可选 asset_id；
 * - 响应只返回 url/expires_at/expires_in，不暴露 storage_key/bucket/region/永久 URL。
 */
class DownloadService
{
    /**
     * @return array{url:string,expires_at:string,expires_in:int}
     */
    public function publicDownloadUrl(int $resourceId, array $viewer): array
    {
        $row = (new PublicResourceService())->findVisibleRowForDownload($resourceId, $viewer);
        if ($row === null) {
            throw new BusinessException(404, 40401, '资源不存在');
        }
        if ((string) ($row['storage_kind'] ?? '') === 'link_only') {
            throw new BusinessException(422, 42202, '外链资源不提供下载');
        }
        if ((string) ($row['access_mode'] ?? '') !== 'free' || (int) ($row['is_paid'] ?? 0) === 1) {
            $userId = (int) ($viewer['user_id'] ?? 0);
            if ($userId <= 0) {
                throw new BusinessException(401, 40101, '未登录');
            }
            if (!(new EntitlementService())->hasValidResourceEntitlement($userId, $resourceId)) {
                throw new BusinessException(422, 42201, '未解锁，请购买或开通会员');
            }
        }
        $target = $this->resolveDownloadTarget($row, null);
        $result = $this->issueSignedUrl($target['storage_key']);

        // 登录用户签发成功时写入下载记录；游客不记录；写入失败不阻断签发。
        $userId = (int) ($viewer['user_id'] ?? 0);
        if ($userId > 0) {
            (new DownloadRecordService())->recordIssued(
                $userId,
                $resourceId,
                'download',
                $target['asset_id'],
                DownloadRecordService::channelFromViewer($viewer),
                DownloadRecordService::visitIdFromViewer($viewer),
                (string) ($row['title'] ?? '')
            );
        }

        return $result;
    }

    /**
     * @return array{url:string,expires_at:string,expires_in:int}
     */
    public function adminDownloadUrl(int $resourceId, mixed $assetIdRaw, array $context): array
    {
        $resourceService = new ResourceService();
        $row = $resourceService->getRow($resourceId);
        $resourceService->assertAccess($row, $context);

        if ((string) ($row['storage_kind'] ?? '') === 'link_only') {
            throw new BusinessException(422, 42202, '外链资源不提供下载');
        }
        $assetId = null;
        if ($assetIdRaw !== null && $assetIdRaw !== '') {
            $assetId = InputValidator::intValue('asset_id', $assetIdRaw, 1);
        }
        $target = $this->resolveDownloadTarget($row, $assetId);

        return $this->issueSignedUrl($target['storage_key']);
    }

    /**
     * 本地 mock 下载：仅 local 环境；令牌非法/过期 403/40304；文件不存在 404/40401。
     *
     * @return array{content:string,size:int}
     */
    public function localDownload(string $token): array
    {
        if (!$this->localMockEnabled()) {
            throw new BusinessException(403, 40301, '本地 mock 下载仅本地开发环境可用');
        }
        $storage = $this->localStorage();
        $payload = $storage->validateToken($token);
        if ($payload === null) {
            throw new BusinessException(403, 40304, '下载签名无效或已过期');
        }
        $key = (string) $payload['key'];
        if (!$storage->exists($key)) {
            throw new BusinessException(404, 40401, '资源文件不存在');
        }
        $content = $storage->get($key);

        return ['content' => $content, 'size' => strlen($content)];
    }

    /**
     * @return array{storage_key: string, asset_id: int}
     */
    private function resolveDownloadTarget(array $resource, ?int $assetId): array
    {
        $resourceId = (int) $resource['resource_id'];
        if ($assetId !== null) {
            $asset = Db::table('resource_asset')
                ->where('asset_id', $assetId)
                ->where('resource_id', $resourceId)
                ->find();
            if ($asset === null) {
                throw new BusinessException(404, 40401, '资产不存在');
            }
            $key = trim((string) ($asset['storage_key'] ?? ''));
            if ((string) ($asset['status'] ?? '') !== 'ready' || $key === '' || !$this->hasReadyUploadRecord($key)) {
                throw new BusinessException(409, 40902, '文件未就绪');
            }

            return [
                'storage_key' => $key,
                'asset_id'    => (int) $asset['asset_id'],
            ];
        }

        $assets = Db::table('resource_asset')
            ->where('resource_id', $resourceId)
            ->where('role', 'main')
            ->where('status', 'ready')
            ->order('sort', 'asc')
            ->order('asset_id', 'asc')
            ->select()
            ->toArray();
        foreach ($assets as $asset) {
            $key = trim((string) ($asset['storage_key'] ?? ''));
            if ($key !== '' && $this->hasReadyUploadRecord($key)) {
                return [
                    'storage_key' => $key,
                    'asset_id'    => (int) $asset['asset_id'],
                ];
            }
        }

        $storageKey = trim((string) ($resource['storage_key'] ?? ''));
        if ($storageKey !== '' && $this->hasReadyUploadRecord($storageKey)) {
            return [
                'storage_key' => $storageKey,
                'asset_id'    => 0,
            ];
        }

        throw new BusinessException(409, 40902, '文件未就绪');
    }

    private function hasReadyUploadRecord(string $storageKey): bool
    {
        return (int) Db::table('upload_record')
            ->where('storage_key', $storageKey)
            ->where('status', 'ready')
            ->count() > 0;
    }

    /**
     * @return array{url:string,expires_at:string,expires_in:int}
     */
    private function issueSignedUrl(string $storageKey): array
    {
        $ttl = $this->resolveTtl();
        $expiresAtTs = time() + $ttl;
        try {
            if ($this->localMockEnabled()) {
                $url = $this->localStorage()->url($storageKey, $ttl);
            } else {
                $url = StorageFactory::make('cos')->url($storageKey, $ttl);
            }
        } catch (BusinessException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new BusinessException(500, 50001, '签名下载地址生成失败');
        }

        return [
            'url'        => $url,
            'expires_at' => date('c', $expiresAtTs),
            'expires_in' => $ttl,
        ];
    }

    private function resolveTtl(): int
    {
        $ttl = (int) config('download.ttl', 300);
        if ($ttl <= 0 || $ttl < 60) {
            return 300;
        }
        if ($ttl > 900) {
            return 900;
        }

        return $ttl;
    }

    private function localMockEnabled(): bool
    {
        return StorageFactory::driverName() === 'local' && StorageFactory::localAllowed();
    }

    private function localStorage(): LocalStorage
    {
        $secret = (string) config('download.local_secret', '');

        return new LocalStorage(StorageFactory::localRoot(), '/api/downloads/local', $secret);
    }
}
