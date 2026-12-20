<?php
declare(strict_types=1);

namespace app\storage;

use Qcloud\Cos\Client;
use RuntimeException;

/**
 * COS 对象校验适配层：隔离 Qcloud SDK，回调只做 headObject，不下载原件。
 * 校验 key 存在、ContentLength 与对象元数据 x-cos-meta-sha256 是否与客户端申报一致；
 * 缺元数据直接拒绝（fail-closed），未配置桶（region/bucket/secret_id/secret_key 任一为空）由调用方硬拒绝回调。
 */
class CosObjectInspector
{
    private array $config;
    private ?object $client;

    /**
     * @param array<string, mixed> $config COS 配置（region/bucket/secret_id/secret_key）
     * @param object|null $client 可注入假 SDK 客户端（测试用，需提供 headObject(array): mixed）
     */
    public function __construct(array $config, ?object $client = null)
    {
        $this->config = $config;
        $this->client = $client;
    }

    public function isConfigured(): bool
    {
        return trim((string) ($this->config['region'] ?? '')) !== ''
            && trim((string) ($this->config['bucket'] ?? '')) !== ''
            && trim((string) ($this->config['secret_id'] ?? '')) !== ''
            && trim((string) ($this->config['secret_key'] ?? '')) !== '';
    }

    /**
     * 校验对象存在、大小与元数据 SHA-256；不下载对象内容。
     *
     * @return array{ok: bool, reason?: string, message?: string, http_status?: int, biz_code?: int, field?: ?string}
     */
    public function verify(string $key, int $expectedSize, string $expectedSha256): array
    {
        if (!$this->isConfigured()) {
            return $this->fail('cos_not_configured', '对象存储未配置，禁止 COS 回调', 500, 50001);
        }
        try {
            $object = $this->inspect($key);
        } catch (\Throwable $e) {
            return $this->fail('cos_head_failed', '对象存储校验失败', 500, 50001);
        }
        if (empty($object['exists'])) {
            return $this->fail('object_missing', '对象存储中不存在该文件', 422, 40001, 'storage_key');
        }
        $objectSize = $object['size'] ?? null;
        if ($objectSize === null || (int) $objectSize !== $expectedSize) {
            return $this->fail('size_mismatch', '回调大小与对象存储实际大小不一致', 422, 40001, 'size_bytes');
        }
        $objectSha256 = strtolower(trim((string) ($object['sha256'] ?? '')));
        if ($objectSha256 === '') {
            return $this->fail(
                'metadata_missing',
                '对象存储缺少 x-cos-meta-sha256 元数据，拒绝回调',
                422,
                40001,
                'checksum_sha256'
            );
        }
        if (!hash_equals($objectSha256, strtolower(trim($expectedSha256)))) {
            return $this->fail('checksum_mismatch', '回调校验和与对象存储实际不一致', 422, 40001, 'checksum_sha256');
        }

        return ['ok' => true];
    }

    /**
     * 返回对象元信息：exists / size / sha256（仅来自 headObject 与对象元数据，缺元数据返回 null）。
     *
     * @return array{exists: bool, size: ?int, sha256: ?string}
     */
    public function inspect(string $key): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('COS 配置不完整');
        }
        try {
            $head = $this->client()->headObject([
                'Bucket' => $this->bucket(),
                'Key'    => $key,
            ]);
        } catch (\Throwable $e) {
            if ($this->isNotFound($e)) {
                return ['exists' => false, 'size' => null, 'sha256' => null];
            }
            throw new RuntimeException('COS headObject 失败', 0, $e);
        }

        $headArray = $this->normalizeResult($head);

        return [
            'exists' => true,
            'size'   => $this->extractSize($headArray),
            'sha256' => $this->extractSha256($headArray),
        ];
    }

    /**
     * 兼容数组与 SDK Result 对象（GuzzleHttp\Command\Result 等），不依赖具体 SDK 类。
     *
     * @return array<string, mixed>
     */
    private function normalizeResult(mixed $result): array
    {
        if (is_array($result)) {
            return $result;
        }
        if (is_object($result)) {
            if (method_exists($result, 'toArray')) {
                $array = $result->toArray();
                if (is_array($array)) {
                    return $array;
                }
            }
            if ($result instanceof \JsonSerializable) {
                $array = $result->jsonSerialize();
                if (is_array($array)) {
                    return $array;
                }
            }
            if ($result instanceof \Traversable) {
                $array = [];
                foreach ($result as $key => $value) {
                    $array[(string) $key] = $value;
                }

                return $array;
            }

            return get_object_vars($result);
        }

        return [];
    }

    /**
     * @param array<string, mixed> $head
     */
    private function extractSize(array $head): ?int
    {
        foreach ($head as $key => $value) {
            $normalized = strtolower(str_replace(['_', '-'], '', (string) $key));
            if ($normalized === 'contentlength' && is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $head
     */
    private function extractSha256(array $head): ?string
    {
        $candidates = [];
        foreach ($head as $key => $value) {
            $keyLower = strtolower((string) $key);
            if ($keyLower === 'metadata' && (is_array($value) || is_object($value))) {
                $metadata = is_array($value) ? $value : $this->normalizeResult($value);
                foreach ($metadata as $metaKey => $metaValue) {
                    $metaLower = strtolower((string) $metaKey);
                    if (
                        ($metaLower === 'x-cos-meta-sha256' || $metaLower === 'sha256' || str_ends_with($metaLower, '-sha256'))
                        && is_scalar($metaValue)
                    ) {
                        $candidates[] = (string) $metaValue;
                    }
                }
                continue;
            }
            if (
                ($keyLower === 'x-cos-meta-sha256' || $keyLower === 'sha256' || str_ends_with($keyLower, '-sha256'))
                && is_scalar($value)
            ) {
                $candidates[] = (string) $value;
            }
        }
        foreach ($candidates as $candidate) {
            $candidate = strtolower(trim($candidate));
            if (preg_match('/^[a-f0-9]{64}$/', $candidate) === 1) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * 按状态码或异常类型判断对象不存在，不依赖异常文案。
     */
    private function isNotFound(\Throwable $e): bool
    {
        if (method_exists($e, 'getStatusCode')) {
            try {
                if ((int) $e->getStatusCode() === 404) {
                    return true;
                }
            } catch (\Throwable $ignored) {
            }
        }
        if (method_exists($e, 'getResponse')) {
            try {
                $response = $e->getResponse();
                if (is_object($response) && method_exists($response, 'getStatusCode')
                    && (int) $response->getStatusCode() === 404) {
                    return true;
                }
            } catch (\Throwable $ignored) {
            }
        }
        if (method_exists($e, 'getErrorCode')) {
            try {
                if (strcasecmp((string) $e->getErrorCode(), 'NoSuchKey') === 0) {
                    return true;
                }
            } catch (\Throwable $ignored) {
            }
        }
        if ((int) $e->getCode() === 404 || (string) $e->getCode() === 'NoSuchKey') {
            return true;
        }
        $class = get_class($e);

        return stripos($class, 'NoSuchKey') !== false || stripos($class, 'NotFound') !== false;
    }

    /**
     * @return array{ok: bool, reason: string, message: string, http_status: int, biz_code: int, field: ?string}
     */
    private function fail(
        string $reason,
        string $message,
        int $httpStatus,
        int $bizCode,
        ?string $field = null
    ): array {
        return [
            'ok'          => false,
            'reason'      => $reason,
            'message'     => $message,
            'http_status' => $httpStatus,
            'biz_code'    => $bizCode,
            'field'       => $field,
        ];
    }

    private function bucket(): string
    {
        return trim((string) ($this->config['bucket'] ?? ''));
    }

    private function client(): object
    {
        if ($this->client !== null) {
            return $this->client;
        }
        $region = trim((string) ($this->config['region'] ?? ''));
        $secretId = trim((string) ($this->config['secret_id'] ?? ''));
        $secretKey = trim((string) ($this->config['secret_key'] ?? ''));
        if ($region === '' || $secretId === '' || $secretKey === '') {
            throw new RuntimeException('COS 配置不完整');
        }
        $this->client = new Client([
            'region'      => $region,
            'credentials' => [
                'secretId'  => $secretId,
                'secretKey' => $secretKey,
            ],
            'timeout'     => 10,
            'timezone'    => 'Asia/Shanghai',
        ]);

        return $this->client;
    }
}
