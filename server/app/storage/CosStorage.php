<?php
declare(strict_types=1);

namespace app\storage;

use InvalidArgumentException;
use Qcloud\Cos\Client;
use RuntimeException;

/**
 * 腾讯云 COS 适配占位：接口与 SDK 对接已就绪，真实桶连通性未验证（不连真实桶）。
 */
class CosStorage implements StorageInterface
{
    private ?Client $client = null;

    public function __construct(private array $config)
    {
    }

    public function put(string $key, string $content, array $options = []): array
    {
        $this->client()->putObject([
            'Bucket' => $this->bucket(),
            'Key'    => $key,
            'Body'   => $content,
        ]);

        return ['key' => $key, 'size' => strlen($content)];
    }

    public function get(string $key): string
    {
        $result = $this->client()->getObject([
            'Bucket' => $this->bucket(),
            'Key'    => $key,
        ]);

        return (string) $result['Body'];
    }

    public function delete(string $key): bool
    {
        $this->client()->deleteObject([
            'Bucket' => $this->bucket(),
            'Key'    => $key,
        ]);

        return true;
    }

    public function exists(string $key): bool
    {
        try {
            $this->client()->headObject([
                'Bucket' => $this->bucket(),
                'Key'    => $key,
            ]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function url(string $key, int $ttl = 600): string
    {
        return $this->client()->getObjectUrl($this->bucket(), $key, '+' . max(1, $ttl) . ' seconds');
    }

    private function bucket(): string
    {
        $bucket = trim((string) ($this->config['bucket'] ?? ''));
        if ($bucket === '') {
            throw new InvalidArgumentException('COS_BUCKET 未配置');
        }

        return $bucket;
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
            throw new RuntimeException('COS 配置不完整：需要 region / secret_id / secret_key');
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
