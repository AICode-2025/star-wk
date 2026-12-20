<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\storage\CosObjectInspector;
use app\support\InputValidator;
use Qcloud\Cos\Client;
use think\facade\Cache;
use think\facade\Db;

/**
 * 上传服务（契约 contracts/admin.yaml）。
 * 边界：
 * - 签名：provider=cos 走 COS 预签名（凭据只读配置/环境变量，不落库）；provider=local 仅本地开发 mock。
 * - 本地直传：写入 server/runtime/storage（非 public），校验扩展名/MIME/大小并计算 SHA-256。
 * - 回调：管理端 Session+CSRF 鉴权（契约默认）；COS 服务端回调验签待实现。
 * - 回调不直接落 resource_asset（asset_id=null）；资产由资源创建/更新内联 assets 落库。
 */
class UploadService
{
    public const PROVIDER_ENUM = ['cos', 'local'];

    private array $config;
    private ?CosObjectInspector $cosInspector;

    public function __construct(?array $config = null, ?CosObjectInspector $cosInspector = null)
    {
        $this->cosInspector = $cosInspector;
        $base = config('upload');
        $base = is_array($base) ? $base : [];
        $merged = $config === null ? $base : array_replace_recursive($base, $config);
        $this->config = array_merge([
            'provider'            => 'local',
            'app_env'             => 'local',
            'storage_driver'      => 'local',
            'max_size_bytes'      => 52428800,
            'max_assets'          => 20,
            'sign_expire_seconds' => 900,
            'cache_ttl'           => 86400,
            'cache_store'         => 'file',
            'local_root'          => root_path('runtime/storage'),
            'cos'                 => [],
            'allowed_mime'        => [],
        ], $merged);
    }

    public function signature(array $data, array $context): array
    {
        $filename = InputValidator::requireString($data, 'filename', 255);
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $allowedMap = $this->allowedMimeMap();
        if ($extension === '' || !isset($allowedMap[$extension])) {
            InputValidator::failField('filename', '文件扩展名不在白名单内');
        }

        $contentType = $this->normalizeMime(InputValidator::requireString($data, 'content_type', 255));
        if ($contentType === '' || !in_array($contentType, $allowedMap[$extension], true)) {
            InputValidator::failField('content_type', 'content_type 与扩展名不匹配或不在白名单内');
        }

        if (!array_key_exists('size_bytes', $data) || $data['size_bytes'] === null) {
            InputValidator::failField('size_bytes', 'size_bytes 必填');
        }
        $sizeBytes = InputValidator::intValue('size_bytes', $data['size_bytes'], 0);
        if ($sizeBytes > $this->maxSizeBytes()) {
            InputValidator::failField('size_bytes', '文件大小超过上限');
        }

        $checksum = null;
        if (array_key_exists('checksum_sha256', $data) && $data['checksum_sha256'] !== null && $data['checksum_sha256'] !== '') {
            $checksum = $this->normalizeChecksum($data['checksum_sha256'], 'checksum_sha256');
        }

        $purpose = InputValidator::optionalString($data, 'purpose', 0, true, '') ?? '';
        $provider = $this->resolveProvider($data);

        $expireSeconds = max(0, (int) $this->config['sign_expire_seconds']);
        $expireAtTs = time() + $expireSeconds;
        $storageKey = 'uploads/' . date('Ymd') . '/' . bin2hex(random_bytes(16)) . '.' . $extension;

        $pending = [
            'provider'        => $provider,
            'storage_key'     => $storageKey,
            'filename'        => $filename,
            'content_type'    => $contentType,
            'size_bytes'      => $sizeBytes,
            'checksum_sha256' => $checksum,
            'purpose'         => $purpose,
            'expire_at'       => $expireAtTs,
            'created_by'      => $this->adminIdOf($context),
        ];
        $this->savePending($storageKey, $pending);

        $expireAt = date('c', $expireAtTs);
        if ($provider === 'local') {
            return [
                'provider'    => 'local',
                'upload_url'  => '/adminapi/uploads/local?storage_key=' . rawurlencode($storageKey),
                'method'      => 'PUT',
                'headers'     => ['Content-Type' => 'application/octet-stream'],
                'storage_key' => $storageKey,
                'expire_at'   => $expireAt,
            ];
        }

        $uploadUrl = $this->presignCosPut($storageKey, $contentType, $expireSeconds);

        return [
            'provider'    => 'cos',
            'upload_url'  => $uploadUrl,
            'method'      => 'PUT',
            'headers'     => ['Content-Type' => $contentType],
            'storage_key' => $storageKey,
            'expire_at'   => $expireAt,
        ];
    }

    public function localUpload(mixed $storageKeyRaw, string $content, array $context = []): array
    {
        if (!$this->localEnabled()) {
            throw new BusinessException(403, 40301, '本地 mock 上传仅本地开发环境可用');
        }
        if (!is_string($storageKeyRaw) || trim($storageKeyRaw) === '') {
            InputValidator::failField('storage_key', 'storage_key 必填');
        }
        $storageKey = trim($storageKeyRaw);
        if (strlen($storageKey) > 512 || !$this->isValidStorageKey($storageKey)) {
            InputValidator::failField('storage_key', 'storage_key 非法', 40002);
        }

        $pending = $this->getPending($storageKey);
        if ($pending === null) {
            InputValidator::failField('storage_key', 'storage_key 非服务端签名预分配', 40002);
        }
        if (($pending['provider'] ?? '') !== 'local') {
            InputValidator::failField('storage_key', 'storage_key 非本地直传签名', 40002);
        }
        if ($this->isExpired($pending)) {
            InputValidator::failField('storage_key', '上传签名已过期', 40001);
        }

        $actualSize = strlen($content);
        if ($actualSize > $this->maxSizeBytes()) {
            InputValidator::failField('size_bytes', '文件大小超过上限');
        }
        $checksum = hash('sha256', $content);
        $filePath = $this->localFilePath($storageKey);
        $existingChecksum = (string) ($pending['uploaded_sha256'] ?? '');
        if ($existingChecksum !== '') {
            if ($existingChecksum !== $checksum) {
                throw new BusinessException(409, 40901, '同一 storage_key 已上传不同内容');
            }
            if (is_file($filePath)) {
                return [
                    'storage_key'     => $storageKey,
                    'size_bytes'      => (int) ($pending['uploaded_size'] ?? $actualSize),
                    'checksum_sha256' => $existingChecksum,
                    'status'          => 'ready',
                ];
            }
        }
        if ($actualSize !== (int) ($pending['size_bytes'] ?? 0)) {
            InputValidator::failField('size_bytes', '实际上传大小与签名不一致');
        }
        $expectedChecksum = (string) ($pending['checksum_sha256'] ?? '');
        if ($expectedChecksum !== '' && $expectedChecksum !== $checksum) {
            InputValidator::failField('checksum_sha256', '实际文件校验和与签名不一致');
        }

        $dir = dirname($filePath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BusinessException(500, 50000, '本地存储目录创建失败');
        }
        $tmpPath = $filePath . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmpPath, $content, LOCK_EX) === false || !rename($tmpPath, $filePath)) {
            @unlink($tmpPath);
            throw new BusinessException(500, 50000, '本地文件写入失败');
        }

        $pending['uploaded_size'] = $actualSize;
        $pending['uploaded_sha256'] = $checksum;
        $this->savePending($storageKey, $pending);

        return [
            'storage_key'     => $storageKey,
            'size_bytes'      => $actualSize,
            'checksum_sha256' => $checksum,
            'status'          => 'ready',
        ];
    }

    public function callback(array $data, array $context): array
    {
        if (!array_key_exists('storage_key', $data) || !is_string($data['storage_key']) || trim($data['storage_key']) === '') {
            InputValidator::failField('storage_key', 'storage_key 必填');
        }
        $storageKey = trim($data['storage_key']);
        if (strlen($storageKey) > 512 || !$this->isValidStorageKey($storageKey)) {
            InputValidator::failField('storage_key', 'storage_key 非法', 40002);
        }

        if (!array_key_exists('size_bytes', $data) || $data['size_bytes'] === null) {
            InputValidator::failField('size_bytes', 'size_bytes 必填');
        }
        $sizeBytes = InputValidator::intValue('size_bytes', $data['size_bytes'], 0);
        if ($sizeBytes > $this->maxSizeBytes()) {
            InputValidator::failField('size_bytes', '文件大小超过上限');
        }
        $checksum = $this->normalizeChecksum($data['checksum_sha256'] ?? null, 'checksum_sha256');

        $mimeType = null;
        if (array_key_exists('mime_type', $data) && $data['mime_type'] !== null && $data['mime_type'] !== '') {
            if (!is_string($data['mime_type'])) {
                InputValidator::failField('mime_type', 'mime_type 必须为字符串');
            }
            $mimeType = $this->normalizeMime($data['mime_type']);
        }
        $etag = InputValidator::optionalString($data, 'etag', 0, true, '') ?? '';

        // 幂等：upload_record 已存在时同 key 同 checksum 返回既有结果，不同 checksum 返回 409/40901
        $existingRecord = $this->findUploadRecord($storageKey);
        if ($existingRecord !== null) {
            $existingChecksum = strtolower((string) ($existingRecord['checksum_sha256'] ?? ''));
            if ($existingChecksum !== '' && $existingChecksum !== $checksum) {
                throw new BusinessException(409, 40901, '该 storage_key 已回调不同文件');
            }
            if ((int) ($existingRecord['size_bytes'] ?? 0) !== $sizeBytes) {
                InputValidator::failField('size_bytes', '回调大小与已有上传记录不一致');
            }
            if ((string) ($existingRecord['status'] ?? '') === 'ready') {
                return [
                    'storage_key'     => $storageKey,
                    'size_bytes'      => (int) ($existingRecord['size_bytes'] ?? $sizeBytes),
                    'checksum_sha256' => $existingChecksum,
                    'status'          => 'ready',
                    'upload_id'       => (int) $existingRecord['upload_id'],
                    'dedup_hit'       => $this->hasOtherReadyChecksum($checksum, $storageKey),
                    'asset_id'        => null,
                ];
            }
        }

        $pending = $this->getPending($storageKey);
        if ($pending === null) {
            InputValidator::failField('storage_key', 'storage_key 非服务端签名预分配', 40002);
        }
        if ($this->isExpired($pending)) {
            InputValidator::failField('storage_key', '上传签名已过期', 40001);
        }

        $processedChecksum = (string) ($pending['callback_checksum'] ?? '');
        if ($processedChecksum !== '') {
            if ($processedChecksum !== $checksum) {
                throw new BusinessException(409, 40901, '该 storage_key 已回调不同文件');
            }
            $cached = $pending['callback_result'] ?? null;
            if (is_array($cached)) {
                return $cached;
            }
        }

        if ($sizeBytes !== (int) ($pending['size_bytes'] ?? 0)) {
            InputValidator::failField('size_bytes', '回调大小与签名不一致');
        }
        $expectedChecksum = (string) ($pending['checksum_sha256'] ?? '');
        if ($expectedChecksum !== '' && $checksum !== $expectedChecksum) {
            InputValidator::failField('checksum_sha256', '回调校验和与签名不一致');
        }

        $extension = strtolower((string) pathinfo($storageKey, PATHINFO_EXTENSION));
        $allowedMap = $this->allowedMimeMap();
        $pendingMime = $this->normalizeMime((string) ($pending['content_type'] ?? ''));
        $effectiveMime = $mimeType ?? $pendingMime;
        if ($pendingMime !== '' && $effectiveMime !== $pendingMime) {
            InputValidator::failField('mime_type', 'mime_type 与签名 content_type 不一致');
        }
        if (!isset($allowedMap[$extension]) || !in_array($effectiveMime, $allowedMap[$extension], true)) {
            InputValidator::failField('mime_type', 'mime_type 与扩展名不匹配或不在白名单内');
        }

        $provider = (string) ($pending['provider'] ?? '');
        if ($provider === 'local') {
            $filePath = $this->localFilePath($storageKey);
            if (!is_file($filePath)) {
                InputValidator::failField('storage_key', '本地文件不存在', 40001);
            }
            $actualSize = filesize($filePath);
            if ($actualSize === false || $actualSize !== $sizeBytes) {
                InputValidator::failField('size_bytes', '回调大小与本地文件实际大小不一致');
            }
            $actualHash = hash_file('sha256', $filePath);
            if (!is_string($actualHash) || strtolower($actualHash) !== $checksum) {
                InputValidator::failField('checksum_sha256', '回调校验和与本地文件实际不一致');
            }
        }
        if ($provider === 'cos') {
            $this->verifyCosObjectOrFail($storageKey, $sizeBytes, $checksum, $pending, $context);
        }

        $dedupHit = (int) Db::table('resource_asset')
            ->where('checksum_sha256', $checksum)
            ->where('status', 'ready')
            ->count() > 0;
        if (!$dedupHit) {
            $dedupHit = $this->hasOtherReadyChecksum($checksum, $storageKey);
        }
        $dedupKey = $this->dedupKey($checksum);
        if (!$dedupHit) {
            $existingKey = $this->cache()->get($dedupKey);
            if (is_string($existingKey) && $existingKey !== '' && $existingKey !== $storageKey) {
                $dedupHit = true;
            }
        }

        $now = date('Y-m-d H:i:s');
        $adminId = $this->adminIdOf($context);
        $originalName = (string) ($pending['filename'] ?? '');
        $uploadId = 0;
        if ($existingRecord !== null) {
            $uploadId = (int) $existingRecord['upload_id'];
            Db::table('upload_record')->where('upload_id', $uploadId)->update([
                'storage_provider' => $provider,
                'mime_type'        => $effectiveMime,
                'size_bytes'       => $sizeBytes,
                'checksum_sha256'  => $checksum,
                'original_name'    => $originalName,
                'status'           => 'ready',
                'uploaded_by'      => $adminId > 0 ? $adminId : (int) ($existingRecord['uploaded_by'] ?? 0),
                'callback_at'      => $now,
                'updated_at'       => $now,
            ]);
        } else {
            try {
                $uploadId = (int) Db::table('upload_record')->insertGetId([
                    'storage_key'      => $storageKey,
                    'storage_provider' => $provider,
                    'mime_type'        => $effectiveMime,
                    'size_bytes'       => $sizeBytes,
                    'checksum_sha256'  => $checksum,
                    'original_name'    => $originalName,
                    'status'           => 'ready',
                    'uploaded_by'      => $adminId,
                    'callback_at'      => $now,
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ]);
            } catch (\Throwable $e) {
                $retryRecord = $this->findUploadRecord($storageKey);
                if ($retryRecord === null) {
                    throw $e;
                }
                $retryChecksum = strtolower((string) ($retryRecord['checksum_sha256'] ?? ''));
                if ($retryChecksum !== $checksum) {
                    throw new BusinessException(409, 40901, '该 storage_key 已回调不同文件');
                }
                $uploadId = (int) $retryRecord['upload_id'];
            }
        }

        $result = [
            'storage_key'     => $storageKey,
            'size_bytes'      => $sizeBytes,
            'checksum_sha256' => $checksum,
            'status'          => 'ready',
            'upload_id'       => $uploadId,
            'dedup_hit'       => $dedupHit,
            'asset_id'        => null,
        ];

        $pending['callback_checksum'] = $checksum;
        $pending['callback_result'] = $result;
        $this->savePending($storageKey, $pending);
        $this->cache()->set($dedupKey, $storageKey, $this->cacheTtl());

        (new AuditService())->write($adminId, 'upload.callback', 'upload', $storageKey, null, [
            'storage_key'     => $storageKey,
            'size_bytes'      => $sizeBytes,
            'checksum_sha256' => $checksum,
            'mime_type'       => $effectiveMime,
            'provider'        => $provider,
            'status'          => 'ready',
            'upload_id'       => $uploadId,
            'dedup_hit'       => $dedupHit,
            'asset_id'        => null,
            'etag'            => $etag,
        ]);

        return $result;
    }

    /**
     * 返回某 storage_key 已完成上传回调校验的结果；未签名、未回调或非 ready 返回 null。
     * 供资源 create/update 内联 assets 落库前核验，禁止任意 inline ready（安全修复）。
     */
    public function getVerifiedUpload(string $storageKey): ?array
    {
        $storageKey = trim($storageKey);
        if ($storageKey === '') {
            return null;
        }
        $record = $this->findUploadRecord($storageKey);
        if ($record === null) {
            return null;
        }
        if ((string) ($record['status'] ?? '') !== 'ready') {
            return null;
        }
        if ((string) ($record['storage_key'] ?? '') !== $storageKey) {
            return null;
        }
        $checksum = strtolower(trim((string) ($record['checksum_sha256'] ?? '')));
        if ($checksum === '') {
            return null;
        }

        return [
            'upload_id'       => (int) ($record['upload_id'] ?? 0),
            'storage_key'     => $storageKey,
            'size_bytes'      => (int) ($record['size_bytes'] ?? 0),
            'checksum_sha256' => $checksum,
            'mime_type'       => (string) ($record['mime_type'] ?? ''),
            'original_name'   => (string) ($record['original_name'] ?? ''),
            'status'          => 'ready',
            'provider'        => (string) ($record['storage_provider'] ?? ''),
        ];
    }

    /**
     * COS 回调强校验：未配置桶硬拒绝；headObject 校验对象存在、ContentLength、SHA-256 一致。
     * 任一失败：upload_record 置 failed + 写审计 upload.callback(status=failed)，再抛业务异常。
     *
     * @param array<string, mixed> $pending
     * @param array<string, mixed> $context
     */
    private function verifyCosObjectOrFail(
        string $storageKey,
        int $sizeBytes,
        string $checksum,
        array $pending,
        array $context
    ): void {
        $cosConfig = is_array($this->config['cos'] ?? null) ? $this->config['cos'] : [];
        $inspector = $this->cosInspector ?? new CosObjectInspector($cosConfig);
        if (!$inspector->isConfigured()) {
            $this->failCosCallback(
                $storageKey,
                $pending,
                $context,
                'cos_not_configured',
                '对象存储未配置，禁止 COS 回调',
                500,
                50001
            );
        }
        try {
            $object = $inspector->inspect($storageKey);
        } catch (\Throwable $e) {
            $this->failCosCallback(
                $storageKey,
                $pending,
                $context,
                'cos_head_failed',
                '对象存储校验失败',
                500,
                50001
            );
        }
        if (empty($object['exists'])) {
            $this->failCosCallback(
                $storageKey,
                $pending,
                $context,
                'object_missing',
                '对象存储中不存在该文件',
                422,
                40001,
                'storage_key'
            );
        }
        $objectSize = $object['size'] ?? null;
        if ($objectSize === null || (int) $objectSize !== $sizeBytes) {
            $this->failCosCallback(
                $storageKey,
                $pending,
                $context,
                'size_mismatch',
                '回调大小与对象存储实际大小不一致',
                422,
                40001,
                'size_bytes'
            );
        }
        $objectSha256 = strtolower(trim((string) ($object['sha256'] ?? '')));
        if ($objectSha256 === '' || !hash_equals($objectSha256, $checksum)) {
            $this->failCosCallback(
                $storageKey,
                $pending,
                $context,
                'checksum_mismatch',
                '回调校验和与对象存储实际不一致',
                422,
                40001,
                'checksum_sha256'
            );
        }
    }

    /**
     * @param array<string, mixed> $pending
     * @param array<string, mixed> $context
     */
    private function failCosCallback(
        string $storageKey,
        array $pending,
        array $context,
        string $reason,
        string $message,
        int $httpStatus,
        int $bizCode,
        ?string $field = null
    ): never {
        $now = date('Y-m-d H:i:s');
        $adminId = $this->adminIdOf($context);
        $existing = $this->findUploadRecord($storageKey);
        $before = $existing !== null ? ['status' => (string) ($existing['status'] ?? '')] : null;
        if ($existing !== null) {
            Db::table('upload_record')
                ->where('upload_id', (int) $existing['upload_id'])
                ->update(['status' => 'failed', 'updated_at' => $now]);
        } else {
            try {
                Db::table('upload_record')->insert([
                    'storage_key'      => $storageKey,
                    'storage_provider' => 'cos',
                    'mime_type'        => $this->normalizeMime((string) ($pending['content_type'] ?? '')),
                    'size_bytes'       => (int) ($pending['size_bytes'] ?? 0),
                    'checksum_sha256'  => (string) ($pending['checksum_sha256'] ?? ''),
                    'original_name'    => (string) ($pending['filename'] ?? ''),
                    'status'           => 'failed',
                    'uploaded_by'      => $adminId,
                    'callback_at'      => null,
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ]);
            } catch (\Throwable $e) {
                Db::table('upload_record')
                    ->where('storage_key', $storageKey)
                    ->update(['status' => 'failed', 'updated_at' => $now]);
            }
        }
        (new AuditService())->write(
            $adminId,
            'upload.callback',
            'upload',
            $storageKey,
            $before,
            [
                'storage_key'     => $storageKey,
                'provider'        => 'cos',
                'status'          => 'failed',
                'reason'          => $reason,
                'error'           => $message,
                'size_bytes'      => (int) ($pending['size_bytes'] ?? 0),
                'checksum_sha256' => (string) ($pending['checksum_sha256'] ?? ''),
            ]
        );
        if ($field !== null) {
            InputValidator::failField($field, $message, $bizCode);
        }
        throw new BusinessException($httpStatus, $bizCode, $message);
    }

    private function findUploadRecord(string $storageKey): ?array
    {
        try {
            $record = Db::table('upload_record')->where('storage_key', $storageKey)->find();
        } catch (\Throwable $e) {
            return null;
        }

        return is_array($record) ? $record : null;
    }

    private function hasOtherReadyChecksum(string $checksum, string $excludeStorageKey): bool
    {
        try {
            return (int) Db::table('upload_record')
                ->where('checksum_sha256', $checksum)
                ->where('status', 'ready')
                ->where('storage_key', '<>', $excludeStorageKey)
                ->count() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function resolveProvider(array $data): string
    {
        $provider = $data['provider'] ?? null;
        if ($provider === null || $provider === '') {
            $provider = (string) ($this->config['provider'] ?? '');
            if ($provider === '') {
                $provider = $this->localEnabled() ? 'local' : 'cos';
            }
        }
        if (!is_string($provider) || !in_array($provider, self::PROVIDER_ENUM, true)) {
            InputValidator::failField('provider', 'provider 枚举值非法', 40002);
        }
        if ($provider === 'local' && !$this->localEnabled()) {
            InputValidator::failField('provider', '非 local 环境不可使用 local provider', 40002);
        }

        return $provider;
    }

    private function localEnabled(): bool
    {
        $appEnv = strtolower(trim((string) ($this->config['app_env'] ?? 'local')));

        return $appEnv !== 'production'
            && (string) ($this->config['storage_driver'] ?? 'local') === 'local';
    }

    private function presignCosPut(string $storageKey, string $contentType, int $expireSeconds): string
    {
        $cos = is_array($this->config['cos'] ?? null) ? $this->config['cos'] : [];
        $region = trim((string) ($cos['region'] ?? ''));
        $bucket = trim((string) ($cos['bucket'] ?? ''));
        $secretId = trim((string) ($cos['secret_id'] ?? ''));
        $secretKey = trim((string) ($cos['secret_key'] ?? ''));
        if ($region === '' || $bucket === '' || $secretId === '' || $secretKey === '') {
            throw new BusinessException(500, 50000, '对象存储配置不完整');
        }

        try {
            $client = new Client([
                'region'      => $region,
                'credentials' => [
                    'secretId'  => $secretId,
                    'secretKey' => $secretKey,
                ],
                'timeout'     => 10,
                'timezone'    => 'Asia/Shanghai',
            ]);
            $uri = $client->getPresignedUrl('PutObject', [
                'Bucket'      => $bucket,
                'Key'         => $storageKey,
                'ContentType' => $contentType,
            ], '+' . max(1, $expireSeconds) . ' seconds');

            return (string) $uri;
        } catch (BusinessException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new BusinessException(500, 50001, '对象存储签名失败');
        }
    }

    /**
     * @return array<string, string[]>
     */
    private function allowedMimeMap(): array
    {
        $map = $this->config['allowed_mime'] ?? [];

        return is_array($map) ? $map : [];
    }

    private function normalizeMime(string $raw): string
    {
        $value = strtolower(trim($raw));
        $pos = strpos($value, ';');
        if ($pos !== false) {
            $value = trim(substr($value, 0, $pos));
        }

        return $value;
    }

    private function normalizeChecksum(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/^[a-fA-F0-9]{64}$/', trim($value)) !== 1) {
            InputValidator::failField($field, "{$field} 必须为 64 位十六进制");
        }

        return strtolower(trim($value));
    }

    private function maxSizeBytes(): int
    {
        $max = (int) ($this->config['max_size_bytes'] ?? 0);

        return $max > 0 ? $max : 52428800;
    }

    private function isValidStorageKey(string $storageKey): bool
    {
        return preg_match('#^uploads/\d{8}/[a-f0-9]{32}\.[a-z0-9]{1,16}$#', $storageKey) === 1;
    }

    private function localFilePath(string $storageKey): string
    {
        $root = rtrim((string) ($this->config['local_root'] ?? root_path('runtime/storage')), '/\\');

        return $root . '/' . $storageKey;
    }

    private function getPending(string $storageKey): ?array
    {
        $value = $this->cache()->get($this->pendingKey($storageKey));

        return is_array($value) ? $value : null;
    }

    private function savePending(string $storageKey, array $pending): void
    {
        $this->cache()->set($this->pendingKey($storageKey), $pending, max(3600, $this->cacheTtl()));
    }

    private function isExpired(array $pending): bool
    {
        return time() >= (int) ($pending['expire_at'] ?? 0);
    }

    private function pendingKey(string $storageKey): string
    {
        return 'upload:pending:' . sha1($storageKey);
    }

    private function dedupKey(string $checksum): string
    {
        return 'upload:dedup:' . $checksum;
    }

    private function cacheTtl(): int
    {
        $ttl = (int) ($this->config['cache_ttl'] ?? 0);

        return $ttl > 0 ? $ttl : 86400;
    }

    private function cache()
    {
        return Cache::store((string) ($this->config['cache_store'] ?? 'file'));
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}
