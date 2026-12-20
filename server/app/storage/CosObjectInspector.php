<?php
declare(strict_types=1);

namespace app\storage;

use Qcloud\Cos\Client;
use RuntimeException;

/**
 * COS 对象校验适配层：隔离 Qcloud SDK，供上传回调 headObject 校验 key 存在、ContentLength 与 SHA-256。
 * 真实桶连通性在本环境无法验证；未配置桶（region/bucket/secret_id/secret_key 任一为空）时由调用方硬拒绝回调。
 */
class CosObjectInspector
{
    private array $config;
    private ?Client $client;

    /**
     * @param array<string, mixed> $config COS 配置（region/bucket/secret_id/secret_key）
     */
    public function __construct(array $config, ?Client $client = null)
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
     * 返回对象元信息：exists / size / sha256（优先对象元数据，缺失时流式读取对象计算）。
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
            throw new RuntimeException('COS headObject 失败: ' . $e->getMessage(), 0, $e);
        }

        $headArray = is_array($head) ? $head : (method_exists($head, 'toArray') ? (array) $head->toArray() : []);
        $size = $this->extractSize($headArray);
        $sha256 = $this->extractSha256($headArray);
        if ($sha256 === null) {
            $sha256 = $this->computeSha256($key);
        }

        return ['exists' => true, 'size' => $size, 'sha256' => $sha256];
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
            if (is_string($key) && stripos($key, 'sha256') !== false && is_scalar($value)) {
                $candidates[] = (string) $value;
            }
            if (is_array($value)) {
                foreach ($value as $metaKey => $metaValue) {
                    if (is_string($metaKey) && stripos($metaKey, 'sha256') !== false && is_scalar($metaValue)) {
                        $candidates[] = (string) $metaValue;
                    }
                }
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

    private function computeSha256(string $key): string
    {
        $result = $this->client()->getObject([
            'Bucket' => $this->bucket(),
            'Key'    => $key,
        ]);
        $body = is_array($result) ? ($result['Body'] ?? '') : '';
        if (is_resource($body)) {
            $ctx = hash_init('sha256');
            while (!feof($body)) {
                $chunk = fread($body, 1048576);
                if ($chunk === false) {
                    break;
                }
                hash_update($ctx, $chunk);
            }

            return hash_final($ctx);
        }

        return hash('sha256', (string) $body);
    }

    private function isNotFound(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'nosuchkey')
            || str_contains($message, 'not found')
            || str_contains($message, '404');
    }

    private function bucket(): string
    {
        return trim((string) ($this->config['bucket'] ?? ''));
    }

    private function client(): Client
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
